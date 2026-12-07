<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

use onOrg\OnlineProxyApi\Exception\ApiError;
use onOrg\OnlineProxyApi\Exception\TransportError;

/**
 * Bought orders (`v1/orders`, `v1/proxy-recoveries`): `$client->orders`. An order is a bought proxy; its `id` is
 * the proxy `id` of the Client API.
 *
 * @phpstan-import-type Protocol from ClientApi
 *
 * @phpstan-type Order array{
 *     id: int,
 *     proxy_id: int,
 *     user_id: int,
 *     login: string,
 *     password: string,
 *     protocol: Protocol,
 *     host: string,
 *     port: int,
 *     ip_version: 'IPv4'|'IPv6',
 *     private: bool,
 *     geo_country: string,
 *     geo_region: string|null,
 *     geo_city: string|null,
 *     geo_operator: string|null,
 *     rotate_ip_token: string|null,
 *     rotate_ip_freq: int,
 *     ip_rotated_at: string|null,
 *     city_rotation: bool,
 *     rotate_city_freq: 0|2|8|12|24,
 *     city_rotated_at: string|null,
 *     credentials_changed_at: string|null,
 *     credentials_change_seen_at: string|null,
 *     fingerprint: string|null,
 *     price: string,
 *     fee: string,
 *     income: string,
 *     bonus: string|null,
 *     prolong_period: int|null,
 *     prolong_status: 'success'|'low_balance'|'missing'|'out_of_stock'|'failed'|null,
 *     prolong_order_id: int|null,
 *     period: int,
 *     batch_order_id: int|null,
 *     stop_at: string,
 *     created_at: string|null,
 *     updated_at: string|null,
 * }
 * @phpstan-type BonusTransaction array{
 *     id: int,
 *     bonus_id: int,
 *     type: 'credit'|'debit',
 *     kind: 'order',
 *     amount: string,
 *     before: string,
 *     after: string,
 *     order_id: int,
 *     created_at: string,
 * }
 * @phpstan-type Cashback array{
 *     id: int,
 *     order_id: int,
 *     percent: int|float|null,
 *     refund: string,
 *     write_off: string,
 *     user_id: int|null,
 *     created_at: string|null,
 *     updated_at: string|null,
 * }
 * @phpstan-type BuyerOrder array{
 *     id: int,
 *     proxy_id: int,
 *     user_id: int,
 *     login: string,
 *     password: string,
 *     protocol: Protocol,
 *     host: string,
 *     port: int,
 *     ip_version: 'IPv4'|'IPv6',
 *     private: bool,
 *     geo_country: string,
 *     geo_region: string|null,
 *     geo_city: string|null,
 *     geo_operator: string|null,
 *     rotate_ip_token: string|null,
 *     rotate_ip_freq: int,
 *     ip_rotated_at: string|null,
 *     city_rotation: bool,
 *     rotate_city_freq: 0|2|8|12|24,
 *     city_rotated_at: string|null,
 *     credentials_changed_at: string|null,
 *     credentials_change_seen_at: string|null,
 *     fingerprint: string|null,
 *     price: string,
 *     fee: string,
 *     income: string,
 *     bonus: string|null,
 *     prolong_period: int|null,
 *     prolong_status: 'success'|'low_balance'|'missing'|'out_of_stock'|'failed'|null,
 *     prolong_order_id: int|null,
 *     period: int,
 *     batch_order_id: int|null,
 *     stop_at: string,
 *     created_at: string|null,
 *     updated_at: string|null,
 *     proxy: array{id: int, hostname: string|null},
 *     cashback: Cashback|null,
 *     debit_bonus_transaction: BonusTransaction|null,
 *     credit_bonus_transaction: BonusTransaction|null,
 * }
 * @phpstan-type Page array{
 *     data: list<BuyerOrder>,
 *     links: array{first: string, last: string, prev: string|null, next: string|null},
 *     meta: array{
 *         current_page: int,
 *         from: int|null,
 *         last_page: int,
 *         links: list<array{url: string|null, label: string, page?: int|null, active: bool}>,
 *         path: string,
 *         per_page: int,
 *         to: int|null,
 *         total: int,
 *     },
 * }
 * @phpstan-type OrderRotation array{rotate_ip_available_in: int}
 * @phpstan-type Credentials array{protocol: Protocol, host: string, port: int, login: string, password: string}
 * @phpstan-type ExternalIp array{ip: string}
 * @phpstan-type VpnConfig array{contentType: string, filename: string|null, bytes: string}
 * @phpstan-type ProtocolChange array{
 *     id: int,
 *     order_id: int,
 *     changes: array{
 *         protocol?: array{from: Protocol, to: Protocol},
 *         login?: array{from: string, to: string},
 *         password?: array{from: string, to: string},
 *         host?: array{from: string, to: string},
 *         port?: array{from: int, to: int},
 *         proxy_id?: array{from: int, to: int},
 *     },
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type ProxyRecovery array{
 *     id: int,
 *     order_id: int,
 *     replace_allowed: bool,
 *     state: 'new'|'precheck'|'reboot'|'postcheck'|'replace',
 *     precheck: bool|null,
 *     reboot: 'success'|'throttle'|'fail'|null,
 *     postcheck: bool|null,
 *     replace: 'equipment'|'proxy'|'out_of_stock'|null,
 *     replace_changes: array<string, array{from: string|int, to: string|int}>|null,
 *     status: 'success'|'fail'|'expired'|null,
 *     ticket_id: int|null,
 *     available_in: int,
 *     created_at: string|null,
 *     updated_at: string|null,
 * }
 * @phpstan-type Feedback array{
 *     id: int,
 *     order_id: int,
 *     rating: bool|null,
 *     review: string|null,
 *     created_at: string,
 *     updated_at: string,
 * }
 */
final class OrdersApi
{
    /** @internal created by `OnlineProxy` */
    public function __construct(private readonly Requester $requester)
    {
    }

    /**
     * Your orders, newest first, 15 per page. The paginator is returned whole (`data`, `links`, `meta`).
     *
     * @param string|null $from created at or after; prefer ISO-8601 with an offset (no offset = UTC+3)
     * @param string|null $to   created at or before
     * @param int|null    $page from 1
     *
     * @return Page
     *
     * @throws ApiError|TransportError
     */
    public function list(?string $from = null, ?string $to = null, ?int $page = null): array
    {
        /** @var Page */
        return $this->requester->json('GET', 'v1/orders/buyer', ['from' => $from, 'to' => $to, 'page' => $page]);
    }

    /**
     * Changes rotation intervals and auto-renewal; omitted (`null`) arguments keep their values.
     *
     * @param int|null         $rotateIpFreq   minutes, 0–60; `0` — off
     * @param 0|2|8|12|24|null $rotateCityFreq hours; `0` — off
     * @param int|null         $prolongPeriod  auto-renewal period, days; `0` turns auto-renewal off (sent as `null`)
     *
     * @return Order
     *
     * @throws ApiError|TransportError
     */
    public function update(int $id, ?int $rotateIpFreq = null, ?int $rotateCityFreq = null, ?int $prolongPeriod = null): array
    {
        $body = Normalize::compact(['rotate_ip_freq' => $rotateIpFreq, 'rotate_city_freq' => $rotateCityFreq, 'prolong_period' => $prolongPeriod]);
        if ($prolongPeriod === 0) {
            $body['prolong_period'] = null;
        }

        /** @var Order */
        return Normalize::data($this->requester->json('PUT', 'v1/orders/' . Normalize::pathId($id), body: $body));
    }

    /**
     * Queues an IP rotation (once per 60 s per order). Returns the seconds until the next one is allowed.
     *
     * @return OrderRotation
     *
     * @throws ApiError|TransportError
     */
    public function rotate(int $id): array
    {
        /** @var OrderRotation */
        return $this->requester->json('POST', 'v1/orders/' . Normalize::pathId($id) . '/rotate');
    }

    /**
     * Current connection settings of an active order (10 requests per minute per user).
     *
     * @return Credentials
     *
     * @throws ApiError|TransportError
     */
    public function credentials(int $id): array
    {
        /** @var Credentials */
        return Normalize::data($this->requester->json('GET', 'v1/orders/' . Normalize::pathId($id) . '/credentials'));
    }

    /**
     * The IP address seen through the proxy (can take ~10 s).
     *
     * @return ExternalIp
     *
     * @throws ApiError|TransportError
     */
    public function externalIp(int $id): array
    {
        /** @var ExternalIp */
        return $this->requester->json('GET', 'v1/orders/' . Normalize::pathId($id) . '/external-ip');
    }

    /**
     * Downloads the OpenVPN configuration: `.ovpn` (`text/plain`) or a zip, depending on the provider.
     * `bytes` is the file content as a binary string.
     *
     * @return VpnConfig
     *
     * @throws ApiError|TransportError
     */
    public function vpnConfig(int $id): array
    {
        return $this->requester->download('v1/orders/' . Normalize::pathId($id) . '/vpn-config');
    }

    /**
     * Switches the proxy to another protocol (at most twice per order). Apply the `to` values of `changes`.
     *
     * @param Protocol $protocol
     *
     * @return ProtocolChange
     *
     * @throws ApiError|TransportError
     */
    public function changeProtocol(int $id, string $protocol): array
    {
        /** @var ProtocolChange */
        return Normalize::data($this->requester->json('POST', 'v1/orders/' . Normalize::pathId($id) . '/protocol-change', body: ['protocol' => $protocol]));
    }

    /**
     * Queues a recovery of a non-working private proxy. Poll it with `recovery($id)`.
     *
     * @param bool $replaceAllowed allow replacing the equipment or the proxy (changes the credentials) when a reboot does not help
     *
     * @return ProxyRecovery
     *
     * @throws ApiError|TransportError
     */
    public function recover(int $id, bool $replaceAllowed): array
    {
        /** @var ProxyRecovery */
        return Normalize::data($this->requester->json('POST', 'v1/orders/' . Normalize::pathId($id) . '/recover', body: ['replace_allowed' => $replaceAllowed]));
    }

    /**
     * A recovery; poll until `status` is not `null`.
     *
     * @return ProxyRecovery
     *
     * @throws ApiError|TransportError
     */
    public function recovery(int $recoveryId): array
    {
        /** @var ProxyRecovery */
        return Normalize::data($this->requester->json('GET', 'v1/proxy-recoveries/' . Normalize::pathId($recoveryId)));
    }

    /**
     * Creates the order feedback, or updates it (omitted fields keep their values).
     *
     * @param bool|null   $rating `true` — good, `false` — bad
     * @param string|null $review 4–255 characters
     *
     * @return Feedback
     *
     * @throws ApiError|TransportError
     */
    public function feedback(int $id, ?bool $rating = null, ?string $review = null): array
    {
        /** @var Feedback */
        return Normalize::data($this->requester->json('POST', 'v1/orders/' . Normalize::pathId($id) . '/feedback', body: Normalize::compact([
            'rating' => $rating,
            'review' => $review,
        ])));
    }
}
