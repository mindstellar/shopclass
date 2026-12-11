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
 * Return mails: the shop hears of a request, the buyer of an accept or a refusal, each once,
 * escaped, retried when the send fails, and nothing goes before the commit or on a withdraw or refund.
 * Usage: php tests/unit/billing/return-mails.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\boot\CoreServices;
use mindstellar\database\Db;

$admin = api_admin_boot('osc_billing_return_mails');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', 'contactEmail' => 'owner@shop.test', ReturnPolicy::DAYS_PREF => '14', ReturnPolicy::NOTE_PREF => "Post it to <b>1 Main St</b>.\nKeep the receipt."] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();

$m = static fn (float $units): int => (int) round($units * 1_000_000);
/** A paid, shipped order of three tees and a mug; a guest's when $user is 0. */
$order = static function (int $user = -1) use ($sue, $m): Order {
    $o = OrderStore::create($user < 0 ? $sue : $user, 'offline', $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug', '_buyer' => ['email' => 'buyer@example.test', 'name' => 'Buyer']]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee <i>', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');
    TestMailer::$sent = [];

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
$fresh  = static fn (Order $o): Order => OrderStore::find($o->getId());
$mails  = static function (): array {
    $out              = TestMailer::$sent;
    TestMailer::$sent = [];

    return $out;
};
$queued = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'billing.order_mail'")->fetch_row()[0];
$tee    = 'Tee <i>';
$hostile = "Torn <script>alert(1)</script> & \"bad\"\nSecond line";

harness_section('a request tells the shop once');
$a = $order();
Returns::request($a, [$line($a, $tee) => 2, $line($a, 'Mug') => 1], 'damaged', $hostile);
$sent = $mails();
pin('one mail, to the shop address', ['owner@shop.test'], array_column($sent, 'to'));
$body = $sent[0]['body'] ?? '';
check('the subject names the order', str_contains($sent[0]['subject'] ?? '', Receipts::number($a)));
check('the lines with their units, escaped', str_contains($body, 'Tee &lt;i&gt; &times; 2') && str_contains($body, 'Mug &times; 1'));
check('the reason', str_contains($body, 'Damaged or faulty'));
check('the note is escaped and keeps its line break', str_contains($body, 'Torn &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;bad&quot;<br') && !str_contains($body, '<script>'));
check('the buyer is named', str_contains($body, 'Buyer') && str_contains($body, 'buyer@example.test'));
check('it links to the admin order', str_contains($body, 'page=billing') && str_contains($body, 'id=' . $a->getId()));
Receipts::onReturnRequested(new mindstellar\billing\event\ReturnRequested($a->getId(), $sue, 1));
pin('a replayed event sends nothing more', [], $mails());

harness_section('accept tells the buyer, with the shop\'s instructions');
Returns::accept($fresh($a), 1, 7);
$sent = $mails();
pin('one mail, to the buyer', ['buyer@example.test'], array_column($sent, 'to'));
$body = $sent[0]['body'] ?? '';
check('the accepted subject', str_contains($sent[0]['subject'] ?? '', 'was accepted') && str_contains($sent[0]['subject'], Receipts::number($a)));
check('the lines', str_contains($body, 'Tee &lt;i&gt; &times; 2'));
check('the instructions escaped, line break kept', str_contains($body, 'Post it to &lt;b&gt;1 Main St&lt;/b&gt;.<br') && str_contains($body, 'Keep the receipt.') && !str_contains($body, '<b>1 Main St'));
check('it says the refund follows the arrival', str_contains($body, 'refund you when the items arrive'));
check('an account\'s link is the order page with no key', str_contains($body, osc_esc_html(osc_billing_order_url($a->getId()))) && !str_contains($body, 'key='));
check('the note is not in the buyer\'s mail', !str_contains($body, 'Torn'));
CoreServices::dispatcher()->dispatch(new mindstellar\billing\event\ReturnDecided($a->getId(), $sue, 1, 'accepted'));
pin('a replayed event sends nothing more', [], $mails());

harness_section('a refusal sends the answer, not the accepted mail');
$b = $order();
Returns::request($b, [$line($b, $tee) => 1], 'other', '');
$mails();
Returns::refuse($fresh($b), 1, "Not <u>ours</u>.\nSorry.", 7);
$sent = $mails();
pin('one mail, to the buyer', ['buyer@example.test'], array_column($sent, 'to'));
$body = $sent[0]['body'] ?? '';
check('the refused subject, not accepted', str_contains($sent[0]['subject'] ?? '', 'was refused') && !str_contains($sent[0]['subject'], 'accepted'));
check('the answer escaped, line break kept', str_contains($body, 'Not &lt;u&gt;ours&lt;/u&gt;.<br') && str_contains($body, 'Sorry.') && !str_contains($body, '<u>'));
check('no instructions in it', !str_contains($body, 'Keep the receipt'));

harness_section('an accepted return the shop then refuses');
$c = $order();
Returns::request($c, [$line($c, $tee) => 1], 'other', '');
Returns::accept($fresh($c), 1, 7);
$mails();
Returns::refuse($fresh($c), 1, 'It never came back.', 7);
$sent = $mails();
check('the buyer gets the refused mail', count($sent) === 1 && str_contains($sent[0]['subject'], 'was refused') && str_contains($sent[0]['body'], 'It never came back.'));

harness_section('a withdrawn return sends nothing');
$d = $order();
Returns::request($d, [$line($d, 'Mug') => 1], 'other', '');
$mails();
Returns::withdraw($fresh($d), 1);
pin('no mail', [], $mails());
pin('no job waits', 0, $queued());

harness_section('a guest\'s link opens the order');
$g = $order(0);
Returns::request($g, [$line($g, 'Mug') => 1], 'wrong_item', '');
$mails();
Returns::accept($fresh($g), 1, 7);
$sent = $mails();
pin('to the buyer', ['buyer@example.test'], array_column($sent, 'to'));
preg_match('~href="([^"]*key=([^"&]+)[^"]*)"~', $sent[0]['body'] ?? '', $found);
$key = isset($found[2]) ? html_entity_decode(urldecode($found[2])) : '';
check('the mail carries a key', $key !== '');
check('which lets the holder act on the order', OrderAccess::of($fresh($g), 0, false, $key)->canAct());
check('and no other order', !OrderAccess::of($fresh($a), 0, false, $key)->canAct());

harness_section('a failed send is queued and sent once');
$e = $order();
Returns::request($e, [$line($e, 'Mug') => 1], 'other', '');
$mails();
TestMailer::$down = true;
Returns::accept($fresh($e), 1, 7);
TestMailer::$down = false;
pin('nothing went and one job waits under the return\'s key', [[], 1], [$mails(), (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_unique = 'order:" . $e->getId() . ":return:1:return_accepted'")->fetch_row()[0]]);
pin('the retry sends it', true, Receipts::sendReturnMail('return_accepted', $e->getId(), 1));
pin('to the buyer', ['buyer@example.test'], array_column($mails(), 'to'));
pin('and once only', [true, []], [Receipts::sendReturnMail('return_accepted', $e->getId(), 1), $mails()]);
pin('an unknown return, order or kind is nothing to send', [true, true, true], [Receipts::sendReturnMail('return_accepted', $e->getId(), 9), Receipts::sendReturnMail('return_accepted', 999999, 1), Receipts::sendReturnMail('return_bogus', $e->getId(), 1)]);
pin('a mail for a move that never happened is nothing to send', [true, []], [Receipts::sendReturnMail('return_refused', $e->getId(), 1), $mails()]);

harness_section('two senders of one mail');
$f = $order();
Returns::request($f, [$line($f, 'Mug') => 1], 'other', '');
Returns::accept($fresh($f), 1, 7);
$mails();
Billing::refundPart($fresh($f), 0, [], '', false, false);
$mails();
OrderStore::withMeta($f->getId(), static function (array $meta): array {
    unset($meta['_mail_returns']);

    return $meta;
});
$inner = null;
TestMailer::$during = static function () use ($f, &$inner): void {
    $inner = Receipts::sendReturnMail('return_accepted', $f->getId(), 1);
};
pin('the first sender mails', true, Receipts::sendReturnMail('return_accepted', $f->getId(), 1));
pin('the second finds it taken and mails nothing', [true, ['buyer@example.test']], [$inner, array_column($mails(), 'to')]);

harness_section('a rolled-back request sends nothing');
$h      = $order();
$before = $queued();
try {
    Db::transaction(static function () use ($h, $line): void {
        Returns::request($h, [$line($h, 'Mug') => 1], 'other', '');
        throw new RuntimeException('rolled back');
    });
} catch (RuntimeException) {
}
pin('no mail, no job', [[], 0], [$mails(), $queued() - $before]);

harness_section('a return refund sends the part-refund mail, once, and no return mail');
$r = $order();
Returns::request($r, [$line($r, $tee) => 1], 'damaged', '');
Returns::accept($fresh($r), 1, 7);
$mails();
Returns::refund($fresh($r), 1, 0, [$line($r, $tee) => 1], 'Return 1: damaged', false, false, 7);
$sent = $mails();
pin('one mail', 1, count($sent));
check('the part-refund mail to the buyer', ($sent[0]['to'] ?? '') === 'buyer@example.test' && str_contains($sent[0]['subject'] ?? '', 'Part of your order') && str_contains($sent[0]['subject'], 'was refunded'));
check('not a return mail', !str_contains((string) ($sent[0]['subject'] ?? ''), 'return'));

harness_section('the email_return_* filters change title and body');
osc_add_filter('email_return_accepted_title', static fn ($t) => 'Hello! ' . $t);
osc_add_filter('email_return_accepted_description', static fn ($t) => $t . '<p>Filtered tail</p>');
osc_add_filter('email_return_asked_title_after', static fn ($t) => $t . ' [asked]');
osc_add_filter('email_return_refused_description_after', static fn ($t) => $t . '<p>After tail</p>');
$i = $order();
Returns::request($i, [$line($i, 'Mug') => 1], 'other', '');
$asked = $mails();
Returns::accept($fresh($i), 1, 7);
$accepted = $mails();
$j = $order();
Returns::request($j, [$line($j, 'Mug') => 1], 'other', '');
$mails();
Returns::refuse($fresh($j), 1, 'No.', 7);
$refused = $mails();
check('the asked title', str_ends_with($asked[0]['subject'] ?? '', '[asked]'));
check('the accepted title and body', str_starts_with($accepted[0]['subject'] ?? '', 'Hello! ') && str_contains($accepted[0]['body'] ?? '', 'Filtered tail'));
check('the refused body after', str_contains($refused[0]['body'] ?? '', 'After tail'));

exit(harness_result());
