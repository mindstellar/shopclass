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
 * `POST guest/orders` end to end through Kernel::handle(): any caller places a guest order and
 * gets its key, no captcha is asked, the guest limits refuse and fail closed, and a repeated
 * Idempotency-Key answers the first order without its answer being stored.
 * Usage: php tests/models/api/api-guest-order-place.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

use mindstellar\api\Response;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\PageTokens;
use mindstellar\apikey\Scopes;
use mindstellar\billing\GuestOrders;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\listing\VariantStore;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_api_guest_order_place');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$tom = seed_user($admin, 'tom', 'tom@example.test');
$set = static function (array $values): void {
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$set([
    'enabled_users'                => '1',
    'language'                     => 'en_US',
    'currency'                     => 'USD',
    'billing_currency'             => 'USD',
    'contactEmail'                 => 'owner@shop.test',
    'billing_offline_enabled'      => '1',
    'billing_offline_instructions' => 'Pay to account 123',
    'billing_cod_enabled'          => '1',
    'billing_guest_checkout'       => '1',
    'api_enabled'                  => '1',
    'rewriteEnabled'               => '0',
    // A captcha is set for the web forms; the API asks none.
    'captchaProvider'              => 'recaptcha',
    'recaptchaPubKey'              => 'site-key',
    'recaptchaPrivKey'             => 'secret-key',
]);
test_record_mail();
PaymentGatewayRegistry::getInstance()->register(new TestPayGateway('card', 'Card'));

$tee     = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 1000]);
$guide   = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Guide', 0.0), ['i_stock' => 10]);
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$rows    = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order")->fetch_row()[0];
$fresh   = static fn () => $admin->query("DELETE FROM {$p}t_rate_counter");

$keys   = new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock());
$tomKey = $keys->create('key', 'tom', [Scopes::PUBLIC_READ, 'orders:read', 'orders:write'], KeyOwner::user($tom))->token();
$public = $keys->create('public', 'site', [Scopes::PUBLIC_READ], KeyOwner::admin(api_admin_seed_admin($admin, 'boss')))->token();
$page   = ['Origin' => 'http://localhost', PageTokens::HEADER => (new PageTokens())->issueGuest()->token()];
$call   = api_admin_caller();

/** Ask the verifier and count it, so a captcha asked by the API would show. */
final class ApiCaptchaProbe
{
    public static int $calls = 0;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        self::$calls++;

        return false;
    }
}
stream_wrapper_unregister('https');
stream_wrapper_register('https', ApiCaptchaProbe::class);

/** POST guest/orders as $as (null: no credential; a string: a token; an array: headers). */
$place = static function (array $over = [], string|array|null $as = null, array $headers = []) use ($call, $tee, $address): Response {
    $body = $over + ['email' => 'gail@example.com', 'lines' => [['variant' => $tee, 'qty' => 1]], 'address' => $address, 'shipping_method' => 'standard', 'gateway' => 'cod'];

    return $call('POST', 'guest/orders', $body, is_string($as) ? $as : null, (is_array($as) ? $as : []) + $headers);
};
/** The first error of a refusal: [status, pointer or problem code]. */
$why = static function (Response $r): array {
    $body = $r->body();

    return [$r->status(), $body['errors'][0]['pointer'] ?? $body['code'] ?? null, $body['errors'][0]['code'] ?? null];
};

harness_section('any caller places a guest order');
$fresh();
TestMailer::$sent = [];
$r     = $place(['email' => 'Gail@Example.com']);
$data  = $r->body()['data'] ?? [];
$order = OrderStore::find((int) ($data['id'] ?? 0));
pin('no credential: 201 with the order', [201, true], [$r->status(), $order !== null]);
pin('it matches the schema', [], api_admin_schema_errors('GuestOrderPlaced', $r));
pin('a guest order under the typed e-mail, lower-cased', [0, 'gail@example.com'], [$order?->getUserId(), $order?->buyerEmail()]);
pin('Location names its guest route', 'http://localhost/api/v1/guest/orders/' . $order?->getId(), $r->header('Location'));
$key = (string) ($r->body()['key'] ?? '');
pin('the answer\'s key opens it on the guest route', [200, $order?->getId()], (static function () use ($call, $order, $key, $public): array {
    $read = $call('GET', 'guest/orders/' . $order?->getId(), null, $public, [], ['key' => $key]);

    return [$read->status(), $read->body()['data']['id'] ?? null];
})());
parse_str((string) parse_url((string) ($r->body()['order_url'] ?? ''), PHP_URL_QUERY), $q);
pin('order_url is the order page with a key that opens it', ['guest_order', (string) $order?->getId(), true], [$q['action'] ?? '', $q['id'] ?? '', OrderLink::opens($order, (string) ($q['key'] ?? ''))]);
pin('the answer is never stored or passed on', ['private, no-store', 'no-referrer', 'noindex'], [$r->header('Cache-Control'), $r->header('Referrer-Policy'), $r->header('X-Robots-Tag')]);
pin('the placed mail goes to the typed e-mail', true, in_array('gail@example.com', array_column(TestMailer::$sent, 'to'), true));
pin('no captcha is asked though one is set', [true, 0], [osc_captcha_enabled(), ApiCaptchaProbe::$calls]);

$viaPage   = $place(['email' => 'paula@example.com'], $page);
$viaPublic = $place(['email' => 'pete@example.com'], $public);
$viaUser   = $place(['email' => 'tina@example.com'], $tomKey);
pin('a guest page token and a public key place one too', [201, 201], [$viaPage->status(), $viaPublic->status()]);
pin('a signed-in caller places a guest order, not one of its own', [201, 0], [$viaUser->status(), OrderStore::find((int) ($viaUser->body()['data']['id'] ?? 0))?->getUserId()]);

harness_section('refused, nothing written');
$fresh();
$count = $rows();
$set(['billing_guest_checkout' => '0']);
pin('guest checkout off: 403', [403, 'feature_disabled', null], $why($place(['email' => 'off@example.com'])));
$set(['billing_guest_checkout' => '1']);
pin('no e-mail', [422, '/email', 'required'], $why($call('POST', 'guest/orders', ['lines' => [['variant' => $tee, 'qty' => 1]], 'address' => $address, 'gateway' => 'cod'])));
pin('a malformed e-mail', [422, '/email', 'invalid'], $why($place(['email' => 'not-an-email'])));
pin('a saved address', [422, '/address/id', 'unknown'], $why($place(['address' => ['id' => 'a1'] + $address])));
pin('saving the address', [422, '/address/save', 'unknown'], $why($place(['address' => ['save' => true] + $address])));
pin('a free cart', [422, '/lines', 'account_needed'], $why($place(['lines' => [['variant' => $guide, 'qty' => 1]]])));
pin('a gateway that does not serve guests', [422, '/gateway', 'unavailable'], $why($place(['gateway' => 'card'])));
pin('none of them wrote an order', $count, $rows());

$fresh();
$bank  = $place(['email' => 'bea@example.com', 'gateway' => 'offline']);
$count = $rows();
$again = $place(['email' => 'BEA@Example.COM', 'gateway' => 'offline']);
pin('a second bank transfer order for the e-mail in another letter case', [422, '/gateway', 'too_many_open'], $why($again));
pin('and nothing is written', $count, $rows());

harness_section('the limits');
$fresh();
$results = [];
for ($i = 1; $i <= GuestOrders::PER_ADDRESS + 1; $i++) {
    $results[] = $place(['email' => 'buyer' . $i . '@example.com'])->status();
}
pin('10 orders from one address pass, the 11th is a 429', array_merge(array_fill(0, 10, 201), [429]), $results);
$fresh();
$count   = $rows();
$results = [];
foreach (['Anna@Example.com', 'anna@example.com', 'ANNA@EXAMPLE.COM', 'anna@Example.COM'] as $email) {
    $results[] = $place(['email' => $email]);
}
pin('three for one e-mail in any letter case pass, the 4th is a 429', [201, 201, 201, 429], array_map(static fn (Response $r): int => $r->status(), $results));
pin('with Retry-After, and the 4th wrote nothing', [true, $count + 3], [(int) $results[3]->header('Retry-After') > 0, $rows()]);
$fresh();
$tries = [];
for ($i = 1; $i <= GuestOrders::ATTEMPTS + 1; $i++) {
    $tries[] = $place(['email' => 'not-an-email'])->status();
}
pin('every try counts, a refused one too: the 31st is a 429', array_merge(array_fill(0, 30, 422), [429]), $tries);
$fresh();
$count = $rows();
$admin->query("RENAME TABLE {$p}t_rate_counter TO {$p}t_rate_counter_away");
$down = $place(['email' => 'dana@example.com']);
$admin->query("RENAME TABLE {$p}t_rate_counter_away TO {$p}t_rate_counter");
pin('a counter that cannot be reached refuses, and nothing is written', [429, $count], [$down->status(), $rows()]);

harness_section('a repeated Idempotency-Key');
$fresh();
TestMailer::$sent = [];
$count  = $rows();
$header = ['Idempotency-Key' => 'checkout-7f3a-b91c2d4e'];
$first  = $place(['email' => 'rita@example.com'], $public, $header);
$second = $place(['email' => 'rita@example.com'], $public, $header);
$id     = (int) ($first->body()['data']['id'] ?? 0);
$theOrder = OrderStore::find($id);
pin('answers 201 with the same order', [201, 201, $id], [$first->status(), $second->status(), (int) ($second->body()['data']['id'] ?? 0)]);
pin('with a key that opens it', true, $theOrder !== null && OrderLink::opens($theOrder, (string) ($second->body()['key'] ?? '')));
pin('one order row and one placed mail', [$count + 1, 1], [$rows(), count(array_filter(TestMailer::$sent, static fn (array $m): bool => $m['to'] === 'rita@example.com'))]);
$stored = (string) $admin->query("SELECT GROUP_CONCAT(s_value) FROM {$p}t_key_value WHERE s_group = 'api_idempotency'")->fetch_row()[0];
pin('nothing of the answer is in the idempotency table', [false, false], [str_contains($stored, (string) ($first->body()['key'] ?? 'no key')), str_contains($stored, 'order_url')]);
$count = $rows();
$short = $place(['email' => 'rita@example.com'], $public, ['Idempotency-Key' => 'checkout-1']);
pin('a key under 16 characters is refused, since a repeat hands back the order key', [400, 'invalid_header', $count], [$short->status(), $short->body()['code'] ?? null, $rows()]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
