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
 * Listing basics modes, enforced through ListingService for every actor (web guest, web user,
 * admin, import, REST API): Required refuses an empty field, Optional accepts it, and Off drops
 * a posted name or phone while an edit keeps the stored one.
 * Usage: php tests/models/listing-form-modes.php
 */

require_once __DIR__ . '/../lib/harness.php';
require_once __DIR__ . '/../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\auth\Actor;
use mindstellar\exception\InvalidException;
use mindstellar\form\slot\FormSlotStore;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

if (!function_exists('osc_content_path')) {
    function osc_content_path()
    {
        return sys_get_temp_dir() . '/osc-listing-form-modes/';
    }
}
$admin = api_admin_boot('osc_models_listing_form_modes');
scratchdb_pin_site_mode($admin, 'classifieds');
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hPlugins.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hWidgets.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hForms.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hItems.php';

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars');
$sue = seed_user($admin, 'Sue', 'sue@example.test');
$admin->query("UPDATE {$p}t_user SET s_name = 'Sue' WHERE pk_i_id = " . (int) $sue);
foreach (array(
    'enabled_users' => '1', 'moderate_items' => '-1', 'logged_user_item_validation' => '0', 'items_wait_time' => '0', 'reg_user_post' => '0',
    'selectable_parent_categories' => '1', 'language' => 'en_US', 'title_character_length' => '100', 'description_character_length' => '5000',
    'numImages@items' => '4', 'maxSizeKb' => '2048', 'allowedExt' => 'png,gif,jpg,jpeg,webp',
) as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
(new ReflectionProperty(Category::class, 'instance'))->setValue(null, null);
$_SERVER['REMOTE_ADDR'] = '192.0.2.91';
_osc_form_slot_listing_declare();

$store = new FormSlotStore();
$set   = static function (string $field, string $mode, array $more = array()) use ($store): void {
    $refused = $store->saveRules('listing', $field, array('mode' => $mode) + $more);
    if ($refused !== null) {
        throw new RuntimeException("$field $mode: $refused");
    }
};
$defaults = static function () use ($set): void {
    foreach (array('price', 'photos', 'location', 'contact_name', 'contact_phone') as $field) {
        $set($field, 'optional');
    }
};

$form = static fn (array $change = array()): array => $change + array(
    'catId'        => (string) $cat,
    'countryId'    => 'US',
    'title'        => array('en_US' => 'Red hatchback'),
    'description'  => array('en_US' => 'A small red car, one owner, full service history.'),
    'price'        => '1500',
    'currency'     => 'USD',
    'contactName'  => 'Gary',
    'contactEmail' => 'gary@example.test',
    'contactPhone' => '+15551234',
);
$body = static function (array $unset = array()) use ($cat): array {
    $body = array(
        'category_id'   => $cat,
        'title'         => 'Blue estate',
        'description'   => 'A roomy blue estate, two owners, full service history.',
        'price'         => '2500',
        'currency'      => 'USD',
        'country'       => 'US',
        'contact_phone' => '+15559876',
    );

    return array_diff_key($body, array_flip($unset));
};

$token = (new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock()))
    ->create('key', 'k', array('listings:read', 'listings:write'), KeyOwner::user($sue))->token();
$call    = api_admin_caller();
$service = new ListingService();
$guest   = Actor::guest('192.0.2.91');
$user    = Actor::user($sue, '192.0.2.91');
$boss    = Actor::admin(1, '192.0.2.91');

// The pointer and code of the refusal on $pointer, 'saved', or what else went wrong.
$web = static function (Actor $actor, array $change, string $pointer, bool $import = false) use ($service, $form): mixed {
    $email = $actor->isGuest() || $actor->isAdmin() ? 'gary@example.test' : 'sue@example.test';
    try {
        $service->create(ListingInput::fromArray($form(array('contactEmail' => $email) + $change), $actor, true), $actor, $import);
    } catch (InvalidException $e) {
        foreach ($e->errors() as $err) {
            if ($err['pointer'] === $pointer) {
                return array($err['pointer'], $err['code']);
            }
        }

        return 'other refusal: ' . $e->getMessage();
    }

    return 'saved';
};
$api = static function (array $unset, string $pointer) use ($call, $body, $token): mixed {
    $r = $call('POST', 'listings', $body($unset), $token);
    if ($r->status() < 300) {
        return 'saved';
    }
    foreach ((array) ($r->body()['errors'] ?? array()) as $err) {
        if (($err['pointer'] ?? '') === $pointer) {
            return array($err['pointer'], $err['code']);
        }
    }

    return 'other refusal: ' . $r->status() . ' ' . json_encode($r->body());
};
$runs = static fn (array $change, array $unset, string $pointer): array => array(
    'guest'  => $web($guest, $change, $pointer),
    'user'   => $web($user, $change, $pointer),
    'admin'  => $web($boss, $change, $pointer),
    'import' => $web($boss, $change, $pointer, true),
    'api'    => $api($unset, $pointer),
);
$all = static fn (mixed $outcome): array => array_fill_keys(array('guest', 'user', 'admin', 'import', 'api'), $outcome);

// field, mode, extra rules, the empty form change, API members left out, pointer, expected per actor.
$cases = array(
    array('price', 'required', array(), array('price' => ''), array('price'), '/price', $all(array('/price', 'required'))),
    array('price', 'optional', array(), array('price' => ''), array('price'), '/price', $all('saved')),
    array('price', 'off', array(), array('price' => ''), array('price'), '/price', $all('saved')),
    array('photos', 'required', array('min' => 1), array(), array(), '/photos', $all(array('/photos', 'required'))),
    array('photos', 'optional', array(), array(), array(), '/photos', $all('saved')),
    array('photos', 'off', array(), array(), array(), '/photos', $all('saved')),
    array('location', 'required', array('level' => 'country'), array('countryId' => ''), array('country'), '/country', $all(array('/country', 'required'))),
    array('location', 'required', array('level' => 'region'), array(), array(), '/region', $all(array('/region', 'required'))),
    array('location', 'required', array('level' => 'city'), array('region' => 'Texas'), array(), '/city', $all(array('/city', 'required'))),
    array('location', 'optional', array(), array('countryId' => ''), array('country'), '/country', $all('saved')),
    // A listing with no owner needs a name; a user's and the API key's listings take the account's.
    array('contact_name', 'required', array(), array('contactName' => ''), array(), '/contact_name', array_replace($all(array('/contact_name', 'required')), array('user' => 'saved', 'api' => 'saved'))),
    array('contact_name', 'optional', array(), array('contactName' => ''), array(), '/contact_name', $all('saved')),
    array('contact_name', 'off', array(), array('contactName' => ''), array(), '/contact_name', $all('saved')),
    array('contact_phone', 'required', array(), array('contactPhone' => ''), array('contact_phone'), '/contact_phone', $all(array('/contact_phone', 'required'))),
    array('contact_phone', 'optional', array(), array('contactPhone' => ''), array('contact_phone'), '/contact_phone', $all('saved')),
    array('contact_phone', 'off', array(), array('contactPhone' => ''), array('contact_phone'), '/contact_phone', $all('saved')),
);

harness_section('each field and mode, for every actor');
foreach ($cases as [$field, $mode, $more, $change, $unset, $pointer, $want]) {
    $defaults();
    $set($field, $mode, $more);
    pin("$field $mode, left empty", $want, $runs($change, $unset, $pointer));
}
$defaults();
$set('contact_phone', 'required');
pin('phone Required takes a filled-in phone from every actor', $all('saved'), $runs(array(), array(), '/contact_phone'));

$row = static fn (int $id): array => array_values($admin->query("SELECT s_contact_name, s_contact_phone FROM {$p}t_item WHERE pk_i_id = $id")->fetch_assoc());
$add = static fn (Actor $actor, array $change = array()): int => $service->create(ListingInput::fromArray($form($change), $actor, true), $actor)->id();

harness_section('a guest\'s name');
$defaults();
pin('Optional: a 2-character name is saved as Anonymous', 'Anonymous', $row($add($guest, array('contactName' => 'Jo')))[0]);
$set('contact_name', 'required');
pin('Required: a 2-character name is refused, after trim', array('/contact_name', 'required'), $web($guest, array('contactName' => '  Jo  '), '/contact_name'));
pin('Required: a 3-character name is kept', 'Joe', $row($add($guest, array('contactName' => 'Joe')))[0]);

harness_section('Off drops a posted value; an edit keeps the stored one');
$editAs = static fn (Actor $actor, int $id, array $change) => $service->update(ListingInput::fromArray($form(array('id' => (string) $id) + $change), $actor, false), $actor, false, false);

$defaults();
$guestItem = $add($guest);
$sueItem   = $add($user, array('contactEmail' => 'sue@example.test'));
pin('with both Optional, a guest listing keeps the name and phone posted', array('Gary', '+15551234'), $row($guestItem));

$set('contact_name', 'off');
$set('contact_phone', 'off');
pin('Off: a guest\'s posted name and phone are not saved', array('Anonymous', ''), $row($add($guest)));
pin('Off: nor an admin\'s, for a listing with no owner', array('Anonymous', ''), $row($add($boss)));
pin('Off: an import row\'s phone is not saved', '', $row($service->create(ListingInput::fromArray($form(), $boss, true), $boss, true)->id())[1]);
$editAs($user, $sueItem, array('contactEmail' => 'sue@example.test', 'contactPhone' => '+15550000'));
pin('Off: a user\'s edit keeps the stored phone', array('Sue', '+15551234'), $row($sueItem));
$editAs($boss, $guestItem, array('contactName' => 'Mallory', 'contactPhone' => '+15550000'));
pin('Off: an admin\'s edit keeps the stored name and phone', array('Gary', '+15551234'), $row($guestItem));
$apiItem = (int) ($call('POST', 'listings', $body(), $token)->body()['data']['id'] ?? 0);
pin('Off: an API post with a phone is accepted, the phone dropped', '', $row($apiItem)[1]);
$r = $call('PATCH', 'listings/' . $sueItem, array('contact_phone' => '+15550000'), $token);
pin('Off: an API edit with a phone is accepted, the stored phone kept', array(200, '+15551234'), array($r->status(), $row($sueItem)[1]));

harness_section('city area and address');
$place = static fn (int $id): array => array_values(array_intersect_key(
    (array) $admin->query("SELECT s_city_area, s_address FROM {$p}t_item_location WHERE fk_i_item_id = $id")->fetch_assoc(),
    array('s_city_area' => 1, 's_address' => 1)
));
$set('city_area', 'optional');
$set('address', 'optional');
$placed = $add($user, array('contactEmail' => 'sue@example.test', 'cityArea' => 'Old Town', 'address' => 'Main St 1'));
pin('Optional: both save as posted', array('Old Town', 'Main St 1'), $place($placed));
$editAs($user, $placed, array('contactEmail' => 'sue@example.test', 'cityArea' => '', 'address' => 'Side St 2'));
pin('Optional: an edit saves what the form posts, an empty box too', array('', 'Side St 2'), $place($placed));
$set('city_area', 'off');
$set('address', 'off');
$editAs($user, $placed, array('contactEmail' => 'sue@example.test'));
pin('Off: a poster\'s edit keeps the stored ones', array('', 'Side St 2'), $place($placed));
$editAs($boss, $placed, array('contactEmail' => 'sue@example.test', 'address' => 'Admin Rd 3'));
pin('Off: an admin\'s edit still saves them', array('', 'Admin Rd 3'), $place($placed));
$set('city_area', 'optional');
$set('address', 'optional');

harness_section('an admin edit of a listing with no owner');
$defaults();
$set('contact_name', 'required');
$refusal = static function (callable $edit, string $pointer): mixed {
    try {
        $edit();
    } catch (InvalidException $e) {
        foreach ($e->errors() as $err) {
            if ($err['pointer'] === $pointer) {
                return array($err['pointer'], $err['code']);
            }
        }
    }

    return 'saved';
};
pin('Required: a blank name is refused', array('/contact_name', 'required'), $refusal(static fn () => $editAs($boss, $guestItem, array('contactName' => '')), '/contact_name'));
pin('a bad e-mail is refused', array('/contact_email', 'invalid'), $refusal(static fn () => $editAs($boss, $guestItem, array('contactEmail' => 'not-an-email')), '/contact_email'));
pin('a blank e-mail is refused', array('/contact_email', 'invalid'), $refusal(static fn () => $editAs($boss, $guestItem, array('contactEmail' => '')), '/contact_email'));

$defaults();
$editAs($user, $sueItem, array('contactEmail' => 'sue@example.test', 'contactPhone' => '+15552222'));
pin('back to Optional, an edit changes the phone again', '+15552222', $row($sueItem)[1]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
