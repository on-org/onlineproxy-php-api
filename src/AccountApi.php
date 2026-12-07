<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\TransportError;

/**
 * Balances and configuration (`v1/user`, `v1/config`): `$client->account`.
 *
 * @phpstan-type Payment array{
 *     id: int,
 *     id_user: int,
 *     spent: int|float,
 *     income_usd: int|float,
 *     income_now: int|float,
 *     created_at: string|null,
 *     updated_at: string|null,
 *     balance: int|float,
 * }
 * @phpstan-type Bonus array{id: int, user_id: int, balance: string, created_at: string|null, updated_at: string|null}
 * @phpstan-type Balances array{payment: Payment|null, bonus: Bonus|null}
 * @phpstan-type BalanceCheck array{
 *     enough: bool,
 *     lack: string,
 *     bonus_usage: string,
 *     bonus_left: string,
 *     bonus_credit: string,
 *     balance_usage: string,
 *     balance_left: string,
 * }
 * @phpstan-type Fee array{percent: int|float, min: string}
 */
final class AccountApi
{
    /** @internal created by `OnlineProxy` */
    public function __construct(private readonly Requester $requester)
    {
    }

    /**
     * Money and bonus balances. The money amounts are JSON numbers here (`int|float`), the bonus balance a string.
     *
     * @return Balances
     *
     * @throws ApiError|TransportError
     */
    public function payment(): array
    {
        /** @var Balances */
        return Normalize::data($this->requester->json('GET', 'v1/user/payment'));
    }

    /**
     * Whether the balances cover `$count` proxies at `$price` each, and how the payment would be split.
     *
     * @param string $price price of one proxy, USD
     * @param int    $count 1–10
     *
     * @return BalanceCheck
     *
     * @throws ApiError|TransportError
     */
    public function checkBalance(string $price, int $count): array
    {
        /** @var BalanceCheck */
        return Normalize::data($this->requester->json('GET', 'v1/user/payment/check-balance', ['price' => $price, 'count' => $count]));
    }

    /**
     * Rental periods, days (deprecated by the server; prefer `sale->pools()`).
     *
     * @return list<int>
     *
     * @throws ApiError|TransportError
     */
    public function periods(): array
    {
        /** @var list<int> */
        return Normalize::data($this->requester->json('GET', 'v1/config/periods'));
    }

    /**
     * Service fee included in catalog prices: `percent` (a number) of the price, at least `min`.
     *
     * @return Fee
     *
     * @throws ApiError|TransportError
     */
    public function fee(): array
    {
        /** @var Fee */
        return Normalize::data($this->requester->json('GET', 'v1/config/fee'));
    }
}
