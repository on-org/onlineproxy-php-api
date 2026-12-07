<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Mock;

/**
 * The mock's routes: method + path (relative to `/api/`) → handler. A handler gets the state, the request and the
 * path parameters and returns the HTTP answer the real backend would send. Shapes follow `openapi/*.yml` and the
 * live captures; behaviour follows CONVENTIONS "Backend facts". Auth, queued failures and unknown routes are the
 * transport's job (`MockOnlineProxy`), not the handlers'.
 *
 * @internal used by `MockOnlineProxy`; not part of the public API
 *
 * @phpstan-import-type MockOffer from MockState
 * @phpstan-import-type MockOrder from MockState
 * @phpstan-import-type MockRequest from MockState
 * @phpstan-import-type MockRecovery from MockState
 * @phpstan-import-type MockDeferred from MockState
 * @phpstan-import-type MockSubscription from MockState
 * @phpstan-import-type MockSaleFilters from MockState
 *
 * @phpstan-type Reply array{status: int, json?: mixed, text?: string, headers?: array<string, string>}
 * @phpstan-type WireFilter array{
 *     geo_country?: list<string>,
 *     geo_region?: list<string>,
 *     geo_city?: list<string>,
 *     geo_operator?: list<string>,
 *     type?: list<string>,
 *     protocol?: list<string>,
 *     city_rotation?: bool,
 * }
 * @phpstan-type Errors array<string, list<string>>
 * @phpstan-type Handler \Closure(MockState, MockRequest, list<int>): Reply
 * @phpstan-type OrderHandler \Closure(MockState, MockRequest, MockOrder): Reply
 * @phpstan-type Route array{methods: list<string>, pattern: string, handler: Handler|OrderHandler, public: bool, order: bool}
 */
final class Handlers
{
    private const LIST_KEYS = ['geo_country', 'geo_region', 'geo_city', 'geo_operator', 'type', 'protocol'];
    private const CITY_FREQS = [0, 2, 8, 12, 24];
    private const MIN_PRICE = 30;
    private const FEE_PERCENT = 30;
    private const PER_PAGE = 15;
    private const MAX_SUBSCRIPTIONS = 25;
    private const SITE = 'https://onlineproxy.io/api/';
    private const BOOL_TRUE = ['1', 'true', 'on', 'yes'];
    private const BOOL_ANY = ['1', 'true', 'on', 'yes', '0', 'false', 'off', 'no'];
    private const DEFERRED_STATUSES = ['new', 'pending', 'success', 'missing', 'low_balance', 'failed', 'expired'];

    /** @var list<Route>|null */
    private static ?array $routes = null;

    /**
     * The route for `$method $path`: the handler and the path parameters; `'method'` when the path is known but
     * not for this method; `null` for an unknown path.
     *
     * @return array{Route, list<int>}|'method'|null the route and its path params
     */
    public static function route(string $method, string $path): array|string|null
    {
        $known = false;
        foreach (self::routes() as $route) {
            if (preg_match($route['pattern'], $path, $m) !== 1) {
                continue;
            }
            $known = true;
            if (in_array($method, $route['methods'], true)) {
                return [$route, array_values(array_map(intval(...), array_slice($m, 1)))];
            }
        }

        return $known ? 'method' : null;
    }

    /** Default body of a status queued by `failNext` without a body. */
    public static function defaultBody(int $status): mixed
    {
        if ($status === 422) {
            return ['message' => 'The given data was invalid.', 'errors' => new \stdClass()];
        }
        if ($status >= 200 && $status < 300) {
            return new \stdClass();
        }
        $messages = [
            400 => 'Bad Request',
            401 => 'Unauthenticated.',
            403 => 'This action is unauthorized.',
            404 => 'Order not found.',
            429 => 'Too Many Attempts.',
            456 => 'Banned',
            500 => 'Server Error',
        ];

        return ['message' => $messages[$status] ?? 'Error'];
    }

    // ----- replies -----

    /** @return Reply */
    private static function ok(mixed $json, int $status = 200): array
    {
        return ['status' => $status, 'json' => $json];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return Reply
     */
    private static function fail(int $status, string $message, array $headers = []): array
    {
        return ['status' => $status, 'json' => ['message' => $message], 'headers' => $headers];
    }

    /** @return Reply */
    private static function notFound(string $model = 'Order'): array
    {
        return self::fail(404, "{$model} not found.");
    }

    /**
     * 422 in Laravel's shape: `message` is the first error plus "(and N more errors)".
     *
     * @param Errors $errors
     *
     * @return Reply
     */
    private static function invalid(array $errors): array
    {
        $all = array_merge(...array_values($errors));
        $more = count($all) - 1;
        $message = $more > 0 ? "{$all[0]} (and {$more} more error" . ($more > 1 ? 's' : '') . ')' : ($all[0] ?? 'The given data was invalid.');

        return ['status' => 422, 'json' => ['message' => $message, 'errors' => $errors]];
    }

    /**
     * 429 for a per-proxy cooldown: remaining seconds in the message and `Retry-After`.
     *
     * @return Reply|null
     */
    private static function cooldown(MockState $state, ?int $last, int $window): ?array
    {
        if ($last === null || $state->now - $last >= $window) {
            return null;
        }
        $left = $window - ($state->now - $last);

        return self::fail(429, "Too many attempts. Try again in {$left} seconds.", ['Retry-After' => (string) $left]);
    }

    // ----- request reading -----

    /**
     * @param MockRequest $req
     *
     * @return array<array-key, mixed>
     */
    private static function body(array $req): array
    {
        return is_array($req['body']) ? $req['body'] : [];
    }

    /**
     * Values of `key[]` in the query.
     *
     * @param MockRequest $req
     *
     * @return list<string>
     */
    private static function qlist(array $req, string $key): array
    {
        $v = $req['query']["{$key}[]"] ?? null;

        return $v === null ? [] : (is_array($v) ? $v : [$v]);
    }

    /** @param MockRequest $req */
    private static function qone(array $req, string $key): ?string
    {
        $v = $req['query'][$key] ?? null;

        return is_array($v) ? ($v[0] ?? null) : $v;
    }

    /**
     * @param MockRequest $req
     *
     * @return WireFilter
     */
    private static function queryFilter(array $req, string $prefix = ''): array
    {
        $f = [];
        foreach (self::LIST_KEYS as $k) {
            $values = self::qlist($req, $prefix === '' ? $k : "{$prefix}[{$k}]");
            if ($values !== []) {
                $f[$k] = $values;
            }
        }

        return $f;
    }

    /**
     * `filters` of a JSON body: 422 errors when a list is not an array.
     *
     * @param array<array-key, mixed> $body
     * @param Errors                  $errors
     *
     * @return WireFilter
     */
    private static function bodyFilter(array $body, array &$errors): array
    {
        $raw = $body['filters'] ?? null;
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $errors['filters'] = ['The filters field must be an array.'];

            return [];
        }
        $f = [];
        foreach (self::LIST_KEYS as $k) {
            $v = $raw[$k] ?? null;
            if ($v === null) {
                continue;
            }
            if (!is_array($v) || !array_is_list($v) || array_filter($v, static fn (mixed $x) => !is_string($x)) !== []) {
                $errors["filters.{$k}"] = ["The filters.{$k} field must be an array."];
            } elseif ($v !== []) {
                /** @var list<string> $v */
                $f[$k] = $v;
            }
        }
        if (array_key_exists('city_rotation', $raw)) {
            $v = $raw['city_rotation'];
            $s = is_scalar($v) ? (string) $v : '';
            if (is_bool($v)) {
                $f['city_rotation'] = $v;
            } elseif (in_array($s, self::BOOL_ANY, true)) {
                $f['city_rotation'] = in_array($s, self::BOOL_TRUE, true);
            } else {
                $errors['filters.city_rotation'] = ['The filters.city_rotation field must be true or false.'];
            }
        }

        return $f;
    }

    /**
     * Laravel's `integer` + `in` rule on a body or query value.
     *
     * @param array<int> $allowed
     */
    private static function intIn(mixed $value, array $allowed): ?int
    {
        $n = match (true) {
            is_int($value) => $value,
            is_float($value) && floor($value) === $value => (int) $value,
            is_string($value) && preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
            default => null,
        };

        return $n !== null && in_array($n, $allowed, true) ? $n : null;
    }

    /**
     * A money string from the body (a JSON number is rejected) or the query: positive, ≤ 999999.99, cents.
     *
     * @param Errors $errors
     */
    private static function price(mixed $value, array &$errors): int
    {
        if ($value === null || $value === '') {
            $errors['price'] = ['The price field is required.'];

            return 0;
        }
        $cents = is_string($value) && preg_match('/^\d+(\.\d{1,2})?$/', $value) === 1 ? MockState::toCents($value) : null;
        if ($cents === null || $cents <= 0 || $cents > 99_999_999) {
            $errors['price'] = ['The price field format is invalid.'];

            return 0;
        }

        return $cents;
    }

    /** @param Errors $errors */
    private static function period(mixed $value, array &$errors, bool $required = true): ?int
    {
        if ($value === null || $value === '') {
            if ($required) {
                $errors['period'] = ['The period field is required.'];
            }

            return null;
        }
        $p = self::intIn($value, MockState::PERIODS);
        if ($p === null) {
            $errors['period'] = ['The selected period is invalid.'];
        }

        return $p;
    }

    // ----- catalog -----

    /**
     * @param MockOffer  $offer
     * @param WireFilter $f
     */
    private static function matches(array $offer, array $f): bool
    {
        $has = static fn (?array $list, string $value): bool => $list === null || $list === [] || in_array($value, $list, true);

        return $has($f['geo_country'] ?? null, $offer['country'])
            && $has($f['geo_region'] ?? null, $offer['region'] ?? $offer['city'])
            && $has($f['geo_city'] ?? null, $offer['city'])
            && $has($f['geo_operator'] ?? null, $offer['operator'])
            && $has($f['type'] ?? null, $offer['type'])
            && (($f['protocol'] ?? []) === [] || array_intersect($offer['protocol'], $f['protocol'] ?? []) !== [])
            && (!($f['city_rotation'] ?? false) || ($offer['cityRotation'] ?? $offer['type'] === 'private'));
    }

    /**
     * Offers in stock that match, keyed by their index in `offers`.
     *
     * @param WireFilter $f
     *
     * @return array<int, MockOffer>
     */
    private static function inStock(MockState $state, array $f): array
    {
        return array_filter($state->offers, static fn (array $o): bool => $o['stock'] > 0 && self::matches($o, $f));
    }

    /** @param MockOffer $offer */
    private static function offerPrice(array $offer, int $period): ?int
    {
        return MockState::toCents($offer['prices'][$period] ?? null);
    }

    /**
     * Minimum price of `$period` among `$offers`, cents; `null` when none sells it.
     *
     * @param array<int, MockOffer> $offers
     */
    private static function minPrice(array $offers, int $period): ?int
    {
        $prices = array_filter(array_map(static fn (array $o): ?int => self::offerPrice($o, $period), $offers), static fn (?int $c) => $c !== null);

        return $prices === [] ? null : min($prices);
    }

    /**
     * Unique values, first occurrence kept, as a list.
     *
     * @template T
     *
     * @param array<T>             $values
     * @param (\Closure(T): string)|null $key
     *
     * @return list<T>
     */
    private static function unique(array $values, ?\Closure $key = null): array
    {
        $seen = [];
        $out = [];
        foreach ($values as $v) {
            $k = $key === null ? (is_scalar($v) ? (string) $v : '') : $key($v);
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $v;
            }
        }

        return $out;
    }

    /**
     * The protocol a purchase gets: the first one of the offer the filter allows.
     *
     * @param MockOffer  $offer
     * @param WireFilter $f
     *
     * @return 'http'|'socks5'
     */
    private static function pickProtocol(array $offer, array $f): string
    {
        foreach ($offer['protocol'] as $p) {
            if (($f['protocol'] ?? []) === [] || in_array($p, $f['protocol'] ?? [], true)) {
                return $p;
            }
        }

        return $offer['protocol'][0] ?? 'http';
    }

    /**
     * Filters as the server stores them: every key present.
     *
     * @param WireFilter $f
     *
     * @return MockSaleFilters
     */
    private static function saleFilters(array $f): array
    {
        $out = [];
        foreach (self::LIST_KEYS as $k) {
            $out[$k] = $f[$k] ?? [];
        }
        $out['city_rotation'] = $f['city_rotation'] ?? false;

        return $out;
    }

    // ----- views -----

    /**
     * @param MockOrder $o
     *
     * @return array<string, mixed>
     */
    private static function proxyView(array $o): array
    {
        return [
            'id' => $o['id'],
            'login' => $o['login'],
            'password' => $o['password'],
            'protocol' => $o['protocol'],
            'host' => $o['host'],
            'port' => $o['port'],
            'geo_country' => $o['country'],
            'geo_city' => $o['city'],
            'geo_operator' => $o['operator'],
            'private' => $o['type'] === 'private',
            'rotate_ip_url' => self::SITE . "client/v1/rotate?token={$o['token']}",
            'rotate_ip_freq' => $o['rotateIpFreq'],
            'rotate_ip_freq_options' => null,
            'city_rotation' => $o['cityRotation'],
            'rotate_city_freq' => $o['rotateCityFreq'],
            'start_at' => MockState::iso($o['startAt']),
            'stop_at' => MockState::iso($o['stopAt']),
        ];
    }

    /**
     * @param MockOrder $o
     *
     * @return array<string, mixed>
     */
    private static function orderView(array $o): array
    {
        $fee = max(self::MIN_PRICE, (int) round($o['price'] * self::FEE_PERCENT / 100));
        $rotatedAt = max($o['rotatedByTokenAt'] ?? -1, $o['rotatedByOrderAt'] ?? -1);

        return [
            'id' => $o['id'],
            'proxy_id' => $o['proxyId'],
            'user_id' => MockState::USER_ID,
            'login' => $o['login'],
            'password' => $o['password'],
            'protocol' => $o['protocol'],
            'host' => $o['host'],
            'port' => $o['port'],
            'ip_version' => 'IPv4',
            'private' => $o['type'] === 'private',
            'geo_country' => $o['country'],
            'geo_region' => $o['region'],
            'geo_city' => $o['city'],
            'geo_operator' => $o['operator'],
            'rotate_ip_token' => $o['token'],
            'rotate_ip_freq' => $o['rotateIpFreq'],
            'ip_rotated_at' => $rotatedAt < 0 ? null : MockState::iso($rotatedAt),
            'city_rotation' => $o['cityRotation'],
            'rotate_city_freq' => $o['rotateCityFreq'],
            'city_rotated_at' => $o['rotatedCityAt'] === null ? null : MockState::iso($o['rotatedCityAt']),
            'credentials_changed_at' => null,
            'credentials_change_seen_at' => null,
            'fingerprint' => $o['fingerprint'],
            'price' => MockState::fromCents($o['price']),
            'fee' => MockState::fromCents($fee),
            'income' => MockState::fromCents($o['price'] - $fee),
            'bonus' => null,
            'prolong_period' => $o['prolongPeriod'],
            'prolong_status' => null,
            'prolong_order_id' => null,
            'period' => $o['period'],
            'batch_order_id' => $o['batchOrderId'],
            'stop_at' => MockState::iso($o['stopAt']),
            'created_at' => MockState::iso($o['startAt']),
            'updated_at' => MockState::iso($o['updatedAt']),
        ];
    }

    /**
     * @param MockOrder $o
     *
     * @return array<string, mixed>
     */
    private static function buyerOrderView(array $o): array
    {
        return self::orderView($o) + [
            'proxy' => ['id' => $o['proxyId'], 'hostname' => null],
            'cashback' => null,
            'debit_bonus_transaction' => null,
            'credit_bonus_transaction' => null,
        ];
    }

    // ----- client API -----

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function filters(MockState $s, array $req): array
    {
        $offers = self::inStock($s, self::queryFilter($req));
        $countries = self::unique(array_column($offers, 'country'));
        // The backend de-duplicates with array_unique and keeps the keys: reproduce the object form for > 2 countries.
        $geoCountry = count($countries) > 2 ? array_combine(array_map(static fn (int $i) => $i * 2, array_keys($countries)), $countries) : $countries;

        return self::ok([
            'geo_country' => $geoCountry,
            'geo_region' => self::unique(array_map(static fn (array $o) => $o['region'] ?? $o['city'], $offers)),
            'geo_city' => self::unique(
                array_map(static fn (array $o) => ['geo_city' => $o['city'], 'geo_country' => $o['country']], $offers),
                static fn (array $c): string => "{$c['geo_city']}|{$c['geo_country']}",
            ),
            'geo_operator' => self::unique(
                array_map(static fn (array $o) => ['geo_operator' => $o['operator'], 'geo_country' => $o['country']], $offers),
                static fn (array $c): string => "{$c['geo_operator']}|{$c['geo_country']}",
            ),
            'type' => self::unique(array_column($offers, 'type')),
            'protocol' => self::unique(array_merge(...array_values(array_column($offers, 'protocol')))),
        ]);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function tariffs(MockState $s, array $req): array
    {
        $offers = self::inStock($s, self::queryFilter($req));
        $items = [];
        foreach (MockState::PERIODS as $p) {
            $cents = self::minPrice($offers, $p);
            if ($cents !== null) {
                $items[] = ['period' => $p, 'price' => MockState::fromCents($cents)];
            }
        }

        return self::ok($items);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function order(MockState $state, array $req): array
    {
        $body = self::body($req);
        $errors = [];
        $f = self::bodyFilter($body, $errors);
        $p = self::period($body['period'] ?? null, $errors);
        $cents = self::price($body['price'] ?? null, $errors);
        if ($errors !== [] || $p === null) {
            return self::invalid($errors);
        }
        $offers = self::inStock($state, $f);
        $min = self::minPrice($offers, $p);
        $key = null;
        foreach ($offers as $i => $o) {
            if (self::offerPrice($o, $p) === $min) {
                $key = $i;
                break;
            }
        }
        if ($key === null || $min !== $cents) {
            return self::fail(400, 'No proxies available to order');
        }
        if ($state->balance < $cents) {
            return self::fail(400, 'Low Balance');
        }

        return self::ok(self::proxyView($state->buy($key, $p, $cents, self::pickProtocol($offers[$key], $f))), 201);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function proxies(MockState $s, array $req): array
    {
        $expired = self::qone($req, 'expired');
        if ($expired !== null && $expired !== '0' && $expired !== '1') {
            return self::invalid(['expired' => ['The selected expired is invalid.']]);
        }
        $list = array_filter($s->orders, static fn (array $o): bool => $expired === '1' ? !$s->active($o) : $s->active($o));

        return self::ok(array_values(array_map(self::proxyView(...), $list)));
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function proxy(MockState $state, array $req, array &$o): array
    {
        return self::ok(self::proxyView($o));
    }

    /**
     * @param MockOrder               $o
     * @param array<array-key, mixed> $body
     * @param Errors                  $errors
     */
    private static function checkFreqs(array $o, array $body, array &$errors): void
    {
        if (array_key_exists('rotate_ip_freq', $body)) {
            $v = $body['rotate_ip_freq'];
            if (!is_int($v)) {
                $errors['rotate_ip_freq'] = ['The rotate ip freq field must be an integer.'];
            } elseif ($v > 60) {
                $errors['rotate_ip_freq'] = ['The rotate ip freq must not be greater than 60.'];
            } elseif ($v < 0) {
                $errors['rotate_ip_freq'] = ['The rotate ip freq must be at least 0.'];
            }
        }
        if (array_key_exists('rotate_city_freq', $body)) {
            $v = self::intIn($body['rotate_city_freq'], self::CITY_FREQS);
            if ($v === null) {
                $errors['rotate_city_freq'] = ['The selected rotate city freq is invalid.'];
            } elseif ($v !== 0 && !$o['cityRotation']) {
                $errors['rotate_city_freq'] = ['Proxy does not support server rotation within the city.'];
            }
        }
    }

    /**
     * @param MockOrder               $o
     * @param array<array-key, mixed> $body
     */
    private static function applyFreqs(MockState $state, array &$o, array $body): void
    {
        if (is_int($body['rotate_ip_freq'] ?? null)) {
            $o['rotateIpFreq'] = $body['rotate_ip_freq'];
        }
        $city = self::intIn($body['rotate_city_freq'] ?? null, self::CITY_FREQS);
        if ($city !== null) {
            $o['rotateCityFreq'] = $city;
        }
        $o['updatedAt'] = $state->now;
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function updateProxy(MockState $state, array $req, array &$o): array
    {
        $body = self::body($req);
        $errors = [];
        self::checkFreqs($o, $body, $errors);
        if ($errors !== []) {
            return self::invalid($errors);
        }
        if (!$state->active($o)) {
            return self::fail(400, 'Proxy expired.');
        }
        self::applyFreqs($state, $o, $body);

        return self::ok(self::proxyView($o));
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function rotateCity(MockState $state, array $req, array &$o): array
    {
        if (!$o['cityRotation']) {
            return self::fail(400, 'Proxy does not support server rotation within the city.');
        }
        if (!$state->active($o)) {
            return self::fail(400, 'Order is not on sale');
        }
        $wait = self::cooldown($state, $o['rotatedCityAt'], 180);
        if ($wait !== null) {
            return $wait;
        }
        $o['rotatedCityAt'] = $state->now;

        return self::ok(['message' => 'Proxy server within the city will be changed soon.'], 202);
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function fingerprintProfiles(MockState $state, array $req, array &$o): array
    {
        if ($o['type'] !== 'private') {
            return self::fail(400, "Provider doesn't support fingerprint.");
        }

        return self::ok(['profiles' => MockState::FINGERPRINTS, 'current' => $o['fingerprint']]);
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function setFingerprint(MockState $state, array $req, array &$o): array
    {
        $body = self::body($req);
        if (!array_key_exists('fingerprint', $body)) {
            return self::invalid(['fingerprint' => ['The fingerprint field must be present.']]);
        }
        $value = $body['fingerprint'];
        if ($o['type'] !== 'private') {
            return $value === null
                ? self::fail(400, "Provider doesn't support fingerprint.")
                : self::invalid(['fingerprint' => ["Provider doesn't support fingerprint."]]);
        }
        if ($value !== null && (!is_string($value) || !in_array($value, MockState::FINGERPRINTS, true))) {
            return self::invalid(['fingerprint' => ['Invalid fingerprint value.']]);
        }
        if (!$state->active($o)) {
            return self::fail(400, 'Order is not on sale');
        }
        $o['fingerprint'] = $value;
        $o['updatedAt'] = $state->now;

        return ['status' => 204];
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function rotateByToken(MockState $state, array $req): array
    {
        $token = self::body($req)['token'] ?? self::qone($req, 'token');
        if ($token === null || $token === '') {
            return self::invalid(['token' => ['The token field is required.']]);
        }
        if (!is_string($token)) {
            return self::invalid(['token' => ['The token field must be a string.']]);
        }
        if (strlen($token) !== 64) {
            return self::invalid(['token' => ['The token field must be 64 characters.']]);
        }
        foreach ($state->orders as $id => $o) {
            if ($o['token'] !== $token) {
                continue;
            }
            if (!$state->active($o)) {
                break;
            }
            $wait = self::cooldown($state, $o['rotatedByTokenAt'], 120);
            if ($wait !== null) {
                return $wait;
            }
            $state->orders[$id]['rotatedByTokenAt'] = $state->now;

            return self::ok(['message' => 'Proxy IP-address will be rotated soon.'], 202);
        }

        return self::fail(400, "Proxy expired or doesn't exist.");
    }

    // ----- sale -----

    /** @return Reply */
    private static function catalog(MockState $state): array
    {
        $items = [];
        foreach (self::unique(array_column($state->offers, 'country')) as $country) {
            $items[] = [
                'country' => $country,
                'types' => self::catalogTypes($state, $country, [1, 7, 30]),
                'periods' => array_map(static fn (int $p): array => ['period' => $p, 'types' => self::catalogTypes($state, $country, [$p])], [1, 7, 30]),
            ];
        }

        return self::ok($items);
    }

    /**
     * `shared`, then `private`: the minimum price over `$periods` of the offers in stock, `null` when none.
     *
     * @param list<int> $periods
     *
     * @return list<array{type: string, price: string|null}>
     */
    private static function catalogTypes(MockState $state, string $country, array $periods): array
    {
        $out = [];
        foreach (['shared', 'private'] as $type) {
            $offers = array_filter($state->offers, static fn (array $o): bool => $o['country'] === $country && $o['type'] === $type && $o['stock'] > 0);
            $prices = [];
            foreach ($periods as $p) {
                $min = self::minPrice($offers, $p);
                if ($min !== null) {
                    $prices[] = $min;
                }
            }
            $out[] = ['type' => $type, 'price' => $prices === [] ? null : MockState::fromCents(min($prices))];
        }

        return $out;
    }

    /** @return Reply */
    private static function countries(MockState $state): array
    {
        $codes = self::unique(array_column($state->offers, 'country'));
        sort($codes);

        return self::ok(['data' => $codes]);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function pools(MockState $state, array $req): array
    {
        $errors = [];
        $p = self::period(self::qone($req, 'period'), $errors, false);
        $rotation = self::qone($req, 'city_rotation');
        if ($rotation !== null && !in_array($rotation, self::BOOL_ANY, true)) {
            $errors['city_rotation'] = ['The city rotation field must be true or false.'];
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        $f = self::queryFilter($req) + ['city_rotation' => $rotation !== null && in_array($rotation, self::BOOL_TRUE, true)];
        $items = [];
        foreach ($p === null ? MockState::PERIODS : [$p] as $per) {
            foreach (self::inStock($state, $f) as $o) {
                $cents = self::offerPrice($o, $per);
                if ($cents === null) {
                    continue;
                }
                $price = MockState::fromCents($cents);
                $key = "{$per}|{$o['country']}|{$o['type']}|{$price}";
                if (isset($items[$key])) {
                    $items[$key]['count'] += $o['stock'];
                } else {
                    $items[$key] = ['filters' => ['geo_country' => $o['country'], 'type' => $o['type']], 'count' => $o['stock'], 'price' => $price, 'period' => $per];
                }
            }
        }

        return self::ok(['data' => array_values($items)]);
    }

    /**
     * In-stock offers of the pool with exactly `$cents` for `$period`, and their total stock.
     *
     * @param WireFilter $f
     *
     * @return array{array<int, MockOffer>, int}
     */
    private static function pool(MockState $state, array $f, int $period, int $cents): array
    {
        $offers = array_filter(self::inStock($state, $f), static fn (array $o): bool => self::offerPrice($o, $period) === $cents);

        return [$offers, array_sum(array_column($offers, 'stock'))];
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function offer(MockState $state, array $req): array
    {
        $errors = [];
        $type = self::qone($req, 'filters[type]');
        if ($type === null || $type === '') {
            $errors['filters.type'] = ['The filters.type field is required.'];
        } elseif ($type !== 'private' && $type !== 'shared') {
            $errors['filters.type'] = ['The selected filters.type is invalid.'];
        }
        $p = self::period(self::qone($req, 'period'), $errors);
        $cents = self::price(self::qone($req, 'price'), $errors);
        $countRaw = self::qone($req, 'count');
        $count = $countRaw === null ? null : self::intIn($countRaw, range(1, 10));
        if ($countRaw === null) {
            $errors['count'] = ['The count field is required.'];
        } elseif ($count === null) {
            $errors['count'] = ['The count field must be between 1 and 10.'];
        }
        if ($errors !== [] || $p === null || $count === null || $type === null) {
            return self::invalid($errors);
        }
        $rotation = self::qone($req, 'filters[city_rotation]');
        $f = ['type' => [$type], 'city_rotation' => $rotation !== null && in_array($rotation, self::BOOL_TRUE, true)] + self::queryFilter($req, 'filters');
        [$offers, $stock] = self::pool($state, $f, $p, $cents);
        if ($stock < $count) {
            return self::fail(400, 'No proxies available to order');
        }
        $private = $type === 'private';

        return self::ok([
            'geo_city' => self::unique(array_column($offers, 'city')),
            'geo_operator' => self::unique(array_column($offers, 'operator')),
            'rotate' => $private ? ['configurable' => true, 'freq' => null] : ['configurable' => false, 'freq' => [5, 10, 15]],
            'network' => ['4g'],
            'vpn' => false,
            'fingerprint_supported' => $private,
        ]);
    }

    /**
     * Body of `sale/order` and `deferred-orders`: filters, period, price, showcase ids.
     *
     * @param MockRequest $req
     *
     * @return array{WireFilter, int|null, int, Errors}
     */
    private static function saleBody(array $req): array
    {
        $body = self::body($req);
        $errors = [];
        $f = self::bodyFilter($body, $errors);
        $p = self::period($body['period'] ?? null, $errors);
        $cents = self::price($body['price'] ?? null, $errors);
        $hasProxy = ($body['proxy_id'] ?? null) !== null;
        $hasShop = ($body['referrer_shop_id'] ?? null) !== null;
        if ($hasProxy && !$hasShop) {
            $errors['referrer_shop_id'] = ['The referrer shop id field is required when proxy id is present.'];
        }
        if ($hasShop && !$hasProxy) {
            $errors['proxy_id'] = ['The proxy id field is required when referrer shop id is present.'];
        }
        // Showcases are not modelled: no proxy belongs to a seller.
        if ($hasProxy && $hasShop) {
            $errors['proxy_id'] = ['The proxy_id is invalid.'];
        }

        return [$f, $p, $cents, $errors];
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function saleOrder(MockState $state, array $req): array
    {
        [$f, $p, $cents, $errors] = self::saleBody($req);
        if ($errors !== [] || $p === null) {
            return self::invalid($errors);
        }
        [$offers] = self::pool($state, $f, $p, $cents);
        $key = array_key_first($offers);
        if ($key === null || $cents < self::MIN_PRICE) {
            return self::fail(400, 'No proxies available to order');
        }
        if ($state->balance < $cents) {
            return self::fail(400, 'Insufficient funds.');
        }

        return self::ok(['data' => self::orderView($state->buy($key, $p, $cents, self::pickProtocol($offers[$key], $f)))], 201);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function batchOrder(MockState $state, array $req): array
    {
        $body = self::body($req);
        $errors = [];
        $f = self::bodyFilter($body, $errors);
        $p = self::period($body['period'] ?? null, $errors);
        $cents = self::price($body['price'] ?? null, $errors);
        $count = self::intIn($body['count'] ?? null, range(2, 10));
        if (!array_key_exists('count', $body)) {
            $errors['count'] = ['The count field is required.'];
        } elseif ($count === null) {
            $errors['count'] = ['The count field must be between 2 and 10.'];
        }
        if ($errors !== [] || $p === null || $count === null) {
            return self::invalid($errors);
        }
        [$offers, $stock] = self::pool($state, $f, $p, $cents);
        if ($stock < $count || $cents < self::MIN_PRICE) {
            return self::fail(400, 'No proxies available to order');
        }
        if ($state->balance < $cents * $count) {
            return self::fail(400, 'Insufficient funds.');
        }
        // The real job runs in the background; the mock buys all `count` at once (all or nothing).
        $id = $state->nextId();
        $state->batches[$id] = $state->now;
        for ($i = 0; $i < $count; ++$i) {
            foreach (array_keys($offers) as $key) {
                if ($state->offers[$key]['stock'] > 0) {
                    $state->buy($key, $p, $cents, self::pickProtocol($state->offers[$key], $f), $id);
                    break;
                }
            }
        }

        return self::ok(['data' => [
            'id' => $id,
            'user_id' => MockState::USER_ID,
            'filters' => self::saleFilters($f),
            'period' => $p,
            'price' => MockState::fromCents($cents),
            'count' => $count,
            'status' => 'new',
            'created_at' => MockState::iso($state->now),
            'updated_at' => MockState::iso($state->now),
        ]], 201);
    }

    /**
     * @param MockSubscription $s
     *
     * @return array<string, mixed>
     */
    private static function subscriptionView(array $s): array
    {
        return [
            'id' => $s['id'],
            'user_id' => MockState::USER_ID,
            'email' => $s['email'],
            'filters' => $s['filters'],
            'period' => $s['period'],
            'check_at' => null,
            'satisfied_at' => null,
            'created_at' => MockState::iso($s['at']),
            'updated_at' => MockState::iso($s['at']),
        ];
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function subscribe(MockState $state, array $req): array
    {
        $body = self::body($req);
        $errors = [];
        $f = self::bodyFilter($body, $errors);
        $p = self::period($body['period'] ?? null, $errors, false);
        $email = $body['email'] ?? null;
        if ($email === null || $email === '') {
            $errors['email'] = ['The email field is required.'];
        } elseif (!is_string($email) || preg_match('/^[^@\s]+@[^@\s]+$/', $email) !== 1) {
            $errors['email'] = ['The email field must be a valid email address.'];
        }
        if ($errors !== [] || !is_string($email)) {
            return self::invalid($errors);
        }
        foreach (self::inStock($state, $f) as $o) {
            if ($p === null ? $o['prices'] !== [] : self::offerPrice($o, $p) !== null) {
                return self::fail(400, 'Proxy in stock');
            }
        }
        $filters = self::saleFilters($f);
        foreach ($state->subscriptions as $s) {
            if ($s['email'] === $email && $s['period'] === $p && $s['filters'] === $filters) {
                return self::ok(['data' => self::subscriptionView($s)]);
            }
        }
        if (count($state->subscriptions) >= self::MAX_SUBSCRIPTIONS) {
            return self::fail(429, 'The limit of 25 active subscriptions has been reached');
        }
        $sub = ['id' => $state->nextId(), 'email' => $email, 'filters' => $filters, 'period' => $p, 'at' => $state->now];
        $state->subscriptions[] = $sub;

        return self::ok(['data' => self::subscriptionView($sub)], 201);
    }

    /**
     * @param MockDeferred $d
     *
     * @return array<string, mixed>
     */
    private static function deferredView(array $d): array
    {
        return [
            'id' => $d['id'],
            'user_id' => MockState::USER_ID,
            'payment_order_id' => null,
            'shop_user_id' => null,
            'proxy_id' => $d['proxyId'],
            'filters' => $d['filters'],
            'period' => $d['period'],
            'price' => MockState::fromCents($d['price']),
            'test_allow_real' => false,
            // Nothing links it to a top-up in the mock, so it stays `new`.
            'status' => 'new',
            'order_id' => null,
            'created_at' => MockState::iso($d['at']),
            'updated_at' => MockState::iso($d['at']),
        ];
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function deferredOrders(MockState $state, array $req): array
    {
        $status = self::qone($req, 'status');
        $recent = self::qone($req, 'recent');
        $errors = [];
        if ($status !== null && !in_array($status, self::DEFERRED_STATUSES, true)) {
            $errors['status'] = ['The selected status is invalid.'];
        }
        if ($recent !== null && $recent !== '0' && $recent !== '1') {
            $errors['recent'] = ['The recent field must be true or false.'];
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        $list = array_filter($state->deferred, static fn (array $d): bool => ($status === null || $status === 'new')
            && ($recent !== '1' || $state->now - $d['at'] <= 30 * 60));

        return self::ok(['data' => array_values(array_map(self::deferredView(...), $list))]);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function createDeferredOrder(MockState $state, array $req): array
    {
        [$f, $p, $cents, $errors] = self::saleBody($req);
        if ($errors !== [] || $p === null) {
            return self::invalid($errors);
        }
        if (self::pool($state, $f, $p, $cents)[0] === []) {
            return self::fail(400, 'No proxies available to order');
        }
        $d = ['id' => $state->nextId(), 'filters' => self::saleFilters($f), 'period' => $p, 'price' => $cents, 'proxyId' => null, 'at' => $state->now];
        $state->deferred[] = $d;

        return self::ok(['data' => self::deferredView($d)], 201);
    }

    // ----- orders -----

    /** `from`/`to` as seconds; a value without an offset is UTC+3, as on the backend. */
    private static function parseTime(string $value): ?int
    {
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('+03:00')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function listOrders(MockState $state, array $req): array
    {
        $errors = [];
        $bounds = ['from' => null, 'to' => null];
        foreach (['from', 'to'] as $key) {
            $v = self::qone($req, $key);
            if ($v === null) {
                continue;
            }
            $bounds[$key] = self::parseTime($v);
            if ($bounds[$key] === null) {
                $errors[$key] = ["The {$key} field must be a valid date."];
            }
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        $page = max(1, (int) (self::qone($req, 'page') ?? '1'));
        $all = array_filter($state->orders, static fn (array $o): bool => ($bounds['from'] === null || $o['startAt'] >= $bounds['from'])
            && ($bounds['to'] === null || $o['startAt'] <= $bounds['to']));
        krsort($all);
        $total = count($all);
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $data = array_map(self::buyerOrderView(...), array_slice(array_values($all), ($page - 1) * self::PER_PAGE, self::PER_PAGE));
        $path = self::SITE . 'v1/orders/buyer';
        $url = static fn (int $n): string => "{$path}?page={$n}";
        $pages = array_map(static fn (int $n): array => ['url' => $url($n), 'label' => (string) $n, 'page' => $n, 'active' => $n === $page], range(1, $lastPage));

        return self::ok([
            'data' => $data,
            'links' => [
                'first' => $url(1),
                'last' => $url($lastPage),
                'prev' => $page > 1 ? $url($page - 1) : null,
                'next' => $page < $lastPage ? $url($page + 1) : null,
            ],
            'meta' => [
                'current_page' => $page,
                'from' => $data !== [] ? ($page - 1) * self::PER_PAGE + 1 : null,
                'last_page' => $lastPage,
                'links' => [
                    ['url' => $page > 1 ? $url($page - 1) : null, 'label' => '&laquo; Previous', 'page' => $page > 1 ? $page - 1 : null, 'active' => false],
                    ...$pages,
                    ['url' => $page < $lastPage ? $url($page + 1) : null, 'label' => 'Next &raquo;', 'page' => $page < $lastPage ? $page + 1 : null, 'active' => false],
                ],
                'path' => $path,
                'per_page' => self::PER_PAGE,
                'to' => $data !== [] ? ($page - 1) * self::PER_PAGE + count($data) : null,
                'total' => $total,
            ],
        ]);
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function updateOrder(MockState $state, array $req, array &$o): array
    {
        $body = self::body($req);
        $errors = [];
        self::checkFreqs($o, $body, $errors);
        $prolong = $body['prolong_period'] ?? null;
        if ($prolong !== null && self::intIn($prolong, $o['periods']) === null) {
            $errors['prolong_period'] = ['The selected renewal period is not available.'];
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        if (!$state->active($o)) {
            return self::fail(400, 'Proxy expired.');
        }
        self::applyFreqs($state, $o, $body);
        if (array_key_exists('prolong_period', $body)) {
            $o['prolongPeriod'] = $prolong === null ? null : self::intIn($prolong, $o['periods']);
        }

        return self::ok(['data' => self::orderView($o)]);
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function rotateOrder(MockState $state, array $req, array &$o): array
    {
        if (!$state->active($o)) {
            return self::fail(400, 'Order is not on sale');
        }
        $wait = self::cooldown($state, $o['rotatedByOrderAt'], 60);
        if ($wait !== null) {
            return $wait;
        }
        $o['rotatedByOrderAt'] = $state->now;

        return self::ok(['rotate_ip_available_in' => 60], 202);
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function credentials(MockState $state, array $req, array &$o): array
    {
        return $state->active($o)
            ? self::ok(['data' => ['protocol' => $o['protocol'], 'host' => $o['host'], 'port' => $o['port'], 'login' => $o['login'], 'password' => $o['password']]])
            : self::fail(400, 'Order is not on sale');
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function externalIp(MockState $state, array $req, array &$o): array
    {
        return $state->active($o) ? self::ok(['ip' => '192.0.2.' . ($o['id'] % 256)]) : self::fail(400, 'Order is not on sale');
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function vpnConfig(MockState $state, array $req, array &$o): array
    {
        if (!$state->active($o)) {
            return self::fail(400, 'Order is not on sale');
        }

        return [
            'status' => 200,
            'text' => "client\ndev tun\nproto udp\nremote {$o['host']} 1194\nauth-user-pass\n",
            'headers' => ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="config.ovpn"'],
        ];
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function changeProtocol(MockState $state, array $req, array &$o): array
    {
        $to = self::body($req)['protocol'] ?? null;
        if ($to === null) {
            return self::invalid(['protocol' => ['The protocol field is required.']]);
        }
        if (($to !== 'http' && $to !== 'socks5') || $to === $o['protocol']) {
            return self::invalid(['protocol' => ['The selected protocol is invalid.']]);
        }
        if (!$state->active($o) || !in_array($to, $o['protocols'], true) || $o['protocolChanges'] >= 2) {
            return self::fail(400, 'Protocol change is not available.');
        }
        $changes = ['protocol' => ['from' => $o['protocol'], 'to' => $to], 'port' => ['from' => $o['port'], 'to' => $o['port'] + 10_000]];
        $o['protocol'] = $to;
        $o['port'] += 10_000;
        ++$o['protocolChanges'];
        $o['updatedAt'] = $state->now;
        $id = $state->nextId();
        $at = MockState::iso($state->now);

        return self::ok(['data' => ['id' => $id, 'order_id' => $o['id'], 'changes' => $changes, 'created_at' => $at, 'updated_at' => $at]], 201);
    }

    /**
     * @param MockRecovery $r
     *
     * @return array<string, mixed>
     */
    private static function recoveryView(array $r): array
    {
        return [
            'id' => $r['id'],
            'order_id' => $r['orderId'],
            'replace_allowed' => $r['replaceAllowed'],
            'state' => 'postcheck',
            'precheck' => false,
            'reboot' => 'success',
            'postcheck' => true,
            'replace' => null,
            'replace_changes' => null,
            // The mock recovers at once: the reboot helps.
            'status' => 'success',
            'ticket_id' => null,
            'available_in' => 0,
            'created_at' => MockState::iso($r['at']),
            'updated_at' => MockState::iso($r['at']),
        ];
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function recover(MockState $state, array $req, array &$o): array
    {
        $allowed = self::body($req)['replace_allowed'] ?? null;
        if ($allowed === null) {
            return self::invalid(['replace_allowed' => ['The replace allowed field is required.']]);
        }
        if (!is_bool($allowed)) {
            return self::invalid(['replace_allowed' => ['The replace allowed field must be true or false.']]);
        }
        if ($o['type'] !== 'private') {
            return self::fail(400, 'Recovery is not supported.');
        }
        if (!$state->active($o)) {
            return self::fail(400, 'Order is not on sale');
        }
        $r = ['id' => $state->nextId(), 'orderId' => $o['id'], 'replaceAllowed' => $allowed, 'at' => $state->now];
        $state->recoveries[$r['id']] = $r;

        return self::ok(['data' => self::recoveryView($r)], 201);
    }

    /**
     * @param MockRequest $req
     * @param list<int>   $params
     *
     * @return Reply
     */
    private static function recovery(MockState $state, array $req, array $params): array
    {
        $r = $state->recoveries[$params[0] ?? 0] ?? null;

        return $r === null ? self::notFound('ProxyRecovery') : self::ok(['data' => self::recoveryView($r)]);
    }

    /**
     * @param MockRequest $req
     * @param MockOrder   $o
     *
     * @return Reply
     */
    private static function feedback(MockState $state, array $req, array &$o): array
    {
        $body = self::body($req);
        $errors = [];
        $rating = null;
        if (array_key_exists('rating', $body)) {
            $r = $body['rating'];
            if ($r === true || $r === 1 || $r === '1') {
                $rating = true;
            } elseif ($r === false || $r === 0 || $r === '0') {
                $rating = false;
            } else {
                $errors['rating'] = ['The rating field must be true or false.'];
            }
        }
        $review = $body['review'] ?? null;
        if (array_key_exists('review', $body) && (!is_string($review) || mb_strlen($review) < 4 || mb_strlen($review) > 255)) {
            $errors['review'] = ['The review field must be between 4 and 255 characters.'];
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        $existing = $state->feedback[$o['id']] ?? null;
        $fb = $existing ?? ['id' => $state->nextId(), 'orderId' => $o['id'], 'rating' => null, 'review' => null, 'createdAt' => $state->now, 'updatedAt' => $state->now];
        if ($rating !== null) {
            $fb['rating'] = $rating;
        }
        if (is_string($review)) {
            $fb['review'] = $review;
        }
        $fb['updatedAt'] = $state->now;
        $state->feedback[$o['id']] = $fb;

        return self::ok(['data' => [
            'id' => $fb['id'],
            'order_id' => $o['id'],
            'rating' => $fb['rating'],
            'review' => $fb['review'],
            'created_at' => MockState::iso($fb['createdAt']),
            'updated_at' => MockState::iso($fb['updatedAt']),
        ]], $existing !== null ? 200 : 201);
    }

    // ----- account -----

    /** @return Reply */
    private static function payment(MockState $state): array
    {
        $spent = array_sum(array_column($state->orders, 'price'));
        $at = MockState::iso($state->now);

        return self::ok(['data' => [
            'payment' => [
                'id' => MockState::USER_ID,
                'id_user' => MockState::USER_ID,
                'spent' => $spent / 100,
                'income_usd' => 0,
                'income_now' => 0,
                'created_at' => $at,
                'updated_at' => $at,
                'balance' => $state->balance / 100,
            ],
            'bonus' => null,
        ]]);
    }

    /**
     * @param MockRequest $req
     *
     * @return Reply
     */
    private static function checkBalance(MockState $state, array $req): array
    {
        $errors = [];
        $cents = self::price(self::qone($req, 'price'), $errors);
        $countRaw = self::qone($req, 'count');
        $count = $countRaw === null ? null : self::intIn($countRaw, range(1, 10));
        if ($countRaw === null) {
            $errors['count'] = ['The count field is required.'];
        } elseif ($count === null) {
            $errors['count'] = ['The count field must be between 1 and 10.'];
        }
        if ($errors !== [] || $count === null) {
            return self::invalid($errors);
        }
        $total = $cents * $count;
        $enough = $state->balance >= $total;
        $usage = $enough ? $total : max($state->balance, 0);

        return self::ok(['data' => [
            'enough' => $enough,
            'lack' => MockState::fromCents($enough ? 0 : $total - max($state->balance, 0)),
            'bonus_usage' => '0.00',
            'bonus_left' => '0.00',
            'bonus_credit' => '0.00',
            'balance_usage' => MockState::fromCents($usage),
            'balance_left' => MockState::fromCents($state->balance - $usage),
        ]]);
    }

    // ----- routing -----

    /**
     * A route of a handler that gets the path parameters.
     *
     * @param list<string> $methods
     * @param Handler      $handler
     *
     * @return Route
     */
    private static function r(array $methods, string $path, \Closure $handler, bool $public = false): array
    {
        return ['methods' => $methods, 'pattern' => self::pattern($path), 'handler' => $handler, 'public' => $public, 'order' => false];
    }

    /**
     * A route of one order (`{id}`): the handler gets the stored order by reference; an unknown id is 404.
     *
     * @param list<string> $methods
     * @param OrderHandler $handler
     *
     * @return Route
     */
    private static function o(array $methods, string $path, \Closure $handler): array
    {
        return ['methods' => $methods, 'pattern' => self::pattern($path), 'handler' => $handler, 'public' => false, 'order' => true];
    }

    private static function pattern(string $path): string
    {
        return '#^' . str_replace('{id}', '(\d+)', $path) . '$#';
    }

    /**
     * Runs the handler of `$route`.
     *
     * @param Route       $route
     * @param MockRequest $req
     * @param list<int>   $params
     *
     * @return Reply
     */
    public static function dispatch(array $route, MockState $state, array $req, array $params): array
    {
        $handler = $route['handler'];
        if (!$route['order']) {
            /** @var Handler $handler */
            return $handler($state, $req, $params);
        }
        $id = $params[0] ?? 0;
        if (!isset($state->orders[$id])) {
            return self::notFound();
        }

        /** @var OrderHandler $handler */
        return $handler($state, $req, $state->orders[$id]);
    }

    /** @return list<Route> */
    private static function routes(): array
    {
        return self::$routes ??= [
            // Client API
            self::r(['GET'], 'client/v1/balance', static fn (MockState $s): array => self::ok(['balance' => MockState::fromCents($s->balance)])),
            self::r(['GET'], 'client/v1/filters', self::filters(...)),
            self::r(['GET'], 'client/v1/tariffs', self::tariffs(...)),
            self::r(['POST'], 'client/v1/order', self::order(...)),
            self::r(['GET'], 'client/v1/proxies', self::proxies(...)),
            self::o(['GET'], 'client/v1/proxies/{id}', self::proxy(...)),
            self::o(['PUT'], 'client/v1/proxies/{id}', self::updateProxy(...)),
            self::o(['POST'], 'client/v1/proxies/{id}/rotate-city', self::rotateCity(...)),
            self::o(['GET'], 'client/v1/proxies/{id}/fingerprint-profiles', self::fingerprintProfiles(...)),
            self::o(['PUT'], 'client/v1/proxies/{id}/fingerprint', self::setFingerprint(...)),
            self::r(['GET', 'POST', 'PUT'], 'client/v1/rotate', self::rotateByToken(...), true),

            // api/v1: sale
            self::r(['GET'], 'v1/sale/catalog', self::catalog(...), true),
            self::r(['GET'], 'v1/sale/countries', self::countries(...), true),
            self::r(['GET'], 'v1/sale/pools', self::pools(...)),
            self::r(['GET'], 'v1/sale/offer', self::offer(...)),
            self::r(['POST'], 'v1/sale/order', self::saleOrder(...)),
            self::r(['POST'], 'v1/sale/batchOrder', self::batchOrder(...)),
            self::r(['POST'], 'v1/sale/order/subscriptions', self::subscribe(...)),
            self::r(['GET'], 'v1/deferred-orders', self::deferredOrders(...)),
            self::r(['POST'], 'v1/deferred-orders', self::createDeferredOrder(...)),

            // api/v1: orders
            self::r(['GET'], 'v1/orders/buyer', self::listOrders(...)),
            self::o(['PUT'], 'v1/orders/{id}', self::updateOrder(...)),
            self::o(['POST'], 'v1/orders/{id}/rotate', self::rotateOrder(...)),
            self::o(['GET'], 'v1/orders/{id}/credentials', self::credentials(...)),
            self::o(['GET'], 'v1/orders/{id}/external-ip', self::externalIp(...)),
            self::o(['GET'], 'v1/orders/{id}/vpn-config', self::vpnConfig(...)),
            self::o(['POST'], 'v1/orders/{id}/protocol-change', self::changeProtocol(...)),
            self::o(['POST'], 'v1/orders/{id}/recover', self::recover(...)),
            self::r(['GET'], 'v1/proxy-recoveries/{id}', self::recovery(...)),
            self::o(['POST'], 'v1/orders/{id}/feedback', self::feedback(...)),

            // api/v1: account
            self::r(['GET'], 'v1/user/payment', self::payment(...)),
            self::r(['GET'], 'v1/user/payment/check-balance', self::checkBalance(...)),
            self::r(['GET'], 'v1/config/periods', static fn (): array => self::ok(['data' => MockState::PERIODS])),
            self::r(['GET'], 'v1/config/fee', static fn (): array => self::ok(['data' => ['percent' => self::FEE_PERCENT, 'min' => MockState::fromCents(self::MIN_PRICE)]])),
        ];
    }
}
