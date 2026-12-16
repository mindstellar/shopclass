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
 * Two-sided contract for core page routing: the URLs core builds, and what the
 * rewrite table makes of them again.
 *
 * Build side pins every core osc_*_url() byte for byte with friendly URLs on and
 * off -- these strings live in sent emails and search indexes, so a changed one is
 * a broken link, not a refactor. Parse side feeds real URIs through the compiled
 * rules and pins the resolved parameters. Together they let the route definitions
 * move behind a shared table and stay provably the same.
 *
 * Quirks are pinned as they are, not as they should be: an empty secret still
 * leaves a trailing slash, and the search rule is the only one without /?.
 * Structures using {CATEGORIES} need a Category lookup and belong in the DB-backed
 * lane.  Usage:  php tests/unit/core/core-routing.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// The shipped defaults (basic_data.sql). Paths an admin can rename are inputs, so
// the table is stated here rather than read from a database.
foreach (array(
    'rewrite_item_url'                  => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_page_url'                  => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'                   => '{CATEGORIES}',
    'rewrite_search_url'                => 'search',
    'rewrite_contact'                   => 'contact',
    'rewrite_feed'                      => 'feed',
    'rewrite_language'                  => 'language',
    'rewrite_item_mark'                 => 'item/mark',
    'rewrite_item_send_friend'          => 'item/send-friend',
    'rewrite_item_contact'              => 'item/contact',
    'rewrite_item_new'                  => 'item/new',
    'rewrite_item_activate'             => 'item/activate',
    'rewrite_item_edit'                 => 'item/edit',
    'rewrite_item_delete'               => 'item/delete',
    'rewrite_item_resource_delete'      => 'resource/delete',
    'rewrite_user_login'                => 'user/login',
    'rewrite_user_dashboard'            => 'user/dashboard',
    'rewrite_user_logout'               => 'user/logout',
    'rewrite_user_register'             => 'user/register',
    'rewrite_user_activate'             => 'user/activate',
    'rewrite_user_activate_alert'       => 'alert/confirm',
    'rewrite_user_profile'              => 'user/profile',
    'rewrite_user_items'                => 'user/items',
    'rewrite_user_alerts'               => 'user/alerts',
    'rewrite_messages'                  => 'user/messages',
    'rewrite_messages_thread'           => 'user/messages',
    'rewrite_billing_wallet'            => 'user/credits',
    'rewrite_billing_buy'               => 'user/credits/buy',
    'rewrite_billing_orders'            => 'user/orders',
    'rewrite_user_recover'              => 'user/recover',
    'rewrite_user_forgot'               => 'user/forgot',
    'rewrite_user_change_password'      => 'password/change',
    'rewrite_user_change_email'         => 'email/change',
    'rewrite_user_change_username'      => 'username/change',
    'rewrite_user_change_email_confirm' => 'email/confirm',
) as $name => $value) {
    osc_set_preference($name, $value);
}

// en_US is the default; es_ES and en_GB carry a URL prefix.
test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference('language', 'en_US');
osc_set_preference('language_prefixes', '{"es_ES":{"p":"es"},"en_GB":{"p":"en-gb"}}');

// The listing, category, alert and user of the page.
View::getInstance()->_exportVariableToView('item', array('pk_i_id' => '42'));
View::getInstance()->_exportVariableToView('category', array('pk_i_id' => '7'));
View::getInstance()->_exportVariableToView('alerts', array(array('pk_i_id' => '3', 's_secret' => 'ALSEC')));
View::getInstance()->_exportVariableToView('user', array('s_email' => 'a b@example.com'));
$token = osc_csrf_token_url();

/* ------------------------------------------------------------------ build side */

$BUILD = array(
    'contact'                  => array('osc_contact_url', array()),
    'item post'                => array('osc_item_post_url', array()),
    'item post in category'    => array('osc_item_post_url_in_category', array()),
    'dashboard'                => array('osc_user_dashboard_url', array()),
    'logout'                   => array('osc_user_logout_url', array()),
    'login'                    => array('osc_user_login_url', array()),
    'register'                 => array('osc_register_account_url', array()),
    'account activate'         => array('osc_user_activate_url', array(5, 'CODE')),
    'resend activation'        => array('osc_user_resend_activation_link', array(5, 'a@b.c')),
    'alerts'                   => array('osc_user_alerts_url', array()),
    'alert activate'           => array('osc_user_activate_alert_url', array(3, 'SEC', 'a b@example.com')),
    'alert unsubscribe'        => array('osc_user_unsubscribe_alert_url', array()),
    'profile'                  => array('osc_user_profile_url', array()),
    'my listings'              => array('osc_user_list_items_url', array()),
    'my listings page'         => array('osc_user_list_items_url', array(2)),
    'my listings type'         => array('osc_user_list_items_url', array('', 'active')),
    'my listings page+type'    => array('osc_user_list_items_url', array(2, 'active')),
    'change email'             => array('osc_change_user_email_url', array()),
    'change username'          => array('osc_change_user_username_url', array()),
    'change email confirm'     => array('osc_change_user_email_confirm_url', array(5, 'CODE')),
    'change password'          => array('osc_change_user_password_url', array()),
    'recover password'         => array('osc_recover_user_password_url', array()),
    'forgot password confirm'  => array('osc_forgot_user_password_confirm_url', array(5, 'CODE')),
    'admin forgot confirm'     => array('osc_forgot_admin_password_confirm_url', array(1, 'CODE')),
    'change language'          => array('osc_change_language_url', array('es_ES')),
    'item edit'                => array('osc_item_edit_url', array('SEC', 42)),
    'item edit no secret'      => array('osc_item_edit_url', array('', 42)),
    'item delete'              => array('osc_item_delete_url', array('SEC', 42)),
    'item delete no secret'    => array('osc_item_delete_url', array('', 42)),
    'item activate'            => array('osc_item_activate_url', array('SEC', 42)),
    'item activate no secret'  => array('osc_item_activate_url', array('', 42)),
    'resource delete'          => array('osc_item_resource_delete_url', array(8, 42, 'CD', 'SEC')),
    'resource delete no secret' => array('osc_item_resource_delete_url', array(8, 42, 'CD')),
    'send to friend'           => array('osc_item_send_friend_url', array()),
    'item no friendly url'     => array('osc_item_url_ns', array(42, '')),
    'item no friendly url +locale' => array('osc_item_url_ns', array(42, 'es_ES')),
    'admin item edit'          => array('osc_item_admin_edit_url', array(42)),
);

$EXPECTED_OFF = array(
    'contact'                  => 'http://example.com/index.php?page=contact',
    'item post'                => 'http://example.com/index.php?page=item&action=item_add',
    'item post in category'    => 'http://example.com/index.php?page=item&action=item_add&catId=7',
    'dashboard'                => 'http://example.com/index.php?page=user&action=dashboard',
    'logout'                   => 'http://example.com/index.php?page=main&action=logout',
    'login'                    => 'http://example.com/index.php?page=login',
    'register'                 => 'http://example.com/index.php?page=register&action=register',
    'account activate'         => 'http://example.com/index.php?page=register&action=validate&id=5&code=CODE',
    'resend activation'        => 'http://example.com/index.php?page=login&action=resend&id=5&email=a@b.c',
    'alerts'                   => 'http://example.com/index.php?page=user&action=alerts',
    'alert activate'           => 'http://example.com/index.php?page=user&action=activate_alert'
        . '&email=a+b%40example.com&secret=SEC&id=3',
    'alert unsubscribe'        => 'http://example.com/index.php?page=user&action=unsub_alert'
        . '&email=a+b%40example.com&secret=ALSEC&id=3',
    'profile'                  => 'http://example.com/index.php?page=user&action=profile',
    'my listings'              => 'http://example.com/index.php?page=user&action=items',
    'my listings page'         => 'http://example.com/index.php?page=user&action=items&iPage=2',
    'my listings type'         => 'http://example.com/index.php?page=user&action=items&itemType=active',
    'my listings page+type'    => 'http://example.com/index.php?page=user&action=items&iPage=2&itemType=active',
    'change email'             => 'http://example.com/index.php?page=user&action=change_email',
    'change username'          => 'http://example.com/index.php?page=user&action=change_username',
    'change email confirm'     => 'http://example.com/index.php?page=user&action=change_email_confirm'
        . '&userId=5&code=CODE',
    'change password'          => 'http://example.com/index.php?page=user&action=change_password',
    'recover password'         => 'http://example.com/index.php?page=login&action=recover',
    'forgot password confirm'  => 'http://example.com/index.php?page=login&action=forgot&userId=5&code=CODE',
    'admin forgot confirm'     => 'http://example.com/oc-admin/index.php?page=login&action=forgot'
        . '&adminId=1&code=CODE',
    'change language'          => 'http://example.com/index.php?page=language&locale=es_ES',
    'item edit'                => 'http://example.com/index.php?page=item&action=item_edit&id=42&secret=SEC',
    'item edit no secret'      => 'http://example.com/index.php?page=item&action=item_edit&id=42',
    'item delete'              => 'http://example.com/index.php?page=item&action=item_delete&id=42&secret=SEC',
    'item delete no secret'    => 'http://example.com/index.php?page=item&action=item_delete&id=42&' . $token,
    'item activate'            => 'http://example.com/index.php?page=item&action=activate&id=42&secret=SEC',
    'item activate no secret'  => 'http://example.com/index.php?page=item&action=activate&id=42',
    'resource delete'          => 'http://example.com/index.php?page=item&action=deleteResources'
        . '&id=8&item=42&code=CD&secret=SEC',
    'resource delete no secret' => 'http://example.com/index.php?page=item&action=deleteResources'
        . '&id=8&item=42&code=CD',
    'send to friend'           => 'http://example.com/index.php?page=item&action=send_friend&id=42',
    'item no friendly url'     => 'http://example.com/index.php?page=item&id=42',
    'item no friendly url +locale' => 'http://example.com/index.php?page=item&id=42&lang=es',
    'admin item edit'          => 'http://example.com/oc-admin/index.php?page=items&action=item_edit&id=42',
);

// An admin URL and the two query-only helpers ignore the friendly-URL switch.
$EXPECTED_ON = array(
    'contact'                  => 'http://example.com/contact',
    'item post'                => 'http://example.com/item/new',
    'item post in category'    => 'http://example.com/item/new/7',
    'dashboard'                => 'http://example.com/user/dashboard',
    'logout'                   => 'http://example.com/user/logout',
    'login'                    => 'http://example.com/user/login',
    'register'                 => 'http://example.com/user/register',
    'account activate'         => 'http://example.com/user/activate/5/CODE',
    'resend activation'        => $EXPECTED_OFF['resend activation'],
    'alerts'                   => 'http://example.com/user/alerts',
    'alert activate'           => 'http://example.com/alert/confirm/3/SEC/a+b%40example.com',
    'alert unsubscribe'        => $EXPECTED_OFF['alert unsubscribe'],
    'profile'                  => 'http://example.com/user/profile',
    'my listings'              => 'http://example.com/user/items',
    'my listings page'         => 'http://example.com/user/items?iPage=2',
    'my listings type'         => 'http://example.com/user/items?itemType=active',
    'my listings page+type'    => 'http://example.com/user/items?iPage=2&itemType=active',
    'change email'             => 'http://example.com/email/change',
    'change username'          => 'http://example.com/username/change',
    'change email confirm'     => 'http://example.com/email/confirm/5/CODE',
    'change password'          => 'http://example.com/password/change',
    'recover password'         => 'http://example.com/user/recover',
    'forgot password confirm'  => 'http://example.com/user/forgot/5/CODE',
    'admin forgot confirm'     => $EXPECTED_OFF['admin forgot confirm'],
    'change language'          => 'http://example.com/language/es_ES',
    'item edit'                => 'http://example.com/item/edit/42/SEC',
    'item edit no secret'      => 'http://example.com/item/edit/42/',
    'item delete'              => 'http://example.com/item/delete/42/SEC',
    'item delete no secret'    => 'http://example.com/item/delete/42/?' . $token,
    'item activate'            => 'http://example.com/item/activate/42/SEC',
    'item activate no secret'  => 'http://example.com/item/activate/42/',
    'resource delete'          => 'http://example.com/resource/delete/8/42/CD/SEC',
    'resource delete no secret' => 'http://example.com/resource/delete/8/42/CD',
    'send to friend'           => 'http://example.com/item/send-friend/42',
    'item no friendly url'     => $EXPECTED_OFF['item no friendly url'],
    'item no friendly url +locale' => $EXPECTED_OFF['item no friendly url +locale'],
    'admin item edit'          => $EXPECTED_OFF['admin item edit'],
);

foreach (array('off' => $EXPECTED_OFF, 'on' => $EXPECTED_ON) as $mode => $expected) {
    harness_section('URLs core builds, friendly URLs ' . $mode);
    osc_set_preference('rewriteEnabled', $mode === 'on' ? '1' : '0');
    foreach ($BUILD as $label => $call) {
        pin($label, $expected[$label], call_user_func_array($call[0], $call[1]));
    }
}

/* -------------------------------------- routes reached through other helpers */

// hItems, hUsers, hBilling and hViews each delegate a one-line helper to the table;
// the route each one names is pinned here directly.
$VIA_TABLE = array(
    'report spam'      => array('item_mark', array('as' => 'spam', 'id' => 42)),
    'report bad category' => array('item_mark', array('as' => 'badcat', 'id' => 42)),
    'public profile by name' => array('user_pub_profile', array('username' => 'jo')),
    'public profile by id' => array('user_pub_profile_id', array('id' => 5)),
    'credit wallet'    => array('billing_wallet', array()),
    'buy credit'       => array('billing_buy', array()),
    'orders'           => array('billing_orders', array()),
    'addresses'        => array('user_addresses', array()),
    'receipt'          => array('billing_receipt', array('id' => 42)),
    'invoice'          => array('billing_document', array('id' => 42)),
    'feature a listing' => array('billing_upgrade', array('itemId' => 42)),
    'pay for a held listing' => array('billing_publish', array('itemId' => 42)),
    'buy an account upgrade' => array('billing_account_upgrade', array('feature' => 'listing.slot')),
    'feature a listing, named feature' => array('billing_upgrade', array('itemId' => 42, 'feature' => 'top ad')),
    'view beacon'      => array('item_view_beacon', array('id' => 42)),
    'export my data'   => array('user_export', array('id' => 5, 'secret' => 'a/b')),
    'delete my account' => array('user_delete', array()),
    'delete a comment' => array('item_delete_comment', array('id' => 42, 'comment' => 9)),
    'inbox'            => array('messages', array()),
    'thread'           => array('messages_thread', array('id' => 7)),
    'static page, query form' => array('page', array('id' => 3)),
    'static page, query form in locale' => array('page', array('id' => 3, 'lang' => 'es_ES')),
);

$VIA_OFF = array(
    'report spam'      => 'http://example.com/index.php?page=item&action=mark&as=spam&id=42',
    'report bad category' => 'http://example.com/index.php?page=item&action=mark&as=badcat&id=42',
    'public profile by name' => 'http://example.com/index.php?page=user&action=pub_profile&username=jo',
    'public profile by id' => 'http://example.com/index.php?page=user&action=pub_profile&id=5',
    'credit wallet'    => 'http://example.com/index.php?page=billing',
    'buy credit'       => 'http://example.com/index.php?page=billing&action=buy',
    'orders'           => 'http://example.com/index.php?page=billing&action=orders',
    'addresses'        => 'http://example.com/index.php?page=user&action=addresses',
    'receipt'          => 'http://example.com/index.php?page=billing&action=receipt&id=42',
    'invoice'          => 'http://example.com/index.php?page=billing&action=document&id=42',
    'feature a listing' => 'http://example.com/index.php?page=billing&action=upgrade&itemId=42',
    'pay for a held listing' => 'http://example.com/index.php?page=billing&action=publish&itemId=42',
    'buy an account upgrade' => 'http://example.com/index.php?page=billing&action=account_upgrade&feature=listing.slot',
    'feature a listing, named feature' => 'http://example.com/index.php?page=billing&action=upgrade'
        . '&itemId=42&feature=top%20ad',
    'view beacon'      => 'http://example.com/index.php?page=item&action=view_beacon&id=42',
    'export my data'   => 'http://example.com/index.php?page=user&action=export&id=5&secret=a%2Fb',
    'delete my account' => 'http://example.com/index.php?page=user&action=delete',
    'delete a comment' => 'http://example.com/index.php?page=item&action=delete_comment&id=42&comment=9',
    'inbox'            => 'http://example.com/index.php?page=messages',
    'thread'           => 'http://example.com/index.php?page=messages&id=7',
    'static page, query form' => 'http://example.com/index.php?page=page&id=3',
    'static page, query form in locale' => 'http://example.com/index.php?page=page&id=3&lang=es',
);

$VIA_ON = array(
    'report spam'      => 'http://example.com/item/mark/spam/42',
    'report bad category' => 'http://example.com/item/mark/badcat/42',
    'public profile by name' => 'http://example.com/user/profile/jo',
    'public profile by id' => 'http://example.com/user/profile/5',
    'credit wallet'    => 'http://example.com/user/credits',
    'buy credit'       => 'http://example.com/user/credits/buy',
    'orders'           => 'http://example.com/user/orders',
    'addresses'        => 'http://example.com/user/addresses',
    'receipt'          => $VIA_OFF['receipt'],
    'invoice'          => $VIA_OFF['invoice'],
    'feature a listing' => $VIA_OFF['feature a listing'],
    'pay for a held listing' => $VIA_OFF['pay for a held listing'],
    'buy an account upgrade' => $VIA_OFF['buy an account upgrade'],
    'feature a listing, named feature' => $VIA_OFF['feature a listing, named feature'],
    'view beacon'      => $VIA_OFF['view beacon'],
    'export my data'   => $VIA_OFF['export my data'],
    'delete my account' => $VIA_OFF['delete my account'],
    'delete a comment' => $VIA_OFF['delete a comment'],
    'inbox'            => 'http://example.com/user/messages',
    'thread'           => 'http://example.com/user/messages/7',
    'static page, query form' => $VIA_OFF['static page, query form'],
    'static page, query form in locale' => $VIA_OFF['static page, query form in locale'],
);

foreach (array('off' => $VIA_OFF, 'on' => $VIA_ON) as $mode => $expected) {
    harness_section('routes other helpers delegate, friendly URLs ' . $mode);
    osc_set_preference('rewriteEnabled', $mode === 'on' ? '1' : '0');
    foreach ($VIA_TABLE as $label => $call) {
        pin($label, $expected[$label], osc_core_url($call[0], $call[1]));
    }
}

/* ------------------------------------------------- permalink structures */

// The three structures an admin can rewrite. Both the pattern that matches an
// incoming URL and the link a theme prints come from the same row, so the pairs
// below are asserted together: change one and the other has to move with it.
use mindstellar\routing\CoreRoutes;

/** Swap one structure in, run $fn, put the table back. */
function withStructure(string $pref, string $value, callable $fn)
{
    $was = osc_get_preference($pref);
    osc_set_preference($pref, $value);
    $out = $fn();
    osc_set_preference($pref, $was);

    return $out;
}

harness_section('listing permalinks');

pin(
    'the default structure builds a path',
    'blue-bike_i42',
    CoreRoutes::expand('item', array('ITEM_ID' => 42, 'ITEM_TITLE' => 'blue-bike'))
);
pin(
    'a structure with categories and a city fills all four',
    'vehicles/cars/pune/blue-bike_i42',
    withStructure('rewrite_item_url', '{CATEGORIES}/{ITEM_CITY}/{ITEM_TITLE}_i{ITEM_ID}', static function () {
        return CoreRoutes::expand('item', array(
            'ITEM_ID' => 42, 'ITEM_TITLE' => 'blue-bike',
            'ITEM_CITY' => 'pune', 'CATEGORIES' => 'vehicles/cars',
        ));
    })
);
// A '?' in a structure is stripped, not treated as a query separator.
pin(
    'a question mark in the structure is dropped',
    'blue-bikei42',
    withStructure('rewrite_item_url', '{ITEM_TITLE}?i{ITEM_ID}', static function () {
        return CoreRoutes::expand('item', array('ITEM_ID' => 42, 'ITEM_TITLE' => 'blue-bike'));
    })
);
// The language prefix is removed before the rules run, so no rule reads a language.
pin(
    'the id is captured wherever it sits',
    array(
        '^i([0-9]+)-.*\?comments-page=([0-9al]*)$'
            => 'index.php?page=item&id=$1&comments-page=$2',
        '^i([0-9]+)-.*$'                       => 'index.php?page=item&id=$1',
    ),
    withStructure('rewrite_item_url', 'i{ITEM_ID}-{ITEM_TITLE}', static function () {
        return CoreRoutes::templateRules('item');
    })
);

harness_section('page permalinks');

pin(
    'the default structure builds a path',
    'about-us-p3',
    CoreRoutes::expand('page', array('PAGE_ID' => 3, 'PAGE_SLUG' => 'about-us'))
);
pin(
    'a slug needing escaping is escaped',
    'sobre-n%C3%B3s-p3',
    CoreRoutes::expand('page', array('PAGE_ID' => 3, 'PAGE_SLUG' => 'sobre-nós'))
);
pin(
    'the default structure captures both id and slug',
    array(
        '^([\p{L}\p{N}_\-,]+)-p([0-9]+)/?$' => 'index.php?page=page&id=$2&slug=$1',
    ),
    CoreRoutes::templateRules('page')
);
pin(
    'a structure with only the id captures only the id',
    array(
        '^page/([0-9]+)/?$' => 'index.php?page=page&id=$1',
    ),
    withStructure('rewrite_page_url', 'page/{PAGE_ID}', static function () {
        return CoreRoutes::templateRules('page');
    })
);
pin(
    'a structure with only the slug captures only the slug',
    array(
        '^([\p{L}\p{N}_\-,]+)/?$' => 'index.php?page=page&slug=$1',
    ),
    withStructure('rewrite_page_url', '{PAGE_SLUG}', static function () {
        return CoreRoutes::templateRules('page');
    })
);

harness_section('category permalinks');

pin(
    'the default structure is the whole slug path',
    'vehicles/cars',
    CoreRoutes::expand('category', array('CATEGORIES' => 'vehicles/cars'))
);
pin(
    'the older CATEGORY_SLUG spelling is still filled in',
    'cars-c7',
    withStructure('rewrite_cat_url', '{CATEGORY_SLUG}-c{CATEGORY_ID}', static function () {
        return CoreRoutes::expand('category', array('CATEGORY_SLUG' => 'cars', 'CATEGORY_ID' => 7));
    })
);
pin(
    'the default structure pages under itself',
    array(
        '^(.+)/([0-9]+)$' => 'index.php?page=search&sCategory=$1&iPage=$2',
        '^(.+)/?$'        => 'index.php?page=search&sCategory=$1',
    ),
    CoreRoutes::templateRules('category')
);
// The first placeholder present decides which capture answers sCategory. The page
// number is the capture after the structure's own, whatever it captured -- a
// two-part structure used to read its second capture as the page number.
pin(
    'a name-then-id structure resolves on the name, and pages after both',
    array(
        '^([^/]+)-c([0-9]+)/([0-9]+)$' => 'index.php?page=search&sCategory=$1&iPage=$3',
        '^([^/]+)-c([0-9]+)/?$'        => 'index.php?page=search&sCategory=$1',
    ),
    withStructure('rewrite_cat_url', '{CATEGORY_NAME}-c{CATEGORY_ID}', static function () {
        return CoreRoutes::templateRules('category');
    })
);

harness_section('structures that would answer the wrong page');

// An empty structure would compile to '^/?$' and answer the site's front page.
foreach (array('item' => 'rewrite_item_url', 'page' => 'rewrite_page_url',
    'category' => 'rewrite_cat_url') as $tpl => $pref) {
    pin(
        'an empty ' . $tpl . ' structure produces no rule at all',
        array(),
        withStructure($pref, '', static function () use ($tpl) {
            return CoreRoutes::templateRules($tpl);
        })
    );
    pin(
        'a whitespace-only ' . $tpl . ' structure produces no rule either',
        array(),
        withStructure($pref, '   ', static function () use ($tpl) {
            return CoreRoutes::templateRules($tpl);
        })
    );
}

// A placeholder written twice captures twice, so every later one shifts along.
pin(
    'a repeated placeholder does not misplace the ones after it',
    array(
        '^([0-9]+)/([\p{L}\p{N}_\-,]+)-([0-9]+)/?$' => 'index.php?page=page&id=$1&slug=$2',
    ),
    withStructure('rewrite_page_url', '{PAGE_ID}/{PAGE_SLUG}-{PAGE_ID}', static function () {
        return CoreRoutes::templateRules('page');
    })
);

harness_section('a value that would otherwise escape its parameter');

osc_set_preference('rewriteEnabled', '1');
pin(
    'a listing filter carrying a separator is encoded',
    'http://example.com/user/items?itemType=a%26b%3Dc',
    osc_core_url('user_items', array('itemType' => 'a&b=c'))
);
osc_set_preference('rewriteEnabled', '0');
pin(
    'and encoded with friendly URLs off too',
    'http://example.com/index.php?page=user&action=items&itemType=a%26b%3Dc',
    osc_core_url('user_items', array('itemType' => 'a&b=c'))
);

/* ------------------------------------------------------- the language in a URL */

harness_section('URLs carry the language of the page');

$listing = array('pk_i_id' => 42, 's_title' => 'blue bike', 's_city' => '', 'fk_i_category_id' => 7);
View::getInstance()->_exportVariableToView('page', array(
    'pk_i_id' => 3, 's_internal_name' => 'about-us',
    'locale' => array('en_US' => array('s_title' => 'About us')),
));
$LANG_BUILD = array(
    'listing'  => static fn () => osc_item_url_from_item($listing),
    'page'     => static fn () => osc_static_page_url(),
    'contact'  => static fn () => osc_contact_url(),
    'user'     => static fn () => osc_user_dashboard_url(),
    'register' => static fn () => osc_register_account_url(),
);
$LANG_EXPECTED = array(
    'on' => array(
        'listing'  => 'http://example.com/{p}blue-bike_i42',
        'page'     => 'http://example.com/{p}about-us-p3',
        'contact'  => 'http://example.com/{p}contact',
        'user'     => 'http://example.com/{p}user/dashboard',
        'register' => 'http://example.com/{p}user/register',
    ),
    'off' => array(
        'listing'  => 'http://example.com/index.php?page=item&id=42{q}',
        'page'     => 'http://example.com/index.php?page=page&id=3{q}',
        'contact'  => 'http://example.com/index.php?page=contact{q}',
        'user'     => 'http://example.com/index.php?page=user&action=dashboard{q}',
        'register' => 'http://example.com/index.php?page=register&action=register{q}',
    ),
);
foreach (array('on', 'off') as $mode) {
    osc_set_preference('rewriteEnabled', $mode === 'on' ? '1' : '0');
    foreach (array('en_US' => '', 'es_ES' => 'es', 'en_GB' => 'en-gb') as $code => $prefix) {
        test_locale($code === 'en_US' ? null : $code);
        foreach ($LANG_BUILD as $label => $build) {
            $want = str_replace(
                array('{p}', '{q}'),
                array($prefix === '' ? '' : $prefix . '/', $prefix === '' ? '' : '&lang=' . $prefix),
                $LANG_EXPECTED[$mode][$label]
            );
            pin("$label in $code, friendly URLs $mode", $want, $build());
        }
    }
}
test_locale(null);

harness_section('a locale passed in wins over the page language');

osc_set_preference('rewriteEnabled', '1');
test_locale('es_ES');
pin('a listing in the default language has no prefix', 'http://example.com/blue-bike_i42', osc_item_url_from_item($listing, 'en_US'));
pin('a listing in British English', 'http://example.com/en-gb/blue-bike_i42', osc_item_url_from_item($listing, 'en_GB'));
pin('a page in the default language has no prefix', 'http://example.com/about-us-p3', osc_static_page_url('en_US'));
pin('PageQuery reads an empty locale as the default', 'http://example.com/about-us-p3', mindstellar\pages\PageQuery::siteUrl(3, 'about-us', 'About us', ''));
pin('PageQuery in Spanish', 'http://example.com/es/about-us-p3', mindstellar\pages\PageQuery::siteUrl(3, 'about-us', 'About us', 'es_ES'));
pin('the switch route never carries a language', 'http://example.com/language/en_US', osc_core_url('language', array('locale' => 'en_US')));
pin('an admin URL never carries a language', 'http://example.com/oc-admin/index.php?page=items&action=item_edit&id=42', osc_item_admin_edit_url(42));
pin(
    'a query is kept after the prefix',
    'http://example.com/es/user/items?iPage=2',
    osc_core_url('user_items', array('iPage' => 2))
);
pin(
    'a structure starting with the city cannot carry a path prefix, so the query does',
    'http://example.com/pune/blue-bike_i42?lang=es',
    withStructure('rewrite_item_url', '{ITEM_CITY}/{ITEM_TITLE}_i{ITEM_ID}', static function () use ($listing) {
        return osc_item_url_from_item(array('s_city' => 'pune') + $listing);
    })
);
osc_set_preference('rewriteEnabled', '0');
pin('with friendly URLs off a page names its language in the query', 'http://example.com/index.php?page=page&id=3&lang=en-gb', osc_static_page_url('en_GB'));
test_locale(null);

/* ------------------------------------------------------------------ parse side */

$REF = new ReflectionClass('Rewrite');
$rw  = $REF->newInstanceWithoutConstructor();
$rw->buildRules();
$RULES = $rw->listRules();

/** Run a URI through the compiled rules and return the parameters it resolves to. */
function resolve(string $uri): array
{
    global $REF, $RULES;
    $inst = $REF->newInstanceWithoutConstructor();
    $prop = $REF->getProperty('rules');
    if (PHP_VERSION_ID < 80100) {
        $prop->setAccessible(true);
    }
    $prop->setValue($inst, $RULES);

    $m = $REF->getMethod('resolveRewrite');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    $out = $m->invoke($inst, $uri);
    $p   = $out['params'];
    ksort($p);

    return $p;
}

harness_section('what the rewrite table makes of a core URL again');

$PARSE = array(
    'contact'            => array('contact', array('page' => 'contact')),
    'rss feed'           => array('feed', array('page' => 'search', 'sFeed' => 'rss')),
    'named feed'         => array('feed/atom', array('page' => 'search', 'sFeed' => 'atom')),
    'language'           => array('language/es_ES', array('page' => 'language', 'locale' => 'es_ES')),
    'search'             => array('search', array('page' => 'search')),
    'search with params' => array('search/sCity,pune', array('page' => 'search', 'sParams' => 'sCity,pune')),
    'mark spam'          => array(
        'item/mark/spam/42',
        array('page' => 'item', 'action' => 'mark', 'as' => 'spam', 'id' => '42')
    ),
    'send to friend'     => array(
        'item/send-friend/42',
        array('page' => 'item', 'action' => 'send_friend', 'id' => '42')
    ),
    'contact seller'     => array('item/contact/42', array('page' => 'item', 'action' => 'contact', 'id' => '42')),
    'post a listing'     => array('item/new', array('page' => 'item', 'action' => 'item_add')),
    'post in category'   => array('item/new/7', array('page' => 'item', 'action' => 'item_add', 'catId' => '7')),
    'activate listing'   => array(
        'item/activate/42/SEC',
        array('page' => 'item', 'action' => 'activate', 'id' => '42', 'secret' => 'SEC')
    ),
    'edit listing'       => array(
        'item/edit/42/SEC',
        array('page' => 'item', 'action' => 'item_edit', 'id' => '42', 'secret' => 'SEC')
    ),
    'edit listing, empty secret' => array(
        'item/edit/42/',
        array('page' => 'item', 'action' => 'item_edit', 'id' => '42', 'secret' => '')
    ),
    'delete listing'     => array(
        'item/delete/42/SEC',
        array('page' => 'item', 'action' => 'item_delete', 'id' => '42', 'secret' => 'SEC')
    ),
    'delete a photo'     => array(
        'resource/delete/8/42/CD/SEC',
        array('page' => 'item', 'action' => 'deleteResources', 'id' => '8', 'item' => '42',
            'code' => 'CD', 'secret' => 'SEC')
    ),
    'delete a photo, no secret' => array(
        'resource/delete/8/42/CD',
        array('page' => 'item', 'action' => 'deleteResources', 'id' => '8', 'item' => '42',
            'code' => 'CD', 'secret' => '')
    ),
    'listing'            => array('blue-bike_i42', array('page' => 'item', 'id' => '42')),
    // The query string is cut off before the rules run, so comments-page never
    // comes from a rule -- it arrives as the ordinary GET parameter it already is.
    'listing, comments page in the query' => array(
        'blue-bike_i42?comments-page=2',
        array('page' => 'item', 'id' => '42')
    ),
    'login'              => array('user/login', array('page' => 'login')),
    'dashboard'          => array('user/dashboard', array('page' => 'user', 'action' => 'dashboard')),
    'logout'             => array('user/logout', array('page' => 'main', 'action' => 'logout')),
    'register'           => array('user/register', array('page' => 'register', 'action' => 'register')),
    'activate account'   => array(
        'user/activate/5/CODE',
        array('page' => 'register', 'action' => 'validate', 'id' => '5', 'code' => 'CODE')
    ),
    'activate alert'     => array(
        'alert/confirm/3/SEC/a%40b.c',
        array('page' => 'user', 'action' => 'activate_alert', 'id' => '3', 'secret' => 'SEC', 'email' => 'a@b.c')
    ),
    'own profile'        => array('user/profile', array('page' => 'user', 'action' => 'profile')),
    'public profile by id' => array(
        'user/profile/5',
        array('page' => 'user', 'action' => 'pub_profile', 'id' => '5')
    ),
    'public profile by id, paged' => array(
        'user/profile/5/2',
        array('page' => 'user', 'action' => 'pub_profile', 'id' => '5', 'iPage' => '2')
    ),
    'public profile by name' => array(
        'user/profile/jo',
        array('page' => 'user', 'action' => 'pub_profile', 'username' => 'jo')
    ),
    'my listings'        => array('user/items', array('page' => 'user', 'action' => 'items')),
    'my alerts'          => array('user/alerts', array('page' => 'user', 'action' => 'alerts')),
    'messages inbox'     => array('user/messages', array('page' => 'messages')),
    'message thread'     => array('user/messages/7', array('page' => 'messages', 'id' => '7')),
    'recover password'   => array('user/recover', array('page' => 'login', 'action' => 'recover')),
    'forgot password'    => array(
        'user/forgot/5/CODE',
        array('page' => 'login', 'action' => 'forgot', 'userId' => '5', 'code' => 'CODE')
    ),
    'change password'    => array('password/change', array('page' => 'user', 'action' => 'change_password')),
    'change email'       => array('email/change', array('page' => 'user', 'action' => 'change_email')),
    'change username'    => array('username/change', array('page' => 'user', 'action' => 'change_username')),
    'confirm new email'  => array(
        'email/confirm/5/CODE',
        array('page' => 'user', 'action' => 'change_email_confirm', 'userId' => '5', 'code' => 'CODE')
    ),
    'credit wallet'      => array('user/credits', array('page' => 'billing')),
    'buy credit'         => array('user/credits/buy', array('page' => 'billing', 'action' => 'buy')),
    'orders'             => array('user/orders', array('page' => 'billing', 'action' => 'orders')),
    'addresses'          => array('user/addresses', array('page' => 'user', 'action' => 'addresses')),
    'static page'        => array('about-us-p3', array('page' => 'page', 'id' => '3', 'slug' => 'about-us')),
    'api root'           => array('api', array('page' => 'api')),
    'api version root'   => array('api/v1', array('page' => 'api')),
    'api endpoint, path read from the URI' => array('api/v1/listings/12', array('page' => 'api')),
    'api, query cut off' => array('api/v1/nothing?x=1', array('page' => 'api')),
    'an & in an api path adds no parameter' => array('api/v1/x&page=user&action=items', array('page' => 'api')),
    'apiary is a category, not the api' => array('apiary', array('page' => 'search', 'sCategory' => 'apiary')),
);

foreach ($PARSE as $label => $case) {
    $want = $case[1];
    ksort($want);
    pin($label . '  (' . $case[0] . ')', $want, resolve($case[0]));
}

harness_section('every item route points at an action the controller has');
$itemController = file_get_contents(dirname(__DIR__, 3) . '/oc-includes/osclass/classes/controller/CWebItem.php');
foreach (CoreRoutes::all() as $name => $route) {
    $to = $route['to'] ?? array();
    if (($to['page'] ?? '') !== 'item' || !isset($to['action'])) {
        continue;
    }
    check(
        "$name -> {$to['action']}",
        preg_match("/^\\s*'" . preg_quote($to['action'], '/') . "'\\s*=>/m", $itemController) === 1
            || strpos($itemController, "\$this->action === '{$to['action']}'") !== false
    );
}

exit(harness_result());
