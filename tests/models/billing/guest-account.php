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
 * The "Create an account" block of a guest order page and its post, through index.php over HTTP:
 * the post mails the order's e-mail a link and the page says "Check your e-mail", with the same
 * answer and mail whether or not an account exists; it needs the CSRF token and the key, sends
 * at most one mail in 10 minutes and five a day, and nothing at all when sign-ups are off.
 * Usage: php tests/models/billing/guest-account.php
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

use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestAccount;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLink;
use mindstellar\billing\Receipts;
use mindstellar\database\Connection;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_models_guest_account');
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
    'osclass_installed'         => '1',
    'version'                   => OSCLASS_VERSION,
    'language'                  => 'en_US',
    'currency'                  => 'USD',
    'billing_enabled'           => '1',
    'billing_currency'          => 'USD',
    'contactEmail'              => 'owner@shop.test',
    'billing_cod_enabled'       => '1',
    'billing_guest_checkout'    => '1',
    'enabled_users'             => '1',
    'enabled_user_registration' => '1',
    'rewriteEnabled'            => '0',
]);
test_record_mail();

$site = test_site_server();

$tee     = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$n       = 0;
/** A guest order placed as the checkout places it. */
$place = static function (string $email) use ($tee, $address, $admin, $p, &$n): Order {
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $n++;

    return (new GoodsCheckout())->placeGuest(Buyer::guest($email), '198.51.100.' . $n, [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'cod')['order'];
};
$open = static fn (Order $o, string $more = ''): array => $site('/index.php?page=billing&action=guest_order&id=' . $o->getId() . '&key=' . rawurlencode(OrderLink::key($o)) . $more);
$ask  = static fn (Order $o, ?string $key, array $csrf): array => $site('/index.php', ['page' => 'billing', 'action' => 'guest_account', 'id' => (string) $o->getId()] + ($key === null ? [] : ['key' => $key]) + $csrf);
/** The account mails the site sent since the last clear. */
$mails = static fn (): array => array_values(array_filter(test_site_mails(), static fn (array $m): bool => str_contains((string) $m['subject'], 'Finish your account')));
/** A mail with its order number, link token and e-mail taken out, to compare two. */
$plain = static fn (array $mail, Order $o): array => [
    $mail['subject'],
    preg_replace(['/t=[A-Za-z0-9_.\-%]+/', '/order ' . preg_quote(Receipts::number($o), '/') . '\b/'], ['t=TOKEN', 'order NUMBER'], (string) $mail['body']),
];

harness_section('the block on the order page');
$gail = $place('gail@example.com');
$page = $open($gail);
check('the page offers the account', str_contains($page['body'], 'Create an account') && str_contains($page['body'], 'value="guest_account"'));
check('as a plain form with no script', !str_contains($page['body'], '<script'));
$prefs(['enabled_user_registration' => '0']);
pin('no block when sign-ups are off', false, str_contains($open($gail)['body'], 'value="guest_account"'));
$prefs(['enabled_user_registration' => '1']);

harness_section('asking for the mail');
test_site_mails_clear();
$noCsrf = $ask($gail, OrderLink::key($gail), []);
pin('without the CSRF token no mail goes out', 0, count($mails()));
check('and the answer is not "Check your e-mail"', !str_contains((string) ($noCsrf['headers']['location'] ?? ''), 'account=sent'));
$noKey = $ask($gail, null, test_csrf_fields());
pin('without the key: the 404 page and no mail', [404, 0], [$noKey['status'], count($mails())]);
$badKey = $ask($gail, OrderLink::key($place('other@example.com')), test_csrf_fields());
pin('with another order\'s key: the same', [404, 0], [$badKey['status'], count($mails())]);

$sent = $ask($gail, OrderLink::key($gail), test_csrf_fields());
parse_str((string) parse_url($sent['headers']['location'] ?? '', PHP_URL_QUERY), $back);
pin('with both it goes back to the order page, which says it is sent', [302, 'guest_order', 'sent', true], [$sent['status'], $back['action'] ?? '', $back['account'] ?? '', OrderLink::opens($gail, (string) ($back['key'] ?? ''))]);
$got = $mails();
pin('one mail, to the order\'s e-mail', [1, 'gail@example.com'], [count($got), $got[0]['to'] ?? '']);
preg_match('/action=guest_claim&(?:amp;)?t=([A-Za-z0-9_.\-%]+)/', (string) ($got[0]['body'] ?? ''), $link);
pin('it links the finish page with a token for this order', $gail->getId(), GuestAccount::opened(rawurldecode($link[1] ?? ''))?->getId());
check('and names the order', str_contains((string) ($got[0]['body'] ?? ''), Receipts::number($gail)));
$after = $site((string) parse_url($sent['headers']['location'] ?? '', PHP_URL_PATH) . '?' . parse_url($sent['headers']['location'] ?? '', PHP_URL_QUERY));
check('the page says "Check your e-mail" with the address and "Send it again"', str_contains($after['body'], 'Check your e-mail')
    && str_contains($after['body'], 'We sent a link to gail@example.com') && str_contains($after['body'], 'Send it again'));

harness_section('the same answer and mail when an account has the e-mail');
$sueOrder = $place('sue@example.test');
test_site_mails_clear();
$sueSent = $ask($sueOrder, OrderLink::key($sueOrder), test_csrf_fields());
parse_str((string) parse_url($sueSent['headers']['location'] ?? '', PHP_URL_QUERY), $sueBack);
pin('the same answer', [302, 'guest_order', 'sent'], [$sueSent['status'], $sueBack['action'] ?? '', $sueBack['account'] ?? '']);
$sueMails = $mails();
pin('one mail', 1, count($sueMails));
pin('with the same text', $plain($got[0] ?? [], $gail), $plain($sueMails[0] ?? [], $sueOrder));

harness_section('at most one mail in 10 minutes');
test_site_mails_clear();
$again = $ask($gail, OrderLink::key($gail), test_csrf_fields());
pin('a second post sends nothing', 0, count($mails()));
parse_str((string) parse_url($again['headers']['location'] ?? '', PHP_URL_QUERY), $againBack);
$keyless = static fn (array $q): array => array_diff_key($q, ['key' => 1]);
pin('and answers the same', [302, $keyless($back), true], [$again['status'], $keyless($againBack), OrderLink::opens($gail, (string) ($againBack['key'] ?? ''))]);

harness_section('at most five a day');
$day = $place('day@example.com');
test_record_mail();
$start = time();
for ($i = 0; $i < 7; $i++) {
    GuestAccount::offer($day, $start + $i * 660);
}
pin('seven asks 11 minutes apart send five mails', 5, count(array_filter(TestMailer::$sent, static fn (array $m): bool => $m['to'] === 'day@example.com')));

harness_section('sign-ups off');
$prefs(['enabled_user_registration' => '0']);
$late = $place('late@example.com');
test_site_mails_clear();
$closed = $ask($late, OrderLink::key($late), test_csrf_fields());
pin('the post sends nothing', 0, count($mails()));
pin('and still answers "sent"', [302, true], [$closed['status'], str_contains((string) ($closed['headers']['location'] ?? ''), 'account=sent')]);
$prefs(['enabled_user_registration' => '1']);

harness_section('an account order');
$mine = \mindstellar\billing\OrderStore::create($sue, 'cod', 1_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'sue@example.test', 'name' => 'Sue', 'phone' => '']]);
test_record_mail();
GuestAccount::offer($mine);
pin('gets no account mail', 0, count(TestMailer::$sent));

exit(harness_result());
