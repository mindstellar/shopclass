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
 * GET /forms/listing: every declared field in the saved order with its words, mode, min and
 * level; ?locale= picks the words; access as other public reads.
 * Usage: php tests/models/api/api-listing-form.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-doubles.php';

// This file loads page helpers that earlier files in the suite stub, so under the runner it
// runs in a process of its own.
if (defined('MODELS_RUNNER')) {
    $lfOut = array();
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $lfOut, $lfCode);
    $lfOut = implode("\n", $lfOut);
    echo $lfOut, "\n";
    $lfFound = preg_match('/RESULT: (\d+) passed, (\d+) failed/', $lfOut, $lfM) === 1;
    $lfFail  = $lfFound ? (int)$lfM[2] : 0;
    if (!$lfFound || ($lfCode !== 0 && $lfFail === 0)) {
        $lfFail = max(1, $lfFail);
    }
    $GLOBALS['okCount']   += $lfFound ? (int)$lfM[1] : 0;
    $GLOBALS['failCount'] += $lfFail;
    if ($lfFail > 0) {
        $GLOBALS['failLabels'][] = 'api-listing-form: ' . $lfFail . ' failed (exit ' . $lfCode . ')';
    }

    return;
}

require_once __DIR__ . '/../../lib/scratchdb.php';

$admin = scratchdb_session('osc_models_api_listing_form');

foreach (array(
    'OSC_CACHE_TTL' => 60,
    'WEB_PATH'      => 'http://localhost/',
    'REL_WEB_URL'   => '/',
    'PLUGINS_PATH'  => ABS_PATH . 'oc-content/plugins/',
    'OC_ADMIN'      => false,
    'OSC_DEBUG'     => false,
) as $const => $value) {
    if (!defined($const)) {
        define($const, $value);
    }
}
if (!function_exists('osc_base_url')) {
    function osc_base_url($with_index = false)
    {
        return WEB_PATH . ($with_index ? 'index.php' : '');
    }
}
if (!function_exists('osc_plugins_path')) {
    function osc_plugins_path()
    {
        return PLUGINS_PATH;
    }
}
require_once ABS_PATH . 'oc-includes/osclass/helpers/hPlugins.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';
require_once __DIR__ . '/../../lib/stubs.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hPreference.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hLocale.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hCache.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hUsers.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSecurity.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hItems.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hWidgets.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hForms.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hHttpCache.php';
require_once ABS_PATH . 'oc-includes/osclass/utils.php';
require_once ABS_PATH . 'oc-includes/osclass/formatting.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSearch.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hApi.php';

$GLOBALS['al_upgrades'] = 0;
if (!function_exists('osc_prime_item_upgrades')) {
    function osc_prime_item_upgrades(array $items)
    {
        $GLOBALS['al_upgrades']++;
    }
}
if (!function_exists('osc_remove_slash')) {
    function osc_remove_slash($var)
    {
        return is_string($var) ? stripslashes($var) : $var;
    }
}
if (!function_exists('osc_prune_array')) {
    function osc_prune_array(&$input)
    {
        \mindstellar\utility\Utils::pruneArray($input);
    }
}
if (!function_exists('osc_is_ssl')) {
    function osc_is_ssl()
    {
        return false;
    }
}

use mindstellar\api\ApiServices;
use mindstellar\api\auth\UserRows;
use mindstellar\api\Kernel;
use mindstellar\api\read\SiteFacts;
use mindstellar\api\Request;
use mindstellar\api\Response;
use mindstellar\api\routing\Router;
use mindstellar\api\schema\Schema;
use mindstellar\api\schema\Validator;
use mindstellar\api\serializer\Links;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\ApiSettings;
use mindstellar\apikey\CredentialKind;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\form\FormSettings;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

/** Links without the theme helpers. */
final class TestLinks implements Links
{
    public function listing(array $item): string
    {
        return 'http://localhost/item/' . $item['pk_i_id'];
    }

    public function photo(array $resource, string $variant): string
    {
        return 'http://localhost/' . $resource['s_path'] . $resource['pk_i_id'] . ($variant === '' ? '' : '_' . $variant) . '.' . $resource['s_extension'];
    }

    public function user(int $id, string $username): string
    {
        return 'http://localhost/user/' . $id;
    }

    public function avatar(int $userId): string
    {
        return 'http://localhost/avatar/' . $userId;
    }

    public function api(string $path, ?string $version = null): string
    {
        return 'http://localhost/api/' . ($version ?? 'v1') . '/' . $path;
    }

    public function price(?int $micros, string $symbol, ?string $code = null): string
    {
        return number_format((int) $micros / 1000000, 2) . ' ' . $symbol;
    }
}

$p        = DB_TABLE_PREFIX;
$locale   = seed_locale($admin);
seed_currency($admin);
$adminId  = seed_exec($admin, "INSERT INTO {$p}t_admin (s_name, s_username, s_password, s_email, b_moderator) VALUES ('A', 'a', ?, 'a@x.test', 0)", 's', array(str_repeat('x', 60)));

foreach (array(
    'defaultResultsPerPage@search' => '12',
    'maxResultsPerPage@search'     => '50',
    'defaultOrderField@search'     => 'dt_pub_date',
    'defaultOrderType@search'      => '1',
    'enabled_comments'             => '1',
    'comments_per_page'            => '10',
    'enabled_users'                => '1',
    'language'                     => 'en_US',
    'pageTitle'                    => 'Test site',
    'currency'                     => 'USD',
    'rewriteEnabled'               => '0',
) as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
$_COOKIE['oc_userLocale'] = 'en_US';

/* ----------------------------------------------------------------------------
 * The kernel: the real route table and keys, with handlers built over a test kit.
 * ------------------------------------------------------------------------- */
$keys      = new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock());
$publicKey = $keys->create(CredentialKind::PUBLIC, 'app', array('listings:read'), KeyOwner::admin($adminId))->token();
$adminKey  = $keys->create(CredentialKind::KEY, 'admin', array('admin:listings', 'admin:users'), KeyOwner::admin($adminId))->token();

$facts = new SiteFacts('en_US', array('en_US' => array('name' => 'English', 'direction' => 'ltr'), 'de_DE' => array('name' => 'Deutsch', 'direction' => 'ltr')));
$validator = new Validator(Schema::components());
// Core handlers are built over test services, as the site's are.
$makeKernel = static function (ApiSettings $settings, ?Validator $with = null, ?SiteFacts $siteFacts = null) use ($keys, $validator, $facts): Kernel {
    $with ??= $validator;
    $facts = $siteFacts ?? $facts;

    return api_test_kernel(
        new Router($with, Router::core(), handlers: static function (string $class) use ($facts, $settings): object {
            $services = new ApiServices($settings, new Scopes(), new ApiCredential(), new UserRows(), new SystemClock(), api_test_limiter(), $facts, new TestLinks());

            return ($services->handlers())($class);
        }),
        api_test_authenticator($keys),
        $settings,
        validator: $with
    );
};
$kernel = $makeKernel(new ApiSettings(true, userKeys: true));

/**
 * One GET through the kernel.
 *
 * @param array<string,mixed> $query
 */
$get = static function (string $path, array $query = array(), ?string $token = null, ?Kernel $k = null) use ($kernel): Response {
    $headers = $token === null ? array() : array('Authorization' => 'Bearer ' . $token);
    $_GET    = $query;
    Params::init();

    return ($k ?? $kernel)->handle(new Request('GET', 'v1/' . $path, $query, $headers, '127.0.0.1'));
};
$ids = static fn (Response $r): array => array_map(static fn (array $l): int => $l['id'], (array) ($r->body()['data'] ?? array()));
$schemaErrors = static fn (string $schema, Response $r): array => $validator->check(Schema::ref($schema), $r->body());

seed_locale($admin, 'de_DE', 'Deutsch');
harness_reset_container();
scratchdb_forget_cache();

\mindstellar\listing\form\ListingForm::declare();
$store  = new FormSettings();
$form   = static fn (Response $r): array => (array) ($r->body()['data'] ?? array());
$byName = static fn (Response $r): array => array_column($form($r)['fields'] ?? array(), null, 'name');
$names  = static fn (Response $r): array => array_column($form($r)['fields'] ?? array(), 'name');

harness_section('the answer');
$r = $get('forms/listing', array(), $publicKey);
pin('a public key reads it', 200, $r->status());
pin('every declared field, in the declared order', array('title', 'description', 'price', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'), $names($r));
pin('the site language is the default', 'en_US', $form($r)['locale']);
pin('the answer matches its schema', array(), $schemaErrors('ListingFormDocument', $r));
pin('title: locked required, declared label, no help', array('title', 'Title', '', '', 'required'), array_values(array_intersect_key($byName($r)['title'], array_flip(array('name', 'label', 'help', 'placeholder', 'mode')))));
pin('photos take no placeholder and carry min', array(null, 1), array($byName($r)['photos']['placeholder'], $byName($r)['photos']['min']));
pin('location carries level', 'city', $byName($r)['location']['level']);
pin('location takes typed places by default', false, $byName($r)['location']['from_list']);
$base = array('name', 'label', 'help', 'placeholder', 'mode');
pin('a plain field has these members and no other', $base, array_keys($byName($r)['title']));
pin('photos add only min', array_merge($base, array('min')), array_keys($byName($r)['photos']));
pin('location adds only level and from_list', array_merge($base, array('level', 'from_list')), array_keys($byName($r)['location']));

harness_section('saved rules, words and order');
$store->saveRules('listing', 'price', array('mode' => 'off'));
$store->saveRules('listing', 'photos', array('mode' => 'required', 'min' => 3));
$store->saveRules('listing', 'location', array('mode' => 'required', 'level' => 'region', 'place_style' => 'dropdown', 'from_list' => '1'));
$store->saveRules('listing', 'title', array(), array('en_US' => array('label' => 'Headline', 'help' => 'Short'), 'de_DE' => array('label' => 'Titel')));
$store->saveRules('listing', 'contact_phone', array('width' => 'full', 'class' => 'phone-box'));
$store->saveOrder('listing', array('description', 'title', 'price', 'photos', 'location', 'address', 'city_area', 'contact_phone', 'contact_name', 'contact_email'));
harness_reset_container();
scratchdb_forget_cache();
\mindstellar\listing\form\ListingForm::declare();
$r = $get('forms/listing', array(), $publicKey);
pin('the saved order is the answer order', array('description', 'title', 'price', 'photos', 'location', 'address', 'city_area', 'contact_phone', 'contact_name', 'contact_email'), $names($r));
pin('an Off field is listed with mode off', 'off', $byName($r)['price']['mode']);
pin('photos mode and min', array('required', 3), array($byName($r)['photos']['mode'], $byName($r)['photos']['min']));
pin('location level', array('required', 'region'), array($byName($r)['location']['mode'], $byName($r)['location']['level']));
pin('location from_list', true, $byName($r)['location']['from_list']);
pin('a saved width, class and place style stay out', array($base, array_merge($base, array('level', 'from_list'))), array(array_keys($byName($r)['contact_phone']), array_keys($byName($r)['location'])));
pin('saved words', array('Headline', 'Short'), array($byName($r)['title']['label'], $byName($r)['title']['help']));
pin('still matches its schema', array(), $schemaErrors('ListingFormDocument', $r));

harness_section('locale');
$r = $get('forms/listing', array('locale' => 'de_DE'), $publicKey);
pin('?locale= picks that language\'s words', array('de_DE', 'Titel'), array($form($r)['locale'], $byName($r)['title']['label']));
pin('a word missing in that language falls back to the site language', 'Short', $byName($r)['title']['help']);
pin('an unknown language is 422', 422, $get('forms/listing', array('locale' => 'xx_XX'), $publicKey)->status());

harness_section('access');
pin('no credential is 401', 401, $get('forms/listing')->status());
pin('GET / links it', true, str_ends_with((string) $get('', array(), $publicKey)->body()['data']['links']['listing_form'], '/forms/listing'));
pin('the OpenAPI document lists the route', true, isset(Schema::components()['ListingFormDocument']) && isset($get('openapi.json')->body()['paths']['/forms/listing']['get']));

exit(harness_result());
