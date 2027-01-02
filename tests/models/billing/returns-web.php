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
 * The return posts and core's return pages through index.php over HTTP: the owner signed in or the
 * holder of a guest order's key asks and withdraws, every other visitor gets the guest 404 page or
 * nothing, the CSRF token is needed, refusals come back as a flash, and the web post stores the
 * same entry as the API.
 * Usage: php tests/models/billing/returns-web.php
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

use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\auth\AuthStamp;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\database\Connection;
use mindstellar\model\ApiCredential;
use mindstellar\security\RememberMe;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_returns_web');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin, 'en_US', 'English (US)');
Connection::getInstance()->executeScript(scratchdb_install_sql());
$runner = \mindstellar\migration\MigrationRunner::forCore();
$runner->ensureLedger();
$runner->baseline();
$sue = seed_user($admin, 'sue', 'sue@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');
foreach ([
    'osclass_installed'       => '1',
    'version'                 => OSCLASS_VERSION,
    'language'                => 'en_US',
    'currency'                => 'USD',
    'billing_enabled'         => '1',
    'billing_currency'        => 'USD',
    'billing_receipt_email'   => '0',
    'billing_offline_enabled' => '1',
    'contactEmail'            => 'owner@shop.test',
    'rewriteEnabled'          => '0',
    ReturnPolicy::DAYS_PREF   => '14',
] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;
$site = test_site_server();

$m = static fn (float $units): int => (int) round($units * 1_000_000);
/** A paid, shipped order of three tees and a mug with its invoice, for $user (0 is a guest). */
$order = static function (int $user) use ($m): Order {
    $o = OrderStore::create($user, 'offline', $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug', '_buyer' => ['email' => 'gail@example.test', 'name' => 'Gail']]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$line = static function (Order $o, string $title): int {
    foreach (OrderLineStore::itemLines($o->getId()) as $l) {
        if ($l['title'] === $title) {
            return $l['id'];
        }
    }

    return 0;
};
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
$count = static fn (Order $o): int => count($fresh($o)->returns());
/** The signed-in cookie of $userId, as the site sets it at sign-in. */
$cookie = static function (int $userId): array {
    $user   = User::getInstance()->findByPrimaryKey($userId);
    $secret = RememberMe::issue('web', $userId, (string) $user['s_password'], 3600, AuthStamp::of($user));

    return ['Cookie' => md5($GLOBALS['testSiteBase'] . '/') . '=' . rawurlencode('oc_userId._.oc_userSecret&' . $userId . '._.' . $secret)];
};
/** The CSRF fields a page shows to $userId (0 is signed out). */
$csrf = static function (int $userId): array {
    test_sign_in_user($userId > 0 ? User::getInstance()->findByPrimaryKey($userId) : null);
    $fields = test_csrf_fields();
    test_sign_in_user(null);

    return $fields;
};
/** A return post: the order, its fields, the CSRF token of $as unless $token is false, and $as's cookie. */
$post = static function (string $action, Order $o, array $fields, int $as, bool $token = true) use ($site, $cookie, $csrf): array {
    return $site('/index.php', ['page' => 'billing', 'action' => $action, 'id' => (string) $o->getId()] + $fields + ($token ? $csrf($as) : []), $as > 0 ? $cookie($as) : []);
};
/** The page a post went back to, with the flash it set. */
$follow = static function (array $answer, int $as) use ($site, $cookie): string {
    $url   = (string) ($answer['headers']['location'] ?? '');
    $flash = (string) preg_replace('/;.*$/', '', (string) ($answer['headers']['set-cookie'] ?? ''));
    $head  = $as > 0 ? $cookie($as) : [];
    if (str_starts_with($flash, 'oc_flash=')) {
        $head['Cookie'] = trim(($head['Cookie'] ?? '') . '; ' . $flash, '; ');
    }
    $path = (string) preg_replace('#^https?://[^/]+#', '', $url);

    return $path === '' ? '' : $site($path, [], $head)['body'];
};
$ask = static fn (Order $o, array $qty, string $reason = 'damaged', string $note = ''): array => ['line' => array_fill_keys(array_keys($qty), '1'), 'qty' => array_map('strval', $qty), 'reason' => $reason, 'note' => $note];

harness_section('an account owner asks');
$a    = $order($sue);
$teeA = $line($a, 'Tee');
$good = $post('return_request', $a, $ask($a, [$teeA => 2], 'damaged', 'Two torn'), $sue);
parse_str((string) parse_url($good['headers']['location'] ?? '', PHP_URL_QUERY), $to);
pin('a good post stores the request and goes to core\'s return page', [302, 1, 'requested', [$teeA => 2], 'Two torn', 'return', (string) $a->getId()], [
    $good['status'], $count($a), $fresh($a)->returns()[0]->state ?? null, $fresh($a)->returns()[0]->lines ?? null, $fresh($a)->returns()[0]->note ?? null, $to['action'] ?? '', $to['id'] ?? '',
]);
pin('the buyer step names the owner', [['requested', 'buyer', $sue]], array_map(static fn (array $s): array => [$s['state'], $s['by'], $s['id']], $fresh($a)->returns()[0]->steps ?? []));
$page = $follow($good, $sue);
check('the page says it was sent and shows the request', str_contains($page, 'Your return request is sent.') && str_contains($page, 'osc-return-status wait') && str_contains($page, '2 × Tee'), substr(strip_tags($page), 0, 400));
check('with Withdraw and no form while it is open', str_contains($page, 'value="return_withdraw"') && !str_contains($page, 'value="return_request"'));

harness_section('a refused post writes nothing');
$b    = $order($sue);
$teeB = $line($b, 'Tee');
pin('a GET: the 404 page', [404, 0], [$site('/index.php?page=billing&action=return_request&id=' . $b->getId() . '&line[' . $teeB . ']=1&qty[' . $teeB . ']=1&reason=damaged', [], $cookie($sue))['status'], $count($b)]);
pin('no CSRF token', 0, (static function () use ($post, $b, $ask, $teeB, $sue, $count): int {
    $post('return_request', $b, $ask($b, [$teeB => 1]), $sue, false);

    return $count($b);
})());
$gone = $site('/index.php?page=billing&action=guest_order&id=' . PHP_INT_MAX . '&key=x');
pin('another user\'s order: the same 404 page', [404, $gone['body'], 0], (static function () use ($post, $b, $ask, $teeB, $ann, $count): array {
    $got = $post('return_request', $b, $ask($b, [$teeB => 1]), $ann);

    return [$got['status'], $got['body'], $count($b)];
})());
pin('signed out with no key: the same', [404, $gone['body'], 0], (static function () use ($post, $b, $ask, $teeB, $count): array {
    $got = $post('return_request', $b, $ask($b, [$teeB => 1]), 0);

    return [$got['status'], $got['body'], $count($b)];
})());
$many = $post('return_request', $b, $ask($b, [$teeB => 4]), $sue);
pin('too many units: back to the form, nothing stored', [302, true, 0], [$many['status'], str_ends_with((string) ($many['headers']['location'] ?? ''), 'return=1#osc-return'), $count($b)]);
check('with the reason', str_contains($follow($many, $sue), 'At most 3 can be returned'));
OrderStore::withMeta($b->getId(), static function (array $meta): array {
    $meta['_shipments'][0]['at'] = '2020-01-01 10:00:00';

    return $meta;
});
$late = $post('return_request', $b, $ask($b, [$teeB => 1]), $sue);
pin('a closed window: nothing stored', [302, 0], [$late['status'], $count($b)]);
check('the page says why and offers no form', (static function () use ($follow, $late, $sue): bool {
    $body = $follow($late, $sue);

    return str_contains($body, 'The time to ask for a return has passed.') && str_contains($body, 'Returns for this order closed on') && !str_contains($body, 'value="return_request"');
})());

harness_section('a guest asks by the key');
$g    = $order(0);
$teeG = $line($g, 'Tee');
$key  = OrderLink::key($g);
$byKey = $post('return_request', $g, $ask($g, [$teeG => 1], 'wrong_item') + ['key' => $key], 0);
parse_str((string) parse_url($byKey['headers']['location'] ?? '', PHP_URL_QUERY), $back);
pin('the key asks and goes back to the order page with a key that opens it', [302, 1, 'guest_order', true], [$byKey['status'], $count($g), $back['action'] ?? '', OrderLink::opens($fresh($g), (string) ($back['key'] ?? ''))]);
pin('the buyer step has id 0', [['requested', 'buyer', 0]], array_map(static fn (array $s): array => [$s['state'], $s['by'], $s['id']], $fresh($g)->returns()[0]->steps ?? []));
pin('the answer is private', ['private, no-store', 'no-referrer', 'noindex'], [$byKey['headers']['cache-control'] ?? '', $byKey['headers']['referrer-policy'] ?? '', $byKey['headers']['x-robots-tag'] ?? '']);
$h = $order(0);
$teeH = $line($h, 'Tee');
$claimed = $order(0);
$oldKey  = OrderLink::key($claimed);
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = {$ann} WHERE pk_i_id = {$claimed->getId()}");
foreach ([
    'no key'                => [$h, []],
    'a bad key'             => [$h, ['key' => substr(OrderLink::key($h), 0, -2) . 'xx']],
    'another order\'s key'  => [$h, ['key' => $key]],
    'a claimed order\'s old key' => [$claimed, ['key' => $oldKey]],
] as $what => [$target, $extra]) {
    $got = $post('return_request', $target, $ask($target, [$line($target, 'Tee') => 1]) + $extra, 0);
    pin($what . ': the same 404 page, private, nothing stored', [404, $gone['body'], 'private, no-store', 0], [$got['status'], $got['body'], $got['headers']['cache-control'] ?? '', $count($target)]);
}
pin('signed in as someone else with no key: the same', [404, 0], [$post('return_request', $h, $ask($h, [$teeH => 1]), $sue)['status'], $count($h)]);

harness_section('withdraw');
$w = $post('return_withdraw', $a, ['n' => '1'], $sue);
pin('the owner withdraws', [302, 'withdrawn'], [$w['status'], $fresh($a)->returns()[0]->state ?? null]);
pin('without the CSRF token nothing changes', 'requested', (static function () use ($post, $g, $key, $fresh): ?string {
    $post('return_withdraw', $g, ['n' => '1', 'key' => $key], 0, false);

    return $fresh($g)->returns()[0]->state ?? null;
})());
pin('another order\'s key: the 404 page', [404, 'requested'], [$post('return_withdraw', $g, ['n' => '1', 'key' => OrderLink::key($h)], 0)['status'], $fresh($g)->returns()[0]->state ?? null]);
$gw = $post('return_withdraw', $g, ['n' => '1', 'key' => $key], 0);
pin('the key holder withdraws', [302, 'withdrawn'], [$gw['status'], $fresh($g)->returns()[0]->state ?? null]);
$c    = $order($sue);
seed_return($c, [$line($c, 'Mug') => 1], 'other', '');
Returns::accept($fresh($c), 1, 7);
$cw = $post('return_withdraw', $c, ['n' => '1'], $sue);
pin('after Accept it is refused', [302, 'accepted'], [$cw['status'], $fresh($c)->returns()[0]->state ?? null]);
check('with a flash that says so', str_contains($follow($cw, $sue), 'The shop has already answered this return'));

harness_section('core\'s pages');
$fresh1 = $order($sue);
$list   = $site('/index.php?page=billing&action=orders', [], $cookie($sue));
check('the orders table shows the return state', str_contains($list['body'], 'Return accepted'), substr(strip_tags($list['body']), 0, 300));
check('and Ask to return for an order that may be returned', str_contains($list['body'], 'action=return&amp;id=' . $fresh1->getId() . '"') && str_contains($list['body'], 'Ask to return'));
$own = $site('/index.php?page=billing&action=return&id=' . $fresh1->getId(), [], $cookie($sue));
pin('billing_return opens for the owner with the form', [200, true], [$own['status'], str_contains($own['body'], 'value="return_request"')]);
pin('it is a 404 for another user', 404, $site('/index.php?page=billing&action=return&id=' . $fresh1->getId(), [], $cookie($ann))['status']);
pin('and for a guest order', 404, $site('/index.php?page=billing&action=return&id=' . $h->getId(), [], $cookie($sue))['status']);
pin('signed out it asks for a sign-in', [302, true], (static function () use ($site, $fresh1): array {
    $got = $site('/index.php?page=billing&action=return&id=' . $fresh1->getId());

    return [$got['status'], str_contains((string) ($got['headers']['location'] ?? ''), 'page=login')];
})());
$hKey  = OrderLink::key($h);
$plain = $site('/index.php?page=billing&action=guest_order&id=' . $h->getId() . '&key=' . rawurlencode($hKey));
check('the guest page shows the window and Ask to return, not the form', str_contains($plain['body'], 'You can ask to return items until') && str_contains($plain['body'], 'return=1#osc-return') && !str_contains($plain['body'], 'value="return_request"'));
$form = $site('/index.php?page=billing&action=guest_order&id=' . $h->getId() . '&key=' . rawurlencode($hKey) . '&return=1');
check('with return=1 it shows the form with the key', str_contains($form['body'], 'value="return_request"') && str_contains($form['body'], 'name="key" value="' . osc_esc_html($hKey) . '"'));
$pref = static function (string $value): void {
    osc_set_preference(ReturnPolicy::DAYS_PREF, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$openO = $order($sue);
seed_return($openO, [$line($openO, 'Tee') => 1], 'damaged', '');
$openG = $order(0);
$gKey  = OrderLink::key($openG);
seed_return($openG, [$line($openG, 'Tee') => 1], 'damaged', '');
$pref('0');
$off = $site('/index.php?page=billing&action=guest_order&id=' . $h->getId() . '&key=' . rawurlencode($hKey) . '&return=1');
check('returns off: no return block at all on the guest page', !str_contains($off['body'], 'class="osc-return') && !str_contains($off['body'], 'class="ret-window"') && !str_contains($off['body'], 'value="return_request"'));
pin('and billing_return is a 404', 404, $site('/index.php?page=billing&action=return&id=' . $fresh1->getId(), [], $cookie($sue))['status']);
$openPage = $site('/index.php?page=billing&action=return&id=' . $openO->getId(), [], $cookie($sue));
pin('returns off with a return still open: its page opens with the status and Withdraw, and no form', [200, true, true, false], [
    $openPage['status'], str_contains($openPage['body'], 'osc-return-status wait'), str_contains($openPage['body'], 'value="return_withdraw"'), str_contains($openPage['body'], 'value="return_request"'),
]);
$offList = $site('/index.php?page=billing&action=orders', [], $cookie($sue))['body'];
check('the orders table keeps its status and the link to it', str_contains($offList, 'Return asked') && str_contains($offList, 'action=return&amp;id=' . $openO->getId() . '"'));
$offGuest = $site('/index.php?page=billing&action=guest_order&id=' . $openG->getId() . '&key=' . rawurlencode($gKey))['body'];
check('the guest page keeps the status with Withdraw and the key', str_contains($offGuest, 'osc-return-status wait') && str_contains($offGuest, 'value="return_withdraw"') && str_contains($offGuest, 'name="key" value="' . osc_esc_html($gKey) . '"'));
$offW = $post('return_withdraw', $openO, ['n' => '1'], $sue);
pin('and the buyer can still withdraw it', [302, 'withdrawn'], [$offW['status'], $fresh($openO)->returns()[0]->state ?? null]);
$pref('14');

harness_section('an admin session alone cannot act as the buyer');
$boss  = api_admin_seed_admin($admin, 'boss');
$setup = test_temp_dir('returns-web-admin') . 'admin.php';
file_put_contents($setup, '<?php
$row = Admin::getInstance()->findByPrimaryKey(' . $boss . ');
foreach (["adminId" => $row["pk_i_id"], "adminUserName" => $row["s_username"], "adminName" => $row["s_name"], "adminEmail" => $row["s_email"], "adminStamp" => \\mindstellar\\auth\\AuthStamp::of($row)] as $k => $v) {
    Session::getInstance()->_setEphemeral($k, $v);
}
header("X-Test-Admin: " . (osc_is_admin_user_logged_in() ? "1" : "0"));
');
$mainBase = $GLOBALS['testSiteBase'];
$asAdmin  = test_site_server($setup);
$GLOBALS['testSiteBase'] = $mainBase;
test_sign_in_admin($boss);
$bossCsrf = test_csrf_fields();
test_sign_in_admin(0);
$mine    = $order($sue);
$guestO  = $order(0);
$taken   = $order($sue);
seed_return($taken, [$line($taken, 'Mug') => 1], 'other', '');
foreach (['an account order' => $mine, 'a guest order' => $guestO] as $what => $target) {
    $got = $asAdmin('/index.php', ['page' => 'billing', 'action' => 'return_request', 'id' => (string) $target->getId()] + $ask($target, [$line($target, 'Tee') => 1]) + $bossCsrf);
    pin($what . ': the admin is signed in, gets the 404 page and nothing is stored', ['1', 404, 0], [$got['headers']['x-test-admin'] ?? '', $got['status'], $count($target)]);
}
$wd = $asAdmin('/index.php', ['page' => 'billing', 'action' => 'return_withdraw', 'id' => (string) $taken->getId(), 'n' => '1'] + $bossCsrf);
pin('withdraw: the 404 page and the return stays asked', [404, 'requested'], [$wd['status'], $fresh($taken)->returns()[0]->state ?? null]);
pin('core\'s return page asks for a sign-in', [302, true], (static function () use ($asAdmin, $mine): array {
    $got = $asAdmin('/index.php?page=billing&action=return&id=' . $mine->getId());

    return [$got['status'], str_contains((string) ($got['headers']['location'] ?? ''), 'page=login')];
})());

harness_section('the web post and the API store the same entry');
$keys   = new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock());
$sueKey = $keys->create('key', 'sue', [Scopes::PUBLIC_READ, 'orders:read', 'orders:write'], KeyOwner::user($sue))->token();
$web    = $order($sue);
$api    = $order($sue);
$post('return_request', $web, $ask($web, [$line($web, 'Tee') => 2, $line($web, 'Mug') => 1], 'changed_mind', "Too big\nSorry"), $sue);
api_admin_caller()('POST', 'account/orders/' . $api->getId() . '/returns', ['lines' => [['line_id' => $line($api, 'Tee'), 'qty' => 2], ['line_id' => $line($api, 'Mug'), 'qty' => 1]], 'reason' => 'changed_mind', 'note' => "Too big\nSorry"], $sueKey);
$shape = static function (Order $o) use ($fresh, $line): array {
    $r = $fresh($o)->returns()[0] ?? null;

    return $r === null ? [] : [$r->n, $r->state, [$r->lines[$line($o, 'Tee')] ?? 0, $r->lines[$line($o, 'Mug')] ?? 0], $r->reason, $r->note, $r->answer, $r->documentId, array_map(static fn (array $s): array => [$s['state'], $s['by'], $s['id']], $r->steps)];
};
pin('both doors store the same entry, line ids aside', $shape($web), $shape($api));
check('and it is not empty', $shape($web) !== []);

exit(harness_result());
