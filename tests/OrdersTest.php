<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\NotFoundError;
use onOrg\OnlineProxyApi\Exception\ValidationError;
use onOrg\OnlineProxyApi\OnlineProxy;
use onOrg\OnlineProxyApi\Transport\Response;
use onOrg\OnlineProxyApi\Transport\Transport;

/** `$client->orders` through a fake transport with the captures as answers. */
final class OrdersTest extends TestCase
{
    private const RECOVERY = [
        'id' => 7,
        'order_id' => 3122,
        'replace_allowed' => false,
        'state' => 'new',
        'precheck' => null,
        'reboot' => null,
        'postcheck' => null,
        'replace' => null,
        'replace_changes' => null,
        'status' => null,
        'ticket_id' => null,
        'available_in' => 0,
        'created_at' => '2026-12-07T11:59:44.000000Z',
        'updated_at' => '2026-12-07T11:59:44.000000Z',
    ];

    public function testListGetsThePaginatorWhole(): void
    {
        $body = self::fixtureArray('get_api_v1_orders_buyer_200');
        $client = $this->client([['json' => $body], ['json' => $body]]);
        $page = $client->orders->list();
        self::assertSame($body, $page);
        self::assertSame([3122, ['id' => 17836, 'hostname' => null], null], [$page['data'][0]['id'], $page['data'][0]['proxy'], $page['data'][0]['cashback']]);
        self::assertNull($page['links']['next']);
        self::assertSame('v1/orders/buyer', $this->call(0)['path']);
        $client->orders->list(from: '2026-12-01T00:00:00Z', to: '2026-12-31T00:00:00Z', page: 2);
        self::assertSame([[], [['from', '2026-12-01T00:00:00Z'], ['to', '2026-12-31T00:00:00Z'], ['page', '2']]], array_column($this->transport->calls, 'query'));
    }

    public function testUpdatePutsProlongPeriod0SendsNullToTurnRenewalOff(): void
    {
        $body = self::fixtureArray('put_api_v1_orders_order_flow_200');
        $client = $this->client([['json' => $body], ['json' => $body]]);
        self::assertSame($body['data'], $client->orders->update(3122, rotateIpFreq: 5, rotateCityFreq: 0, prolongPeriod: 7));
        self::assertSame(['PUT', 'v1/orders/3122'], [$this->call(0)['method'], $this->call(0)['path']]);
        self::assertSame(['rotate_ip_freq' => 5, 'rotate_city_freq' => 0, 'prolong_period' => 7], $this->call(0)['body']);
        $client->orders->update(3122, prolongPeriod: 0);
        self::assertSame(['prolong_period' => null], $this->call(1)['body']);
    }

    public function testRotatePostsAndReturnsRotateIpAvailableIn(): void
    {
        $client = $this->client([['status' => 202, 'json' => self::fixture('post_api_v1_orders_order_rotate_flow_202')]]);
        self::assertSame(['rotate_ip_available_in' => 60], $client->orders->rotate(3122));
        self::assertSame(['POST', 'v1/orders/3122/rotate'], [$this->last()['method'], $this->last()['path']]);
    }

    public function testCredentialsUnwrapped404IsNotFoundError(): void
    {
        $client = $this->client([
            ['json' => self::fixture('get_api_v1_orders_order_credentials_flow_200')],
            ['status' => 404, 'json' => self::fixture('get_api_v1_orders_order_credentials_404')],
        ]);
        self::assertSame(['protocol' => 'socks5', 'host' => '192.0.2.10', 'port' => 28630, 'login' => 'user123', 'password' => 'pass123'], $client->orders->credentials(3122));
        self::assertSame('v1/orders/3122/credentials', $this->call(0)['path']);
        self::assertInstanceOf(NotFoundError::class, $this->caught(static fn () => $client->orders->credentials(1)));
    }

    public function testExternalIpGets(): void
    {
        $client = $this->client([['json' => ['ip' => '203.0.113.10']]]);
        self::assertSame(['ip' => '203.0.113.10'], $client->orders->externalIp(3122));
        self::assertSame('v1/orders/3122/external-ip', $this->last()['path']);
    }

    public function testVpnConfigReturnsContentTypeFileNameAndBytes(): void
    {
        $client = $this->client([[
            'raw' => "client\ndev tun\n",
            'headers' => ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="config.ovpn"'],
        ]]);
        $file = $client->orders->vpnConfig(3122);
        self::assertSame('v1/orders/3122/vpn-config', $this->last()['path']);
        self::assertSame('application/json', $this->last()['headers']['Accept']);
        self::assertSame(['contentType' => 'text/plain', 'filename' => 'config.ovpn', 'bytes' => "client\ndev tun\n"], $file);
    }

    public function testVpnConfigAZipIsReturnedByteForByteAJsonErrorMapsAsUsual(): void
    {
        $zip = "PK\x03\x04\xff\x00";
        $transport = new class ($zip) implements Transport {
            public function __construct(private readonly string $zip)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
            {
                return str_ends_with($url, '/1/vpn-config')
                    ? new Response(200, $this->zip, ['content-type' => 'application/zip', 'content-disposition' => 'attachment; filename="ovpn-config.zip"'])
                    : new Response(404, (string) file_get_contents(__DIR__ . '/fixtures/get_api_v1_orders_order_vpn-config_404.json'));
            }
        };
        $client = new OnlineProxy(apiKey: 'k', transport: $transport);
        self::assertSame(['contentType' => 'application/zip', 'filename' => 'ovpn-config.zip', 'bytes' => $zip], $client->orders->vpnConfig(1));
        $error = $this->caught(static fn () => $client->orders->vpnConfig(2));
        self::assertInstanceOf(NotFoundError::class, $error);
        self::assertSame('Order not found.', $error->getMessage());
    }

    public function testChangeProtocolPosts(): void
    {
        $change = ['id' => 1, 'order_id' => 3122, 'changes' => ['protocol' => ['from' => 'socks5', 'to' => 'http']], 'created_at' => 'x', 'updated_at' => 'x'];
        $client = $this->client([['status' => 201, 'json' => ['data' => $change]]]);
        self::assertSame($change, $client->orders->changeProtocol(3122, 'http'));
        self::assertSame(['v1/orders/3122/protocol-change', ['protocol' => 'http']], [$this->last()['path'], $this->last()['body']]);
    }

    public function testRecoverPosts(): void
    {
        $client = $this->client([['status' => 201, 'json' => ['data' => self::RECOVERY]]]);
        self::assertSame(self::RECOVERY, $client->orders->recover(3122, replaceAllowed: false));
        self::assertSame(['v1/orders/3122/recover', ['replace_allowed' => false]], [$this->last()['path'], $this->last()['body']]);
    }

    public function testRecoveryGets(): void
    {
        $client = $this->client([['json' => ['data' => self::RECOVERY]]]);
        self::assertSame(self::RECOVERY, $client->orders->recovery(7));
        self::assertSame(['GET', 'v1/proxy-recoveries/7'], [$this->last()['method'], $this->last()['path']]);
    }

    public function testFeedbackPosts422FromTheCaptureAnEmptyBodyIsAnObject(): void
    {
        $fb = ['id' => 1, 'order_id' => 3122, 'rating' => true, 'review' => 'Works fine', 'created_at' => 'x', 'updated_at' => 'x'];
        $client = $this->client([
            ['status' => 201, 'json' => ['data' => $fb]],
            ['status' => 422, 'json' => self::fixture('post_api_v1_orders_order_feedback_flow_422')],
        ]);
        self::assertSame($fb, $client->orders->feedback(3122, rating: true, review: 'Works fine'));
        self::assertSame(['v1/orders/3122/feedback', ['rating' => true, 'review' => 'Works fine']], [$this->call(0)['path'], $this->call(0)['body']]);
        $error = $this->caught(static fn () => $client->orders->feedback(3122));
        self::assertInstanceOf(ValidationError::class, $error);
        self::assertSame(['rating' => ['The rating field must be true or false.']], $error->errors);
        self::assertSame([], $this->call(1)['body']);
    }
}
