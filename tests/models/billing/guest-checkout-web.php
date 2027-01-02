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
 * The web checkout post for a guest, through index.php over HTTP: what it answers, the order of
 * its checks (POST, CSRF, setting, tries, e-mail, captcha), the request id that answers a repeat,
 * tries counted together with the API door, and the same order from both doors for one input.
 * Usage: php tests/models/billing/guest-checkout-web.php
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

use mindstellar\billing\GuestOrders;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\database\Connection;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_models_guest_checkout_web');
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
$set = static function (array $values): void {
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$set([
    'osclass_installed'            => '1',
    'version'                      => OSCLASS_VERSION,
    'language'                     => 'en_US',
    'currency'                     => 'USD',
    'billing_enabled'              => '1',
    'billing_currency'             => 'USD',
    'contactEmail'                 => 'owner@shop.test',
    'billing_offline_enabled'      => '1',
    'billing_offline_instructions' => 'Pay to account 123',
    'billing_cod_enabled'          => '1',
    'billing_guest_checkout'       => '1',
    'api_enabled'                  => '1',
    'rewriteEnabled'               => '0',
    'captchaProvider'              => 'none',
]);
test_record_mail();

$tee     = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 1000]);
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$rows    = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order")->fetch_row()[0];
$fresh   = static fn () => $admin->query("DELETE FROM {$p}t_rate_counter");

// Each request asks this captcha verifier instead of Google's: the answer "right" passes, and every call is counted.
$dir      = test_temp_dir('guest-web');
$verifier = $dir . 'captcha-calls';
file_put_contents($dir . 'setup.php', '<?php
final class GuestWebCaptcha
{
    /** @var resource|null */
    public $context;

    private string $body = "";

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        file_put_contents(' . var_export($verifier, true) . ', "call\n", FILE_APPEND);
        parse_str((string) (stream_context_get_options($this->context)["http"]["content"] ?? ""), $sent);
        $this->body = (string) json_encode(array("success" => ($sent["response"] ?? "") === "right"));

        return true;
    }

    public function stream_read(int $count): string
    {
        $part       = substr($this->body, 0, $count);
        $this->body = substr($this->body, $count);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->body === "";
    }

    public function stream_stat(): array
    {
        return array();
    }
}
stream_wrapper_unregister("https");
stream_wrapper_register("https", "GuestWebCaptcha");
');
$site = test_site_server($dir . 'setup.php');
$calls = static fn (): int => is_file($verifier) ? count(file($verifier) ?: []) : 0;
$api   = api_admin_caller();

/** One checkout post; $fields replace the defaults, null drops one. */
$post = static function (array $fields = [], array $headers = []) use ($site, $tee, $address): array {
    $order = ['lines' => [['variant' => $tee, 'qty' => 1]], 'address' => $address, 'shipping_method' => 'standard', 'gateway' => 'cod'];
    $form  = array_filter($fields + ['page' => 'billing', 'action' => 'guest_checkout', 'email' => 'gail@example.com', 'order' => json_encode($order)] + test_csrf_fields(), static fn ($v): bool => $v !== null);
    $got   = $site('/index.php', $form, $headers);
    $got['json'] = (array) json_decode($got['body'], true);

    return $got;
};
/** [status, first error pointer, its code]. */
$why = static fn (array $r): array => [$r['status'], $r['json']['errors'][0]['pointer'] ?? null, $r['json']['errors'][0]['code'] ?? null];

harness_section('a guest places an order');
$fresh();
$count = $rows();
$r     = $post(['email' => 'Gail@Example.com', 'request_id' => 'web-1-5e8a0c3f2b17']);
$id    = (int) ($r['json']['order']['id'] ?? 0);
$order = OrderStore::find($id);
pin('a good post answers 201 with the order', [201, true, 0, 'gail@example.com'], [$r['status'], $order !== null, $order?->getUserId(), $order?->buyerEmail()]);
pin('its number and how to go on', [$order === null ? '' : \mindstellar\billing\Receipts::number($order), 'html'], [$r['json']['order']['number'] ?? null, $r['json']['next']['kind'] ?? null]);
pin('the answer is never stored or passed on', ['private, no-store', 'no-referrer', 'noindex', 'application/json'], [$r['headers']['cache-control'] ?? '', $r['headers']['referrer-policy'] ?? '', $r['headers']['x-robots-tag'] ?? '', strtok($r['headers']['content-type'] ?? '', ';')]);
$url  = (string) ($r['json']['order_url'] ?? '');
$page = $site((string) preg_replace('#^https?://[^/]+#', '', $url));
pin('order_url opens the order page', [200, true], [$page['status'], str_contains($page['body'], 'gail@example.com')]);
$again = $post(['email' => 'gail@example.com', 'request_id' => 'web-1-5e8a0c3f2b17']);
pin('the same request_id again answers the same order and places nothing', [201, $id, $count + 1], [$again['status'], (int) ($again['json']['order']['id'] ?? 0), $rows()]);

harness_section('refused, nothing written');
$fresh();
$count = $rows();
$get   = $site('/index.php?page=billing&action=guest_checkout');
pin('a GET', 405, $get['status']);
pin('no CSRF token: 403', [403, '', 'csrf'], $why($post(['CSRFName' => null, 'CSRFToken' => null])));
pin('a wrong CSRF token: 403', [403, '', 'csrf'], $why($post(test_csrf_fields_for('bad'))));
pin('a good token sent from another site: 403', [403, '', 'csrf'], $why($post([], ['Sec-Fetch-Site' => 'cross-site'])));
pin('and with another site\'s Origin: 403', [403, '', 'csrf'], $why($post([], ['Origin' => 'https://evil.example'])));
$set(['billing_guest_checkout' => '0']);
pin('the setting off: 403', [403, '', 'guest_off'], $why($post()));
$set(['billing_guest_checkout' => '1']);
pin('a malformed order', [422, '/order', 'invalid'], $why($post(['order' => '{"lines":'])));
pin('an order with a line that is not one', [422, '/order', 'invalid'], $why($post(['order' => json_encode(['lines' => [['variant' => 'x', 'qty' => 1]], 'address' => $address])])));
pin('a request_id over 64 characters', [422, '/request_id', 'maxLength'], $why($post(['request_id' => str_repeat('r', 65)])));
pin('a request_id under 16, as a repeat hands back the order key', [422, '/request_id', 'minLength'], $why($post(['request_id' => 'web-1'])));
pin('none of them wrote an order', $count, $rows());

harness_section('the captcha');
$fresh();
$set(['captchaProvider' => 'recaptcha', 'recaptchaPubKey' => 'site-key', 'recaptchaPrivKey' => 'secret-key']);
$count  = $rows();
$before = $calls();
pin('a wrong answer is refused at /captcha', [422, '/captcha', 'required'], $why($post(['g-recaptcha-response' => 'wrong'])));
pin('after asking the verifier once, writing nothing', [$before + 1, $count], [$calls(), $rows()]);
pin('no answer is refused too', [422, '/captcha', 'required'], $why($post()));
$before = $calls();
pin('a bad e-mail is answered first and spends no captcha check', [[422, '/contact/email', 'invalid'], $before], [$why($post(['email' => 'not-an-email', 'g-recaptcha-response' => 'right'])), $calls()]);
pin('a right answer places the order', 201, $post(['email' => 'cap@example.com', 'g-recaptcha-response' => 'right'])['status']);
$set(['captchaProvider' => 'none']);
$before = $calls();
pin('with no provider set no captcha is asked', [201, $before], [$post(['email' => 'nocap@example.com'])['status'], $calls()]);

harness_section('tries per address, on both doors');
$fresh();
$from  = ['X-Test-Ip' => '192.0.2.70'];
$tries = [];
for ($i = 1; $i <= 20; $i++) {
    $tries[] = $api('POST', 'guest/orders', ['email' => 'not-an-email', 'lines' => [['variant' => $tee, 'qty' => 1]], 'address' => $address, 'gateway' => 'cod'])->status();
}
for ($i = 1; $i <= 10; $i++) {
    $tries[] = $post(['email' => 'not-an-email'], $from)['status'];
}
pin('20 tries on the API and 10 on the web pass the limit', array_fill(0, GuestOrders::ATTEMPTS, 422), $tries);
$last = $post(['email' => 'late@example.com'], $from);
pin('the 31st, on the web, is a 429 with Retry-After', [429, true, true], [$last['status'], (int) ($last['headers']['retry-after'] ?? 0) > 0, ($last['json']['detail'] ?? '') !== '']);
pin('another address still places', 201, $post(['email' => 'early@example.com'], ['X-Test-Ip' => '192.0.2.71'])['status']);

harness_section('both doors place the same order');
$fresh();
TestMailer::$sent = [];
test_site_mails_clear();
$input = ['lines' => [['variant' => $tee, 'qty' => 2]], 'address' => $address, 'shipping_method' => 'standard', 'gateway' => 'offline', 'note' => 'Leave at the door'];
$viaApi = OrderStore::find((int) ($api('POST', 'guest/orders', ['email' => 'api@example.com'] + $input)->body()['data']['id'] ?? 0));
$viaWeb = OrderStore::find((int) ($post(['email' => 'web@example.com', 'order' => json_encode($input)])['json']['order']['id'] ?? 0));
/** What an order is, without its id, dates, stock row ids and e-mail. */
$shape = static function (?Order $o, string $email): array {
    if ($o === null) {
        return [];
    }
    $lines = array_map(static fn (array $l): array => array_diff_key($l, ['id' => 1, 'pk_i_id' => 1, 'fk_i_order_id' => 1, 'order_id' => 1]), OrderLineStore::ofOrder($o->getId()));
    $meta  = array_diff_key($o->getMeta(), array_flip(['_mail_placed', '_mail_admin']));
    $meta['_stock_taken'] = array_values((array) ($meta['_stock_taken'] ?? []));
    $meta['_buyer']['email'] = str_replace($email, 'EMAIL', (string) $meta['_buyer']['email']);

    return [$o->getUserId(), $o->getGateway(), $o->getStatus(), $o->getAmount(), $o->getCurrency(), $lines, $meta, array_map(static fn (array $h): array => [$h['from'], $h['to'], $h['by']], $o->history())];
};
pin('same lines, totals, buyer, meta and history', $shape($viaApi, 'api@example.com'), $shape($viaWeb, 'web@example.com'));
$mails = static function (array $sent, string $email, ?Order $o): array {
    $number = $o === null ? '' : \mindstellar\billing\Receipts::number($o);

    return array_map(static fn (array $m): array => [str_replace($email, 'EMAIL', $m['to']), str_replace($number, 'N', $m['subject'])], $sent);
};
pin('and the same mails', $mails(TestMailer::$sent, 'api@example.com', $viaApi), $mails(test_site_mails(), 'web@example.com', $viaWeb));
check('which are mails at all', count(TestMailer::$sent) >= 2);
check('the order key opens each', $viaApi !== null && $viaWeb !== null && OrderLink::key($viaApi) !== '' && OrderLink::key($viaWeb) !== '');

exit(harness_result());
