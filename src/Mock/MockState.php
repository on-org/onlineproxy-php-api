<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Mock;

/**
 * State of the mock backend. `MockState` is the single owner of everything the fake API remembers: balance,
 * offers, orders (= proxies) with their rotation times and fingerprints, recoveries, deferred orders, batch orders,
 * subscriptions, feedback, the failure queue, the request log, the id counter and the clock. Handlers (`Handlers`)
 * read and change it only through this object.
 *
 * Deterministic: ids, logins, ports and rotation tokens come from one counter; time is a fixed epoch moved only by
 * `advanceClock`. Money is kept in integer cents.
 *
 * @internal used by `MockOnlineProxy`; not part of the public API
 *
 * @phpstan-type MockOffer array{
 *     country: string,
 *     type: 'private'|'shared',
 *     operator: string,
 *     city: string,
 *     region?: string,
 *     protocol: list<'http'|'socks5'>,
 *     prices: array<int, string>,
 *     stock: int,
 *     cityRotation?: bool,
 * }
 * @phpstan-type MockOrder array{
 *     id: int,
 *     proxyId: int,
 *     country: string,
 *     region: string,
 *     city: string,
 *     operator: string,
 *     type: 'private'|'shared',
 *     protocol: 'http'|'socks5',
 *     protocols: list<'http'|'socks5'>,
 *     login: string,
 *     password: string,
 *     host: string,
 *     port: int,
 *     token: string,
 *     cityRotation: bool,
 *     rotateIpFreq: int,
 *     rotateCityFreq: int,
 *     fingerprint: string|null,
 *     price: int,
 *     period: int,
 *     periods: list<int>,
 *     prolongPeriod: int|null,
 *     batchOrderId: int|null,
 *     startAt: int,
 *     stopAt: int,
 *     updatedAt: int,
 *     rotatedByTokenAt: int|null,
 *     rotatedByOrderAt: int|null,
 *     rotatedCityAt: int|null,
 *     protocolChanges: int,
 * }
 * @phpstan-type MockRequest array{
 *     method: string,
 *     path: string,
 *     query: array<string, string|list<string>>,
 *     body: mixed,
 *     headers: array<string, string>,
 * }
 * @phpstan-type MockFailure array{path: string|null, status: int, body: mixed, transport: bool}
 * @phpstan-type MockRecovery array{id: int, orderId: int, replaceAllowed: bool, at: int}
 * @phpstan-type MockFeedback array{id: int, orderId: int, rating: bool|null, review: string|null, createdAt: int, updatedAt: int}
 * @phpstan-type MockSaleFilters array<string, list<string>|bool>
 * @phpstan-type MockDeferred array{id: int, filters: MockSaleFilters, period: int, price: int, proxyId: int|null, at: int}
 * @phpstan-type MockSubscription array{id: int, email: string, filters: MockSaleFilters, period: int|null, at: int}
 */
final class MockState
{
    public const USER_ID = 1;
    public const PERIODS = [1, 7, 14, 30];
    public const FINGERPRINTS = ['Windows 7', 'Windows', 'Linux', 'MacOS X', 'Android', 'iOS (low speed!)'];

    /** @var list<MockOffer> */
    public const DEFAULT_OFFERS = [
        [
            'country' => 'DE',
            'type' => 'private',
            'operator' => 'Vodafone',
            'city' => 'Berlin',
            'region' => 'Land Berlin',
            'protocol' => ['http', 'socks5'],
            'prices' => [1 => '2.50', 7 => '12.00', 30 => '40.00'],
            'stock' => 5,
        ],
        [
            'country' => 'US',
            'type' => 'shared',
            'operator' => 'Verizon',
            'city' => 'New York',
            'region' => 'New York',
            'protocol' => ['http', 'socks5'],
            'prices' => [1 => '0.90', 7 => '5.00', 30 => '18.00'],
            'stock' => 5,
        ],
    ];

    /** 2026-01-01T00:00:00Z. */
    public const EPOCH = 1_767_225_600;

    /** Cents. */
    public int $balance = 0;
    /** @var list<MockOffer> */
    public array $offers = [];
    /** @var array<int, MockOrder> id → order, oldest first */
    public array $orders = [];
    /** @var array<int, MockRecovery> */
    public array $recoveries = [];
    /** @var array<int, MockFeedback> order id → feedback */
    public array $feedback = [];
    /** @var list<MockDeferred> */
    public array $deferred = [];
    /** @var list<MockSubscription> */
    public array $subscriptions = [];
    /** @var array<int, int> batch order id → created at */
    public array $batches = [];
    /** @var list<MockRequest> */
    public array $requests = [];
    /** @var list<MockFailure> */
    public array $failures = [];
    /** Source of every id, login, port and token. */
    public int $seq = 0;
    /** Seconds since the Unix epoch. */
    public int $now = 0;

    /**
     * @param int             $startBalance cents
     * @param list<MockOffer> $startOffers
     * @param int             $startClock   seconds since the Unix epoch
     */
    public function __construct(
        public readonly string $apiKey,
        private readonly int $startBalance,
        private readonly array $startOffers,
        private readonly int $startClock,
    ) {
        $this->reset();
    }

    public function reset(): void
    {
        $this->balance = $this->startBalance;
        $this->offers = $this->startOffers;
        $this->orders = [];
        $this->recoveries = [];
        $this->feedback = [];
        $this->deferred = [];
        $this->subscriptions = [];
        $this->batches = [];
        $this->requests = [];
        $this->failures = [];
        $this->seq = 0;
        $this->now = $this->startClock;
    }

    /** `"2.50"` → 250. Only plain decimals with at most 2 fraction digits; anything else is `null`. */
    public static function toCents(mixed $money): ?int
    {
        if (!is_string($money) || preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $money, $m) !== 1) {
            return null;
        }
        $cents = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    /** 250 → `"2.50"`. */
    public static function fromCents(int $cents): string
    {
        $abs = abs($cents);

        return ($cents < 0 ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** `YYYY-MM-DDTHH:MM:SS.000000Z`, the form the backend sends. */
    public static function iso(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', $seconds) . '.000000Z';
    }

    public function nextId(): int
    {
        return ++$this->seq;
    }

    /**
     * Remove and return the first queued failure that applies to `$path`.
     *
     * @return MockFailure|null
     */
    public function takeFailure(string $path): ?array
    {
        foreach ($this->failures as $i => $failure) {
            if ($failure['path'] === null || $failure['path'] === $path) {
                array_splice($this->failures, $i, 1);

                return $failure;
            }
        }

        return null;
    }

    /**
     * Whether the order is running now (not expired).
     *
     * @param MockOrder $order
     */
    public function active(array $order): bool
    {
        return $order['stopAt'] > $this->now;
    }

    /**
     * Buy one proxy of offer `$offer` (index in `offers`) for `$period` at `$price` cents: stock −1, balance −price.
     *
     * @param 'http'|'socks5' $protocol
     *
     * @return MockOrder
     */
    public function buy(int $offer, int $period, int $price, string $protocol, ?int $batchOrderId = null): array
    {
        $id = $this->nextId();
        $o = $this->offers[$offer];
        $this->offers[$offer]['stock'] = $o['stock'] - 1;
        $this->balance -= $price;
        $order = [
            'id' => $id,
            'proxyId' => 10_000 + $id,
            'country' => $o['country'],
            'region' => $o['region'] ?? $o['city'],
            'city' => $o['city'],
            'operator' => $o['operator'],
            'type' => $o['type'],
            'protocol' => $protocol,
            'protocols' => $o['protocol'],
            'login' => "user{$id}",
            'password' => "pass{$id}",
            'host' => "proxy{$id}.mock.invalid",
            'port' => 10_000 + $id,
            'token' => 't' . str_pad((string) $id, 63, '0', STR_PAD_LEFT),
            'cityRotation' => $o['cityRotation'] ?? $o['type'] === 'private',
            'rotateIpFreq' => 0,
            'rotateCityFreq' => 0,
            'fingerprint' => null,
            'price' => $price,
            'period' => $period,
            'periods' => array_values(array_filter(self::PERIODS, static fn (int $p) => isset($o['prices'][$p]))),
            'prolongPeriod' => null,
            'batchOrderId' => $batchOrderId,
            'startAt' => $this->now,
            'stopAt' => $this->now + $period * 86_400,
            'updatedAt' => $this->now,
            'rotatedByTokenAt' => null,
            'rotatedByOrderAt' => null,
            'rotatedCityAt' => null,
            'protocolChanges' => 0,
        ];
        $this->orders[$id] = $order;

        return $order;
    }
}
