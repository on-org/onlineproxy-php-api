<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Transport\Response;
use onOrg\OnlineProxyApi\Transport\Transport;

/**
 * Answers canned replies in order and records every request.
 *
 * A reply is `['json' => mixed, 'status' => int, 'headers' => array]`, `['raw' => string, …]`, or a Throwable to throw.
 *
 * @phpstan-type Reply array{json?: mixed, raw?: string, status?: int, headers?: array<string, string>}|\Throwable
 * @phpstan-type Call array{
 *     method: string,
 *     url: string,
 *     path: string,
 *     query: list<array{string, string}>,
 *     headers: array<string, string>,
 *     body: mixed,
 *     timeout: float,
 * }
 */
final class FakeTransport implements Transport
{
    /** @var list<Call> */
    public array $calls = [];

    /** @param list<Reply> $replies */
    public function __construct(private array $replies)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $this->calls[] = [
            'method' => $method,
            'url' => $url,
            'path' => preg_replace('#^/api/#', '', (string) parse_url($url, PHP_URL_PATH)) ?? '',
            // `[key, value]` pairs in order, repeated keys kept.
            'query' => $query === '' ? [] : array_map(self::pair(...), explode('&', $query)),
            'headers' => $headers,
            'body' => $body === null ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR),
            'timeout' => $timeout,
        ];
        $reply = array_shift($this->replies) ?? throw new \LogicException("unexpected request {$url}");
        if ($reply instanceof \Throwable) {
            throw $reply;
        }
        $status = $reply['status'] ?? 200;
        $text = $status === 204 ? '' : ($reply['raw'] ?? json_encode($reply['json'] ?? null, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return new Response($status, $text, array_change_key_case($reply['headers'] ?? []));
    }

    /** @return array{string, string} */
    private static function pair(string $pair): array
    {
        [$key, $value] = explode('=', $pair, 2) + [1 => ''];

        return [rawurldecode($key), rawurldecode($value)];
    }
}
