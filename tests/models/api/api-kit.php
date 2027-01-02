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
$_COOKIE['oc_userLocale'] = 'en_US';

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

exit(harness_result());
