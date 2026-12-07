<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

use onOrg\OnlineProxyApi\Transport\CurlTransport;
use onOrg\OnlineProxyApi\Transport\Transport;

/**
 * OnlineProxy API client.
 *
 * ```php
 * $client = new OnlineProxy(apiKey: getenv('ONLINEPROXY_KEY') ?: null);
 * $balance = $client->client->balance()['balance']; // '97.50'
 * ```
 */
final class OnlineProxy
{
    public const DEFAULT_BASE_URL = 'https://onlineproxy.io/api/';

    /** Package version, sent in `User-Agent: onlineproxy-php-api/<VERSION>`. */
    public const VERSION = '2.0.0';

    /** Client API (`client/v1`): balance, tariffs, buying one proxy, managing proxies, rotation. */
    public readonly ClientApi $client;
    /** Catalog and purchases (`v1/sale`, `v1/deferred-orders`). */
    public readonly SaleApi $sale;
    /** Bought orders (`v1/orders`, `v1/proxy-recoveries`). */
    public readonly OrdersApi $orders;
    /** Balances and configuration (`v1/user`, `v1/config`). */
    public readonly AccountApi $account;

    /**
     * @param string|null    $apiKey    API token (`<id>|<secret>`), sent as `Authorization: Bearer <apiKey>`; not needed
     *                                  for `client->rotate`, `sale->catalog`, `sale->countries`
     * @param string         $baseUrl   API root; the client appends `client/v1/…` or `v1/…`. Trailing slash optional
     * @param string|null    $lang      language of server messages (`lang` query parameter), sent only when set
     * @param float          $timeout   per-request timeout, seconds
     * @param Transport|null $transport default: `CurlTransport`
     */
    public function __construct(
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        ?string $lang = null,
        float $timeout = 30.0,
        ?Transport $transport = null,
    ) {
        $requester = new Requester(
            transport: $transport ?? new CurlTransport(),
            baseUrl: str_ends_with($baseUrl, '/') ? $baseUrl : "{$baseUrl}/",
            apiKey: $apiKey === '' ? null : $apiKey,
            lang: $lang === '' ? null : $lang,
            timeout: $timeout,
        );
        $this->client = new ClientApi($requester);
        $this->sale = new SaleApi($requester);
        $this->orders = new OrdersApi($requester);
        $this->account = new AccountApi($requester);
    }
}
