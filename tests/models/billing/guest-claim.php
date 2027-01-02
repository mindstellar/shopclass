<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The finish page the account mail links to, over HTTP, and the order claim behind it: the GET
 * changes nothing; the post makes an active account or joins an active one, moves only the guest
 * orders of that e-mail, kills their old links and signs nobody in. A bad, old or misused token
 * is the 404 page. A sign-up joins guest orders only once its e-mail is proven.
 * Usage: php tests/models/billing/guest-claim.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/site-server.php';

use mindstellar\auth\Actor;
use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestAccount;
use mindstellar\billing\GuestOrders;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\database\Connection;
use mindstellar\listing\VariantStore;
use mindstellar\user\AccountService;

$admin = api_admin_boot('osc_models_guest_claim');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin, 'en_US', 'English (US)');
Connection::getInstance()->executeScript(scratchdb_install_sql());
$runner = \mindstellar\migration\MigrationRunner::forCore();
$runner->ensureLedger();
$runner->baseline();
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$prefs = static function (array $values): void {
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$prefs([
    'osclass_installed'            => '1',
    'version'                      => OSCLASS_VERSION,
    'language'                     => 'en_US',
    'currency'                     => 'USD',
    'billing_enabled'              => '1',
    'billing_currency'             => 'USD',
    'contactEmail'                 => 'owner@shop.test',
    'billing_cod_enabled'          => '1',
    'billing_offline_enabled'      => '1',
    'billing_offline_instructions' => 'Pay to account 123',
    'billing_guest_checkout'       => '1',
    'enabled_users'                => '1',
    'enabled_user_registration'    => '1',
    'enabled_user_validation'      => '1',
    'rewriteEnabled'               => '0',
]);
test_record_mail();

$site = test_site_server();

$tee     = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$n       = 0;
/** A guest order placed as the checkout places it. */
$place = static function (string $email, string $gateway = 'cod') use ($tee, $address, $admin, $p, &$n): Order {
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $n++;

    return (new GoodsCheckout())->placeGuest(Buyer::guest($email), '198.51.100.' . $n, [['variant' => $tee, 'qty' => 1]], $address, 'standard', $gateway)['order'];
};
$fresh  = static fn (Order $o): Order => OrderStore::find($o->getId());
$owner  = static fn (Order $o): int => OrderStore::find($o->getId())->getUserId();
$users  = static fn (string $email): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user WHERE s_email = '" . $admin->real_escape_string($email) . "'")->fetch_row()[0];
$userOf = static fn (string $email): array => (array) $admin->query("SELECT pk_i_id, b_active, b_enabled FROM {$p}t_user WHERE s_email = '" . $admin->real_escape_string($email) . "'")->fetch_assoc();
$page   = static fn (string $token): array => $site('/index.php?page=billing&action=guest_claim&t=' . rawurlencode($token));
$finish = static fn (string $token, array $csrf): array => $site('/index.php', ['page' => 'billing', 'action' => 'guest_claim', 't' => $token] + $csrf);
$gone   = $site('/index.php?page=billing&action=guest_order&id=' . PHP_INT_MAX . '&key=x');

harness_section('no account yet');
$first   = $place('gail@example.com', 'offline');
$second  = $place('Gail@Example.com');
$other   = $place('other@example.com');
$theirs  = OrderStore::create($sue, 'cod', 1_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'gail@example.com', 'name' => 'Sue', 'phone' => '']]);
$changed = $place('gail@example.com');
OrderStore::withMeta($changed->getId(), static fn (array $meta): array => ['_buyer' => ['email' => 'moved@example.com'] + $meta['_buyer']] + $meta);
$oldKey  = OrderLink::key($first);
$token   = GuestAccount::token($first);
$opened  = $page($token);
pin('the link opens a page with one button', [200, true], [$opened['status'], str_contains($opened['body'], 'value="guest_claim"') && str_contains($opened['body'], 'Finish your account')]);
pin('sent privately', ['private, no-store', 'no-referrer', 'noindex'], [$opened['headers']['cache-control'] ?? '', $opened['headers']['referrer-policy'] ?? '', $opened['headers']['x-robots-tag'] ?? '']);
pin('opening it makes no account and moves no order', [0, 0, 0], [$users('gail@example.com'), $owner($first), $owner($second)]);
$finish($token, []);
pin('a post without the CSRF token does neither', [0, 0], [$users('gail@example.com'), $owner($first)]);

$done = $finish($token, test_csrf_fields());
$made = $userOf('gail@example.com');
$id   = (int) ($made['pk_i_id'] ?? 0);
parse_str((string) parse_url($done['headers']['location'] ?? '', PHP_URL_QUERY), $next);
pin('the post makes one active account', [1, '1', '1'], [$users('gail@example.com'), (string) ($made['b_active'] ?? ''), (string) ($made['b_enabled'] ?? '')]);
pin('and sends the buyer on to set a password', [302, 'login', 'forgot', (string) $id], [$done['status'], $next['page'] ?? '', $next['action'] ?? '', $next['userId'] ?? '']);
check('with a reset code the account takes', !empty(\User::getInstance()->findByIdPasswordSecret($id, (string) ($next['code'] ?? ''))));
pin('nobody is signed in: no cookie is set', '', $done['headers']['set-cookie'] ?? '');
pin('the guest orders of that e-mail join it, in any letter case', [$id, $id], [$owner($first), $owner($second)]);
pin('another e-mail\'s order and an account order stay', [0, $sue], [$owner($other), $owner($theirs)]);
pin('so does an order on the e-mail\'s list whose e-mail changed since', 0, $owner($changed));
pin('the old order link stops working', [false, 404, $gone['body']], (static function () use ($fresh, $first, $oldKey, $site): array {
    $got = $site('/index.php?page=billing&action=guest_order&id=' . $first->getId() . '&key=' . rawurlencode($oldKey));

    return [OrderLink::opens($fresh($first), $oldKey), $got['status'], $got['body']];
})());
$last = $fresh($first)->history();
$last = end($last);
pin('the history names the buyer who joined', ['buyer', $id, 'pending', 'pending'], is_array($last) ? [$last['by'], $last['id'], $last['from'], $last['to']] : []);

harness_section('after the claim');
$listed = array_map(static fn (Order $o): int => $o->getId(), OrderStore::forUser($id));
sort($listed);
pin('the orders are listed under the account', [$first->getId(), $second->getId()], $listed);
pin('the bank transfer limit counts them by user', 1, OrderStore::countForUser($id, [Order::STATUS_PENDING], ['offline']));
pin('the e-mail\'s list is gone', [], GuestOrders::idsFor('gail@example.com'));
$history = count($fresh($first)->history());
pin('claiming again changes nothing', [0, $history, $id], [GuestOrders::claim($id, 'gail@example.com'), count($fresh($first)->history()), $owner($first)]);
$repeat = $finish($token, test_csrf_fields());
pin('the same link again makes no second account and asks for that account\'s sign-in', [302, true, 1], [$repeat['status'], str_contains($repeat['headers']['location'] ?? '', 'page=login'), $users('gail@example.com')]);

harness_section('an active account');
$ann     = seed_user($admin, 'ann', 'ann@example.test');
$annKeep = $place('ann@example.test');
$before  = (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user")->fetch_row()[0];
$annToken = GuestAccount::token($annKeep);
$signedOut = $finish($annToken, test_csrf_fields());
parse_str((string) parse_url($signedOut['headers']['location'] ?? '', PHP_URL_QUERY), $login);
pin('signed out, nothing joins and the buyer is sent to sign in', [302, 'login', 0], [$signedOut['status'], $login['page'] ?? '', $owner($annKeep)]);
check('coming back to this link', str_contains(rawurldecode((string) ($signedOut['headers']['location'] ?? '')), 't=' . $annToken), $signedOut['headers']['location'] ?? '');
pin('no account is made', $before, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user")->fetch_row()[0]);
pin('nobody is signed in: no cookie is set', '', $signedOut['headers']['set-cookie'] ?? '');
pin('signed in to another account, nothing joins', [GuestAccount::NONE, 0], [GuestAccount::finish($fresh($annKeep), $sue)['result'], $owner($annKeep)]);
pin('signed in to the e-mail\'s account, the order joins it', [GuestAccount::JOINED, $ann], [GuestAccount::finish($fresh($annKeep), $ann)['result'], $owner($annKeep)]);

harness_section('an account made with a typed e-mail, no proof');
$prefs(['enabled_user_validation' => '0']);
$typedBy = (new AccountService())->register(['s_name' => 'Mallory', 's_email' => 'victim@example.com', 's_password' => 'secret-123', 's_password2' => 'secret-123'], Actor::guest('127.0.0.1'));
$prefs(['enabled_user_validation' => '1']);
$victim  = $place('victim@example.com');
pin('the account is active at once', true, $typedBy['active']);
$claimed = $finish(GuestAccount::token($victim), test_csrf_fields());
pin('the real buyer\'s finish moves no order to it', [302, 0], [$claimed['status'], $owner($victim)]);
pin('nor does a finish signed in to another account', [GuestAccount::NONE, 0], [GuestAccount::finish($fresh($victim), $sue)['result'], $owner($victim)]);

harness_section('an account not active, or blocked');
foreach (['b_active' => 'not active', 'b_enabled' => 'blocked'] as $column => $what) {
    $email = $column . '@example.test';
    $uid   = seed_user($admin, $column, $email);
    $admin->query("UPDATE {$p}t_user SET $column = 0 WHERE pk_i_id = $uid");
    $order = $place($email);
    $got   = $finish(GuestAccount::token($order), test_csrf_fields());
    pin($what . ': nothing joins', [200, 0, true], [$got['status'], $owner($order), str_contains($got['body'], 'We could not finish your account')]);
}

harness_section('refused tokens: the 404 page, nothing changes');
$kept = $place('kept@example.com');
$good = GuestAccount::token($kept);
foreach ([
    'a token 25 hours old'      => GuestAccount::token($kept, time() - 25 * 3600),
    'an order link key'         => OrderLink::key($kept),
    'a changed token'           => substr($good, 0, -2) . (str_ends_with($good, 'xx') ? 'yy' : 'xx'),
    'no token'                  => '',
] as $what => $bad) {
    $got  = $page($bad);
    $post = $finish($bad, test_csrf_fields());
    pin($what, [404, $gone['body'], 404, 0, 0], [$got['status'], $got['body'], $post['status'], $owner($kept), $users('kept@example.com')]);
}
OrderStore::withMeta($kept->getId(), static fn (array $meta): array => ['_buyer' => ['email' => 'changed@example.com'] + $meta['_buyer']] + $meta);
$moved = $finish($good, test_csrf_fields());
pin('the order\'s e-mail changed since the mail', [404, 0, 0, 0], [$moved['status'], $owner($kept), $users('kept@example.com'), $users('changed@example.com')]);

harness_section('a sign-up joins guest orders only once its e-mail is proven');
$accounts = new AccountService();
$typed    = $place('typed@example.com');
test_record_mail();
$signUp   = $accounts->register(['s_name' => 'Typed', 's_email' => 'typed@example.com', 's_password' => 'secret-123', 's_password2' => 'secret-123'], Actor::guest('127.0.0.1'));
pin('a sign-up with a guest\'s e-mail does not get the order', [false, 0], [$signUp['active'], $owner($typed)]);
preg_match('/[?&](?:amp;)?code=([A-Za-z0-9]+)/', implode("\n", array_column(TestMailer::$sent, 'body')), $code);
$accounts->confirm($signUp['id'], (string) ($code[1] ?? ''));
pin('the activation link gives it to the account', $signUp['id'], $owner($typed));

$prefs(['enabled_user_validation' => '0']);
$open = $place('open@example.com');
$made = $accounts->register(['s_name' => 'Open', 's_email' => 'open@example.com', 's_password' => 'secret-123', 's_password2' => 'secret-123'], Actor::guest('127.0.0.1'));
pin('with no activation step the new account is active but gets nothing', [true, 0], [$made['active'], $owner($open)]);
$prefs(['enabled_user_validation' => '1']);

$byAdmin = $place('byadmin@example.com');
$made    = $accounts->register(['s_name' => 'By admin', 's_email' => 'byadmin@example.com', 's_password' => 'secret-123', 's_password2' => 'secret-123'], Actor::admin(1, '127.0.0.1'));
pin('an account an admin makes gets it', $made['id'], $owner($byAdmin));
$social = $place('social@example.com');
$made   = $accounts->registerVerified(['s_name' => 'Social', 's_email' => 'social@example.com'], Actor::guest('127.0.0.1'));
pin('so does a sign-in whose provider verified the e-mail', $made['id'], $owner($social));

exit(harness_result());
