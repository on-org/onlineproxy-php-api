# onlineproxy-php-api

[![Packagist](https://img.shields.io/packagist/v/on-org/onlineproxy-api.svg)](https://packagist.org/packages/on-org/onlineproxy-api)
[![CI](https://github.com/on-org/onlineproxy-php-api/actions/workflows/ci.yml/badge.svg)](https://github.com/on-org/onlineproxy-php-api/actions/workflows/ci.yml)

PHP client for the [OnlineProxy](https://onlineproxy.io) API: buy mobile proxies, manage and rotate them.
PHP 8.1+, ext-curl, no runtime dependencies.

```bash
composer require on-org/onlineproxy-api
```

```php
use onOrg\OnlineProxyApi\OnlineProxy;

$client = new OnlineProxy(apiKey: getenv('ONLINEPROXY_KEY') ?: null);

$balance = $client->client->balance()['balance'];
$tariff = $client->client->tariffs(['geoCountry' => ['DE']])[0] ?? null;
if ($tariff !== null) {
    $proxy = $client->client->order(filters: ['geoCountry' => ['DE']], period: $tariff['period'], price: $tariff['price']);
    echo "balance {$balance} USD, proxy {$proxy['host']}:{$proxy['port']}\n";
    if ($proxy['rotate_ip_url'] !== null) {
        $client->client->rotate($proxy['rotate_ip_url']);
    }
}
```

## Testing

`MockOnlineProxy` is a built-in offline fake of the API: test your integration without network, token or money.
More in the [testing guide](https://on-org.github.io/onlineproxy-php-api/testing).

```php
use onOrg\OnlineProxyApi\Exception\RateLimitError;
use onOrg\OnlineProxyApi\Mock\MockOnlineProxy;

$mock = new MockOnlineProxy(balance: '10.00');
$client = $mock->client();

$proxy = $client->client->order(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50');
assert($mock->balance() === '7.50');
$url = (string) $proxy['rotate_ip_url'];
$client->client->rotate($url);
try {
    $client->client->rotate($url);
    assert(false, 'expected the 120 s cooldown');
} catch (RateLimitError $e) {
    assert($e->retryAfter === 120);
}
$mock->advanceClock(120);
assert($client->client->rotate($url) === true);
```

Documentation: **https://on-org.github.io/onlineproxy-php-api/** · Changes: [CHANGELOG.md](CHANGELOG.md) · License: Apache-2.0
