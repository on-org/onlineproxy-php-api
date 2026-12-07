<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\AuthError;
use onOrg\OnlineProxyApi\Exception\BannedError;
use onOrg\OnlineProxyApi\Exception\NotFoundError;
use onOrg\OnlineProxyApi\Exception\RateLimitError;
use onOrg\OnlineProxyApi\Exception\TransportError;
use onOrg\OnlineProxyApi\Exception\ValidationError;
use onOrg\OnlineProxyApi\Transport\Response;
use onOrg\OnlineProxyApi\Transport\Transport;

/**
 * The one request function every section calls: owns the client settings and the transport,
 * encodes the request and maps the answer (see CONVENTIONS "Response handling").
 *
 * @internal created by `OnlineProxy`; not part of the public API
 *
 * @phpstan-import-type VpnConfig from OrdersApi
 */
final class Requester
{
    private const BODY_EXCERPT = 500;

    private const REASONS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        422 => 'Unprocessable Entity',
        429 => 'Too Many Requests',
        456 => 'Banned',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
    ];

    public function __construct(
        private readonly Transport $transport,
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly ?string $lang,
        private readonly float $timeout,
    ) {
    }

    /**
     * A JSON call.
     *
     * @param 'GET'|'POST'|'PUT'   $method
     * @param string               $path   relative to the base URL (`client/v1/balance`, `v1/sale/pools`)
     * @param array<string, mixed> $query  `null`, `''` and `[]` are omitted, booleans become `1`/`0`, lists `key[]`, maps `key[sub]`
     * @param array<string, mixed>|null $body JSON body; `[]` is sent as `{}`
     * @param bool                 $auth   send the bearer token
     *
     * @return mixed the parsed body; `null` for 204
     *
     * @throws ApiError|TransportError
     */
    public function json(string $method, string $path, array $query = [], ?array $body = null, bool $auth = true): mixed
    {
        $response = $this->send($method, $path, $query, $body, $auth);
        if ($response->status === 204) {
            return null;
        }
        $data = self::parse($response);
        if ($response->status < 200 || $response->status >= 300) {
            throw self::error($response, $data);
        }
        // Billing quirk: HTTP 200 {"error": "Payment not found!"} instead of an error status.
        if (self::isMap($data) && $data !== [] && is_string($data['error'] ?? null)
            && array_diff(array_keys($data), ['error', 'message']) === []) {
            throw new ApiError($response->status, $data['error'], [], $data);
        }

        return $data;
    }

    /**
     * A file answer (`vpn-config`): the bytes as they came.
     *
     * @return VpnConfig
     *
     * @throws ApiError|TransportError
     */
    public function download(string $path): array
    {
        $response = $this->send('GET', $path, [], null, true);
        if ($response->status < 200 || $response->status >= 300) {
            throw self::error($response, self::parse($response));
        }
        $disposition = $response->headers['content-disposition'] ?? '';
        $filename = preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $disposition, $m) === 1 ? $m[1] : null;
        $contentType = trim(explode(';', $response->headers['content-type'] ?? 'application/octet-stream')[0]);

        return ['contentType' => $contentType, 'filename' => $filename, 'bytes' => $response->body];
    }

    /**
     * @param 'GET'|'POST'|'PUT'        $method
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, array $query, ?array $body, bool $auth): Response
    {
        $pairs = [];
        foreach ($query + ['lang' => $this->lang] as $key => $value) {
            self::encode($key, $value, $pairs);
        }
        $url = $this->baseUrl . $path;
        if ($pairs !== []) {
            $url .= '?' . implode('&', array_map(
                static fn (array $p): string => str_replace(['%5B', '%5D'], ['[', ']'], rawurlencode($p[0])) . '=' . rawurlencode($p[1]),
                $pairs,
            ));
        }

        $headers = ['Accept' => 'application/json', 'User-Agent' => 'onlineproxy-php-api/' . OnlineProxy::VERSION];
        if ($auth && $this->apiKey !== null) {
            $headers['Authorization'] = "Bearer {$this->apiKey}";
        }
        $json = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $json = $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $this->transport->send($method, $url, $headers, $json, $this->timeout);
    }

    /**
     * Appends `key=value` pairs: booleans `1`/`0`, lists `key[]`, maps `key[sub]`; empty values are omitted.
     *
     * @param list<array{string, string}> $out
     */
    private static function encode(string $key, mixed $value, array &$out): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (is_bool($value)) {
            $out[] = [$key, $value ? '1' : '0'];
        } elseif (is_array($value)) {
            $list = array_is_list($value);
            foreach ($value as $sub => $item) {
                self::encode($list ? "{$key}[]" : "{$key}[{$sub}]", $item, $out);
            }
        } elseif (is_scalar($value)) {
            $out[] = [$key, (string) $value];
        }
    }

    /** @throws TransportError */
    private static function parse(Response $response): mixed
    {
        try {
            return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TransportError("HTTP {$response->status}: response is not JSON", $response->status, self::excerpt($response->body), $e);
        }
    }

    /** Non-2xx JSON answer → the error class of its status. */
    private static function error(Response $response, mixed $data): ApiError
    {
        $status = $response->status;
        $body = self::isMap($data) ? $data : [];
        $message = is_string($body['message'] ?? null) && $body['message'] !== '' ? $body['message'] : (self::REASONS[$status] ?? "HTTP {$status}");
        /** @var array<string, list<string>> $errors */
        $errors = self::isMap($body['errors'] ?? null) ? $body['errors'] : [];

        return match (true) {
            $status === 401, $status === 403 => new AuthError($status, $message, $errors, $data),
            $status === 456 => new BannedError($status, $message, $errors, $data),
            $status === 404 => new NotFoundError($status, $message, $errors, $data),
            $status === 422 => new ValidationError($status, $message, $errors, $data),
            $status === 429 => new RateLimitError($status, $message, $errors, $data, self::retryAfter($response)),
            default => new ApiError($status, $message, $errors, $data),
        };
    }

    private static function retryAfter(Response $response): ?int
    {
        $header = trim($response->headers['retry-after'] ?? '');

        return preg_match('/^\d+$/', $header) === 1 ? (int) $header : null;
    }

    /**
     * A JSON object (decoded to an array that is not a non-empty list).
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    private static function excerpt(string $text): string
    {
        // Cut on a UTF-8 character boundary when the body is valid UTF-8.
        return preg_match('/^.{0,' . self::BODY_EXCERPT . '}/su', $text, $m) === 1 ? $m[0] : substr($text, 0, self::BODY_EXCERPT);
    }
}
