---
title: Changelog
description: Release notes of onlineproxy-php-api.
navigation:
  order: 6
---

The full history is in [CHANGELOG.md](https://github.com/on-org/onlineproxy-php-api/blob/main/CHANGELOG.md).

## 2.0.0

A rewrite with a new API; 1.x code does not run unchanged.

- One client, `new OnlineProxy(apiKey: …)`, with four sections: `$client->client` (Client API), `$client->sale`, `$client->orders`, `$client->account` — the whole buyer API instead of eight Client API calls.
- 1.x → 2.0: `getUserBalance` → `client->balance`, `getProxyList` → `client->proxies`, `getProxy` → `client->proxy`, `getAvailableProxiesForOrder` → `client->filters`, `getProxyTariffs` → `client->tariffs`, `orderProxy` → `client->order`, `rotateProxy` → `client->rotate`. `createOrUpdateProxyComment` is gone (no such route), so are `dev_id`, `Request` and the response classes.
- Money stays a decimal string; results are arrays with PHPStan shapes that follow the OpenAPI specs.
- Typed errors by HTTP status: `ApiError`, `AuthError`, `BannedError`, `NotFoundError`, `ValidationError`, `RateLimitError` (`retryAfter`), `TransportError`.
- PHP 8.1+, ext-curl behind a small `Transport` interface, no runtime dependencies.
- New: `MockOnlineProxy`, an offline fake of the API for your tests — see [Testing](/testing).
