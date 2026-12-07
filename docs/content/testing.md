---
title: Testing
description: Test your integration offline with MockOnlineProxy — no network, token or money.
navigation:
  order: 5
---

`onOrg\OnlineProxyApi\Mock\MockOnlineProxy` is an in-process fake of the OnlineProxy API that ships with the package. It is a `Transport` that answers like the real backend — same shapes, same statuses and messages, `Retry-After` on cooldowns — and keeps a balance, offers, orders and their rotation times. Your code talks to a normal `OnlineProxy` client, so nothing in it changes for tests. It is deterministic: ids, logins, ports and rotation tokens come from a counter, and time stands still until you call `advanceClock`.

## Setup

```php
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;

$mock = new MockOnlineProxy(balance: '10.00');
$client = $mock->client(); // an OnlineProxy wired to the mock
```

```php
public function __construct(string $apiKey = 'mock-key', string $balance = '100.00', ?array $offers = null, \DateTimeInterface|string|null $clock = null)
```

| Option | Default | Description |
|---|---|---|
| `apiKey` | `'mock-key'` | Token the mock accepts. `$mock->client()` uses it; `$mock->client(apiKey: 'x')` tests a wrong one (401). |
| `balance` | `'100.00'` | Starting balance, USD, a decimal string. |
| `offers` | DE private and US shared, see below | What is on sale; replaces the defaults. |
| `clock` | `2026-01-01T00:00:00Z` | Start of the mock clock; it moves only with `advanceClock`. |

`MockOffer`: `['country' => 'DE', 'type' => 'private'|'shared', 'operator' => …, 'city' => …, 'region' => … (optional), 'protocol' => ['http', 'socks5'], 'prices' => [1 => '2.50', 7 => '12.00'], 'stock' => 5, 'cityRotation' => bool (optional)]`. Defaults:

| country | type | operator / city | prices (1 / 7 / 30 days) | stock | city rotation |
|---|---|---|---|---|---|
| `DE` | `private` | Vodafone / Berlin | `2.50` / `12.00` / `40.00` | 5 | yes |
| `US` | `shared` | Verizon / New York | `0.90` / `5.00` / `18.00` | 5 | no |

`$mock->client()` takes the usual [client options](/#client-options) except `transport`. To build the client yourself, pass `$mock->transport`; any `baseUrl` works:

```php
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;
use onOrg\OnlineProxyApi\OnlineProxy;

$mock = new MockOnlineProxy();
$client = new OnlineProxy(apiKey: 'mock-key', transport: $mock->transport);
```

## A full example

Buy a proxy, rotate its IP, hit the 120-second cooldown, move the clock, rotate again. No sleeping: the cooldown follows the mock clock.

```php
use onOrg\OnlineProxyApi\Exception\RateLimitError;
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;
use PHPUnit\Framework\TestCase;

final class RotationTest extends TestCase
{
    public function testRotatesWaitsOutTheCooldownRotatesAgain(): void
    {
        $mock = new MockOnlineProxy(balance: '10.00');
        $client = $mock->client();

        $tariff = $client->client->tariffs(['geoCountry' => ['DE']])[0];
        $proxy = $client->client->order(filters: ['geoCountry' => ['DE']], period: $tariff['period'], price: $tariff['price']);
        self::assertSame('7.50', $mock->balance());

        $url = (string) $proxy['rotate_ip_url'];
        $client->client->rotate($url);
        try {
            $client->client->rotate($url);
            self::fail('expected the cooldown');
        } catch (RateLimitError $e) {
            self::assertSame(120, $e->retryAfter);
        }

        $mock->advanceClock(120);
        self::assertTrue($client->client->rotate($url));
    }
}
```

## Errors

`failNext($status, $body = null, $path = null)` makes the next request (or the next one to `$path`, relative to `/api/`) answer that status. Without a body it sends the server's default: `{"message": "Unauthenticated."}` for 401, `Too Many Attempts.` plus `Retry-After: 60` for 429, `Banned` for 456, `{message, errors: {}}` for 422. `failNext(200, ['error' => 'WARNING_LOW_BALANCE'])` reproduces the billing answer the server sends with HTTP 200. `failNextTransport($status = 502, $path = null)` makes the next request fail with a non-JSON body (`TransportError`).

```php
use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\BannedError;
use onOrg\OnlineProxyApi\Exception\TransportError;
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;

$mock = new MockOnlineProxy();
$client = $mock->client();

$mock->failNext(456);
try {
    $client->client->balance();
} catch (BannedError) {
}

$mock->failNext(200, ['error' => 'WARNING_LOW_BALANCE'], path: 'v1/sale/order');
try {
    $client->sale->orderMany(period: 1, price: '2.50');
} catch (ApiError $e) {
    assert($e->status === 200 && $e->getMessage() === 'WARNING_LOW_BALANCE');
}

$mock->failNextTransport(status: 503);
try {
    $client->client->balance();
} catch (TransportError) {
}

assert($client->client->balance() === ['balance' => '100.00']); // one-shot
```

The state produces the real errors too: 401 `Unauthenticated.` without a valid token, 404 `Order not found.` for an unknown id, 422 with `errors` for invalid parameters, 400 `No proxies available to order` for a wrong price or no stock, `Low Balance` / `Insufficient funds.` when the balance is short, `Order is not on sale` / `Proxy expired.` for an expired order, 429 with `Retry-After` on the rotation cooldowns (token 120 s, order 60 s, city 180 s). An unknown route answers an HTML 404, a wrong method 405.

## Inspecting requests

`$mock->requests()` lists every request received: `method`, `path` (relative to `/api/`), `query` (repeated keys such as `geo_country[]` as lists), `body` (decoded JSON, `null` without one), `headers` (lowercase names).

```php
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;

$mock = new MockOnlineProxy();
$mock->client()->client->tariffs(['geoCountry' => ['DE', 'US']]);

$request = $mock->requests()[0];
assert($request['method'] === 'GET' && $request['path'] === 'client/v1/tariffs');
assert($request['query'] === ['geo_country[]' => ['DE', 'US']]);
assert($request['headers']['authorization'] === 'Bearer mock-key');
```

## Control API

| Member | Description |
|---|---|
| `client(apiKey:, baseUrl:, lang:, timeout:)` | A normal `OnlineProxy` wired to the mock. |
| `transport` | The fake `Transport` (the mock itself). |
| `setBalance($amount)` / `balance()` | Set / read the balance, a decimal string. |
| `addOffer($offer)` | Put an offer on sale. |
| `setStock($country, $type, $n)` | Set the stock of an offer; throws `InvalidArgumentException` for an unknown one. |
| `advanceClock($seconds)` | Move time forward: cooldowns run down, orders expire. |
| `expire($orderId)` | The order ends now. |
| `failNext($status, $body, path:)` | The next request answers that status and body. |
| `failNextTransport($status, path:)` | The next request fails with a non-JSON body. |
| `orders()` | Copies of the bought orders, for assertions (times in Unix seconds, `price` in cents). |
| `requests()` | Log of the requests received. |
| `reset()` | Back to the constructor's state (balance, offers, clock). |

## What the mock does

- **Client API**: `filters` lists the values of offers in stock (`geo_country` arrives as an object with numeric keys when there are more than two countries, as on the server — the client normalizes it); `tariffs` gives the minimum price per period; `order` takes the exact minimum price, charges the balance and lowers the stock; `proxies` splits active and expired by the clock; `updateProxy` validates the frequencies; fingerprints work on private proxies only.
- **Sale**: `catalog`, `countries`, `pools` and `offer` are derived from the offers; `orderMany` buys at an exact pool price; `batchOrder` buys all `count` at once or answers 400; showcase purchases (`proxyId`) are not modelled (422 `The proxy_id is invalid.`); subscriptions and deferred orders are stored (deferred ones stay `new`: nothing links them to a top-up).
- **Orders**: paginated 15 per page with `links`/`meta`; `externalIp` is `192.0.2.<id mod 256>`; `vpnConfig` is a `text/plain` `config.ovpn`; `changeProtocol` switches protocol and port (at most twice); `recover` succeeds at once; `feedback` answers 201, then 200.
- **Account**: `payment` amounts are numbers, bonus `null`; `checkBalance` uses the money balance only; `periods` `[1, 7, 14, 30]`; `fee` 30 % / `0.30`.
- Not imitated: the global rate limits (60/120 per minute), bonuses, reboot intervals of recoveries, another account's resources (403).
