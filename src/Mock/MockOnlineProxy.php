<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Mock;

use onOrg\OnlineProxyApi\OnlineProxy;
use onOrg\OnlineProxyApi\Transport\Response;
use onOrg\OnlineProxyApi\Transport\Transport;

/**
 * In-process fake OnlineProxy API for tests: no network, no token, no money. Time stands still unless
 * `advanceClock()` moves it.
 *
 * It is a `Transport` that answers like the real backend (`$mock->transport` is the mock itself); `$mock->client()`
 * returns a normal `OnlineProxy` wired to it. Control helpers change stock, balance and time, queue failures and
 * expose the state.
 *
 * ```php
 * $mock = new MockOnlineProxy(balance: '10.00');
 * $client = $mock->client();
 * $tariff = $client->client->tariffs(['geoCountry' => ['DE']])[0];
 * $proxy = $client->client->order(filters: ['geoCountry' => ['DE']], period: $tariff['period'], price: $tariff['price']);
 * $client->client->rotate($proxy['rotate_ip_url']);
 * ```
 *
 * @phpstan-import-type MockOffer from MockState
 * @phpstan-import-type MockOrder from MockState
 * @phpstan-import-type MockRequest from MockState
 * @phpstan-import-type Reply from Handlers
 */
final class MockOnlineProxy implements Transport
{
    /** Base URL of clients made by `client()`. Never contacted: the mock answers in-process. */
    public const MOCK_BASE_URL = 'https://mock.onlineproxy.invalid/api/';

    /** The fake transport (this object); pass it as `transport:` when you build the client yourself. Any base URL works. */
    public readonly Transport $transport;

    private readonly MockState $state;

    /**
     * @param string                              $apiKey  token the mock accepts as `Authorization: Bearer <apiKey>`
     * @param string                              $balance starting balance, USD, a decimal string
     * @param list<MockOffer>|null                $offers  what is on sale; replaces the defaults
     * @param \DateTimeInterface|string|null      $clock   start of the mock clock (default `2026-01-01T00:00:00Z`); moves only with `advanceClock()`
     *
     * @throws \InvalidArgumentException for a balance that is not a decimal string or an invalid clock
     */
    public function __construct(
        string $apiKey = 'mock-key',
        string $balance = '100.00',
        ?array $offers = null,
        \DateTimeInterface|string|null $clock = null,
    ) {
        $cents = MockState::toCents($balance) ?? throw new \InvalidArgumentException("MockOnlineProxy: balance must be a decimal string, got {$balance}");
        if (is_string($clock)) {
            try {
                $clock = new \DateTimeImmutable($clock, new \DateTimeZone('UTC'));
            } catch (\Exception $e) {
                throw new \InvalidArgumentException("MockOnlineProxy: invalid clock {$clock}", 0, $e);
            }
        }
        $this->state = new MockState($apiKey, $cents, $offers ?? MockState::DEFAULT_OFFERS, $clock?->getTimestamp() ?? MockState::EPOCH);
        $this->transport = $this;
    }

    /**
     * A normal client wired to the mock. `$apiKey` defaults to the mock's token; pass another one (or `''` for none)
     * to test a wrong one. The other arguments are those of `OnlineProxy`.
     */
    public function client(
        ?string $apiKey = null,
        string $baseUrl = self::MOCK_BASE_URL,
        ?string $lang = null,
        float $timeout = 30.0,
    ): OnlineProxy {
        return new OnlineProxy(apiKey: $apiKey ?? $this->state->apiKey, baseUrl: $baseUrl, lang: $lang, timeout: $timeout, transport: $this);
    }

    /**
     * Set the balance, USD (`'5.00'`).
     *
     * @throws \InvalidArgumentException when `$amount` is not a decimal string with at most 2 fraction digits
     */
    public function setBalance(string $amount): void
    {
        $this->state->balance = MockState::toCents($amount) ?? throw new \InvalidArgumentException("MockOnlineProxy: amount must be a decimal string, got {$amount}");
    }

    /** The balance, USD, as `client->balance()` reports it. */
    public function balance(): string
    {
        return MockState::fromCents($this->state->balance);
    }

    /**
     * Put an offer on sale.
     *
     * @param MockOffer $offer
     */
    public function addOffer(array $offer): void
    {
        $this->state->offers[] = $offer;
    }

    /**
     * Set the stock of the offer of `$country` and `$type`.
     *
     * @param 'private'|'shared' $type
     *
     * @throws \InvalidArgumentException when there is no such offer
     */
    public function setStock(string $country, string $type, int $n): void
    {
        foreach ($this->state->offers as $i => $offer) {
            if ($offer['country'] === $country && $offer['type'] === $type) {
                $this->state->offers[$i]['stock'] = $n;

                return;
            }
        }

        throw new \InvalidArgumentException("MockOnlineProxy: no offer {$country}/{$type}");
    }

    /**
     * Move the clock forward: cooldowns run down and orders expire.
     *
     * @throws \InvalidArgumentException for negative seconds
     */
    public function advanceClock(int $seconds): void
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException('MockOnlineProxy: advanceClock needs seconds >= 0');
        }
        $this->state->now += $seconds;
    }

    /**
     * The order ends now: it moves to `proxies(expired: true)` and its operations answer 400.
     *
     * @throws \InvalidArgumentException when there is no such order
     */
    public function expire(int $orderId): void
    {
        if (!isset($this->state->orders[$orderId])) {
            throw new \InvalidArgumentException("MockOnlineProxy: no order {$orderId}");
        }
        $this->state->orders[$orderId]['stopAt'] = $this->state->now;
    }

    /**
     * The next request (to `$path` only, relative to `/api/`, e.g. `client/v1/order`, when given) answers `$status`
     * with `$body`. Default bodies (`$body` null): `{"message": …}` per status, `{message, errors: {}}` for 422;
     * 429 adds `Retry-After: 60`. `failNext(200, ['error' => 'WARNING_LOW_BALANCE'])` reproduces the billing quirk.
     */
    public function failNext(int $status, mixed $body = null, ?string $path = null): void
    {
        $this->state->failures[] = ['path' => $path, 'status' => $status, 'body' => $body, 'transport' => false];
    }

    /** The next request (to `$path` only, when given) fails at transport level: a non-JSON body with HTTP `$status`. */
    public function failNextTransport(int $status = 502, ?string $path = null): void
    {
        $this->state->failures[] = ['path' => $path, 'status' => $status, 'body' => null, 'transport' => true];
    }

    /**
     * Bought orders, oldest first (copies). Times are seconds since the Unix epoch, `price` is in cents.
     *
     * @return list<MockOrder>
     */
    public function orders(): array
    {
        return array_values($this->state->orders);
    }

    /**
     * Every request received, in order: `method`, `path` (relative to `/api/`), `query` (repeated keys such as
     * `geo_country[]` as lists), `body` (decoded JSON, `null` without one), `headers` (lowercase names).
     *
     * @return list<MockRequest>
     */
    public function requests(): array
    {
        return $this->state->requests;
    }

    /** Back to the constructor's state: balance, offers, clock; no orders, logs or failures. */
    public function reset(): void
    {
        $this->state->reset();
    }

    /** The transport: log request → failure queue → route (unknown 404, wrong method 405) → token 401 → handler. */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $at = strpos($path, '/api/');
        $lower = array_change_key_case($headers);
        $req = [
            'method' => strtoupper($method),
            'path' => $at === false ? ltrim($path, '/') : substr($path, $at + 5),
            'query' => self::query((string) parse_url($url, PHP_URL_QUERY)),
            'body' => $body === null ? null : json_decode($body, true),
            'headers' => $lower,
        ];
        $state = $this->state;
        $state->requests[] = $req;

        $failure = $state->takeFailure($req['path']);
        if ($failure !== null) {
            if ($failure['transport']) {
                return self::html($failure['status'], 'Mock transport failure');
            }

            return self::respond([
                'status' => $failure['status'],
                'json' => $failure['body'] ?? Handlers::defaultBody($failure['status']),
                'headers' => $failure['status'] === 429 ? ['Retry-After' => '60'] : [],
            ]);
        }

        $route = Handlers::route($req['method'], $req['path']);
        if ($route === null) {
            return self::html(404, 'Not Found');
        }
        if ($route === 'method') {
            return self::respond(['status' => 405, 'json' => ['message' => 'The method is not supported for this route.']]);
        }
        [$found, $params] = $route;
        if (!$found['public'] && ($lower['authorization'] ?? null) !== "Bearer {$state->apiKey}") {
            return self::respond(['status' => 401, 'json' => ['message' => 'Unauthenticated.']]);
        }

        return self::respond(Handlers::dispatch($found, $state, $req, $params));
    }

    /**
     * Query string → map; repeated `key[]` values become lists, in order.
     *
     * @return array<string, string|list<string>>
     */
    private static function query(string $query): array
    {
        $out = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$key, $value] = array_map(urldecode(...), explode('=', $pair, 2) + [1 => '']);
            if (str_ends_with($key, '[]')) {
                $prev = $out[$key] ?? [];
                $out[$key] = [...(is_array($prev) ? $prev : [$prev]), $value];
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @param Reply $reply */
    private static function respond(array $reply): Response
    {
        $headers = array_change_key_case($reply['headers'] ?? []);
        if ($reply['status'] === 204) {
            return new Response(204, '', $headers);
        }
        if (isset($reply['text'])) {
            return new Response($reply['status'], $reply['text'], $headers);
        }
        $json = json_encode($reply['json'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return new Response($reply['status'], $json, ['content-type' => 'application/json'] + $headers);
    }

    private static function html(int $status, string $body): Response
    {
        return new Response($status, "<html><body>{$status} {$body}</body></html>", ['content-type' => 'text/html']);
    }
}
