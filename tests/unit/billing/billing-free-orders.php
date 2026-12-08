<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Free products and orders that cost 0: a product with the price 0 is priced with or without a
 * stored currency; an order whose total is 0 needs no payment method and is paid when it is placed,
 * with its stock, hooks and mails once; a total above 0 still needs a method; the daily limit; the
 * refund; the receipt; and the API's quote and order.
 * Usage: php tests/unit/billing/billing-free-orders.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/race.php';

use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\CartPricer;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\Wallet;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;
use PHPMailer\PHPMailer\PHPMailer;

$admin = api_admin_boot('osc_billing_free_orders');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$tom = seed_user($admin, 'tom', 'tom@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');
$settings = static function (array $values): void {
    foreach ($values as $k => $v) {
        Preference::getInstance()->set($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$settings(['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'contactEmail' => 'owner@shop.test']);
require_once ABS_PATH . 'oc-includes/osclass/emails.php';

foreach (['osc_get_domain' => 'shop.test', 'osc_mailserver_name_from' => '', 'osc_mailserver_mail_from' => 'noreply@shop.test', 'osc_themes_path' => ABS_PATH . 'oc-content/themes/', 'osc_theme' => ''] as $fn => $value) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '() { return ' . var_export($value, true) . '; }');
    }
}
if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($withIndex = false)
    {
        return 'https://shop.test/oc-admin/' . ($withIndex ? 'index.php' : '');
    }
}

/** A mailer that keeps what it would have sent. */
final class FreeMails extends PHPMailer
{
    /** @var array<int,array<string,string>> */
    public static array $sent = [];

    public function send()
    {
        self::$sent[] = ['to' => (string) ($this->getToAddresses()[0][0] ?? ''), 'subject' => $this->Subject, 'body' => $this->Body];

        return true;
    }

    /** @return array<int,array<string,string>> what was sent since the last call */
    public static function take(): array
    {
        $sent       = self::$sent;
        self::$sent = [];

        return $sent;
    }
}
osc_add_filter('init_send_mail', static fn ($mail) => new FreeMails(true));

/** A card gateway that, like a real one, cannot take an amount of 0. */
class FreeTestGateway implements PaymentGateway
{
    public int $calls = 0;

    public function __construct(private string $id = 'card')
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return 'Card';
    }

    public function getSupportedCurrencies(): array
    {
        return ['USD'];
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        $this->calls++;
        if ($order->getAmount() < 1) {
            throw new RuntimeException('amount too small');
        }

        return CheckoutIntent::redirect('https://pay.example.test/' . $order->getId());
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored('none');
    }
}
$card = new FreeTestGateway();
PaymentGatewayRegistry::getInstance()->register($card);

$m       = static fn (float $units): int => (int) round($units * 1000000);
$product = static function (string $title, float $price, ?string $currency, array $fields = []) use ($admin, $p, $cat, $sue): int {
    $id = seed_item($admin, $cat, $sue, $title, $price);
    $admin->query("UPDATE {$p}t_item SET fk_c_currency_code = " . ($currency === null ? 'NULL' : "'$currency'") . " WHERE pk_i_id = $id");

    return VariantStore::saveDefault($id, $fields);
};
$admin->query("INSERT IGNORE INTO {$p}t_currency (pk_c_code, s_name, s_description, b_enabled) VALUES ('EUR', 'Euro', '€', 1), ('GBP', 'Pound', '£', 1), ('CAD', 'Canadian dollar', 'C$', 1)");
$guide  = $product('Guide', 0.0, 'USD', ['i_stock' => 10]);
$old    = $product('Old guide', 0.0, null);
$mug    = $product('Mug', 9.0, 'USD');
$euro   = $product('Euro mug', 9.0, 'EUR');
$euroFr = $product('Euro guide', 0.0, 'EUR', ['i_compare_price' => $m(12)]);
$kit    = seed_item($admin, $cat, $sue, 'Kit', 0.0);
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = NULL WHERE pk_i_id = $kit");
[$kitFree, $kitPaid] = VariantStore::saveSet($kit, [
    ['options' => ['Size' => 'Sample'], 'fields' => ['i_price' => null]],
    ['options' => ['Size' => 'Full'], 'fields' => ['i_price' => $m(20)]],
]);
$stock = static fn (int $variant): string => (string) $admin->query("SELECT i_stock FROM {$p}t_item_variant WHERE pk_i_id = $variant")->fetch_row()[0];

$pricer  = new CartPricer();
$quote   = static fn (array $variants, array $ctx = []) => $pricer->quote(array_map(static fn (int $v): array => ['variant' => $v, 'qty' => 1], $variants), $ctx);
$summary = static fn ($q): array => [$q->currency(), array_column($q->lines(), 'variant'), array_column($q->problems(), 'code'), $q->total()];

harness_section('pricing a free product');
pin('with its currency', ['USD', [$guide], [], 0], $summary($quote([$guide])));
pin('stored before without one, in the site currency', ['USD', [$old], [], 0], $summary($quote([$old])));
pin('beside a product in another currency it takes the cart\'s', ['EUR', [$old, $euro], [], $m(9)], $summary($quote([$old, $euro])));
pin('a free product in another currency does not choose the cart\'s or get refused', ['USD', [$euroFr, $mug], [], $m(9)], $summary($quote([$euroFr, $mug])));
$gbp = $product('GBP guide', 0.0, 'GBP');
$cad = $product('CAD mug', 7.0, 'CAD');
pin('a product with a price decides, not a free one before it or the site', ['CAD', [$gbp, $cad], [], $m(7)], $summary($quote([$gbp, $cad])));
pin('and shows no old price in the wrong currency', [null, $m(12)], [$quote([$euroFr, $mug])->lines()[0]['compare_at'], $quote([$euroFr])->lines()[0]['compare_at']]);
pin('alone it is in its own currency', ['EUR', [$euroFr], [], 0], $summary($quote([$euroFr])));
pin('two products with prices in two currencies still do not mix', ['USD', [$mug], ['not_buyable'], $m(9)], $summary($quote([$euro, $mug])));
pin('a free option of a product with no currency sells', ['USD', [$kitFree], [], 0], $summary($quote([$kitFree])));
pin('a priced option does not, as its currency is not known', ['USD', [], ['not_buyable'], 0], $summary($quote([$kitPaid])));
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'USD' WHERE pk_i_id = $kit");
pin('once the product has its currency both sell', ['USD', [$kitFree, $kitPaid], [], $m(20)], $summary($quote([$kitFree, $kitPaid])));

harness_section('whether a quote needs a payment method');
pin('not when the total is 0, yes above it, and an empty cart says nothing of the sort', [false, true, true], [$quote([$guide])->needsPayment(), $quote([$guide, $mug])->needsPayment(), $quote([])->needsPayment()]);
$cardFee = static function ($totals, $cart) use ($m) {
    if (($cart['gateway'] ?? null) === 'card') {
        $totals['fees'][] = ['id' => 'card', 'label' => 'Card fee', 'amount' => $m(2)];
    }

    return $totals;
};
osc_add_filter('cart_totals', $cardFee);
$q = $quote([$guide], ['gateway' => 'card']);
pin('a method\'s own fee is not charged when nothing is due', [0, false, null], [$q->total(), $q->needsPayment(), $q->cart()['gateway']]);
$q = $quote([$mug], ['gateway' => 'card']);
pin('it is charged when something is', [$m(11), true, 'card'], [$q->total(), $q->needsPayment(), $q->cart()['gateway']]);
$wrap = static function ($totals) use ($m) {
    $totals['fees'][] = ['id' => 'wrap', 'label' => 'Gift wrap', 'amount' => $m(3)];

    return $totals;
};
osc_add_filter('cart_totals', $wrap);
$q = $quote([$guide], ['gateway' => 'card']);
pin('a fee for every order makes a free cart due, with the method\'s fee', [$m(5), true, 'card'], [$q->total(), $q->needsPayment(), $q->cart()['gateway']]);
osc_remove_filter('cart_totals', $wrap);

harness_section('placing an order that costs 0');
$address  = ['name' => 'Tom', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$checkout = new GoodsCheckout();
$place    = static fn (int $user, array $variants, string $gateway = '', ?string $coupon = null): array => $checkout->place($user, array_map(static fn (int $v): array => ['variant' => $v, 'qty' => 1], $variants), $address, 'standard', $gateway, '', $coupon);
$orders   = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order")->fetch_row()[0];
$refused  = static function (callable $fn): array {
    try {
        $fn();
    } catch (InvalidException $e) {
        return array_map(static fn (array $x): string => $x['pointer'] . ' ' . $x['code'], $e->errors());
    }

    return ['not refused'];
};
$fired = [];
foreach (['billing_order_placed', 'billing_order_paid', 'billing_order_refunded', 'billing_order_cancelled'] as $hook) {
    osc_add_hook($hook, static function ($orderId) use (&$fired, $hook): void {
        $fired[] = [$hook, (int) $orderId, OrderStore::find((int) $orderId)->getStatus(), \mindstellar\database\Db::inTransaction()];
    });
}

$placed = $place($tom, [$guide]);
$order  = OrderStore::find($placed['order']->getId());
$id     = $order->getId();
pin('it is paid at once with no gateway', [Order::STATUS_PAID, 0, 'USD', Order::NO_PAYMENT, null, true], [$order->getStatus(), $order->getAmount(), $order->getCurrency(), $order->getGateway(), $order->getExternalRef(), $order->getPaidDate() !== null]);
pin('the caller gets the paid order', [Order::STATUS_PAID, true], [$placed['order']->getStatus(), $placed['order']->isPaid()]);
pin('next is the buyer\'s order page', [CheckoutIntent::KIND_REDIRECT, osc_billing_order_return_url($id)], [$placed['next']->getKind(), $placed['next']->getPayload()]);
pin('placed, then paid, once each, after the commit', [['billing_order_placed', $id, 'paid', false], ['billing_order_paid', $id, 'paid', false]], $fired);
pin('the stock is taken once', '9', $stock($guide));
pin('the history has the move to paid', [['pending', 'paid']], array_map(static fn (array $h): array => [$h['from'], $h['to']], $order->history()));
pin('it has its number and lines', ['#' . $id, ['item', 'shipping']], [Receipts::number($order), array_column(OrderLineStore::ofOrder($id), 'kind')]);
pin('it can be shipped and waits in To ship', [true, true], [$order->canShip(), in_array($id, array_map(static fn (Order $o): int => $o->getId(), OrderStore::search(OrderStore::TO_SHIP)), true)]);
pin('the buyer cannot pay again or cancel', [false, false], [$order->canPayAgain(), $order->buyerMayCancel()]);
$sent = FreeMails::take();
pin('one mail to the buyer and one to the owner', ['tom@example.test', 'owner@shop.test'], array_column($sent, 'to'));
pin('the buyer\'s subject does not speak of paying', 'We received your order #' . $id, $sent[0]['subject']);
check('the buyer\'s says no payment was needed', str_contains($sent[0]['body'], 'No payment was needed.') && !str_contains($sent[0]['body'], ', paid on '));
check('the owner\'s names the method', str_contains($sent[1]['body'], 'Payment: No payment needed.'));
pin('no invoice is made or queued', [[], 0], [DocumentStore::forOrder($id), (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type IN ('billing.invoice', 'billing.card_hold_expire')")->fetch_row()[0]]);
pin('settling it again does nothing', [false, '9', []], [Billing::markPaid($order), $stock($guide), FreeMails::take()]);

$calls = $card->calls;
$sentGateway = OrderStore::find($place($tom, [$old], 'card')['order']->getId());
pin('a gateway an older client sends is ignored, with its fee', [Order::STATUS_PAID, Order::NO_PAYMENT, 0, $calls], [$sentGateway->getStatus(), $sentGateway->getGateway(), $sentGateway->getAmount(), $card->calls]);
pin('so is one the site does not have', Order::NO_PAYMENT, $place($tom, [$old], 'gone')['order']->getGateway());
pin('a name that looks like the free one is no way round paying', ['/gateway unavailable'], $refused(static fn () => $place($tom, [$mug], Order::NO_PAYMENT)));
pin('a total above 0 needs a method', ['/gateway required'], $refused(static fn () => $place($tom, [$guide, $mug])));
$due = OrderStore::find($place($tom, [$guide, $mug], 'card')['order']->getId());
pin('and then waits for its money as before', [Order::STATUS_PENDING, 'card', $m(11), $calls + 1], [$due->getStatus(), $due->getGateway(), $due->getAmount(), $card->calls]);
$settings(['billing_shipping_flat' => (string) $m(5)]);
pin('a free product with paid delivery needs a method too', ['/gateway required'], $refused(static fn () => $place($tom, [$guide])));
$settings(['billing_shipping_flat' => '0']);
osc_remove_filter('cart_totals', $cardFee);

$before = [$orders(), $stock($guide)];
$admin->query("CREATE TRIGGER free_not_pending BEFORE INSERT ON {$p}t_billing_order FOR EACH ROW SET NEW.s_status = 'failed'");
$threw = false;
try {
    $place($tom, [$guide]);
} catch (RuntimeException $e) {
    $threw = true;
}
$admin->query('DROP TRIGGER free_not_pending');
pin('an order that cannot be settled is not written and takes no stock', [true, $before], [$threw, [$orders(), $stock($guide)]]);

harness_section('a discount of 100 %');
$coupon = static function ($lines, $cart) {
    if (($cart['coupon'] ?? null) === 'ALL') {
        $lines[] = ['id' => 'all', 'label' => 'ALL', 'amount' => (int) $cart['subtotal']];
    }

    return $lines;
};
osc_add_filter('cart_discount_lines', $coupon);
$full = OrderStore::find($place($tom, [$mug], '', 'ALL')['order']->getId());
pin('the order is free and paid', [Order::STATUS_PAID, 0, true], [$full->getStatus(), $full->getAmount(), $full->isFree()]);
pin('its lines keep the price and the discount', [$m(9), 0, -$m(9)], array_column(OrderLineStore::ofOrder($full->getId()), 'amount'));
pin('without the code it is not', ['/gateway required'], $refused(static fn () => $place($tom, [$mug])));
\mindstellar\boot\CoreServices::dispatcher()->listen(\mindstellar\billing\event\CheckoutStarting::class, static function ($event) use ($ann): void {
    if ((int) ($event->cartArray()['user_id'] ?? 0) === $ann && !empty($event->cartArray()['coupon'])) {
        $event->refuse('/coupon', 'used', 'That code has run out.');
    }
});
$before = $orders();
pin('a plugin\'s coupon limit still refuses it', [['/coupon used'], $before], [$refused(static fn () => $place($ann, [$mug], '', 'ALL')), $orders()]);

harness_section('nothing to deliver');
$digital = static fn () => false;
osc_add_filter('cart_needs_shipping', $digital);
$file = OrderStore::find($checkout->place($tom, [['variant' => $guide, 'qty' => 1]], [], '', '')['order']->getId());
pin('a download needs no address, method or gateway', [Order::STATUS_PAID, null], [$file->getStatus(), $file->meta('_address')]);
osc_remove_filter('cart_needs_shipping', $digital);
pin('goods still need an address', true, in_array('/address/line1 required', $refused(static fn () => $checkout->place($tom, [['variant' => $guide, 'qty' => 1]], [], 'standard', '')), true));

harness_section('cancelling a free order');
FreeMails::take();
$fired = [];
$was   = (int) $stock($guide);
pin('it goes the way of a refund, once', [true, false], [Billing::refund(OrderStore::find($id)), Billing::refund(OrderStore::find($id))]);
pin('stock back, hook once', [(string) ($was + 1), ['billing_order_refunded']], [$stock($guide), array_column($fired, 0)]);
$sent = FreeMails::take();
check('the buyer is told it was cancelled, not that money comes back', count($sent) === 1 && str_contains($sent[0]['subject'], 'was cancelled') && !str_contains($sent[0]['body'], 'refunded'));
pin('and no document is made', [], DocumentStore::forOrder($id));
$shown = OrderStore::find($id);
pin('it is stored refunded and shown cancelled', ['refunded', 'cancelled'], [$shown->getStatus(), $shown->shownStatus()]);
$list = (static function (array $orders): string {
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/billing/parts/order-list.php';

    return (string) ob_get_clean();
})([$shown]);
check('the buyer\'s list says Cancelled', str_contains($list, 'Cancelled') && !str_contains($list, 'Refunded'));
pin('part of it cannot be refunded', CallbackResult::OUTCOME_IGNORED, Billing::refundPart($full, 1, [], '', false, false)->getOutcome());

harness_section('the receipt');
$page = static function (int $orderId): string {
    ob_start();
    Receipts::render(OrderStore::find($orderId), 'https://example.test/', 'Back');

    return (string) ob_get_clean();
};
check('says no payment was needed and thanks for the order', str_contains($page($full->getId()), 'No payment needed') && str_contains($page($full->getId()), 'Thank you for your order.') && !str_contains($page($full->getId()), 'Date paid'));
check('and that a cancelled one cost nothing', str_contains($page($id), 'Nothing was charged.'));

harness_section('limits');
$threw = false;
try {
    PaymentGatewayRegistry::getInstance()->register(new FreeTestGateway(Order::NO_PAYMENT));
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check('no plugin can register the id of a free order', $threw);
$bob = seed_user($admin, 'bob', 'bob@example.test');
for ($i = 0; $i < 19; $i++) {
    OrderStore::create($bob, Order::NO_PAYMENT, 0, 'USD', 0, ['_kind' => Order::KIND_GOODS]);
    OrderStore::create($bob, 'card', $m(9), 'USD', 0, ['_kind' => Order::KIND_GOODS]);
}
$admin->query("UPDATE {$p}t_item_variant SET i_stock = 50 WHERE pk_i_id = $guide");
$child   = __DIR__ . '/../../lib/order-pay-child.php';
$dbName  = (string) $admin->query('SELECT DATABASE()')->fetch_row()[0];
[$waiting, $out] = race($admin, "SELECT pk_i_id FROM {$p}t_user WHERE pk_i_id = $bob FOR UPDATE", $dbName, [[$child, [$guide, 'place', $bob, '']], [$child, [$guide, 'place', $bob, '']]], "%{$p}t_user%FOR UPDATE%");
pin('19 free orders and 19 others leave room for one more free one; of two sent at once, one is placed', [2, 1, 1, '49'], [$waiting, substr_count(implode('', $out), "placed\n"), substr_count(implode('', $out), 'threw'), $stock($guide)]);
pin('the next is refused and takes no stock', [['/lines too_many_free'], '49'], [$refused(static fn () => $place($bob, [$guide])), $stock($guide)]);
check('an order with a price is not', $place($bob, [$mug], 'card')['order']->isPending());
$shift = static fn (int $hours) => $admin->query("UPDATE {$p}t_billing_order SET dt_date = DATE_SUB(dt_date, INTERVAL $hours HOUR) WHERE fk_i_user_id = $bob");
$shift(23);
pin('23 hours later it is still refused', ['/lines too_many_free'], $refused(static fn () => $place($bob, [$guide])));
$shift(2);
pin('25 hours later it goes through', ['not refused'], $refused(static fn () => $place($bob, [$guide])));

harness_section('credits orders');
$credits = OrderStore::create($ann, 'card', 0, 'USD', 5);
pin('a credits order is never free by itself: it waits and mints when paid', ['pending', 0, true, 5], [$credits->getStatus(), Wallet::balance($ann), Billing::markPaid($credits, 'ext-1'), Wallet::balance($ann)]);

harness_section('the API');
$scopes = new Scopes();
$keys   = new ApiKeys(new \mindstellar\model\ApiCredential(), $scopes, new \mindstellar\utility\SystemClock());
$annKey = $keys->create('key', 'ann', ['orders:write'], KeyOwner::user($ann))->token();
$call   = api_admin_caller();
$guest  = ['Origin' => 'http://localhost', 'X-Shopclass-Token' => (new \mindstellar\apikey\PageTokens())->issueGuest()->token()];
$r      = $call('GET', 'cart/quote', null, null, $guest, ['lines' => $guide . ':1']);
pin('the quote says no payment is needed, and still lists the methods', [200, false, ['card'], []], [$r->status(), $r->body()['data']['needs_payment'], array_column($r->body()['data']['gateways'], 'id'), api_admin_schema_errors('QuoteDocument', $r)]);
pin('and that one is needed above 0', true, $call('GET', 'cart/quote', null, null, $guest, ['lines' => $guide . ':1,' . $mug . ':1'])->body()['data']['needs_payment']);
pin('a coupon that takes everything off counts', false, $call('GET', 'cart/quote', null, null, $guest, ['lines' => $mug . ':1', 'coupon' => 'ALL'])->body()['data']['needs_payment']);
$body   = ['lines' => [['variant' => $guide, 'qty' => 1]], 'address' => $address, 'shipping_method' => 'standard'];
$before = [$orders(), (int) $stock($guide)];
$r      = $call('POST', 'account/orders', $body, $annKey, ['Idempotency-Key' => 'free-1']);
$o      = $r->body()['data'] ?? [];
pin('a free order needs no gateway and comes back paid', [201, 'paid', ['id' => 'none', 'name' => 'No payment needed'], '0.00', false, false, 'redirect', []], [$r->status(), $o['status'] ?? null, $o['gateway'] ?? null, $o['total']['amount'] ?? null, $o['can_pay'] ?? null, $o['can_cancel'] ?? null, $r->body()['next']['kind'] ?? null, api_admin_schema_errors('OrderPlaced', $r)]);
$again = $call('POST', 'account/orders', $body, $annKey, ['Idempotency-Key' => 'free-1']);
pin('a second click with the same key is the same order', [$o['id'] ?? null, $before[0] + 1, $before[1] - 1], [$again->body()['data']['id'] ?? null, $orders(), (int) $stock($guide)]);
$r = $call('POST', 'account/orders', ['gateway' => 'card'] + $body, $annKey);
pin('a gateway sent is ignored', [201, 'none'], [$r->status(), $r->body()['data']['gateway']['id'] ?? null]);
$r = $call('POST', 'account/orders', ['lines' => [['variant' => $mug, 'qty' => 1]]] + $body, $annKey);
pin('a total above 0 without one is refused as before', [422, '/gateway', 'required'], [$r->status(), $r->body()['errors'][0]['pointer'] ?? null, $r->body()['errors'][0]['code'] ?? null]);

exit(harness_result());
