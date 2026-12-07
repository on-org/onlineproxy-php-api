---
title: Client API
description: Balance, tariffs, buying one proxy, managing and rotating proxies — $client->client.
navigation:
  order: 1
---

The Client API (`https://onlineproxy.io/api/client/v1`) is the minimal integration: check prices, buy one proxy, manage it. A proxy here is the same object as an order in [`$client->orders`](/orders): its `id` works there too.

`ProxyFilter`: `['geoCountry' => list<string>, 'geoRegion' => …, 'geoCity' => …, 'geoOperator' => …, 'type' => list<'private'|'shared'>, 'protocol' => list<'http'|'socks5'>]` — every key optional, lists, empty or absent = any value.

`Proxy`: `id, login, password, protocol, host, port, geo_country, geo_city, geo_operator, private, rotate_ip_url, rotate_ip_freq, rotate_ip_freq_options, city_rotation, rotate_city_freq, start_at, stop_at`. `login`/`password`/`geo_city`/`geo_operator` may be `null`; `rotate_ip_url` is `null` when the IP cannot be rotated on demand.

All methods can throw `AuthError` (401), `BannedError` (456), `RateLimitError` (429, 60 requests per minute) and `TransportError`.

## balance

Account balance in USD.

```php
/** @return array{balance: string} */
public function balance(): array
```

`balance` is a decimal string with 2 decimals, negative when below zero.

```php
$balance = $client->client->balance()['balance']; // '97.50'
```

## filters

Filter values of the proxies available for purchase under the given filters.

```php
public function filters(array $filter = []): array // AvailableFilters
```

`AvailableFilters`: `geo_country` (`list<string|null>`), `geo_region`, `geo_city` (`list<array{geo_city, geo_country}>`), `geo_operator` (`list<array{geo_operator, geo_country}>`), `type`, `protocol`. The server may send any list as an object with numeric keys (`{"0": "RU", "2": "BG"}`); the client always returns lists, in order.

```php
$cities = $client->client->filters(['geoCountry' => ['DE']])['geo_city'];
```

Errors: `ValidationError` for malformed filters.

## tariffs

Purchase periods under the filters with their current minimum price.

```php
/** @return list<array{period: int, price: string}> */
public function tariffs(array $filter = []): array
```

`[]` when nothing is available. Pass `period` and `price` unchanged to `order`.

```php
$tariffs = $client->client->tariffs(['geoCountry' => ['DE'], 'type' => ['private']]);
```

## order

Buys one proxy and charges the balance. Not idempotent: each call buys a new proxy.

```php
public function order(int $period, string $price, array $filters = []): array // Proxy
```

| Param | Type | Description |
|---|---|---|
| `period` | `int` | Days, a `period` of `tariffs()`. |
| `price` | `string` | Must equal the current `price` of that period for the same filters (higher too is refused). |
| `filters` | `OrderFilter` | `ProxyFilter` plus `'cityRotation' => bool` (`true` — only proxies with city rotation). Use the same filters as for `tariffs`. |

```php
$proxy = $client->client->order(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50');
```

Errors: `ApiError` 400 `No proxies available to order` (nothing matches, or the price is not the current one) or `Low Balance`; `ValidationError`.

## proxies

Your proxies, without pagination, in no guaranteed order.

```php
public function proxies(?bool $expired = null): array // list<Proxy>
```

Default: active proxies. `expired: true`: only finished ones (expired or refunded). Proxies of auto-renewal orders that have not started are in neither list.

```php
$active = $client->client->proxies();
$finished = $client->client->proxies(expired: true);
```

## proxy

One proxy, in any state.

```php
public function proxy(int $id): array // Proxy
```

```php
$proxy = $client->client->proxy(3122);
```

Errors: `NotFoundError`, `AuthError` 403 (another account's proxy).

## updateProxy

Changes the automatic IP and city rotation frequency. `0` disables it; `null` keeps the value.

```php
public function updateProxy(int $id, ?int $rotateIpFreq = null, ?int $rotateCityFreq = null): array // Proxy
```

| Param | Type | Description |
|---|---|---|
| `rotateIpFreq` | `?int` | Minutes, 0–60. Non-zero needs `rotate_ip_url`. |
| `rotateCityFreq` | `0\|2\|8\|12\|24\|null` | Hours. Non-zero needs `city_rotation`. |

```php
$proxy = $client->client->updateProxy(3122, rotateIpFreq: 5);
```

Errors: `ValidationError` (out of range, unsupported rotation), `ApiError` 400 `Proxy expired.`, `NotFoundError`.

## rotateCity

Queues a change of the proxy server within the same city. Once per 180 s per proxy.

```php
public function rotateCity(int $id): bool // true
```

```php
$client->client->rotateCity(3122);
```

Errors: `RateLimitError` (cooldown; `retryAfter` holds the seconds left), `ApiError` 400 (no city rotation, or not active).

## fingerprintProfiles

TCP-fingerprint profiles a private proxy supports, and the current one.

```php
/** @return array{profiles: list<string>, current: string|null} */
public function fingerprintProfiles(int $id): array
```

```php
['profiles' => $profiles, 'current' => $current] = $client->client->fingerprintProfiles(3122);
```

Errors: `ApiError` 400 `Provider doesn't support fingerprint.` (shared proxy or provider without fingerprints).

## setFingerprint

Sets the TCP-fingerprint profile, or resets it to the provider default with `null`.

```php
public function setFingerprint(int $id, ?string $value): bool // true
```

```php
$client->client->setFingerprint(3122, 'Windows 7');
$client->client->setFingerprint(3122, null);
```

Errors: `ValidationError` (`Invalid fingerprint value.`), `ApiError` 400 (not active, provider error).

## rotate

Queues an IP rotation of the proxy. Once per 120 s per proxy. Authorized by the proxy's rotation token, not by the API token: no `Authorization` header is sent.

```php
public function rotate(string $tokenOrUrl): bool // true
```

Pass the whole `rotate_ip_url` or its `token` value. Anyone with that URL can rotate the IP: keep it secret.

```php
$proxy = $client->client->proxy(3122);
if ($proxy['rotate_ip_url'] !== null) {
    $client->client->rotate($proxy['rotate_ip_url']);
}
```

`true` means the rotation is queued, not done. Errors: `RateLimitError` (cooldown), `ApiError` 400 `Proxy expired or doesn't exist.`, `ValidationError` (a missing or malformed token).
