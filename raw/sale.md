# Sale

> Catalog, pools, purchases, batch orders, stock subscriptions and deferred orders — $client->sale.

The sale part of the cabinet API (`https://onlineproxy.io/api/v1`). Prices are grouped into pools: one per period, country, type and price. Buy at a pool `price` exactly.

`OrderFilter`: `ProxyFilter` (see [Client API](/client)) plus `'cityRotation' => bool` — lists (empty = any) plus a boolean. The server echoes stored filters as `SaleFilters` (`geo_country => [], …, city_rotation => false`, every key present).

`period` is one of `1`, `7`, `14`, `30` (days). All methods except `catalog` and `countries` need a token and can throw `AuthError`, `BannedError`, `RateLimitError` (120 requests per minute) and `TransportError`.

## catalog

Public price overview per country. No token needed.

```php
public function catalog(): array // list<CatalogItem>
```

`CatalogItem`: `country`, `types` (`[['type' => 'shared', 'price' => …], ['type' => 'private', 'price' => …]]`), `periods` (`list` of `period` 1/7/30 with its `types`). `price` is `null` when not in stock.

```php
$catalog = $client->sale->catalog();
```

## countries

Country codes enabled for the catalog, sorted. No token needed. Not the list of countries in stock.

```php
public function countries(): array // list<string>
```

```php
$codes = $client->sale->countries(); // ['AD', 'AE', …]
```

## pools

Sale pools with the stock at each price.

```php
public function pools(array $filter = [], ?int $period = null, ?bool $cityRotation = null): array // list<Pool>
```

`Pool`: `filters` (`geo_country`, `type`), `count`, `price`, `period`.

```php
$pools = $client->sale->pools(['geoCountry' => ['DE']], period: 7);
```

Errors: `ValidationError`.

## offer

What `count` purchases of a pool would get. Here `filters['type']` is a single value and required.

```php
public function offer(array $filters, int $period, string $price, int $count): array // Offer
```

<table>
<thead>
  <tr>
    <th>
      Param
    </th>
    
    <th>
      Type
    </th>
    
    <th>
      Description
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        filters
      </code>
    </td>
    
    <td>
      <code>
        OfferFilter
      </code>
    </td>
    
    <td>
      <code>
        OrderFilter
      </code>
      
       with a required single <code>
        'type' => 'private'|'shared'
      </code>
      
      .
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        period
      </code>
    </td>
    
    <td>
      <code>
        int
      </code>
    </td>
    
    <td>
      1, 7, 14 or 30 days.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        price
      </code>
    </td>
    
    <td>
      <code>
        string
      </code>
    </td>
    
    <td>
      A pool price.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        count
      </code>
    </td>
    
    <td>
      <code>
        int
      </code>
    </td>
    
    <td>
      1–10.
    </td>
  </tr>
</tbody>
</table>

`Offer`: `geo_city` (`list<string>`), `geo_operator`, `rotate` (`configurable`, `freq`, or `null`), `network` (`list<'3g'|'4g'|'5g'>`), `vpn`, `fingerprint_supported`.

```php
$offer = $client->sale->offer(filters: ['type' => 'shared', 'geoCountry' => ['US']], period: 7, price: '5.00', count: 2);
```

Errors: `ApiError` 400 `No proxies available to order` (no pool at this price or not enough stock), `ValidationError`.

## orderMany

Buys one proxy from a pool and debits the balance (bonus balance first, up to 30 % of the price). Synchronous: returns the created order (an [`Order`](/orders)).

```php
public function orderMany(int $period, string $price, array $filters = [], ?int $proxyId = null, ?string $referrerShopId = null): array // Order
```

<table>
<thead>
  <tr>
    <th>
      Param
    </th>
    
    <th>
      Type
    </th>
    
    <th>
      Description
    </th>
  </tr>
</thead>

<tbody>
  <tr>
    <td>
      <code>
        period
      </code>
      
      , <code>
        price
      </code>
    </td>
    
    <td>
      <code>
        int
      </code>
      
      , <code>
        string
      </code>
    </td>
    
    <td>
      The pool's period and exact price.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        filters
      </code>
    </td>
    
    <td>
      <code>
        OrderFilter
      </code>
    </td>
    
    <td>
      Pool filters.
    </td>
  </tr>
  
  <tr>
    <td>
      <code>
        proxyId
      </code>
      
      , <code>
        referrerShopId
      </code>
    </td>
    
    <td>
      <code>
        ?int
      </code>
      
      , <code>
        ?string
      </code>
    </td>
    
    <td>
      Showcase purchase of a seller's proxy: both together.
    </td>
  </tr>
</tbody>
</table>

```php
$order = $client->sale->orderMany(filters: ['geoCountry' => ['DE']], period: 1, price: '2.50');
```

Errors: `ApiError` 400 `Insufficient funds.` / `No proxies available to order`, `ApiError` with `status` 200 for a billing error (`Payment not found!`), `ValidationError`.

## batchOrder

Queues the purchase of 2–10 proxies from one pool. A background job buys them; the created orders carry `batch_order_id`.

```php
public function batchOrder(int $period, string $price, int $count, array $filters = []): array // BatchOrder
```

`BatchOrder`: `id, user_id, filters, period, price, count, status, created_at, updated_at`; `status` is `new` in this answer.

```php
$batch = $client->sale->batchOrder(filters: ['geoCountry' => ['US']], period: 7, price: '5.00', count: 3);
```

Errors: `ApiError` 400 `Insufficient funds.` / `No proxies available to order`, `ApiError` status 200 (billing), `ValidationError`.

## subscribe

E-mail notification once matching proxies are in stock.

```php
public function subscribe(string $email, array $filters = [], ?int $period = null): array // Subscription
```

An identical open subscription is returned unchanged. `Subscription`: `id, user_id, email, filters, period, check_at, satisfied_at, created_at, updated_at`.

```php
$subscription = $client->sale->subscribe(email: 'me@example.com', filters: ['geoCountry' => ['FR']]);
```

Errors: `ApiError` 400 `Proxy in stock` (buy instead), `RateLimitError` with `retryAfter` `null` at 25 subscriptions, `ValidationError`.

## deferredOrders

Your deferred orders, not paginated.

```php
public function deferredOrders(?string $status = null, ?bool $recent = null): array // list<DeferredOrder>
```

`recent: true` — only those updated within 30 minutes. `status`: `new`, `pending`, `success`, `missing`, `low_balance`, `failed`, `expired`.

```php
$pending = $client->sale->deferredOrders(status: 'pending');
```

## createDeferredOrder

Saves a purchase to run after a balance top-up that references its id. No balance check, no debit now.

```php
public function createDeferredOrder(int $period, string $price, array $filters = [], ?int $proxyId = null, ?string $referrerShopId = null): array // DeferredOrder
```

`DeferredOrder`: `id, user_id, payment_order_id, shop_user_id, proxy_id, filters, period, price, test_allow_real, status, order_id, created_at, updated_at`.

```php
$deferred = $client->sale->createDeferredOrder(filters: ['geoCountry' => ['DE']], period: 30, price: '40.00');
```

Errors: `ApiError` 400 `No proxies available to order` (no pool at this price), `ValidationError`.
