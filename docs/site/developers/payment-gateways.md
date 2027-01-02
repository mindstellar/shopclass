---
title: Payment gateways
description: "Take payments in ShopClass by registering a gateway, and give it a declared settings page: walked through with the Test Payments plugin."
sidebar:
  order: 23
---

Core sells credits, keeps the wallet and applies upgrades. It never touches money.
A **gateway plugin** does one job: take the payment and report back "this order
is paid". Core then mints the credits.

The **Test Payments** plugin (`oc-content/plugins/test-gateway/` in the core repository) is a
complete gateway that moves no money. Read it next to this page. It has three
files that matter:

| File | Shows |
|---|---|
| `TestGateway.php` | The `PaymentGateway` implementation |
| `settings.php` | A declared settings page |
| `index.php` | The wiring: registration, routes, admin notice |

## Registering a gateway

Implement `mindstellar\billing\PaymentGateway` and register it on the
`register_payment_gateways` hook, while billing is on. The hook fires once, the first time
a page asks for payment methods, so other pages never build your gateway. Add the hook when
your plugin loads, as below:

```php
use mindstellar\billing\PaymentGatewayRegistry;

osc_add_hook(PaymentGatewayRegistry::HOOK, static function (PaymentGatewayRegistry $registry) {
    if (osc_billing_enabled()) {
        $registry->register(new AcmePayGateway());
    }
});
```

Before Shopclass 7.0 the hook does not exist. To support both, when
`defined(PaymentGatewayRegistry::class . '::HOOK')` is false register on `init`, and on
`init_billing_non_secure` for the payment callback, which does not run `init`.

The interface has six methods:

| Method | Returns |
|---|---|
| `getId()` | A permanent slug stored on every order, e.g. `'test'` |
| `getName()` | The label at checkout and in the admin |
| `getSupportedCurrencies()` | ISO 4217 codes. A malformed one makes `register()` throw. Checkout matches it against the cart's currency in a shop (the site currency, as a shop has one), and against the package's currency, the fees currency, for a classifieds fee. `osc_billing_currency()` returns the one that applies |
| `isConfigured()` | `false` keeps it listed in the admin but off the checkout |
| `createCheckout(Order $order)` | A `CheckoutIntent`: a redirect, or markup to show |
| `handleCallback(array $request)` | A `CallbackResult`: paid, failed, refunded or ignored |

### Checkout

The order is already saved as pending when `createCheckout()` runs, so its id is
safe to hand to the provider. Test Payments redirects to its own hosted page:

```php
public function createCheckout(Order $order): CheckoutIntent
{
    return CheckoutIntent::redirect(self::checkoutUrl($order->getId()));
}
```

An order with a total of 0 never reaches a gateway: core marks it paid when it is placed and
stores the gateway id `none` (`Order::NO_PAYMENT`), which `register()` refuses for a gateway.

Return `CheckoutIntent::html($markup)` instead to render in place, as core's bank
transfer gateway does. Core prints that markup unescaped, so escape everything in it.

To keep the provider's id for the checkout (a session id, say), call
`OrderStore::attachRef($order->getId(), $this->getId(), $ref)`; it works only while the
order is pending, and a new checkout for the same order replaces it.
If `createCheckout()` throws, core logs it, leaves the order pending and tells the buyer
the payment method is not available.

Implement `DashboardLinkGateway::dashboardUrl()` to put a **View payment** link to the payment
in your provider's dashboard on the admin order screen; core shows only an https URL.
To keep a small value of your own on an order, such as whether it was a live or test
payment, call `OrderStore::setMeta($orderId, 'my_key', $value)`; keys starting with `_` are
core's, and `null` removes the key. Start the key with your gateway id and `_` (for example
`stripe_livemode`) to keep it off the order screen.

### The callback

Providers post to one core route:

```
index.php?page=billing&action=callback&gateway=<your id>
```

It has no session and no CSRF token, so **anyone can post to it**. Your
`handleCallback()` must prove the request came from the provider. Test Payments
signs every field with HMAC-SHA256 and refuses anything else:

```php
public function handleCallback(array $request): CallbackResult
{
    if (!self::enabled()) {
        return CallbackResult::ignored('test payments are switched off');
    }
    $fields = self::parse($request);            // shape of every field
    if ($fields === null) {
        return CallbackResult::ignored('malformed callback');
    }
    if (!hash_equals(self::sign($fields), (string) $request['sig'])) {
        return CallbackResult::ignored('bad signature');
    }
    if (abs(time() - (int) $fields['ts']) > self::window()) {
        return CallbackResult::ignored('callback expired');
    }

    // Declined and refunded are handled here too; see the file.
    // Echo the provider's own figures. Core compares them with the order.
    return CallbackResult::paid((int) $fields['order'], $fields['ref'], (int) $fields['amount'], $fields['currency']);
}
```

A real provider gives you the secret. Test Payments has none, so it derives a key
from the install's signing key:

```php
hash_hmac('sha256', 'test-gateway-callback', \mindstellar\security\SigningKey::get());
```

### What core checks for you

After your gateway accepts a callback, `Billing::handleCallback()`:

- refuses a **paid** result whose amount or currency differs from the order, but
  only if you pass them, so always pass them;
- refuses an order that belongs to another gateway;
- settles an order only while it is pending, and keys the credit on the order,
  so a **replayed** callback credits nothing;
- lets only a paid order be refunded;
- never reopens an order already closed as **failed**. A verified paid callback for
  one is logged as `paid after close` in the activity log, for the admin to settle.

Core does **not** compare money on a failed or refunded result. Check those
yourself if the provider sends figures, as `TestGateway::handleCallback()` does.

Return `CallbackResult::ignored()` for pings, duplicates and anything you refuse.
The route answers `200 OK` with the same body for every decision, so a response
never reveals whether an order exists.

### Guests

:::note[New in 7.2]
A gateway serves guest orders by implementing `GuestGateway`.
:::

A gateway is offered to a guest only when it implements the empty marker `mindstellar\billing\GuestGateway`; guard it with `interface_exists()` to still load on older cores. Your return and pay pages then cannot compare `osc_logged_user_id()` with the order's user, because a guest order has user 0. Use `osc_billing_can_view_order($orderId)` instead, and put `osc_billing_order_key($orderId)` in the URL you give the buyer in `createCheckout()`. Take the customer's e-mail and name from the order's `_buyer` data. Call `osc_billing_order_key()` only for the buyer who just placed or opened the order.

### Pages of your own

The test checkout page and its buttons are [controller routes](/docs/developers/routes/#controller-routes).
Check the buyer owns the order, and call `osc_csrf_check()` on every POST.

**Pay**, **Decline** and **Refund** pass a signed payload to `Billing::handleCallback()`:
the same call the callback route makes. **Leave pending** and **Fail with error** send
nothing. The page can also print a `curl` command that posts that
payload to the real route, for replay tests.

## Receipts

Core e-mails the buyer a receipt when `Billing::markPaid()` settles an order, for every
gateway, and shows a printable receipt page. A gateway does nothing for this. The
**Payment method** line is your `getName()` and **Payment reference** is the ref you
settle with.

## Refunds from the admin

Implement `mindstellar\billing\RefundableGateway` instead of `PaymentGateway` and add
one method. A paid order of your gateway then shows a **Refund** button on its admin
order screen.

```php
use mindstellar\billing\RefundableGateway;

final class MyGateway implements RefundableGateway
{
    public function refund(Order $order): CallbackResult
    {
        // One key per order, so a double click or a retry refunds once.
        $response = $this->api->refund($order->getExternalRef(), 'refund-order-' . $order->getId());
        if (!$response->ok) {
            return CallbackResult::ignored($response->message); // shown to the admin
        }

        return CallbackResult::refunded($order->getId(), $response->id);
    }
}
```

When the admin confirms, core:

- runs one refund per order at a time, reads the order again and asks your gateway
  only if it is still paid;
- on `refunded()` for this order's id, marks the order refunded and takes the credits
  back, once;
- on `refundPending()`, for a refund the provider accepted but is still processing,
  changes nothing and tells the admin it was sent; the order stays paid until the
  provider's webhook returns `refunded()`;
- on `ignored()`, changes nothing and shows your reason to the admin, so keep it short
  and free of secrets;
- on any other answer, or an exception, changes nothing and logs it.

Core marks the order as sent just before it calls `refund()`, and clears the mark only
on `ignored()` (`refundPending()` keeps it). While the mark is set the Refund button is gone, so an unclear outcome
is never sent twice; the admin checks the provider and uses **Record a refund**.

If the provider also sends a refund webhook, return `refunded()` from
`handleCallback()` as before. Core ignores the second one for an order already refunded.

## Partial refunds

Implement `mindstellar\billing\PartialRefundableGateway` (it extends `RefundableGateway`) and add
`refundPart()`. The admin order page then offers **Refund part** through the provider; without it
the refund is recorded only.

```php
public function refundPart(Order $order, int $amount, string $key): CallbackResult
{
    // $amount is micros of the order's currency; $key is the same on every retry of one refund.
    $response = $this->api->refund($order->getExternalRef(), $amount, $key);
    if (!$response->ok) {
        return CallbackResult::ignored($response->message);
    }

    return CallbackResult::refunded($order->getId(), $response->id);
}
```

Core checks the amount against what is left to refund and holds the order's refund lock. On
`refunded()` or `refundPending()` it issues the credit note with your refund id; on `ignored()` it
changes nothing. Throw when the outcome is unknown, such as a timeout or a 5xx: the key stays open,
so the admin's retry sends the same key. The order becomes refunded when the credit notes reach the paid total, so a full
refund webhook that arrives later adds only the remainder. Guard the `implements` with
`interface_exists()` if your plugin must run on older cores.

A return is refunded through this same part refund, started by the admin's **Refund…** on an accepted return. Your `refundPart()` sees nothing new; the credit note is the return's.

## Invoices

Core issues a numbered invoice after `markPaid()` and a credit note after each refund. A gateway
does nothing for this. Plugins add lines to the frozen document with the `billing_document_compose`
event and react to `billing_document_issued`.

## Declaring its settings page

`settings.php` returns the spec; `index.php` registers it:

```php
osc_register_settings_page(TestGateway::PAGE, require __DIR__ . '/settings.php');
```

Core draws the form, checks CSRF and capability, validates, saves under the
`test-gateway` preference section and adds **Plugins → Test payments**. The plugin
has no form markup and no save handler.

It uses five field types. The parts worth copying, labels and help left out:

```php
array('type' => 'checkbox', 'name' => 'enabled'),
array('type' => 'text', 'name' => 'name', 'default' => __('Test payment', 'test-gateway'), 'maxlength' => 60,
      'depends' => 'enabled', 'required' => true),
array('type' => 'select', 'name' => 'mode', 'default' => 'choose',
      'options' => array('choose' => __('Test checkout page', 'test-gateway'), 'auto' => __('Instant, no page', 'test-gateway'))),
array('type' => 'radio', 'name' => 'auto_outcome', 'default' => 'paid',
      'options' => array('paid' => __('Paid', 'test-gateway'), 'declined' => __('Declined', 'test-gateway'), 'pending' => __('Left pending', 'test-gateway')),
      'depends' => 'mode', 'depends_value' => 'auto'),
array('type' => 'number', 'name' => 'window', 'suffix' => __('minutes', 'test-gateway'),
      'min' => 1, 'max' => 1440, 'default' => 30, 'required' => true),
```

- `depends => 'enabled'` hides *Name* and ignores its submitted value while test mode is off.
- `depends_value => 'auto'` shows *Outcome* only for that one select value.
- The *Currencies* field adds `sanitize` and `validate` callables for a rule no
  type covers.

Read values anywhere, typed by field:

```php
if (osc_settings_value('test-gateway', 'enabled')) {       // bool
    $minutes = osc_settings_value('test-gateway', 'window'); // int
}
```

Point the plugin list's **Configure** link at the page, and delete the values on
uninstall:

```php
use mindstellar\settings\SettingsPageRegistry;

osc_add_hook(osc_plugin_path(__FILE__) . '_configure', static function () {
    osc_redirect_to(osc_settings_page_url('test-gateway'));
});

osc_add_hook(osc_plugin_path(__FILE__) . '_uninstall', static function () {
    foreach (array_keys(SettingsPageRegistry::getInstance()->fields('test-gateway')) as $name) {
        osc_delete_preference($name, 'test-gateway');
    }
});
```

## Trying it

1. Turn billing on and add a credit package under **Billing → Packages**.
2. Copy `oc-content/plugins/test-gateway/` from the core repository into your site, install
   **Test Payments**, open **Plugins → Test payments** and tick *Test mode*.
3. As a user, buy a package with the test payment method.
4. Press **Pay**, **Decline**, **Leave pending** or **Fail with error**. A paid order
   shows **Refund** on the same page.
5. Check **Billing → Orders** and the order's credit movements. A paid order there
   also has a **Refund** button.

An admin notice stays on every admin page while test mode is on.
`tests/unit/billing/test-gateway.php` covers the signature, age, amount, replay and
switched-off checks against a real database.
