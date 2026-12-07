<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi\Tests;

use onOrg\OnlineProxyApi\Exception\ValidationError;

/** `$client->account` through a fake transport with the captures as answers. */
final class AccountTest extends TestCase
{
    public function testPaymentAmountsAreNumbersBonusMayBeNull(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_user_payment_200')]]);
        $balances = $client->account->payment();
        self::assertNotNull($balances['payment']);
        self::assertSame([97.5, 2.5, 0], [$balances['payment']['balance'], $balances['payment']['spent'], $balances['payment']['income_usd']]);
        self::assertNull($balances['bonus']);
        self::assertSame('v1/user/payment', $this->last()['path']);
    }

    public function testCheckBalanceGetsPriceAndCount(): void
    {
        $client = $this->client([
            ['json' => self::fixture('get_api_v1_user_payment_check-balance_200')],
            ['status' => 422, 'json' => self::fixture('get_api_v1_user_payment_check-balance_422')],
        ]);
        $check = $client->account->checkBalance('1.00', 1);
        self::assertSame([true, '0.00', '96.50'], [$check['enough'], $check['lack'], $check['balance_left']]);
        self::assertSame('v1/user/payment/check-balance', $this->call(0)['path']);
        self::assertSame([['price', '1.00'], ['count', '1']], $this->call(0)['query']);
        $error = $this->caught(static fn () => $client->account->checkBalance('', 0));
        self::assertInstanceOf(ValidationError::class, $error);
        self::assertSame(['The count field is required.'], $error->errors['count']);
    }

    public function testPeriodsUnwrapped(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_config_periods_200')]]);
        self::assertSame([1, 7, 14], $client->account->periods());
        self::assertSame('v1/config/periods', $this->last()['path']);
    }

    public function testFeePercentANumberMinAString(): void
    {
        $client = $this->client([['json' => self::fixture('get_api_v1_config_fee_200')]]);
        self::assertSame(['percent' => 30, 'min' => '0.30'], $client->account->fee());
        self::assertSame('v1/config/fee', $this->last()['path']);
    }
}
