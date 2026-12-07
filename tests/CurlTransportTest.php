<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\TransportError;
use onOrg\OnlineProxyApi\OnlineProxy;
use onOrg\OnlineProxyApi\Transport\CurlTransport;

/** The default transport, offline. */
final class CurlTransportTest extends TestCase
{
    public function testARefusedConnectionIsATransportErrorWithoutStatus(): void
    {
        // Bind a free local port, then release it: nothing listens there, so the connection is refused at once.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($server, (string) $errstr);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        $client = new OnlineProxy(apiKey: 'k', baseUrl: "http://127.0.0.1:{$port}/api/", transport: new CurlTransport());
        $error = $this->caught(static fn () => $client->client->balance());
        self::assertInstanceOf(TransportError::class, $error);
        self::assertNull($error->status);
        self::assertSame('', $error->body);
        self::assertStringStartsWith('Network error: ', $error->getMessage());
    }

    public function testHeadersOfTheLastResponseBlockLowercased(): void
    {
        self::assertSame(
            ['content-type' => 'application/json', 'retry-after' => '120', 'content-disposition' => 'attachment; filename="config.ovpn"'],
            CurlTransport::headers([
                "HTTP/1.1 100 Continue\r\n",
                "\r\n",
                "HTTP/1.1 429 Too Many Requests\r\n",
                "Content-Type: text/html\r\n",
                "content-type:  application/json \r\n",
                "Retry-After: 120\r\n",
                "Content-Disposition: attachment; filename=\"config.ovpn\"\r\n",
                "\r\n",
            ]),
        );
    }
}
