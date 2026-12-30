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
 * ApiKit, as a plugin handler uses it: listings by id keep the order given and leave out the
 * missing ones and those the caller may not see.
 * Usage: php tests/models/api/api-kit.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/api-doubles.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

require_once __DIR__ . '/../../lib/scratchdb.php';

$admin = scratchdb_session('osc_models_api_kit');

use mindstellar\api\ApiCall;
use mindstellar\api\ApiKit;
use mindstellar\api\ApiServices;
use mindstellar\api\auth\UserRows;
use mindstellar\api\read\SiteFacts;
use mindstellar\api\Request;
use mindstellar\apikey\ApiSettings;
use mindstellar\apikey\Credential;
use mindstellar\apikey\CredentialKind;
use mindstellar\apikey\Scopes;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

$p       = DB_TABLE_PREFIX;
$locale  = seed_locale($admin);
seed_currency($admin);
$country = seed_country($admin, 'US', 'United States');
$cars    = seed_category($admin, 'Cars', null, $locale);
$seller  = seed_user($admin, 'seller', 'seller@example.test');
$other   = seed_user($admin, 'other', 'other@example.test');
$first   = seed_item($admin, $cars, $seller, 'First car', 1000.0, 1, 1, $locale, $country);
$second  = seed_item($admin, $cars, $other, 'Second car', 2000.0, 1, 1, $locale, $country);
$pending = seed_item($admin, $cars, $seller, 'Pending car', 5.0, 0, 1, $locale, $country);
foreach (array('language' => 'en_US', 'currency' => 'USD', 'rewriteEnabled' => '0', 'pageTitle' => 'Test site') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
test_locale('en_US');

$facts    = new SiteFacts('en_US', array('en_US' => array('name' => 'English', 'direction' => 'ltr')), true, true, 10, 12, 50, false, false);
$services = new ApiServices(new ApiSettings(true), new Scopes(), new ApiCredential(), new UserRows(), new SystemClock(), api_test_limiter(), $facts, new TestLinks());
$kit      = new ApiKit($services);
$ids      = static function (Credential $credential, array $wanted) use ($kit): array {
    $call    = new ApiCall(new Request('GET', 'v1/ext/acme/x', array(), array(), '127.0.0.1'), $credential);
    $context = $kit->listingContext($call);

    return array_column($kit->listingsById($call, $wanted, $context), 'id');
};
$public = Credential::anonymous(array(Scopes::PUBLIC_READ));
$owner  = new Credential(CredentialKind::KEY, array(Scopes::PUBLIC_READ), $seller);

harness_section('listingsById');
pin('in the order given, a missing id left out', array($second, $first), $ids($public, array($second, 999999, $first)));
pin('a hidden listing is left out for the public', array($first), $ids($public, array($pending, $first)));
pin('its owner sees it', array($pending, $first), $ids($owner, array($pending, $first)));
pin('repeats and bad ids are dropped', array($first), $ids($public, array($first, $first, 0, -3)));
pin('no ids, no query', array(), $ids($public, array()));

harness_section('listingContext');
// The context for a query, or the status of the problem it answers.
$contextFor = static function (array $query) use ($kit, $public) {
    try {
        return $kit->listingContext(new ApiCall(new Request('GET', 'v1/ext/acme/x', $query, array(), '127.0.0.1'), $public));
    } catch (\mindstellar\api\ProblemException $e) {
        return $e->response()->status();
    }
};
$context = $contextFor(array('fields' => 'title,price', 'include' => 'translations'));
$asked   = $context instanceof \mindstellar\api\serializer\ViewContext
    ? array($context->wants('title'), $context->wants('price'), $context->wants('description'), $context->includes('translations'), $context->includes('custom_fields'))
    : $context;
pin('?fields= keeps the members asked for, ?include= switches on the includes asked for', array(true, true, false, true, false), $asked);
pin('without ?fields= every member is kept', true, $contextFor(array())->wants('description'));
pin('an unknown field or include is 422', array(422, 422), array($contextFor(array('fields' => 'nosuch')), $contextFor(array('include' => 'photos'))));

harness_section('signIn');
$guest = new ApiCall(new Request('POST', 'v1/ext/acme/token', array(), array(), '127.0.0.1'), Credential::anonymous(array()));
// The answer for a user, or the code of the problem it answers.
$signIn = static function (int $userId, string $scope = '') use ($kit, $guest) {
    try {
        return $kit->signIn($guest, $userId, $scope, 'My phone')->body();
    } catch (\mindstellar\api\ProblemException $e) {
        return $e->response()->body()['code'];
    }
};
Preference::getInstance()->set('enabled_users', '1');
$tokens = $signIn($seller, 'listings:read');
check('a plugin gets an access and a refresh token for the user', is_array($tokens) && str_starts_with($tokens['access_token'], 'sca_') && str_starts_with($tokens['refresh_token'], 'scr_'));
$named = (new \mindstellar\api\auth\AccessTokens(new Scopes(), new UserRows()))->check($tokens['access_token'] ?? '');
pin('the access token names that user', $seller, $named->credential()?->userId());
pin('with only the scope asked for', 'listings:read', $tokens['scope'] ?? null);
$session = $admin->query('SELECT fk_i_user_id, s_name FROM ' . $p . 't_api_credential ORDER BY pk_i_id DESC LIMIT 1')->fetch_row();
pin('the sign-in is in the user\'s session list under its label', array((string) $seller, 'My phone'), $session);
check('the tokens are marked as a secret', $kit->signIn($guest, $seller)->withHeader('X-Test', '1')->isSecret());
pin('a scope no user can hold is refused', 'invalid_scope', $signIn($seller, 'nosuch:scope'));
pin('a user who does not exist is refused', 'invalid_grant', $signIn(999999));
check('another account signs in while nothing is wrong with it', is_array($signIn($other)));
foreach (array('b_active' => 'an unconfirmed', 'b_enabled' => 'a suspended') as $flag => $what) {
    $admin->query('UPDATE ' . $p . 't_user SET ' . $flag . ' = 0 WHERE pk_i_id = ' . $other);
    pin($what . ' account is refused', 'invalid_grant', $signIn($other));
    $admin->query('UPDATE ' . $p . 't_user SET ' . $flag . ' = 1 WHERE pk_i_id = ' . $other);
}
$admin->query('INSERT INTO ' . $p . "t_ban_rule (s_name, s_ip, s_email) VALUES ('other', '', 'other@example.test')");
scratchdb_forget_cache();
pin('a banned account is refused', 'invalid_grant', $signIn($other));
$admin->query('UPDATE ' . $p . "t_ban_rule SET s_ip = '127.0.0.1', s_email = '' WHERE s_name = 'other'");
scratchdb_forget_cache();
pin('and so is a banned IP address', 'invalid_grant', $signIn($other));
Preference::getInstance()->set('enabled_users', '0');
pin('with users switched off nobody signs in', 'feature_disabled', $signIn($seller));
Preference::getInstance()->set('enabled_users', '1');
$off = new ApiKit(new ApiServices(new ApiSettings(false), new Scopes(), new ApiCredential(), new UserRows(), new SystemClock(), api_test_limiter(), $facts, new TestLinks()));
try {
    $refused = $off->signIn($guest, $seller)->status();
} catch (\mindstellar\api\ProblemException $e) {
    $refused = $e->response()->body()['code'];
}
pin('with the API switched off nobody signs in', 'api_disabled', $refused);

exit(harness_result());
