# Metrion PHP SDK

Server-side tracking for shops that run [Metrion](https://getmetrion.com) with a custom setup
instead of a plugin. The SDK does four things from your own backend:

- **Orders:** send an order when it is placed, a status change when it is cancelled or refunded,
  and the orders of the last days on a schedule so none is missed.
- **Hashing:** the customer's e-mail address, phone number, name and address are normalised and
  hashed (SHA-256) in your process. Raw personal data never leaves your server.
- **Identity:** one call in the checkout request gives the token that links the order to the
  visitor, their consent and the ad click that brought them.
- **Relay:** the route on your own domain that serves Metrion's script and takes its events, so
  both are first-party.

Works in any PHP 8.1+ application. Laravel gets a service provider, a facade and the relay route
out of the box.

## Install

```sh
composer require metrion/metrion-php
```

The SDK talks HTTP through any [PSR-18](https://www.php-fig.org/psr/psr-18/) client and finds
the one your project has. A project without one:

```sh
composer require metrion/metrion-php guzzlehttp/guzzle
```

You need a **secret API key** of your installation: Metrion platform → the installation →
API keys. It belongs on the server only, never in a page or an app.

## Orders

```php
$metrion = new Metrion\Metrion('mtr_sk_...');

$metrion->trackOrder([
    'order_id' => $order->id,
    'identity' => $order->metrion_identity,   // see "Identity" below
    'value' => 121.00,                        // what the customer pays, VAT and shipping included
    'value_excl_vat' => 100.00,
    'tax' => 21.00,
    'shipping_incl_vat' => 6.05,
    'shipping_excl_vat' => 5.00,
    'currency' => 'EUR',
    'payment_confirmed' => true,
    'created_at' => $order->created_at,       // a DateTime or an ISO 8601 string
    'items' => [
        ['item_id' => 'SKU-1', 'item_name' => 'Linen shirt', 'price' => 95.00, 'quantity' => 1],
    ],
    'coupons' => [['code' => 'WELCOME10', 'discount' => 10.00]],
    'customer' => [                           // raw: hashed before it is sent
        'email' => $order->email,
        'phone' => $order->phone,
        'first_name' => $order->first_name,
        'last_name' => $order->last_name,
        'street_address' => $order->street,
        'postal_code' => $order->postal_code,
        'city' => $order->city,
        'country_code' => 'NL',
        'customer_id' => $order->customer_id,
        'order_count' => 3,
    ],
]);
```

The fields are the API's own, in snake_case: the same names in every Metrion SDK and in the
docs. `value`, `currency` and `items` are required, the rest makes the data more complete. The
answer says what happened and what was missing:

```php
['order_id' => '1001', 'result' => 'sent', 'event' => 'purchase', 'warnings' => ['missing:identity']]
```

**Sending an order twice is safe.** Metrion knows what it reported for an order id. So call
`trackOrder()` when the order is created and again when it changes (paid, items changed).

```php
// Cancelled, refunded (the amount refunded so far) or valid again.
$metrion->updateOrderStatus($order->id, ['status' => 'cancelled']);
$metrion->updateOrderStatus($order->id, ['status' => 'refunded', 'refund_amount' => 25.00]);
$metrion->updateOrderStatus($order->id, ['status' => 'reinstated']);

// On a schedule: the orders of the last few days. Orders Metrion has are skipped, missed ones
// are reported. Any iterable works, a generator too. Sent in batches of 100.
$results = $metrion->syncOrders($ordersOfTheLastThreeDays);
foreach ($results as $result) {
    if (isset($result['error'])) {
        error_log("Metrion: order {$result['order_id']}: {$result['error']['message']}");
    }
}

// Another server-side event. `purchase` is refused here: orders go through trackOrder().
$metrion->track(['event_name' => 'subscription_renewed', 'identity' => $token, 'data' => ['plan' => 'pro']]);
```

## The customer's data

Everything under `customer` is raw, as your shop has it. Before the request is built the SDK
turns it into the API's `user_data`:

| `customer` field | Sent as |
| --- | --- |
| `email` | Three hashes: `email`, `email_google`, `email_microsoft` (the platforms normalise differently) |
| `phone` | `phone` (E.164 with `+`) and `phone_digits`. `country_code` completes a national number |
| `first_name`, `last_name` | A hash each, plus the `_google` variants |
| `street_address` | A hash |
| `customer_id` | Plain, and as the hash `customer_id_sha256` |
| `postal_code`, `city`, `state_code`, `country_code`, `order_count`, `total_spent`, `registered_at`, `last_order_at` | Plain |

A field the SDK does not know is left out (and named in the log), because it cannot tell whether
it is personal data. To hash without sending: `Metrion\Hashing::hashUserData($customer)`.

The normalisation is the same in every Metrion plugin and SDK, checked against one shared set
of test vectors, so a customer hashes the same wherever the order comes from.

## Identity

An order sent from your server has no browser, so nothing says which visitor placed it. The
identity token does. In the request that starts the checkout or places the order:

```php
$token = $metrion->identity($request);          // PSR-7, Laravel or Symfony request
$token = $metrion->identityFromGlobals();       // plain PHP: reads $_COOKIE and $_SERVER
```

Store the token with the order and send it as `identity` in `trackOrder()`. With a payment
provider connected to Metrion, put it in the payment's metadata instead.

The token is `m1.<user id>.<session id>`, read from Metrion's first-party cookies. It is `null`
for a visitor without those cookies (no consent, or the script is not on the page): send the
order anyway.

`identity()` also tells Metrion what the cookies say about the visitor (consent, click ids,
session), so the order can be completed with it later. That call has a two second limit, is
tried once, and never throws: a checkout does not fail or wait on tracking. To get only the
token, without a call: `Metrion\Identity::fromCookies($_COOKIE)`.

## The relay

Metrion's script and its events go through a path on your own domain, for example
`https://shop.com/x7k2/…`. The relay is the handler behind that path. It forwards to Metrion
with only Metrion's own cookies (your session cookie never leaves your server), adds the
visitor's address, and passes Metrion's answer and its `Set-Cookie` headers back. The setup
wizard in the Metrion platform gives you the path and checks the result.

**Laravel:** set `METRION_RELAY_PATH=x7k2`. The route is registered for you (below).

**A PSR-7 application** (Slim, Mezzio, …): the relay is a PSR-15 request handler. Route
`/x7k2/{rest}` to it for GET and POST, outside any session or CSRF middleware:

```php
$app->map(['GET', 'POST'], '/x7k2/{rest:.*}', $metrion->relay());
```

**Plain PHP:** a script that everything under the path is routed to.

```php
// metrion-relay.php
require __DIR__ . '/vendor/autoload.php';

(new Metrion\Metrion(
    (string) getenv('METRION_SECRET_KEY'),
    relayPath: 'x7k2',
    relayTarget: (string) getenv('METRION_RELAY_TARGET'),   // https://edge.getmetrion.com/p/<proxy key>
))->relay()->handleGlobals();
```

A site that only needs the endpoint and makes no API calls can do without the secret key:
`(new Metrion\Relay(target: '…', path: 'x7k2'))->handleGlobals();`

```apache
# .htaccess
RewriteRule ^x7k2/ metrion-relay.php [L]
```

```nginx
location /x7k2/ { rewrite ^ /metrion-relay.php last; }
```

Three things to know:

- **The relay target** holds the installation's proxy key. Treat it like a password. Without
  `relayTarget` the SDK reads it from Metrion with the secret key. That is one extra call, so
  give the SDK a cache (`cache:`, any PSR-16 cache) or set the target. Laravel caches by itself.
- **Behind a load balancer or a CDN** the connection's address is not the visitor's. Tell the
  SDK where to find it, from a header your proxy sets and overwrites:

  ```php
  new Metrion\Metrion($key, clientIp: fn (array $server) => $server['HTTP_CF_CONNECTING_IP'] ?? $server['REMOTE_ADDR']);
  ```

  Laravel uses the application's trusted proxies.
- **Redirects are not followed, and requests time out,** when the SDK creates the HTTP client
  itself (Guzzle). A client you pass in keeps its own settings: switch redirects off on it.

## Laravel

The package is discovered automatically. In `.env`:

```dotenv
METRION_SECRET_KEY=mtr_sk_...
METRION_RELAY_PATH=x7k2
```

```php
use Metrion\Laravel\Facades\Metrion;

$token = Metrion::identity($request);              // in the checkout controller
Metrion::trackOrder([...]);                        // where the order is created
```

- `Metrion\Metrion` is a singleton in the container (also as `metrion`): inject it or use the
  facade. It uses the application's cache and log.
- The relay route `/<METRION_RELAY_PATH>/{any}` (GET and POST) is registered outside the `web`
  group: no session, no CSRF check, and Metrion's cookies are not encrypted. Do not add the
  path to a middleware group yourself.
- `identity()` reads the request's `Cookie` header, so it works in the `web` group although
  Laravel's cookie encryption blanks cookies it did not write.
- Optional: `METRION_RELAY_TARGET`, and `php artisan vendor:publish --tag=metrion-config` for
  `config/metrion.php` (cookie names, timeouts).
- Sending the order after the response keeps the checkout fast:

  ```php
  dispatch(fn () => Metrion::trackOrder($payload))->afterResponse();
  ```

## Options

```php
new Metrion\Metrion(
    secretKey: 'mtr_sk_...',
    baseUrl: 'https://api.getmetrion.com',
    relayTarget: null,          // https://edge.getmetrion.com/p/<proxy key>. Default: from config()
    relayPath: null,            // 'x7k2'. Default: from config()
    cookieNames: [],            // ['user' => ..., 'session' => ..., 'consent' => ..., 'click_ids' => ...],
                                // only when the installation renamed Metrion's cookies
    timeout: 10.0,              // seconds per API call (with the SDK's own client)
    identityTimeout: 2.0,       // seconds for the identity snapshot
    maxRetries: 2,              // extra attempts after a network error, a 429 or a 5xx
    httpClient: null,           // PSR-18
    requestFactory: null,       // PSR-17, as are streamFactory and responseFactory
    cache: null,                // PSR-16, for config()
    logger: null,               // PSR-3
    clientIp: null,             // fn (array $server): ?string
);
```

`$metrion->config()` returns what Metrion knows about the installation (cookie names, the
relay's target and path), cached for five minutes.

## Errors

API calls throw. All exceptions extend `Metrion\Exception\MetrionException`.

| Exception | When | Retried by the SDK |
| --- | --- | --- |
| `ValidationException` | 400, 409, 413: the request is wrong as sent. `$e->details` names the fields | No |
| `AuthenticationException` | 401 unknown or revoked key, 403 installation not active | No |
| `RateLimitException` | 429, still after the retries. `$e->retryAfter` in seconds | Yes |
| `ApiException` | Any other error answer (404 order not found, 5xx). Parent of the three above | 5xx only |
| `TransportException` | Metrion could not be reached | Yes |

An `ApiException` carries the API's error: `$e->statusCode`, `$e->errorCode` (stable, for
example `validation_failed`, `order_not_found`) and `$e->details` (`path` and `message` per
field).

```php
try {
    $metrion->trackOrder($payload);
} catch (Metrion\Exception\ValidationException $e) {
    report($e);                 // a bug in the payload: fix it, a retry will not help
} catch (Metrion\Exception\MetrionException $e) {
    // Metrion is unreachable or busy. Nothing is lost: send the order again later,
    // or let the scheduled syncOrders() pick it up.
}
```

Retries wait 0.5 s, 1 s, 2 s … (randomised), or as long as a `Retry-After` header says. Every
call is safe to repeat. `identity()` and the relay never throw: they log to the PSR-3 logger.

Tracking should not take an order down with it: call `trackOrder()` after the order is saved,
and catch `MetrionException`.

## License

MIT
