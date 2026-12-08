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
 * Posting or editing a listing (web guest, web user, admin, REST API) never writes a form submission
 * row, with a form of custom fields on the category, a saved Listing basics word and the phone Required.
 * Usage: php tests/models/form/listing-no-form-submissions.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\api\Response;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\auth\Actor;
use mindstellar\form\FormSettings;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

// The listing writes controller names the photo temp folder; this file stores no photo.
if (!function_exists('osc_content_path')) {
    function osc_content_path()
    {
        return sys_get_temp_dir() . '/osc-no-submissions/';
    }
}
$admin = api_admin_boot('osc_models_listing_no_submissions');
scratchdb_pin_site_mode($admin, 'classifieds');
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hWidgets.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hForms.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hItems.php';

$p       = DB_TABLE_PREFIX;
$locale  = seed_locale($admin);
seed_currency($admin);
$country = seed_country($admin, 'US', 'United States');
$cat     = seed_category($admin, 'Cars', null, $locale);
$sue     = seed_user($admin, 'sue', 'sue@example.test');
$colour  = seed_meta_field($admin, 'Colour', 'TEXT', $cat);
seed_exec($admin, "INSERT INTO {$p}t_meta_group (s_name, s_slug) VALUES (?, ?)", 'ss', array('Car details', 'car-details'));
$group = (int) $admin->insert_id;
seed_exec($admin, "INSERT INTO {$p}t_meta_group_fields (fk_i_group_id, fk_i_field_id) VALUES (?, ?)", 'ii', array($group, $colour));
seed_exec($admin, "INSERT INTO {$p}t_meta_group_categories (fk_i_group_id, fk_i_category_id) VALUES (?, ?)", 'ii', array($group, $cat));
foreach (array(
    'enabled_users' => '1', 'moderate_items' => '-1', 'items_wait_time' => '0', 'reg_user_post' => '0', 'selectable_parent_categories' => '1',
    'language' => 'en_US', 'title_character_length' => '100', 'description_character_length' => '5000',
) as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
(new ReflectionProperty(Category::class, 'instance'))->setValue(null, null);
$_SERVER['REMOTE_ADDR'] = '192.0.2.71';

$rows = static fn (): array => array(
    (int) $admin->query("SELECT COUNT(*) FROM {$p}t_form_submission")->fetch_row()[0],
    (int) $admin->query("SELECT COUNT(*) FROM {$p}t_form_submission_value")->fetch_row()[0],
);
$items = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_item")->fetch_row()[0];

$form = static fn (string $email, array $more = array()): array => $more + array(
    'catId'        => (string) $cat,
    'countryId'    => 'US',
    'country'      => 'United States',
    'region'       => 'Texas',
    'city'         => 'Austin',
    'title'        => array('en_US' => 'Red hatchback'),
    'description'  => array('en_US' => 'A small red car, one owner, full service history.'),
    'price'        => '1500',
    'contactName'  => 'Gary',
    'contactEmail' => $email,
    'contactPhone' => '+15551234',
);
$web  = static fn (Actor $actor, string $email): int => (new ListingService())->create(ListingInput::fromArray($form($email), $actor, true), $actor)->id();
$edit = static fn (Actor $actor, int $id) => (new ListingService())->update(ListingInput::fromArray($form('sue@example.test', array('id' => (string) $id, 'price' => '1600')), $actor, false), $actor, false, false);

$boss      = Actor::admin(1, '192.0.2.71');
$editGuest = static fn (int $id) => (new ListingService())->update(ListingInput::fromArray($form('gary@example.test', array('id' => (string) $id, 'price' => '1700')), $boss, false), $boss, false, false);

$token = (new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock()))
    ->create('key', 'k', array('listings:read', 'listings:write'), KeyOwner::user($sue))->token();
$call  = api_admin_caller();
$apiEdit = static fn (int $id): Response => $call('PATCH', 'listings/' . $id, array('price' => '2600'), $token);
$api     = static fn (): Response => $call('POST', 'listings', array(
    'category_id' => $cat,
    'title'       => 'Blue estate',
    'description' => 'A roomy blue estate, two owners, full service history.',
    'price'       => '2500',
    'currency'    => 'USD',
    'country'     => 'US',
    'contact_phone' => '+15559876',
), $token);

$runs = static function (string $when) use ($rows, $items, $web, $edit, $editGuest, $api, $apiEdit, $sue): void {
    $before = $rows();
    $count  = $items();
    $editGuest($web(Actor::guest('192.0.2.71'), 'gary@example.test'));
    $sueActor = Actor::user($sue, '192.0.2.71');
    $edit($sueActor, $web($sueActor, 'sue@example.test'));
    $r = $api();
    check($when . ': the web posts and the API post saved three listings', $items() === $count + 3, 'API ' . $r->status() . ' ' . json_encode($r->body()));
    $e = $apiEdit((int) ($r->body()['data']['id'] ?? 0));
    pin($when . ': the API edit was saved', 200, $e->status());
    pin($when . ': no form submission rows were written', $before, $rows());
};

harness_section('with a form of custom fields on the category');
$runs('plain');

harness_section('with a saved Listing basics word');
osc_set_preference('form_listing', json_encode(array('v' => 1, 'fields' => array(
    'description' => array('locale' => array('en_US' => array('label' => 'Details', 'help' => 'Say what it is.', 'placeholder' => ''))),
))), 'osclass', 'STRING');
scratchdb_forget_cache();
osc_reset_preferences();
$runs('with words');

harness_section('with the phone Required');
\mindstellar\listing\form\ListingForm::declare();
pin('the phone is set Required', null, (new FormSettings())->saveRules('listing', 'contact_phone', array('mode' => 'required')));
$runs('phone Required');

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
