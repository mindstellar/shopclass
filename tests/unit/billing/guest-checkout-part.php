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
 * osc_billing_guest_checkout_enabled() and the guest checkout fields a theme places: printed for a guest
 * with the setting on, nothing when it is off or someone is signed in, the security check only with
 * a provider, each piece apart, the style once and the script enqueued.
 *
 * DB-free.  Usage: php tests/unit/billing/guest-checkout-part.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$child = getenv('OSC_GUEST_PART_CHILD') === '1';
foreach (['site_mode' => 'shop', 'billing_enabled' => '1', 'billing_guest_checkout' => '1', 'enabled_users' => '1', 'enabled_user_registration' => '1'] as $name => $value) {
    osc_set_preference($name, $value);
}
if (!$child) {
    osc_set_preference('turnstileSiteKey', 'site-key');
    osc_set_preference('turnstileSecretKey', 'secret-key');
}
$_SERVER['REQUEST_URI'] = '/index.php?page=custom&route=shop-checkout';
Params::init();

$render = static function (array $opts = []): string {
    ob_start();
    osc_billing_guest_checkout_fields($opts);

    return (string) ob_get_clean();
};

if ($child) {
    // The captcha provider is read once per request, so the site with none runs in its own process.
    echo json_encode($render());
    exit(0);
}

harness_section('who gets the fields');
osc_set_preference('billing_guest_checkout', '0');
pin('setting off: not a guest checkout', false, osc_billing_guest_checkout_enabled());
pin('setting off: nothing printed', '', $render());
osc_set_preference('billing_guest_checkout', '1');
osc_set_preference('site_mode', 'classifieds');
pin('not a shop: nothing printed', '', $render());
osc_set_preference('site_mode', 'shop');
test_sign_in_user(['pk_i_id' => '7']);
pin('signed in: not a guest checkout', false, osc_billing_guest_checkout_enabled());
pin('signed in: nothing printed', '', $render());
test_sign_in_user(null);
pin('a guest with the setting on: a guest checkout', true, osc_billing_guest_checkout_enabled());

harness_section('everything in one place');
Scripts::getInstance()->queue = [];
$all = $render();
check('the style comes with the first fields', str_contains($all, '<style>') && str_contains($all, '.osc-guest-checkout{'));
check('the post address is core\'s guest checkout', str_contains($all, 'data-url="' . osc_esc_html(osc_core_url('billing_guest_checkout')) . '"'));
check('the sign-in line comes back to this page', str_contains($all, 'class="osc-guest-checkout-signin"')
    && str_contains($all, 'href="' . osc_esc_html(osc_user_login_url('/index.php?page=custom&route=shop-checkout')) . '"'));
check('the E-mail field with its help', str_contains($all, 'type="email" name="email"') && str_contains($all, 'No account needed.'));
check('the account notice, hidden until a quote asks', (bool) preg_match('/<div class="osc-guest-checkout-notice" data-guest-account role="status" hidden>/', $all));
check('with Create an account', str_contains($all, osc_esc_html(osc_register_account_url('/index.php?page=custom&route=shop-checkout'))));
check('the security check for checkout', str_contains($all, 'data-guest-captcha') && str_contains($all, 'class="cf-turnstile"') && str_contains($all, 'data-action="checkout"'));
pin('the script is enqueued, not printed', [0, ['osc-guest-checkout']], [substr_count($all, 'guest-checkout.js'), array_values(Scripts::getInstance()->queue)]);
check('the words for the script', str_contains($all, 'data-email-bad="Enter a valid e-mail address."') && str_contains($all, 'data-bank-off="'));
check('no HTML comment', !str_contains($all, '<!--'));

harness_section('pieces apart');
$signin  = $render(['part' => 'signin']);
$email   = $render(['part' => 'email']);
$notice  = $render(['part' => 'notice', 'return' => '/cart"><b>']);
check('signin: the sign-in line only', str_contains($signin, 'osc-guest-checkout-signin') && !str_contains($signin, 'name="email"') && !str_contains($signin, 'data-guest-account'));
check('email: the field only', str_contains($email, 'name="email"') && !str_contains($email, 'osc-guest-checkout-signin') && !str_contains($email, 'data-guest-captcha'));
check('notice: the account notice and the security check only', str_contains($notice, 'data-guest-account') && str_contains($notice, 'data-guest-captcha') && !str_contains($notice, 'name="email"'));
check('each piece carries the words', str_contains($signin, 'data-url=') && str_contains($email, 'data-url=') && str_contains($notice, 'data-url='));
pin('the style is not printed again', 0, substr_count($signin . $email . $notice, '<style'));
check('a return that is not a page here is dropped', str_contains($notice, 'href="' . osc_esc_html(osc_user_login_url()) . '"') && !str_contains($notice, '<b>'));
foreach (['https://evil.test/x', '//evil.test/x'] as $offsite) {
    $away = $render(['return' => $offsite]);
    check('an off-site return ' . $offsite . ' gives the plain sign-in and sign-up links', str_contains($away, 'href="' . osc_esc_html(osc_user_login_url()) . '"')
        && str_contains($away, 'href="' . osc_esc_html(osc_register_account_url()) . '"') && !str_contains($away, 'evil.test'));
}
pin('an unknown piece prints nothing', '', $render(['part' => 'summary']));
pin('the old confirm piece prints nothing', '', $render(['part' => 'confirm']));

harness_section('no captcha provider');
$out  = [];
$code = 0;
putenv('OSC_GUEST_PART_CHILD=1');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $out, $code);
putenv('OSC_GUEST_PART_CHILD');
$bare = json_decode(implode("\n", $out), true);
check('the site with no provider prints the fields', is_string($bare) && str_contains($bare, 'name="email"'), implode("\n", $out));
check('without the security check', is_string($bare) && !str_contains($bare, 'data-guest-captcha') && !str_contains($bare, 'cf-turnstile'));

exit(harness_result());
