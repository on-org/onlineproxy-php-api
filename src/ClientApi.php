<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\TransportError;

/**
 * Client API (`client/v1`): `$client->client`.
 *
 * Results keep the server's snake_case keys; money is a decimal string (`"2.50"`), dates ISO-8601 strings.
 *
 * @phpstan-type ProxyType 'private'|'shared'
 * @phpstan-type Protocol 'http'|'socks5'
 * @phpstan-type ProxyFilter array{
 *     geoCountry?: list<string>,
 *     geoRegion?: list<string>,
 *     geoCity?: list<string>,
 *     geoOperator?: list<string>,
 *     type?: list<ProxyType>,
 *     protocol?: list<Protocol>,
 * }
 * @phpstan-type OrderFilter array{
 *     geoCountry?: list<string>,
 *     geoRegion?: list<string>,
 *     geoCity?: list<string>,
 *     geoOperator?: list<string>,
 *     type?: list<ProxyType>,
 *     protocol?: list<Protocol>,
 *     cityRotation?: bool,
 * }
 * @phpstan-type Balance array{balance: string}
 * @phpstan-type FilterCity array{geo_city: string, geo_country: string}
 * @phpstan-type FilterOperator array{geo_operator: string, geo_country: string}
 * @phpstan-type AvailableFilters array{
 *     geo_country: list<string|null>,
 *     geo_region: list<string|null>,
 *     geo_city: list<FilterCity>,
 *     geo_operator: list<FilterOperator>,
 *     type: list<ProxyType>,
 *     protocol: list<Protocol>,
 * }
 * @phpstan-type Tariff array{period: int, price: string}
 * @phpstan-type Proxy array{
 *     id: int,
 *     login: string|null,
 *     password: string|null,
 *     protocol: Protocol,
 *     host: string,
 *     port: int,
 *     geo_country: string,
 *     geo_city: string|null,
 *     geo_operator: string|null,
 *     private: bool,
 *     rotate_ip_url: string|null,
 *     rotate_ip_freq: int,
 *     rotate_ip_freq_options: list<int>|null,
 *     city_rotation: bool,
 *     rotate_city_freq: 0|2|8|12|24,
 *     start_at: string,
 *     stop_at: string,
 * }
 * @phpstan-type FingerprintProfiles array{profiles: list<string>, current: string|null}
 */
final class ClientApi
{
    /** @internal created by `OnlineProxy` */
    public function __construct(private readonly Requester $requester)
    {
    }

    /**
     * Account balance in USD (`'97.50'`, negative when below zero).
     *
     * @return Balance
     *
     * @throws ApiError|TransportError
     */
    public function balance(): array
    {
        /** @var Balance */
        return $this->requester->json('GET', 'client/v1/balance');
    }

    /**
     * Filter values of proxies available for purchase under `$filter`. Lists are normalized to lists (the server
     * may send objects with numeric keys).
     *
     * @param ProxyFilter $filter
     *
     * @return AvailableFilters
     *
     * @throws ApiError|TransportError
     */
    public function filters(array $filter = []): array
    {
        $res = $this->requester->json('GET', 'client/v1/filters', Normalize::filters($filter));
        $res = is_array($res) ? $res : [];

        /** @var AvailableFilters */
        return [
            'geo_country' => Normalize::list($res['geo_country'] ?? null),
            'geo_region' => Normalize::list($res['geo_region'] ?? null),
            'geo_city' => Normalize::list($res['geo_city'] ?? null),
            'geo_operator' => Normalize::list($res['geo_operator'] ?? null),
            'type' => Normalize::list($res['type'] ?? null),
            'protocol' => Normalize::list($res['protocol'] ?? null),
        ];
    }

    /**
     * Periods available under `$filter` with their current minimum price. `[]` when nothing is available.
     *
     * @param ProxyFilter $filter
     *
     * @return list<Tariff>
     *
     * @throws ApiError|TransportError
     */
    public function tariffs(array $filter = []): array
    {
        /** @var list<Tariff> */
        return $this->requester->json('GET', 'client/v1/tariffs', Normalize::filters($filter));
    }

    /**
     * Buys one proxy and charges the balance. `$price` must equal the current tariff price for `$period` and the
     * same filters. Not idempotent. 400 (`ApiError`) when nothing matches, the price differs, or the balance is low.
     *
     * @param int         $period  days, a `period` of `tariffs()`
     * @param string      $price   the current `price` of that period, unchanged
     * @param OrderFilter $filters the filters used for `tariffs()`
     *
     * @return Proxy
     *
     * @throws ApiError|TransportError
     */
    public function order(int $period, string $price, array $filters = []): array
    {
        $wire = Normalize::filters($filters);

        /** @var Proxy */
        return $this->requester->json('POST', 'client/v1/order', body: Normalize::compact([
            'filters' => $wire === [] ? null : $wire,
            'period' => $period,
            'price' => $price,
        ]));
    }

    /**
     * Your active proxies, or with `expired: true` the finished ones. No pagination, no guaranteed order.
     *
     * @return list<Proxy>
     *
     * @throws ApiError|TransportError
     */
    public function proxies(?bool $expired = null): array
    {
        /** @var list<Proxy> */
        return $this->requester->json('GET', 'client/v1/proxies', ['expired' => $expired]);
    }

    /**
     * One proxy, in any state.
     *
     * @return Proxy
     *
     * @throws ApiError|TransportError
     */
    public function proxy(int $id): array
    {
        /** @var Proxy */
        return $this->requester->json('GET', 'client/v1/proxies/' . Normalize::pathId($id));
    }

    /**
     * Changes the automatic IP / city rotation frequency; `0` disables it. Omitted values are kept.
     *
     * @param int|null          $rotateIpFreq   minutes, 0–60
     * @param 0|2|8|12|24|null  $rotateCityFreq hours
     *
     * @return Proxy the updated proxy
     *
     * @throws ApiError|TransportError
     */
    public function updateProxy(int $id, ?int $rotateIpFreq = null, ?int $rotateCityFreq = null): array
    {
        /** @var Proxy */
        return $this->requester->json('PUT', 'client/v1/proxies/' . Normalize::pathId($id), body: Normalize::compact([
            'rotate_ip_freq' => $rotateIpFreq,
            'rotate_city_freq' => $rotateCityFreq,
        ]));
    }

    /**
     * Queues a change of the proxy server within the city (once per 180 s per proxy).
     *
     * @return true
     *
     * @throws ApiError|TransportError
     */
    public function rotateCity(int $id): bool
    {
        $this->requester->json('POST', 'client/v1/proxies/' . Normalize::pathId($id) . '/rotate-city');

        return true;
    }

    /**
     * TCP-fingerprint profiles of a private proxy and the current one.
     *
     * @return FingerprintProfiles
     *
     * @throws ApiError|TransportError
     */
    public function fingerprintProfiles(int $id): array
    {
        /** @var FingerprintProfiles */
        return $this->requester->json('GET', 'client/v1/proxies/' . Normalize::pathId($id) . '/fingerprint-profiles');
    }

    /**
     * Sets the TCP-fingerprint profile (one of `fingerprintProfiles()['profiles']`), or resets it with `null`.
     *
     * @return true
     *
     * @throws ApiError|TransportError
     */
    public function setFingerprint(int $id, ?string $value): bool
    {
        $this->requester->json('PUT', 'client/v1/proxies/' . Normalize::pathId($id) . '/fingerprint', body: ['fingerprint' => $value]);

        return true;
    }

    /**
     * Queues an IP rotation by the proxy's rotation token, once per 120 s per proxy. Pass the `token` of
     * `rotate_ip_url` or the whole `rotate_ip_url`. Sends no bearer token.
     *
     * @return true
     *
     * @throws ApiError|TransportError
     */
    public function rotate(string $tokenOrUrl): bool
    {
        $token = $tokenOrUrl;
        if (preg_match('#^https?://#i', $tokenOrUrl) === 1) {
            parse_str((string) parse_url($tokenOrUrl, PHP_URL_QUERY), $query);
            $token = is_string($query['token'] ?? null) ? $query['token'] : '';
        }
        $this->requester->json('GET', 'client/v1/rotate', ['token' => $token], auth: false);

        return true;
    }
}
