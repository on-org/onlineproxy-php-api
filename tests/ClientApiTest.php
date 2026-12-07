<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\NotFoundError;
use onOrg\OnlineProxyApi\Exception\ValidationError;

/** `$client->client` (Client API) through a fake transport with the captures as answers. */
final class ClientApiTest extends TestCase
{
    public function testBalanceGetMoneyStaysAString(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_client_v1_balance_200')]]);
        self::assertSame(['balance' => '97.50'], $client->client->balance());
        self::assertSame(['GET', 'client/v1/balance'], [$this->last()['method'], $this->last()['path']]);
    }

    public function testFiltersListsSentAsObjectsWithNumericKeysBecomeListsInOrder(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_client_v1_filters_200')]]);
        $filters = $client->client->filters(['geoCountry' => ['US', 'DE'], 'type' => ['private']]);
        self::assertSame('client/v1/filters', $this->last()['path']);
        self::assertSame([['geo_country[]', 'US'], ['geo_country[]', 'DE'], ['type[]', 'private']], $this->last()['query']);
        self::assertSame([
            'geo_country' => ['US', 'DE', 'GB'],
            'geo_region' => ['New York', 'Land Berlin', 'England'],
            'geo_city' => [
                ['geo_city' => 'New York', 'geo_country' => 'US'],
                ['geo_city' => 'Berlin', 'geo_country' => 'DE'],
                ['geo_city' => 'London', 'geo_country' => 'GB'],
            ],
            'geo_operator' => [
                ['geo_operator' => 'Verizon', 'geo_country' => 'US'],
                ['geo_operator' => 'Telekom', 'geo_country' => 'DE'],
                ['geo_operator' => 'EE', 'geo_country' => 'GB'],
            ],
            'type' => ['private', 'shared'],
            'protocol' => ['http', 'socks5'],
        ], $filters);
    }

    public function testFiltersPlainListsAndNullItemsStayAsTheyAre(): void
    {
        $json = ['geo_country' => ['RU', null], 'geo_region' => [], 'geo_city' => [], 'geo_operator' => [], 'type' => ['shared'], 'protocol' => ['http']];
        $client = $this->client([['json' => $json]]);
        self::assertSame($json, $client->client->filters());
        self::assertSame([], $this->last()['query']);
    }

    public function testTariffsGetWithFilters(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_client_v1_tariffs_200')]]);
        $tariffs = $client->client->tariffs(['geoCountry' => ['UA'], 'protocol' => ['http', 'socks5']]);
        self::assertSame(['period' => 7, 'price' => '3.25'], $tariffs[1]);
        self::assertSame([['geo_country[]', 'UA'], ['protocol[]', 'http'], ['protocol[]', 'socks5']], $this->last()['query']);
    }

    public function testOrderPostsAJsonBodyEmptyFiltersOmitted(): void
    {
        $proxy = self::fixtureArray('get_api_client_v1_proxies_order_flow_200');
        $client = $this->client([['status' => 201, 'json' => $proxy], ['status' => 201, 'json' => $proxy]]);
        $got = $client->client->order(
            filters: ['geoCountry' => ['DE'], 'geoCity' => [], 'type' => ['private'], 'cityRotation' => false],
            period: 1,
            price: '2.50',
        );
        self::assertSame($proxy, $got);
        $call = $this->call(0);
        self::assertSame(['POST', 'client/v1/order', 'application/json'], [$call['method'], $call['path'], $call['headers']['Content-Type']]);
        self::assertSame(['filters' => ['geo_country' => ['DE'], 'type' => ['private'], 'city_rotation' => false], 'period' => 1, 'price' => '2.50'], $call['body']);
        $client->client->order(period: 7, price: '12.00');
        self::assertSame(['period' => 7, 'price' => '12.00'], $this->call(1)['body']);
    }

    public function testProxiesExpiredAs10OmittedWhenUnset(): void
    {
        $client = $this->client([
            ['json' => self::fixture('get_api_client_v1_proxies_flow_200')],
            ['json' => self::fixture('get_api_client_v1_proxies_200')],
            ['json' => []],
        ]);
        $list = $client->client->proxies();
        self::assertSame([3122, null, true], [$list[0]['id'], $list[0]['rotate_ip_freq_options'], $list[0]['private']]);
        self::assertSame([], $client->client->proxies(expired: true));
        $client->client->proxies(expired: false);
        self::assertSame([[], [['expired', '1']], [['expired', '0']]], array_column($this->transport->calls, 'query'));
    }

    public function testProxyGetById404IsNotFoundError(): void
    {
        $proxy = self::fixtureArray('get_api_client_v1_proxies_order_flow_200');
        $client = $this->client([['json' => $proxy], ['status' => 404, 'json' => self::fixture('get_api_client_v1_proxies_order_404')]]);
        self::assertSame($proxy, $client->client->proxy(3122));
        self::assertSame('client/v1/proxies/3122', $this->call(0)['path']);
        $error = $this->caught(static fn () => $client->client->proxy(1));
        self::assertInstanceOf(NotFoundError::class, $error);
        self::assertSame('Order not found.', $error->getMessage());
    }

    public function testUpdateProxyPut422CarriesErrors(): void
    {
        $client = $this->client([
            ['json' => self::fixture('put_api_client_v1_proxies_order_flow_200')],
            ['status' => 422, 'json' => self::fixture('put_api_client_v1_proxies_order_flow_422')],
        ]);
        self::assertSame(3122, $client->client->updateProxy(3122, rotateIpFreq: 0, rotateCityFreq: 2)['id']);
        self::assertSame('PUT', $this->call(0)['method']);
        self::assertSame(['rotate_ip_freq' => 0, 'rotate_city_freq' => 2], $this->call(0)['body']);
        $error = $this->caught(static fn () => $client->client->updateProxy(3122, rotateIpFreq: 61));
        self::assertInstanceOf(ValidationError::class, $error);
        self::assertSame(['rotate_ip_freq' => ['The rotate ip freq must not be greater than 60.']], $error->errors);
        self::assertSame(['rotate_ip_freq' => 61], $this->call(1)['body']);
    }

    public function testRotateCityPostsWithoutBodyAndReturnsTrue(): void
    {
        $client = $this->client([['status' => 202, 'json' => ['message' => 'Proxy server within the city will be changed soon.']]]);
        self::assertTrue($client->client->rotateCity(3122));
        self::assertSame(['POST', 'client/v1/proxies/3122/rotate-city', null], [$this->last()['method'], $this->last()['path'], $this->last()['body']]);
    }

    public function testFingerprintProfilesGetASharedProxyIs400(): void
    {
        $client = $this->client([
            ['json' => ['profiles' => ['Windows 7', 'Linux'], 'current' => null]],
            ['status' => 400, 'json' => self::fixture('get_api_client_v1_proxies_order_fingerprint-profiles_flow_400')],
        ]);
        self::assertSame(['profiles' => ['Windows 7', 'Linux'], 'current' => null], $client->client->fingerprintProfiles(5));
        self::assertSame('client/v1/proxies/5/fingerprint-profiles', $this->call(0)['path']);
        $error = $this->caught(static fn () => $client->client->fingerprintProfiles(5));
        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame([400, "Provider doesn't support fingerprint."], [$error->status, $error->getMessage()]);
    }

    public function testSetFingerprintPutsTheValueOrNull(): void
    {
        $client = $this->client([['status' => 204], ['status' => 204]]);
        self::assertTrue($client->client->setFingerprint(5, 'Linux'));
        self::assertTrue($client->client->setFingerprint(5, null));
        self::assertSame([
            ['PUT', 'client/v1/proxies/5/fingerprint', ['fingerprint' => 'Linux']],
            ['PUT', 'client/v1/proxies/5/fingerprint', ['fingerprint' => null]],
        ], array_map(static fn (array $c) => [$c['method'], $c['path'], $c['body']], $this->transport->calls));
    }

    public function testRotateGetsWithTheTokenAndNoBearerAcceptsRotateIpUrl(): void
    {
        $token = str_repeat('x', 64);
        $client = $this->client([
            ['status' => 202, 'json' => self::fixture('get_api_client_v1_rotate_flow_202')],
            ['status' => 202, 'json' => self::fixture('get_api_client_v1_rotate_flow_202')],
            ['status' => 422, 'json' => self::fixture('get_api_client_v1_rotate_anon_422')],
        ]);
        $proxy = self::fixtureArray('get_api_client_v1_proxies_order_flow_200');
        self::assertIsString($proxy['rotate_ip_url']);
        self::assertTrue($client->client->rotate($token));
        self::assertTrue($client->client->rotate($proxy['rotate_ip_url']));
        foreach ($this->transport->calls as $call) {
            self::assertSame(['GET', 'client/v1/rotate', [['token', $token]]], [$call['method'], $call['path'], $call['query']]);
            self::assertArrayNotHasKey('Authorization', $call['headers']);
        }
        $error = $this->caught(static fn () => $client->client->rotate(''));
        self::assertInstanceOf(ValidationError::class, $error);
        self::assertSame(422, $error->status);
        self::assertSame([], $this->call(2)['query']);
    }
}
