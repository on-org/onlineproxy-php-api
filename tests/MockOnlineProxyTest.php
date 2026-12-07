<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\AuthError;
use onOrg\OnlineProxyApi\Exception\BannedError;
use onOrg\OnlineProxyApi\Exception\NotFoundError;
use onOrg\OnlineProxyApi\Exception\RateLimitError;
use onOrg\OnlineProxyApi\Exception\TransportError;
use onOrg\OnlineProxyApi\Exception\ValidationError;
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;
use onOrg\OnlineProxyApi\OnlineProxy;

/**
 * MockOnlineProxy through the real client: every operation, every control helper, errors and cooldowns.
 *
 * @phpstan-import-type Proxy from \onOrg\OnlineProxyApi\ClientApi
 */
final class MockOnlineProxyTest extends TestCase
{
    /**
     * A mock with one DE private proxy bought for a day.
     *
     * @return array{MockOnlineProxy, OnlineProxy, Proxy}
     */
    private static function withProxy(): array
    {
        $mock = new MockOnlineProxy();
        $client = $mock->client();

        return [$mock, $client, $client->client->order(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50')];
    }

    /** @param Proxy $proxy */
    private static function url(array $proxy): string
    {
        self::assertIsString($proxy['rotate_ip_url']);

        return $proxy['rotate_ip_url'];
    }

    /**
     * @param class-string<\Throwable> $class
     * @param array<string, mixed>     $props  public properties expected on the error (`status`, `errors`, …)
     */
    private function assertThrows(string $class, callable $fn, ?string $message = null, array $props = []): \Throwable
    {
        $error = $this->caught($fn);
        self::assertInstanceOf($class, $error, $error->getMessage());
        if ($message !== null) {
            self::assertSame($message, $error->getMessage());
        }
        foreach ($props as $name => $value) {
            self::assertSame($value, $error->{$name}, $name);
        }

        return $error;
    }

    // ----- auth and transport -----

    public function testAMissingOrWrongTokenIs401AuthError(): void
    {
        $mock = new MockOnlineProxy();
        foreach (['nope', ''] as $key) {
            $this->assertThrows(AuthError::class, static fn () => $mock->client(apiKey: $key)->client->balance(), 'Unauthenticated.', ['status' => 401]);
        }
    }

    public function testRotateCatalogAndCountriesNeedNoToken(): void
    {
        $anon = (new MockOnlineProxy())->client(apiKey: '');
        self::assertCount(2, $anon->sale->catalog());
        self::assertSame(['DE', 'US'], $anon->sale->countries());
        $this->assertThrows(ApiError::class, static fn () => $anon->client->rotate(str_repeat('t', 64)), props: ['status' => 400]);
        $this->assertThrows(AuthError::class, static fn () => $anon->sale->pools());
    }

    public function testWorksAsTheTransportOfAClientBuiltByHandWithAnyBaseUrlLogsRequests(): void
    {
        $mock = new MockOnlineProxy(apiKey: 'k', balance: '5.00');
        $client = new OnlineProxy(apiKey: 'k', lang: 'de', transport: $mock->transport);
        self::assertSame(['balance' => '5.00'], $client->client->balance());
        $client->client->tariffs(['geoCountry' => ['DE']]);
        $requests = $mock->requests();
        self::assertCount(2, $requests);
        self::assertSame(['GET', 'client/v1/balance', ['lang' => 'de'], null], [$requests[0]['method'], $requests[0]['path'], $requests[0]['query'], $requests[0]['body']]);
        self::assertSame(['Bearer k', 'application/json'], [$requests[0]['headers']['authorization'], $requests[0]['headers']['accept']]);
        self::assertSame(['GET', 'client/v1/tariffs', ['geo_country[]' => ['DE'], 'lang' => 'de']], [$requests[1]['method'], $requests[1]['path'], $requests[1]['query']]);
    }

    public function testAnUnknownRouteIsANonJson404AnUnknownRecoveryNotFoundError(): void
    {
        $mock = new MockOnlineProxy();
        self::assertSame(404, $mock->transport->send('GET', 'https://x.test/api/nope', [], null, 1.0)->status);
        self::assertSame(405, $mock->transport->send('PUT', 'https://x.test/api/v1/sale/catalog', [], null, 1.0)->status);
        $this->assertThrows(NotFoundError::class, static fn () => $mock->client()->orders->recovery(1));
    }

    // ----- client API -----

    public function testFiltersValuesOfOffersInStockGeoCountryOverTwoCountriesComesAsAnObject(): void
    {
        $mock = new MockOnlineProxy();
        $client = $mock->client();
        self::assertSame([
            'geo_country' => ['DE', 'US'],
            'geo_region' => ['Land Berlin', 'New York'],
            'geo_city' => [['geo_city' => 'Berlin', 'geo_country' => 'DE'], ['geo_city' => 'New York', 'geo_country' => 'US']],
            'geo_operator' => [['geo_operator' => 'Vodafone', 'geo_country' => 'DE'], ['geo_operator' => 'Verizon', 'geo_country' => 'US']],
            'type' => ['private', 'shared'],
            'protocol' => ['http', 'socks5'],
        ], $client->client->filters());
        $mock->addOffer(['country' => 'GB', 'type' => 'shared', 'operator' => 'EE', 'city' => 'London', 'protocol' => ['http'], 'prices' => [1 => '1.00'], 'stock' => 1]);
        $raw = $mock->transport->send('GET', 'https://x.test/api/client/v1/filters', ['Authorization' => 'Bearer mock-key'], null, 1.0);
        self::assertStringContainsString('"geo_country":{"0":"DE","2":"US","4":"GB"}', $raw->body);
        self::assertSame(['DE', 'US', 'GB'], $client->client->filters()['geo_country']);
        self::assertSame(['US'], $client->client->filters(['type' => ['shared'], 'protocol' => ['socks5']])['geo_country']);
        $mock->setStock('US', 'shared', 0);
        self::assertSame(['GB'], $client->client->filters(['type' => ['shared']])['geo_country']);
    }

    public function testTariffsMinimumPricePerPeriodAmongMatchingOffers(): void
    {
        $client = (new MockOnlineProxy())->client();
        self::assertSame([['period' => 1, 'price' => '0.90'], ['period' => 7, 'price' => '5.00'], ['period' => 30, 'price' => '18.00']], $client->client->tariffs());
        self::assertSame([['period' => 1, 'price' => '2.50'], ['period' => 7, 'price' => '12.00'], ['period' => 30, 'price' => '40.00']], $client->client->tariffs(['geoCountry' => ['DE']]));
        self::assertSame([], $client->client->tariffs(['geoCountry' => ['FR']]));
    }

    public function testOrder201ProxyStockAndBalanceDownDeterministicToken(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        self::assertSame([
            'id' => 1,
            'login' => 'user1',
            'password' => 'pass1',
            'protocol' => 'http',
            'host' => 'proxy1.mock.invalid',
            'port' => 10001,
            'geo_country' => 'DE',
            'geo_city' => 'Berlin',
            'geo_operator' => 'Vodafone',
            'private' => true,
            'rotate_ip_url' => 'https://onlineproxy.io/api/client/v1/rotate?token=t' . str_pad('1', 63, '0', STR_PAD_LEFT),
            'rotate_ip_freq' => 0,
            'rotate_ip_freq_options' => null,
            'city_rotation' => true,
            'rotate_city_freq' => 0,
            'start_at' => '2026-01-01T00:00:00.000000Z',
            'stop_at' => '2026-01-02T00:00:00.000000Z',
        ], $proxy);
        self::assertSame('97.50', $mock->balance());
        self::assertSame(['balance' => '97.50'], $client->client->balance());
        self::assertCount(1, $mock->orders());
        $socks = $client->client->order(filters: ['geoCountry' => ['US'], 'protocol' => ['socks5']], period: 7, price: '5.00');
        self::assertSame(['socks5', false, false], [$socks['protocol'], $socks['private'], $socks['city_rotation']]);
    }

    public function testOrder422ForMissingOrInvalidPeriodAndPrice400ForAWrongPriceNoStockOrLowBalance(): void
    {
        $mock = new MockOnlineProxy(balance: '1.00');
        $client = $mock->client();
        $this->assertThrows(ValidationError::class, static fn () => $client->client->order(period: 0, price: '1'), props: ['errors' => ['period' => ['The selected period is invalid.']]]);
        $missing = $mock->transport->send('POST', 'https://x.test/api/client/v1/order', ['Authorization' => 'Bearer mock-key'], '{}', 1.0);
        self::assertSame(422, $missing->status);
        self::assertStringContainsString('"message":"The period field is required. (and 1 more error)"', $missing->body);
        $de = ['geoCountry' => ['DE']];
        $this->assertThrows(ApiError::class, static fn () => $client->client->order(filters: $de, period: 1, price: '2.40'), 'No proxies available to order', ['status' => 400]);
        $this->assertThrows(ApiError::class, static fn () => $client->client->order(filters: $de, period: 1, price: '2.50'), 'Low Balance', ['status' => 400]);
        $mock->setBalance('100.00');
        $mock->setStock('DE', 'private', 0);
        $this->assertThrows(ApiError::class, static fn () => $client->client->order(filters: $de, period: 1, price: '2.50'), props: ['status' => 400]);
    }

    public function testProxiesProxyExpireAdvanceClockActiveVsFinished(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        self::assertSame([$proxy['id']], array_column($client->client->proxies(), 'id'));
        self::assertSame([], $client->client->proxies(expired: true));
        $mock->advanceClock(86_400);
        self::assertSame([], $client->client->proxies());
        self::assertSame([$proxy['id']], array_column($client->client->proxies(expired: true), 'id'));
        self::assertSame($proxy['id'], $client->client->proxy($proxy['id'])['id']);
        $this->assertThrows(NotFoundError::class, static fn () => $client->client->proxy(99), 'Order not found.');

        $second = $client->client->order(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50');
        $mock->expire($second['id']);
        self::assertSame([], $client->client->proxies());
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $mock->expire(99));
    }

    public function testUpdateProxyValuesChange422Above60OrUnsupportedCityRotation400WhenExpired(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        $updated = $client->client->updateProxy($proxy['id'], rotateIpFreq: 5, rotateCityFreq: 2);
        self::assertSame([5, 2], [$updated['rotate_ip_freq'], $updated['rotate_city_freq']]);
        $this->assertThrows(ValidationError::class, static fn () => $client->client->updateProxy($proxy['id'], rotateIpFreq: 61), props: [
            'errors' => ['rotate_ip_freq' => ['The rotate ip freq must not be greater than 60.']],
        ]);
        $shared = $client->client->order(filters: ['geoCountry' => ['US']], period: 1, price: '0.90');
        $this->assertThrows(ValidationError::class, static fn () => $client->client->updateProxy($shared['id'], rotateCityFreq: 8));
        $mock->expire($proxy['id']);
        $this->assertThrows(ApiError::class, static fn () => $client->client->updateProxy($proxy['id'], rotateIpFreq: 0), 'Proxy expired.', ['status' => 400]);
    }

    public function testRotateCity202Then429WithRetryAfterThenAllowedAfterAdvanceClock(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        self::assertTrue($client->client->rotateCity($proxy['id']));
        $mock->advanceClock(30);
        $this->assertThrows(RateLimitError::class, static fn () => $client->client->rotateCity($proxy['id']), 'Too many attempts. Try again in 150 seconds.', ['retryAfter' => 150]);
        $mock->advanceClock(150);
        self::assertTrue($client->client->rotateCity($proxy['id']));
        $shared = $client->client->order(filters: ['geoCountry' => ['US']], period: 1, price: '0.90');
        $this->assertThrows(ApiError::class, static fn () => $client->client->rotateCity($shared['id']), props: ['status' => 400]);
    }

    public function testFingerprintProfilesSetResetUnknownValue422SharedProxy400(): void
    {
        [, $client, $proxy] = self::withProxy();
        $profiles = $client->client->fingerprintProfiles($proxy['id']);
        self::assertNull($profiles['current']);
        self::assertContains('Linux', $profiles['profiles']);
        self::assertTrue($client->client->setFingerprint($proxy['id'], 'Linux'));
        self::assertSame('Linux', $client->client->fingerprintProfiles($proxy['id'])['current']);
        $this->assertThrows(ValidationError::class, static fn () => $client->client->setFingerprint($proxy['id'], 'BeOS'), props: ['errors' => ['fingerprint' => ['Invalid fingerprint value.']]]);
        self::assertTrue($client->client->setFingerprint($proxy['id'], null));
        self::assertNull($client->client->fingerprintProfiles($proxy['id'])['current']);
        $shared = $client->client->order(filters: ['geoCountry' => ['US']], period: 1, price: '0.90');
        $this->assertThrows(ApiError::class, static fn () => $client->client->fingerprintProfiles($shared['id']), "Provider doesn't support fingerprint.", ['status' => 400]);
        $this->assertThrows(ApiError::class, static fn () => $client->client->setFingerprint($shared['id'], null), props: ['status' => 400]);
        $this->assertThrows(ValidationError::class, static fn () => $client->client->setFingerprint($shared['id'], 'Linux'), props: ['status' => 422]);
    }

    public function testRotateByToken202429Within120s400UnknownOrExpired422Missing(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        $url = self::url($proxy);
        self::assertTrue($client->client->rotate($url));
        $requests = $mock->requests();
        self::assertArrayNotHasKey('authorization', end($requests)['headers'] ?? []);
        $mock->advanceClock(119);
        $this->assertThrows(RateLimitError::class, static fn () => $client->client->rotate($url), 'Too many attempts. Try again in 1 seconds.', ['retryAfter' => 1]);
        $mock->advanceClock(1);
        self::assertTrue($client->client->rotate($url));
        $this->assertThrows(ApiError::class, static fn () => $client->client->rotate(str_repeat('u', 64)), "Proxy expired or doesn't exist.", ['status' => 400]);
        $this->assertThrows(ValidationError::class, static fn () => $client->client->rotate(''), props: ['errors' => ['token' => ['The token field is required.']]]);
        $mock->expire($proxy['id']);
        $mock->advanceClock(200);
        $this->assertThrows(ApiError::class, static fn () => $client->client->rotate($url), props: ['status' => 400]);
    }

    // ----- sale -----

    public function testCatalogSharedThenPrivatePeriods1730NullWhenOutOfStock(): void
    {
        [$de, $us] = (new MockOnlineProxy())->client()->sale->catalog();
        $types = static fn (?string $shared, ?string $private): array => [['type' => 'shared', 'price' => $shared], ['type' => 'private', 'price' => $private]];
        self::assertSame([
            'country' => 'DE',
            'types' => $types(null, '2.50'),
            'periods' => [
                ['period' => 1, 'types' => $types(null, '2.50')],
                ['period' => 7, 'types' => $types(null, '12.00')],
                ['period' => 30, 'types' => $types(null, '40.00')],
            ],
        ], $de);
        self::assertSame($types('0.90', null), $us['types']);
    }

    public function testPoolsOneItemPerPeriodCountryTypeAndPriceWithTheStock(): void
    {
        $client = (new MockOnlineProxy())->client();
        self::assertSame([['filters' => ['geo_country' => 'DE', 'type' => 'private'], 'count' => 5, 'price' => '12.00', 'period' => 7]], $client->sale->pools(['geoCountry' => ['DE']], period: 7));
        self::assertCount(6, $client->sale->pools());
        self::assertCount(3, $client->sale->pools(cityRotation: true));
    }

    public function testOfferCharacteristics400WhenTheStockIsShort422ForABadCount(): void
    {
        $client = (new MockOnlineProxy())->client();
        self::assertSame([
            'geo_city' => ['Berlin'],
            'geo_operator' => ['Vodafone'],
            'rotate' => ['configurable' => true, 'freq' => null],
            'network' => ['4g'],
            'vpn' => false,
            'fingerprint_supported' => true,
        ], $client->sale->offer(filters: ['type' => 'private'], period: 1, price: '2.50', count: 5));
        $this->assertThrows(ApiError::class, static fn () => $client->sale->offer(filters: ['type' => 'private'], period: 1, price: '2.50', count: 6), props: ['status' => 400]);
        $error = $this->assertThrows(ValidationError::class, static fn () => $client->sale->offer(filters: ['type' => 'private'], period: 1, price: '2.50', count: 11));
        self::assertInstanceOf(ValidationError::class, $error);
        self::assertArrayHasKey('count', $error->errors);
    }

    public function testOrderManyAtThePoolPrice400ForAnotherPriceOrLowFunds422ForAShowcaseProxy(): void
    {
        $mock = new MockOnlineProxy(balance: '3.00');
        $client = $mock->client();
        $order = $client->sale->orderMany(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50');
        self::assertSame(
            [1, '2.50', '0.75', '1.75', 'IPv4', 'Land Berlin', null],
            [$order['id'], $order['price'], $order['fee'], $order['income'], $order['ip_version'], $order['geo_region'], $order['batch_order_id']],
        );
        self::assertSame('0.50', $mock->balance());
        $this->assertThrows(ApiError::class, static fn () => $client->sale->orderMany(period: 1, price: '2.49'), 'No proxies available to order');
        $this->assertThrows(ApiError::class, static fn () => $client->sale->orderMany(period: 1, price: '2.50'), 'Insufficient funds.');
        $this->assertThrows(ValidationError::class, static fn () => $client->sale->orderMany(period: 1, price: '2.50', proxyId: 1, referrerShopId: 'x'), props: [
            'status' => 422,
            'errors' => ['proxy_id' => ['The proxy_id is invalid.']],
        ]);
    }

    public function testBatchOrderAllOrNothingCreatedOrdersCarryBatchOrderId(): void
    {
        $mock = new MockOnlineProxy();
        $client = $mock->client();
        $batch = $client->sale->batchOrder(filters: ['geoCountry' => ['US']], period: 1, price: '0.90', count: 3);
        self::assertSame([1, 3, 'new', '0.90', ['US'], [], false], [
            $batch['id'], $batch['count'], $batch['status'], $batch['price'], $batch['filters']['geo_country'], $batch['filters']['type'], $batch['filters']['city_rotation'],
        ]);
        self::assertSame([1, 1, 1], array_column($mock->orders(), 'batchOrderId'));
        self::assertSame('97.30', $mock->balance());
        $this->assertThrows(ApiError::class, static fn () => $client->sale->batchOrder(period: 1, price: '0.90', count: 3), props: ['status' => 400]);
        self::assertCount(3, $mock->orders());
        self::assertSame([1, 1, 1], array_column($client->orders->list()['data'], 'batch_order_id'));
    }

    public function testSubscribe201AnIdenticalOne200400WhileInStock429At25(): void
    {
        $mock = new MockOnlineProxy();
        $client = $mock->client();
        $de = ['geoCountry' => ['DE']];
        $this->assertThrows(ApiError::class, static fn () => $client->sale->subscribe(filters: $de, email: 'me@example.com'), 'Proxy in stock', ['status' => 400]);
        $mock->setStock('DE', 'private', 0);
        $sub = $client->sale->subscribe(filters: $de, period: 7, email: 'me@example.com');
        self::assertSame(['me@example.com', 7, null, ['DE']], [$sub['email'], $sub['period'], $sub['satisfied_at'], $sub['filters']['geo_country']]);
        self::assertSame($sub, $client->sale->subscribe(filters: $de, period: 7, email: 'me@example.com'));
        for ($i = 1; $i < 25; ++$i) {
            $client->sale->subscribe(filters: $de, email: "u{$i}@example.com");
        }
        $this->assertThrows(RateLimitError::class, static fn () => $client->sale->subscribe(filters: $de, email: 'last@example.com'), props: ['retryAfter' => null]);
        $this->assertThrows(ValidationError::class, static fn () => $client->sale->subscribe(email: 'not-an-email'));
    }

    public function testDeferredOrdersCreateNoDebitListFilterByStatusAndRecent(): void
    {
        $mock = new MockOnlineProxy(balance: '0.00');
        $client = $mock->client();
        $deferred = $client->sale->createDeferredOrder(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50');
        self::assertSame(['new', '2.50', null, ['DE']], [$deferred['status'], $deferred['price'], $deferred['order_id'], $deferred['filters']['geo_country']]);
        self::assertSame('0.00', $mock->balance());
        self::assertSame([$deferred], $client->sale->deferredOrders());
        self::assertSame([], $client->sale->deferredOrders(status: 'success'));
        $mock->advanceClock(31 * 60);
        self::assertSame([], $client->sale->deferredOrders(recent: true));
        $this->assertThrows(ApiError::class, static fn () => $client->sale->createDeferredOrder(period: 1, price: '9.99'), props: ['status' => 400]);
    }

    // ----- orders -----

    public function testListNewestFirst15PerPageLinksAndMetaFromToFilter(): void
    {
        $mock = new MockOnlineProxy(balance: '1000.00', offers: [
            ['country' => 'DE', 'type' => 'private', 'operator' => 'O2', 'city' => 'Munich', 'protocol' => ['http'], 'prices' => [1 => '1.00'], 'stock' => 20],
        ]);
        $client = $mock->client();
        for ($i = 0; $i < 16; ++$i) {
            $client->client->order(period: 1, price: '1.00');
            $mock->advanceClock(60);
        }
        $first = $client->orders->list();
        self::assertCount(15, $first['data']);
        self::assertSame(16, $first['data'][0]['id']);
        self::assertSame(
            ['current_page' => 1, 'from' => 1, 'last_page' => 2, 'per_page' => 15, 'to' => 15, 'total' => 16],
            array_diff_key($first['meta'], ['links' => 0, 'path' => 0]),
        );
        self::assertSame('https://onlineproxy.io/api/v1/orders/buyer?page=2', $first['links']['next']);
        self::assertSame([1], array_column($client->orders->list(page: 2)['data'], 'id'));
        $empty = $client->orders->list(page: 3);
        self::assertSame([null, null], [$empty['meta']['from'], $empty['meta']['to']]);
        self::assertSame([3, 2], array_column($client->orders->list(from: '2026-01-01T00:01:00Z', to: '2026-01-01T00:02:00Z')['data'], 'id'));
        $this->assertThrows(ValidationError::class, static fn () => $client->orders->list(from: 'not a date'));
    }

    public function testUpdateRotationAndProlongPeriod422ForAnUnavailablePeriod400WhenExpired(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        $order = $client->orders->update($proxy['id'], rotateIpFreq: 10, prolongPeriod: 7);
        self::assertSame([10, 7], [$order['rotate_ip_freq'], $order['prolong_period']]);
        self::assertNull($client->orders->update($proxy['id'], prolongPeriod: 0)['prolong_period']);
        $this->assertThrows(ValidationError::class, static fn () => $client->orders->update($proxy['id'], prolongPeriod: 14), props: [
            'errors' => ['prolong_period' => ['The selected renewal period is not available.']],
        ]);
        $mock->expire($proxy['id']);
        $this->assertThrows(ApiError::class, static fn () => $client->orders->update($proxy['id']), 'Proxy expired.', ['status' => 400]);
    }

    public function testRotate202WithRotateIpAvailableIn429Within60sIpRotatedAtSet(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        self::assertSame(['rotate_ip_available_in' => 60], $client->orders->rotate($proxy['id']));
        $mock->advanceClock(59);
        $this->assertThrows(RateLimitError::class, static fn () => $client->orders->rotate($proxy['id']), props: ['retryAfter' => 1]);
        $mock->advanceClock(1);
        self::assertSame(['rotate_ip_available_in' => 60], $client->orders->rotate($proxy['id']));
        self::assertSame('2026-01-01T00:01:00.000000Z', $client->orders->list()['data'][0]['ip_rotated_at']);
    }

    public function testCredentialsExternalIpAndVpnConfig400OnceExpired(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        $id = $proxy['id'];
        self::assertSame(['protocol' => 'http', 'host' => 'proxy1.mock.invalid', 'port' => 10001, 'login' => 'user1', 'password' => 'pass1'], $client->orders->credentials($id));
        self::assertSame(['ip' => '192.0.2.1'], $client->orders->externalIp($id));
        $vpn = $client->orders->vpnConfig($id);
        self::assertSame(['text/plain', 'config.ovpn'], [$vpn['contentType'], $vpn['filename']]);
        self::assertStringContainsString('remote proxy1.mock.invalid', $vpn['bytes']);
        $mock->expire($id);
        foreach ([static fn () => $client->orders->credentials($id), static fn () => $client->orders->externalIp($id), static fn () => $client->orders->vpnConfig($id)] as $call) {
            $this->assertThrows(ApiError::class, $call, 'Order is not on sale', ['status' => 400]);
        }
        $this->assertThrows(NotFoundError::class, static fn () => $client->orders->vpnConfig(99));
    }

    public function testChangeProtocol201WithChanges422ForTheSameProtocol400AfterTwoChanges(): void
    {
        [, $client, $proxy] = self::withProxy();
        $change = $client->orders->changeProtocol($proxy['id'], 'socks5');
        self::assertSame([$proxy['id'], ['protocol' => ['from' => 'http', 'to' => 'socks5'], 'port' => ['from' => 10001, 'to' => 20001]]], [$change['order_id'], $change['changes']]);
        $credentials = $client->orders->credentials($proxy['id']);
        self::assertSame(['socks5', 20001], [$credentials['protocol'], $credentials['port']]);
        $this->assertThrows(ValidationError::class, static fn () => $client->orders->changeProtocol($proxy['id'], 'socks5'));
        $client->orders->changeProtocol($proxy['id'], 'http');
        $this->assertThrows(ApiError::class, static fn () => $client->orders->changeProtocol($proxy['id'], 'socks5'), 'Protocol change is not available.', ['status' => 400]);
    }

    public function testRecoverAndRecoverySucceedAtOnce400ForASharedProxy404UnknownRecovery(): void
    {
        [, $client, $proxy] = self::withProxy();
        $recovery = $client->orders->recover($proxy['id'], replaceAllowed: true);
        self::assertSame([$proxy['id'], true, 'success', 0], [$recovery['order_id'], $recovery['replace_allowed'], $recovery['status'], $recovery['available_in']]);
        self::assertSame($recovery, $client->orders->recovery($recovery['id']));
        $this->assertThrows(NotFoundError::class, static fn () => $client->orders->recovery(999), 'ProxyRecovery not found.');
        $shared = $client->client->order(filters: ['geoCountry' => ['US']], period: 1, price: '0.90');
        $this->assertThrows(ApiError::class, static fn () => $client->orders->recover($shared['id'], replaceAllowed: false), 'Recovery is not supported.', ['status' => 400]);
    }

    public function testFeedback201FirstThenAnUpdateKeepsOmittedFields422ForAShortReview(): void
    {
        [$mock, $client, $proxy] = self::withProxy();
        $created = $client->orders->feedback($proxy['id'], rating: true);
        self::assertSame([$proxy['id'], true, null], [$created['order_id'], $created['rating'], $created['review']]);
        $updated = $client->orders->feedback($proxy['id'], review: 'Works fine');
        self::assertSame([$created['id'], true, 'Works fine'], [$updated['id'], $updated['rating'], $updated['review']]);
        $raw = $mock->transport->send('POST', "https://x.test/api/v1/orders/{$proxy['id']}/feedback", ['Authorization' => 'Bearer mock-key'], '{"rating":false}', 1.0);
        self::assertSame(200, $raw->status);
        $this->assertThrows(ValidationError::class, static fn () => $client->orders->feedback($proxy['id'], review: 'no'), props: ['status' => 422]);
    }

    // ----- account -----

    public function testPaymentNumbersCheckBalancePeriodsFee(): void
    {
        [, $client] = self::withProxy();
        $payment = $client->account->payment();
        self::assertNotNull($payment['payment']);
        self::assertSame([97.5, 2.5, null], [$payment['payment']['balance'], $payment['payment']['spent'], $payment['bonus']]);
        self::assertSame([
            'enough' => false,
            'lack' => '22.50',
            'bonus_usage' => '0.00',
            'bonus_left' => '0.00',
            'bonus_credit' => '0.00',
            'balance_usage' => '97.50',
            'balance_left' => '0.00',
        ], $client->account->checkBalance('40.00', 3));
        $check = $client->account->checkBalance('1.00', 2);
        self::assertSame([true, '2.00', '95.50'], [$check['enough'], $check['balance_usage'], $check['balance_left']]);
        $this->assertThrows(ValidationError::class, static fn () => $client->account->checkBalance('1.00', 11));
        self::assertSame([1, 7, 14, 30], $client->account->periods());
        self::assertSame(['percent' => 30, 'min' => '0.30'], $client->account->fee());
    }

    // ----- control API -----

    public function testFailNextStatusWithDefaultBodiesAPathFilter429RetryAfter60456Billing200Error(): void
    {
        $mock = new MockOnlineProxy();
        $client = $mock->client();
        $balance = static fn () => $client->client->balance();
        $mock->failNext(401);
        $this->assertThrows(AuthError::class, $balance, 'Unauthenticated.');
        $mock->failNext(404);
        $this->assertThrows(NotFoundError::class, $balance);
        $mock->failNext(422, ['message' => 'Bad.', 'errors' => ['period' => ['Bad.']]]);
        $this->assertThrows(ValidationError::class, $balance, props: ['errors' => ['period' => ['Bad.']]]);
        $mock->failNext(422);
        $this->assertThrows(ValidationError::class, $balance, 'The given data was invalid.', ['errors' => []]);
        $mock->failNext(429);
        $this->assertThrows(RateLimitError::class, $balance, 'Too Many Attempts.', ['retryAfter' => 60]);
        $mock->failNext(456);
        $this->assertThrows(BannedError::class, $balance);
        $mock->failNext(400, ['message' => 'Nope']);
        $this->assertThrows(ApiError::class, $balance, 'Nope', ['status' => 400]);

        $mock->failNext(200, ['error' => 'WARNING_LOW_BALANCE'], path: 'v1/sale/order');
        self::assertSame(['balance' => '100.00'], $client->client->balance());
        $billing = $this->assertThrows(ApiError::class, static fn () => $client->sale->orderMany(period: 1, price: '2.50'), 'WARNING_LOW_BALANCE', ['status' => 200]);
        self::assertSame(ApiError::class, $billing::class);
        self::assertSame([], $mock->orders());
    }

    public function testFailNextTransportANonJsonBodyIsTransportErrorOnce(): void
    {
        $mock = new MockOnlineProxy();
        $client = $mock->client();
        $mock->failNextTransport();
        $this->assertThrows(TransportError::class, static fn () => $client->client->balance(), props: ['status' => 502]);
        $mock->failNextTransport(status: 503, path: 'v1/config/fee');
        $client->client->balance();
        $this->assertThrows(TransportError::class, static fn () => $client->account->fee(), props: ['status' => 503]);
        self::assertSame(30, $client->account->fee()['percent']);
    }

    public function testSetBalanceBalanceAddOfferSetStockThrowsForAnUnknownOfferOptionsValidated(): void
    {
        $mock = new MockOnlineProxy();
        $mock->setBalance('0.50');
        self::assertSame('0.50', $mock->balance());
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $mock->setBalance('1.234'));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $mock->setStock('FR', 'private', 1));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $mock->advanceClock(-1));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new MockOnlineProxy(balance: 'x'));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new MockOnlineProxy(clock: 'nope'));
        $mock->addOffer(['country' => 'FR', 'type' => 'shared', 'operator' => 'Orange', 'city' => 'Paris', 'protocol' => ['http'], 'prices' => [14 => '0.40'], 'stock' => 1]);
        self::assertSame([['period' => 14, 'price' => '0.40']], $mock->client()->client->tariffs(['geoCountry' => ['FR']]));
    }

    public function testClockOptionSetsTheStartResetRestoresBalanceOffersClockAndClearsOrdersAndLogs(): void
    {
        $mock = new MockOnlineProxy(clock: '2030-05-01T12:00:00Z');
        $client = $mock->client();
        $proxy = $client->client->order(filters: ['geoCountry' => ['DE']], period: 7, price: '12.00');
        self::assertSame(['2030-05-01T12:00:00.000000Z', '2030-05-08T12:00:00.000000Z'], [$proxy['start_at'], $proxy['stop_at']]);
        $mock->advanceClock(100);
        $mock->failNext(500);
        $mock->reset();
        self::assertSame([], $mock->orders());
        self::assertSame([], $mock->requests());
        self::assertSame('100.00', $mock->balance());
        self::assertSame(['balance' => '100.00'], $client->client->balance());
        $again = $client->client->order(filters: ['geoCountry' => ['DE']], period: 7, price: '12.00');
        self::assertSame([1, '2030-05-01T12:00:00.000000Z'], [$again['id'], $again['start_at']]);
        $dated = (new MockOnlineProxy(clock: new \DateTimeImmutable('2026-05-01T15:00:00+03:00')))->client();
        self::assertSame('2026-05-01T12:00:00.000000Z', $dated->client->order(period: 1, price: '0.90')['start_at']);
    }

    public function testOrdersReturnsCopies(): void
    {
        [$mock, , $proxy] = self::withProxy();
        $copy = $mock->orders()[0];
        $copy['stopAt'] = 0;
        self::assertGreaterThan(0, $mock->orders()[0]['stopAt']);
        self::assertSame($proxy['id'], $copy['id']);
    }
}
