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
 * An admin blocks a listing that waits for payment: it cannot be paid for, published, reminded or deleted, a late
 * payment stays in the wallet, and Unblock publishes a paid one or makes it wait for payment again.
 *
 * Usage:  php tests/models/billing/listing-blocked-unpaid.php      (standalone, own scratch database)
 *         php tests/run-models.php listing-blocked-unpaid  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_listing_blocked_unpaid');
require_once __DIR__ . '/../../lib/listing-order-gateway.php';

use mindstellar\auth\Actor;
use mindstellar\billing\Billing;
use mindstellar\billing\EntitlementStore;
use mindstellar\billing\ListingCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PackageStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Wallet;
use mindstellar\category\CategoryService;
use mindstellar\exception\ConflictException;
use mindstellar\exception\ForbiddenException;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStore;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingModeration;

scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
foreach ([Billing::PREF_ENABLED => 'BOOLEAN', 'billing_slot_enabled' => 'BOOLEAN'] as $k => $t) {
    osc_set_preference($k, '1', $k === Billing::PREF_ENABLED ? Billing::PREF_GROUP : 'osclass', $t);
}
$prefer = static function (array $values): void {
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v, 'osclass', 'INTEGER');
    }
    osc_reset_preferences();
    osc_register_billing_slot();
};
$prefer(['billing_free_live_listings' => '1', 'billing_slot_credits' => '3', 'billing_slot_quantity' => '1', 'moderate_items' => '-1']);
PaymentGatewayRegistry::getInstance()->register(new ListingOrderGateway('lcgw'));
$pkg = (int) PackageStore::create(['s_name' => 'Five', 'i_credits' => 5, 'i_amount' => 5000000, 's_currency' => 'USD', 'b_enabled' => 1]);

$one = static fn (string $sql) => $admin->query($sql)->fetch_row()[0] ?? null;
$seq = 0;
/** A seller at the limit, with a listing that waits for payment as posting leaves it. */
$seller = static function (int $credits = 0) use ($admin, $cat, $p, &$seq): array {
    $uid = seed_user($admin, 'payer' . ++$seq, 'payer' . $seq . '@example.test');
    seed_item($admin, $cat, $uid, 'Live');
    $id = seed_item($admin, $cat, $uid, 'Held');
    $admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL, dt_pub_date = '2026-01-01 00:00:00',
        dt_expiration = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE pk_i_id = $id");
    ListingHoldJobs::queue($id, 2);
    if ($credits > 0) {
        Wallet::credit($uid, $credits, Wallet::REASON_GRANT);
    }

    return [$uid, $id];
};
$do   = static fn (string $action, int $id): bool => ListingModeration::make()->apply($action, $id, 1, '');
$tab  = static function (int $id) use ($admin, $p): array {
    $on = [];
    foreach (\mindstellar\listing\ListingQuery::ADMIN_TABS as $name) {
        if ($admin->query("SELECT 1 FROM {$p}t_item i WHERE i.pk_i_id = $id AND " . \mindstellar\listing\ListingQuery::adminTabSql($name, 'i'))->num_rows) {
            $on[] = $name;
        }
    }

    return $on;
};
$jobs = static fn (int $id): int => (int) $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type LIKE 'listing.unpaid_%' AND s_unique = '$id'");
$note = static fn (Order $order): ?string => OrderStore::find($order->getId())->meta(OrderStore::PUBLISH_FAILED)['reason'] ?? null;
$bell = static fn (Order $order): bool => (new KeyValue())->get('admin_notice', 'n:order_publish:' . $order->getId()) !== null;
$why  = static function (callable $call): string {
    try {
        $call();
    } catch (ForbiddenException $e) {
        return $e->reason() . ': ' . $e->getMessage();
    }

    return 'done';
};
$refused = 'listing_blocked: ' . _m('This listing is blocked. You cannot pay for it.');

harness_section('Block');
[$uid, $id] = $seller(9);
pin('it waits for payment, with its two jobs', [['unpaid'], 2], [$tab($id), $jobs($id)]);
pin('Block moves it to Blocked and drops the jobs', [true, ['blocked'], 0], [$do('disable', $id), $tab($id), $jobs($id)]);
pin('a second Block changes nothing', [false, ['blocked']], [$do('disable', $id), $tab($id)]);
$row = ListingStore::find($id, ['*']);
pin('its seller cannot edit it', ListingPolicy::BLOCKED, ListingPolicy::mayEdit($id, Actor::user($uid), $row));
pin('it does not count as one of the seller\'s listings', 1, EntitlementStore::liveListings($uid));
pin('it has no expiry to warn about or to clean up by', '9999-12-31 23:59:59', $row['dt_expiration']);

harness_section('It cannot be paid for or go live');
pin('not with credits', [$refused, 9], [$why(static fn () => ListingCheckout::publish($id, Actor::user($uid))), Wallet::balance($uid)]);
[$poor, $theirs] = $seller();
$do('disable', $theirs);
pin('and no order starts', [$refused, 0], [$why(static fn () => ListingCheckout::startOrder($theirs, $poor, $pkg, 'lcgw')), count(OrderStore::pendingForListing($poor, $theirs))]);
$state = ListingCheckout::state($id, $uid);
pin('the pay step says it is blocked', ['closed', true], [$state['step'], $state['blocked']]);
View::getInstance()->_exportVariableToView('item', Item::getInstance()->findByPrimaryKey($id));
test_sign_in_user(User::getInstance()->findByPrimaryKey($uid));
pin('there is no Pay link', '', osc_item_pay_url());
$off = static fn (): string => (string) $one("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id");
$ways = [
    'enable()'                 => static fn () => (new ListingService())->enable($id),
    'publish()'                => static fn () => (new ListingService())->publish($id, Actor::admin(1)),
    'Publish without payment'  => static fn () => ListingCheckout::publishFree($id, Actor::admin(1)),
    'Deactivate'               => static fn () => $do('deactivate', $id),
    'Activate'                 => static fn () => $do('activate', $id),
    'the category coming back' => static fn () => ListingService::enableInCategories([$cat]),
    'a bulk category enable'   => static fn () => Item::getInstance()->enableByCategory(1, [$cat]),
    'the owner\'s account'     => static function () use ($uid): void {
        (new \mindstellar\user\AccountService())->disable($uid, Actor::admin(1));
        (new \mindstellar\user\AccountService())->enable($uid, Actor::admin(1));
    },
];
foreach ($ways as $name => $way) {
    $way();
    pin("$name does not make it live", ['0', ['blocked']], [$off(), $tab($id)]);
}
$admin->query("UPDATE {$p}t_item SET b_active = 0 WHERE pk_i_id = $id");
(new ListingService())->publish($id, Actor::admin(1));
pin('not even when a plugin resets b_active', '0', $off());
$admin->query("UPDATE {$p}t_item SET b_active = 1 WHERE pk_i_id = $id");

CategoryService::make()->setExpiry([$cat], 5, true, false);
pin('new end dates for its category leave it without one', '9999-12-31 23:59:59', $one("SELECT dt_expiration FROM {$p}t_item WHERE pk_i_id = $id"));

$switch = static fn (bool $on) => CategoryService::make()->setEnabled($cat, $on, (array) $admin->query("SELECT * FROM {$p}t_category WHERE pk_i_id = $cat")->fetch_assoc());
[, $freed] = $seller();
$switch(false);
$do('disable', $freed);
$do('enable', $freed);
$switch(true);
pin('blocked, unblocked while the category is off, category on: still not paid for', ['unpaid'], $tab($freed));
Item::getInstance()->enableByCategory(1, [$cat]);
pin('nor does a bulk category enable publish an unpaid one', ['unpaid'], $tab($freed));

harness_section('Unblock, not paid');
pin('it waits for payment again, with both jobs', [true, ['unpaid'], 2], [$do('enable', $id), $tab($id), $jobs($id)]);
$left = (strtotime((string) $one("SELECT dt_expiration FROM {$p}t_item WHERE pk_i_id = $id")) - time()) / 86400;
pin('and a full new hold period', (float) osc_billing_hold_days(), round($left));
pin('then it can be paid for', true, ListingCheckout::publish($id, Actor::user($uid))['published']);

harness_section('Hidden by the keyword filter while it waits for payment');
seed_exec($admin, "INSERT INTO {$p}t_keyword_block (s_keyword, s_scope, b_substring, dt_date) VALUES ('casino', 'all', 0, '2026-01-01 00:00:00')", '', []);
osc_set_preference('keyword_spam_enabled', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();
[$gambler, $casino] = $seller(9);
$admin->query("UPDATE {$p}t_item_description SET s_title = 'Casino night' WHERE fk_i_item_id = $casino");
osc_keyword_spam_enforce(Item::getInstance()->findByPrimaryKey($casino));
pin('it is blocked, with no job left to delete it', [['blocked'], 0], [$tab($casino), $jobs($casino)]);
pin('it cannot be paid for, and no credits go', [$refused, 9], [$why(static fn () => ListingCheckout::publish($casino, Actor::user($gambler))), Wallet::balance($gambler)]);
check('nor published', !(new ListingService())->publish($casino, Actor::admin(1)));
$do('unspam', $casino);
pin('Unblock makes it wait for payment again', [true, ['unpaid'], 2], [$do('enable', $casino), $tab($casino), $jobs($casino)]);
pin('then it can be paid for', true, ListingCheckout::publish($casino, Actor::user($gambler))['published']);

harness_section('Paying while the category is off');
$refusal = static function (callable $call): string {
    try {
        $call();
    } catch (ConflictException $e) {
        return $e->getMessage();
    }

    return 'done';
};
$closed = _m('This listing cannot be published now: its category is switched off. You have not been charged.');
[$rich, $waits]    = $seller(9);
[$payer, $ordered] = $seller();
[$late, $tooLate]  = $seller();
$order = ListingCheckout::startOrder($ordered, $payer, $pkg, 'lcgw')['order'];
$switch(false);
pin('credits are refused, and none are spent', [$closed, 9, ['unpaid'], 2], [$refusal(static fn () => ListingCheckout::publish($waits, Actor::user($rich))), Wallet::balance($rich), $tab($waits), $jobs($waits)]);
pin('no new order starts', [$closed, 0], [$refusal(static fn () => ListingCheckout::startOrder($tooLate, $late, $pkg, 'lcgw')), count(OrderStore::pendingForListing($late, $tooLate))]);
Billing::markPaid($order);
pin('a payment that was on its way is not lost: the listing is paid for and off with its category', [2, ['0', '1'], null], [
    Wallet::balance($payer), $admin->query("SELECT b_enabled, dt_first_pub_date IS NOT NULL FROM {$p}t_item WHERE pk_i_id = $ordered")->fetch_row(), $note($order),
]);
$state = ListingCheckout::state($ordered, $payer);
pin('its pay step says the category is off, not that an admin has to approve', ['moderation', 'category'], [$state['step'], $state['off_with']]);
$state = ListingCheckout::state($waits, $rich);
pin('the pay step of an unpaid one says it cannot be paid now, with no deadline', ['paused', 'category', null], [$state['step'], $state['off_with'], $state['deadline']]);
$daysLeft = static fn (int $id): float => round((strtotime((string) $one("SELECT dt_expiration FROM {$p}t_item WHERE pk_i_id = $id")) - time()) / 86400);
$runDue   = static function (int ...$ids) use ($admin, $p): void {
    $admin->query("UPDATE {$p}t_job_queue SET dt_next_run = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE s_type = '" . ListingHoldJobs::EXPIRE . "' AND s_unique IN (" . implode(',', $ids) . ')');
    \mindstellar\job\JobWorker::resetRegistration();
    \mindstellar\job\JobWorker::run(10);
};
$admin->query("UPDATE {$p}t_item SET dt_expiration = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE pk_i_id IN ($waits, $tooLate)");
$runDue($waits);
pin('its deadline passes while the category is off: it is kept, with a new deadline and its jobs', [['unpaid'], (float) osc_billing_hold_days(), 2], [$tab($waits), $daysLeft($waits), $jobs($waits)]);
$admin->query("UPDATE {$p}t_item SET dt_expiration = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE pk_i_id = $tooLate");
ListingHoldJobs::sweep();
pin('the daily sweep keeps one too', [['unpaid'], (float) osc_billing_hold_days()], [$tab($tooLate), $daysLeft($tooLate)]);
$admin->query("UPDATE {$p}t_item SET dt_expiration = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE pk_i_id = $waits");
$switch(true);
pin('the category comes back: the paid one is live, the others still wait', [['live'], ['unpaid']], [$tab($ordered), $tab($waits)]);
pin('with the full time to pay again', [(float) osc_billing_hold_days(), 2, 'pay'], [$daysLeft($waits), $jobs($waits), ListingCheckout::state($waits, $rich)['step']]);
pin('and credits work again', true, ListingCheckout::publish($waits, Actor::user($rich))['published']);
$admin->query("UPDATE {$p}t_item SET dt_expiration = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE pk_i_id = $tooLate");
$runDue($tooLate);
pin('with the category on, the deadline deletes an unpaid one as before', null, $one("SELECT pk_i_id FROM {$p}t_item WHERE pk_i_id = $tooLate"));

harness_section('An order that waits for its payment while the category is off');
[$buyer, $bought] = $seller();
$open = ListingCheckout::startOrder($bought, $buyer, $pkg, 'lcgw')['order'];
$switch(false);
$state = ListingCheckout::state($bought, $buyer);
pin('the pay step still awaits the payment, says the category is off, and shows no deadline', ['waiting', 'category', null], [$state['step'], $state['off_with'], $state['deadline']]);
$admin->query("UPDATE {$p}t_key_value SET dt_expires = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE s_group = 'listing_unpaid' AND s_key = '$bought'");
$switch(true);
$state = ListingCheckout::state($bought, $buyer);
pin('the category comes back after the old deadline: the order is still the listing\'s', ['waiting', $open->getId()], [$state['step'], $state['order']?->getId()]);
$linkDays = round(((int) strtotime((string) $one("SELECT dt_expires FROM {$p}t_key_value WHERE s_group = 'listing_unpaid' AND s_key = '$bought'") . ' UTC') - time()) / 86400);
pin('for as long as the new time to pay, and a day', (float) osc_billing_hold_days() + 1, $linkDays);
Billing::markPaid($open);
pin('and its payment publishes the listing', ['live'], $tab($bought));

harness_section('An unpaid listing moved out of a category that is off');
$other = seed_category($admin, 'Vans', seed_category($admin, 'Vehicles'), 'en_US', 1, 30);
[$mover, $moved] = $seller();
$switch(false);
$move = static function (int $to) use ($admin, $p, $one, $moved, $mover): void {
    $admin->query("UPDATE {$p}t_item SET dt_expiration = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE pk_i_id = $moved");
    (new ListingService())->update(\mindstellar\listing\ListingInput::fromArray([
        'id' => (string) $moved, 'secret' => (string) $one("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $moved"), 'catId' => (string) $to,
        'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin', 'title' => ['en_US' => 'Moved van'],
        'description' => ['en_US' => 'A van moved to another category.'], 'price' => '12', 'contactName' => 'Olga',
        'contactEmail' => (string) $one("SELECT s_email FROM {$p}t_user WHERE pk_i_id = $mover"),
    ], Actor::admin(1), false), Actor::admin(1));
};
$move($other);
pin('it can be paid for, with the full time to pay', [(string) $other, 'pay', (float) osc_billing_hold_days(), 2], [
    $one("SELECT fk_i_category_id FROM {$p}t_item WHERE pk_i_id = $moved"), ListingCheckout::state($moved, $mover)['step'], $daysLeft($moved), $jobs($moved),
]);
$move(seed_category($admin, 'Trucks', (int) $one("SELECT fk_i_parent_id FROM {$p}t_category WHERE pk_i_id = $other"), 'en_US', 1, 30));
pin('a move between categories that are on gives no more time', 0.0, $daysLeft($moved));
$switch(true);

harness_section('Paying while the owner is not active');
$inactive = _m('This listing cannot be published now: your account is not active. You have not been charged.');
foreach (['blocked' => 'b_enabled', 'not confirmed' => 'b_active'] as $name => $flag) {
    [$owner, $theirs] = $seller(9);
    $admin->query("UPDATE {$p}t_user SET $flag = 0 WHERE pk_i_id = $owner");
    pin("an owner who is $name: credits are refused, and none are spent", [$inactive, 9, ['unpaid']], [$refusal(static fn () => ListingCheckout::publish($theirs, Actor::user($owner))), Wallet::balance($owner), $tab($theirs)]);
    $state = ListingCheckout::state($theirs, $owner);
    pin('and the pay step says so', ['paused', 'account'], [$state['step'], $state['off_with']]);
}
$admin->query("UPDATE {$p}t_item SET dt_expiration = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE pk_i_id = $theirs");
(new \mindstellar\user\AccountService())->activate($owner, Actor::admin(1));
pin('the account is confirmed: the full time to pay again', [(float) osc_billing_hold_days(), 'pay'], [$daysLeft($theirs), ListingCheckout::state($theirs, $owner)['step']]);

harness_section('A payment that comes in while it is blocked');
$paid = static function () use ($seller, $do, $pkg): array {
    [$uid, $id] = $seller();
    $order = ListingCheckout::startOrder($id, $uid, $pkg, 'lcgw')['order'];
    $do('disable', $id);
    Billing::markPaid($order);

    return [$uid, $id, $order];
};
[$uid, $id, $order] = $paid();
pin('the order is paid and the credits stay in the wallet', [Order::STATUS_PAID, 5], [OrderStore::find($order->getId())->getStatus(), Wallet::balance($uid)]);
pin('the listing stays blocked', ['blocked'], $tab($id));
pin('the order says why, and the bell tells the admin', ['listing_blocked', true, 'held'], [$note($order), $bell($order), OrderStore::listingState($id)]);
pin('a second callback changes nothing', [false, 5, ['blocked']], [Billing::markPaid($order), Wallet::balance($uid), $tab($id)]);
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $id");
$do('enable', $id);
pin('one marked as spam is not published, and its credits are not spent', ['0', 5, 'spam'], [$one("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id"), Wallet::balance($uid), $note($order)]);

[$uid, $id] = $seller();
$order = ListingCheckout::startOrder($id, $uid, $pkg, 'lcgw')['order'];
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $id");
Billing::markPaid($order);
pin('nor by a payment that comes in for spam that is not blocked', [5, 'spam', 'held'], [Wallet::balance($uid), $note($order), OrderStore::listingState($id)]);

[$uid, $id, $order] = $paid();
pin('Unblock publishes it with those credits', [true, ['live'], 2, false], [$do('enable', $id), $tab($id), Wallet::balance($uid), $bell($order)]);

[$uid, $id, $order] = $paid();
Wallet::credit($uid, 9, Wallet::REASON_GRANT);
Billing::refund($order);
pin('refunded: the order and the bell stop asking for it', [null, false], [$note($order), $bell($order)]);
$do('enable', $id);
pin('refunded: it waits for payment, and other credits are not spent', [['unpaid'], 9], [$tab($id), Wallet::balance($uid)]);

[$uid, $id, $order] = $paid();
OrderStore::withMeta($order->getId(), static fn (array $meta): array => [OrderStore::REFUND_REQUESTED => date('Y-m-d H:i:s')] + $meta);
$do('enable', $id);
pin('a refund on its way: Unblock spends nothing', [['unpaid'], 5], [$tab($id), Wallet::balance($uid)]);

[$uid, $id, $order] = $paid();
Wallet::debit($uid, 4);
$do('enable', $id);
pin('credits spent elsewhere: it waits for payment', [['unpaid'], 1], [$tab($id), Wallet::balance($uid)]);
pin('and the seller can pay again', ['pay', null, false], [ListingCheckout::state($id, $uid)['step'], $note($order), $bell($order)]);

[$uid, $id] = $seller(9);
$do('disable', $id);
$do('enable', $id);
pin('credits but no paid order: Unblock spends nothing', [['unpaid'], 9], [$tab($id), Wallet::balance($uid)]);

harness_section('What the owner still has to confirm');
[$uid, $id, $order] = $paid();
$prefer(['moderate_items' => '0']);
$do('enable', $id);
pin('a paid one waits for its e-mail link', ['1', '0'], [$one("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id"), $one("SELECT b_active FROM {$p}t_item WHERE pk_i_id = $id")]);
$prefer(['moderate_items' => '-1']);

harness_section('Delete');
[$uid, $id, $order] = $paid();
$secret = (string) $one("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $id");
pin('the owner can delete it', true, (bool) (new ListingService())->delete($id, $secret, Actor::user($uid)));
pin('the credits stay and the mark goes', [5, false, 'gone'], [Wallet::balance($uid), ListingStore::blockedUnpaid($id), OrderStore::listingState($id)]);

harness_section('The status flags, as the API and the editor send them');
[$uid, $id] = $seller();
ListingModeration::make()->applyFlags($id, ['blocked' => true], 1, '');
pin('blocked: true', ['blocked'], $tab($id));
pin('blocked: true again runs nothing', [], ListingModeration::make()->applyFlags($id, ['blocked' => true], 1, ''));
ListingModeration::make()->applyFlags($id, ['blocked' => false], 1, '');
pin('blocked: false', ['unpaid'], $tab($id));

exit(harness_result());
