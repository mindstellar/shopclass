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
 * The pay step of a listing held at the end of posting: another seller is sent away, the page
 * shows the right step (credits, packages that cover the shortfall, waiting, paid but not
 * published, published), paying with credits publishes once, an order takes its amount from
 * the package, request data is never printed and the CSRF check comes before any write.
 * Usage: php tests/unit/billing/billing-publish-page.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PackageStore;
use mindstellar\billing\PaymentGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Wallet;
use mindstellar\database\Db;

$admin = api_admin_boot('osc_billing_publish_page');
test_record_mail();
scratchdb_pin_site_mode($admin, 'classifieds');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'dateFormat' => 'F j, Y', 'currency' => 'USD', 'billing_currency' => 'USD') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
foreach (array(Billing::PREF_ENABLED, 'billing_slot_enabled') as $k) {
    osc_set_preference($k, '1', $k === Billing::PREF_ENABLED ? Billing::PREF_GROUP : 'osclass', 'BOOLEAN');
}
osc_set_preference('billing_free_live_listings', '1', 'osclass', 'INTEGER');
osc_set_preference('billing_slot_credits', '3', 'osclass', 'INTEGER');
osc_set_preference('billing_slot_quantity', '1', 'osclass', 'INTEGER');
osc_set_preference('moderate_items', '-1', 'osclass', 'INTEGER');
scratchdb_forget_cache();
osc_reset_preferences();
osc_register_billing_slot();

/** The real controller, with the page drawn from core's partial instead of the theme. */
final class PayPageBilling extends CWebBilling
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
        require ABS_PATH . 'oc-includes/osclass/gui/billing/publish-content.php';
    }
}

/** A gateway that sends the buyer away, or shows its instructions in the page. */
final class PayPageGateway implements PaymentGateway
{
    public function __construct(private string $id, private bool $inPage = false, private bool $wire = false)
    {
    }

    public function instructions(Order $order): ?string
    {
        return $this->wire && $order->isPending() ? "Pay into account 42\nReference: " . osc_billing_order_number($order->getId()) : null;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return 'Gateway ' . $this->id;
    }

    public function getSupportedCurrencies(): array
    {
        return array('USD');
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        return $this->inPage
            ? CheckoutIntent::html('<p class="bank">Pay into account 42</p>')
            : CheckoutIntent::redirect('https://pay.test/' . $order->getId());
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored();
    }
}
PaymentGatewayRegistry::getInstance()->register(new PayPageGateway('ppgw'));
PaymentGatewayRegistry::getInstance()->register(new PayPageGateway('ppbank', true));
PaymentGatewayRegistry::getInstance()->register(new PayPageGateway('ppwire', true, true));
$five = PackageStore::create(array('s_name' => 'Five pack', 'i_amount' => 2_000_000, 's_currency' => 'USD', 'i_credits' => 5));
$two  = PackageStore::create(array('s_name' => 'Two pack', 'i_amount' => 900_000, 's_currency' => 'USD', 'i_credits' => 2));

$seq    = 0;
$seller = static function (int $credits, string $title = '') use ($admin, $cat, &$seq, $p): array {
    $seq++;
    $uid  = seed_user($admin, 'payer' . $seq, 'payer' . $seq . '@example.test');
    seed_item($admin, $cat, $uid, 'Live ' . $seq);
    $held = seed_item($admin, $cat, $uid, $title !== '' ? $title : 'Held ' . $seq);
    $admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL, dt_expiration = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE pk_i_id = {$held}");
    if ($credits > 0) {
        Wallet::credit($uid, $credits, Wallet::REASON_GRANT);
    }

    return array($uid, $held);
};

/** One request to the pay step as $userId: GET, or POST with a good CSRF token unless $token is false. */
function pay(int $userId, $itemId, ?array $post = null, bool $token = true): array
{
    test_sign_in_user(User::getInstance()->findByPrimaryKey($userId));
    foreach (array('state', 'item', 'order', 'checkoutHtml', 'packages', 'gateways') as $key) {
        View::getInstance()->_exportVariableToView($key, null);
    }
    $_GET  = array('page' => 'billing', 'action' => 'publish', 'itemId' => (string) $itemId);
    $_POST = $post === null ? array() : $post + ($token ? test_csrf_fields() : array());
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    Params::init();
    $GLOBALS['view'] = null;

    return test_request(static fn () => (new PayPageBilling())->doModel(), 'pubMessages');
}

$row    = static fn (int $id): array => $admin->query("SELECT b_enabled, b_active, dt_first_pub_date FROM {$p}t_item WHERE pk_i_id = {$id}")->fetch_assoc();
$orders = static fn (int $uid): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order WHERE fk_i_user_id = {$uid}")->fetch_row()[0];

harness_section('who may open it');

[$uid, $held] = $seller(5);
[$other]      = $seller(5);
$r = pay($other, $held);
pin('another seller goes to their listings', 'http://localhost/index.php?page=user&action=items', $r['redirect']);
check('with a flash saying why', str_contains(implode(' | ', $r['messages']), 'does not belong to you'));
$r = pay($other, $held, array('do' => 'credits'));
pin('and cannot pay for it either', array('http://localhost/index.php?page=user&action=items', null, 5), array($r['redirect'], $row($held)['dt_first_pub_date'], Wallet::balance($uid)));

harness_section('enough credits');

$r = pay($uid, $held);
pin('the page is the pay step', array('', 'user-billing-publish.php'), array($r['redirect'], $GLOBALS['view']));
check('it offers the credits', str_contains($r['html'], 'Use 3 credits and publish') && str_contains($r['html'], 'value="credits"'));
check('the price is the headline, then the balance', str_contains($r['html'], '<p class="oe-figure oe-bill-amount-figure">3 credits</p>') && str_contains($r['html'], 'You have 5 credits.'));
check('no package picker', !str_contains($r['html'], 'name="packageId"'));
check('pay later and delete', str_contains($r['html'], 'Pay later') && str_contains($r['html'], 'value="item_delete"') && str_contains($r['html'], 'data-osc-confirm'));
check('delete sits below pay later, as a quiet link', strpos($r['html'], 'Pay later') < strpos($r['html'], 'item_delete') && str_contains($r['html'], 'class="oe-link-btn oe-danger-link oe-bill-delete"'));

$r = pay($uid, $held, array('do' => 'credits'));
pin('paying publishes and goes to the listing', array('http://localhost/index.php?page=item&id=' . $held, '1', '1'), array($r['redirect'], $row($held)['b_enabled'], $row($held)['b_active']));
pin('three credits spent', 2, Wallet::balance($uid));
check('with the published flash', str_contains(implode(' | ', $r['messages']), 'ok:Your listing has been published'));
$r = pay($uid, $held, array('do' => 'credits'));
pin('again: already published, nothing spent', array('http://localhost/index.php?page=item&id=' . $held, 2), array($r['redirect'], Wallet::balance($uid)));
check('with a flash saying so', str_contains(implode(' | ', $r['messages']), 'already published'));
$r = pay($uid, $held);
check('the page says it is published, with a link', str_contains($r['html'], 'Your listing is published.') && str_contains($r['html'], 'href="http://localhost/index.php?page=item&amp;id=' . $held . '"'));
check('and offers nothing to pay or delete', !str_contains($r['html'], 'value="credits"') && !str_contains($r['html'], 'item_delete'));

harness_section('short of credits');

[$uid, $held] = $seller(0, 'Red <i>car</i>');
$r = pay($uid, $held);
check('the covering package is offered', str_contains($r['html'], 'Five pack') && str_contains($r['html'], 'value="' . $five . '"'));
check('the one that does not cover it is not', !str_contains($r['html'], 'Two pack'));
check('its price as orders show it', str_contains($r['html'], osc_esc_html(\mindstellar\currency\CurrencyService::make()->money(2_000_000, 'USD'))) && !str_contains($r['html'], '20.00 USD'));
check('with the gateways and the order button', str_contains($r['html'], 'value="ppgw"') && str_contains($r['html'], 'value="order"') && str_contains($r['html'], 'Continue to payment'));
check('no credits button', !str_contains($r['html'], 'value="credits"'));
check('the price in money, from the cheapest covering package', str_contains($r['html'], 'Credit packages that cover it start at ' . osc_esc_html(\mindstellar\currency\CurrencyService::make()->money(2_000_000, 'USD')) . '.'));
$deadline = (string) $admin->query("SELECT dt_expiration FROM {$p}t_item WHERE pk_i_id = {$held}")->fetch_row()[0];
check('the page says when an unpaid listing is deleted, in a callout', str_contains($r['html'], 'class="oe-callout oe-bill-deadline"') && str_contains($r['html'], 'If it is not paid for by ' . date('F j, Y', strtotime($deadline)) . ', this listing will be deleted.'));
check('the title is escaped', str_contains($r['html'], 'Red &lt;i&gt;car&lt;/i&gt;') && !str_contains($r['html'], '<i>car'));

$before = $orders($uid);
$r      = pay($uid, $held, array('do' => 'order', 'packageId' => $two, 'gateway' => 'ppgw'));
pin('a package too small: back to the pay step, no order', array(osc_billing_publish_url($held), $before), array($r['redirect'], $orders($uid)));
check('with the reason', str_contains(implode(' | ', $r['messages']), 'does not cover'));
$r = pay($uid, $held, array('do' => 'credits'));
pin('credits it does not have: back, still held', array(osc_billing_publish_url($held), null), array($r['redirect'], $row($held)['dt_first_pub_date']));
check('with the reason', str_contains(implode(' | ', $r['messages']), 'not have enough credits'));

$r     = pay($uid, $held, array('do' => 'order', 'packageId' => $five, 'gateway' => 'ppgw', 'amount' => 1, 'credits' => 99));
$order = OrderStore::listingOrder($held);
pin('the order goes to the gateway', 'https://pay.test/' . ($order?->getId() ?? 0), $r['redirect']);
pin('a listing order with the package amount', array(true, $held, 2_000_000, 5), array($order?->isListing(), $order?->listingId(), $order?->getAmount(), $order?->getCredits()));

$r = pay($uid, $held);
check('back from the gateway it waits for the payment', str_contains($r['html'], 'Waiting for the payment to be confirmed.') && str_contains($r['html'], 'Refresh'));
check('and offers to pay another way, folded away', str_contains($r['html'], '<summary>Pay another way</summary>') && str_contains($r['html'], 'Continue to payment'));

Billing::markPaid(OrderStore::find($order->getId()));
$r = pay($uid, $held);
check('once paid the listing is published', str_contains($r['html'], 'Your listing is published.'));
pin('and live', '1', $row($held)['b_enabled']);

harness_section('instructions in the page');

[$uid, $held] = $seller(0);
$r = pay($uid, $held, array('do' => 'order', 'packageId' => $five, 'gateway' => 'ppbank'));
pin('no redirect', '', $r['redirect']);
check('the gateway instructions are shown', str_contains($r['html'], '<p class="bank">Pay into account 42</p>') && str_contains($r['html'], 'Order #'));
check('beside the waiting step', str_contains($r['html'], 'Waiting for the payment to be confirmed.'));
$r = pay($uid, $held);
check('a plain visit shows no instructions', !str_contains($r['html'], 'Pay into account 42'));

harness_section('a bank transfer: post, redirect, get');

[$uid, $held] = $seller(0);
$r     = pay($uid, $held, array('do' => 'order', 'packageId' => $five, 'gateway' => 'ppwire'));
$order = OrderStore::listingOrder($held);
pin('the order is placed and the seller sent back to the pay step', array(true, osc_billing_publish_url($held)), array($order !== null && $order->isPending(), $r['redirect']));
$r = pay($uid, $held);
check('the pay step shows how to pay the open order, with its reference', str_contains($r['html'], 'Pay into account 42') && str_contains($r['html'], osc_billing_order_number($order->getId())));
check('and the amount to pay as the headline, as orders show it', str_contains($r['html'], '<p class="oe-figure oe-bill-amount-figure">' . osc_esc_html(\mindstellar\currency\CurrencyService::make()->money(2_000_000, 'USD')) . '</p>') && !str_contains($r['html'], '20.00 USD'));
check('the reference can be copied', str_contains($r['html'], '<code class="oe-copy-value">' . osc_esc_html(osc_billing_order_number($order->getId())) . '</code>') && str_contains($r['html'], 'data-osc-copy="' . osc_esc_html(osc_billing_order_number($order->getId())) . '"'));
check('another way to pay is folded away', str_contains($r['html'], '<summary>Pay another way</summary>') && !str_contains($r['html'], 'Pay again'));
$count = $orders($uid);
$r     = pay($uid, $held, array('do' => 'order', 'packageId' => $five, 'gateway' => 'ppwire'));
pin('the same choice again reuses the open order', array($count, $order->getId(), osc_billing_publish_url($held)), array($orders($uid), OrderStore::listingOrder($held)?->getId(), $r['redirect']));

harness_section('an open order while the category is off');

$admin->query("UPDATE {$p}t_category SET b_enabled = 0 WHERE pk_i_id = {$cat}");
$r = pay($uid, $held);
check('the payment is still awaited, with how to pay it', str_contains($r['html'], 'Waiting for the payment to be confirmed.') && str_contains($r['html'], 'Pay into account 42'));
check('the page says why nothing else can be paid now', str_contains($r['html'], 'its category is switched off. It is kept'));
check('with no deadline and no other way to pay', !str_contains($r['html'], 'oe-bill-deadline') && !str_contains($r['html'], 'Pay another way') && !str_contains($r['html'], 'value="order"'));
$admin->query("UPDATE {$p}t_category SET b_enabled = 1 WHERE pk_i_id = {$cat}");

harness_section('paid, not published');

[$uid, $held] = $seller(0);
$order = mindstellar\billing\ListingCheckout::startOrder($held, $uid, $five, 'ppgw')['order'];
Db::execute("UPDATE {$p}t_billing_order SET s_status = 'paid' WHERE pk_i_id = ?", array($order->getId()));
OrderStore::notePublishFailed($order->getId(), 'insufficient_credits');
Wallet::credit($uid, 5, Wallet::REASON_GRANT);
$r = pay($uid, $held);
check('the page says the payment arrived, and why it is not live', str_contains($r['html'], 'Your payment arrived, but the listing is not published yet: the price went up before the payment arrived.'));
check('and offers the credits that fix it', str_contains($r['html'], 'Use 3 credits and publish'));

[$uid, $held] = $seller(0);
$order = mindstellar\billing\ListingCheckout::startOrder($held, $uid, $five, 'ppgw')['order'];
Db::execute("UPDATE {$p}t_billing_order SET s_status = 'paid' WHERE pk_i_id = ?", array($order->getId()));
OrderStore::notePublishFailed($order->getId(), 'refused');
Wallet::credit($uid, 5, Wallet::REASON_GRANT);
$r = pay($uid, $held);
check('a refusal says so and points to the site owner', str_contains($r['html'], 'this site does not allow it to be published.') && str_contains($r['html'], 'Contact the site owner.'));
check('with no retry button that would only be refused again', !str_contains($r['html'], 'value="credits"'));
OrderStore::notePublishFailed($order->getId(), 'spam');
pin('spam reads the same: the seller is not told', $r['html'], pay($uid, $held)['html']);

harness_section('a publish that throws');

[$uid, $held] = $seller(5);
$boom = static function (): void {
    throw new RuntimeException('disk full');
};
osc_add_hook('posted_item', $boom);
$r = pay($uid, $held, array('do' => 'credits'));
osc_remove_hook('posted_item', $boom);
pin('the seller is sent back to the pay step, still held, nothing spent', array(osc_billing_publish_url($held), null, 5), array($r['redirect'], $row($held)['dt_first_pub_date'], Wallet::balance($uid)));
check('with an error flash, not a crash', str_contains(implode(' | ', $r['messages']), 'error:This listing could not be published. Try again later.'));

harness_section('where a credits publish lands');

osc_set_preference('moderate_items', '0', 'osclass', 'INTEGER');
osc_set_preference('logged_user_item_validation', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
[$uid, $held] = $seller(5);
$r = pay($uid, $held, array('do' => 'credits'));
pin('waiting for the e-mail check: to My listings', array('http://localhost/index.php?page=user&action=items', '1', '0'), array($r['redirect'], $row($held)['b_enabled'], $row($held)['b_active']));
check('with the validation flash', str_contains(implode(' | ', $r['messages']), 'ok:Check your inbox to validate your listing'));
$r = pay($uid, $held);
check('the pay step says so too, with no listing link', str_contains($r['html'], 'Check your inbox to validate your listing') && !str_contains($r['html'], 'View your listing') && !str_contains($r['html'], 'Your listing is published.'));
osc_set_preference('moderate_items', '-1', 'osclass', 'INTEGER');
osc_reset_preferences();

[$uid, $held] = $seller(5);
$block = static function ($item) use ($held): void {
    Db::execute('UPDATE ' . DB_TABLE_PREFIX . 't_item SET b_enabled = 0 WHERE pk_i_id = ?', array($held));
};
osc_add_hook('posted_item', $block);
$r = pay($uid, $held, array('do' => 'credits'));
osc_remove_hook('posted_item', $block);
pin('held for an admin: to My listings', array('http://localhost/index.php?page=user&action=items', '0'), array($r['redirect'], $row($held)['b_enabled']));
check('with the approval flash', str_contains(implode(' | ', $r['messages']), 'ok:Your listing will be published after an admin approves it.'));
$r = pay($uid, $held);
check('the pay step says it waits for an admin', str_contains($r['html'], 'after an admin approves it') && !str_contains($r['html'], 'not waiting for payment'));

osc_set_preference('moderate_admin_post', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();
[$uid, $held] = $seller(5);
$r = pay($uid, $held);
check('with admin review on, the credits button says it sends for review', str_contains($r['html'], 'Use 3 credits and send for review') && !str_contains($r['html'], 'Use 3 credits and publish'));
osc_set_preference('moderate_admin_post', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();

harness_section('billing switched off');

[$uid, $held] = $seller(0);
osc_set_preference(Billing::PREF_ENABLED, '0', Billing::PREF_GROUP, 'BOOLEAN');
osc_reset_preferences();
$r = pay($uid, $held);
pin('the pay step still opens', array('', 'user-billing-publish.php'), array($r['redirect'], $GLOBALS['view']));
check('and offers to publish for free', str_contains($r['html'], 'This listing is free to publish now.') && str_contains($r['html'], 'Publish for free'));
$r = pay($uid, $held, array('do' => 'credits'));
pin('which publishes it with nothing spent', array('http://localhost/index.php?page=item&id=' . $held, '1', 0), array($r['redirect'], $row($held)['b_enabled'], Wallet::balance($uid)));
$_GET = array('page' => 'billing', 'action' => 'buy');
Params::init();
pin('the other billing pages still send the visitor home', osc_base_url(), test_request(static fn () => new PayPageBilling(), 'pubMessages')['redirect']);
osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
osc_reset_preferences();

harness_section('request data');

[$uid, $held] = $seller(5);
$r = pay($uid, $held . '<b>');
check('the page renders for the id', str_contains($r['html'], 'value="' . $held . '"'));
check('the raw id is never printed', !str_contains($r['html'], '<b>') && !str_contains($r['html'], '&lt;b&gt;'));
$r = pay($uid, $held, array('do' => 'nope'));
pin('an unknown step goes back to the pay step', array(osc_billing_publish_url($held), null), array($r['redirect'], $row($held)['dt_first_pub_date']));

harness_section('CSRF before any write');

$r = pay($uid, $held, array('do' => 'credits'), false);
pin('a post without a token is refused and pays nothing', array(array('error:Probable invalid request.'), null, 5), array($r['messages'], $row($held)['dt_first_pub_date'], Wallet::balance($uid)));

harness_section('account menu on the pay step');
$_SERVER['REQUEST_URI'] = '/index.php?page=billing&action=publish&itemId=' . $held;
$_GET = array('page' => 'billing', 'action' => 'publish', 'itemId' => (string) $held);
Params::init();
Rewrite::getInstance()->init();
$menu = osc_account_nav_items(array(
    array('name' => 'Your listings', 'url' => '#', 'class' => 'opt_items'),
    array('name' => 'Credits', 'url' => '#', 'class' => 'opt_billing_wallet'),
));
pin('the pay step marks Your listings, not Credits', array('opt_items'), array_column(array_filter($menu, static fn ($e) => $e['current']), 'class'));

$_SERVER['REQUEST_METHOD'] = 'GET';
exit(harness_result());
