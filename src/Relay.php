<?php

declare(strict_types=1);

namespace Metrion;

use Http\Discovery\Psr17FactoryDiscovery;
use Metrion\Exception\MetrionException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The same-origin endpoint: answers on `https://shop.com/<path>/*` and forwards to Metrion, so
 * the script, the events and the cookies are first-party. It follows spec/EDGE.md, "What a relay
 * does":
 *
 * 1. `/<path>/<rest>?<query>` goes to `<target>/<rest>?<query>`, method and body intact, no
 *    redirects followed.
 * 2. Of the request's cookies only Metrion's five are forwarded. The shop's session cookie never
 *    reaches Metrion.
 * 3. The visitor's address goes along in `X-Metrion-Client-Ip` and `X-Forwarded-For`, the host
 *    the browser used in `X-Forwarded-Host`. What the incoming request claimed in those headers
 *    is not passed on.
 * 4. Of the other request headers only REQUEST_HEADERS are passed on.
 * 5. The answer goes back as it came: status, body and RESPONSE_HEADERS.
 *
 * Usually made by `Metrion::relay()`. It works on its own too, with only the target, for a site
 * that needs the endpoint and makes no API calls.
 */
final class Relay implements RequestHandlerInterface
{
    public const REQUEST_HEADERS = ['Content-Type', 'User-Agent', 'Accept-Language', 'Origin', 'Referer', 'If-None-Match'];
    public const RESPONSE_HEADERS = ['Content-Type', 'Cache-Control', 'ETag', 'Set-Cookie'];

    private readonly LoggerInterface $logger;

    /**
     * @param string|\Closure(): string       $target      the base at Metrion: `https://edge.getmetrion.com/p/<proxy key>`.
     *                                                     The proxy key is a secret: keep it out of pages and logs
     * @param string|\Closure(): ?string|null $path        the path on the shop's own domain, for example `x7k2`
     * @param array<string, string>           $cookieNames `user`, `session`, `consent`, `click_ids`, when the installation renamed them
     * @param (\Closure(array<string, mixed>): ?string)|null $clientIp the visitor's address from the server parameters. Default `REMOTE_ADDR`
     */
    public function __construct(
        private readonly string|\Closure $target,
        private readonly string|\Closure|null $path = null,
        private readonly array $cookieNames = [],
        private ?ClientInterface $httpClient = null,
        private ?RequestFactoryInterface $requestFactory = null,
        private ?StreamFactoryInterface $streamFactory = null,
        private ?ResponseFactoryInterface $responseFactory = null,
        ?LoggerInterface $logger = null,
        private readonly ?\Closure $clientIp = null,
        private readonly float $timeout = 10.0,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /** For a PSR-7 application: use it as the handler of the route `/<path>/{rest}`, GET and POST. */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['cookie' => $request->getHeaderLine('Cookie')];
        foreach (self::REQUEST_HEADERS as $name) {
            $headers[strtolower($name)] = $request->getHeaderLine($name);
        }

        $answer = $this->forward(
            $request->getMethod(),
            $this->rest($request->getUri()->getPath()),
            $request->getUri()->getQuery(),
            $headers,
            (string) $request->getBody(),
            $this->visitorIp($request->getServerParams()),
            $request->getHeaderLine('Host') ?: $request->getUri()->getHost(),
        );

        $this->responseFactory ??= Psr17FactoryDiscovery::findResponseFactory();
        $this->streamFactory ??= Psr17FactoryDiscovery::findStreamFactory();
        $response = $this->responseFactory->createResponse($answer['status'])
            ->withBody($this->streamFactory->createStream($answer['body']));
        foreach ($answer['headers'] as $name => $values) {
            $response = $response->withHeader($name, $values);
        }
        return $response;
    }

    /**
     * For a site without a request object: reads the request from PHP's superglobals and sends
     * the answer. Call it from the script that `/<path>/*` is routed to, before any output.
     */
    public function handleGlobals(): void
    {
        $server = $_SERVER;
        [$path, $query] = explode('?', (string) ($server['REQUEST_URI'] ?? '/'), 2) + [1 => ''];
        $headers = ['cookie' => $server['HTTP_COOKIE'] ?? '', 'content-type' => $server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? ''];
        foreach (self::REQUEST_HEADERS as $name) {
            $headers[strtolower($name)] ??= $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '';
        }

        $answer = $this->forward(
            (string) ($server['REQUEST_METHOD'] ?? 'GET'),
            $this->rest($path),
            $query,
            $headers,
            (string) file_get_contents('php://input'),
            $this->visitorIp($server),
            (string) ($server['HTTP_HOST'] ?? ''),
        );

        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $values) {
            foreach ($values as $index => $value) {
                // Every Set-Cookie is its own header line.
                header($name . ': ' . $value, $index === 0);
            }
        }
        echo $answer['body'];
    }

    /**
     * The relay itself, free of any request type. For glue code: a framework's own controller
     * calls this and builds its own response.
     *
     * @param string                $rest     what follows `/<path>/` in the request path, for example `e`. Null: not a relay path
     * @param string                $query    the query string as it arrived, without the `?`
     * @param array<string, string> $headers  the request's headers, names in lowercase. Only `cookie` and REQUEST_HEADERS are read
     * @param string                $clientIp the visitor's address as this server knows it, never as the request claims it
     * @param string                $host     the host the browser used
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    public function forward(string $method, ?string $rest, string $query, array $headers, string $body, string $clientIp, string $host): array
    {
        $method = strtoupper($method);
        if ($method !== 'GET' && $method !== 'POST') {
            return self::error(405, 'method_not_allowed', 'The Metrion endpoint takes GET and POST.');
        }
        // The rest is a route of Metrion's edge (`s`, `e`, ...). Nothing that could climb out of
        // the installation's own base at Metrion is forwarded.
        if ($rest === null || preg_match('#^[A-Za-z0-9._~/-]*$#D', $rest) !== 1 || str_contains($rest, '..')) {
            return self::error(404, 'unknown_endpoint', 'Not a Metrion endpoint.');
        }

        try {
            $target = rtrim($this->target instanceof \Closure ? ($this->target)() : $this->target, '/');
            $this->requestFactory ??= Psr17FactoryDiscovery::findRequestFactory();
            $request = $this->requestFactory->createRequest($method, $target . '/' . ltrim($rest, '/') . ($query === '' ? '' : '?' . $query));

            foreach (self::REQUEST_HEADERS as $name) {
                if (($headers[strtolower($name)] ?? '') !== '') {
                    $request = $request->withHeader($name, $headers[strtolower($name)]);
                }
            }
            $cookies = Cookies::filterHeader($headers['cookie'] ?? '', $this->cookieNames);
            if ($cookies !== '') {
                $request = $request->withHeader('Cookie', $cookies);
            }
            if (filter_var($clientIp, \FILTER_VALIDATE_IP) !== false) {
                // Metrion reads its own header: proxies on the way add to X-Forwarded-For.
                $request = $request->withHeader('X-Metrion-Client-Ip', $clientIp)->withHeader('X-Forwarded-For', $clientIp);
            }
            if ($host !== '') {
                $request = $request->withHeader('X-Forwarded-Host', $host);
            }
            if ($body !== '') {
                $this->streamFactory ??= Psr17FactoryDiscovery::findStreamFactory();
                $request = $request->withBody($this->streamFactory->createStream($body));
            }

            $this->httpClient ??= HttpClient::create($this->timeout);
            $response = $this->httpClient->sendRequest($request);
        } catch (\Throwable $e) {
            // Of an HTTP client's exception the class only: its message has the URL, and the URL has the proxy key.
            $this->logger->warning('Metrion: the relay could not reach Metrion.', [
                'exception' => $e::class,
                'error' => $e instanceof MetrionException ? $e->getMessage() : null,
            ]);
            return self::error(502, 'relay_failed', 'The relay could not reach Metrion.');
        }

        $answer = ['status' => $response->getStatusCode(), 'headers' => [], 'body' => (string) $response->getBody()];
        foreach (self::RESPONSE_HEADERS as $name) {
            if ($response->hasHeader($name)) {
                $answer['headers'][$name] = array_values($response->getHeader($name));
            }
        }
        return $answer;
    }

    /** What follows `/<path>/` in a request path, or null when the path is not the relay's. */
    private function rest(string $requestPath): ?string
    {
        try {
            $path = $this->path instanceof \Closure ? ($this->path)() : $this->path;
        } catch (\Throwable) {
            // The config could not be read. forward() will fail on the target and answer 502.
            $path = null;
        }
        if ($path === null || trim($path, '/') === '') {
            // No path known: every route of Metrion's edge is one segment, so the last one is it.
            return basename($requestPath);
        }
        $prefix = '/' . trim($path, '/') . '/';
        $at = strpos($requestPath, $prefix);
        return $at === false ? null : substr($requestPath, $at + strlen($prefix));
    }

    /** @param array<string, mixed> $server */
    private function visitorIp(array $server): string
    {
        $ip = $this->clientIp !== null ? ($this->clientIp)($server) : ($server['REMOTE_ADDR'] ?? '');
        return is_string($ip) ? $ip : '';
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string} */
    private static function error(int $status, string $code, string $message): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => ['application/json'], 'Cache-Control' => ['no-store']],
            'body' => (string) json_encode(['error' => ['code' => $code, 'message' => $message]]),
        ];
    }
}
