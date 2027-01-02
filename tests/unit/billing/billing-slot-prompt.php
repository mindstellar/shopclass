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
 * Pins the "Post another listing" box and the tabs on the credits pages, drawn for a seller with
 * so many live listings and credits.
 *
 * Usage:  php tests/unit/billing/billing-slot-prompt.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\billing\Billing;
use mindstellar\billing\PackageStore;
use mindstellar\billing\Wallet;

$admin = api_admin_boot('osc_billing_slot_prompt');
scratchdb_pin_site_mode($admin, 'classifieds');
seed_locale($admin);
seed_currency($admin);
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_slot_enabled' => '1', 'billing_slot_credits' => '5', 'billing_offline_enabled' => '1', 'billing_offline_instructions' => 'Account 42') as $k => $v) {
    osc_set_preference($k, $v);
}
osc_register_billing_slot();
$pack    = array('s_name' => 'Five pack', 'i_amount' => 2_000_000, 's_currency' => 'USD', 'i_credits' => 5);
$package = PackageStore::create($pack);

// A new seller each time: limit 0 is no limit, used is live listings, qty is slots per purchase.
$sellers = 0;
$render  = static function (string $file, array $state, array $vars = array()) use ($admin, $cat, $pack, $package, &$sellers): string {
    $state += array('limit' => 3, 'used' => 3, 'credits' => 0, 'qty' => 1, 'canBuy' => true, 'in' => true, 'on' => true, 'pay' => false);
    osc_set_preference(Billing::PREF_ENABLED, $state['on'] ? '1' : '0', Billing::PREF_GROUP, 'BOOLEAN');
    osc_set_preference('billing_free_live_listings', (string) $state['limit']);
    osc_set_preference('billing_slot_quantity', (string) $state['qty']);
    osc_set_preference('billing_pay_at_post', $state['pay'] ? '1' : '0');
    PackageStore::update($package, $pack + array('b_enabled' => $state['canBuy'] ? 1 : 0));
    $name = 'seller' . ++$sellers;
    $user = seed_user($admin, $name, $name . '@example.test');
    for ($i = 0; $i < $state['used']; $i++) {
        seed_item($admin, $cat, $user, 'Car ' . $i);
    }
    if ($state['credits'] > 0) {
        Wallet::credit($user, $state['credits'], Wallet::REASON_GRANT);
    }
    test_sign_in_user(null);
    if ($state['in']) {
        test_sign_in_user(User::getInstance()->findByPrimaryKey($user));
    }

    extract($vars);
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/billing/' . $file;

    return (string) ob_get_clean();
};

harness_section('slot box');

check('hidden while the seller can post', $render('slot-prompt.php', array('used' => 2)) === '');
$box = $render('slot-prompt.php', array('credits' => 10));
check('at the limit with credits: buy and post', strpos($box, 'Use 5 credits and post') !== false && strpos($box, 'name="next" value="post"') !== false);
check('at the limit, no over-limit line', strpos($box, 'over your listing limit') === false);
$box = $render('slot-prompt.php', array());
check('at the limit without credits: buy credits', strpos($box, 'href="http://localhost/index.php?page=billing&amp;action=buy"') !== false);
check('without credits and nothing to buy: hidden', $render('slot-prompt.php', array('canBuy' => false)) === '');
check('one credit is singular', strpos($render('slot-prompt.php', array('credits' => 1)), 'You have 1 credit.') !== false);
check('exactly enough credits: buy and post', strpos($render('slot-prompt.php', array('credits' => 5)), 'Use 5 credits and post') !== false);
check('hidden when logged out', $render('slot-prompt.php', array('in' => false)) === '');
check('hidden with billing off', $render('slot-prompt.php', array('on' => false)) === '');
check('hidden with no limit', $render('slot-prompt.php', array('limit' => 0)) === '');

$box = $render('slot-prompt.php', array('used' => 5, 'credits' => 10));
check('2 over the limit: the box shows', strpos($box, 'oe-slot-prompt') !== false);
check('2 over the limit: needs 3 purchases', strpos($box, 'Buy this 3 times') !== false);
check('2 over the limit: one purchase does not go to the post form', strpos($box, 'Use 5 credits<') !== false && strpos($box, 'name="next"') === false);
$box = $render('slot-prompt.php', array('used' => 5, 'credits' => 10, 'qty' => 2));
check('2-slot purchases round up: 2 over the limit needs 2', strpos($box, 'Buy this 2 times') !== false);
$box = $render('slot-prompt.php', array('used' => 5, 'credits' => 10, 'qty' => 3));
check('a 3-slot purchase covers 2 over the limit', strpos($box, 'over your listing limit') === false && strpos($box, 'name="next" value="post"') !== false);

harness_section('slot box with pay at the end of posting');

$box = $render('slot-prompt.php', array('used' => 4, 'credits' => 0, 'pay' => true));
check('the price is the next listing price, not one slot', strpos($box, 'Your next listing costs 10 credits') !== false && strpos($box, '5 credits') === false);
check('no advice to buy slots several times', strpos($box, 'Buy this') === false);
check('it sends the seller to the post form', strpos($box, 'href="http://localhost/index.php?page=item&amp;action=item_add"') !== false && strpos($box, 'listing.slot') === false);

harness_section('slot box inside the My listings notice');

$box = $render('slot-prompt.php', array('used' => 4, 'credits' => 0, 'pay' => true), array('slotInline' => true));
check('it gives the price as a line', strpos($box, 'Your next listing costs 10 credits') !== false);
check('with no card and no second Post a listing button', strpos($box, 'oe-panel') === false && strpos($box, 'http://localhost/index.php?page=item&amp;action=item_add') === false);
$box = $render('slot-prompt.php', array('credits' => 10), array('slotInline' => true));
check('buying a slot keeps its button, without the card', strpos($box, 'Use 5 credits and post') !== false && strpos($box, 'oe-panel') === false);

harness_section('credits tabs');

$tabs = $render('tabs.php', array(), array('billingTab' => 'orders'));
check('three tabs', substr_count($tabs, '<a ') === 3);
check('the current tab is marked', strpos($tabs, 'href="http://localhost/index.php?page=billing&amp;action=orders" aria-current="page"') !== false);
check('only one tab is current', substr_count($tabs, 'aria-current') === 1);
$tabs = $render('tabs.php', array('canBuy' => false), array('billingTab' => 'wallet'));
check('no Buy tab when nothing can be bought', strpos($tabs, 'http://localhost/index.php?page=billing&amp;action=buy') === false && substr_count($tabs, '<a ') === 2);
foreach (array('wallet', 'buy', 'orders') as $page) {
    $drawn = $render($page . '-content.php', array());
    check("the {$page} page shows the tabs, with its own tab current", substr_count($drawn, 'aria-current') === 1
        && strpos($drawn, ($page === 'wallet' ? 'page=billing' : 'action=' . $page) . '" aria-current="page"') !== false);
}

harness_section('My listings');

$page = $render('../account/user-items-content.php', array('credits' => 10));
check('My listings shows the slot box in the limit notice, once', substr_count($page, 'oe-limit-notice') === 1 && strpos($page, 'Use 5 credits and post') !== false && strpos($page, 'oe-panel') === false, substr($page, 0, 300));
$page = $render('../account/user-items-content.php', array('canBuy' => false));
check('...and the limit message instead when there is no box', substr_count($page, 'oe-limit-notice') === 1 && strpos($page, 'Use 5 credits') === false && strpos($page, 'You are using 3 of your 3 listings.') !== false, substr($page, 0, 300));

exit(harness_result());
