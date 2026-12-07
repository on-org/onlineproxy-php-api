# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0]

A rewrite, ported from the structure of `onlinesim-php-api` 2.x and following `onlineproxy-js-api` 2.0.0. The public
API changed completely; see the [docs](https://on-org.github.io/onlineproxy-php-api/). The 1.x entries of this file
were copied from another package and are dropped.

### Removed

- `OnlineProxyApi` and its methods `getProxyList`, `getProxy`, `getUserBalance`, `rotateProxy`,
  `getAvailableProxiesForOrder`, `orderProxy`, `getProxyTariffs`: replaced, see Changed.
- `createOrUpdateProxyComment` (`POST proxies/{id}/comment`): no such route in the API.
- `Request` (`send`, `setDomain`, `getLocale`), the `dev_id` argument, `Apis\GetFree`.
- The `Responses\*` classes, `NoAuthException`, `NoNumberException`, `RequestException` (they never matched this API).
- Form-encoded requests over `file_get_contents`; `Diagrams/`, `.env.example`, `.idea/`, the committed `composer.lock`,
  the `Tests\` namespace and `classmap` in the production autoload, the `larapack/dd` and `vlucas/phpdotenv` dev dependencies.

### Changed

- Namespace stays `onOrg\OnlineProxyApi`. One client: `new OnlineProxy(apiKey:, baseUrl:, lang:, timeout:, transport:)`
  with four readonly sections: `$client->client` (Client API), `$client->sale`, `$client->orders`, `$client->account`.
- `getUserBalance()` → `client->balance()` (`['balance' => '97.50']`, money stays a string); `getProxyList()` →
  `client->proxies(expired:)` (returns the list); `getProxy($id)` → `client->proxy(int $id)`;
  `getAvailableProxiesForOrder()` → `client->filters($filter)` (lists normalized); `getProxyTariffs()` →
  `client->tariffs($filter)`; `orderProxy(array)` → `client->order(period:, price:, filters:)` (returns the proxy);
  `rotateProxy()` (sent no token) → `client->rotate($tokenOrUrl)` (no bearer token, returns `true`).
- `baseUrl` is the API root (`https://onlineproxy.io/api/`); the client appends `client/v1/` or `v1/`.
- Results are arrays with the server's keys and PHPStan shapes that mirror the OpenAPI specs.
- Errors by HTTP status: `ApiError` (`status`, `errors`, `body`) with `AuthError` (401/403), `BannedError` (456),
  `NotFoundError` (404), `ValidationError` (422), `RateLimitError` (429, `retryAfter`); `TransportError` for network
  errors, timeouts and non-JSON bodies; all extend `OnlineProxyError`.
- Requires PHP >= 8.1 with ext-curl and ext-json; JSON bodies; HTTP through a small `Transport` interface (default `CurlTransport`).
- License metadata in composer.json matches the LICENSE file (Apache-2.0).

### Added

- Client API: `updateProxy`, `rotateCity`, `fingerprintProfiles`, `setFingerprint`.
- `$client->sale`: `catalog`, `countries`, `pools`, `offer`, `orderMany`, `batchOrder`, `subscribe`, `deferredOrders`, `createDeferredOrder`.
- `$client->orders`: `list`, `update`, `rotate`, `credentials`, `externalIp`, `vpnConfig`, `changeProtocol`, `recover`, `recovery`, `feedback`.
- `$client->account`: `payment`, `checkBalance`, `periods`, `fee`.
- `Accept: application/json` and `User-Agent: onlineproxy-php-api/<version>` on every request, `lang` option,
  per-request timeout, injectable transport.
- `MockOnlineProxy` (`onOrg\OnlineProxyApi\Mock\MockOnlineProxy`): a built-in, in-process fake of the API for testing
  integrations offline (balance, offers, orders, cooldowns on an injected clock, `failNext`, request log). See the
  [testing guide](https://on-org.github.io/onlineproxy-php-api/testing).
- Offline test suite (PHPUnit), opt-in integration test, PHPStan level max, PHP-CS-Fixer, `composer normalize`, CI on
  PHP 8.1–8.4 plus a smoke test of the `git archive` artifact, docs site, release workflow (GitHub release from this
  changelog; Packagist updates by webhook).
