# Account

> Money and bonus balances, purchase check, rental periods and the service fee — $client->account.

All methods can throw `AuthError`, `BannedError`, `RateLimitError` and `TransportError`.

## payment

Money and bonus balances.

```php
/** @return array{payment: Payment|null, bonus: Bonus|null} */
public function payment(): array
```

`Payment`: `id, id_user, spent, income_usd, income_now, created_at, updated_at, balance` — the amounts are JSON **numbers** here (`int|float`), unlike everywhere else. `Bonus`: `id, user_id, balance, created_at, updated_at` with `balance` a decimal string; `null` until the first bonus. For the money balance as a string use [`client->balance()`](/client#balance).

```php
['payment' => $payment, 'bonus' => $bonus] = $client->account->payment();
```

## checkBalance

Whether the balances cover `count` proxies at `price` each, and how the payment would be split (bonus balance first).

```php
public function checkBalance(string $price, int $count): array // BalanceCheck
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
        price
      </code>
    </td>
    
    <td>
      <code>
        string
      </code>
    </td>
    
    <td>
      Price of one proxy, USD.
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

`BalanceCheck`: `enough, lack, bonus_usage, bonus_left, bonus_credit, balance_usage, balance_left`, amounts as decimal strings.

```php
$check = $client->account->checkBalance(price: '2.50', count: 3);
if (!$check['enough']) {
    echo "missing {$check['lack']} USD\n";
}
```

Errors: `ValidationError`, `ApiError` with `status` 200 for a billing error (`Payment not found!`).

## periods

Rental periods in days. Deprecated by the server: prefer [`sale->pools()`](/sale#pools).

```php
public function periods(): array // list<int>
```

```php
$periods = $client->account->periods(); // [1, 7, 14, 30]
```

## fee

The service fee included in catalog prices: `percent` of the price, at least `min`. Purchases below `min` are refused.

```php
/** @return array{percent: int|float, min: string} */
public function fee(): array
```

```php
['percent' => $percent, 'min' => $min] = $client->account->fee();
```
