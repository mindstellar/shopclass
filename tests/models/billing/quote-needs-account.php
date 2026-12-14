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
 * The quote's needs_account flag: a plugin sets it with CartProblems::needAccount(), core sets it for a
 * free guest cart. A guest quote carries the message, a signed-in one never does, and a guest order for
 * such a cart is refused at /lines account_needed with that message and nothing written, through
 * GoodsCheckout, the API and the web post.
 * Usage: php tests/models/billing/quote-needs-account.php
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
use mindstellar\billing\CartPricer;
use mindstellar\billing\event\CartProblems;
use mindstellar\billing\GoodsCheckout;
use mindstellar\database\Connection;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_models_quote_needs_account');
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
    'osclass_installed'       => '1',
    'version'                 => OSCLASS_VERSION,
    'language'                => 'en_US',
    'currency'                => 'USD',
    'billing_enabled'         => '1',
    'billing_currency'        => 'USD',
    'contactEmail'            => 'owner@shop.test',
    'billing_cod_enabled'     => '1',
    'billing_guest_checkout'  => '1',
    'api_enabled'             => '1',
    'rewriteEnabled'          => '0',
    'captchaProvider'         => 'none',
]);
test_record_mail();

$tee   = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$rug   = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Rug', 77.0), ['i_stock' => 100]);
$free  = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Guide', 0.0), ['i_stock' => 100]);
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$rows  = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order")->fetch_row()[0];
$fresh = static fn () => $admin->query("DELETE FROM {$p}t_rate_counter");

const RUG_NOTE = 'Sign in to buy rugs.';
// A plugin that wants an account for any cart over 50, in this process and in the web server's.
$listener = 'Plugins::addHook("cart_problems", static function (\mindstellar\billing\event\CartProblems $e): void {
    if ($e->cartArray()["subtotal"] > 50000000) {
        $e->needAccount(' . var_export(RUG_NOTE, true) . ');
    }
});';
$dir = test_temp_dir('needs-account');
file_put_contents($dir . 'listener.php', '<?php ' . $listener);
require $dir . 'listener.php';

$pricer = new CartPricer();
$quote  = static fn (array $lines, int $user = 0) => $pricer->quote($lines, ['address' => ['country' => 'US', 'state' => 'TX'], 'user_id' => $user]);

harness_section('the flag on the quote');
pin('a guest cart a plugin marks carries its message', RUG_NOTE, $quote([['variant' => $rug, 'qty' => 1]])->needsAccount());
pin('the same cart for a signed-in buyer carries none', null, $quote([['variant' => $rug, 'qty' => 1]], $sue)->needsAccount());
pin('an ordinary guest cart carries none', null, $quote([['variant' => $tee, 'qty' => 1]])->needsAccount());
pin('a free guest cart carries core\'s own message', 'Free orders need an account. Sign in or create one.', $quote([['variant' => $free, 'qty' => 1]])->needsAccount());
pin('a free cart for a signed-in buyer carries none', null, $quote([['variant' => $free, 'qty' => 1]], $sue)->needsAccount());
pin('an empty guest cart carries none', null, $quote([])->needsAccount());

harness_section('needAccount() on its own');
$event = new CartProblems(['subtotal' => 0]);
pin('starts empty', null, $event->accountMessage());
$event->needAccount("  Sign in\nplease ");
$event->needAccount('A later message');
pin('keeps the first message, on one line', 'Sign in please', $event->accountMessage());
$bad = [];
foreach (['', "  \n ", str_repeat('x', CartProblems::MAX_TEXT + 1)] as $text) {
    try {
        (new CartProblems([]))->needAccount($text);
        $bad[] = 'accepted';
    } catch (InvalidArgumentException $e) {
        $bad[] = 'refused';
    }
}
pin('an empty or over-long message is refused', ['refused', 'refused', 'refused'], $bad);

harness_section('a guest order for a marked cart');
$checkout = new GoodsCheckout();
$guest    = Buyer::guest('gail@example.com', '', '');
$place    = static fn (array $lines) => $checkout->placeGuest($guest, '198.51.100.9', $lines, $address, 'standard', 'cod');
$refused  = static function (callable $fn): array {
    try {
        $fn();
    } catch (InvalidException $e) {
        return array_map(static fn (array $x): array => [$x['pointer'], $x['code'], $x['message']], $e->errors());
    }

    return [];
};
$fresh();
$count = $rows();
pin('a plugin\'s cart is refused with its message', [['/lines', 'account_needed', RUG_NOTE]], $refused(static fn () => $place([['variant' => $rug, 'qty' => 1]])));
pin('a free cart is refused with core\'s message', [['/lines', 'account_needed', 'Free orders need an account. Sign in or create one.']], $refused(static fn () => $place([['variant' => $free, 'qty' => 1]])));
pin('nothing is written', $count, $rows());
pin('a signed-in buyer places the same cart', [], $refused(static fn () => $checkout->place($sue, [['variant' => $rug, 'qty' => 1]], $address, 'standard', 'cod')));
$count = $rows();
$fresh();
pin('a guest places an ordinary cart', [], $refused(static fn () => $place([['variant' => $tee, 'qty' => 1]])));
pin('and it is written', $count + 1, $rows());

harness_section('the quote API');
$call = api_admin_caller();
$page = ['Origin' => 'http://localhost', 'X-Shopclass-Token' => (new \mindstellar\apikey\PageTokens())->issueGuest()->token()];
$get  = static fn (int $variant): array => $call('GET', 'cart/quote', null, null, $page, ['lines' => $variant . ':1', 'country' => 'US', 'state' => 'TX'])->body()['data'] ?? [];
pin('a marked guest cart shows the message', ['message' => RUG_NOTE], $get($rug)['needs_account'] ?? 'missing');
pin('a free guest cart shows core\'s message', ['message' => 'Free orders need an account. Sign in or create one.'], $get($free)['needs_account'] ?? 'missing');
pin('an ordinary cart shows null', null, array_key_exists('needs_account', $get($tee)) ? $get($tee)['needs_account'] : 'missing');
$order = ['email' => 'gail@example.com', 'lines' => [['variant' => $rug, 'qty' => 1]], 'address' => $address, 'shipping_method' => 'standard', 'gateway' => 'cod'];
$fresh();
$count = $rows();
$r     = $call('POST', 'guest/orders', $order, null, $page);
pin('the API refuses a marked guest order', [422, '/lines', 'account_needed', $count], [$r->status(), $r->body()['errors'][0]['pointer'] ?? null, $r->body()['errors'][0]['code'] ?? null, $rows()]);

harness_section('the web post');
$site = test_site_server($dir . 'listener.php');
$web  = static function (array $lines) use ($site, $address): array {
    $form = ['page' => 'billing', 'action' => 'guest_checkout', 'email' => 'gail@example.com', 'order' => json_encode(['lines' => $lines, 'address' => $address, 'shipping_method' => 'standard', 'gateway' => 'cod'])] + test_csrf_fields();
    $got  = $site('/index.php', $form);
    $json = (array) json_decode($got['body'], true);

    return [$got['status'], $json['errors'][0]['pointer'] ?? null, $json['errors'][0]['code'] ?? null, $json['errors'][0]['message'] ?? null];
};
$fresh();
$count = $rows();
pin('a marked cart is refused', [422, '/lines', 'account_needed', RUG_NOTE], $web([['variant' => $rug, 'qty' => 1]]));
pin('a free cart is refused', [422, '/lines', 'account_needed', 'Free orders need an account. Sign in or create one.'], $web([['variant' => $free, 'qty' => 1]]));
pin('nothing is written', $count, $rows());
pin('an ordinary cart is placed', 201, $web([['variant' => $tee, 'qty' => 1]])[0]);

exit(harness_result());
