---
title: onlineproxy-php-api
description: PHP 8.1+ client for the OnlineProxy API — buy mobile proxies, manage and rotate them. ext-curl, no runtime dependencies.
---

## Install

PHP 8.1 or newer with `ext-curl` and `ext-json`. No other runtime dependencies.

```bash [composer]
composer require on-org/onlineproxy-api
```

## Quick start

Check the balance, pick a tariff, buy a proxy, rotate its IP.

```php
use onOrg\OnlineProxyApi\OnlineProxy;

$client = new OnlineProxy(apiKey: getenv('ONLINEPROXY_KEY') ?: null);

echo 'balance: ', $client->client->balance()['balance'], " USD\n";

$filters = ['geoCountry' => ['DE'], 'type' => ['private']];
$tariff = $client->client->tariffs($filters)[0] ?? throw new RuntimeException('nothing on sale');

// The price must be the current tariff price; the balance is charged.
$proxy = $client->client->order(filters: $filters, period: $tariff['period'], price: $tariff['price']);
echo "{$proxy['protocol']}://{$proxy['login']}:{$proxy['password']}@{$proxy['host']}:{$proxy['port']}\n";

if ($proxy['rotate_ip_url'] !== null) {
    $client->client->rotate($proxy['rotate_ip_url']);
}
```

## Client options

All constructor parameters are optional; pass them by name.

```php
use onOrg\OnlineProxyApi\OnlineProxy;

$client = new OnlineProxy(
    apiKey: 'your-token',
    lang: 'en',
    timeout: 15.0,
);
```

| Option | Type | Default | Description |
|---|---|---|---|
| `apiKey` | `?string` | `null` | API token (`<id>\|<secret>`), sent as `Authorization: Bearer <apiKey>`, never in the URL. Not needed for `client->rotate`, `sale->catalog`, `sale->countries`. |
| `baseUrl` | `string` | `https://onlineproxy.io/api/` | API root; the client appends `client/v1/…` or `v1/…`. Trailing slash optional. |
| `lang` | `?string` | `null` | Language of server messages (`lang` query parameter), e.g. `en`, `ru`. Unset: the account language. |
| `timeout` | `float` | `30.0` | Per-request timeout, seconds. |
| `transport` | `?Transport` | `CurlTransport` | Sends the HTTP request; a fake in tests. |

Every request sends `Accept: application/json` and `User-Agent: onlineproxy-php-api/<version>`.

Sections: [`$client->client`](/client) (Client API: buy one proxy, manage, rotate), [`$client->sale`](/sale) (catalog, pools, batch and deferred purchases), [`$client->orders`](/orders) (bought orders), [`$client->account`](/account) (balances, config). Offline testing: [MockOnlineProxy](/testing).

Results are arrays with the server's snake_case keys; their shapes are declared as PHPStan types on each section class (`ClientApi`, `SaleApi`, `OrdersApi`, `AccountApi`), so PHPStan and IDEs know every key. Money is a decimal string (`'2.50'`), never a float — except the `account->payment()` amounts and `account->fee()['percent']`, which the server sends as numbers (`int|float`); dates are ISO-8601 strings. The `{"data": …}` wrapper of the `v1` API is removed, except for the paginated `orders->list()`. The lists of `client->filters()` are always lists (the server may send objects with numeric keys).

Inputs are camelCase: filters are arrays `['geoCountry' => [...], 'geoRegion' => [...], 'geoCity' => [...], 'geoOperator' => [...], 'type' => [...], 'protocol' => [...]]` (lists; empty or absent = any), plus `'cityRotation' => bool` for purchases. An unknown key, a wrong value type or an id below 1 throws `InvalidArgumentException` before any request.

### Transport

`Transport` is one method: `send(string $method, string $url, array $headers, ?string $body, float $timeout): Response` (`Response` has `status`, `body` and `headers` with lowercase names). It throws `TransportError` only when no response arrived. The default `CurlTransport` takes extra `CURLOPT_*` options, e.g. an outgoing proxy:

```php
use onOrg\OnlineProxyApi\OnlineProxy;
use onOrg\OnlineProxyApi\Transport\CurlTransport;

$client = new OnlineProxy(
    apiKey: 'your-token',
    transport: new CurlTransport([CURLOPT_PROXY => 'http://127.0.0.1:3128']),
);
```

## Error handling

Every error extends `onOrg\OnlineProxyApi\Exception\OnlineProxyError` (a `RuntimeException`). Branch on the class or `status`, never on the message: it is localized.

| Class | When | Fields |
|---|---|---|
| `ApiError` | Any error answer: 400 business refusals, 500, and HTTP 200 `{"error": "…"}` (billing errors of `sale->orderMany`, `sale->batchOrder`, `account->checkBalance`). | `status`, `getMessage()`, `errors`, `body` |
| `AuthError` | 401 (missing or wrong token, API access disabled, IP not allowed) or 403 (another account's resource). Subclass of `ApiError`. | as `ApiError` |
| `BannedError` | 456: the account is banned. Subclass of `ApiError`. | as `ApiError` |
| `NotFoundError` | 404: unknown id. Subclass of `ApiError`. | as `ApiError` |
| `ValidationError` | 422; `errors` maps a field path (`filters.type`) to messages. Subclass of `ApiError`. | as `ApiError` |
| `RateLimitError` | 429: rate limit (60/min Client API, 120/min `v1`) or a per-proxy cooldown. Subclass of `ApiError`. | `retryAfter` (seconds, `null` without `Retry-After`) |
| `TransportError` | Network error, request timeout, or a body that is not JSON. | `status` (`null` without a response), `body` (first 500 chars) |

```php
use onOrg\OnlineProxyApi\Exception\RateLimitError;
use onOrg\OnlineProxyApi\Exception\ValidationError;

try {
    $client->orders->rotate(3122);
} catch (RateLimitError $e) {
    echo 'retry in ', $e->retryAfter ?? 60, " s\n";
} catch (ValidationError $e) {
    print_r($e->errors);
}
```
