<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\AuthError;
use onOrg\OnlineProxyApi\OnlineProxy;
use onOrg\OnlineProxyApi\Transport\CurlTransport;
use PHPUnit\Framework\Attributes\Group;

/**
 * Opt-in integration test against a LOCAL backend, read-only calls only. Skipped unless both are set:
 *   ONLINEPROXY_IT_BASE=http://onlinesim-mobile-proxy-reseller.test/api/  ONLINEPROXY_IT_KEY=<token>
 * A non-local host is refused.
 */
#[Group('integration')]
final class IntegrationTest extends \PHPUnit\Framework\TestCase
{
    private static function base(): string
    {
        $base = (string) getenv('ONLINEPROXY_IT_BASE');
        $key = (string) getenv('ONLINEPROXY_IT_KEY');
        if ($base === '' || $key === '') {
            self::markTestSkipped('set ONLINEPROXY_IT_BASE and ONLINEPROXY_IT_KEY to run');
        }
        $host = (string) parse_url($base, PHP_URL_HOST);
        if (!in_array($host, ['localhost', '127.0.0.1'], true) && !str_ends_with($host, '.test') && !str_ends_with($host, '.localhost')) {
            throw new \RuntimeException("refusing non-local integration host {$host}");
        }

        return $base;
    }

    private static function client(?string $key = null): OnlineProxy
    {
        $base = self::base();
        // Test-only transport: local backends use a self-signed certificate. Not the SDK default.
        $transport = new CurlTransport([CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);

        return new OnlineProxy(apiKey: $key ?? (string) getenv('ONLINEPROXY_IT_KEY'), baseUrl: $base, transport: $transport);
    }

    public function testClientBalance(): void
    {
        self::assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', self::client()->client->balance()['balance']);
    }

    public function testClientFiltersEveryListIsAList(): void
    {
        foreach (self::client()->client->filters() as $value) {
            self::assertTrue(array_is_list($value));
        }
    }

    public function testClientTariffs(): void
    {
        foreach (self::client()->client->tariffs() as $tariff) {
            self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $tariff['price']);
        }
    }

    public function testClientProxies(): void
    {
        self::assertTrue(array_is_list(self::client()->client->proxies()));
    }

    public function testOrdersList(): void
    {
        self::assertSame(15, self::client()->orders->list()['meta']['per_page']);
    }

    public function testAccountPaymentPeriodsFee(): void
    {
        $client = self::client();
        self::assertArrayHasKey('payment', $client->account->payment());
        self::assertTrue(array_is_list($client->account->periods()));
        self::assertTrue(is_int($client->account->fee()['percent']) || is_float($client->account->fee()['percent']));
    }

    public function testSaleCatalogAndCountriesWithoutAToken(): void
    {
        $anon = self::client('');
        self::assertTrue(array_is_list($anon->sale->catalog()));
        self::assertTrue(array_is_list($anon->sale->countries()));
    }

    public function testAWrongTokenIsAuthError(): void
    {
        $this->expectException(AuthError::class);
        self::client('0|wrong')->client->balance();
    }
}
