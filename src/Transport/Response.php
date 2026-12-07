<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Transport;

/** Raw HTTP answer returned by a `Transport`. */
final class Response
{
    /**
     * @param array<string, string> $headers header names in lowercase (`retry-after`, `content-type`, …)
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }
}
