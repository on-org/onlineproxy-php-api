<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Exception;

/**
 * The API answered with an error: a non-2xx status with a JSON body, or a 2xx body that is only
 * `{"error": "..."}` (billing errors of `sale->orderMany`, `sale->batchOrder`, `account->checkBalance`).
 * Branch on the class or `$status`, never on the message (it is localized).
 */
class ApiError extends OnlineProxyError
{
    /**
     * @param int                         $status  HTTP status (`200` for the billing quirk)
     * @param string                      $message server `message`, else the HTTP reason
     * @param array<string, list<string>> $errors  field path (dot notation, e.g. `filters.type`) → messages; `[]` unless the server sent `errors`
     * @param mixed                       $body    the parsed response body
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $errors = [],
        public readonly mixed $body = null,
    ) {
        parent::__construct($message);
    }
}
