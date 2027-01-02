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
 * osc_billing_return_status() and osc_billing_return_form(): who they print for, the form only
 * while the policy allows, the block of each state, and every typed text escaped.
 * Usage: php tests/unit/billing/return-parts.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;

$admin = api_admin_boot('osc_billing_return_parts');
scratchdb_pin_site_mode($admin, 'shop');
seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', ReturnPolicy::DAYS_PREF => '14', ReturnPolicy::NOTE_PREF => "Post to <b>Dock 4</b>\nAdd a <script>x</script> note"] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;

$m = static fn (float $units): int => (int) round($units * 1_000_000);
/** A paid, shipped order of three tees and a mug with its invoice, for $user (0 is a guest). */
$order = static function (int $user) use ($m): Order {
    $o = OrderStore::create($user, 'offline', $m(35), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug', '_buyer' => ['email' => 'gail@example.test', 'name' => 'Gail']]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee <i>blue</i>', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$line = static function (Order $o, int $n): int {
    return (int) (OrderLineStore::itemLines($o->getId())[$n]['id'] ?? 0);
};
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
/** What the two helpers print for $order, for user $as (0 for none) holding $key. */
$draw = static function (Order $o, int $as, string $key = ''): array {
    test_sign_in_user($as > 0 ? User::getInstance()->findByPrimaryKey($as) : null);
    $_GET = $key === '' ? [] : ['key' => $key];
    $_REQUEST = $_GET;
    Params::init();
    ob_start();
    osc_billing_return_status($o->getId());
    $status = (string) ob_get_clean();
    ob_start();
    osc_billing_return_form($o->getId());
    $form = (string) ob_get_clean();
    test_sign_in_user(null);

    return ['status' => $status, 'form' => $form];
};
$pref = static function (string $key, string $value): void {
    osc_set_preference($key, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};

harness_section('who the helpers print for');
$a   = $order($sue);
$own = $draw($a, $sue);
check('the owner gets the form', str_contains($own['form'], '<form class="osc-return') && str_contains($own['form'], 'value="return_request"'));
pin('and no status block before a return', '', $own['status']);
$x = test_html_xpath($own['form']);
pin('the form lists each line with a box and a count up to what is left', [3, 1], [$x->query('//select[@name="qty[' . $line($a, 0) . ']"]/option')->length, $x->query('//select[@name="qty[' . $line($a, 1) . ']"]/option')->length]);
pin('the five reasons are radio cards', ['damaged', 'wrong_item', 'not_as_described', 'changed_mind', 'other'], array_map(static fn (DOMElement $e): string => $e->getAttribute('value'), iterator_to_array($x->query('//div[@class="reasons"]/label/input[@type="radio"][@name="reason"]'))));
check('the item title is escaped', str_contains($own['form'], 'Tee &lt;i&gt;blue&lt;/i&gt;') && !str_contains($own['form'], '<i>blue</i>'));
check('an account form carries no key', $x->query('//input[@name="key"]')->length === 0);
check('the form loads its script file and prints no inline script', str_contains($own['form'], 'osclass/return-form.js') && !preg_match('#<script>#', $own['form']));
pin('another user gets nothing', ['', ''], array_values($draw($a, $ann)));
pin('a visitor with no sign-in and no key gets nothing', ['', ''], array_values($draw($a, 0)));
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));
pin('an admin session alone gets nothing', ['', ''], array_values($draw($a, 0)));
test_sign_in_admin(0);
pin('an unknown order prints nothing', ['', ''], (static function (): array {
    ob_start();
    osc_billing_return_status(PHP_INT_MAX);
    osc_billing_return_form(PHP_INT_MAX);

    return [(string) ob_get_clean(), ''];
})());
$g   = $order(0);
$key = OrderLink::key($g);
$gd  = $draw($g, 0, $key);
check('the key holder gets the form, which carries the key', str_contains($gd['form'], 'value="return_request"') && str_contains($gd['form'], 'name="key" value="' . osc_esc_html($key) . '"'));
pin('another order\'s key gets nothing', ['', ''], array_values($draw($g, 0, OrderLink::key($order(0)))));
pin('a signed-in user with no key gets nothing on a guest order', ['', ''], array_values($draw($g, $sue)));
$pref(ReturnPolicy::DAYS_PREF, '0');
pin('returns off: nothing for the owner', ['', ''], array_values($draw($a, $sue)));
$pref(ReturnPolicy::DAYS_PREF, '14');

harness_section('each state draws its block; the form only while the policy allows');
seed_return($a, [$line($a, 0) => 2], 'damaged', "Torn <b>here</b>\nand there");
$asked = $draw($fresh($a), $sue);
check('asked: the wait block with the units, the reason and Withdraw', str_contains($asked['status'], 'osc-return-status wait') && str_contains($asked['status'], '2 × Tee &lt;i&gt;blue&lt;/i&gt;')
    && str_contains($asked['status'], 'Damaged or faulty') && str_contains($asked['status'], 'value="return_withdraw"') && str_contains($asked['status'], 'name="n" value="1"'), $asked['status']);
check('the asked date is short, day and month', str_contains($asked['status'], 'Return asked on ' . date('j M') . '</b>'), $asked['status']);
check('the buyer\'s note is escaped and keeps its line', str_contains($asked['status'], "Torn &lt;b&gt;here&lt;/b&gt;\nand there") && !str_contains($asked['status'], '<b>here'));
pin('no form while a return is open', '', $asked['form']);
Returns::accept($fresh($a), 1, 7);
$ok = $draw($fresh($a), $sue);
check('accepted: the ok block with the amount and the shop\'s instructions, escaped', str_contains($ok['status'], 'osc-return-status ok') && str_contains($ok['status'], 'we refund 20.00')
    && str_contains($ok['status'], 'Post to &lt;b&gt;Dock 4&lt;/b&gt;') && !str_contains($ok['status'], '<script>x'), $ok['status']);
check('and no Withdraw', !str_contains($ok['status'], 'return_withdraw'));
Returns::refund($fresh($a), 1, 0, [$line($a, 0) => 2], 'Return 1', false, false, 7);
$done = $draw($fresh($a), $sue);
$cn   = \mindstellar\billing\DocumentStore::find((int) ($fresh($a)->returns()[0]->documentId ?? 0));
check('refunded: the done block with the amount and the credit note', $cn !== null && str_contains($done['status'], 'osc-return-status done') && str_contains($done['status'], 'Refunded 20.00')
    && str_contains($done['status'], 'Credit note ' . $cn->number), $done['status']);
$until = (int) ReturnPolicy::of($fresh($a))->until();
check('the form\'s window date is short too, with the year only when it is another', str_contains($done['form'], 'You can ask until ' . date(date('Y', $until) === date('Y') ? 'j M' : 'j M Y', $until) . ','), $done['form']);
check('the form is back for what is left', str_contains($done['form'], 'value="return_request"') && test_html_xpath($done['form'])->query('//select[@name="qty[' . $line($a, 0) . ']"]/option')->length === 1);
$b = $order($sue);
seed_return($b, [$line($b, 1) => 1], 'other', '');
Returns::refuse($fresh($b), 1, "We cannot take <a href=x>mugs</a>\nSorry", 7);
$no = $draw($fresh($b), $sue);
check('refused: the no block with the answer, escaped', str_contains($no['status'], 'osc-return-status no') && str_contains($no['status'], "We cannot take &lt;a href=x&gt;mugs&lt;/a&gt;\nSorry") && !str_contains($no['status'], '<a href=x>'), $no['status']);
$c = $order($sue);
seed_return($c, [$line($c, 1) => 1], 'other', '');
Returns::withdraw($fresh($c), 1);
pin('withdrawn: no block, the form again', ['', true], (static function () use ($draw, $fresh, $c, $sue): array {
    $got = $draw($fresh($c), $sue);

    return [$got['status'], str_contains($got['form'], 'value="return_request"')];
})());
$late = $order($sue);
seed_return($late, [$line($late, 1) => 1], 'other', '');
OrderStore::withMeta($late->getId(), static function (array $meta): array {
    $meta['_shipments'][0]['at'] = '2020-01-01 10:00:00';

    return $meta;
});
$closed = $draw($fresh($late), $sue);
pin('a closed window: the status block stays, no form', [true, ''], [str_contains($closed['status'], 'osc-return-status wait'), $closed['form']]);
$pref(ReturnPolicy::DAYS_PREF, '0');
pin('returns off: an open return keeps its block and Withdraw, a refused one shows nothing', [true, true, '', ''], (static function () use ($draw, $fresh, $late, $b, $sue): array {
    $open = $draw($fresh($late), $sue);

    return [str_contains($open['status'], 'osc-return-status wait'), str_contains($open['status'], 'value="return_withdraw"'), $open['form'], $draw($fresh($b), $sue)['status']];
})());
$pref(ReturnPolicy::DAYS_PREF, '14');

exit(harness_result());
