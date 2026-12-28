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
 * The nine declared settings screens, saved through their declarations rather than through
 * hand-written Params::getParam / validate / osc_set_preference blocks.
 *
 * What this is guarding, in the order it would go wrong:
 *
 *  - The preference a control writes is not always the control's own name. Four of them --
 *    the latest-listings count, the search page size, the contact attachment switch and the
 *    retention answer -- keep the name their page's script and its client-side validation
 *    already know while the value lives under the key every reader uses. Get one wrong and
 *    the screen saves happily into a key nothing reads, and the setting silently reverts.
 *  - Two controls write one preference. Comment moderation is -1 when it is off and a count
 *    when it is on, and how long searches are kept is picked from a list or typed into a
 *    box. Losing the derivation stores the tick rather than the count, or the word "custom"
 *    rather than a number.
 *  - A blank mail-server password means "leave it alone". Written through, it clears the
 *    password and every mail the site sends stops going out, with a success message.
 *  - The clamped numbers are clamped, not refused. A zero sign-in window would shut the
 *    form for everyone including whoever typed it, and the hand-written screens floored the
 *    value rather than bouncing the save.
 *  - Nothing is written when anything is refused, and the effects do not run either --
 *    recalculating the location slugs, or re-registering a billing product, after a save
 *    that did not happen is a site whose behaviour no longer matches its settings.
 *  - And what lands in each preference row -- the value and the type column beside it --
 *    has to be what landed before.
 *
 * DB-backed: the rows are the point, so t_preference is read back with raw SQL rather than
 * through the code under test. The controllers are driven the way a browser drives them,
 * because a rule in a declaration that no request reaches is the same install as no rule.
 *
 * Usage:  php tests/unit/admin/settings-screen-forms.php
 * Env:    DRIFT_DB_HOST DRIFT_DB_PORT DRIFT_DB_USER DRIFT_DB_PASS
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';
require_once __DIR__ . '/../../lib/role-kit.php';
require_once __DIR__ . '/../../lib/review-kit.php';

use mindstellar\admin\form\AdvancedSettingsScreen;
use mindstellar\admin\form\CommentSettingsScreen;
use mindstellar\admin\form\ItemSettingsScreen;
use mindstellar\admin\form\KeywordBlockSettingsScreen;
use mindstellar\admin\form\LatestSearchSettingsScreen;
use mindstellar\admin\form\MailServerSettingsScreen;
use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\admin\form\MediaSettingsScreen;
use mindstellar\admin\form\PermalinkSettingsScreen;
use mindstellar\admin\form\SitemapSettingsScreen;
use mindstellar\admin\form\SpamSettingsScreen;
use mindstellar\admin\form\StorageSettingsScreen;
use mindstellar\admin\form\store\PreferenceStore;
use mindstellar\admin\form\UserSettingsScreen;
use mindstellar\admin\ui\PageState;
use mindstellar\billing\FeatureRegistry;
use mindstellar\settings\SettingsPageRegistry;

// move_uploaded_file() only moves a file PHP itself received, and a CLI run receives none.
// The call is unqualified inside the form's namespace, so this stand-in answers it: it moves
// what the test marked as uploaded and refuses anything else, as the real one does.
$GLOBALS['uploaded'] = array();
eval('namespace mindstellar\\admin\\form;'
     . ' function move_uploaded_file($from, $to) {'
     . ' if (!isset($GLOBALS["uploaded"][$from])) { return false; }'
     . ' unset($GLOBALS["uploaded"][$from]); return rename($from, $to); }');

$admin = scratchdb_session('osc_settings_screen_forms');

/* ---------------------------------------------------------------------------------------
 * The effects the declarations own. The guarantee under test is that they run on a save and
 * not at all on a refusal, so each one leaves a mark that drive() reads.
 * ------------------------------------------------------------------------------------ */

$GLOBALS['effects'] = array();
test_instance(Rewrite::class, new class () extends Rewrite {
    public function rebuildAndPersistRules()
    {
        $GLOBALS['effects'][] = 'rewrite:rebuild';

        return parent::rebuildAndPersistRules();
    }
});
test_instance(Sitemap::class, new class () extends Sitemap {
    public function clearCache()
    {
        $GLOBALS['effects'][] = 'sitemap:clear';
        parent::clearCache();
    }
});

// A city with no slug gets one when the slugs are recalculated, and each pass reads such cities once.
seed_country($admin);
$GLOBALS['db']     = $admin;
test_instance(City::class, new class () extends City {
    public function listByEmptySlug()
    {
        $GLOBALS['effects'][] = 'slug:pass';

        return parent::listByEmptySlug();
    }
});
$GLOBALS['cityId'] = seed_city($admin, seed_region($admin, 'US', 'Texas'), 'Austin', 'US');

/** Take back what the effects leave behind. */
function effects_reset(): void
{
    $GLOBALS['effects'] = array();
    $GLOBALS['db']->query('UPDATE ' . DB_TABLE_PREFIX . "t_city SET s_slug = '' WHERE pk_i_id = " . $GLOBALS['cityId']);
    $entries = new ReflectionProperty(FeatureRegistry::getInstance(), 'entries');
    $entries->setValue(FeatureRegistry::getInstance(), array());
}

/** The effects since then. */
function effects_seen(): array
{
    $slug = $GLOBALS['db']->query('SELECT s_slug FROM ' . DB_TABLE_PREFIX . 't_city WHERE pk_i_id = ' . $GLOBALS['cityId'])->fetch_row()[0];
    $seen = $GLOBALS['effects'];
    if ((string) $slug !== '') {
        $seen[] = 'slug:city';
    }
    foreach (array('premium', 'slot') as $product) {
        if (FeatureRegistry::getInstance()->get('listing.' . $product) !== null) {
            $seen[] = 'billing:' . $product;
        }
    }

    return $seen;
}

/** Forget the title the last page drew: the next one is another request. */
function title_reset(): void
{
    (new ReflectionProperty(PageState::class, 'headerTitle'))->setValue(null, null);
    (new ReflectionProperty(PageState::class, 'titled'))->setValue(null, false);
}

/** Whether a purge of the page cache was asked for since the last call. */
function page_cache_purged(): bool
{
    $purged = osc_page_cache_purge_pending();
    osc_page_cache_purge_flush();

    return $purged;
}

// Several settings views declare a customHead() at file scope, so a process that draws more
// than one of them -- which a request never does and this file does constantly -- would die on
// the redeclaration. Such a view is drawn from a copy whose head function has a name of its own.
$GLOBALS['views']      = array();
$GLOBALS['viewCopies'] = 0;
osc_add_hook('before_admin_html', static function (): void {
    foreach (debug_backtrace(0) as $frame) {
        if ($frame['function'] === 'doView') {
            break;
        }
    }
    $view               = $frame['args'][0];
    $GLOBALS['views'][] = $view;
    $theme              = AdminThemes::getInstance()->getCurrentThemePath();
    $real               = ABS_PATH . 'oc-admin/themes/modern/';
    // Runs: the view, from a copy whose head function has a name of its own.
    $source             = (string) file_get_contents($real . $view);
    if (!str_contains($source, 'function customHead(')) {
        return;
    }
    // The theme folder is made of links; the view's own folder has to be a real one.
    $dir = dirname($view) . '/';
    if (is_link($theme . rtrim($dir, '/'))) {
        unlink($theme . rtrim($dir, '/'));
        mkdir($theme . $dir);
        foreach (array_diff(scandir($real . $dir), array('.', '..')) as $entry) {
            symlink($real . $dir . $entry, $theme . $dir . $entry);
        }
    }
    unlink($theme . $view);
    $name = 'customHead_v' . ++$GLOBALS['viewCopies'];
    file_put_contents($theme . $view, str_replace(array('function customHead(', "'customHead'"), array('function ' . $name . '(', "'" . $name . "'"), $source));
});

/** One preference row exactly as the table holds it, or null when there is none. */
function pref(mysqli $admin, string $name, string $section = 'osclass'): ?array
{
    $stmt = $admin->prepare(
        'SELECT s_value, e_type FROM ' . DB_TABLE_PREFIX . 't_preference WHERE s_section = ? AND s_name = ?'
    );
    $stmt->bind_param('ss', $section, $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row === null ? null : array((string)$row['s_value'], (string)$row['e_type']);
}

/** Write a preference the way the installer does, without going through the code under test. */
function seed_pref(mysqli $admin, string $name, string $value, string $type = 'STRING', string $section = 'osclass'): void
{
    $stmt = $admin->prepare(
        'REPLACE INTO ' . DB_TABLE_PREFIX . 't_preference (s_section, s_name, s_value, e_type) VALUES (?, ?, ?, ?)'
    );
    $stmt->bind_param('ssss', $section, $name, $value, $type);
    $stmt->execute();
    $stmt->close();
}

/**
 * Put a request in front of a real controller the way a browser would. A request that changes
 * something is first sent without a token: 'csrf' names the action when that was refused.
 */
function drive(string $controller, string $action, array $fields = array(), array $files = array()): array
{
    $_FILES = $files;
    $csrf   = array();
    if (preg_match('/^update$|_post$|_delete$|^login_throttle_/', $action) === 1) {
        $refused = test_admin_request(static fn () => (new $controller())->doModel(), 'settings', $action, $fields, token: false);
        $csrf    = $refused['messages'] === array('error:Probable invalid request.') ? array($action) : array();
    }
    effects_reset();
    title_reset();
    $GLOBALS['views'] = array();
    $run              = test_admin_request(static fn () => (new $controller())->doModel(), 'settings', $action, $fields);

    return array(
        'flashes'   => $run['messages'],
        'redirects' => $run['redirect'] === '' ? array() : array($run['redirect']),
        'csrf'      => $csrf,
        'effects'   => effects_seen(),
        'views'     => $GLOBALS['views'],
        'drawn'     => $run['html'],
    );
}

/** The messages a run flashed, as "kind:body" so both halves are asserted at once. */
function flashed(array $result): array
{
    return $result['flashes'];
}

seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'es_ES', 'Espanol');
seed_locale($admin, 'fr_FR', 'Francais');
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_locale SET b_enabled_bo = 0 WHERE pk_c_code = 'fr_FR'");
seed_currency($admin, 'USD', 'US Dollar');
seed_currency($admin, 'EUR', 'Euro');

foreach (array(
    array('pageTitle', 'ShopClass', 'STRING'),
    array('pageDesc', '', 'STRING'),
    array('contactEmail', 'admin@example.test', 'STRING'),
    array('language', 'en_US', 'STRING'),
    array('admin_language', 'en_US', 'STRING'),
    array('currency', 'USD', 'STRING'),
    array('weekStart', '0', 'STRING'),
    array('timezone', 'Europe/Madrid', 'STRING'),
    array('dateFormat', 'F j, Y', 'STRING'),
    array('timeFormat', 'g:i a', 'STRING'),
    array('num_rss_items', '50', 'INTEGER'),
    array('maxLatestItems@home', '12', 'INTEGER'),
    array('defaultResultsPerPage@search', '12', 'INTEGER'),
    array('moderate_comments', '0', 'INTEGER'),
    array('comments_per_page', '10', 'INTEGER'),
    array('purge_latest_searches', 'week', 'STRING'),
    array('save_latest_searches', '0', 'BOOLEAN'),
    array('mailserver_password', 'the-old-one', 'STRING'),
    array('mailserver_type', 'custom', 'STRING'),
    array('mailserver_host', 'localhost', 'STRING'),
    array('subdomain_type', '', 'STRING'),
    array('subdomain_host', '', 'STRING'),
    array('report_threshold', '5', 'INTEGER'),
    array('akismetKey', '', 'STRING'),
    array('recaptcha_version', '2', 'STRING'),
    array('billing_currency', 'USD', 'STRING'),
    array('version', OSCLASS_VERSION, 'STRING'),
    array('admin_theme', 'modern', 'STRING'),
) as $seed) {
    seed_pref($admin, $seed[0], $seed[1], $seed[2]);
}
osc_reset_preferences();
test_sign_in_admin(seed_admin($admin));
osc_invalidate_locale_cache();

/* ---------------------------------------------------------------------------------------
 * The map: which preference each control writes, and in which section. This is the one
 * thing a reader of the declarations cannot check by eye, because four of the keys are not
 * the field's own name and three of the controls are not preferences at all.
 * ------------------------------------------------------------------------------------ */

harness_section('every control writes the key the readers already use');

/** Every declared field of a page as "field => section/key", or "field => (not stored)". */
function keymap(string $pageId): array
{
    $page = osc_settings_page($pageId);
    $map  = array();
    foreach (SettingsPageRegistry::getInstance()->fields($pageId) as $name => $field) {
        if ($field['type'] === 'custom') {
            continue;
        }
        $map[$name] = ($field['persist'] ?? null) === false
            ? '(not stored)'
            : $page['section'] . '/' . PreferenceStore::key($name, $field);
    }

    return $map;
}

pin(
    'the general settings screen',
    array(
        'pageTitle'                    => 'osclass/pageTitle',
        'pageDesc'                     => 'osclass/pageDesc',
        'contactEmail'                 => 'osclass/contactEmail',
        'admin_review_mail'            => 'osclass/admin_review_mail',
        'admin_review_mail_max'        => 'osclass/admin_review_mail_max',
        'notify_new_item'              => 'osclass/notify_new_item',
        'notify_new_comment'           => 'osclass/notify_new_comment',
        'notify_new_user'              => 'osclass/notify_new_user',
        'notify_review_listings'       => 'osclass/notify_review_listings',
        'notify_review_messages'       => 'osclass/notify_review_messages',
        'site_mode'                    => 'osclass/site_mode',
        'language'                     => 'osclass/language',
        'admin_language'               => 'osclass/admin_language',
        'weekStart'                    => 'osclass/weekStart',
        'timezone'                     => 'osclass/timezone',
        'dateFormat'                   => 'osclass/dateFormat',
        'timeFormat'                   => 'osclass/timeFormat',
        'num_rss_items'                => 'osclass/num_rss_items',
        'max_latest_items_at_home'     => 'osclass/maxLatestItems@home',
        'default_results_per_page'     => 'osclass/defaultResultsPerPage@search',
        'geo_search'                   => 'osclass/geo_search',
        'distance_unit'                => 'osclass/distance_unit',
        'selectable_parent_categories' => 'osclass/selectable_parent_categories',
        'enabled_attachment'           => 'osclass/contact_attachment',
        'attachment_max_mb'            => 'osclass/attachment_max_mb',
        'guest_message_confirm'        => 'osclass/guest_message_confirm',
        'auto_cron'                    => 'osclass/auto_cron',
        'map_type'                     => 'osclass/map_type',
        'googlemaps_api_key'           => 'osclass/googlemaps_api_key',
        'geocode_provider'             => 'osclass/geocode_provider',
        'update_channel'               => 'osclass/update_channel',
        'auto_security_updates'        => 'osclass/auto_security_updates',
    ),
    keymap(MainSettingsScreen::register())
);
// The screen is declared once per process, so the next two draws start from an empty registry.
$freshRegistry = static function (): void {
    $fresh = (new ReflectionClass(SettingsPageRegistry::class))->newInstanceWithoutConstructor();
    mindstellar\container\Container::root()->set(SettingsPageRegistry::class, static fn () => $fresh);
};
$freshRegistry();
role_kit_load();
review_kit_load();
pin(
    'with a role and a plugin review kind the screen gains the role switch and the plugin\'s, which is saved after the form',
    array(
        'notify_review_roles'     => 'osclass/notify_review_roles',
        'review_mail_kit_thing'   => '(not stored)',
    ),
    array_intersect_key(keymap(MainSettingsScreen::register()), array_flip(array('notify_review_roles', 'review_mail_kit_thing')))
);
role_kit_unload();
review_kit_unload();
$freshRegistry();
$noun = osc_mode_text('Listings', 'Products');
pin(
    'the money form on the Currencies screen',
    array('currency' => 'osclass/currency') + (osc_is_shop_mode() ? array() : array('billing_currency' => 'osclass/billing_currency')),
    keymap(MainSettingsScreen::registerMoney())
);
pin(
    'the comment screen, where the moderation count is the switch and not the box',
    array(
        'enabled_comments'           => 'osclass/enabled_comments',
        'reg_user_post_comments'     => 'osclass/reg_user_post_comments',
        'enabled_recaptcha_comments' => 'osclass/enabled_recaptcha_comments',
        'comment_ratings'            => 'osclass/comment_ratings',
        'moderate_comments'          => 'osclass/moderate_comments',
        'num_moderate_comments'      => '(not stored)',
        'comments_per_page'          => 'osclass/comments_per_page',
        'notify_new_comment_user'    => 'osclass/notify_new_comment_user',
    ),
    keymap(CommentSettingsScreen::register())
);
pin(
    'the listing settings screen keeps the field names and preferences it always had, less the poster rows a shop hides',
    array_diff_key(array(
        'items_wait_time'             => 'osclass/items_wait_time',
        'reg_user_post'               => 'osclass/reg_user_post',
        'moderate_admin_post'         => 'osclass/moderate_admin_post',
        'moderate_admin_edit'         => 'osclass/moderate_admin_edit',
        'moderate_items'              => 'osclass/moderate_items',
        'num_moderate_items'          => '(not stored)',
        'logged_user_item_validation' => 'osclass/logged_user_item_validation',
        'notify_item_approved'        => 'osclass/notify_item_approved',
        'enabled_recaptcha_items'     => 'osclass/enabled_recaptcha_items',
        'reg_user_can_contact'        => 'osclass/reg_user_can_contact',
        'item_attachment'             => 'osclass/item_attachment',
        'enable_send_friend'          => 'osclass/enable_send_friend',
        'reg_user_can_send_friend'    => 'osclass/reg_user_can_send_friend',
        'notify_contact_item'         => 'osclass/notify_contact_item',
        'notify_contact_friends'      => 'osclass/notify_contact_friends',
        'warn_expiration'             => 'osclass/warn_expiration',
        'search_count_cap'            => 'osclass/search_count_cap',
        'max_chars_per_title'         => 'osclass/title_character_length',
        'max_chars_per_description'   => 'osclass/description_character_length',
        'tinymce'                     => 'osclass/tinymce_frontend',
        'listing_type_default'        => 'osclass/listing_type_default',
        'seo_social_tags'             => 'osclass/seo_social_tags',
        'seo_jsonld'                  => 'osclass/seo_jsonld',
        'listing_type_contact'        => 'osclass/listing_type_contact',
        'photos_min'                  => '(not stored)',
        'numImages@items'             => 'osclass/numImages@items',
    ), osc_is_shop_mode() ? array_flip(array('reg_user_post', 'moderate_items', 'num_moderate_items', 'logged_user_item_validation')) : array()),
    keymap(ItemSettingsScreen::register())
);
pin(
    'the user settings screen keeps the field names and preferences it always had',
    array(
        'enabled_users'             => 'osclass/enabled_users',
        'enabled_user_registration' => 'osclass/enabled_user_registration',
        'enabled_user_validation'   => 'osclass/enabled_user_validation',
        'user_login_email_only'     => 'osclass/user_login_email_only',
        'enabled_messaging'         => 'osclass/enabled_messaging',
        'enabled_push'              => 'osclass/enabled_push',
        'username_blacklist'        => 'osclass/username_blacklist',
        'password_min_length'       => 'osclass/password_min_length',
    ),
    keymap(UserSettingsScreen::register())
);
pin('the listing settings post to the listings controller', array('page' => 'items', 'action' => 'settings_post'), ItemSettingsScreen::formVars()['route']);
pin('the user settings post to the users controller', array('page' => 'users', 'action' => 'settings_post'), UserSettingsScreen::formVars()['route']);
pin(
    'the latest-searches screen, where the presets pick and the hidden field carries',
    array(
        'save_latest_searches' => 'osclass/save_latest_searches',
        'purge_searches'       => '(not stored)',
        'customPurge'          => 'osclass/purge_latest_searches',
    ),
    keymap(LatestSearchSettingsScreen::register())
);
pin(
    'the advanced screen',
    array(
        'e_type' => 'osclass/subdomain_type',
        's_host' => 'osclass/subdomain_host',
    ),
    keymap(AdvancedSettingsScreen::register())
);
// Only the switch is renamed on the way to storage, and it is the one whose key nothing
// else spells: every reader asks getBoolPreference('rewriteEnabled'), and a control called
// rewrite_enabled writing under its own name would leave friendly URLs permanently off.
pin(
    'the permalinks screen, where the switch is the only renamed key',
    array(
        'rewrite_enabled'                   => 'osclass/rewriteEnabled',
        'rewrite_item_url'                  => 'osclass/rewrite_item_url',
        'rewrite_page_url'                  => 'osclass/rewrite_page_url',
        'rewrite_cat_url'                   => 'osclass/rewrite_cat_url',
        'seo_url_search_prefix'             => 'osclass/seo_url_search_prefix',
        'rewrite_search_url'                => 'osclass/rewrite_search_url',
        'rewrite_search_country'            => 'osclass/rewrite_search_country',
        'rewrite_search_region'             => 'osclass/rewrite_search_region',
        'rewrite_search_city'               => 'osclass/rewrite_search_city',
        'rewrite_search_city_area'          => 'osclass/rewrite_search_city_area',
        'rewrite_search_category'           => 'osclass/rewrite_search_category',
        'rewrite_search_user'               => 'osclass/rewrite_search_user',
        'rewrite_search_pattern'            => 'osclass/rewrite_search_pattern',
        'rewrite_contact'                   => 'osclass/rewrite_contact',
        'rewrite_feed'                      => 'osclass/rewrite_feed',
        'rewrite_language'                  => 'osclass/rewrite_language',
        'rewrite_item_mark'                 => 'osclass/rewrite_item_mark',
        'rewrite_item_send_friend'          => 'osclass/rewrite_item_send_friend',
        'rewrite_item_contact'              => 'osclass/rewrite_item_contact',
        'rewrite_item_new'                  => 'osclass/rewrite_item_new',
        'rewrite_item_activate'             => 'osclass/rewrite_item_activate',
        'rewrite_item_edit'                 => 'osclass/rewrite_item_edit',
        'rewrite_item_delete'               => 'osclass/rewrite_item_delete',
        'rewrite_item_resource_delete'      => 'osclass/rewrite_item_resource_delete',
        'rewrite_user_login'                => 'osclass/rewrite_user_login',
        'rewrite_user_dashboard'            => 'osclass/rewrite_user_dashboard',
        'rewrite_user_logout'               => 'osclass/rewrite_user_logout',
        'rewrite_user_register'             => 'osclass/rewrite_user_register',
        'rewrite_user_activate'             => 'osclass/rewrite_user_activate',
        'rewrite_user_activate_alert'       => 'osclass/rewrite_user_activate_alert',
        'rewrite_user_profile'              => 'osclass/rewrite_user_profile',
        'rewrite_user_items'                => 'osclass/rewrite_user_items',
        'rewrite_user_alerts'               => 'osclass/rewrite_user_alerts',
        'rewrite_messages'                  => 'osclass/rewrite_messages',
        'rewrite_messages_thread'           => 'osclass/rewrite_messages_thread',
        'rewrite_user_recover'              => 'osclass/rewrite_user_recover',
        'rewrite_user_forgot'               => 'osclass/rewrite_user_forgot',
        'rewrite_user_change_password'      => 'osclass/rewrite_user_change_password',
        'rewrite_user_change_email'         => 'osclass/rewrite_user_change_email',
        'rewrite_user_change_email_confirm' => 'osclass/rewrite_user_change_email_confirm',
        'rewrite_user_change_username'      => 'osclass/rewrite_user_change_username',
    ),
    keymap(PermalinkSettingsScreen::register())
);
pin(
    'the mail-server screen',
    array(
        'mailserver_type'      => 'osclass/mailserver_type',
        'mailserver_host'      => 'osclass/mailserver_host',
        'mailserver_mail_from' => 'osclass/mailserver_mail_from',
        'mailserver_name_from' => 'osclass/mailserver_name_from',
        'mailserver_port'      => 'osclass/mailserver_port',
        'mailserver_username'  => 'osclass/mailserver_username',
        'mailserver_password'  => 'osclass/mailserver_password',
        'mailserver_ssl'       => 'osclass/mailserver_ssl',
        'mailserver_auth'      => 'osclass/mailserver_auth',
        'mailserver_pop'       => 'osclass/mailserver_pop',
    ),
    keymap(MailServerSettingsScreen::register())
);
pin(
    'the keyword-blocklist moderation switches',
    array(
        'keyword_spam_enabled'      => 'osclass/keyword_spam_enabled',
        'keyword_spam_hard_block'   => 'osclass/keyword_spam_hard_block',
        'report_autoblock'          => 'osclass/report_autoblock',
        'report_threshold'          => 'osclass/report_threshold',
        'enabled_recaptcha_reports' => 'osclass/enabled_recaptcha_reports',
    ),
    keymap(KeywordBlockSettingsScreen::register())
);
pin(
    'the captcha screen, whose version is a hidden constant',
    array(
        'recaptchaVersion'   => 'osclass/recaptcha_version',
        'captchaProvider'    => 'osclass/captchaProvider',
        'recaptchaPubKey'    => 'osclass/recaptchaPubKey',
        'recaptchaPrivKey'   => 'osclass/recaptchaPrivKey',
        'turnstileSiteKey'   => 'osclass/turnstileSiteKey',
        'turnstileSecretKey' => 'osclass/turnstileSecretKey',
    ),
    keymap(SpamSettingsScreen::registerCaptcha())
);
pin(
    'the sign-in limiter, which is the one screen here that is not an osclass preference',
    array(
        'login_throttle_enabled'       => 'security/login_throttle_enabled',
        'login_throttle_window'        => 'security/login_throttle_window',
        'login_throttle_max_ip'        => 'security/login_throttle_max_ip',
        'login_throttle_max_account'   => 'security/login_throttle_max_account',
        'login_attempt_retention_days' => 'security/login_attempt_retention_days',
    ),
    keymap(SpamSettingsScreen::registerLoginThrottle())
);
pin(
    'the hourly limits, one number per public action',
    array(
        'throttle_comment_post'    => 'osclass/throttle_comment_post',
        'throttle_ajax_upload'     => 'osclass/throttle_ajax_upload',
        'throttle_form_submit'     => 'osclass/throttle_form_submit',
        'throttle_site_contact'    => 'osclass/throttle_site_contact',
        'throttle_item_contact'    => 'osclass/throttle_item_contact',
        'throttle_user_contact'    => 'osclass/throttle_user_contact',
        'throttle_send_friend'     => 'osclass/throttle_send_friend',
        'throttle_alert_subscribe' => 'osclass/throttle_alert_subscribe',
        'throttle_message_send'    => 'osclass/throttle_message_send',
        'throttle_message_start'   => 'osclass/throttle_message_start',
    ),
    keymap(SpamSettingsScreen::registerLimits())
);
pin(
    'and the Akismet key and the search-alert rule',
    array('akismetKey' => 'osclass/akismetKey', 'alerts_require_login' => 'osclass/alerts_require_login', 'alerts_max_per_user' => 'osclass/alerts_max_per_user'),
    keymap(SpamSettingsScreen::registerAkismet()) + keymap(SpamSettingsScreen::registerAlerts())
);
// The sitemap readers ask for these exact keys in the osclass section, and robots.txt is a
// file: a preference row under its name would be a second copy nothing reads.
pin(
    'the sitemap settings, every one under its own name',
    array(
        'sitemap_number'      => 'osclass/sitemap_number',
        'sitemap_categories'  => 'osclass/sitemap_categories',
        'sitemap_pages'       => 'osclass/sitemap_pages',
        'sitemap_cities'      => 'osclass/sitemap_cities',
        'sitemap_regions'     => 'osclass/sitemap_regions',
        'sitemap_countries'   => 'osclass/sitemap_countries',
        'sitemap_cat_regions' => 'osclass/sitemap_cat_regions',
        'sitemap_cat_city'    => 'osclass/sitemap_cat_city',
    ),
    keymap(SitemapSettingsScreen::register())
);
pin('and the robots.txt box, which is no preference at all', array('sitemap_robots' => '(not stored)'), keymap(SitemapSettingsScreen::registerRobots()));
// Two position selects write one preference, each only while its watermark type is chosen.
// The type itself and the text options are no preference: the type is read back from which
// watermark is set, and the options travel as one JSON preference the after_save writes.
pin(
    'the media screen, where both watermark positions are one key',
    array(
        'dimThumbnail'          => 'osclass/dimThumbnail',
        'dimPreview'            => 'osclass/dimPreview',
        'dimNormal'             => 'osclass/dimNormal',
        'keep_original_image'   => 'osclass/keep_original_image',
        'browser_resize'        => 'osclass/browser_resize',
        'image_format'          => 'osclass/image_format',
        'jpeg_quality'          => 'osclass/jpeg_quality',
        'force_aspect_image'    => 'osclass/force_aspect_image',
        'maxSizeKb'             => 'osclass/maxSizeKb',
        'use_imagick'           => 'osclass/use_imagick',
        'watermark_type'        => '(not stored)',
        'watermark_text'        => 'osclass/watermark_text',
        'watermark_text_color'  => 'osclass/watermark_text_color',
        'background_color'      => '(not stored)',
        'watermark_text_place'  => 'osclass/watermark_place',
        'watermark_image_place' => 'osclass/watermark_place',
        'watermark_opacity'     => 'osclass/watermark_opacity',
    ),
    keymap(MediaSettingsScreen::register())
);
// The storage adapter, the worker and the connection test all read these exact keys, and the
// Better S3 adoption writes the same ones by hand.
pin(
    'the storage screen, every one under its own name',
    array(
        'storage_active'         => 'osclass/storage_active',
        'storage_s3_provider'    => 'osclass/storage_s3_provider',
        'storage_s3_bucket'      => 'osclass/storage_s3_bucket',
        'storage_s3_region'      => 'osclass/storage_s3_region',
        'storage_s3_endpoint'    => 'osclass/storage_s3_endpoint',
        'storage_s3_access_key'  => 'osclass/storage_s3_access_key',
        'storage_s3_secret_key'  => 'osclass/storage_s3_secret_key',
        'storage_s3_path_style'  => 'osclass/storage_s3_path_style',
        'storage_s3_public_url'  => 'osclass/storage_s3_public_url',
        'storage_s3_signed_urls' => 'osclass/storage_s3_signed_urls',
        'storage_s3_signed_ttl'  => 'osclass/storage_s3_signed_ttl',
        'storage_keep_local'     => 'osclass/storage_keep_local',
        'storage_s3_backup_bucket' => 'osclass/storage_s3_backup_bucket',
        'backup_keep'            => 'osclass/backup_keep',
    ),
    keymap(StorageSettingsScreen::register())
);

/* ------------------------------------------------------------------------------------ */

harness_section('general settings');

$main = array(
    'pageTitleen_US'               => 'My Classifieds',
    'pageTitlees_ES'               => 'Mis Clasificados',
    'pageTitlefr_FR'               => 'Mes Petites Annonces',
    'pageDescen_US'                => 'Things for sale',
    'pageDesces_ES'                => 'Cosas en venta',
    'contactEmail'                 => 'owner@example.test',
    'language'                     => 'es_ES',
    'admin_language'               => 'es_ES',
    'currency'                     => 'EUR',
    'weekStart'                    => '1',
    'timezone'                     => 'Europe/Madrid',
    'dateFormat'                   => 'Y/m/d',
    'timeFormat'                   => 'H:i',
    'num_rss_items'                => '25',
    'max_latest_items_at_home'     => '9',
    'default_results_per_page'     => '20',
    'selectable_parent_categories' => '1',
    'enabled_attachment'           => '1',
    'auto_cron'                    => '1',
    'googlemaps_api_key'           => ' gmk ',
    'update_channel'               => 'beta',
    'auto_security_updates'        => '1',
);
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_name = 'guest_message_confirm'");
osc_reset_preferences();
$run = drive('CAdminSettingsMain', '');
check('guest confirmation shows ticked before it is ever saved', strpos($run['drawn'], 'name="guest_message_confirm" id="field-guest_message_confirm" value="1" checked') !== false);
drive('CAdminSettingsMain', 'update', array('guest_message_confirm' => '1') + $main);
pin('ticked, it saves on', array('1', 'BOOLEAN'), pref($admin, 'guest_message_confirm'));
$run = drive('CAdminSettingsMain', 'update', $main);

pin('the save is CSRF-checked', array('update'), $run['csrf']);
pin('and reports one success', array('ok:General settings have been updated'), flashed($run));
pin('and goes back to the screen', array('http://localhost/oc-admin/index.php?page=settings'), $run['redirects']);
pin('the page title lands as typed, one per language', array(array('My Classifieds', 'STRING'), array('Mis Clasificados', 'STRING')), array(pref($admin, 'pageTitleen_US'), pref($admin, 'pageTitlees_ES')));
pin('and the single title follows the default language', array(array('Mis Clasificados', 'STRING'), array('Cosas en venta', 'STRING')), array(pref($admin, 'pageTitle'), pref($admin, 'pageDesc')));
pin('the contact address too', array('owner@example.test', 'STRING'), pref($admin, 'contactEmail'));
pin('the latest-listings count lands under the key readers use', array('9', 'INTEGER'), pref($admin, 'maxLatestItems@home'));
pin('and the search page size under its own', array('20', 'INTEGER'), pref($admin, 'defaultResultsPerPage@search'));
pin('the attachment switch under contact_attachment', array('1', 'BOOLEAN'), pref($admin, 'contact_attachment'));
check('and not under the name of its control', pref($admin, 'enabled_attachment') === null);
pin('the guest confirmation switch saves off', array('0', 'BOOLEAN'), pref($admin, 'guest_message_confirm'));
pin('the update channel is stored as chosen', array('beta', 'STRING'), pref($admin, 'update_channel'));
pin('the security updates switch is stored as a boolean', array('1', 'BOOLEAN'), pref($admin, 'auto_security_updates'));
pin('a hidden date format is stored like any other value', array('Y/m/d', 'STRING'), pref($admin, 'dateFormat'));
pin('and the time format is stored beside it', array('H:i', 'STRING'), pref($admin, 'timeFormat'));
pin('a key is trimmed', array('gmk', 'STRING'), pref($admin, 'googlemaps_api_key'));

// A checkbox that was not ticked submits nothing at all, and the preference has to say so
// rather than keeping the value from the last save.
page_cache_purged();
$run = drive('CAdminSettingsMain', 'update', array_diff_key($main, array('auto_cron' => 1)));
pin('an unticked switch stores a zero, not an empty string', array('0', 'BOOLEAN'), pref($admin, 'auto_cron'));
pin('a save that changed something clears the page cache', true, page_cache_purged());
drive('CAdminSettingsMain', 'update', array_diff_key($main, array('auto_cron' => 1)));
pin('the same save again changes nothing and clears nothing', false, page_cache_purged());

// The one rule the hand-written screen had that a type cannot express: a title of
// punctuation is not a title.
$run = drive('CAdminSettingsMain', 'update', array('pageTitleen_US' => '...') + $main);
pin('a title with no letter or digit is refused', array('warning:Page title field is required'), flashed($run));
pin('a refused save clears nothing', false, page_cache_purged());
pin('nothing is stored for it', array('My Classifieds', 'STRING'), pref($admin, 'pageTitleen_US'));
pin('and the screen is redrawn rather than redirected away from', array('settings/index.php'), $run['views']);
pin('with no redirect at all', array(), $run['redirects']);
check('with the rejected date format still in it', strpos($run['drawn'], 'value="..."') !== false);
$head = 'customHead_v' . $GLOBALS['viewCopies'];
ob_start();
$head();
$head = (string) ob_get_clean();
check('the browser checks the default language\'s title before sending', str_contains($head, "'pageTitlees_ES': { required: true")
    && str_contains($head, 'Page title: this field is required') && !str_contains($head, "'pageTitleen_US'"));

$run = drive('CAdminSettingsMain', 'update', array('pageTitlees_ES' => '') + $main);
pin('an empty title is refused too, naming its language', array('warning:Page title (Espanol) cannot be left empty'), flashed($run));

$run = drive('CAdminSettingsMain', 'update', array('language' => 'de_DE') + $main);
pin(
    'a language the site does not offer is refused rather than stored',
    array('warning:Default language is not one of the available options'),
    flashed($run)
);
pin('and the stored one is untouched', array('es_ES', 'STRING'), pref($admin, 'language'));

pin('the admin default language lands', array('es_ES', 'STRING'), pref($admin, 'admin_language'));
$run = drive('CAdminSettingsMain', 'update', array('admin_language' => 'fr_FR') + $main);
pin(
    'an admin language that is off for oc-admin is refused',
    array('warning:Default admin language is not one of the available options'),
    flashed($run)
);
pin('and the stored admin language is untouched', array('es_ES', 'STRING'), pref($admin, 'admin_language'));

$run = drive('CAdminSettingsMain', 'update', array('num_rss_items' => '-1') + $main);
pin('a negative count is refused', array('warning:' . $noun . ' in the RSS feed must be 0 or more'), flashed($run));
$run = drive('CAdminSettingsMain', 'update', array('num_rss_items' => '') + $main);
pin('and a blank one is the zero the screen has always stored', array('0', 'INTEGER'), pref($admin, 'num_rss_items'));
drive('CAdminSettingsMain', 'update', array('attachment_max_mb' => '3') + $main);
pin('the attachment limit is saved as a whole number', array('3', 'INTEGER'), pref($admin, 'attachment_max_mb'));
$run = drive('CAdminSettingsMain', 'update', array('attachment_max_mb' => '0') + $main);
pin('an attachment limit below 1 MB is stored as 1', array('1', 'INTEGER'), pref($admin, 'attachment_max_mb'));

harness_section('address lookup choices');
\mindstellar\location\GeocodeProviderRegistry::getInstance()->register(new class () implements \mindstellar\location\GeocodeProvider {
    public function id(): string
    {
        return 'unready';
    }

    public function label(): string
    {
        return 'Unready Maps';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function geocode(string $address, ?string $countryCode = null): ?array
    {
        return null;
    }

    public function cacheTtl(): ?int
    {
        return null;
    }

    public function attribution(): string
    {
        return '';
    }
});
seed_pref($admin, 'geocode_provider', 'gone');
osc_reset_preferences();
// The form is declared once per request, so the choice list is read straight from its builder.
$builder = new ReflectionMethod(\mindstellar\admin\form\MainSettingsScreen::class, 'geocodeProviders');
$builder->setAccessible(true);
$choices = $builder->invoke(null);
pin('a pick whose plugin is gone stays offered', 'gone (plugin not active)', $choices['gone'] ?? null);
pin('a provider that is not set up says so', 'Unready Maps (not set up yet)', $choices['unready'] ?? null);
seed_pref($admin, 'geocode_provider', '');
osc_reset_preferences();

harness_section('comment settings');

$comments = array(
    'enabled_comments'      => '1',
    'moderate_comments'     => '1',
    'num_moderate_comments' => '3',
    'comments_per_page'     => '25',
);
$run = drive('CAdminSettingsComments', 'comments_post', $comments);
pin('moderation on stores the count, not the tick', array('3', 'STRING'), pref($admin, 'moderate_comments'));
check('and the box beside it is no preference of its own', pref($admin, 'num_moderate_comments') === null);
pin('the page size lands', array('25', 'INTEGER'), pref($admin, 'comments_per_page'));
pin('and the switches beside it', array('1', 'BOOLEAN'), pref($admin, 'enabled_comments'));

$run = drive('CAdminSettingsComments', 'comments_post', array('moderate_comments' => '') + $comments);
pin('moderation off is the -1 every reader understands', array('-1', 'STRING'), pref($admin, 'moderate_comments'));

$run = drive('CAdminSettingsComments', 'comments_post', array('comments_per_page' => '') + $comments);
pin(
    'a blank page size is refused, as it always was',
    array('warning:Comments per page cannot be left empty'),
    flashed($run)
);
pin('and nothing was written', array('-1', 'STRING'), pref($admin, 'moderate_comments'));

// Both counts were checked with osc_validate_int() before the screen was declared, so a
// decimal never reached the column. Nothing downstream would notice one -- every reader
// casts -- which is exactly why it would sit there.
$run = drive('CAdminSettingsComments', 'comments_post', array('comments_per_page' => '2.5') + $comments);
pin('a page size typed with a decimal point is stored whole', array('2', 'INTEGER'), pref($admin, 'comments_per_page'));
$run = drive('CAdminSettingsComments', 'comments_post', array('num_moderate_comments' => '3.7') + $comments);
pin('and so is the count the moderation switch takes its value from', array('3', 'STRING'), pref($admin, 'moderate_comments'));

// The box lives inside .comments_approved, which the page's own script sets to display:none
// while moderation is off. A browser will not submit a form holding a required control it
// cannot show: no submit event fires, the page's validator never runs, #error_list stays
// empty and the save button looks dead. The save enforces the rule instead.
$html = drive('CAdminSettingsComments', 'comments')['drawn'];
preg_match('/<input[^>]*name="num_moderate_comments"[^>]*>/', $html, $hidden);
check('the box the page sometimes hides is drawn', $hidden !== array());
check(
    'and carries no native required',
    $hidden !== array() && strpos($hidden[0], 'required') === false,
    $hidden[0] ?? '(not drawn)'
);
preg_match('/<input[^>]*name="comments_per_page"[^>]*>/', $html, $always);
check(
    'while the field beside it that is always on screen still does',
    $always !== array() && strpos($always[0], 'required') !== false,
    $always[0] ?? '(not drawn)'
);
$run = drive('CAdminSettingsComments', 'comments_post', array('num_moderate_comments' => '') + $comments);
pin(
    'and an empty box with moderation on is still refused, by the save',
    array('warning:Approved comments before an author is trusted cannot be left empty'),
    flashed($run)
);
$run = drive('CAdminSettingsComments', 'comments_post', array(
    'moderate_comments'     => '',
    'num_moderate_comments' => '',
) + $comments);
pin(
    'with moderation off it is not asked for at all',
    array('ok:Comment settings have been updated'),
    flashed($run)
);
pin('and the -1 lands', array('-1', 'STRING'), pref($admin, 'moderate_comments'));

harness_section('listing settings');

// Each page is declared once per request from the site mode; a test that flips the mode
// drops the declaration so the next draw makes it again.
$forgetPage = static function (string $pageId): void {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[$pageId]);
    $entries->setValue($registry, $all);
};
$setMode = static function (string $mode) use ($admin, $forgetPage): void {
    seed_pref($admin, 'site_mode', $mode);
    osc_reset_preferences();
    $forgetPage(ItemSettingsScreen::PAGE_ID);
};
$runMode = (string) (pref($admin, 'site_mode')[0] ?? 'classifieds');
$setMode('classifieds');

$items = array(
    'items_wait_time'           => '30',
    'moderate_items'            => '1',
    'num_moderate_items'        => '4',
    'max_chars_per_title'       => '80',
    'max_chars_per_description' => '4000',
);
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name = 'reg_user_can_send_friend'");
osc_reset_preferences();
check(
    'sharing is registered-only when never saved',
    (bool)osc_settings_values(ItemSettingsScreen::register())['reg_user_can_send_friend']
);

$run = drive('CAdminItems', 'settings_post', $items);
pin('the save is accepted', array("ok:Listings' settings have been updated"), flashed($run));
pin('moderation on stores the count', array('4', 'STRING'), pref($admin, 'moderate_items'));
pin('the wait time lands', '30', pref($admin, 'items_wait_time')[0] ?? null);

$settings = new \mindstellar\form\FormSettings();
$settings->saveRules('listing', 'photos', array('mode' => 'optional'));
drive('CAdminItems', 'settings_post', array('photos_min' => '3') + $items);
pin('the photo minimum is kept in the Listing basics row', 3, $settings->rules('listing', 'photos')['min']);
pin('and the old key stays 0 while Photos is not Required', '0', pref($admin, 'item_photos_min')[0] ?? null);
$settings->saveRules('listing', 'photos', array('mode' => 'required'));
drive('CAdminItems', 'settings_post', array('photos_min' => '2', 'numImages@items' => '5') + $items);
pin('with Photos Required the old key follows the minimum', '2', pref($admin, 'item_photos_min')[0] ?? null);
$run = drive('CAdminItems', 'settings_post', array('photos_min' => '6', 'numImages@items' => '5') + $items);
pin('a minimum above the photo limit is refused and not saved', array(2, '2'), array($settings->rules('listing', 'photos')['min'], pref($admin, 'item_photos_min')[0] ?? null));
$run = drive('CAdminItems', 'settings_post', array('photos_min' => '150', 'numImages@items' => '0') + $items);
pin('a minimum above 100 is refused with its message', array(array('warning:Minimum photos must be 100 or less'), 2), array(flashed($run), $settings->rules('listing', 'photos')['min']));
drive('CAdminItems', 'settings_post', array('photos_min' => '0', 'numImages@items' => '5') + $items);
pin('a minimum of 0 is raised to 1', array(1, '1'), array($settings->rules('listing', 'photos')['min'], pref($admin, 'item_photos_min')[0] ?? null));
$settings->saveRules('listing', 'photos', array('mode' => 'optional'));

drive('CAdminItems', 'settings_post', array('moderate_items' => '') + $items);
pin('moderation off stores -1', '-1', pref($admin, 'moderate_items')[0] ?? null);

drive('CAdminItems', 'settings_post', array('items_wait_time' => '-5') + $items);
pin('a negative wait time is saved as 0', '0', pref($admin, 'items_wait_time')[0] ?? null);

$run = drive('CAdminItems', 'settings_post', array('max_chars_per_title' => '101', 'items_wait_time' => '9') + $items);
pin('a title length past the column is refused with its message', array('warning:Titles can be 1 to 100 characters.'), flashed($run));
pin('and nothing was written', '0', pref($admin, 'items_wait_time')[0] ?? null);
$run = drive('CAdminItems', 'settings_post', array('max_chars_per_title' => '0') + $items);
pin('so is a zero title length', array('warning:Titles can be 1 to 100 characters.'), flashed($run));

drive('CAdminItems', 'settings_post', array('search_count_cap' => '5000000') + $items);
pin('a search count limit past the most is saved as the most', '100000', pref($admin, 'search_count_cap')[0] ?? null);
drive('CAdminItems', 'settings_post', array('search_count_cap' => '-3') + $items);
pin('a negative search count limit is saved as 0', '0', pref($admin, 'search_count_cap')[0] ?? null);
drive('CAdminItems', 'settings_post', array('item_place_from_list' => '1', 'item_place_style' => 'fields') + $items);
pin('the Settings screen no longer stores the place choices', array(false, false), array(pref($admin, 'item_place_from_list') !== null && pref($admin, 'item_place_from_list')[0] === '1', osc_item_place_style() === 'fields'));

seed_pref($admin, 'reg_user_post', '1', 'BOOLEAN');
seed_pref($admin, 'moderate_items', '4');
seed_pref($admin, 'logged_user_item_validation', '1', 'BOOLEAN');
$setMode('shop');
$run = drive('CAdminItems', 'settings_post', array('moderate_items' => '', 'items_wait_time' => '12') + $items);
pin(
    'a shop save keeps the posting and e-mail confirmation settings it hides',
    array(array('1', 'BOOLEAN'), array('4', 'STRING'), array('1', 'BOOLEAN'), '12'),
    array(pref($admin, 'reg_user_post'), pref($admin, 'moderate_items'), pref($admin, 'logged_user_item_validation'), pref($admin, 'items_wait_time')[0] ?? null)
);
$setMode($runMode);

harness_section('user settings');

$run = drive('CAdminUsers', 'settings_post', array('username_blacklist' => ' Admin , ROOT,mod '));
pin('the save is accepted', array('ok:User settings have been updated'), flashed($run));
pin('the username blacklist is trimmed and lower-cased', 'admin,root,mod', pref($admin, 'username_blacklist')[0] ?? null);

harness_section('latest searches');

$run = drive('CAdminSettingsLatestSearches', 'latestsearches_post', array(
    'save_latest_searches' => '1',
    'purge_searches'       => 'custom',
    'customPurge'          => '250',
));
pin('the hidden field is what is stored', array('250', 'STRING'), pref($admin, 'purge_latest_searches'));
pin('and the switch beside it', array('1', 'BOOLEAN'), pref($admin, 'save_latest_searches'));
check('while the presets are stored nowhere', pref($admin, 'purge_searches') === null);

$run = drive('CAdminSettingsLatestSearches', 'latestsearches_post', array(
    'save_latest_searches' => '',
    'purge_searches'       => 'custom',
    'customPurge'          => '',
));
pin('an empty answer is refused', array('warning:Custom number cannot be left empty'), flashed($run));
pin('and the switch is not written either -- a refused save is not half a save', array('1', 'BOOLEAN'), pref($admin, 'save_latest_searches'));

harness_section('mail server');

$mail = array(
    'mailserver_type'      => 'custom',
    'mailserver_host'      => 'smtp.example.test',
    'mailserver_mail_from' => 'noreply@example.test',
    'mailserver_name_from' => 'Example',
    'mailserver_port'      => '587',
    'mailserver_username'  => 'postmaster',
    'mailserver_password'  => '',
    'mailserver_ssl'       => 'tls',
);
$run = drive('CAdminSettingsMailserver', 'mailserver_post', $mail);
pin('a blank password leaves the stored one alone', array('the-old-one', 'STRING'), pref($admin, 'mailserver_password'));
pin('the host lands', array('smtp.example.test', 'STRING'), pref($admin, 'mailserver_host'));
pin('and the port is a number', array('587', 'INTEGER'), pref($admin, 'mailserver_port'));

$run = drive('CAdminSettingsMailserver', 'mailserver_post', array('mailserver_password' => 'a new one') + $mail);
pin('a typed password replaces it', array('a new one', 'STRING'), pref($admin, 'mailserver_password'));

$run = drive('CAdminSettingsMailserver', 'mailserver_post', array('mailserver_mail_from' => 'not an address') + $mail);
pin(
    'an address that is not one is refused rather than rewritten',
    array('warning:Mail from is not a valid email address'),
    flashed($run)
);
pin('and nothing else was written either', array('a new one', 'STRING'), pref($admin, 'mailserver_password'));

// The one type that keeps its whitespace. An SMTP password with a space at either end is
// the password; a trimmed copy of it fails to authenticate, and the screen that stored it
// says the settings have been updated.
$run = drive('CAdminSettingsMailserver', 'mailserver_post', array(
    'mailserver_password' => '  pa ss  ',
    'mailserver_username' => ' postmaster ',
) + $mail);
pin('a password is stored exactly as typed', array('  pa ss  ', 'STRING'), pref($admin, 'mailserver_password'));
pin('while the box above it is trimmed like everything else', array('postmaster', 'STRING'), pref($admin, 'mailserver_username'));

harness_section('advanced settings, and the effect that belongs to them');

$run = drive('CAdminSettingsAdvanced', 'advanced_post', array('e_type' => 'city', 's_host' => ' example.test '));
pin('the subdomain type lands under its own key', array('city', 'STRING'), pref($admin, 'subdomain_type'));
pin('and the host, trimmed', array('example.test', 'STRING'), pref($admin, 'subdomain_host'));
pin('the slugs are recalculated once', array('slug:pass', 'slug:city'), $run['effects']);

$run = drive('CAdminSettingsAdvanced', 'advanced_post', array('e_type' => 'planet', 's_host' => 'x'));
pin(
    'a subdomain type the screen never offered is refused',
    array('warning:Subdomain type is not one of the available options'),
    flashed($run)
);
pin('nothing is recalculated for a save that did not happen', array(), $run['effects']);
pin('and the stored type is untouched', array('city', 'STRING'), pref($admin, 'subdomain_type'));

harness_section('spam and bots');

$throttle = array(
    'login_throttle_enabled'       => '1',
    'login_throttle_window'        => '0',
    'login_throttle_max_ip'        => '0',
    'login_throttle_max_account'   => '-5',
    'login_attempt_retention_days' => '-1',
);
$run = drive('CAdminSettingsSpamnBots', 'login_throttle_post', $throttle);
pin('the sign-in protection save is CSRF-checked', array('login_throttle_post'), $run['csrf']);
pin('a zero window is floored, not refused', array('1', 'INTEGER'), pref($admin, 'login_throttle_window', 'security'));
pin('and so is a negative account limit', array('1', 'INTEGER'), pref($admin, 'login_throttle_max_account', 'security'));
pin('retention floors at zero instead', array('0', 'INTEGER'), pref($admin, 'login_attempt_retention_days', 'security'));
pin('the throttle switch is a boolean', array('1', 'BOOLEAN'), pref($admin, 'login_throttle_enabled', 'security'));
check('and none of it landed in the osclass section', pref($admin, 'login_throttle_window') === null);
pin('the save reports itself once', array('ok:Sign-in protection settings have been updated'), flashed($run));

$run = drive('CAdminSettingsKeywordBlock', 'akismet_post', array('akismetKey' => '  abc123  '));
pin('the Akismet save is CSRF-checked', array('akismet_post'), $run['csrf']);
pin('an Akismet key is trimmed', array('abc123', 'STRING'), pref($admin, 'akismetKey'));
pin('and a key that was set says so', array('ok:Your Akismet key has been updated'), flashed($run));
pin('and the save goes back to Spam filter', array('http://localhost/oc-admin/index.php?page=settings&action=keyword_block'), $run['redirects']);
$akismetDrawn = static function (): string {
    $form = SpamSettingsScreen::formVars(1)['akismet'];
    ob_start();
    osc_admin_settings_form($form['id'], array('titles' => false) + $form);

    return (string)ob_get_clean();
};
$drawn = $akismetDrawn();
check('a saved key is never in the page', !str_contains($drawn, 'abc123') && str_contains($drawn, 'placeholder="••••••••"'));
check('and it can be removed', str_contains($drawn, 'name="akismetKey_remove"'));
drive('CAdminSettingsKeywordBlock', 'akismet_post', array('akismetKey' => '  '));
pin('an empty box keeps the saved key', array('abc123', 'STRING'), pref($admin, 'akismetKey'));
drive('CAdminSettingsKeywordBlock', 'akismet_post', array('akismetKey' => 'new456', 'akismetKey_remove' => '1'));
pin('a typed key wins over the remove box', array('new456', 'STRING'), pref($admin, 'akismetKey'));
$run = drive('CAdminSettingsKeywordBlock', 'akismet_post', array('akismetKey' => '', 'akismetKey_remove' => '1'));
pin('a cleared one says the other thing', array('info:Your Akismet key has been cleared'), flashed($run));
pin('and the preference is empty', array('', 'STRING'), pref($admin, 'akismetKey'));
check('with no key saved there is nothing to remove', !str_contains($akismetDrawn(), 'akismetKey_remove'));

// A refused save registered the form before the status was known; the redraw still shows it.
SpamSettingsScreen::registerAkismet();
$akismetForm = SpamSettingsScreen::formVars(2)['akismet'];
ob_start();
osc_admin_settings_form($akismetForm['id'], array('titles' => false) + $akismetForm);
$akismetHtml = (string)ob_get_clean();
check('the Akismet status shows on a redraw after a refused save', str_contains($akismetHtml, 'The key you entered is invalid'), substr($akismetHtml, 0, 300));
SpamSettingsScreen::registerAkismet(3);
ob_start();
osc_admin_settings_form($akismetForm['id'], array('titles' => false) + $akismetForm);
check('a later status replaces it', str_contains((string)ob_get_clean(), 'Akismet is disabled'));

harness_section('Settings › Security: old tab links open the new places');
foreach (array(
    'akismet'  => 'http://localhost/oc-admin/index.php?page=settings&action=keyword_block',
    'alerts'   => 'http://localhost/oc-admin/index.php?page=settings&action=spamNbots&tab=limits#s-search-alerts',
    'messages' => 'http://localhost/oc-admin/index.php?page=messages&action=settings',
) as $oldTab => $to) {
    $run = drive('CAdminSettingsSpamnBots', 'spamNbots', array('tab' => $oldTab));
    pin("tab=$oldTab goes to its new place", array(array($to), ''), array($run['redirects'], $run['drawn']));
}
foreach (array('signin' => 'field-login_throttle_window', 'captcha' => 'field-captchaProvider', 'limits' => 'field-throttle_send_friend') as $newTab => $field) {
    $run = drive('CAdminSettingsSpamnBots', 'spamNbots', array('tab' => $newTab));
    check("tab=$newTab draws its own form", $run['redirects'] === array() && strpos($run['drawn'], $field) !== false);
}
$run = drive('CAdminSettingsSpamnBots', 'spamNbots');
check('no tab opens Sign-in, with the link to two-step sign-in', strpos($run['drawn'], 'field-login_throttle_window') !== false
    && strpos($run['drawn'], 'page=admins&amp;action=edit#two-factor') !== false);
$run = drive('CAdminSettingsSpamnBots', 'spamNbots', array('tab' => 'limits'));
check('Limits also holds the search alert rules', strpos($run['drawn'], 'field-alerts_max_per_user') !== false
    && strpos($run['drawn'], 'id="s-search-alerts"') !== false);
check('the screen draws no tab row of its own; the Security group row is the only one', strpos($run['drawn'], 'tab=akismet') === false
    && strpos($run['drawn'], 'tab=messages') === false);
foreach (array('recaptcha_post' => 'settings_captcha', 'limits_post' => 'settings_limits', 'alerts_post' => 'settings_limits',
    'login_throttle_post' => 'settings_spambots', 'akismet_post' => 'settings_keyword_block') as $postAction => $entry) {
    $_GET                    = array();
    $_POST                   = array('page' => 'settings', 'action' => $postAction);
    $_SERVER['QUERY_STRING'] = '';
    Params::init();
    $sidebar = new AdminMenu();
    $sidebar->init();
    pin("a refused $postAction keeps its Security tab lit", array('settings', $entry), $sidebar->currentIds());
}

$spamFilter = drive('CAdminSettingsKeywordBlock', 'keyword_block')['drawn'];
$akismetAt  = strpos($spamFilter, 'value="akismet_post"');
check('Spam filter draws the Akismet form above the keyword blocklist',
    $akismetAt !== false && str_contains($spamFilter, 'name="akismetKey"') && $akismetAt < (int) strpos($spamFilter, 'value="keyword_block_prefs_post"'));

$run = drive('CAdminSettingsSpamnBots', 'recaptcha_post', array(
    'recaptchaVersion'   => '2',
    'captchaProvider'    => 'turnstile',
    'recaptchaPubKey'    => '',
    'recaptchaPrivKey'   => '',
    'turnstileSiteKey'   => 'site',
    'turnstileSecretKey' => 'secret',
));
pin('the captcha save is CSRF-checked', array('recaptcha_post'), $run['csrf']);
pin('the provider lands', array('turnstile', 'STRING'), pref($admin, 'captchaProvider'));
pin('the hidden version keeps the key it has always had', array('2', 'STRING'), pref($admin, 'recaptcha_version'));
pin('and a blank site key is cleared rather than left alone', array('', 'STRING'), pref($admin, 'recaptchaPubKey'));
$captchaKeys = array('recaptchaVersion' => '2', 'captchaProvider' => 'turnstile', 'turnstileSiteKey' => 'site');
drive('CAdminSettingsSpamnBots', 'recaptcha_post', $captchaKeys + array('recaptchaPrivKey' => 'other', 'turnstileSecretKey' => ''));
pin('a blank secret key keeps the saved one', array('secret', 'STRING'), pref($admin, 'turnstileSecretKey'));
drive('CAdminSettingsSpamnBots', 'recaptcha_post', $captchaKeys + array('turnstileSecretKey_remove' => '1'));
pin('Remove key clears its own key', array('', 'STRING'), pref($admin, 'turnstileSecretKey'));
pin('and no other', array('other', 'STRING'), pref($admin, 'recaptchaPrivKey'));

$run = drive('CAdminSettingsSpamnBots', 'limits_post', array('throttle_send_friend' => '0', 'throttle_form_submit' => '-3'));
pin('the limits save is CSRF-checked', array('limits_post'), $run['csrf']);
pin('a limit of 0 is stored, switching it off', array('0', 'INTEGER'), pref($admin, 'throttle_send_friend'));
pin('a negative limit is floored at 0', array('0', 'INTEGER'), pref($admin, 'throttle_form_submit'));
pin('the limits save reports itself once', array('ok:Limits have been updated'), flashed($run));
check('a spam save returns to its tab', str_ends_with((string) end($run['redirects']), '&tab=limits'), (string) end($run['redirects']));

$run = drive('CAdminSettingsSpamnBots', 'alerts_post', array('alerts_require_login' => '1'));
pin('the search-alert save is CSRF-checked', array('alerts_post'), $run['csrf']);
pin('the alert rule is a boolean', array('1', 'BOOLEAN'), pref($admin, 'alerts_require_login'));
$run = drive('CAdminSettingsSpamnBots', 'alerts_post', array('alerts_max_per_user' => '-4'));
pin('the saved-search limit is a number, floored at 0', array('0', 'INTEGER'), pref($admin, 'alerts_max_per_user'));

$run = drive('CAdminMessages', 'messages_post', array('message_max_links' => '2', 'message_max_length' => '100', 'message_report_link' => '1', 'message_report_days' => '5'));
pin('the old messages_post action is CSRF-checked', array('messages_post'), $run['csrf']);

harness_section('security actions need the CSRF token');
foreach (array(
    array('CAdminSettingsSpamnBots', 'login_throttle_unblock', array('ip' => '203.0.113.9', 'context' => 'admin')),
    array('CAdminSettingsSpamnBots', 'login_throttle_reset', array()),
    array('CAdminSettingsKeywordBlock', 'keyword_block_add_post', array('s_keyword' => 'csrf-pin')),
    array('CAdminSettingsKeywordBlock', 'keyword_block_edit_post', array('id' => '0', 's_keyword' => 'csrf-pin')),
    array('CAdminSettingsKeywordBlock', 'keyword_block_delete', array('id' => array('0'))),
    array('CAdminSettingsKeywordBlock', 'keyword_block_import_post', array('keywords' => '')),
) as [$controller, $securityAction, $securityFields]) {
    $run = drive($controller, $securityAction, $securityFields);
    check($securityAction . ' is CSRF-checked', in_array($securityAction, $run['csrf'], true));
}

harness_section('keyword blocklist moderation');

$run = drive('CAdminSettingsKeywordBlock', 'keyword_block_prefs_post', array(
    'keyword_spam_enabled' => '1',
    'report_threshold'     => '0',
));
pin('the threshold is floored at one reporter', array('1', 'INTEGER'), pref($admin, 'report_threshold'));
pin('the filter switch is a boolean', array('1', 'BOOLEAN'), pref($admin, 'keyword_spam_enabled'));
pin('and an untouched switch is off', array('0', 'BOOLEAN'), pref($admin, 'report_autoblock'));

harness_section('billing, and the registrations that follow a save');

$pricing = array(
    'billing_free_live_listings' => '5',
    'billing_slot_enabled'       => '1',
    'billing_slot_credits'       => '-3',
    'billing_slot_quantity'      => '0',
    'billing_premium_enabled'    => '',
    'billing_premium_credits'    => '10',
    'billing_premium_days'       => '30',
    'billing_currency'           => 'eur',
);
seed_pref($admin, 'billing_enabled', '1', 'BOOLEAN');
osc_reset_preferences();
$run = drive('CAdminSettingsBilling', 'billing_pricing_post', array('billing_premium_enabled' => '1') + $pricing);
pin('the Pricing form does not own the currency: a posted one is not stored', array('USD', 'STRING'), pref($admin, 'billing_currency'));
check('a save returns to the tab it came from', str_ends_with((string) end($run['redirects']), '&tab=pricing'), (string) end($run['redirects']));
pin('a negative price is floored', array('0', 'INTEGER'), pref($admin, 'billing_slot_credits'));
pin('and a zero quantity at one', array('1', 'INTEGER'), pref($admin, 'billing_slot_quantity'));
pin('the products are registered again', array('billing:premium', 'billing:slot'), $run['effects']);

check('the cash on delivery areas script is not loaded on another tab', !in_array('admin-cod-areas', Scripts::getInstance()->queue ?? array(), true));

$run = drive('CAdminSettingsBilling', 'billing_post', array('billing_enabled' => '1'));
pin('the billing switch is a boolean', array('1', 'BOOLEAN'), pref($admin, 'billing_enabled'));
pin('and reports itself', array('ok:Billing settings have been updated'), flashed($run));
$forgetSwitchPage = static fn () => $forgetPage(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SWITCH);
seed_pref($admin, 'site_mode', 'shop');
osc_reset_preferences();
$forgetSwitchPage();
drive('CAdminSettingsBilling', 'billing_post', array());
pin('a shop cannot untick billing', array(array('1', 'BOOLEAN'), true), array(pref($admin, 'billing_enabled'), osc_billing_enabled()));
seed_pref($admin, 'billing_enabled', '0', 'BOOLEAN');
osc_reset_preferences();
drive('CAdminSettingsBilling', 'billing_post', array());
$switch = SettingsPageRegistry::getInstance()->fields(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SWITCH)['billing_enabled'] ?? array();
pin('and stored off it is still on, the box drawn ticked and locked', array(true, true, true), array(osc_billing_enabled(), !empty($switch['disabled']), !empty($switch['default'])));
seed_pref($admin, 'billing_enabled', '1', 'BOOLEAN');
seed_pref($admin, 'site_mode', 'classifieds');
osc_reset_preferences();
$forgetSwitchPage();

$forgetShopPage = static fn () => $forgetPage(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SHOP);
seed_pref($admin, 'site_mode', 'shop');
osc_reset_preferences();
$forgetShopPage();

$shop = array(
    'billing_shipping_flat' => '49.50',
    'billing_free_over'     => '999',
    'billing_cod_enabled'   => '1',
    'billing_cod_fee'       => '5',
    'billing_hold_days'     => '0',
    'billing_card_hold_minutes' => '1',
    'billing_open_hold_orders' => '-2',
    'billing_order_prefix'  => 'KC1',
);
$run = drive('CAdminSettingsBilling', 'billing_shop_post', $shop);
pin('the shop form checks the CSRF token', array('billing_shop_post'), $run['csrf']);
pin('and reports itself', array('ok:Shop settings have been updated'), flashed($run));
check('and returns to its tab', str_ends_with((string) end($run['redirects']), '&tab=shop'), (string) end($run['redirects']));
pin('amounts are stored as micros', array(array('49500000', 'STRING'), array('999000000', 'STRING')), array(pref($admin, 'billing_shipping_flat'), pref($admin, 'billing_free_over')));
pin('the hold is at least a day', array('1', 'INTEGER'), pref($admin, 'billing_hold_days'));
pin('the open order limit is never negative', array('0', 'INTEGER'), pref($admin, 'billing_open_hold_orders'));
pin('the card hold is at least 5 minutes', array('5', 'INTEGER'), pref($admin, 'billing_card_hold_minutes'));
drive('CAdminSettingsBilling', 'billing_shop_post', array('billing_card_hold_minutes' => '500') + $shop);
pin('and at most 120', array('120', 'INTEGER'), pref($admin, 'billing_card_hold_minutes'));
pin('cash on delivery is a boolean', array('1', 'BOOLEAN'), pref($admin, 'billing_cod_enabled'));
pin('the prefix keeps letters, digits and dashes', array('KC1', 'STRING'), pref($admin, 'billing_order_prefix'));
drive('CAdminSettingsBilling', 'billing_shop_post', array('shop_country' => 'Spain', 'shop_region' => 'Madrid', 'shop_city' => 'Madrid') + $shop);
pin('the store address is stored', array(array('Spain', 'STRING'), array('Madrid', 'STRING'), array('Madrid', 'STRING')), array(pref($admin, 'shop_country'), pref($admin, 'shop_region'), pref($admin, 'shop_city')));
$run = drive('CAdminSettingsBilling', 'billing_shop_post', array('shop_country' => 'UK', 'shop_region' => 'Madrid', 'shop_city' => 'Madrid') + $shop);
pin('a store country a listing would refuse is refused here', array('warning:Country too short.'), flashed($run));
pin('and the stored one is kept', array('Spain', 'STRING'), pref($admin, 'shop_country'));
$run = drive('CAdminSettingsBilling', 'billing_shop_post', array('shop_country' => 'Spain', 'shop_region' => 'Madrid', 'shop_city' => str_repeat('a', 101)) + $shop);
pin('so is a city longer than a listing holds', array('warning:City must be 100 characters or fewer'), flashed($run));
$run = drive('CAdminSettingsBilling', 'billing_receipts_post', array('billing_invoice_on' => '1', 'billing_invoice_prefix' => 'inv/', 'billing_credit_prefix' => 'cn-'));
pin('the receipts form checks the CSRF token', array('billing_receipts_post'), $run['csrf']);
pin('invoice prefixes are stored in capitals', array(array('INV/', 'STRING'), array('CN-', 'STRING'), array('1', 'BOOLEAN')), array(pref($admin, 'billing_invoice_prefix'), pref($admin, 'billing_credit_prefix'), pref($admin, 'billing_invoice_on')));
$run = drive('CAdminSettingsBilling', 'billing_receipts_post', array('billing_invoice_on' => '1', 'billing_invoice_prefix' => 'IN V!', 'billing_credit_prefix' => 'CN-'));
check('a prefix with a space or symbol is refused', str_starts_with((string) (flashed($run)[0] ?? ''), 'warning:'), json_encode(flashed($run)));
pin('and the stored prefix is kept', array('INV/', 'STRING'), pref($admin, 'billing_invoice_prefix'));
$run = drive('CAdminSettingsBilling', 'billing_receipts_post', array('billing_invoice_on' => '1', 'billing_invoice_prefix' => 'ABCDEFGHIJKLM', 'billing_credit_prefix' => 'CN-'));
check('a prefix over 12 characters is refused', str_starts_with((string) (flashed($run)[0] ?? ''), 'warning:'), json_encode(flashed($run)));
drive('CAdminSettingsBilling', 'billing_receipts_post', array('billing_invoice_prefix' => 'INV-', 'billing_credit_prefix' => 'CN-'));
pin('an unticked box turns invoices off', array('0', 'BOOLEAN'), pref($admin, 'billing_invoice_on'));
$run = drive('CAdminSettingsBilling', 'billing_shop_post', array('billing_shipping_flat' => 'lots') + $shop);
pin('an amount that is not a number is refused', array('warning:Delivery charge: enter an amount of 0 or more, e.g. 49 or 49.50.'), flashed($run));
$run = drive('CAdminSettingsBilling', 'billing_shop_post', array('billing_shipping_flat' => 'abc', 'billing_free_over' => 'abc', 'billing_cod_fee' => '-5', 'billing_order_prefix' => 'a b<>!') + $shop);
pin('every bad field gets its own message', array('warning:Delivery charge: enter an amount of 0 or more, e.g. 49 or 49.50.', 'warning:Free delivery from: enter an amount of 0 or more, e.g. 49 or 49.50.', 'warning:Cash on delivery fee: enter an amount of 0 or more, e.g. 49 or 49.50.', 'warning:The order number prefix can only use letters, digits and dashes.'), flashed($run));
check('and the form shows what was posted', str_contains($run['drawn'], 'value="abc"') && str_contains($run['drawn'], 'value="-5"'));
pin('and nothing is written', array('49500000', 'STRING'), pref($admin, 'billing_shipping_flat'));
pin('a refused shop save redraws its own tab', 'shop', __get('billing_tab'));
pin('the shop tab heads each of its sections', array(1, 1, 1, 1), array_map(static fn ($t) => preg_match('#<h2[^>]*>' . preg_quote($t, '#') . '</h2>#', $run['drawn']), array('Delivery', 'Cash on delivery', 'Store address', 'Orders')));
check('the areas search is a combobox over a listbox', str_contains($run['drawn'], 'role="combobox"') && str_contains($run['drawn'], 'aria-controls="cod-areas-results"') && str_contains($run['drawn'], 'id="cod-areas-results" role="listbox"'));
// In Chrome with cod-areas.js: two places found, the second chosen with the arrow keys and Enter.
$codPicked = chrome_page_reading((string) preg_replace('~<script\b[^>]*\bsrc=[^>]*></script>~', '', $run['drawn']), array('osc.js', 'ui-osc.js', 'cod-areas.js'), <<<'JS'
window.fetch = function () {
    return Promise.resolve({json: function () { return {countries: [{code: 'ES', name: 'Spain'}], regions: [{id: 7, name: 'Madrid', country_name: 'Spain'}]}; }});
};
var box = document.querySelector('[data-cod-search]');
var key = function (name) { box.dispatchEvent(new KeyboardEvent('keydown', {key: name, bubbles: true, cancelable: true})); };
box.value = 'Sp';
box.dispatchEvent(new Event('input'));
setTimeout(function () {
    var r = {roles: Array.from(document.querySelectorAll('[data-cod-results] li'), function (li) { return li.getAttribute('role'); })};
    key('ArrowDown');
    key('ArrowDown');
    r.active = box.getAttribute('aria-activedescendant') === document.querySelectorAll('[data-cod-results] li')[1].id;
    key('Enter');
    r.stored = JSON.parse(document.querySelector('input[name="billing_cod_areas"]').value || '[]').pop();
    document.getElementById('osc-out').textContent = JSON.stringify(r);
}, 400);
JS);
if ($codPicked !== null) {
    pin('and its script picks a result with the arrow keys and Enter', array('roles' => array('option', 'option'), 'active' => true, 'stored' => array('type' => 'region', 'id' => '7')), $codPicked);
}
check('the shop tab loads the cash on delivery areas script, with no inline script', in_array('admin-cod-areas', Scripts::getInstance()->queue ?? array(), true) && !str_contains($run['drawn'], 'data-cod-chips]\')') && str_contains($run['drawn'], 'data-store="billing_cod_areas"'));

seed_pref($admin, 'site_mode', 'classifieds');
osc_reset_preferences();
$forgetShopPage();
drive('CAdminSettingsBilling', 'billing');
$classifiedsShop = array_keys(SettingsPageRegistry::getInstance()->fields(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SHOP));
pin('classifieds declares the Orders group only', array('billing_hold_days', 'billing_order_prefix'), $classifiedsShop);
$oneGroup = drive('CAdminSettingsBilling', 'billing', array('tab' => 'shop'));
pin('a tab of one section is named by the tab, not a heading', ['shop', 0], [__get('billing_tab'), preg_match('#<h2[^>]*>Orders</h2>#', $oneGroup['drawn'])]);
$run = drive('CAdminSettingsBilling', 'billing_shop_post', array('billing_hold_days' => '5'));
pin('and a save there leaves delivery and cash on delivery as stored', array(array('49500000', 'STRING'), array('1', 'BOOLEAN'), array('5', 'INTEGER')), array(pref($admin, 'billing_shipping_flat'), pref($admin, 'billing_cod_enabled'), pref($admin, 'billing_hold_days')));
$forgetShopPage();

seed_pref($admin, 'site_mode', 'shop');
osc_reset_preferences();
$run = drive('CAdminSettingsBilling', 'billing');
pin('a shop hides the credit tabs', array('switch', 'offline', 'receipts', 'shop', 'methods'), __get('billing_tabs'));
$run = drive('CAdminSettingsBilling', 'billing_pricing_post', array('billing_currency' => 'GBP') + $pricing);
pin('and their forms do not save, so what is stored is kept', array(array(), array('USD', 'STRING'), array('settings/billing.php')), array($run['flashes'], pref($admin, 'billing_currency'), $run['views']));
seed_pref($admin, 'site_mode', 'classifieds');
osc_reset_preferences();
drive('CAdminSettingsBilling', 'billing');
pin('classifieds shows them', array('switch', 'pricing', 'offline', 'upgrades', 'limits', 'receipts', 'shop', 'methods'), __get('billing_tabs'));

harness_section('billing wording');
$words = '';
foreach (array(\mindstellar\admin\form\BillingSettingsScreen::PAGE_PRICING, \mindstellar\admin\form\BillingSettingsScreen::PAGE_LIMITS) as $pageId) {
    foreach (SettingsPageRegistry::getInstance()->fields($pageId) as $field) {
        $words .= ' ' . ($field['label'] ?? '') . ' ' . ($field['help'] ?? '') . ' ' . ($field['row_label'] ?? '');
    }
}
check('the pricing and limits screens use no shop jargon', !preg_match('/entitlement|flood|\bslot|raised photo|photo cap/i', $words), $words);

harness_section('billing pricing: pay at post');

$payFields = SettingsPageRegistry::getInstance()->fields(\mindstellar\admin\form\BillingSettingsScreen::PAGE_PRICING);
$keys      = array_keys($payFields);
check(
    'the switch sits on Pricing under the slot fields',
    array_search('billing_pay_at_post', $keys, true) === array_search('billing_slot_quantity', $keys, true) + 1,
    implode(',', $keys)
);
pin('it follows slot sales', 'billing_slot_enabled', $payFields['billing_pay_at_post']['depends'] ?? null);
$forgetShopPage();
drive('CAdminSettingsBilling', 'billing');
check(
    'the hold-days help names listings',
    stripos((string) (SettingsPageRegistry::getInstance()->fields(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SHOP)['billing_hold_days']['help'] ?? ''), 'listing') !== false
);
seed_pref($admin, 'site_mode', 'shop');
osc_reset_preferences();
$forgetShopPage();
drive('CAdminSettingsBilling', 'billing');
$shopPage = SettingsPageRegistry::getInstance()->get(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SHOP);
check(
    'in a shop the hold-days help talks about orders and stock, not listings',
    stripos((string) (SettingsPageRegistry::getInstance()->fields(\mindstellar\admin\form\BillingSettingsScreen::PAGE_SHOP)['billing_hold_days']['help'] ?? ''), 'listing') === false
);
check('the Delivery text says zones set the charge when the Shipping plugin is on', str_contains(json_encode($shopPage), 'its zones set the charge instead'));
seed_pref($admin, 'site_mode', 'classifieds');
osc_reset_preferences();
$forgetShopPage();

seed_pref($admin, 'billing_enabled', '1', 'BOOLEAN');
seed_pref($admin, 'billing_slot_enabled', '1', 'BOOLEAN');
osc_reset_preferences();
$run = drive('CAdminSettingsBilling', 'billing_pricing_post', array('billing_pay_at_post' => '1') + $pricing);
pin('ticked stores one', array('1', 'BOOLEAN'), pref($admin, 'billing_pay_at_post'));
pin('and the helper is on', true, osc_billing_pay_at_post());
$run = drive('CAdminSettingsBilling', 'billing_pricing_post', $pricing);
pin('unticked stores a zero, not a missing row', array('0', 'BOOLEAN'), pref($admin, 'billing_pay_at_post'));
pin('and the helper is off', false, osc_billing_pay_at_post());

harness_section('permalinks, and the two effects that follow a save');

// The structure as the screen posts it, with the shapes the hand-written controller
// normalised: a doubled slash, a trailing one, and the older spelling of the category
// keyword. Every value here is valid, so the refusals below differ from it in one field.
$permalinks = array(
    'rewrite_enabled'                   => '1',
    'rewrite_item_url'                  => '{CATEGORIES}//{ITEM_TITLE}_i{ITEM_ID}/',
    'rewrite_page_url'                  => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'                   => '{CATEGORY_SLUG}',
    'seo_url_search_prefix'             => 'shop/',
    'rewrite_search_url'                => 'search',
    'rewrite_search_country'            => 'country/',
    'rewrite_search_region'             => 'region',
    'rewrite_search_city'               => 'city',
    'rewrite_search_city_area'          => 'cityarea',
    'rewrite_search_category'           => 'category',
    'rewrite_search_user'               => 'user',
    'rewrite_search_pattern'            => 'pattern',
    'rewrite_contact'                   => 'contact',
    'rewrite_feed'                      => 'feed',
    'rewrite_language'                  => 'language',
    'rewrite_item_mark'                 => 'item/mark',
    'rewrite_item_send_friend'          => 'item/send-friend',
    'rewrite_item_contact'              => 'item/contact',
    'rewrite_item_new'                  => 'item/new',
    'rewrite_item_activate'             => 'item/activate',
    'rewrite_item_edit'                 => 'item//edit/',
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
    'rewrite_user_recover'              => 'user/recover',
    'rewrite_user_forgot'               => 'user/forgot',
    'rewrite_user_change_password'      => 'password/change',
    'rewrite_user_change_email'         => 'email/change',
    'rewrite_user_change_email_confirm' => 'email/confirm',
    'rewrite_user_change_username'      => 'username/change',
);

$htaccess = osc_base_path() . '.htaccess';
@unlink($htaccess);
seed_pref($admin, 'rewriteEnabled', '0', 'BOOLEAN');
seed_pref($admin, 'mod_rewrite_loaded', '0', 'BOOLEAN');
foreach ($permalinks as $name => $ignored) {
    if ($name !== 'rewrite_enabled') {
        seed_pref($admin, $name, 'seeded');
    }
}
seed_pref($admin, 'rewrite_item_url', '{CATEGORIES}/{ITEM_TITLE}_i{ITEM_ID}');
osc_reset_preferences();

$run = drive('CAdminSettingsPermalinks', 'permalinks_post', $permalinks);
pin('the switch lands under the key every reader asks for', array('1', 'BOOLEAN'), pref($admin, 'rewriteEnabled'));
pin('a doubled slash is collapsed and the trailing one dropped', array('item/edit', 'STRING'), pref($admin, 'rewrite_item_edit'));
pin('and in the listing structure too', array('{CATEGORIES}/{ITEM_TITLE}_i{ITEM_ID}', 'STRING'), pref($admin, 'rewrite_item_url'));
pin('the retired category keyword is still accepted', array('{CATEGORY_NAME}', 'STRING'), pref($admin, 'rewrite_cat_url'));
pin('the search prefix loses its trailing slash', array('shop', 'STRING'), pref($admin, 'seo_url_search_prefix'));
// Characterization, not a preference: the seven search keywords never took the slash pass
// on the hand-written screen, and a route built from them would move if they started to.
pin('a search keyword is stored exactly as typed', array('country/', 'STRING'), pref($admin, 'rewrite_search_country'));
check('the server rules are on disk', file_exists($htaccess));
pin(
    'and they are byte for byte the ones the screen tells the administrator to paste',
    osc_server_rewrite_rules(),
    (string)file_get_contents($htaccess)
);
pin('the rule cache is rebuilt exactly once', array('rewrite:rebuild'), $run['effects']);
pin(
    'and off mod_php the save says so rather than claiming mod_rewrite is loaded',
    array('warning:Permalinks structure updated. However, we can\'t check if Apache module <b>mod_rewrite</b> is loaded. If you experience some problems with the URLs, you should deactivate <em>Friendly URLs</em>'),
    flashed($run)
);
pin('a saved form redirects rather than redrawing', 1, count($run['redirects']));

// The file is now ours and unchanged, which is the case the byte comparison decides.
$run = drive('CAdminSettingsPermalinks', 'permalinks_post', $permalinks);
pin(
    'saving again over our own file reports success rather than a permanent warning',
    array('ok:Permalinks structure updated'),
    flashed($run)
);

$run = drive('CAdminSettingsPermalinks', 'permalinks_post', array(
    'rewrite_item_url' => '{ITEM_TITLE}',
) + $permalinks);
pin(
    'a listing structure with no {ITEM_ID} is refused',
    array('warning:The listing permalink structure must include {ITEM_ID}.'),
    flashed($run)
);
pin('nothing is rebuilt for a save that did not happen', array(), $run['effects']);
pin('the stored structure is untouched', array('{CATEGORIES}/{ITEM_TITLE}_i{ITEM_ID}', 'STRING'), pref($admin, 'rewrite_item_url'));
pin('and the form comes back to be corrected', array('settings/permalinks.php'), $run['views']);
check('with the rejected listing structure still in it', strpos($run['drawn'], 'value="{ITEM_TITLE}"') !== false);

$run = drive('CAdminSettingsPermalinks', 'permalinks_post', array(
    'rewrite_user_login' => '',
    'rewrite_feed'       => '-',
) + $permalinks);
pin(
    'every empty and every letterless fragment is reported at once, not the first one only',
    array(
        'warning:Feed is not in the expected format',
        'warning:User sign-in cannot be left empty',
    ),
    flashed($run)
);

// The label is what the refusal is worded from, so a label punctuated for the row column
// reads back as "Page URL: cannot be left empty".
$run = drive('CAdminSettingsPermalinks', 'permalinks_post', array('rewrite_page_url' => '') + $permalinks);
pin('a refusal names the field without the row column\'s punctuation', array('warning:Page URL cannot be left empty'), flashed($run));
pin('and neither refusal touches the rules on disk', osc_server_rewrite_rules(), (string)file_get_contents($htaccess));

// A refused save redraws the form from the submission, and the two blocks the declaration
// draws by hand have to be drawn from it as well. An administrator switching friendly URLs
// on for the first time and mistyping one structure is sent back to the one screen whose
// job is to hand them the rules to paste.
seed_pref($admin, 'rewriteEnabled', '0', 'BOOLEAN');
osc_reset_preferences();
$run = drive('CAdminSettingsPermalinks', 'permalinks_post', array(
    'rewrite_item_url' => '{ITEM_TITLE}',
) + $permalinks);
check('a refused first switch-on still shows the switch ticked', strpos($run['drawn'], 'name="rewrite_enabled" id="rewrite_enabled" value="1" checked') !== false);
check('the disclosure it opens is not sent back hidden', strpos($run['drawn'], 'id="custom_rules" data-osc-depends="rewrite_enabled" hidden') === false);
check('and the rules block is on the page to be copied', strpos($run['drawn'], 'class="server-config"') !== false);

// Switching friendly URLs off posts the structure boxes as well -- they are on the page,
// merely hidden -- and none of it may be stored, exactly as the hand-written screen's
// single if arranged.
$run = drive('CAdminSettingsPermalinks', 'permalinks_post', array(
    'rewrite_feed' => 'a-different-feed',
) + array_diff_key($permalinks, array('rewrite_enabled' => true)));
pin('the switch goes off', array('0', 'BOOLEAN'), pref($admin, 'rewriteEnabled'));
pin('and so does the module flag beside it', array('0', 'BOOLEAN'), pref($admin, 'mod_rewrite_loaded'));
pin('a structure typed while the switch was off is discarded', array('feed', 'STRING'), pref($admin, 'rewrite_feed'));
check('our own rules file is taken back off disk', !file_exists($htaccess));
pin('the rule cache is not rebuilt for a structure that was not stored', array(), $run['effects']);
pin('and the screen says so', array('ok:Friendly URLs turned off'), flashed($run));

// A file somebody else wrote is not ours to delete: it may be carrying rules that have
// nothing to do with this, and the byte comparison is the only thing that can tell.
file_put_contents($htaccess, "# hand written\n");
$run = drive('CAdminSettingsPermalinks', 'permalinks_post', array_diff_key($permalinks, array('rewrite_enabled' => true)));
check('a .htaccess written by hand is left where it is', file_exists($htaccess));
pin(
    'and the screen says why',
    array('warning:Friendly URLs are off. The .htaccess file was changed outside ShopClass, so it was not deleted.'),
    flashed($run)
);
@unlink($htaccess);

// nginx reads no .htaccess at all, so there is nothing to write and no mod_rewrite to test.
$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.27.0';
$run = drive('CAdminSettingsPermalinks', 'permalinks_post', $permalinks);
check('on nginx no file is written', !file_exists($htaccess));
pin(
    'and the save points at the server block instead of a file nobody reads',
    array('ok:Permalinks structure updated nginx does not read .htaccess files. Check that the server rules below are in your nginx configuration, then reload nginx.'),
    flashed($run)
);
pin('the structure is still stored', array('1', 'BOOLEAN'), pref($admin, 'rewriteEnabled'));
$run = drive('CAdminSettingsPermalinks', 'permalinks');
check(
    'and the screen shows the nginx location block, not an .htaccess body',
    strpos($run['drawn'], 'try_files') !== false && strpos($run['drawn'], 'mod_rewrite') === false
);
unset($_SERVER['SERVER_SOFTWARE']);

harness_section('sitemap, and the robots.txt it writes');

// Nothing saved yet: the count is the default and categories and pages are included, because
// the sitemap itself treats an unset preference that way.
$run = drive('CAdminSettingsSitemap', 'sitemap');
pin('the screen is drawn', array('settings/sitemap.php'), $run['views']);
check('an unsaved count shows the default', strpos($run['drawn'], 'name="sitemap_number" class="input-text field-num" value="5000"') !== false);
check('categories show included before they are ever saved', strpos($run['drawn'], 'name="sitemap_categories" id="sitemap_categories" value="1" checked') !== false);
check('and so do pages', strpos($run['drawn'], 'name="sitemap_pages" id="sitemap_pages" value="1" checked') !== false);
check('while a location toggle starts off', strpos($run['drawn'], 'name="sitemap_cities" id="sitemap_cities" value="1" />') !== false);
check('the robots.txt box starts from the default body', strpos($run['drawn'], "Disallow: /oc-admin/\nSitemap: http://localhost/sitemapindex.xml\n</textarea>") !== false);

$sitemap = array(
    'sitemap_number'     => '1234',
    'sitemap_categories' => '1',
    'sitemap_cities'     => '1',
);
$run = drive('CAdminSettingsSitemap', 'sitemap_settings_post', $sitemap);
pin('the save is CSRF-checked', array('sitemap_settings_post'), $run['csrf']);
pin('the count lands as a number', array('1234', 'INTEGER'), pref($admin, 'sitemap_number'));
pin('a ticked toggle is a boolean', array('1', 'BOOLEAN'), pref($admin, 'sitemap_cities'));
pin('an unticked default-on toggle stores the zero that switches it off', array('0', 'BOOLEAN'), pref($admin, 'sitemap_pages'));
pin('and an unticked location toggle a zero too', array('0', 'BOOLEAN'), pref($admin, 'sitemap_cat_city'));
pin('the cached sitemap is cleared exactly once', array('sitemap:clear'), $run['effects']);
pin('the save reports itself once', array('ok:Sitemap settings have been updated'), flashed($run));
pin('and goes back to the screen', array('http://localhost/oc-admin/index.php?page=settings&action=sitemap'), $run['redirects']);
$run = drive('CAdminSettingsSitemap', 'sitemap');
check('pages opted out stay opted out on the next draw', strpos($run['drawn'], 'name="sitemap_pages" id="sitemap_pages" value="1" />') !== false);

// Corrected rather than refused, exactly as getParamInt() and the clamp did.
foreach (array(
    array('', '5000', 'a blank count is the default'),
    array('0', '5000', 'so is a zero'),
    array('-7', '5000', 'and a negative one'),
    array('abc', '5000', 'and one with no number in it'),
    array('2.5', '2', 'a decimal is stored whole'),
    array('999999', (string)Sitemap::MAX_SITEMAP_URLS, 'and a count past one file\'s limit is held to it'),
) as $case) {
    $run = drive('CAdminSettingsSitemap', 'sitemap_settings_post', array('sitemap_number' => $case[0]) + $sitemap);
    pin($case[2], array($case[1], 'INTEGER'), pref($admin, 'sitemap_number'));
}
pin('none of them is a refusal', array('ok:Sitemap settings have been updated'), flashed($run));

// A zero written before the clamp existed reads as the default rather than as a zero box.
seed_pref($admin, 'sitemap_number', '0', 'INTEGER');
osc_reset_preferences();
$run = drive('CAdminSettingsSitemap', 'sitemap');
check('a stored zero draws the default', strpos($run['drawn'], 'name="sitemap_number" class="input-text field-num" value="5000"') !== false);

$robots = osc_base_path() . 'robots.txt';
@unlink($robots);
$typed = "User-agent: *\r\nDisallow: /x?a=1&b=2\r\n# keep <this>\r\n";
$run   = drive('CAdminSettingsSitemap', 'sitemap_robots_post', array('sitemap_robots' => $typed));
pin('the robots save is CSRF-checked', array('sitemap_robots_post'), $run['csrf']);
// Raw: the XSS filter would turn the & into &amp; and delete the <angle-bracketed> word, and the
// trim every declared box gets would drop the final newline.
pin(
    'robots.txt is written as typed, with its line endings made the file\'s own',
    "User-agent: *\nDisallow: /x?a=1&b=2\n# keep <this>\n",
    (string)file_get_contents($robots)
);
pin('and the write says so', array('ok:robots.txt has been updated'), flashed($run));
pin('a written file goes back to the screen', 1, count($run['redirects']));
check('the box is stored in no preference row', pref($admin, 'sitemap_robots') === null);
pin('and clears nothing: the sitemap did not change', array(), $run['effects']);

$run = drive('CAdminSettingsSitemap', 'sitemap');
check('the next draw shows the file, escaped', strpos($run['drawn'], "Disallow: /x?a=1&amp;b=2\n# keep &lt;this&gt;\n</textarea>") !== false);

chmod($robots, 0444);
$run = drive('CAdminSettingsSitemap', 'sitemap_robots_post', array('sitemap_robots' => "User-agent: refused\n"));
chmod($robots, 0644);
pin(
    'an unwritable robots.txt is refused',
    array('warning:robots.txt is not writable. Fix the file or folder permissions and try again'),
    flashed($run)
);
pin('with no redirect', array(), $run['redirects']);
pin('and the screen is redrawn', array('settings/sitemap.php'), $run['views']);
check('with what was typed still in the box', strpos($run['drawn'], "User-agent: refused\n</textarea>") !== false);
check('and its save button disabled', strpos($run['drawn'], 'disabled="disabled"') !== false);
pin('the file that is there is untouched', "User-agent: *\nDisallow: /x?a=1&b=2\n# keep <this>\n", (string)file_get_contents($robots));

// A write that fails after the check passed: robots.txt is a folder, which is writable and
// cannot be written as a file.
unlink($robots);
mkdir($robots);
set_error_handler(static fn () => true, E_WARNING);
$run = drive('CAdminSettingsSitemap', 'sitemap_robots_post', array('sitemap_robots' => "User-agent: failed\n"));
restore_error_handler();
rmdir($robots);
pin('a write that fails is reported', array('error:robots.txt could not be saved'), flashed($run));
pin('and is not treated as saved', array(), $run['redirects']);
check('the box comes back with what was typed', strpos($run['drawn'], "User-agent: failed\n</textarea>") !== false);

harness_section('media, and the watermark it uploads');

foreach (array(
    array('dimThumbnail', '240x200'),
    array('dimPreview', '480x340'),
    array('dimNormal', '640x480'),
    array('maxSizeKb', '2048', 'INTEGER'),
    array('keep_original_image', '1', 'BOOLEAN'),
    array('watermark_text', ''),
    array('watermark_text_color', ''),
    array('watermark_place', 'centre'),
    array('watermark_image', '/an/earlier/watermark.png'),
) as $seed) {
    seed_pref($admin, $seed[0], $seed[1], $seed[2] ?? 'STRING');
}
osc_reset_preferences();

$limitKb = MediaSettingsScreen::uploadLimitKb();
$run     = drive('CAdminSettingsMedia', 'media');
pin('the media screen is drawn', array('settings/media.php'), $run['views']);
check('with an image set, Image is the type shown', strpos($run['drawn'], 'id="watermark_image" name="watermark_type" value="image" checked') !== false);
check('its block is drawn open', strpos($run['drawn'], 'id="watermark_image_box" data-osc-depends="watermark_type" data-osc-depends-value="[&quot;image&quot;]">') !== false);
check('and the text block hidden', strpos($run['drawn'], 'id="watermark_text_box" class="table-backoffice-form" data-osc-depends="watermark_type" data-osc-depends-value="[&quot;text&quot;]" hidden>') !== false);
check('the outline colour shows its default before any is saved', strpos($run['drawn'], 'name="background_color"') !== false && strpos($run['drawn'], 'value="#000000"') !== false);

$media = array(
    'dimThumbnail'         => '240X200',
    'dimPreview'           => '480x340',
    'dimNormal'            => ' 640x480 ',
    'keep_original_image'  => '1',
    'image_format'         => 'jpeg',
    'jpeg_quality'         => '70',
    'maxSizeKb'            => '1024',
    'use_imagick'          => '1',
    'watermark_type'       => 'text',
    'watermark_text'       => 'Hello <b>there</b>',
    'watermark_text_color' => '#ff0000',
    'background_color'     => '#00ff00',
    'watermark_opacity'    => '150',
    'watermark_text_place' => 'br',
    'watermark_image_place' => 'tl',
);
$run = drive('CAdminSettingsMedia', 'media_post', $media);
pin('the media save is CSRF-checked', array('media_post'), $run['csrf']);
pin('and reports one success', array('ok:Media config has been updated'), flashed($run));
pin('and goes back to the screen', array('http://localhost/oc-admin/index.php?page=settings&action=media'), $run['redirects']);
pin('an image size is lower-cased', array('240x200', 'STRING'), pref($admin, 'dimThumbnail'));
pin('and trimmed', array('640x480', 'STRING'), pref($admin, 'dimNormal'));
pin('a ticked switch is a boolean', array('1', 'BOOLEAN'), pref($admin, 'keep_original_image'));
pin('an unticked one stores a zero', array('0', 'BOOLEAN'), pref($admin, 'browser_resize'));
pin('the photo format is stored', array('jpeg', 'STRING'), pref($admin, 'image_format'));
pin(
    'ImageMagick is on only where the library is loaded',
    array(extension_loaded('imagick') ? '1' : '0', 'STRING'),
    pref($admin, 'use_imagick')
);
pin('the JPEG quality lands as a number', array('70', 'INTEGER'), pref($admin, 'jpeg_quality'));
pin('the maximum size too', array('1024', 'INTEGER'), pref($admin, 'maxSizeKb'));
pin('a text watermark writes its text, stripped of tags', array('Hello there', 'STRING'), pref($admin, 'watermark_text'));
pin('and its colour', array('#ff0000', 'STRING'), pref($admin, 'watermark_text_color'));
pin('the text position, not the image one', array('br', 'STRING'), pref($admin, 'watermark_place'));
pin('and clears the image', array('', 'STRING'), pref($admin, 'watermark_image'));
pin(
    'the text options land as one JSON object',
    array('{"background_color":"#00ff00"}', 'STRING'),
    pref($admin, 'watermark_text_options')
);
pin('the opacity is held to 100%', '100', pref($admin, 'watermark_opacity')[0]);
drive('CAdminSettingsMedia', 'media_post', array('watermark_opacity' => '') + $media);
pin('an empty opacity saves as solid, not the lowest', '100', pref($admin, 'watermark_opacity')[0]);
foreach (array('watermark_type', 'background_color', 'watermark_text_place', 'watermark_image_place') as $control) {
    check('"' . $control . '" is stored in no preference row of its own', pref($admin, $control) === null);
}

$run = drive('CAdminSettingsMedia', 'media_post', array('watermark_type' => 'none') + $media);
pin('no watermark clears the text', array('', 'STRING'), pref($admin, 'watermark_text'));
pin('its colour', array('', 'STRING'), pref($admin, 'watermark_text_color'));
pin('and the image', array('', 'STRING'), pref($admin, 'watermark_image'));
pin('and writes no position', array('br', 'STRING'), pref($admin, 'watermark_place'));
pin('nor the text options', '{"background_color":"#00ff00"}', pref($admin, 'watermark_text_options')[0]);

/** A file as PHP hands a POST upload to the request: marked as received, then described. */
function upload(string $bytes, int $error = UPLOAD_ERR_OK, bool $received = true): array
{
    $tmp = (string)tempnam(sys_get_temp_dir(), 'oscupload_');
    file_put_contents($tmp, $bytes);
    register_shutdown_function(static fn () => @unlink($tmp));
    if ($received) {
        $GLOBALS['uploaded'][$tmp] = true;
    }

    return array('watermark_image' => array(
        'name'     => 'watermark.png',
        'type'     => 'image/png',
        'tmp_name' => $error === UPLOAD_ERR_OK ? $tmp : '',
        'error'    => $error,
        'size'     => $error === UPLOAD_ERR_OK ? strlen($bytes) : 0,
    ));
}

$png       = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$watermark = osc_uploads_path() . '/watermark.png';
$image     = array('watermark_type' => 'image') + $media;
@unlink($watermark);

$run = drive('CAdminSettingsMedia', 'media_post', $image, upload($png));
pin('a PNG is taken', array('ok:Media config has been updated'), flashed($run));
pin('and put where the watermark has always lived', $png, (string)@file_get_contents($watermark));
pin('which is what the preference names', array($watermark, 'STRING'), pref($admin, 'watermark_image'));
pin('the image position is written', array('tl', 'STRING'), pref($admin, 'watermark_place'));
pin('and the text watermark is cleared', array('', 'STRING'), pref($admin, 'watermark_text'));

// A text left behind with no colour: the refusal below redraws the screen, and a stored text
// and colour together would have it render the preview through the image library.
seed_pref($admin, 'watermark_text', 'kept');
osc_reset_preferences();
$run = drive('CAdminSettingsMedia', 'media_post', array('watermark_image_place' => 'bl') + $image);
pin('no upload keeps the image that is there', array($watermark, 'STRING'), pref($admin, 'watermark_image'));
pin('while the rest of the image type is written', array('bl', 'STRING'), pref($admin, 'watermark_place'));
pin('and clears the text', array('', 'STRING'), pref($admin, 'watermark_text'));

seed_pref($admin, 'watermark_text', 'kept');
osc_reset_preferences();
$run = drive('CAdminSettingsMedia', 'media_post', array('dimPreview' => '999x999', 'watermark_image_place' => 'tr') + $image, upload('GIF89a not a png'));
pin('a file that is not a PNG is refused', array('warning:The watermark image has to be a .PNG file'), flashed($run));
pin('with no redirect', array(), $run['redirects']);
pin('and the screen is redrawn', array('settings/media.php'), $run['views']);
check('with what was typed still in it', strpos($run['drawn'], 'value="999x999"') !== false);
pin('nothing beside it is written', array('480x340', 'STRING'), pref($admin, 'dimPreview'));
pin('not the position', array('bl', 'STRING'), pref($admin, 'watermark_place'));
pin('not the text it would have cleared', array('kept', 'STRING'), pref($admin, 'watermark_text'));
pin('and the watermark on disk is untouched', $png, (string)@file_get_contents($watermark));

$run = drive('CAdminSettingsMedia', 'media_post', $image, upload('', UPLOAD_ERR_INI_SIZE));
pin('an upload PHP itself refused is refused too, not skipped', array('warning:There was a problem uploading the watermark image'), flashed($run));
pin('and writes nothing', array('kept', 'STRING'), pref($admin, 'watermark_text'));

// A real PNG that cannot be moved: validation passed, so what saved stays saved and the move
// is what is reported.
@unlink($watermark);
$run = drive('CAdminSettingsMedia', 'media_post', $image, upload($png, UPLOAD_ERR_OK, false));
pin('a PNG that cannot be moved into place says so, and only that', array('error:There was a problem uploading the watermark image'), flashed($run));
pin('the rest of the save stands', array('', 'STRING'), pref($admin, 'watermark_text'));
pin('the image that was there is still named', array($watermark, 'STRING'), pref($admin, 'watermark_image'));
pin('and the screen is gone back to', 1, count($run['redirects']));

// Validation checks the file only for a submitted image type, so a before_save listener that
// switches the type afterwards must not get an unchecked file moved into place.
file_put_contents($watermark, $png);
$toImage = static function ($values, $pageId) {
    if ($pageId === MediaSettingsScreen::PAGE_ID) {
        $values['watermark_type'] = 'image';
    }

    return $values;
};
osc_add_filter('admin_form_before_save', $toImage);
$run = drive('CAdminSettingsMedia', 'media_post', $media, upload('GIF89a not a png'));
osc_remove_filter('admin_form_before_save', $toImage);
pin('a type switched to image after validation still has its file checked', array('error:The watermark image has to be a .PNG file'), flashed($run));
pin('and the file is not moved', $png, (string)@file_get_contents($watermark));
pin('nor named', array($watermark, 'STRING'), pref($admin, 'watermark_image'));

$run = drive('CAdminSettingsMedia', 'media_post', array('watermark_type' => 'sepia') + $media);
pin('a watermark type the screen never offered is refused', array('warning:Watermark type is not one of the available options'), flashed($run));

// Refused, where the hand-written screen corrected a bare number to NxN and anything else to
// 100x100 behind a browser check that had already refused both.
foreach (array(
    array('200', 'warning:Thumbnail size is not in the expected format', 'a bare number is refused'),
    array('10x10px', 'warning:Thumbnail size is not in the expected format', 'and so is a size with anything after it'),
    array(' 0x200', 'warning:Thumbnail size is not in the expected format', 'and a size with a zero side'),
    array('', 'warning:Thumbnail size cannot be left empty', 'and a blank one'),
) as $case) {
    $run = drive('CAdminSettingsMedia', 'media_post', array('dimThumbnail' => $case[0], 'jpeg_quality' => '33') + $media);
    pin($case[2], array($case[1]), flashed($run));
}
pin('none of them writes anything', array('70', 'INTEGER'), pref($admin, 'jpeg_quality'));
check('and the box carries the shape the browser checks', strpos($run['drawn'], 'name="dimThumbnail" class="input-text field-num" value="" pattern="[1-9][0-9]*[xX][1-9][0-9]*" required') !== false);

// Corrected rather than refused, as getParamInt() and the clamp did.
foreach (array(
    array('0', '82', 'a zero JPEG quality is the default'),
    array('101', '82', 'so is one past 100'),
    array('abc', '82', 'and one with no number in it'),
    array('1', '1', 'the lowest quality is kept'),
    array('100', '100', 'and the highest'),
) as $case) {
    $run = drive('CAdminSettingsMedia', 'media_post', array('jpeg_quality' => $case[0]) + $media);
    pin($case[2], array($case[1], 'INTEGER'), pref($admin, 'jpeg_quality'));
}
pin('none of them is a refusal', array('ok:Media config has been updated'), flashed($run));

foreach (array(
    array('', 'warning:Maximum size cannot be left empty', 'a blank maximum size is refused'),
    array('0', 'warning:Maximum size must be 1 or more', 'and a zero'),
    array('12.5', 'warning:Maximum size must be a whole number', 'and a decimal'),
    array('lots', 'warning:Maximum size must be a number', 'and a word'),
) as $case) {
    $run = drive('CAdminSettingsMedia', 'media_post', array('maxSizeKb' => $case[0]) + $media);
    pin($case[2], array($case[1]), flashed($run));
}

$run = drive('CAdminSettingsMedia', 'media_post', array('maxSizeKb' => (string)($limitKb + 1), 'dimPreview' => '500x500') + $media);
pin('a maximum size past what PHP allows is lowered to it', array((string)$limitKb, 'INTEGER'), pref($admin, 'maxSizeKb'));
pin(
    'with a warning rather than a success',
    array('warning:You cannot set a maximum file size higher than the one allowed in the PHP configuration: <b>' . $limitKb . ' KB</b>'),
    flashed($run)
);
pin('while the rest still saves', array('500x500', 'STRING'), pref($admin, 'dimPreview'));
pin('and goes back to the screen', 1, count($run['redirects']));

// The limit arithmetic. The hand-written save read "1G" as 1 and multiplied: 1024 KB.
pin('a gigabyte is a million kilobytes, not 1024', 1048576, MediaSettingsScreen::sizeToKb('1G'));
pin('megabytes', 8192, MediaSettingsScreen::sizeToKb('8M'));
pin('a lower-case suffix', 8192, MediaSettingsScreen::sizeToKb('8m'));
pin('kilobytes as they are', 512, MediaSettingsScreen::sizeToKb('512K'));
pin('a bare number is bytes, as php.ini reads it', 1024, MediaSettingsScreen::sizeToKb('1048576'));
$memory = (string)ini_get('memory_limit');
ini_set('memory_limit', '-1');
check('an unlimited memory_limit is no limit, not a limit of -1', MediaSettingsScreen::uploadLimitKb() > 0);
pin(
    'so the smallest limit left is the one that applies',
    min(MediaSettingsScreen::sizeToKb((string)ini_get('upload_max_filesize')), MediaSettingsScreen::sizeToKb((string)ini_get('post_max_size')) ?: PHP_INT_MAX),
    MediaSettingsScreen::uploadLimitKb()
);
ini_set('memory_limit', $memory);

pin('the maximum size names PHP\'s limit', '<span class="callout-warning">Maximum size PHP configuration allows: 2048 KB</span>', MediaSettingsScreen::sizeHelp(2048));
pin('and says nothing when PHP sets none', '', MediaSettingsScreen::sizeHelp(PHP_INT_MAX));
$unlimited = shell_exec(escapeshellarg(PHP_BINARY) . ' -d upload_max_filesize=0 -d post_max_size=0 -d memory_limit=-1 -r '
    . escapeshellarg('require "' . ABS_PATH . 'oc-includes/vendor/autoload.php"; echo mindstellar\admin\form\MediaSettingsScreen::uploadLimitKb();'));
pin('which is what every limit set to unlimited answers', (string)PHP_INT_MAX, trim((string)$unlimited));

$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_resource');
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'");
seed_resource($admin, 'item', 1);
seed_resource($admin, 'item', 1);
$run = drive('CAdminSettingsMedia', 'images_post');
pin('regenerating is still the sibling action it was, CSRF and all', array('images_post'), $run['csrf']);
$queued = (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'")->fetch_row()[0];
pin('regenerating on a local site queues one job per photo', 2, $queued);
pin('and runs nothing inline, so it says how many it queued', array('info:2 photos will be rebuilt in the background. Photos uploaded without keeping the full size cannot get larger than they are now.'), flashed($run));
drive('CAdminSettingsMedia', 'images_post');
$queued = (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'")->fetch_row()[0];
pin('pressing it again queues no photo twice', 2, $queued);
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'");
$admin->query('UPDATE ' . DB_TABLE_PREFIX . 't_resource SET i_width = 640, i_height = 480');
$run = drive('CAdminSettingsMedia', 'media_post', array_merge($media, array('dimPreview' => '500x340')));
$queued = (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'")->fetch_row()[0];
pin('saving other sizes queues every photo to be rebuilt', 2, $queued);
$unsized = (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_resource WHERE i_width IS NULL')->fetch_row()[0];
pin('and forgets each recorded size until its rebuild, so srcset claims no file that is not there yet', 2, $unsized);
check('and says so', in_array('info:2 photos will be rebuilt in the background. Photos uploaded without keeping the full size cannot get larger than they are now.', flashed($run), true), implode(' | ', flashed($run)));
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'");
$admin->query('UPDATE ' . DB_TABLE_PREFIX . 't_resource SET i_width = 640, i_height = 480');
$run = drive('CAdminSettingsMedia', 'media_post', $media);
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'");
$admin->query('UPDATE ' . DB_TABLE_PREFIX . 't_resource SET i_width = 640, i_height = 480');
$run = drive('CAdminSettingsMedia', 'media_post', $media);
$queued = (int)$admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'")->fetch_row()[0];
pin('saving the same sizes queues nothing', 0, $queued);
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_resource');
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'");
$run = drive('CAdminSettingsMedia', 'images_post');
pin('with no photos it says there is nothing to rebuild', array('info:There are no photos to rebuild.'), flashed($run));

harness_section('media, the sizes the theme suggests');

// The screen reads the theme's suggestion when it is declared, once per request; start each draw afresh.
$fresh = static function (): void {
    $entries = new ReflectionProperty(\mindstellar\base\Registry::class, 'entries');
    $pages   = $entries->getValue(\mindstellar\settings\SettingsPageRegistry::getInstance());
    unset($pages[MediaSettingsScreen::PAGE_ID]);
    $entries->setValue(\mindstellar\settings\SettingsPageRegistry::getInstance(), $pages);
};

$themeSupports = \mindstellar\theme\ThemeSupports::getInstance();
$themeSupports->reset();
$themeSupports->add('image-sizes', array('thumbnail' => '240x200', 'preview' => '960x720', 'normal' => '1600x1200'));
osc_set_preference('dimThumbnail', '240x200');
osc_set_preference('dimPreview', '480x340');
osc_set_preference('dimNormal', '640x480');
osc_set_preference(\mindstellar\image\ImageSizes::NOTE, '1');
$fresh();
$run = drive('CAdminSettingsMedia', 'media');
check('a size the theme suggests differently says so', strpos($run['drawn'], 'Your theme suggests 960 × 720') !== false);
check('for each size that differs', strpos($run['drawn'], 'Your theme suggests 1600 × 1200') !== false);
check('and not for one that already matches', substr_count($run['drawn'], 'Your theme suggests') === 2);
check('the button to use them is shown', strpos($run['drawn'], 'value="image_sizes_post"') !== false);
check('with each size that changes, old to new', strpos($run['drawn'], 'Preview size: 480 × 340 to 960 × 720') !== false);

$photo = seed_resource($admin, 'item', 1, array('i_width' => 640, 'i_height' => 480));

$run = drive('CAdminSettingsMedia', 'image_sizes_post');
pin('using the suggested sizes is CSRF-checked', array('image_sizes_post'), $run['csrf']);
pin('it writes the preview size', array('960x720', 'STRING'), pref($admin, 'dimPreview'));
pin('and the normal size', array('1600x1200', 'STRING'), pref($admin, 'dimNormal'));
pin('it clears the theme-switch note', '', (string)osc_get_preference(\mindstellar\image\ImageSizes::NOTE));
pin(
    'and rebuilds the photos in the background',
    array('ok:Photo sizes updated.', 'info:1 photos will be rebuilt in the background. Photos uploaded without keeping the full size cannot get larger than they are now.'),
    flashed($run)
);
pin('which show one file until then', array(null, null), array_values($admin->query('SELECT i_width, i_height FROM ' . DB_TABLE_PREFIX . 't_resource WHERE pk_i_id = ' . $photo)->fetch_assoc()));
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_resource');
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = 'storage.regenerate'");
pin('and goes back to the screen', array('http://localhost/oc-admin/index.php?page=settings&action=media'), $run['redirects']);

$fresh();
$run = drive('CAdminSettingsMedia', 'media');
check('once the sizes match, no suggestion is shown', strpos($run['drawn'], 'Your theme suggests') === false);
check('and no button', strpos($run['drawn'], 'value="image_sizes_post"') === false);

osc_set_preference(\mindstellar\image\ImageSizes::NOTE, '1');
$fresh();
drive('CAdminSettingsMedia', 'media_post', $media);
pin('saving other sizes than the suggestion keeps the note', '1', (string)osc_get_preference(\mindstellar\image\ImageSizes::NOTE));
drive('CAdminSettingsMedia', 'media_post', array_merge($media, array('dimPreview' => '960x720', 'dimNormal' => '1600x1200')));
pin('saving the suggested sizes clears it', '', (string)osc_get_preference(\mindstellar\image\ImageSizes::NOTE));

$themeSupports->reset();
$fresh();
$run = drive('CAdminSettingsMedia', 'media');
check('a theme that suggests nothing shows nothing', strpos($run['drawn'], 'Your theme suggests') === false);
$fresh();

harness_section('storage, and the connection it keeps');

// Nothing saved yet: local disk, the custom provider and the default lifetime.
$run = drive('CAdminSettingsStorage', 'storage');
pin('the storage screen is drawn', array('settings/storage.php'), $run['views']);
check('an unsaved backend shows local disk', strpos($run['drawn'], '<option value="local" selected>') !== false);
check('an unsaved provider opens on custom', strpos($run['drawn'], '<option value="custom" selected>') !== false);
check('an unsaved lifetime shows 900', strpos($run['drawn'], 'name="storage_s3_signed_ttl" class="input-text field-num" value="900"') !== false);
check('and local copies are kept', strpos($run['drawn'], '<option value="all" selected>') !== false);

$storage = array(
    'storage_active'         => 's3',
    'storage_s3_provider'    => 'aws',
    'storage_s3_bucket'      => 'my-bucket',
    'storage_s3_region'      => 'eu-west-1',
    'storage_s3_endpoint'    => 'https://s3.eu-west-1.amazonaws.com',
    'storage_s3_access_key'  => 'AKIAEXAMPLE',
    'storage_s3_secret_key'  => 'first&secret<key> ',
    'storage_s3_path_style'  => '1',
    'storage_s3_public_url'  => 'https://cdn.example.test/media',
    'storage_s3_signed_urls' => '1',
    'storage_s3_signed_ttl'  => '3600',
    'storage_keep_local'     => 'none',
);
$payloads = array();
$spy      = static function (...$args) use (&$payloads) {
    $payloads[] = $args;

    return $args[0];
};
osc_add_filter('admin_form_before_save', $spy);
osc_add_hook('admin_form_after_save', $spy);
osc_add_hook('settings_page_saved', $spy);
$run = drive('CAdminSettingsStorage', 'storage_post', $storage);
osc_remove_filter('admin_form_before_save', $spy);
osc_remove_hook('admin_form_after_save', $spy);
osc_remove_hook('settings_page_saved', $spy);

pin('the storage save is CSRF-checked', array('storage_post'), $run['csrf']);
pin('and reports the success it always did', array('ok:Storage settings updated'), flashed($run));
pin('and goes back to the screen', array('http://localhost/oc-admin/index.php?page=settings&action=storage'), $run['redirects']);
pin('the backend is written', array('s3', 'STRING'), pref($admin, 'storage_active'));
pin('the provider', array('aws', 'STRING'), pref($admin, 'storage_s3_provider'));
pin('the bucket', array('my-bucket', 'STRING'), pref($admin, 'storage_s3_bucket'));
pin('a typed region', array('eu-west-1', 'STRING'), pref($admin, 'storage_s3_region'));
pin('the endpoint', array('https://s3.eu-west-1.amazonaws.com', 'STRING'), pref($admin, 'storage_s3_endpoint'));
pin('the access key', array('AKIAEXAMPLE', 'STRING'), pref($admin, 'storage_s3_access_key'));
pin('the secret, exactly as typed', array('first&secret<key> ', 'STRING'), pref($admin, 'storage_s3_secret_key'));
pin('a ticked path-style switch', array('1', 'BOOLEAN'), pref($admin, 'storage_s3_path_style'));
pin('the public URL', array('https://cdn.example.test/media', 'STRING'), pref($admin, 'storage_s3_public_url'));
pin('a ticked signed-URL switch', array('1', 'BOOLEAN'), pref($admin, 'storage_s3_signed_urls'));
pin('the lifetime, typed as it always was', array('3600', 'STRING'), pref($admin, 'storage_s3_signed_ttl'));
pin('and local copies', array('none', 'STRING'), pref($admin, 'storage_keep_local'));

// Each of the three is handed the submission; not one of them is handed the secret key.
pin('before_save, after_save and settings_page_saved each ran once', 3, count($payloads));
foreach ($payloads as $args) {
    $values = $args[0] === StorageSettingsScreen::PAGE_ID ? $args[1] : $args[0];
    check('a hook payload carries no secret key', is_array($values) && !array_key_exists('storage_s3_secret_key', $values));
    check('while it still carries the rest', is_array($values) && ($values['storage_s3_bucket'] ?? null) === 'my-bucket');
}
check('the typed secret appears nowhere in any payload', strpos(serialize($payloads), 'first&secret') === false);

// Keep-if-blank: a blank box leaves the stored key where it is.
$run = drive('CAdminSettingsStorage', 'storage_post', array('storage_s3_secret_key' => '', 'storage_s3_bucket' => 'renamed') + $storage);
pin('a blank secret leaves the stored one alone', array('first&secret<key> ', 'STRING'), pref($admin, 'storage_s3_secret_key'));
pin('while the rest saves', array('renamed', 'STRING'), pref($admin, 'storage_s3_bucket'));
$run = drive('CAdminSettingsStorage', 'storage_post', array_diff_key($storage, array('storage_s3_secret_key' => true)));
pin('so does a request with no secret in it', array('first&secret<key> ', 'STRING'), pref($admin, 'storage_s3_secret_key'));
$run = drive('CAdminSettingsStorage', 'storage_post', array('storage_s3_secret_key' => array('x')) + $storage);
pin('and one posting the box as a list', array('first&secret<key> ', 'STRING'), pref($admin, 'storage_s3_secret_key'));
$run = drive('CAdminSettingsStorage', 'storage_post', array('storage_s3_secret_key' => 'zq-second-key') + $storage);
pin('a new one replaces it', array('zq-second-key', 'STRING'), pref($admin, 'storage_s3_secret_key'));

$run = drive('CAdminSettingsStorage', 'storage');
check('the stored secret is never drawn back', strpos($run['drawn'], 'zq-second-key') === false);
check(
    'the box draws empty over the saved mark',
    strpos($run['drawn'], 'name="storage_s3_secret_key" class="input-text field-key" value="" spellcheck="false" placeholder="••••••••" autocomplete="new-password"') !== false,
    $run['drawn']
);
check('and says a blank box keeps it', strpos($run['drawn'], 'Leave blank to keep the currently saved secret key') !== false);
check('the form reopens on the stored provider', strpos($run['drawn'], '<option value="aws" selected>') !== false);
ob_start();
$redraw = StorageSettingsScreen::formVars(array('storage_s3_secret_key' => 'typed-then-refused') + $storage);
osc_admin_settings_form($redraw['id'], $redraw);
check('nor is a typed one on a refused redraw', strpos((string)ob_get_clean(), 'typed-then-refused') === false);

$pricing = \mindstellar\admin\form\BillingSettingsScreen::formVars()['pricing'];
ob_start();
osc_admin_settings_form($pricing['id'], $pricing);
check('a settings form prints its group heading', preg_match('~<h[23][^>]*>Pricing</h[23]>~', (string)ob_get_clean()) === 1);
ob_start();
osc_admin_settings_form($pricing['id'], array('titles' => false) + $pricing);
check('and leaves it out on a tab that names it', strpos((string)ob_get_clean(), '>Pricing</h2>') === false);

// Corrected rather than refused, exactly as the hand-written save did.
foreach (array(
    array('storage_active', 'local', 'local', 'local stays local'),
    array('storage_active', 'S3', 'local', 'a backend that is not exactly s3 is local'),
    array('storage_active', 'ftp', 'local', 'and so is one never offered'),
    array('storage_active', array('s3'), 'local', 'and one posted as a list'),
    array('storage_s3_provider', 'r2', 'r2', 'a known provider is kept'),
    array('storage_s3_provider', 'dropbox', 'custom', 'an unknown provider is custom'),
    array('storage_s3_provider', '', 'custom', 'and so is a blank one'),
    array('storage_s3_provider', array('aws'), 'custom', 'and one posted as a list'),
    array('storage_keep_local', 'all', 'all', 'keeping local copies is kept'),
    array('storage_keep_local', 'NONE', 'all', 'anything but exactly none keeps them'),
    array('storage_keep_local', 'some', 'all', 'including a value never offered'),
    array('storage_s3_endpoint', 'http://minio_s3:9000', 'http://minio_s3:9000', 'an http endpoint is kept, underscore host and all'),
    array('storage_s3_endpoint', 'HTTPS://S3.EXAMPLE.TEST', 'HTTPS://S3.EXAMPLE.TEST', 'the scheme is matched in any case'),
    array('storage_s3_endpoint', 'javascript:alert(1)', '', 'a javascript: endpoint is blank'),
    array('storage_s3_endpoint', 'data:text/html;base64,PHNjcmlwdD4=', '', 'and a data: one'),
    array('storage_s3_endpoint', 'ftp://files.example.test', '', 'and an ftp one'),
    array('storage_s3_endpoint', 's3.example.test', '', 'and one with no scheme'),
    array('storage_s3_endpoint', 'https://s3 .example.test', 'https://s3.example.test', 'osc_sanitize_url runs first'),
    array('storage_s3_public_url', 'javascript:alert(document.cookie)', '', 'a javascript: public URL is blank'),
    array('storage_s3_public_url', 'data:image/svg+xml,<svg onload=alert(1)>', '', 'and a data: one'),
    array('storage_s3_public_url', ' javascript://https://cdn.example.test', '', 'and a javascript: one hiding an https inside'),
    array('storage_s3_public_url', 'https://cdn.example.test/"><script>alert(1)</script>', 'https://cdn.example.test/"&gt;', 'and markup is stripped before it is stored'),
    array('storage_s3_public_url', '', '', 'a blank public URL stays blank'),
    array('storage_s3_signed_ttl', '3600', '3600', 'a lifetime in range is kept'),
    array('storage_s3_signed_ttl', '1', '60', 'one below 60 is raised to it'),
    array('storage_s3_signed_ttl', '60', '60', '60 is kept'),
    array('storage_s3_signed_ttl', '604800', '604800', 'and so is a week'),
    array('storage_s3_signed_ttl', '999999', '604800', 'past a week is held to a week'),
    array('storage_s3_signed_ttl', '0', '900', 'a zero is 900'),
    array('storage_s3_signed_ttl', '-5', '900', 'and so is a negative one'),
    array('storage_s3_signed_ttl', '', '900', 'and a blank one'),
    array('storage_s3_signed_ttl', 'soon', '900', 'and one with no number in it'),
    array('storage_s3_signed_ttl', array('3600'), '900', 'and one posted as a list'),
    array('storage_s3_backup_bucket', 'shop-backups', 'shop-backups', 'a backups bucket name is kept'),
    array('storage_s3_backup_bucket', ' Shop-Backups ', 'shop-backups', 'trimmed and lowercased'),
    array('storage_s3_backup_bucket', 'shop/backups', '', 'one with a slash is blank'),
    array('storage_s3_backup_bucket', 'ab', '', 'and one too short'),
    array('storage_s3_backup_bucket', '', '', 'a blank one stays blank, meaning the bucket above'),
    array('storage_s3_backup_bucket', array('x'), '', 'and one posted as a list'),
    array('backup_keep', '7', '7', 'a number of backups kept is kept'),
    array('backup_keep', '0', '5', 'zero keeps 5'),
    array('backup_keep', '1000', '100', 'past 100 is held to 100'),
    array('backup_keep', 'many', '5', 'and one with no number in it keeps 5'),
) as $case) {
    $run = drive('CAdminSettingsStorage', 'storage_post', array($case[0] => $case[1]) + $storage);
    pin($case[3], $case[2], pref($admin, $case[0])[0] ?? null);
}
pin('none of them is a refusal', array('ok:Storage settings updated'), flashed($run));

// A checkbox is its presence.
$run = drive('CAdminSettingsStorage', 'storage_post', array_diff_key($storage, array('storage_s3_path_style' => true, 'storage_s3_signed_urls' => true)));
pin('an unticked path-style switch stores the zero that switches it off', array('0', 'BOOLEAN'), pref($admin, 'storage_s3_path_style'));
pin('and so does an unticked signed-URL switch', array('0', 'BOOLEAN'), pref($admin, 'storage_s3_signed_urls'));

// The region fallback runs at the write, against the provider as it was corrected and as any
// before_save listener left it.
foreach (array(
    array('r2', '', 'auto', 'a blank region under a provider that locks it is the preset region'),
    array('r2', '   ', 'auto', 'and so is one that is only spaces'),
    array('r2', 'weur', 'weur', 'a region typed under a locking provider is kept'),
    array('aws', '', '', 'a blank region under a provider that does not lock it stays blank'),
    array('R2', '', '', 'a provider that is not a known preset locks nothing'),
    array('r2', array('weur'), 'auto', 'a region posted as a list under a locking provider is the preset region'),
    array(array('r2'), '', '', 'nor does one posted as a list'),
) as $case) {
    $run = drive('CAdminSettingsStorage', 'storage_post', array('storage_s3_provider' => $case[0], 'storage_s3_region' => $case[1]) + $storage);
    pin($case[3], $case[2], pref($admin, 'storage_s3_region')[0] ?? null);
}
pin('the fallback follows the provider that was stored', array('custom', 'STRING'), pref($admin, 'storage_s3_provider'));

$toR2 = static function ($values, $pageId) {
    if ($pageId === StorageSettingsScreen::PAGE_ID) {
        $values['storage_s3_provider'] = 'r2';
    }

    return $values;
};
osc_add_filter('admin_form_before_save', $toR2);
$run = drive('CAdminSettingsStorage', 'storage_post', array('storage_s3_provider' => 'aws', 'storage_s3_region' => '') + $storage);
osc_remove_filter('admin_form_before_save', $toR2);
pin('a provider a before_save listener switches to r2 is stored', array('r2', 'STRING'), pref($admin, 'storage_s3_provider'));
pin('and a blank region under it is the preset region', array('auto', 'STRING'), pref($admin, 'storage_s3_region'));
check('the form reads nothing out of the request', strpos((string)file_get_contents(ABS_PATH . 'oc-includes/classes/admin/form/StorageSettingsScreen.php'), 'Params::') === false);

pin('the corrections, called directly: provider', array('r2', 'custom', 'custom'), array(StorageSettingsScreen::provider('r2'), StorageSettingsScreen::provider('nope'), StorageSettingsScreen::provider(null)));
pin('region', array('auto', '', 'x'), array(StorageSettingsScreen::region('', 'r2'), StorageSettingsScreen::region('', 'custom'), StorageSettingsScreen::region('x', 'r2')));
pin('lifetime', array(60, 604800, 900, 900), array(StorageSettingsScreen::ttl('59'), StorageSettingsScreen::ttl('604801'), StorageSettingsScreen::ttl('0'), StorageSettingsScreen::ttl(array())));
pin('url: http(s) kept, javascript: and data: blanked', array('https://a.example.test', '', ''), array(StorageSettingsScreen::httpUrlOrEmpty('https://a.example.test'), StorageSettingsScreen::httpUrlOrEmpty('javascript:alert(1)'), StorageSettingsScreen::httpUrlOrEmpty('data:text/plain,x')));

$run = drive('CAdminSettingsStorage', 'storage_migrate_post', array('op' => 'adopt_better_s3'));
pin('adoption is still its own CSRF-checked action', array('storage_migrate_post'), $run['csrf']);
pin('and with nothing to adopt, still says so', array('error:Better S3 is not configured; nothing to adopt.'), flashed($run));

/* ---------------------------------------------------------------------------------------
 * What the page around the form still reaches for. A declared field's id is derived from
 * its name -- field-<name> -- while the hand-written view it replaced wrote its own. Where
 * the page's script looks one up by hand and the id moved, getElementById answers null, the
 * script quietly does nothing, and the control it was driving submits whatever it held when
 * the page loaded: no error, no warning, and a green "settings have been updated" over the
 * old value.
 * ------------------------------------------------------------------------------------ */

harness_section('the ids and form names each page\'s own script reaches for');

$screenViews = array(
    'settings/index.php'      => array('CAdminSettingsMain', 'settings'),
    'settings/comments.php'   => array('CAdminSettingsComments', 'comments'),
    'settings/mailserver.php' => array('CAdminSettingsMailserver', 'mailserver'),
    'settings/searches.php'   => array('CAdminSettingsLatestSearches', 'latestsearches'),
    'settings/advanced.php'   => array('CAdminSettingsAdvanced', 'advanced'),
    'settings/spamNbots.php'  => array('CAdminSettingsSpamnBots', 'spamNbots'),
    'settings/billing.php'    => array('CAdminSettingsBilling', 'billing'),
    'settings/permalinks.php' => array('CAdminSettingsPermalinks', 'permalinks'),
    'settings/sitemap.php'    => array('CAdminSettingsSitemap', 'sitemap'),
    'settings/media.php'      => array('CAdminSettingsMedia', 'media'),
    'settings/storage.php'    => array('CAdminSettingsStorage', 'storage'),
);
// The short footer runs no admin_footer hook, so what the view hooked there is added by hand.
$drawn = array();
foreach ($screenViews as $view => $screen) {
    $before       = Plugins::callbacks('admin_footer');
    $drawn[$view] = drive($screen[0], $screen[1])['drawn'];
    foreach (array_filter(Plugins::callbacks('admin_footer'), static fn ($callback): bool => !in_array($callback, $before, true)) as $callback) {
        $drawn[$view] .= html_of($callback);
        osc_remove_hook('admin_footer', $callback);
    }
}

// The three the declarations have to spell out, because a page's script writes the answer
// into them and the save reads nothing else.
check(
    'the retention answer is written into the id searches.php names',
    strpos($drawn['settings/searches.php'], 'id="customPurge"') !== false
);
check(
    'the date format into the one index.php names',
    strpos($drawn['settings/index.php'], 'id="dateFormat"') !== false
);
check(
    'and the time format beside it',
    strpos($drawn['settings/index.php'], 'id="timeFormat"') !== false
);
// Permalinks used to drive its disclosure from a script of its own, reaching for these two
// ids by hand; the declaration replaced the listener with the shared conditional-field
// attribute. The ids stay because a forked admin theme's copy of the view may still be the
// hand-written one, and because field-rewrite_enabled is not the name anything looks up.
check(
    'the friendly-URLs switch keeps the id the screen has always given it',
    strpos($drawn['settings/permalinks.php'], 'id="rewrite_enabled"') !== false
);
check(
    'the structure disclosure keeps its own',
    strpos($drawn['settings/permalinks.php'], 'id="custom_rules"') !== false
);
check(
    'and it is hidden and shown by the shared attribute rather than a listener of its own',
    strpos($drawn['settings/permalinks.php'], 'id="custom_rules" data-osc-depends="rewrite_enabled"') !== false
);
// No script on the sitemap screen reaches for these today, but a forked theme's copy may, and
// the declared defaults would have moved every one of them to field-<name>.
foreach (array(
    'id="sitemap_number"',
    'id="submit_sitemap_settings"',
    'id="sitemap_robots"',
    'name="settings_form"',
    'name="sitemap_robots_form"',
) as $needle) {
    check('the sitemap screen still draws ' . $needle, strpos($drawn['settings/sitemap.php'], $needle) !== false);
}
foreach (array_keys(SitemapSettingsScreen::TOGGLES) as $toggle) {
    check('and the toggle id "' . $toggle . '"', strpos($drawn['settings/sitemap.php'], 'id="' . $toggle . '"') !== false);
}
check(
    'the settings form posts the action it always did',
    strpos($drawn['settings/sitemap.php'], 'name="settings_form"><input type="hidden" name="page" value="settings"/><input type="hidden" name="action" value="sitemap_settings_post"/>') !== false
);
check(
    'and so does the robots.txt one',
    strpos($drawn['settings/sitemap.php'], 'name="sitemap_robots_form"><input type="hidden" name="page" value="settings"/><input type="hidden" name="action" value="sitemap_robots_post"/>') !== false
);
// The keep-original recommendation still reaches for the three radios and the switch by id,
// and a forked theme's copy of the old script also drives the two blocks by theirs.
foreach (array(
    'id="watermark_none"',
    'id="watermark_text"',
    'id="watermark_image"',
    'id="keep_original_image"',
    'id="watermark_text_box"',
    'id="watermark_image_box"',
    'id="colorpickerField1"',
    'id="colorpickerField2"',
    'id="watermark_text_place"',
    'id="watermark_image_place"',
    'id="watermark_image_file"',
    'id="dialog-watermark-warning"',
) as $needle) {
    check('the media screen still draws ' . $needle, strpos($drawn['settings/media.php'], $needle) !== false);
}
check(
    'the media form keeps its name and action, and posts multipart so the watermark arrives',
    strpos($drawn['settings/media.php'], 'name="media_form" enctype="multipart/form-data"><input type="hidden" name="page" value="settings"/><input type="hidden" name="action" value="media_post"/>') !== false
);
check('the file control keeps the name the save reads', strpos($drawn['settings/media.php'], 'type="file" id="watermark_image_file" name="watermark_image"') !== false);
check('a declared form without the option posts as it always did', strpos($drawn['settings/sitemap.php'], 'enctype=') === false);
check(
    'and the blocks are hidden and shown by the shared attribute',
    strpos($drawn['settings/media.php'], 'id="watermark_text_box" class="table-backoffice-form" data-osc-depends="watermark_type"') !== false
    && strpos($drawn['settings/media.php'], 'id="watermark_image_box" data-osc-depends="watermark_type"') !== false
);

// The provider-preset script finds the provider by id, the three boxes it fills by name, and
// the public-URL hint it rewrites by id; the two switches keep the ids their labels point at.
foreach (array(
    'id="storage_provider" name="storage_s3_provider"',
    'name="storage_s3_endpoint"',
    'name="storage_s3_region"',
    'name="storage_s3_path_style"',
    'id="storage_public_url_hint"',
    'id="storage_s3_path_style"',
    'id="storage_s3_signed_urls"',
    'name="storage_s3_secret_key"',
) as $needle) {
    check('the storage screen still draws ' . $needle, strpos($drawn['settings/storage.php'], $needle) !== false);
}
check(
    'the storage form keeps its name and action',
    strpos($drawn['settings/storage.php'], 'name="storage_form"><input type="hidden" name="page" value="settings"/><input type="hidden" name="action" value="storage_post"/>') !== false
);
// In Chrome with the page's own script: a provider's preset fills the region and locks it.
$presets = chrome_page_reading((string) preg_replace('~<script\b[^>]*\bsrc=[^>]*></script>~', '', $drawn['settings/storage.php']), array(), <<<'JS'
document.addEventListener('DOMContentLoaded', function () {
    var provider = document.getElementById('storage_provider');
    var region = document.querySelector('[name="storage_s3_region"]');
    var pick = function (value) {
        provider.value = value;
        provider.dispatchEvent(new Event('change'));
        return [region.value, region.readOnly];
    };
    document.getElementById('osc-out').textContent = JSON.stringify([pick('r2'), pick('aws')[1]]);
});
JS);
if ($presets !== null) {
    pin('and the preset script is still on the page', array(array('auto', true), false), $presets);
}
check('the two URL boxes still ask the browser for an http(s) URL', substr_count($drawn['settings/storage.php'], 'inputmode="url" pattern="[Hh][Tt][Tt][Pp][Ss]?://.*"') === 2);
foreach (array('storage_test_post', 'storage_queue_run', 'storage_migrate_post') as $sibling) {
    check('the sibling action "' . $sibling . '" is still posted from the page', strpos($drawn['settings/storage.php'], 'value="' . $sibling . '"') !== false);
}

$missing = array();
foreach ($drawn as $view => $html) {
    preg_match_all('~<script\b[^>]*>(.*?)</script>~s', $html, $scripts);
    $src = implode("\n", $scripts[1]);
    preg_match_all("/getElementById\('([^']+)'\)/", $src, $ids);
    foreach (array_unique($ids[1]) as $id) {
        if (strpos($html, 'id="' . $id . '"') === false) {
            $missing[] = basename($view) . ': #' . $id;
        }
    }
    preg_match_all('/form\[name=([A-Za-z0-9_]+)\]/', $src, $names);
    foreach (array_unique($names[1]) as $name) {
        if (strpos($html, 'name="' . $name . '"') === false) {
            $missing[] = basename($view) . ': form ' . $name;
        }
    }
}
// The mail-server screen's test-email button and message box are declared as form
// actions now, so every id and form name a script names is drawn again.
pin(
    'every id and form name a script names is one the page draws',
    array(),
    $missing
);

harness_section('the view variables a replaced admin theme still reads');

// doView() resolves through osc_current_admin_theme_path(), so on an install with a forked
// admin theme it is that theme's copy of these views that runs, still reading the variables
// core exported before the forms were declared. View::_get() answers '' for a key nobody
// exported, and '' is falsy: the billing switch would draw unticked and the next save would
// turn billing off with a success message.
drive('CAdminSettingsMain', 'settings');
check('the general screen still exports its language list', is_array(__get('aLanguages')) && __get('aLanguages') !== array());
check('and its currency list', is_array(__get('aCurrencies')) && __get('aCurrencies') !== array());
drive('CAdminSettingsBilling', 'billing');
pin('the billing screen still exports whether billing is on', true, (bool)__get('billing_enabled'));
drive('CAdminSettingsSpamnBots', 'spamNbots');
pin('the spam screen still exports the Akismet key status', 3, (int)__get('akismet_status'));
seed_pref($admin, 'sitemap_number', '777', 'INTEGER');
seed_pref($admin, 'sitemap_categories', '1', 'BOOLEAN');
seed_pref($admin, 'sitemap_pages', '0', 'BOOLEAN');
seed_pref($admin, 'sitemap_cities', '1', 'BOOLEAN');
seed_pref($admin, 'custom_urls', '[{"url":"https://example.test/a","freq":"daily","lastmod":"2026-01-02"}]');
osc_reset_preferences();
file_put_contents(osc_base_path() . 'robots.txt', "User-agent: *\n");
drive('CAdminSettingsSitemap', 'sitemap');
pin(
    'the sitemap screen still exports its preferences, typed as they were',
    array(
        'sitemap_number'      => 777,
        'sitemap_categories'  => true,
        'sitemap_pages'       => false,
        'sitemap_cities'      => true,
        'sitemap_regions'     => false,
        'sitemap_countries'   => false,
        'sitemap_cat_regions' => false,
        'sitemap_cat_city'    => false,
    ),
    __get('prefs')
);
pin('the robots.txt body', "User-agent: *\n", __get('robots_content'));
pin('whether it can be written', true, __get('robots_writable'));
pin('whether it exists', true, __get('robots_exists'));
pin('the sitemap index address', 'http://localhost/sitemapindex.xml', __get('sitemap_index_url'));
pin(
    'and the custom URL list',
    array(array('url' => 'https://example.test/a', 'freq' => 'daily', 'lastmod' => '2026-01-02')),
    __get('custom_urls')
);
unlink(osc_base_path() . 'robots.txt');
drive('CAdminSettingsMedia', 'media');
pin('the media screen still exports the PHP upload limit, in kilobytes', MediaSettingsScreen::uploadLimitKb(), __get('max_size_upload'));
foreach (array(
    array('storage_active', 's3'),
    array('storage_s3_provider', 'r2'),
    array('storage_s3_endpoint', 'https://acct.r2.cloudflarestorage.com'),
    array('storage_s3_region', 'auto'),
    array('storage_s3_bucket', 'shots'),
    array('storage_s3_access_key', 'AK'),
    array('storage_s3_secret_key', 'never-exported'),
    array('storage_s3_path_style', '1'),
    array('storage_s3_public_url', 'https://pub.example.test'),
    array('storage_s3_signed_urls', '0'),
    array('storage_s3_signed_ttl', '0'),
    array('storage_keep_local', ''),
) as $seed) {
    seed_pref($admin, $seed[0], $seed[1]);
}
osc_reset_preferences();
drive('CAdminSettingsStorage', 'storage');
pin(
    'the storage screen still exports its preferences, typed as they were',
    array(
        'storage_active'         => 's3',
        'storage_s3_provider'    => 'r2',
        'storage_s3_endpoint'    => 'https://acct.r2.cloudflarestorage.com',
        'storage_s3_region'      => 'auto',
        'storage_s3_bucket'      => 'shots',
        'storage_s3_access_key'  => 'AK',
        'storage_s3_path_style'  => true,
        'storage_s3_public_url'  => 'https://pub.example.test',
        'storage_s3_signed_urls' => false,
        'storage_s3_signed_ttl'  => 900,
        'storage_keep_local'     => 'all',
    ),
    __get('prefs')
);
pin('the provider presets', mindstellar\storage\ProviderPresets::PRESETS, __get('provider_presets'));
pin('the queue counts', array('pending', 'error', 'dead_letters'), array_keys((array)__get('queue_stats')));
pin('whether Better S3 is active', false, __get('better_s3_active'));
pin('and whether it is configured', false, __get('better_s3_configured'));
drive('CAdminSettingsKeywordBlock', 'keyword_block');
$moderation = __get('moderation_prefs');
check('and the keyword screen still exports its moderation switches', is_array($moderation));
foreach (array(
    'keyword_spam_enabled',
    'keyword_spam_hard_block',
    'report_autoblock',
    'report_threshold',
    'enabled_recaptcha_reports',
) as $switch) {
    check('with "' . $switch . '" among them', array_key_exists($switch, (array) $moderation));
}

/* ---------------------------------------------------------------------------------------
 * Source scans. The cheap extra, never the proof: each says which kind it is.
 * ------------------------------------------------------------------------------------ */

harness_section('no regression to the hand-rolled path');

$screens = array(
    'settings/index.php'        => array('CAdminSettingsMain.php', array('pageTitle', 'contactEmail', 'auto_cron')),
    'settings/comments.php'     => array('CAdminSettingsComments.php', array('enabled_comments', 'comments_per_page')),
    'settings/mailserver.php'   => array('CAdminSettingsMailserver.php', array('mailserver_host', 'mailserver_password')),
    'settings/searches.php'     => array('CAdminSettingsLatestSearches.php', array('save_latest_searches', 'customPurge')),
    'settings/advanced.php'     => array('CAdminSettingsAdvanced.php', array('e_type', 's_host')),
    'settings/spamNbots.php'    => array('CAdminSettingsSpamnBots.php', array('akismetKey', 'login_throttle_window', 'throttle_send_friend')),
    'settings/billing.php'      => array('CAdminSettingsBilling.php', array('billing_enabled', 'billing_slot_enabled')),
    'settings/keywordBlock.php' => array('CAdminSettingsKeywordBlock.php', array('report_threshold', 'report_autoblock')),
    'settings/permalinks.php'   => array(
        'CAdminSettingsPermalinks.php',
        array('rewrite_enabled', 'rewrite_item_url', 'seo_url_search_prefix'),
    ),
    'settings/sitemap.php'      => array(
        'CAdminSettingsSitemap.php',
        array('sitemap_number', 'sitemap_categories', 'sitemap_cat_city', 'sitemap_robots'),
        array('custom_urls'),
    ),
    'settings/media.php'        => array(
        'CAdminSettingsMedia.php',
        array('dimThumbnail', 'maxSizeKb', 'jpeg_quality', 'use_imagick', 'watermark_type', 'watermark_text', 'watermark_text_place', 'watermark_image_place', 'background_color', 'watermark_opacity', 'watermark_image'),
    ),
    // The Better S3 adoption writes the same keys the form does, so its allowance is the case
    // it lives in, never a key name: a key-name allowance would hide the same write anywhere.
    'settings/storage.php'      => array(
        'CAdminSettingsStorage.php',
        array_keys(SettingsPageRegistry::getInstance()->fields(StorageSettingsScreen::register())),
        array(),
        array('adopt_better_s3'),
    ),
);

/**
 * The source with one switch arm cut out: from its case label to the next label, default or
 * closing brace at the same depth. Null unless exactly one arm has that label.
 */
function without_case(string $src, string $label): ?array
{
    $lines = explode("\n", $src);
    $start = null;
    foreach ($lines as $i => $line) {
        if (preg_match("/^(\\s*)case\\s*\\(?\\s*'" . preg_quote($label, '/') . "'\\s*\\)?\\s*:/", $line, $m)) {
            if ($start !== null) {
                return null;
            }
            $start  = $i;
            $indent = strlen($m[1]);
        }
    }
    if ($start === null) {
        return null;
    }
    $end = count($lines);
    for ($i = $start + 1; $i < count($lines); $i++) {
        if (preg_match('/^(\\s*)(case\\b|default\\b|\\})/', $lines[$i], $m) && strlen($m[1]) <= $indent) {
            $end = $i;
            break;
        }
    }

    return array(
        'rest' => implode("\n", array_merge(array_slice($lines, 0, $start), array_slice($lines, $end))),
        'cut'  => implode("\n", array_slice($lines, $start, $end - $start)),
    );
}

foreach ($screens as $view => $screen) {
    [$controller, $fields] = $screen;
    $handWritten           = $screen[2] ?? array();
    $viewSrc = (string)file_get_contents(ABS_PATH . 'oc-admin/themes/modern/' . $view);
    $ctrlSrc = (string)file_get_contents(
        ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/' . $controller
    );
    // A sibling action may write by hand; cut out the arm it lives in, and only that arm.
    foreach ($screen[3] ?? array() as $sibling) {
        $split = without_case($ctrlSrc, $sibling);
        check($controller . ' has exactly one "' . $sibling . '" arm to allow', $split !== null);
        if ($split === null) {
            continue;
        }
        check('the "' . $sibling . '" allowance holds no other action', preg_match_all('/\\bcase\\b/', $split['cut']) === 1);
        $ctrlSrc = $split['rest'];
    }

    check(basename($view) . ' draws its form from the declaration', strpos($viewSrc, 'osc_admin_settings_form(') !== false);
    foreach ($fields as $field) {
        check(
            $controller . ' no longer reads "' . $field . '" out of the request',
            !preg_match('/Params::getParam[A-Za-z]*\(\s*\047' . preg_quote($field, '/') . '\047/', $ctrlSrc)
        );
        check(
            basename($view) . ' no longer draws "' . $field . '" by hand',
            !preg_match("/'name'\\s*=>\\s*'" . preg_quote($field, '/') . "'/", $viewSrc)
        );
    }
    // A screen may keep a list that is not a settings form, and it may write that list and
    // nothing else by hand.
    preg_match_all("/osc_set_preference\\(\\s*('([^']*)')?/", $ctrlSrc, $writes);
    pin(
        $controller . ' writes no preference by hand' . ($handWritten === array() ? '' : ' but ' . implode(', ', $handWritten)),
        array(),
        array_values(array_diff($writes[2], $handWritten))
    );
}

// The save arm itself, read on its own: it holds nothing but the declared save.
$storageSrc = (string)file_get_contents(ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/CAdminSettingsStorage.php');
$storagePost = without_case($storageSrc, 'storage_post');
check('CAdminSettingsStorage.php has one storage_post arm', $storagePost !== null);
$storagePost = (string)($storagePost['cut'] ?? '');
check('storage_post saves through the declaration', strpos($storagePost, 'CoreSettings::attempt(StorageSettingsScreen::register())') !== false);
check('and writes no preference of its own', strpos($storagePost, 'osc_set_preference') === false);
check('and reads nothing out of the request', strpos($storagePost, 'Params::') === false);
check('the adoption still writes its keys by hand, where the allowance says', strpos((string)(without_case($storageSrc, 'adopt_better_s3')['cut'] ?? ''), "osc_set_preference('storage_s3_secret_key'") !== false);

$mediaView = (string)file_get_contents(ABS_PATH . 'oc-admin/themes/modern/settings/media.php');
check('media.php no longer validates by hand what the declaration refuses', strpos($mediaView, 'oscValidateForm') === false);
check('nor shows and hides the watermark blocks by hand', strpos($mediaView, 'style.display') === false);
check(
    'CAdminSettingsMedia.php reads no upload of its own',
    strpos((string)file_get_contents(ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/CAdminSettingsMedia.php'), 'getFiles') === false
);

// The four keys that are not the field's own name are the ones a rename would break
// silently, so the declarations are held to spelling them.
foreach (array(
    'MainSettingsScreen.php'         => array('maxLatestItems@home', 'defaultResultsPerPage@search', 'contact_attachment'),
    'LatestSearchSettingsScreen.php' => array('purge_latest_searches'),
    'AdvancedSettingsScreen.php'     => array('subdomain_type', 'subdomain_host'),
    'SpamSettingsScreen.php'         => array('recaptcha_version'),
    'PermalinkSettingsScreen.php'    => array('rewriteEnabled'),
    'MediaSettingsScreen.php'        => array('watermark_place', 'watermark_text_options', "'/watermark.png'"),
) as $file => $keys) {
    $src = (string)file_get_contents(ABS_PATH . 'oc-includes/classes/admin/form/' . $file);
    foreach ($keys as $key) {
        check($file . ' still names the "' . $key . '" preference', strpos($src, $key) !== false);
    }
}

// One place decides how a refused save is reported, or eight screens drift into reporting
// it eight ways.
$shared = (string)file_get_contents(ABS_PATH . 'oc-includes/classes/admin/form/CoreSettings.php');
check('the shared helper is what flashes a refusal', strpos($shared, 'osc_add_flash_warning_message') !== false);
foreach (array_column($screens, 0) as $controller) {
    $src = (string)file_get_contents(
        ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/' . $controller
    );
    check($controller . ' reports one through the shared helper', strpos($src, 'CoreSettings::attempt(') !== false);
}

// ---- The heading scale ------------------------------------------------------------------
// A screen's title is the one h2; a section inside it is an h3 and a sub-section an h4, each
// with the shared heading class that sizes it, and a level is never skipped. One scale in one
// place is what stops a screen drawing its sections as page-sized h2s again.
harness_section('Heading scale');

/** @return string[] what is wrong with the headings in a screen's markup */
function heading_scale_problems(string $html): array
{
    preg_match_all('~<h([1-6])\b([^>]*)>(.*?)</h\1>~is', $html, $found, PREG_SET_ORDER);
    $problems = array();
    $last     = 1;
    $titles   = 0;
    foreach ($found as $h) {
        $level = (int)$h[1];
        $text  = trim(strip_tags($h[3]));
        if ($level < 2 || $level > 4) {
            continue;
        }
        if ($level === 2 && ++$titles > 1) {
            $problems[] = "second h2 \"$text\": a section is an h3";
        }
        if ($level > $last + 1) {
            $problems[] = "h$level \"$text\" skips a level";
        }
        if (!preg_match('~class="[^"]*\brender-title\b~', $h[2])) {
            $problems[] = "h$level \"$text\" lacks the shared heading class";
        }
        $last = $level;
    }

    return $problems;
}

$oldTax = '<h2 class="render-title osc-page-title">Tax</h2><h2 class="render-title">Prices</h2><h2 class="render-title">Rates</h2>'
    . '<strong class="d-block">Rates by buyer country</strong><h4>Rates by category</h4>';
check('the check refuses the old Tax markup (sections as h2, a bare h4)', count(heading_scale_problems($oldTax)) >= 3);
check('the check refuses an h4 straight under the title', count(heading_scale_problems('<h2 class="render-title">T</h2><h4 class="render-title">x</h4>')) === 1);

\mindstellar\admin\SettingsSearch::registerCore();
$rendered = 0;
foreach (osc_settings_pages() as $pageId => $page) {
    if ($page['menu'] !== '' && strpos($pageId, 'core.') !== 0) {
        continue;
    }
    title_reset();
    ob_start();
    try {
        osc_admin_page_head($page['title']);
        osc_admin_settings_form($pageId, array('titles' => true));
        $html = (string)ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        continue;
    }
    $rendered++;
    check("$pageId draws its headings on the scale", heading_scale_problems($html) === array(), implode('; ', heading_scale_problems($html)));
}
check('the core settings forms were rendered', $rendered >= 20, (string)$rendered);

harness_section('Find a setting points at the new Security places');
$found = array();
AdminMenu::getInstance()->init();
foreach (\mindstellar\admin\SettingsSearch::build() as $row) {
    $found[$row[1]] ??= array($row[2], strtok($row[3], '#'));
}
$adminUrl = 'http://localhost/oc-admin/index.php';
$want = array(
    'Akismet API Key'            => array('Settings › Security › Spam filter › Akismet', $adminUrl . '?page=settings&action=keyword_block'),
    'Captcha provider'           => array('Settings › Security › Captcha', $adminUrl . '?page=settings&action=spamNbots&tab=captcha'),
    'Failures per IP address'    => array('Settings › Security › Sign-in', $adminUrl . '?page=settings&action=spamNbots'),
    'Contact a seller'           => array('Settings › Security › Limits', $adminUrl . '?page=settings&action=spamNbots&tab=limits'),
    'Saved searches per user'    => array('Settings › Security › Limits › Search alerts', $adminUrl . '?page=settings&action=spamNbots&tab=limits'),
    'Links allowed in a message' => array('Listings › Messages › Settings', $adminUrl . '?page=messages&action=settings'),
    'Ban rules'                  => array('Users', $adminUrl . '?page=users&action=ban'),
);
$got = array_intersect_key($found, $want);
ksort($want);
ksort($got);
pin('each moved setting is found where it now lives', $want, $got);
pin('the Messages list is not offered as a page of its own', array(), array_values(array_filter(
    \mindstellar\admin\SettingsSearch::build(),
    static fn (array $row): bool => $row[1] === 'Messages' && str_contains($row[3], 'page=messages')
)));

$screens = array_merge(
    glob(ABS_PATH . 'oc-admin/themes/modern/settings/*.php') ?: array(),
    glob(ABS_PATH . 'oc-includes/classes/admin/form/*.php') ?: array(),
    array(ABS_PATH . 'oc-admin/themes/modern/items/settings.php', ABS_PATH . 'oc-admin/themes/modern/users/settings.php',
        ABS_PATH . 'oc-admin/themes/modern/users/ban.php', ABS_PATH . 'oc-admin/themes/modern/emails/index.php')
);
foreach ($screens as $file) {
    $raw = array();
    if (preg_match_all('~<h[2-4]\b[^>]*>~', (string)file_get_contents($file), $tags)) {
        foreach ($tags[0] as $tag) {
            if (strpos($tag, 'render-title') === false) {
                $raw[] = $tag;
            }
        }
    }
    check(basename($file) . ' writes no heading tag of its own: it uses osc_admin_section_heading()', $raw === array(), implode(' ', $raw));
}

harness_section('group tab row on a declared page');

// The row is drawn once per request, so the page that should draw it goes last.
$tabRow = static function (string $id): string {
    $_GET                    = array('page' => 'settings', 'action' => 'custom', 'id' => $id);
    $_POST                   = array();
    $_SERVER['QUERY_STRING'] = 'page=settings&action=custom&id=' . $id;
    Params::init();
    ob_start();
    osc_admin_settings_group_tabs();

    return (string)ob_get_clean();
};
$field = array(array('name' => 'a'));
osc_register_settings_page('np-bare', array('title' => 'Bare', 'menu' => '', 'fields' => $field));
osc_register_settings_page('np-tabbed', array('title' => 'Tabbed', 'menu' => '', 'fields' => $field,
    'tabs' => array(array('label' => 'Mine', 'url' => '#', 'active' => true))));
osc_register_settings_page('np-sys', array('title' => 'Sys', 'menu' => 'settings', 'group' => 'system', 'fields' => $field));
$groupMenu = AdminMenu::getInstance();
$groupMenu->init();
$groupMenu->add_submenu('settings', 'Sys', osc_settings_page_url('np-sys'), 'settings-page-np-sys', 'administrator', null, 'settings_group_system');
check('a page with no menu entry draws no group tab row', $tabRow('np-bare') === '', $tabRow('np-bare'));
check('...nor does one with tabs of its own, which the page draws itself', $tabRow('np-tabbed') === '');
$sysRow = $tabRow('np-sys');
check('a page in the System group draws the System row', strpos($sysRow, 'Storage') !== false && strpos($sysRow, 'General') === false, $sysRow);
check('...with itself active', (bool)preg_match('~is-active"[^>]*>Sys<~', $sysRow), $sysRow);

harness_section('sidebar highlight on a declared page');

$litFor = static function (string $id): array {
    $_GET                    = array('page' => 'settings', 'action' => 'custom', 'id' => $id);
    $_POST                   = array();
    $_SERVER['QUERY_STRING'] = 'page=settings&action=custom&id=' . $id;
    Params::init();

    return AdminMenu::getInstance()->currentIds();
};
osc_register_settings_page('np-lit-bare', array('title' => 'Lit bare', 'menu' => '', 'fields' => $field));
osc_register_settings_page('np-lit-bill', array('title' => 'Lit bill', 'menu' => 'billing', 'fields' => $field));
$litMenu = AdminMenu::getInstance();
$litMenu->init();
$litMenu->add_menu('Billing', osc_admin_base_url(true) . '?page=billing', 'billing', 'administrator');
$litMenu->add_submenu('billing', 'Lit bill', osc_settings_page_url('np-lit-bill'), 'settings-page-np-lit-bill', 'administrator');
check('a page with no menu entry lights no Settings sub-item', $litFor('np-lit-bare')[1] === '', json_encode($litFor('np-lit-bare')));
check('a page in Billing lights Billing and its own entry', $litFor('np-lit-bill') === array('billing', 'settings-page-np-lit-bill'), json_encode($litFor('np-lit-bill')));

$litAfterRefusedSave = static function (string $id): array {
    $_GET                    = array();
    $_POST                   = array('page' => 'settings', 'action' => 'custom_post', 'id' => $id);
    $_SERVER['QUERY_STRING'] = '';
    Params::init();

    return AdminMenu::getInstance()->currentIds();
};
check('a refused save in Billing keeps Billing and its own entry lit', $litAfterRefusedSave('np-lit-bill') === array('billing', 'settings-page-np-lit-bill'), json_encode($litAfterRefusedSave('np-lit-bill')));
check('a refused save of a page with no entry lights no Settings sub-item', $litAfterRefusedSave('np-lit-bare')[1] === '', json_encode($litAfterRefusedSave('np-lit-bare')));

exit(harness_result());
