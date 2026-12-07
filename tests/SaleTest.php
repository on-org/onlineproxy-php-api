<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

/** `$client->sale` through a fake transport with the captures as answers. */
final class SaleTest extends TestCase
{
    private const SALE_FILTERS = ['geo_country' => ['DE'], 'geo_region' => [], 'geo_city' => [], 'geo_operator' => [], 'type' => ['private'], 'protocol' => [], 'city_rotation' => false];

    /** @return array<array-key, mixed> */
    private static function order(): array
    {
        $data = self::fixtureArray('put_api_v1_orders_order_flow_200')['data'];
        self::assertIsArray($data);

        return $data;
    }

    public function testCatalogGetsWithoutABearerTokenNoDataWrapper(): void
    {
        $body = self::fixtureArray('get_api_v1_sale_catalog_anon_200');
        $client = $this->client([['json' => $body]]);
        $catalog = $client->sale->catalog();
        self::assertSame($body, $catalog);
        self::assertSame([1, 7, 30], array_column($catalog[0]['periods'], 'period'));
        self::assertSame('v1/sale/catalog', $this->last()['path']);
        self::assertArrayNotHasKey('Authorization', $this->last()['headers']);
    }

    public function testCountriesGetsWithoutATokenUnwrapped(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_sale_countries_anon_200')]]);
        self::assertSame(['AD', 'AE', 'AF'], $client->sale->countries());
        self::assertSame('v1/sale/countries', $this->last()['path']);
        self::assertArrayNotHasKey('Authorization', $this->last()['headers']);
    }

    public function testPoolsGetWithFiltersPeriodAndCityRotation(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_sale_pools_200')]]);
        $pools = $client->sale->pools(['type' => ['shared', 'private']], period: 1, cityRotation: true);
        self::assertSame(['filters' => ['geo_country' => 'US', 'type' => 'private'], 'count' => 2, 'price' => '4.00', 'period' => 1], $pools[2]);
        self::assertSame('Bearer test-key', $this->last()['headers']['Authorization']);
        self::assertSame([['type[]', 'shared'], ['type[]', 'private'], ['period', '1'], ['city_rotation', '1']], $this->last()['query']);
    }

    public function testOfferGetFiltersNestedTypeSingle(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_sale_offer_200')]]);
        $offer = $client->sale->offer(filters: ['type' => 'shared', 'geoCity' => ['Kyiv']], period: 7, price: '3.25', count: 1);
        self::assertSame([['Kyiv'], ['configurable' => false, 'freq' => [3]], false], [$offer['geo_city'], $offer['rotate'], $offer['vpn']]);
        self::assertSame('v1/sale/offer', $this->last()['path']);
        self::assertSame([
            ['filters[geo_city][]', 'Kyiv'],
            ['filters[type]', 'shared'],
            ['period', '7'],
            ['price', '3.25'],
            ['count', '1'],
        ], $this->last()['query']);
    }

    public function testOrderManyPostsUnwrappedOrder(): void
    {
        $order = self::order();
        $client = $this->client([['status' => 201, 'json' => ['data' => $order]], ['status' => 201, 'json' => ['data' => $order]]]);
        self::assertSame($order, $client->sale->orderMany(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50'));
        self::assertSame(['POST', 'v1/sale/order'], [$this->call(0)['method'], $this->call(0)['path']]);
        self::assertSame(['filters' => ['geo_country' => ['DE']], 'period' => 1, 'price' => '2.50'], $this->call(0)['body']);
        $client->sale->orderMany(period: 7, price: '1.00', proxyId: 9, referrerShopId: 'shop1', filters: ['type' => ['private']]);
        self::assertSame(['filters' => ['type' => ['private']], 'period' => 7, 'price' => '1.00', 'proxy_id' => 9, 'referrer_shop_id' => 'shop1'], $this->call(1)['body']);
    }

    public function testBatchOrderPosts(): void
    {
        $batch = ['id' => 4, 'user_id' => 1, 'filters' => self::SALE_FILTERS, 'period' => 7, 'price' => '12.00', 'count' => 3, 'status' => 'new', 'created_at' => 'x', 'updated_at' => 'x'];
        $client = $this->client([['status' => 201, 'json' => ['data' => $batch]]]);
        self::assertSame($batch, $client->sale->batchOrder(filters: ['geoCountry' => ['DE']], period: 7, price: '12.00', count: 3));
        self::assertSame('v1/sale/batchOrder', $this->last()['path']);
        self::assertSame(['filters' => ['geo_country' => ['DE']], 'period' => 7, 'price' => '12.00', 'count' => 3], $this->last()['body']);
    }

    public function testSubscribePosts(): void
    {
        $sub = ['id' => 2, 'user_id' => 1, 'email' => 'me@example.com', 'filters' => self::SALE_FILTERS, 'period' => null, 'check_at' => null, 'satisfied_at' => null, 'created_at' => 'x', 'updated_at' => 'x'];
        $client = $this->client([['status' => 201, 'json' => ['data' => $sub]]]);
        self::assertSame($sub, $client->sale->subscribe(filters: ['geoCountry' => ['DE']], email: 'me@example.com'));
        self::assertSame('v1/sale/order/subscriptions', $this->last()['path']);
        self::assertSame(['filters' => ['geo_country' => ['DE']], 'email' => 'me@example.com'], $this->last()['body']);
    }

    public function testDeferredOrdersGetWithStatusAndRecent(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_deferred-orders_200')], ['json' => ['data' => []]]]);
        self::assertSame([], $client->sale->deferredOrders());
        $client->sale->deferredOrders(status: 'pending', recent: true);
        self::assertSame('v1/deferred-orders', $this->call(0)['path']);
        self::assertSame([[], [['status', 'pending'], ['recent', '1']]], array_column($this->transport->calls, 'query'));
    }

    public function testCreateDeferredOrderPosts(): void
    {
        $deferred = ['id' => 3, 'status' => 'new', 'price' => '2.50'];
        $client = $this->client([['status' => 201, 'json' => ['data' => $deferred]]]);
        self::assertSame($deferred, $client->sale->createDeferredOrder(period: 1, price: '2.50'));
        self::assertSame(['POST', 'v1/deferred-orders', ['period' => 1, 'price' => '2.50']], [$this->last()['method'], $this->last()['path'], $this->last()['body']]);
    }
}
