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
 * Core's own account pages, drawn by the real controllers on a site whose theme has none: every
 * account view draws its own partial with its hooks, the listing row and the lists take their
 * filters, and the contact forms check the token, keep what was typed and are throttled.
 *
 * Usage:  php tests/models/user/account-pages.php      (standalone, own scratch database)
 *         php tests/run-models.php account-pages  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\search\AlertEnvelope;

$admin = scratchdb_session('osc_models_account_pages');
$p     = DB_TABLE_PREFIX;
scratchdb_pin_site_mode($admin, 'classifieds');
seed_locale($admin);
seed_currency($admin);
$country = seed_country($admin);
$alpha   = seed_region($admin, $country, 'Alpha');
$beta    = seed_region($admin, $country, 'Beta');
seed_city($admin, $alpha, 'Springfield', $country);
seed_city($admin, $beta, 'Otherton', $country);
$cars    = seed_category($admin, 'Cars');
$sam     = seed_user($admin, 'sam', 'sam@example.test');
$ann     = seed_user($admin, 'ann', 'ann@example.test');
$admin->query("UPDATE {$p}t_user SET fk_i_region_id = $alpha, b_company = 1, s_website = 'https://sam.example.test' WHERE pk_i_id = $sam");
$live    = seed_item($admin, $cars, $sam, 'Live car');
$blocked = seed_item($admin, $cars, $sam, 'Blocked car', 5.0, 1, 0);
seed_alert($admin, 'sam@example.test', array('fk_i_user_id' => $sam, 's_search' => AlertEnvelope::product($live, null, 'stock')));

/** Store a setting and drop what was read before. */
$set = static function (string $name, string $value, string $section = 'osclass'): void {
    Preference::getInstance()->replace($name, $value, $section);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
foreach (array('enabled_users' => '1', 'reg_user_can_contact' => '0', 'guest_message_confirm' => '0', 'enabled_user_avatars' => '1') as $name => $value) {
    $set($name, $value);
}
$set('api_enabled', '1', 'api');
$set('api_user_keys', '1', 'api');
$mode = static function (string $to) use ($set): void {
    $set('site_mode', $to);
};
WebThemes::init();
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';

$_SERVER['REMOTE_ADDR'] = '203.0.113.81';
$row = static fn (int $id): array => User::getInstance()->findByPrimaryKey($id);
test_sign_in_user($row($sam));

$fired = array();
foreach (array('account_page_before', 'account_page_after') as $hook) {
    osc_add_hook($hook, static function (string $slug) use (&$fired, $hook): void {
        $fired[] = "$hook $slug";
    });
}

/**
 * One request to a public controller: the HTML, the redirect and the flash lines.
 *
 * @param array<string,mixed> $post sent with a good CSRF token, or a bad one when $token is false
 */
$drive = static function (string $controller, string $page, string $action, array $query = array(), ?array $post = null, bool $token = true): array {
    $make = static fn (): CWebUser|CWebUserNonSecure|CWebContact|CWebBilling => match ($controller) {
        'user'    => new class () extends CWebUser {
            use StopsAtRedirect;
        },
        'public'  => new class () extends CWebUserNonSecure {
            use StopsAtRedirect;
        },
        'contact' => new class () extends CWebContact {
            use StopsAtRedirect;
        },
        'billing' => new class () extends CWebBilling {
            use StopsAtRedirect;
        },
    };

    return test_public_request(static fn () => $make()->doModel(), array('page' => $page, 'action' => $action) + $query, $post, $post === null ? 'none' : ($token ? 'good' : 'bad'));
};
/** An account page as the signed-in user: its HTML and the account hooks it fired. */
$page = static function (string $action, string $controller = 'user', string $route = 'user') use ($drive, &$fired): array {
    $fired = array();
    $r     = $drive($controller, $route, $action);

    return array($r['redirect'] === '' ? $r['html'] : 'REDIRECT ' . $r['redirect'], $fired);
};
/** A view drawn by osc_gui_account_view() itself, with these view variables. */
$view = static function (string $file, array $vars = array()) use (&$fired): array {
    $fired = array();
    foreach ($vars as $key => $value) {
        View::getInstance()->_exportVariableToView($key, $value);
    }
    $drawn = true;
    $html  = html_of(static function () use ($file, &$drawn): void {
        $drawn = osc_gui_account_view($file);
    });

    return array($drawn ? $html : 'NOT DRAWN', $fired);
};
$hooks = static fn (string $slug): array => array("account_page_before $slug", "account_page_after $slug");

harness_section('every account view draws its own partial');

$drawn = array();
foreach (array(
    'dashboard'       => array('user-dashboard.php', 'user-dashboard'),
    'items'           => array('user-items.php', 'user-items'),
    'alerts'          => array('user-alerts.php', 'user-alerts'),
    'profile'         => array('user-profile.php', 'user-profile'),
    'change_email'    => array('user-change_email.php', 'user-signin'),
    'change_password' => array('user-change_password.php', 'user-signin'),
    'change_username' => array('user-change_username.php', 'user-signin'),
    'api_access'      => array('user-api_access.php', 'user-api_access'),
    'delete'          => array('user-delete_account.php', 'user-delete_account'),
) as $action => [$file, $slug]) {
    [$drawn[$action], $seen] = $page($action);
    pin("$file draws $slug, with its hooks", $hooks($slug), $seen);
}
$mode('shop');
[, $seen] = $page('addresses');
pin('user-addresses.php draws user-addresses, with its hooks', $hooks('user-addresses'), $seen);
$mode('classifieds');
foreach (array('user-messages', 'user-conversation', 'user-custom') as $slug) {
    [, $seen] = $view($slug . '.php', array('conversations' => array(), 'messages' => array(), 'conversation' => array('pk_i_id' => 0, 's_state' => 'open')));
    pin("$slug.php draws $slug, with its hooks", $hooks($slug), $seen);
}
test_sign_in_user(null);
foreach (array(
    'user-login.php'           => 'login_post',
    'user-register.php'        => 'register_post',
    'user-recover.php'         => 'recover_post',
    'user-forgot_password.php' => 'forgot_post',
) as $file => $action) {
    [$html] = $view($file);
    check("$file draws the form that posts $action", str_contains($html, 'name="action" value="' . $action . '"'), substr($html, 0, 200));
}
$label = static fn (): array => array_map(static fn (string $text): bool => str_contains($view('user-login.php')[0], $text), array('Email address or username', 'Email address'));
pin('the sign-in form asks for an email or username', array(true, true), $label());
osc_set_preference('user_login_email_only', '1');
pin('with email-only sign-in it asks for the email', array(false, true), $label());
test_sign_in_user($row($ann));
[$signin] = $page('change_email');
pin('and the account has no username form', array(true, false), array(str_contains($signin, 'change_email_post'), str_contains($signin, 'change_username_post')));
pin('its old address goes to the email form', 'REDIRECT ' . osc_change_user_email_url(), $page('change_username')[0]);
osc_set_preference('user_login_email_only', '0');
check('off again, the form is back', str_contains($page('change_username')[0], 'change_username_post'), substr($page('change_username')[0], 0, 300));
$public = $drive('public', 'user', 'pub_profile', array('id' => $sam));
check('user-public-profile.php draws the profile with its contact form', str_contains($public['html'], 'name="action" value="contact_post"')
    && str_contains($public['html'], 'oe-profile-head'), $public['redirect']);
pin('a view core has no page for is left to the theme', array('NOT DRAWN', array()), $view('item.php'));
test_sign_in_user($row($sam));

check('the account pages carry the shared account nav', str_contains($drawn['dashboard'], 'class="oe-account-nav"'));
check('the owner list draws the shared listing row', str_contains($drawn['items'], 'class="oe-list-item"') && str_contains($drawn['items'], 'Live car'));

harness_section('the billing pages fire the account hooks');

$set(\mindstellar\billing\Billing::PREF_ENABLED, '1');
foreach (array('wallet', 'buy', 'orders') as $action) {
    [, $seen] = $page($action, 'billing', 'billing');
    pin("billing-$action fires its hooks", $hooks("billing-$action"), $seen);
}

harness_section('the listing row');

/** The <li> of the listing titled $title in $html. */
$rowOf = static fn (string $html, string $title): string => preg_match('~<li class="oe-list-item">(?:(?!</li>).)*?' . preg_quote($title, '~') . '.*?</li>~s', $html, $m) ? $m[0] : '';
$set('billing_highlight_enabled', '1');
osc_add_filter('listing_row_badges', static fn (array $badges): array => $badges + array('t' => array('label' => 'BADGE-MARK')));
osc_add_filter('listing_row_meta', static fn (array $meta): array => $meta + array('t' => array('text' => 'META-MARK')));
osc_add_filter('listing_row_price', static fn (string $price): string => 'PRICE-MARK');
osc_add_filter('listing_row_actions', static fn (array $actions): array => $actions + array(
    'away' => array('label' => 'AWAY-MARK', 'url' => 'https://elsewhere.example.test/go', 'method' => 'post'),
    'home' => array('label' => 'HOME-MARK', 'url' => osc_base_url(true) . '?page=custom', 'method' => 'post'),
));
[$items] = $page('items');
$liveRow = $rowOf($items, 'Live car');
foreach (array('listing_row_badges' => 'BADGE-MARK', 'listing_row_meta' => 'META-MARK', 'listing_row_actions' => 'AWAY-MARK', 'listing_row_price' => 'PRICE-MARK') as $filter => $mark) {
    check("the row applies $filter", str_contains($liveRow, $mark));
}
$blockedRow = $rowOf($items, 'Blocked car');
pin('a blocked listing reads Blocked, not Published', array(true, false), array(str_contains($blockedRow, '>Blocked<'), str_contains($blockedRow, '>Published<')));
/** The <form> around the button labelled $label. */
$formOf = static fn (string $row, string $label): string => preg_match('~<form\b(?:(?!</form>).)*?>' . preg_quote($label, '~') . '</button>\s*</form>~s', $row, $m) ? $m[0] : '';
$delete = $formOf($liveRow, 'Delete');
$token  = static fn (string $form): bool => preg_match('~name=[\'"]CSRFToken[\'"]~', $form) === 1;
check("core's Delete is a POST form with the CSRF token", str_contains($delete, 'method="post"') && $token($delete)
    && str_contains($delete, 'name="action" value="item_delete"'), $delete);
pin('the CSRF token is posted only to this site', array(true, false), array(
    $token($formOf($liveRow, 'HOME-MARK')),
    $token($formOf($liveRow, 'AWAY-MARK')),
));
check('action lines are not paragraphs', str_contains($liveRow, 'oe-row-actions') && !preg_match('~<p\b[^>]*oe-row-actions~', $liveRow));
check('the row offers paid upgrades on the owner list', (bool) preg_match('~oe-row-promote.*?Highlight~s', $liveRow), $liveRow);

harness_section('the lists');

$listMark = static fn ($html, array $items, string $context): string => '<p>LIST-MARK ' . $context . '</p>';
osc_add_filter('listing_list_html', $listMark);
foreach (array('dashboard' => 'user_dashboard', 'items' => 'user_items', 'alerts' => 'alert') as $action => $context) {
    [$html] = $page($action);
    pin("user-$action draws its list through osc_gui_listing_list()", array(true, false), array(str_contains($html, 'LIST-MARK'), str_contains($html, 'oe-list-item')));
}
test_sign_in_user($row($ann));
$html = $drive('public', 'user', 'pub_profile', array('id' => $sam))['html'];
pin('user-public-profile draws its list through osc_gui_listing_list()', array(true, false), array(str_contains($html, 'LIST-MARK'), str_contains($html, 'oe-list-item')));
test_sign_in_user($row($sam));
osc_remove_filter('listing_list_html', $listMark);

harness_section('alerts');

osc_add_filter('alert_row_actions', static fn (array $actions): array => $actions + array('t' => array('label' => 'ALERT-MARK', 'url' => osc_base_url())));
[$classified] = $page('alerts');
check('alerts apply alert_row_actions, drawn through the shared row-actions part', (bool) preg_match('~class="oe-meta oe-row-actions"[^>]*>.*?ALERT-MARK~s', $classified));
pin('alerts do not repeat the product the title already shows', 1, substr_count($classified, 'Back in stock: Live car'));
$mode('shop');
[$shopper] = $page('alerts');
// An admin browsing the shop as the user is no shopper.
test_sign_in_admin(seed_admin($admin, 'boss'));
[$shop] = $page('alerts');
test_sign_in_admin(0);
$mode('classifieds');
$intro = static fn (string $html): string => preg_match('~<div class="oe-account-main">.*?<p class="oe-muted">(.*?)</p>~s', $html, $m) ? $m[1] : '';
pin('alerts intro differs in shop mode, and again for a shopper', 3, count(array_unique(array_filter(array($intro($classified), $intro($shop), $intro($shopper))))));

harness_section('the profile form');

$avatar = array();
osc_add_hook('user_avatar_form', static function ($user) use (&$avatar): void {
    $avatar[] = (int) $user['pk_i_id'];
});
[$profile] = $page('profile');
check('the profile form posts b_company', (bool) preg_match('~<select[^>]*name="b_company"~', $profile));
check('the profile form posts cityArea', str_contains($profile, 'name="cityArea"'));
pin('the profile form fires user_avatar_form with the user', array($sam), $avatar);
pin('the profile form lists the cities of the user\'s region only', array(true, false), array(str_contains($profile, 'Springfield'), str_contains($profile, 'Otherton')));
$admin->query("UPDATE {$p}t_user SET fk_i_region_id = NULL WHERE pk_i_id = $sam");
scratchdb_forget_cache();
[$noRegion] = $page('profile');
pin('...and none without a region', array(false, false), array(str_contains($noRegion, 'Springfield'), str_contains($noRegion, 'Otherton')));
$mode('shop');
[$shopProfile] = $page('profile');
$mode('classifieds');
check('a shop hides the seller fields and posts their stored values back', !preg_match('~<select[^>]*name="b_company"~', $shopProfile)
    && str_contains($shopProfile, '<input type="hidden" name="b_company" value="1" />')
    && str_contains($shopProfile, '<input type="hidden" name="s_website" value="https://sam.example.test" />')
    && !str_contains($shopProfile, 'name="s_info'));
check('and its delete text does not mention listings', str_contains($profile, 'Your listings and messages') && !str_contains($shopProfile, 'listings'));

harness_section('contacting a member');

$contacted = array();
osc_add_hook('hook_email_contact_user', static function (int $id, string $email) use (&$contacted): void {
    $contacted[] = "$id $email";
}, 1);
$shown = array();
osc_add_hook('user_contact_form', static function ($user) use (&$shown): void {
    $shown[] = (int) $user['pk_i_id'];
});
test_sign_in_user($row($ann));
$html = $drive('public', 'user', 'pub_profile', array('id' => $sam))['html'];
check('the profile contact form is a dialog the head button opens', str_contains($html, 'id="oe-contact-dialog"') && str_contains($html, 'data-osc-dialog-open="oe-contact-dialog"'));
pin('the public profile form fires user_contact_form with the member', array($sam), $shown);

/** Forget the typed values an earlier request kept. */
$forget = static function (): void {
    Session::getInstance()->_dropKeepForm();
    Session::getInstance()->_clearVariables();
};
$send = array('id' => $sam, 'yourName' => 'Ann', 'yourEmail' => 'ann@example.test', 'message' => 'Is the car still for sale?');
$r = $drive('public', 'user', 'contact_post', array(), $send, false);
pin('user contact_post checks the CSRF token, before anything is sent or kept', array(array('error:' . _m('Invalid CSRF token.')), array(), ''), array($r['messages'], $contacted, osc_gui_kept('message_body')));
$r = $drive('public', 'user', 'contact_post', array(), array('id' => 999999) + $send, false);
pin('...even for a member who is not there', array('error:' . _m('Invalid CSRF token.')), $r['messages']);

$forget();
$r = $drive('public', 'user', 'contact_post', array(), array('message' => '  ') + $send);
check('a refused send keeps what was typed and the reason', $contacted === array() && osc_gui_kept('yourEmail') === 'ann@example.test' && osc_gui_kept('contact_error') !== '');
$html = $drive('public', 'user', 'pub_profile', array('id' => $sam))['html'];
check('the profile opens its dialog again with the reason', str_contains($html, 'data-osc-dialog-show') && str_contains($html, 'class="oe-form-error" role="alert"'));

$set('throttle_user_contact', '1');
$drive('public', 'user', 'contact_post', array(), $send);
pin('a good send reaches the member', array("$sam ann@example.test"), $contacted);
$r = $drive('public', 'user', 'contact_post', array(), $send);
pin('user contact_post is throttled', array(array('error:' . _m("You've sent too many messages recently. Please try again later.")), 1), array($r['messages'], count($contacted)));

harness_section('the contact page and the seller contact page');

$set('contactEmail', 'admin@example.test');
test_record_mail();
$site = array('yourName' => '', 'yourEmail' => 'ann@example.test', 'subject' => '', 'message' => '');
$forget();
$r = $drive('contact', 'contact', 'contact_post', array(), $site);
check('the contact page refuses an empty message, and keeps what was typed', $r['redirect'] === osc_contact_url() && osc_gui_kept('yourEmail') === 'ann@example.test'
    && osc_gui_kept('contact_error') !== '', implode(' ', $r['messages']));
osc_keep_form(array('message_body' => 'Kept words'), 'The kept reason');
$html = html_of(static fn () => osc_gui_page_view('contact.php'));
check('contact-content.php uses the shared contact form: it shows the kept message and reason', str_contains($html, '>Kept words</textarea>')
    && str_contains($html, 'The kept reason') && substr_count($html, '<form') === 1);
$forget();
$r = $drive('contact', 'contact', 'contact_post', array(), array('message' => 'Hello there, a question.') + $site);
pin('an empty subject and name are fine: the message is sent', array(1, 'admin@example.test'), array(count(TestMailer::$sent), TestMailer::$sent[0]['to'] ?? ''));

$itemHooks = array();
osc_add_hook('item_contact_form', static function ($id) use (&$itemHooks): void {
    $itemHooks[] = (int) $id;
});
View::getInstance()->_exportVariableToView('item', Item::getInstance()->findByPrimaryKey($live));
$set('enabled_messaging', '0');
$mail = html_of(static fn () => osc_gui_page_view('item-contact.php'));
$set('enabled_messaging', '1');
$chat = html_of(static fn () => osc_gui_page_view('item-contact.php'));
pin('item-contact-content.php prints one form, the shared one', array(1, 1, true), array(substr_count($mail, '<form'), substr_count($mail, '<textarea'), str_contains($mail, 'id="oe-your-message"')));
pin('osc_item_contact_form() passes messaging: the e-mail fields go', array(true, false), array(str_contains($mail, 'name="yourEmail"'), str_contains($chat, 'name="yourEmail"')));
pin('osc_item_contact_form() fires item_contact_form with the item id', array($live, $live), $itemHooks);
test_sign_in_user(null);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
