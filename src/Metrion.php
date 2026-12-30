<?php

declare(strict_types=1);

namespace Metrion;

use Http\Discovery\Psr17FactoryDiscovery;
use Metrion\Exception\ApiException;
use Metrion\Exception\AuthenticationException;
use Metrion\Exception\MetrionException;
use Metrion\Exception\TransportException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * The Metrion server SDK: orders and events to the server API, the identity token of a checkout
 * request, and the relay for the same-origin endpoint.
 *
 * Payloads use the API's own field names (snake_case, spec/events/v1). The one addition is
 * `customer`: the customer's raw data, which is hashed here and never sent.
 */
class Metrion
{
    public const VERSION = '0.1.0';
    public const DEFAULT_BASE_URL = 'https://api.getmetrion.com';

    /** The API takes at most this many orders in one batch call. */
    public const BATCH_SIZE = 100;

    private const JSON_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION;

    private readonly string $baseUrl;
    private readonly LoggerInterface $logger;
    private readonly \Closure $sleep;
    private readonly ?\Closure $clientIp;
    private ?RequestFactoryInterface $requestFactory;
    private ?StreamFactoryInterface $streamFactory;

    /** @var array<string, ClientInterface> by timeout */
    private array $clients = [];

    /** @var array{0: array<string, mixed>, 1: int}|null the config and when it expires */
    private ?array $configInMemory = null;

    /** Fingerprint of the identity snapshot this instance sent last. */
    private ?string $lastSnapshot = null;

    private ?Relay $relay = null;

    /**
     * @param string                       $secretKey       a secret API key of the installation (`mtr_sk_...`). Keep it on the server
     * @param string|null                  $relayTarget     where the relay forwards to: `https://edge.getmetrion.com/p/<proxy key>`.
     *                                                      Without it the relay asks `config()`
     * @param string|null                  $relayPath       the path of the relay on the shop's own domain, for example `x7k2`
     * @param array<string, string>        $cookieNames     `user`, `session`, `consent`, `click_ids`: only when the
     *                                                      installation renamed Metrion's cookies
     * @param float                        $timeout         seconds per API call. Applies to the client the SDK creates
     *                                                      (Guzzle, when installed): a client you pass in keeps its own
     * @param float                        $identityTimeout seconds for the identity snapshot, which runs inside a checkout request
     * @param int                          $maxRetries      extra attempts after a network error, a 429 or a 5xx
     * @param ClientInterface|null         $httpClient      any PSR-18 client. Found automatically when left out
     * @param CacheInterface|null          $cache           a PSR-16 cache for `config()`. Without one it is cached per process
     * @param LoggerInterface|null         $logger          hears about what the SDK swallows: a failed snapshot, a failed relay call
     * @param callable(array<string, mixed>): ?string|null $clientIp the visitor's address from the server parameters
     *                                                      (`$_SERVER`). Default `REMOTE_ADDR`: behind a load balancer or a
     *                                                      CDN, read the header it sets
     * @param callable(float): void|null   $sleep           waits between retries. For tests
     */
    public function __construct(
        private readonly string $secretKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly ?string $relayTarget = null,
        private readonly ?string $relayPath = null,
        private readonly array $cookieNames = [],
        private readonly float $timeout = 10.0,
        private readonly float $identityTimeout = 2.0,
        private readonly int $maxRetries = 2,
        private readonly ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        private readonly ?ResponseFactoryInterface $responseFactory = null,
        private readonly ?CacheInterface $cache = null,
        private readonly int $configTtl = 300,
        ?LoggerInterface $logger = null,
        ?callable $clientIp = null,
        ?callable $sleep = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
        $this->logger = $logger ?? new NullLogger();
        $this->clientIp = $clientIp === null ? null : \Closure::fromCallable($clientIp);
        $this->sleep = \Closure::fromCallable($sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        });
    }

    /**
     * Sends an order: when it is created, and again whenever it changes. Safe to repeat, Metrion
     * reports each order once.
     *
     * @param array<string, mixed> $order the order (spec/events/v1/order.schema.json) with its `order_id`,
     *                                    and the customer's raw data under `customer`
     * @return array{order_id: string, result: string, event?: string, warnings: list<string>}
     * @throws MetrionException
     */
    public function trackOrder(array $order): array
    {
        $order = $this->prepare($order);
        if (($order['order_id'] ?? '') === '') {
            throw new \InvalidArgumentException('trackOrder() needs an order_id.');
        }
        return $this->request('PUT', '/v1/orders/' . rawurlencode($order['order_id']), $order);
    }

    /**
     * Cancels, refunds or reinstates an order Metrion has seen.
     *
     * @param array<string, mixed> $change `status` (cancelled, refunded, reinstated), `refund_amount` with a refund,
     *                                     and optionally `reason`, `previous_status`, `occurred_at`
     * @return array{order_id: string, result: string, event?: string, warnings: list<string>}
     * @throws MetrionException
     */
    public function updateOrderStatus(string|int $orderId, array $change): array
    {
        if ((string) $orderId === '') {
            throw new \InvalidArgumentException('updateOrderStatus() needs an order id.');
        }
        return $this->request('POST', '/v1/orders/' . rawurlencode((string) $orderId) . '/status', self::dates($change));
    }

    /**
     * Sends many orders, for reconciliation: run it on a schedule over the orders of the last few
     * days. Orders Metrion already reported produce nothing, missed ones are reported.
     *
     * Returns one result per order, in the order they came: the API's result, or
     * `['order_id' => ..., 'error' => ['code' => ..., 'message' => ...]]`. One bad order or one
     * failed call does not stop the rest. Only a refused key does: nothing after it can work.
     *
     * @param iterable<array<string, mixed>> $orders as for trackOrder()
     * @return list<array<string, mixed>>
     * @throws AuthenticationException
     */
    public function syncOrders(iterable $orders): array
    {
        $results = [];
        $batch = [];
        $send = function () use (&$results, &$batch): void {
            if ($batch === []) {
                return;
            }
            try {
                $answer = $this->request('POST', '/v1/orders/batch', ['orders' => $batch])['results'] ?? null;
                if (!is_array($answer) || count($answer) !== count($batch)) {
                    throw new MetrionException('The batch answer does not have one result per order.');
                }
                array_push($results, ...$answer);
            } catch (AuthenticationException $e) {
                throw $e;
            } catch (MetrionException $e) {
                $error = ['code' => $e instanceof ApiException ? $e->errorCode : 'request_failed', 'message' => $e->getMessage()];
                foreach ($batch as $order) {
                    $results[] = ['order_id' => $order['order_id'], 'error' => $error];
                }
            }
            $batch = [];
        };

        foreach ($orders as $order) {
            $order = $this->prepare($order);
            if (($order['order_id'] ?? '') === '') {
                // Kept in its place among the results, so what was sent before it goes first.
                $send();
                $results[] = ['order_id' => '', 'error' => ['code' => 'validation_failed', 'message' => 'The order has no order_id.']];
                continue;
            }
            $batch[] = $order;
            if (count($batch) === self::BATCH_SIZE) {
                $send();
            }
        }
        $send();
        return $results;
    }

    /**
     * Sends a server-side event that is not an order, for example a subscription renewal.
     *
     * @param array<string, mixed> $event spec/events/v1/server-event.schema.json. An `event_id` is made when
     *                                    left out. The customer's raw data may go under `customer`
     * @return array{warnings: list<string>}
     * @throws MetrionException
     */
    public function track(array $event): array
    {
        // Made before the first attempt, so a retry is the same event and not a second one.
        $event['event_id'] ??= bin2hex(random_bytes(16));
        return $this->request('POST', '/v1/events', $this->prepare($event));
    }

    /**
     * What Metrion knows about the installation: its cookie names, the hashes its destinations
     * use, and where the relay forwards to. Cached for a few minutes.
     *
     * @return array<string, mixed>
     * @throws MetrionException
     */
    public function config(): array
    {
        if ($this->configInMemory !== null && $this->configInMemory[1] > time()) {
            return $this->configInMemory[0];
        }

        $key = 'metrion.config.' . substr(hash('sha256', $this->baseUrl . '|' . $this->secretKey), 0, 16);
        $config = null;
        try {
            $config = $this->cache?->get($key);
        } catch (\Throwable) {
            // A broken cache must not take the SDK down with it: ask the API.
        }
        if (!is_array($config)) {
            $config = $this->request('GET', '/v1/config');
            try {
                $this->cache?->set($key, $config, $this->configTtl);
            } catch (\Throwable) {
            }
        }
        $this->configInMemory = [$config, time() + $this->configTtl];
        return $config;
    }

    /**
     * The identity token of the visitor who makes this request: call it in the checkout request
     * and send the token with the order (`identity`), or put it in the payment's metadata.
     * Null when the request has no Metrion cookies.
     *
     * It also tells Metrion what the cookies say about the visitor (consent, click ids, session),
     * so the order can be completed with it. That call has a short timeout and never throws:
     * a checkout must not fail on tracking.
     *
     * @param ServerRequestInterface|SymfonyRequest $request a PSR-7 request, or the request of Laravel or Symfony
     */
    public function identity(ServerRequestInterface|SymfonyRequest $request): ?string
    {
        // The Cookie header, not the parsed cookies: a framework that encrypts its own cookies
        // (Laravel) blanks the ones it cannot decrypt, and Metrion's are not encrypted.
        if ($request instanceof ServerRequestInterface) {
            $header = $request->getHeaderLine('Cookie');
            return $this->identityFor(
                $header !== '' ? Cookies::parseHeader($header) : $request->getCookieParams(),
                $this->visitorIp($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
            );
        }
        $header = (string) $request->headers->get('Cookie');
        return $this->identityFor(
            $header !== '' ? Cookies::parseHeader($header) : $request->cookies->all(),
            // Honours the application's trusted proxies.
            (string) $request->getClientIp(),
            (string) $request->headers->get('User-Agent'),
        );
    }

    /**
     * identity() for sites without a request object.
     *
     * @param array<string, mixed>|null $cookies default `$_COOKIE`
     * @param array<string, mixed>|null $server  default `$_SERVER`
     */
    public function identityFromGlobals(?array $cookies = null, ?array $server = null): ?string
    {
        $server ??= $_SERVER;
        $userAgent = $server['HTTP_USER_AGENT'] ?? '';
        return $this->identityFor($cookies ?? $_COOKIE, $this->visitorIp($server), is_string($userAgent) ? $userAgent : '');
    }

    /** The handler for the same-origin endpoint: `relay()->handle($request)` or `relay()->handleGlobals()`. */
    public function relay(): Relay
    {
        return $this->relay ??= new Relay(
            // An empty value (an unset environment variable) is no value.
            target: ($this->relayTarget ?: null) ?? fn (): string => $this->relayConfig('target')
                ?? throw new MetrionException('Metrion has no relay target for this installation yet: set up the endpoint in the Metrion platform, or pass relayTarget.'),
            path: ($this->relayPath ?: null) ?? fn (): ?string => $this->relayConfig('path'),
            cookieNames: $this->cookieNames,
            // What is not given the relay finds itself, when a request needs it.
            httpClient: $this->httpClient,
            requestFactory: $this->requestFactory,
            streamFactory: $this->streamFactory,
            responseFactory: $this->responseFactory,
            logger: $this->logger,
            clientIp: $this->clientIp,
            timeout: $this->timeout,
        );
    }

    private function relayConfig(string $key): ?string
    {
        $value = $this->config()['relay'][$key] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $cookies */
    private function identityFor(array $cookies, string $clientIp, string $userAgent): ?string
    {
        $token = Identity::fromCookies($cookies, $this->cookieNames);
        if ($token === null) {
            return null;
        }

        try {
            $snapshot = Identity::snapshot($cookies, $this->cookieNames);
            if ($snapshot !== null) {
                if (filter_var($clientIp, \FILTER_VALIDATE_IP) !== false) {
                    $snapshot['client_ip'] = $clientIp;
                }
                if ($userAgent !== '') {
                    $snapshot['user_agent'] = mb_strcut($userAgent, 0, 1024, 'UTF-8');
                }
                // identity() may be called more than once in a request: the same snapshot goes out
                // once. Only the last one is remembered, so a long-running worker does not grow,
                // and a visitor whose cookies changed is sent again.
                $fingerprint = hash('sha256', serialize($snapshot));
                if ($fingerprint !== $this->lastSnapshot) {
                    $this->lastSnapshot = $fingerprint;
                    $this->request('POST', '/v1/identity', $snapshot, quick: true);
                }
            }
        } catch (\Throwable $e) {
            // The token is still good without the snapshot: the order then misses click ids and consent.
            $this->logger->warning('Metrion: the identity snapshot was not stored.', ['error' => $e->getMessage()]);
        }
        return $token;
    }

    /** @param array<string, mixed> $server */
    private function visitorIp(array $server): string
    {
        $ip = $this->clientIp !== null ? ($this->clientIp)($server) : ($server['REMOTE_ADDR'] ?? '');
        return is_string($ip) ? $ip : '';
    }

    /**
     * Makes a payload ready to send: the customer hashed, dates as text, the order id as a string.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function prepare(array $payload): array
    {
        $customer = is_array($payload['customer'] ?? null) ? $payload['customer'] : [];
        $userData = is_array($payload['user_data'] ?? null) ? $payload['user_data'] : [];
        unset($payload['customer'], $payload['user_data']);
        // A field that is null is a field that is not there: a checkout without an identity token
        // passes `'identity' => null`, and the API takes a missing field, not a null.
        $payload = array_filter($payload, static fn (mixed $value): bool => $value !== null);

        $ignored = array_diff(array_keys($customer), Hashing::RAW_KEYS, Hashing::PLAIN_KEYS);
        if ($ignored !== []) {
            // Names only: the values may be personal data.
            $this->logger->warning('Metrion: unknown customer fields were left out.', ['fields' => array_values($ignored)]);
        }

        $userData = Hashing::buildUserData($customer, $userData);
        if ($userData !== []) {
            $payload['user_data'] = $userData;
        }
        if (is_int($payload['order_id'] ?? null)) {
            $payload['order_id'] = (string) $payload['order_id'];
        }
        return self::dates($payload);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function dates(array $value): array
    {
        foreach ($value as $key => $item) {
            if ($item instanceof \DateTimeInterface) {
                $value[$key] = $item->format(\DATE_ATOM);
            } elseif (is_array($item)) {
                $value[$key] = self::dates($item);
            }
        }
        return $value;
    }

    /**
     * One API call. Retried with a growing, randomised wait after a network error, a 429 (the
     * API's Retry-After is honoured) and a 5xx. Every call of this API is safe to repeat. Another
     * 4xx is thrown at once: sending the same request again gives the same answer.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, bool $quick = false): array
    {
        if ($this->secretKey === '') {
            throw new MetrionException('Metrion has no secret key. Pass the installation\'s secret API key (in Laravel: METRION_SECRET_KEY).');
        }

        $request = $this->requestFactory()->createRequest($method, $this->baseUrl . $path)
            ->withHeader('Authorization', 'Bearer ' . $this->secretKey)
            ->withHeader('Metrion-Sdk', 'php/' . self::VERSION)
            ->withHeader('User-Agent', 'metrion-php/' . self::VERSION)
            ->withHeader('Accept', 'application/json');
        if ($body !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory()->createStream(json_encode($body, self::JSON_FLAGS)));
        }

        // The quick call runs inside a checkout request: one short attempt.
        $client = $this->client($quick ? $this->identityTimeout : $this->timeout);
        $attempts = $quick ? 1 : $this->maxRetries + 1;

        for ($attempt = 1; ; $attempt++) {
            $wait = null;
            try {
                $response = $client->sendRequest($request);
                $status = $response->getStatusCode();
                $content = (string) $response->getBody();
                if ($status >= 200 && $status < 300) {
                    $decoded = json_decode($content, true);
                    return is_array($decoded) ? $decoded : [];
                }

                $retryAfter = $response->getHeaderLine('Retry-After');
                $retryAfter = ctype_digit($retryAfter) ? (int) $retryAfter : null;
                $error = ApiException::fromResponse($status, $content, $retryAfter);
                if ($status !== 429 && $status < 500) {
                    throw $error;
                }
                // A long wait is not worth holding a request for: cap it, the caller can come back.
                $wait = $status === 429 && $retryAfter !== null ? (float) min($retryAfter, 30) : null;
            } catch (ClientExceptionInterface $e) {
                $error = new TransportException('Metrion could not be reached: ' . $e->getMessage(), 0, $e);
            }

            if ($attempt >= $attempts) {
                throw $error;
            }
            // 0.5s, 1s, 2s ... up to 8s, each between half and all of it so clients do not retry in step.
            ($this->sleep)($wait ?? min(8.0, 0.5 * 2 ** ($attempt - 1)) * (0.5 + mt_rand() / mt_getrandmax() / 2));
            if ($request->getBody()->isSeekable()) {
                $request->getBody()->rewind();
            }
        }
    }

    /**
     * The injected client, or one the SDK creates. Only a client it creates itself can be given
     * a timeout: PSR-18 has no way to set one.
     */
    private function client(float $timeout): ClientInterface
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }
        return $this->clients[(string) $timeout] ??= HttpClient::create($timeout);
    }

    private function requestFactory(): RequestFactoryInterface
    {
        return $this->requestFactory ??= Psr17FactoryDiscovery::findRequestFactory();
    }

    private function streamFactory(): StreamFactoryInterface
    {
        return $this->streamFactory ??= Psr17FactoryDiscovery::findStreamFactory();
    }
}
