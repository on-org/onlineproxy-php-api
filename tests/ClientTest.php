<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\AuthError;
use onOrg\OnlineProxyApi\Exception\BannedError;
use onOrg\OnlineProxyApi\Exception\NotFoundError;
use onOrg\OnlineProxyApi\Exception\OnlineProxyError;
use onOrg\OnlineProxyApi\Exception\RateLimitError;
use onOrg\OnlineProxyApi\Exception\TransportError;
use onOrg\OnlineProxyApi\Exception\ValidationError;
use onOrg\OnlineProxyApi\OnlineProxy;

/** Client options, request encoding and response handling. */
final class ClientTest extends TestCase
{
    public function testVersionMatchesTheLatestChangelogEntry(): void
    {
        $changelog = (string) file_get_contents(dirname(__DIR__) . '/CHANGELOG.md');
        self::assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $m));
        self::assertSame($m[1] ?? null, OnlineProxy::VERSION);
    }

    public function testSendsTheTokenAsBearerHeaderAcceptAndUserAgentNoLangUnlessSet(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_client_v1_balance_200')]]);
        $client->client->balance();
        $call = $this->last();
        self::assertSame('GET', $call['method']);
        self::assertSame('Bearer test-key', $call['headers']['Authorization']);
        self::assertSame('application/json', $call['headers']['Accept']);
        self::assertSame('onlineproxy-php-api/' . OnlineProxy::VERSION, $call['headers']['User-Agent']);
        self::assertArrayNotHasKey('Content-Type', $call['headers']);
        self::assertSame([], $call['query']);
        self::assertSame(30.0, $call['timeout']);
    }

    public function testAppliesLangAndABaseUrlWithoutTrailingSlash(): void
    {
        $client = $this->client([['json' => ['balance' => '1.00']]], baseUrl: 'https://api.test/api', lang: 'ru');
        $client->client->balance();
        self::assertSame('https://api.test/api/client/v1/balance?lang=ru', $this->last()['url']);
        self::assertSame([['lang', 'ru']], $this->last()['query']);
    }

    public function testSendsNoAuthorizationHeaderWithoutAToken(): void
    {
        foreach ([null, ''] as $key) {
            $client = $this->client([['json' => ['balance' => '1.00']]], apiKey: $key);
            $client->client->balance();
            self::assertArrayNotHasKey('Authorization', $this->last()['headers']);
        }
    }

    public function testUsesTheDefaultBaseUrlAndAPerRequestTimeout(): void
    {
        $this->transport = new FakeTransport([['json' => ['balance' => '1.00']]]);
        $client = new OnlineProxy(apiKey: 'k', timeout: 2.5, transport: $this->transport);
        $client->client->balance();
        self::assertSame('https://onlineproxy.io/api/client/v1/balance', $this->last()['url']);
        self::assertSame(2.5, $this->last()['timeout']);
    }

    public function testEncodesListsWithBracketsBooleansAs10AndNestedFiltersOmitsEmptyValues(): void
    {
        $client = $this->client([['json' => ['data' => []]], ['json' => self::fixture('get_api_v1_sale_offer_200')]]);
        $client->sale->pools(['geoCountry' => ['US', 'DE'], 'type' => [], 'protocol' => ['http']], cityRotation: false);
        self::assertSame([
            ['geo_country[]', 'US'],
            ['geo_country[]', 'DE'],
            ['protocol[]', 'http'],
            ['city_rotation', '0'],
        ], $this->call(0)['query']);
        self::assertStringContainsString('?geo_country[]=US&', $this->call(0)['url']);
        $client->sale->offer(filters: ['type' => 'shared', 'geoCountry' => ['US'], 'cityRotation' => true], period: 7, price: '1.50', count: 3);
        self::assertSame([
            ['filters[geo_country][]', 'US'],
            ['filters[city_rotation]', '1'],
            ['filters[type]', 'shared'],
            ['period', '7'],
            ['price', '1.50'],
            ['count', '3'],
        ], $this->call(1)['query']);
    }

    public function testRejectsANonPositivePathIdAndAnUnknownFilterKeyBeforeSending(): void
    {
        $client = $this->client([]);
        self::assertInstanceOf(\InvalidArgumentException::class, $this->caught(static fn () => $client->client->proxy(0)));
        self::assertInstanceOf(\InvalidArgumentException::class, $this->caught(static fn () => $client->orders->rotate(-1)));
        self::assertInstanceOf(\InvalidArgumentException::class, $this->caught(static fn () => $client->client->tariffs(['geo_country' => ['DE']])));
        self::assertSame([], $this->transport->calls);
    }

    public function test401IsAuthErrorWithTheServerMessage(): void
    {
        $client = $this->client([['status' => 401, 'json' => self::fixture('get_api_client_v1_balance_anon_401')]]);
        $error = $this->caught(static fn () => $client->client->balance());
        self::assertInstanceOf(AuthError::class, $error);
        self::assertInstanceOf(ApiError::class, $error);
        self::assertInstanceOf(OnlineProxyError::class, $error);
        self::assertSame([401, 'Unauthenticated.', [], ['message' => 'Unauthenticated.']], [$error->status, $error->getMessage(), $error->errors, $error->body]);
    }

    public function test403IsAuthError(): void
    {
        $client = $this->client([['status' => 403, 'json' => ['message' => 'This action is unauthorized.']]]);
        self::assertInstanceOf(AuthError::class, $this->caught(static fn () => $client->client->proxy(1)));
    }

    public function test404IsNotFoundError(): void
    {
        $client = $this->client([['status' => 404, 'json' => self::fixture('get_api_v1_proxy-recoveries_proxy_recovery_404')]]);
        $error = $this->caught(static fn () => $client->orders->recovery(9));
        self::assertInstanceOf(NotFoundError::class, $error);
        self::assertSame([404, 'ProxyRecovery not found.'], [$error->status, $error->getMessage()]);
    }

    public function test422IsValidationErrorWithErrors(): void
    {
        $body = self::fixtureArray('get_api_v1_sale_offer_422');
        $client = $this->client([['status' => 422, 'json' => $body]]);
        $error = $this->caught(static fn () => $client->sale->offer(filters: ['type' => 'shared'], period: 1, price: '1.00', count: 1));
        self::assertInstanceOf(ValidationError::class, $error);
        self::assertSame(422, $error->status);
        self::assertSame($body['errors'], $error->errors);
        self::assertSame(['The filters.type field is required.'], $error->errors['filters.type']);
    }

    public function test429IsRateLimitErrorWithRetryAfterFromTheHeaderNullWithoutIt(): void
    {
        $client = $this->client([
            ['status' => 429, 'json' => self::fixture('post_api_client_v1_rotate_flow_429'), 'headers' => ['Retry-After' => '120']],
            ['status' => 429, 'json' => ['message' => 'The limit of 25 active subscriptions has been reached']],
        ]);
        $first = $this->caught(static fn () => $client->client->rotate(str_repeat('t', 64)));
        self::assertInstanceOf(RateLimitError::class, $first);
        self::assertSame([429, 120, 'Too many attempts. Try again in 120 seconds.'], [$first->status, $first->retryAfter, $first->getMessage()]);
        $second = $this->caught(static fn () => $client->sale->subscribe(email: 'a@b.c'));
        self::assertInstanceOf(RateLimitError::class, $second);
        self::assertNull($second->retryAfter);
    }

    public function test456IsBannedError(): void
    {
        $client = $this->client([['status' => 456, 'json' => ['message' => 'Banned']]]);
        $error = $this->caught(static fn () => $client->client->balance());
        self::assertInstanceOf(BannedError::class, $error);
        self::assertSame([456, 'Banned'], [$error->status, $error->getMessage()]);
    }

    public function test400And500AreApiErrorABodyWithoutMessageGetsTheHttpReason(): void
    {
        $client = $this->client([
            ['status' => 400, 'json' => self::fixture('get_api_client_v1_rotate_anon_400')],
            ['status' => 500, 'json' => new \stdClass()],
        ]);
        $first = $this->caught(static fn () => $client->client->rotate(str_repeat('t', 64)));
        self::assertSame(ApiError::class, $first::class);
        self::assertInstanceOf(ApiError::class, $first);
        self::assertSame([400, "Proxy expired or doesn't exist."], [$first->status, $first->getMessage()]);
        $second = $this->caught(static fn () => $client->client->balance());
        self::assertInstanceOf(ApiError::class, $second);
        self::assertSame([500, 'Internal Server Error'], [$second->status, $second->getMessage()]);
    }

    public function testBillingQuirkHttp200ErrorIsApiErrorWithStatus200(): void
    {
        $client = $this->client([['json' => ['error' => 'Payment not found!']], ['json' => ['error' => 'WARNING_LOW_BALANCE']]]);
        $error = $this->caught(static fn () => $client->sale->orderMany(period: 1, price: '1.00'));
        self::assertSame(ApiError::class, $error::class);
        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame([200, 'Payment not found!', [], ['error' => 'Payment not found!']], [$error->status, $error->getMessage(), $error->errors, $error->body]);
        $second = $this->caught(static fn () => $client->account->checkBalance('1.00', 1));
        self::assertInstanceOf(ApiError::class, $second);
        self::assertSame([200, 'WARNING_LOW_BALANCE'], [$second->status, $second->getMessage()]);
    }

    public function testANonJsonBodyIsTransportErrorWithStatusAndAUtf8SafeExcerpt(): void
    {
        $html = '<html>' . str_repeat('я', 600) . '</html>';
        $client = $this->client([['status' => 502, 'raw' => $html], ['status' => 200, 'raw' => '<html>ok</html>']]);
        $error = $this->caught(static fn () => $client->client->balance());
        self::assertInstanceOf(TransportError::class, $error);
        self::assertSame([502, 'HTTP 502: response is not JSON'], [$error->status, $error->getMessage()]);
        self::assertSame('<html>' . str_repeat('я', 494), $error->body);
        $second = $this->caught(static fn () => $client->client->balance());
        self::assertInstanceOf(TransportError::class, $second);
        self::assertSame(200, $second->status);
    }

    public function testATransportFailurePassesThroughUnchanged(): void
    {
        $failure = new TransportError('Request timed out after 30 s');
        $client = $this->client([$failure]);
        self::assertSame($failure, $this->caught(static fn () => $client->client->balance()));
    }

    public function test204NeedsNoBody(): void
    {
        $client = $this->client([['status' => 204]]);
        self::assertTrue($client->client->setFingerprint(5, null));
        self::assertSame('client/v1/proxies/5/fingerprint', $this->last()['path']);
    }
}
