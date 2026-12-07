<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\TransportError;

/**
 * Catalog and purchases (`v1/sale`, `v1/deferred-orders`): `$client->sale`.
 *
 * @phpstan-import-type ProxyType from ClientApi
 * @phpstan-import-type Protocol from ClientApi
 * @phpstan-import-type ProxyFilter from ClientApi
 * @phpstan-import-type OrderFilter from ClientApi
 * @phpstan-import-type Order from OrdersApi
 *
 * @phpstan-type Period 1|7|14|30
 * @phpstan-type OfferFilter array{
 *     type: ProxyType,
 *     geoCountry?: list<string>,
 *     geoRegion?: list<string>,
 *     geoCity?: list<string>,
 *     geoOperator?: list<string>,
 *     protocol?: list<Protocol>,
 *     cityRotation?: bool,
 * }
 * @phpstan-type CatalogTypePrice array{type: ProxyType, price: string|null}
 * @phpstan-type CatalogItem array{
 *     country: string,
 *     types: list<CatalogTypePrice>,
 *     periods: list<array{period: 1|7|30, types: list<CatalogTypePrice>}>,
 * }
 * @phpstan-type Pool array{filters: array{geo_country: string, type: ProxyType}, count: int, price: string, period: Period}
 * @phpstan-type Offer array{
 *     geo_city: list<string>,
 *     geo_operator: list<string>,
 *     rotate: array{configurable: bool, freq: list<int>|null}|null,
 *     network: list<'3g'|'4g'|'5g'>,
 *     vpn: bool,
 *     fingerprint_supported: bool,
 * }
 * @phpstan-type SaleFilters array{
 *     geo_country: list<string>,
 *     geo_region: list<string>,
 *     geo_city: list<string>,
 *     geo_operator: list<string>,
 *     type: list<ProxyType>,
 *     protocol: list<Protocol>,
 *     city_rotation: bool,
 * }
 * @phpstan-type BatchOrder array{
 *     id: int,
 *     user_id: int,
 *     filters: SaleFilters,
 *     period: Period,
 *     price: string,
 *     count: int,
 *     status: 'new'|'in_progress'|'success'|'low_balance'|'out_of_stock'|'failed'|'expired'|'timeout',
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type Subscription array{
 *     id: int,
 *     user_id: int,
 *     email: string,
 *     filters: SaleFilters,
 *     period: Period|null,
 *     check_at: string|null,
 *     satisfied_at: string|null,
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type DeferredOrderStatus 'new'|'pending'|'success'|'missing'|'low_balance'|'failed'|'expired'
 * @phpstan-type DeferredOrder array{
 *     id: int,
 *     user_id: int,
 *     payment_order_id: int|null,
 *     shop_user_id: int|null,
 *     proxy_id: int|null,
 *     filters: SaleFilters,
 *     period: Period,
 *     price: string,
 *     test_allow_real: bool,
 *     status: DeferredOrderStatus,
 *     order_id: int|null,
 *     created_at: string,
 *     updated_at: string,
 * }
 */
final class SaleApi
{
    /** @internal created by `OnlineProxy` */
    public function __construct(private readonly Requester $requester)
    {
    }

    /**
     * Public price overview per country (no token needed).
     *
     * @return list<CatalogItem>
     *
     * @throws ApiError|TransportError
     */
    public function catalog(): array
    {
        /** @var list<CatalogItem> */
        return $this->requester->json('GET', 'v1/sale/catalog', auth: false);
    }

    /**
     * Country codes enabled for the catalog, sorted (no token needed). Not a list of countries in stock.
     *
     * @return list<string>
     *
     * @throws ApiError|TransportError
     */
    public function countries(): array
    {
        /** @var list<string> */
        return Normalize::data($this->requester->json('GET', 'v1/sale/countries', auth: false));
    }

    /**
     * Sale pools: one item per period, country, type and price, with the stock at that price.
     *
     * @param ProxyFilter $filter
     * @param Period|null $period
     * @param bool|null   $cityRotation `true` — only offers with city rotation
     *
     * @return list<Pool>
     *
     * @throws ApiError|TransportError
     */
    public function pools(array $filter = [], ?int $period = null, ?bool $cityRotation = null): array
    {
        $query = Normalize::filters($filter) + ['period' => $period, 'city_rotation' => $cityRotation];

        /** @var list<Pool> */
        return Normalize::data($this->requester->json('GET', 'v1/sale/pools', $query));
    }

    /**
     * What `$count` purchases of the pool (`filters['type']`, `$period`, `$price`) would get.
     *
     * @param OfferFilter $filters `type` is a single required value here
     * @param Period      $period
     * @param int         $count   1–10
     *
     * @return Offer
     *
     * @throws ApiError|TransportError
     */
    public function offer(array $filters, int $period, string $price, int $count): array
    {
        $type = $filters['type'] ?? null;
        unset($filters['type']);

        /** @var Offer */
        return $this->requester->json('GET', 'v1/sale/offer', [
            'filters' => Normalize::filters($filters) + ['type' => $type],
            'period' => $period,
            'price' => $price,
            'count' => $count,
        ]);
    }

    /**
     * Buys one proxy from the pool with this `$period` and `$price` (bonus balance first, then money). Showcase
     * purchase: `$proxyId` with `$referrerShopId`. 400 `Insufficient funds.` / `No proxies available to order`.
     *
     * @param Period      $period
     * @param string      $price   a pool `price` of `pools()`
     * @param OrderFilter $filters
     *
     * @return Order
     *
     * @throws ApiError|TransportError
     */
    public function orderMany(int $period, string $price, array $filters = [], ?int $proxyId = null, ?string $referrerShopId = null): array
    {
        /** @var Order */
        return Normalize::data($this->requester->json('POST', 'v1/sale/order', body: self::purchase($filters, $period, $price) + Normalize::compact([
            'proxy_id' => $proxyId,
            'referrer_shop_id' => $referrerShopId,
        ])));
    }

    /**
     * Queues the purchase of `$count` (2–10) proxies from one pool; bought by a background job.
     *
     * @param Period      $period
     * @param OrderFilter $filters
     *
     * @return BatchOrder
     *
     * @throws ApiError|TransportError
     */
    public function batchOrder(int $period, string $price, int $count, array $filters = []): array
    {
        /** @var BatchOrder */
        return Normalize::data($this->requester->json('POST', 'v1/sale/batchOrder', body: self::purchase($filters, $period, $price) + ['count' => $count]));
    }

    /**
     * E-mail notification once matching proxies are in stock. An identical open subscription is returned as is.
     *
     * @param OrderFilter $filters
     * @param Period|null $period  `null` — any period
     *
     * @return Subscription
     *
     * @throws ApiError|TransportError
     */
    public function subscribe(string $email, array $filters = [], ?int $period = null): array
    {
        $wire = Normalize::filters($filters);

        /** @var Subscription */
        return Normalize::data($this->requester->json('POST', 'v1/sale/order/subscriptions', body: Normalize::compact([
            'filters' => $wire === [] ? null : $wire,
            'period' => $period,
            'email' => $email,
        ])));
    }

    /**
     * Your deferred orders (not paginated).
     *
     * @param DeferredOrderStatus|null $status
     * @param bool|null                $recent `true` — only those updated within the last 30 minutes
     *
     * @return list<DeferredOrder>
     *
     * @throws ApiError|TransportError
     */
    public function deferredOrders(?string $status = null, ?bool $recent = null): array
    {
        /** @var list<DeferredOrder> */
        return Normalize::data($this->requester->json('GET', 'v1/deferred-orders', ['status' => $status, 'recent' => $recent]));
    }

    /**
     * Saves a purchase to run after a balance top-up that references it. No debit now.
     *
     * @param Period      $period
     * @param OrderFilter $filters
     *
     * @return DeferredOrder
     *
     * @throws ApiError|TransportError
     */
    public function createDeferredOrder(int $period, string $price, array $filters = [], ?int $proxyId = null, ?string $referrerShopId = null): array
    {
        /** @var DeferredOrder */
        return Normalize::data($this->requester->json('POST', 'v1/deferred-orders', body: self::purchase($filters, $period, $price) + Normalize::compact([
            'proxy_id' => $proxyId,
            'referrer_shop_id' => $referrerShopId,
        ])));
    }

    /**
     * `filters` (omitted when empty), `period`, `price` of a purchase body.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private static function purchase(array $filters, int $period, string $price): array
    {
        $wire = Normalize::filters($filters);

        return ($wire === [] ? [] : ['filters' => $wire]) + ['period' => $period, 'price' => $price];
    }
}
