<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Transport;

use onOrg\OnlineProxyApi\Exception\TransportError;

/** Default transport on ext-curl. */
final class CurlTransport implements Transport
{
    /**
     * @param array<int, mixed> $curlOptions extra `CURLOPT_*` options applied to every request
     *                                       (a proxy, a CA bundle, …); they override the defaults
     */
    public function __construct(private readonly array $curlOptions = [])
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $received = [];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => (int) ceil($timeout * 1000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function (mixed $handle, string $line) use (&$received): int {
                $received[] = $line;

                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportError("Network error: cannot initialise curl for {$url}");
        }
        // No curl_close(): the handle is freed with the object (the call is a deprecated no-op since PHP 8.0).
        curl_setopt_array($handle, $this->curlOptions + $options);
        $text = curl_exec($handle);
        if (!is_string($text)) {
            throw new TransportError(curl_errno($handle) === CURLE_OPERATION_TIMEDOUT
                ? "Request timed out after {$timeout} s"
                : 'Network error: ' . curl_error($handle));
        }

        return new Response((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $text, self::headers($received));
    }

    /**
     * Header lines as curl reports them → lowercase name → value. Only the last response block counts
     * (a `100 Continue` or proxy `CONNECT` answer comes first); a repeated header keeps its last value.
     *
     * @param list<string> $lines
     *
     * @return array<string, string>
     *
     * @internal
     */
    public static function headers(array $lines): array
    {
        $headers = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, 'HTTP/')) {
                $headers = [];
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }

        return $headers;
    }
}
