---
title: Orders
description: Bought orders — list, settings, rotation, credentials, VPN config, protocol change, recovery, feedback — $client->orders.
navigation:
  order: 3
---

An order is a bought proxy; its `id` is the proxy `id` of the [Client API](/client).

`Order`: `id, proxy_id, user_id, login, password, protocol, host, port, ip_version, private, geo_country, geo_region, geo_city, geo_operator, rotate_ip_token, rotate_ip_freq, ip_rotated_at, city_rotation, rotate_city_freq, city_rotated_at, credentials_changed_at, credentials_change_seen_at, fingerprint, price, fee, income, bonus, prolong_period, prolong_status, prolong_order_id, period, batch_order_id, stop_at, created_at, updated_at`. Money fields are decimal strings.

All methods can throw `AuthError` (401, or 403 for another account's order), `NotFoundError`, `BannedError`, `RateLimitError` and `TransportError`.

## list

Your orders, newest first, 15 per page.

```php
public function list(?string $from = null, ?string $to = null, ?int $page = null): array // Page of BuyerOrder
```

| Param | Type | Description |
|---|---|---|
| `from`, `to` | `?string` | Creation time bounds, inclusive. Prefer ISO-8601 with an offset: a value without one is read as UTC+3. |
| `page` | `?int` | From 1. |

`Page`: `data` (a list), `links` (`first, last, prev, next`), `meta` (`current_page, from, last_page, links, path, per_page, to, total`). `BuyerOrder` is `Order` plus `proxy`, `cashback`, `debit_bonus_transaction`, `credit_bonus_transaction`.

```php
$page = $client->orders->list(page: 1);
echo $page['meta']['total'], " orders\n";
```

## update

Changes rotation intervals and auto-renewal; `null` (omitted) keeps the value.

```php
public function update(int $id, ?int $rotateIpFreq = null, ?int $rotateCityFreq = null, ?int $prolongPeriod = null): array // Order
```

| Param | Type | Description |
|---|---|---|
| `rotateIpFreq` | `?int` | Minutes, 0–60; `0` — off. |
| `rotateCityFreq` | `0\|2\|8\|12\|24\|null` | Hours; `0` — off. |
| `prolongPeriod` | `?int` | Auto-renewal period, days; `0` turns auto-renewal off (sent as `null`). |

```php
$order = $client->orders->update(3122, prolongPeriod: 30);
$client->orders->update(3122, prolongPeriod: 0); // renewal off
```

Errors: `ValidationError` (`The selected renewal period is not available.`, `Renewal is not available.`), `ApiError` 400 `Proxy expired.`.

## rotate

Queues an IP rotation. Once per 60 s per order.

```php
public function rotate(int $id): array // array with rotate_ip_available_in: int
```

```php
$seconds = $client->orders->rotate(3122)['rotate_ip_available_in'];
```

Errors: `RateLimitError` (cooldown), `ApiError` 400 (no IP rotation, or not active).

## credentials

Current connection settings of an active order. 10 requests per minute per user.

```php
public function credentials(int $id): array // protocol, host, port, login, password
```

```php
['host' => $host, 'port' => $port, 'login' => $login, 'password' => $password] = $client->orders->credentials(3122);
```

Errors: `ApiError` 400 `Order is not on sale`.

## externalIp

The IP address seen through the proxy. Can take about 10 s.

```php
public function externalIp(int $id): array // array with ip: string
```

```php
$ip = $client->orders->externalIp(3122)['ip'];
```

Errors: `ApiError` 400 (not active, IP not determined).

## vpnConfig

Downloads the OpenVPN configuration of an active order whose provider supports it.

```php
public function vpnConfig(int $id): array // contentType: string, filename: ?string, bytes: string
```

`contentType` is `text/plain` (a `config.ovpn`) or `application/zip`, depending on the provider. `bytes` is the raw file as a binary string.

```php
$file = $client->orders->vpnConfig(3122);
file_put_contents($file['filename'] ?? 'config.ovpn', $file['bytes']);
```

Errors: `ApiError` 400 (not active, no VPN), `ApiError` 500 (invalid provider answer).

## changeProtocol

Switches the proxy to another protocol, at most twice per order. Credentials or even the proxy may change: apply the `to` values.

```php
public function changeProtocol(int $id, string $protocol): array // ProtocolChange
```

`ProtocolChange`: `id, order_id, changes, created_at, updated_at`; `changes` may hold `protocol, login, password, host, port, proxy_id`, each `['from' => …, 'to' => …]`.

```php
$changes = $client->orders->changeProtocol(3122, 'socks5')['changes'];
```

Errors: `ApiError` 400 `Protocol change is not available.`, `RateLimitError` (a change in progress, `retryAfter` `null`), `ValidationError`.

## recover

Queues a recovery of a non-working private proxy: health check, reboot, check again and, with `replaceAllowed`, a replacement.

```php
public function recover(int $id, bool $replaceAllowed): array // ProxyRecovery
```

`ProxyRecovery`: `id, order_id, replace_allowed, state, precheck, reboot, postcheck, replace, replace_changes, status, ticket_id, available_in, created_at, updated_at`. `status` is `null` while in progress.

```php
$recovery = $client->orders->recover(3122, replaceAllowed: false);
```

Errors: `ApiError` 400 `Recovery is not supported.` / `Order is not on sale`, `RateLimitError` (the previous recovery is not finished, or the reboot interval).

## recovery

A recovery; poll it until `status` is not `null`.

```php
public function recovery(int $recoveryId): array // ProxyRecovery
```

```php
$status = $client->orders->recovery(7)['status'];
```

Errors: `NotFoundError` `ProxyRecovery not found.`.

## feedback

Creates the order feedback, or updates it; `null` (omitted) keeps the value.

```php
public function feedback(int $id, ?bool $rating = null, ?string $review = null): array // Feedback
```

`Feedback`: `id, order_id, rating, review, created_at, updated_at`. `review` is 4–255 characters.

```php
$client->orders->feedback(3122, rating: true, review: 'Stable and fast');
```

Errors: `ValidationError`.
