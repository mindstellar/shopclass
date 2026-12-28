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
 * What the two editors' saves write, column by column.
 *
 * The render half is pinned in tests/unit/admin/admin-editor-fields.php; this is the other end of the
 * same contract. A posted name only matters because a controller reads it back and puts it
 * in a column, and that half fails silently: a field the form stopped sending is read as
 * empty, the save still reports success, and the column keeps whatever it held before.
 *
 * Both listing locales and both page locales are asserted, because the per-locale rows are
 * the part a single-locale check cannot see -- a save that writes the active locale over
 * every row looks correct on an English-only install.
 *
 * The controllers are driven with a request in front of them rather than called piecemeal,
 * so a guard that no branch reaches counts for nothing. Rows are read back with raw SQL on
 * the admin connection, never through the code under test.
 *
 * Usage:  php tests/unit/admin/admin-editor-save.php
 * Env:    DRIFT_DB_HOST DRIFT_DB_PORT DRIFT_DB_USER DRIFT_DB_PASS
 *         (default 127.0.0.1:33061 root/root -- the throwaway container)
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\moderation\ListingApproval;

$admin = scratchdb_session('osc_admin_editor_save');

/* ----------------------------------------------------------------------------
 * Fixtures, seeded with raw SQL so they owe nothing to the code under test.
 * ------------------------------------------------------------------------- */

$prefix = DB_TABLE_PREFIX;

seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'es_ES', 'Espanol');
seed_country($admin, 'US', 'United States');
seed_country($admin, 'ES', 'Spain');
seed_currency($admin, 'USD', 'US Dollar');
seed_currency($admin, 'EUR', 'Euro');
// EUR is the site currency, so moving the USD listing to it saves in a shop too.
foreach (array('enableField#f_price@items' => '1', 'currency' => 'EUR', 'language' => 'en_US', 'admin_language' => 'en_US', 'admin_theme' => 'modern', 'version' => OSCLASS_VERSION) as $name => $value) {
    osc_set_preference($name, $value);
}
$adminId = seed_admin($admin);
test_sign_in_admin($adminId);

$regionId = seed_region($admin, 'US', 'California');
$cityId   = seed_city($admin, $regionId, 'San Jose', 'US');

$parentCat = seed_category($admin, 'Vehicles');
$catId     = seed_category($admin, 'Bicycles', $parentCat);
$otherCat  = seed_category($admin, 'Tricycles', $parentCat);

$sellerId = seed_user($admin, 'ada', 'ada@example.test');
$itemId   = seed_item($admin, $catId, $sellerId, 'A red bicycle');
$admin->query(
    "UPDATE {$prefix}t_item_description SET s_title = 'A red bicycle',"
    . " s_description = 'The original English body.' WHERE fk_i_item_id = $itemId"
);
seed_exec(
    $admin,
    "INSERT INTO {$prefix}t_item_description (fk_i_item_id, fk_c_locale_code, s_title, s_description)"
    . ' VALUES (?, ?, ?, ?)',
    'isss',
    array($itemId, 'es_ES', 'Una bici roja', 'El cuerpo original en espanol.')
);

$itemSecret = 'secret' . $catId;

// b_link starts off, so the save's "on" is a write rather than the fixture's value.
$pageId = seed_page($admin, 'about-us', 'About us', 0);
seed_exec(
    $admin,
    "INSERT INTO {$prefix}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text)"
    . ' VALUES (?, ?, ?, ?)',
    'isss',
    array($pageId, 'es_ES', 'Sobre nosotros', '<p>Quienes somos.</p>')
);

/* ----------------------------------------------------------------------------
 * Driving and reading back.
 * ------------------------------------------------------------------------- */

/** A refused save draws the form again, and its template declares functions, so only once a process. */
final class PagesNotDrawn extends CAdminPages
{
    public function doView($file)
    {
    }
}

/**
 * Put a request in front of a real controller the way a browser would, with a good token.
 *
 * @param string $controller Controller class name
 * @param array  $fields     The POST body
 * @param array  $query      The query string
 * @param bool   $token      False to send none
 *
 * @return array{html: string, redirect: string, messages: list<string>}
 */
function drive(string $controller, array $fields, array $query, bool $token = true): array
{
    $_FILES = array();

    return test_admin_request(static fn () => (new $controller())->doModel(), $query['page'], $query['action'], $fields, $query, $token);
}

/** Draws no form: Modern's listing form can be drawn only once in a process. */
class UndrawnAdminItems extends CAdminItems
{
    public function doView($file)
    {
    }
}

/** One row by primary key, read with raw SQL. */
function row(mysqli $admin, string $table, string $pk, $id): array
{
    $res = $admin->query('SELECT * FROM ' . DB_TABLE_PREFIX . $table . ' WHERE ' . $pk . ' = ' . (int)$id);
    $out = $res ? ($res->fetch_assoc() ?: array()) : array();
    if ($res) {
        $res->free();
    }

    return $out;
}

/** One locale's description row for an owner, read with raw SQL. */
function locale_row(mysqli $admin, string $table, string $fk, int $id, string $locale): array
{
    $res = $admin->query(
        'SELECT * FROM ' . DB_TABLE_PREFIX . $table . ' WHERE ' . $fk . ' = ' . $id
        . " AND fk_c_locale_code = '" . $admin->real_escape_string($locale) . "'"
    );
    $out = $res ? ($res->fetch_assoc() ?: array()) : array();
    if ($res) {
        $res->free();
    }

    return $out;
}

/** The subset of a row the pins name, so a failure prints only what it is about. */
function only(array $row, array $keys): array
{
    $out = array();
    foreach ($keys as $key) {
        $out[$key] = $row[$key] ?? null;
    }

    return $out;
}

/* ----------------------------------------------------------------------------
 * The listing editor's save.
 * ------------------------------------------------------------------------- */

$itemPost = array(
    'page'              => 'items',
    'action'            => 'item_edit_post',
    'id'                => (string)$itemId,
    'secret'            => $itemSecret,
    'catId'             => (string)$otherCat,
    'title'             => array('en_US' => 'A blue bicycle', 'es_ES' => 'Una bici azul'),
    'description'       => array('en_US' => '<p>The edited English body.</p>', 'es_ES' => '<p>El cuerpo editado.</p>'),
    'price'             => '19.90',
    'currency'          => 'EUR',
    'contactName'       => 'Grace Hopper',
    'contactEmail'      => 'grace@example.test',
    'contactPhone'      => '555-0199',
    'showEmail'         => '1',
    'countryId'         => 'US',
    'region'            => 'California',
    'regionId'          => (string)$regionId,
    'city'              => 'San Jose',
    'cityId'            => (string)$cityId,
    'cityArea'          => 'Downtown',
    'zip'               => '95110',
    'address'           => '1 Market Street',
    'dt_expiration'     => '-1',
    'update_expiration' => '',
);

harness_section('the listing save is guarded and reports success');

$stored = row($admin, 't_item', 'pk_i_id', $itemId);
$result = drive('CAdminItems', $itemPost, array('page' => 'items', 'action' => 'item_edit_post'), false);
pin('the token is checked before anything is written', array(array('error:Probable invalid request.'), $stored), array($result['messages'], row($admin, 't_item', 'pk_i_id', $itemId)));
$result = drive('CAdminItems', $itemPost, array('page' => 'items', 'action' => 'item_edit_post'));
pin('the admin is told it saved', array('ok:Changes saved'), $result['messages']);

harness_section('the listing save writes the columns its fields feed');

pin(
    'the listing row carries what was posted',
    array(
        'fk_i_category_id'   => (string)$otherCat,
        'i_price'            => '19900000',
        'fk_c_currency_code' => 'EUR',
        'b_show_email'       => '1',
        's_contact_name'     => 'Grace Hopper',
        's_contact_email'    => 'grace@example.test',
        's_contact_phone'    => '555-0199',
    ),
    only(row($admin, 't_item', 'pk_i_id', $itemId), array(
        'fk_i_category_id', 'i_price', 'fk_c_currency_code', 'b_show_email',
        's_contact_name', 's_contact_email', 's_contact_phone',
    ))
);

pin(
    'the location row carries what was posted',
    array(
        'fk_c_country_code' => 'US',
        's_country'         => 'United States',
        'fk_i_region_id'    => (string)$regionId,
        's_region'          => 'California',
        'fk_i_city_id'      => (string)$cityId,
        's_city'            => 'San Jose',
        's_city_area'       => 'Downtown',
        's_address'         => '1 Market Street',
        's_zip'             => '95110',
    ),
    only(row($admin, 't_item_location', 'fk_i_item_id', $itemId), array(
        'fk_c_country_code', 's_country', 'fk_i_region_id', 's_region',
        'fk_i_city_id', 's_city', 's_city_area', 's_address', 's_zip',
    ))
);

harness_section('the listing save writes both locale rows, each its own');

pin(
    'the English title and body are the English ones',
    array('s_title' => 'A blue bicycle', 's_description' => '<p>The edited English body.</p>'),
    only(locale_row($admin, 't_item_description', 'fk_i_item_id', $itemId, 'en_US'), array('s_title', 's_description'))
);
pin(
    'the Spanish title and body are the Spanish ones',
    array('s_title' => 'Una bici azul', 's_description' => '<p>El cuerpo editado.</p>'),
    only(locale_row($admin, 't_item_description', 'fk_i_item_id', $itemId, 'es_ES'), array('s_title', 's_description'))
);

harness_section('the listing save reads the seller off the contact e-mail');

// There is no user field on the screen; whoever owns the contact address owns the listing.
pin('an address with no account behind it clears the owner', null, row($admin, 't_item', 'pk_i_id', $itemId)['fk_i_user_id']);

$itemPost['contactEmail'] = 'ada@example.test';
drive('CAdminItems', $itemPost, array('page' => 'items', 'action' => 'item_edit_post'));
pin(
    'a registered address makes that user the owner, and its name wins over the field',
    array('fk_i_user_id' => (string)$sellerId, 's_contact_name' => 'ada', 's_contact_email' => 'ada@example.test'),
    only(row($admin, 't_item', 'pk_i_id', $itemId), array('fk_i_user_id', 's_contact_name', 's_contact_email'))
);

harness_section('the listing save reads the checkbox, not the record');

$itemPost['showEmail'] = '';
drive('CAdminItems', $itemPost, array('page' => 'items', 'action' => 'item_edit_post'));
pin('an unticked box clears b_show_email', '0', row($admin, 't_item', 'pk_i_id', $itemId)['b_show_email']);

harness_section('the listing save moves the expiry only when a date is posted');

$before        = row($admin, 't_item', 'pk_i_id', $itemId)['dt_expiration'];
$itemPost['dt_expiration'] = '-1';
drive('CAdminItems', $itemPost, array('page' => 'items', 'action' => 'item_edit_post'));
pin('-1 is "leave it alone"', $before, row($admin, 't_item', 'pk_i_id', $itemId)['dt_expiration']);

$itemPost['dt_expiration'] = '2027-03-04 05:06:07';
drive('CAdminItems', $itemPost, array('page' => 'items', 'action' => 'item_edit_post'));
pin(
    'a date is stored as it was typed',
    '2027-03-04 05:06:07',
    row($admin, 't_item', 'pk_i_id', $itemId)['dt_expiration']
);
$itemPost['dt_expiration'] = '-1';

harness_section('the listing save needs the secret the form carried');

$wrongSecret           = $itemPost;
$wrongSecret['secret'] = 'not-the-secret';
$wrongSecret['price']  = '1.00';
$wrongSecret['title']  = array_map(static fn (): string => 'Changed without the secret', $itemPost['title']);
$refused = drive('UndrawnAdminItems', $wrongSecret, array('page' => 'items', 'action' => 'item_edit_post'));
pin('a wrong secret says nothing was saved', false, in_array('ok:Changes saved', $refused['messages'], true));
pin('...and leaves the title', 0, (int) $admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_item_description WHERE s_title = 'Changed without the secret'")->fetch_row()[0]);
pin('...and the row', '19900000', row($admin, 't_item', 'pk_i_id', $itemId)['i_price']);

harness_section('the listing save approves a waiting listing when asked');

$approvals = 0;
osc_add_hook('item_approved', static function () use (&$approvals): void {
    $approvals++;
});
$itemTable = DB_TABLE_PREFIX . 't_item';
$wait      = static function (bool $marked) use ($admin, $itemTable, $itemId): void {
    $admin->query("UPDATE $itemTable SET b_enabled = 0, b_active = 1, b_spam = 0 WHERE pk_i_id = $itemId");
    (new \mindstellar\model\KeyValue())->delete(ListingApproval::GROUP, (string)$itemId);
    if ($marked) {
        ListingApproval::await($itemId);
    }
};
// The price is posted anew each time, so a save that did not happen shows.
$save = static function (array $over, string $controller = 'CAdminItems') use (&$itemPost, $admin, $itemId, &$approvals): array {
    $approvals = 0;
    $result    = drive($controller, $over + $itemPost, array('page' => 'items', 'action' => 'item_edit_post'));
    $row       = row($admin, 't_item', 'pk_i_id', $itemId);

    return array($result['messages'], $row['i_price'], $row['b_enabled'], $approvals);
};
$logged = static fn (): int => (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_log WHERE s_section = 'item' AND s_action = 'enable' AND fk_i_id = $itemId")->fetch_row()[0];

$wait(true);
pin('a plain save leaves it waiting', array(array('ok:Changes saved'), '21000000', '0', 0), $save(array('price' => '21')));
$before = $logged();
pin('save and approve does both', array(array('ok:Changes saved', 'ok:The listing is live now'), '22000000', '1', 1), $save(array('price' => '22', 'after_save' => 'approve')));
pin('the approval is logged and the listing waits no more', array($before + 1, null), array($logged(), ListingApproval::why($itemId)));
pin('one already approved is only saved', array(array('ok:Changes saved'), '23000000', '1', 0), $save(array('price' => '23', 'after_save' => 'approve')));
$wait(false);
pin('a blocked one is only saved', array(array('ok:Changes saved'), '24000000', '0', 0), $save(array('price' => '24', 'after_save' => 'approve')));

$wait(true);
$admin->query("UPDATE $itemTable SET b_spam = 1 WHERE pk_i_id = $itemId");
pin('a waiting one marked as spam is approved and stays off as spam', array(array('ok:Changes saved', 'warning:The listing stays off: it is marked as spam.'), '24000000', '1', 0, false), array_merge($save(array('price' => '24', 'after_save' => 'approve')), array(ListingApproval::waits($itemId))));

$wait(true);
$expires = $admin->query("SELECT dt_expiration FROM $itemTable WHERE pk_i_id = $itemId")->fetch_row()[0];
$admin->query("UPDATE $itemTable SET dt_expiration = '2020-01-01 00:00:00' WHERE pk_i_id = $itemId");
pin('an expired one is approved, and the admin reads that it has expired', array('ok:Changes saved', 'warning:The listing stays off: it has expired.'), $save(array('price' => '24', 'after_save' => 'approve'))[0]);
$admin->query("UPDATE $itemTable SET dt_expiration = '$expires' WHERE pk_i_id = $itemId");

$wait(false);
ListingApproval::await($itemId, ListingApproval::VALIDATE);
pin('one blocked while its owner had not confirmed it is only saved', array(array('ok:Changes saved'), '24000000', '0', 0), $save(array('price' => '24', 'after_save' => 'approve')));

$wait(true);
$firstPublished = $admin->query("SELECT dt_first_pub_date FROM $itemTable WHERE pk_i_id = $itemId")->fetch_row()[0];
$admin->query("UPDATE $itemTable SET b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = $itemId");
pin('one waiting for payment is only saved', array(array('ok:Changes saved'), '24000000', '0', 0), $save(array('price' => '24', 'after_save' => 'approve')));
$admin->query("UPDATE $itemTable SET dt_first_pub_date = " . ($firstPublished === null ? 'NOW()' : "'$firstPublished'") . " WHERE pk_i_id = $itemId");

$wait(true);
$refused = $save(array('price' => '25', 'secret' => 'not-the-secret', 'after_save' => 'approve'), 'UndrawnAdminItems');
pin('a wrong secret saves and approves nothing', array('24000000', '0', 0), array_slice($refused, 1));
ob_start();
$refused = $save(array('price' => '25', 'title' => array('en_US' => '', 'es_ES' => ''), 'after_save' => 'approve'));
ob_end_clean();
pin('a save that is refused approves nothing', array('24000000', '0', 0), array_slice($refused, 1));

$vetoing = true;
\mindstellar\boot\CoreServices::dispatcher()->listen(\mindstellar\listing\event\ListingEnabling::class, static function (object $event) use (&$vetoing): void {
    if ($vetoing) {
        $event->veto('Held by a plugin');
    }
});
$wait(true);
pin(
    'when a plugin refuses the approval, the admin reads why and that the edit was saved',
    array(array('ok:Changes saved', 'error:Held by a plugin'), '24000000', '0', 0),
    $save(array('price' => '24', 'after_save' => 'approve'))
);
$vetoing = false;

$wait(true);
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_category SET b_enabled = 0 WHERE pk_i_id = $otherCat");
pin(
    'one whose category is off is approved and stays off, and the admin reads that',
    array(array('ok:Changes saved', 'warning:The listing stays off: its category is switched off.'), '24000000', '0', 0),
    $save(array('price' => '24', 'after_save' => 'approve'))
);
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_category SET b_enabled = 1 WHERE pk_i_id = $otherCat");

osc_add_filter('moderator_access', static fn (array $pages): array => array_values(array_diff($pages, array('items'))));
test_sign_in_admin(seed_admin($admin, 'mod', array('b_moderator' => 1)));
$denied = $save(array('price' => '26', 'after_save' => 'approve'));
pin('a moderator kept off the listings neither saves nor approves', array(array("error:You don't have enough permissions"), '24000000', '0', 0), $denied);
test_sign_in_admin($adminId);

/* ----------------------------------------------------------------------------
 * The page editor's save.
 * ------------------------------------------------------------------------- */

$pagePost = array(
    'page'            => 'pages',
    'action'          => 'edit_post',
    'id'              => (string)$pageId,
    's_internal_name' => 'about-our-shop',
    'b_link'          => '1',
    'meta'            => array('template' => 'template-landing.php'),
    'en_US#s_title'   => 'About our shop',
    'en_US#s_text'    => '<p>The edited English body.</p>',
    'es_ES#s_title'   => 'Sobre nuestra tienda',
    'es_ES#s_text'    => '<p>El cuerpo editado.</p>',
);

harness_section('the page save is guarded and reports success');

$stored = row($admin, 't_pages', 'pk_i_id', $pageId);
$result = drive(PagesNotDrawn::class, $pagePost, array('page' => 'pages', 'action' => 'edit_post'), false);
pin('the token is checked before anything is written', array(array('error:Probable invalid request.'), $stored), array($result['messages'], row($admin, 't_pages', 'pk_i_id', $pageId)));
$result = drive(PagesNotDrawn::class, $pagePost, array('page' => 'pages', 'action' => 'edit_post'));
pin('the admin is told it saved', array('ok:The page has been updated'), $result['messages']);
pin('...and stays on the page', osc_admin_base_url(true) . '?page=pages&action=edit&id=' . $pageId, $result['redirect']);

harness_section('the page save writes the columns its fields feed');

pin(
    'the page row carries what was posted',
    array(
        's_internal_name' => 'about-our-shop',
        'b_link'          => '1',
        's_meta'          => '{"template":"template-landing.php"}',
    ),
    only(row($admin, 't_pages', 'pk_i_id', $pageId), array('s_internal_name', 'b_link', 's_meta'))
);

harness_section('the page save writes both locale rows, each its own');

pin(
    'the English title and body are the English ones',
    array('s_title' => 'About our shop', 's_text' => '<p>The edited English body.</p>'),
    only(locale_row($admin, 't_pages_description', 'fk_i_pages_id', $pageId, 'en_US'), array('s_title', 's_text'))
);
pin(
    'the Spanish title and body are the Spanish ones',
    array('s_title' => 'Sobre nuestra tienda', 's_text' => '<p>El cuerpo editado.</p>'),
    only(locale_row($admin, 't_pages_description', 'fk_i_pages_id', $pageId, 'es_ES'), array('s_title', 's_text'))
);

harness_section('the page save reads the switch, not the record');

$pagePost['b_link'] = '';
drive(PagesNotDrawn::class, $pagePost, array('page' => 'pages', 'action' => 'edit_post'));
pin('an unticked footer switch clears b_link', '0', row($admin, 't_pages', 'pk_i_id', $pageId)['b_link']);

harness_section('the page save refuses what it cannot store');

$noTitle                   = $pagePost;
$noTitle['en_US#s_title']  = '';
$noTitle['es_ES#s_title']  = '';
$noTitle['en_US#s_text']   = '<p>Body with no title anywhere.</p>';
$result                    = drive(PagesNotDrawn::class, $noTitle, array('page' => 'pages', 'action' => 'edit_post'));
pin(
    'a page with no title in any locale is refused',
    "The page couldn't be updated, at least one title should not be empty",
    \mindstellar\admin\form\StaticPageForm::failure()['message'] ?? null
);
pin('and the editor shows it, not a flash', array(), $result['messages']);
pin(
    'and its body is not written',
    '<p>The edited English body.</p>',
    locale_row($admin, 't_pages_description', 'fk_i_pages_id', $pageId, 'en_US')['s_text']
);

$noName                    = $pagePost;
$noName['s_internal_name'] = '';
$result                    = drive(PagesNotDrawn::class, $noName, array('page' => 'pages', 'action' => 'edit_post'));
pin(
    'a page with no internal name is refused',
    'You have to set an internal name',
    \mindstellar\admin\form\StaticPageForm::failure()['message'] ?? null
);

$reserved                    = $pagePost;
$reserved['s_internal_name'] = 'contact';
$result                      = drive(PagesNotDrawn::class, $reserved, array('page' => 'pages', 'action' => 'edit_post'));
pin(
    'an internal name that would shadow a core route is refused',
    'You have to set a different internal name',
    \mindstellar\admin\form\StaticPageForm::failure()['message'] ?? null
);
pin(
    'and the page keeps the name it had',
    'about-our-shop',
    row($admin, 't_pages', 'pk_i_id', $pageId)['s_internal_name']
);

$apiSlug                    = $pagePost;
$apiSlug['s_internal_name'] = 'api';
$result                     = drive(PagesNotDrawn::class, $apiSlug, array('page' => 'pages', 'action' => 'edit_post'));
pin(
    'the API\'s /api/ prefix is refused as an internal name',
    'A slug of "api", or one starting with "api/", is reserved for the site\'s API. Choose another.',
    \mindstellar\admin\form\StaticPageForm::failure()['message'] ?? null
);
pin('and the page keeps its name', 'about-our-shop', row($admin, 't_pages', 'pk_i_id', $pageId)['s_internal_name']);

harness_section('a new page with only a title gets its internal name from it');

$newPage = array(
    'page'          => 'pages',
    'action'        => 'add_post',
    'en_US#s_title' => 'Shipping & returns',
    'en_US#s_text'  => '<p>Posted in 3 days.</p>',
);
$result = drive(PagesNotDrawn::class, $newPage, array('page' => 'pages', 'action' => 'add_post'));
pin('it is saved and the admin goes back to the list', array('ok:The page has been added'), $result['messages']);
$created = $admin->query('SELECT s_internal_name FROM ' . DB_TABLE_PREFIX . "t_pages WHERE s_internal_name LIKE 'shipping%'")->fetch_all(MYSQLI_ASSOC);
pin('the name comes from the title', array(array('s_internal_name' => osc_sanitizeString('Shipping & returns'))), $created);

$result = drive(PagesNotDrawn::class, $newPage, array('page' => 'pages', 'action' => 'add_post'));
pin('a second page with the same title is saved with a different name', array('ok:The page has been added'), $result['messages']);
pin(
    'and the two names differ',
    2,
    (int) $admin->query('SELECT COUNT(DISTINCT s_internal_name) FROM ' . DB_TABLE_PREFIX . "t_pages WHERE s_internal_name LIKE 'shipping%'")->fetch_row()[0]
);

$empty = $newPage;
$empty['en_US#s_title'] = '';
$result = drive(PagesNotDrawn::class, $empty, array('page' => 'pages', 'action' => 'add_post'));
pin(
    'no title and no name asks for the title',
    array("The page couldn't be added, at least one title should not be empty", array()),
    array(\mindstellar\admin\form\StaticPageForm::failure()['message'] ?? null, $result['messages'])
);

/* ----------------------------------------------------------------------------
 * The page editor's save is the declaration's, not the controller's.
 * ------------------------------------------------------------------------- */

harness_section('the page controller reads no editor field out of the request');

// What stops the screen drifting back: a controller that reads one of these again is a
// second front door onto the same columns, and the two would sanitise differently.
$pagesCtrl = (string)file_get_contents(
    ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminPages.php'
);
foreach (array('s_internal_name', 'b_link') as $field) {
    check(
        'CAdminPages no longer reads "' . $field . '" itself',
        !preg_match('/Params::getParam[A-Za-z]*\(\s*\047' . preg_quote($field, '/') . '\047/', $pagesCtrl)
    );
}
check(
    'and it no longer sifts the whole request for the per-locale names',
    strpos($pagesCtrl, "preg_match('|(.+?)#(.+)|'") === false
);

harness_section('a page that switches to the Page builder');

\mindstellar\pages\PageTemplateRegistry::getInstance()->register('core.page_builder', array('label' => 'Page builder', 'builder' => true, 'render' => static function () {}));
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_widget WHERE s_location = 'page.$pageId'");
$toBuilder         = $pagePost;
$toBuilder['meta'] = array('template' => 'core.page_builder');
$result            = drive(PagesNotDrawn::class, $toBuilder, array('page' => 'pages', 'action' => 'edit_post'));
pin('opens its blocks', osc_admin_base_url(true) . '?page=pages&action=blocks&id=' . $pageId, $result['redirect']);
$seeded = $admin->query('SELECT s_type FROM ' . DB_TABLE_PREFIX . "t_widget WHERE s_location = 'page.$pageId'")->fetch_all();
pin('...and keeps its text as a Page text block', array(array('core.page_text')), $seeded);
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_widget WHERE s_location = 'page.$pageId'");

harness_section('a page whose text is in a language that is off');

// English (UK) is the only language on; the page was written while English (US) was.
seed_locale($admin, 'en_GB', 'English (UK)');
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_locale SET b_enabled = 0 WHERE pk_c_code IN ('en_US', 'es_ES')");
View::getInstance()->_erase('locales');
$oldPageId = seed_page($admin, 'old-page', 'Old page', 0);
seed_exec(
    $admin,
    "INSERT INTO {$prefix}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES (?, ?, '', '')",
    'is',
    array($oldPageId, 'es_ES')
);
pin(
    'the off language with text is offered, the empty one is not',
    array('en_US' => 'English'),
    \mindstellar\admin\ui\Field::offLocales(Page::getInstance()->findByPrimaryKey($oldPageId)['locale'], array('s_title', 's_text'))
);

// The form is declared once a request, for the page being saved; each save here is a new request.
$newRequest = static function (): void {
    $registry = \mindstellar\settings\SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $declared = $entries->getValue($registry);
    unset($declared[\mindstellar\admin\form\StaticPageForm::PAGE_ID]);
    $entries->setValue($registry, $declared);
};
$newRequest();

$offPost = array(
    'page'            => 'pages',
    'action'          => 'edit_post',
    'id'              => (string)$oldPageId,
    's_internal_name' => 'old-page',
    'en_GB#s_title'   => 'Old page (UK)',
    'en_GB#s_text'    => '<p>Copied over.</p>',
    'en_US#s_title'   => 'Old page, edited',
    'en_US#s_text'    => '<p>Edited while off.</p>',
);
$result = drive('CAdminPages', $offPost, array('page' => 'pages', 'action' => 'edit_post'));
pin('it saves', array('ok:The page has been updated'), $result['messages']);
pin(
    'the main language is stored',
    array('s_title' => 'Old page (UK)', 's_text' => '<p>Copied over.</p>'),
    only(locale_row($admin, 't_pages_description', 'fk_i_pages_id', $oldPageId, 'en_GB'), array('s_title', 's_text'))
);
pin(
    'and the edit to the off language is stored too',
    array('s_title' => 'Old page, edited', 's_text' => '<p>Edited while off.</p>'),
    only(locale_row($admin, 't_pages_description', 'fk_i_pages_id', $oldPageId, 'en_US'), array('s_title', 's_text'))
);

unset($offPost['en_US#s_title'], $offPost['en_US#s_text']);
$newRequest();
drive('CAdminPages', $offPost, array('page' => 'pages', 'action' => 'edit_post'));
pin(
    'a save that does not post the off language keeps its text',
    array('s_title' => 'Old page, edited', 's_text' => '<p>Edited while off.</p>'),
    only(locale_row($admin, 't_pages_description', 'fk_i_pages_id', $oldPageId, 'en_US'), array('s_title', 's_text'))
);

harness_section('a listing whose text is in a language that is off');

// Still English (UK) only. The listing was written in English (US) and Spanish, both off now.
$offItem = array(
    'title'       => array('en_GB' => 'A blue bicycle (UK)', 'en_US' => 'A blue bicycle, edited'),
    'description' => array('en_GB' => '<p>Copied over.</p>', 'en_US' => '<p>Edited while off.</p>'),
) + $itemPost;
$result = drive('CAdminItems', $offItem, array('page' => 'items', 'action' => 'item_edit_post'));
pin('it saves', array('ok:Changes saved'), $result['messages']);
pin(
    'the main language is stored',
    array('s_title' => 'A blue bicycle (UK)', 's_description' => '<p>Copied over.</p>'),
    only(locale_row($admin, 't_item_description', 'fk_i_item_id', $itemId, 'en_GB'), array('s_title', 's_description'))
);
pin(
    'and the edit to the off language is stored too',
    array('s_title' => 'A blue bicycle, edited', 's_description' => '<p>Edited while off.</p>'),
    only(locale_row($admin, 't_item_description', 'fk_i_item_id', $itemId, 'en_US'), array('s_title', 's_description'))
);
pin(
    'an off language not posted keeps its text',
    array('s_title' => 'Una bici azul', 's_description' => '<p>El cuerpo editado.</p>'),
    only(locale_row($admin, 't_item_description', 'fk_i_item_id', $itemId, 'es_ES'), array('s_title', 's_description'))
);

seed_locale($admin, 'de_DE', 'Deutsch');
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_locale SET b_enabled = 0 WHERE pk_c_code = 'de_DE'");
$offItem['title']       = array('en_GB' => 'A blue bicycle (UK)', 'de_DE' => 'Nicht hier');
$offItem['description'] = array('en_GB' => '<p>Copied over.</p>', 'de_DE' => '<p>Nicht hier.</p>');
drive('CAdminItems', $offItem, array('page' => 'items', 'action' => 'item_edit_post'));
pin(
    'a language the listing has no text in is still dropped',
    0,
    (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_item_description WHERE fk_i_item_id = $itemId AND fk_c_locale_code = 'de_DE'")->fetch_row()[0]
);
pin(
    'and a save that does not post the off language keeps its text',
    array('s_title' => 'A blue bicycle, edited', 's_description' => '<p>Edited while off.</p>'),
    only(locale_row($admin, 't_item_description', 'fk_i_item_id', $itemId, 'en_US'), array('s_title', 's_description'))
);

exit(harness_result());

/* file end: ./tests/unit/admin/admin-editor-save.php */
