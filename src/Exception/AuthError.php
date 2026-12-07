<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Exception;

/** 401 or 403: missing or wrong token, API access disabled, IP not allowed, or someone else's resource. */
class AuthError extends ApiError
{
}
