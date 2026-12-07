<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Exception;

/** 429: rate limit or a per-proxy cooldown. */
class RateLimitError extends ApiError
{
    /**
     * @param array<string, list<string>> $errors
     * @param int|null                    $retryAfter seconds from the `Retry-After` header; `null` when the server sent none (e.g. the subscription limit)
     */
    public function __construct(
        int $status,
        string $message,
        array $errors = [],
        mixed $body = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($status, $message, $errors, $body);
    }
}
