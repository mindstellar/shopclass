<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Helper Preferences
 *
 * @package    Shopclass
 * @subpackage Helpers
 * @author     Shopclass
 */

/**
 * Gets cookie's life
 *
 * @return int
 */
function osc_time_cookie()
{
    return (int)31536000; // one year in seconds
}

/**
 * Gets if comments are enabled or not
 *
 * @return boolean
 */
function osc_comments_enabled()
{
    return getBoolPreference('enabled_comments');
}

/**
 * How new photos are saved: original, jpeg or webp.
 *
 * @return string
 */
function osc_image_format()
{
    $format = (string) osc_get_preference('image_format');
    // Until the database update adds image_format, the old Force JPEG switch still counts.
    if ($format === '' && getBoolPreference('force_jpeg')) {
        return 'jpeg';
    }

    return in_array($format, array('jpeg', 'webp'), true) ? $format : 'original';
}

/**
 * Force uploaded images to be JPEG
 *
 * @return boolean
 */
function osc_force_jpeg()
{
    return osc_image_format() === 'jpeg';
}

/**
 * Whether new photos are stored as WebP. Only when the server can write WebP.
 *
 * @return boolean
 */
function osc_save_webp()
{
    return osc_image_format() === 'webp'
           && \mindstellar\image\Processor::site()->engine()->canWrite('webp');
}

/**
 * Gets comments per page
 *
 * @return int
 */
function osc_comments_per_page()
{
    return (int)getPreference('comments_per_page');
}

/**
 * Gets auto update settings
 *
 * @return string
 * @deprecated since 7.1.0, removed in 8.0
 */
function osc_auto_update()
{
    return getPreference('auto_update');
}

/**
 * Gets number of days to warn about an ad being expired
 *
 * @return int
 */
function osc_warn_expiration()
{
    return (int)getPreference('warn_expiration');
}

/**
 * Gets timezone
 *
 * @return string
 */
function osc_timezone()
{
    return getPreference('timezone');
}

/**
 * Gets csrf session name
 *
 * @return string
 * @deprecated since 7.1.0, removed in 8.0
 */
function osc_csrf_name()
{
    return getPreference('csrf_name');
}

/**
 * Gets if only users can post comments
 *
 * @return boolean
 */
function osc_reg_user_post_comments()
{
    return getBoolPreference('reg_user_post_comments');
}

/**
 * Whether a comment may carry a star rating. Until an admin saves the choice, shops allow it
 * and classifieds sites do not.
 *
 * @return bool
 */
function osc_comment_ratings_enabled(): bool
{
    $value = (string) getPreference('comment_ratings');

    return $value === '' ? osc_is_shop_mode() : (bool) $value;
}

/**
 * Gets if only users can contact to seller
 *
 * @return string '1' when only registered users may contact a seller
 */
function osc_reg_user_can_contact()
{
    return getPreference('reg_user_can_contact');
}

/**
 * Whether the "share listing / send to a friend" form is available at all.
 *
 * Off by default: the form sends site-branded mail to a recipient taken straight
 * from the request, so it is an anonymous mail-relay surface until an admin turns
 * it on. Unset reads as off (a fresh or not-yet-migrated install stays closed);
 * only an explicit '1' enables it.
 *
 * @return boolean
 */
function osc_enable_send_friend()
{
    return getPreference('enable_send_friend') === '1';
}

/**
 * Whether sharing a listing by email requires a logged-in web user.
 *
 * On by default: even once an admin enables the feature, keep it behind a login
 * so the relay is not anonymous. Only an explicit '0' opens it to guests.
 *
 * @return boolean
 */
function osc_reg_user_can_send_friend()
{
    return getPreference('reg_user_can_send_friend') !== '0';
}

/**
 * Gets list of blacklsited terms for usernames
 *
 * @return string
 */
function osc_username_blacklist()
{
    return getPreference('username_blacklist');
}

/**
 * Gets if users are enabled or not
 *
 * @return boolean
 */
function osc_users_enabled()
{
    return getBoolPreference('enabled_users');
}

/**
 * Gets if user registration is enabled
 *
 * @return boolean
 */
function osc_user_registration_enabled()
{
    return getBoolPreference('enabled_user_registration');
}

/**
 * Gets is user validation is enabled or not
 *
 * @return boolean
 */
function osc_user_validation_enabled()
{
    return getBoolPreference('enabled_user_validation');
}

/**
 * Whether a guest must confirm their e-mail before a contact message is sent. On unless saved as off.
 *
 * @return boolean
 */
function osc_guest_message_confirm(): bool
{
    return (string) getPreference('guest_message_confirm') !== '0';
}

/**
 * Gets if validation for logged users is required or not
 *
 * @return boolean
 */
function osc_logged_user_item_validation()
{
    return getBoolPreference('logged_user_item_validation');
}

/**
 * Gets how many comments should be posted before auto-moderation
 *
 * @return int
 */
function osc_moderate_comments()
{
    return (int)getPreference('moderate_comments');
}

/**
 * Gets if notification of new comments is enabled or not to admin
 *
 * @return boolean
 */
function osc_notify_new_comment()
{
    return getBoolPreference('notify_new_comment');
}

/**
 * Gets if notification of new comments is enabled or notto users
 *
 * @return boolean
 */
function osc_notify_new_comment_user()
{
    return getBoolPreference('notify_new_comment_user');
}

/**
 * Gets if nice urls are enabled or not
 *
 * @return boolean
 */
function osc_rewrite_enabled()
{
    return getBoolPreference('rewriteEnabled');
}

/**
 * Gets if mod rewrite is loaded or not (if apache runs on cgi mode, mod rewrite will not be detected)
 *
 * @return boolean
 * @deprecated since 7.1.0, removed in 8.0
 */
function osc_mod_rewrite_loaded()
{
    return getBoolPreference('mod_rewrite_loaded');
}

/**
 * Gets if original images should be kept
 *
 * @return boolean
 */
function osc_keep_original_image()
{
    return getBoolPreference('keep_original_image');
}

/**
 * Force image aspect
 *
 * @return boolean
 */
function osc_force_aspect_image()
{
    return getBoolPreference('force_aspect_image');
}

/**
 * Gets if autocron is enabled
 *
 * @return boolean
 */
function osc_auto_cron()
{
    return getBoolPreference('auto_cron');
}

/**
 * Gets if recaptcha for items is enabled or not
 *
 * @return boolean
 */
function osc_recaptcha_items_enabled()
{
    return getBoolPreference('enabled_recaptcha_items');
}

/**
 * Gets if the captcha for the comment form is enabled or not
 *
 * @return bool
 */
function osc_recaptcha_comments_enabled()
{
    return getBoolPreference('enabled_recaptcha_comments');
}

/**
 * Gets if the captcha for the report-listing form is enabled or not
 *
 * @return bool
 */
function osc_recaptcha_reports_enabled()
{
    return getBoolPreference('enabled_recaptcha_reports');
}

/**
 * Gets how many seconds should an user wait to post a second item (0 for no waiting)
 *
 * @return int
 */
function osc_items_wait_time()
{
    return (int)getPreference('items_wait_time');
}

/**
 * Gets how many items should be moderated to enable auto-moderation
 *
 * @return int
 */
function osc_moderate_items()
{
    return (int)getPreference('moderate_items');
}

/**
 * Gets if admin needs to moderate newly posted items.
 *
 * @return bool
 */
function osc_moderate_admin_post()
{
    return getBoolPreference('moderate_admin_post');
}

/**
 * Gets if admin needs to moderate edited items.
 *
 * @return bool
 */
function osc_moderate_admin_edit()
{
    return getBoolPreference('moderate_admin_edit');
}

/**
 * Gets if only registered users can publish new items or anyone could
 *
 * @return boolean
 */
function osc_reg_user_post()
{
    return getBoolPreference('reg_user_post');
}

/**
 * Whether a guest must give a name to publish a new listing. When off, a blank name is saved as Anonymous.
 *
 * @return bool
 */
function osc_item_contact_name_required(): bool
{
    return \mindstellar\listing\form\ListingForm::required('contact_name');
}

/**
 * How much of the location a listing must give: 'none', 'country', 'region' or 'city'.
 * Each level includes the ones above it.
 *
 * @return string
 */
function osc_item_required_location(): string
{
    $rules = \mindstellar\listing\form\ListingForm::rules('location');

    return $rules['mode'] === 'required' ? (string) $rules['level'] : 'none';
}

/**
 * Whether a listing's place must be picked from the site's list, so a typed country, region
 * or city that is not one of the site's places is refused. Off on a site that never saved it.
 */
function osc_item_place_from_list(): bool
{
    return \mindstellar\listing\form\ListingForm::rules('location')['from_list'] === '1';
}

/**
 * How the post and edit forms ask for the place: 'single' (one box that suggests places),
 * 'fields' (a box per level) or 'dropdown' (a list per level). A site that never saved it reads 'single'.
 */
function osc_item_place_style(): string
{
    return (string) \mindstellar\listing\form\ListingForm::rules('location')['place_style'];
}

/**
 * Whether the Required location setting asks for this place.
 *
 * @param string $place 'country', 'region' or 'city'
 *
 * @return bool
 */
function osc_item_location_required(string $place): bool
{
    $order = \mindstellar\location\PlaceField::LEVELS;
    $want  = array_search($place, $order, true);

    return $want !== false && $want > 0 && array_search(osc_item_required_location(), $order, true) >= $want;
}

/**
 * Whether a listing must have a price: prices are on and the Price setting is Required.
 * A price of 0 counts as one.
 *
 * @return bool
 */
function osc_item_price_required(): bool
{
    return \mindstellar\listing\form\ListingForm::required('price');
}

/**
 * How many photos a listing must have: the Photos setting's minimum, or 0 when photos are
 * off or not required.
 *
 * @return int
 */
function osc_item_photos_min(): int
{
    $rules = \mindstellar\listing\form\ListingForm::rules('photos');

    return $rules['mode'] === 'required' ? (int) $rules['min'] : 0;
}

/**
 * Whether the post form asks for a price: the Price field is not Off.
 *
 * @return boolean
 */
function osc_price_enabled_at_items()
{
    return \mindstellar\listing\form\ListingForm::asked('price');
}

/**
 * Whether the post form asks for photos: the Photos field is not Off.
 *
 * @return boolean
 */
function osc_images_enabled_at_items()
{
    return \mindstellar\listing\form\ListingForm::asked('photos');
}

/**
 * Gets how many images are allowed per item (o for unlimited)
 *
 * @return int
 */
function osc_max_images_per_item()
{
    return (int)getPreference('numImages@items');
}

/**
 * Gets how many characters are allowed for the listings title.
 * Never more than the title column holds, whatever is stored.
 *
 * @return int
 */
function osc_max_characters_per_title()
{
    $value = (int)getPreference('title_character_length');

    return $value > 0 ? min($value, Item::TITLE_WIDTH) : Item::TITLE_WIDTH;
}

/**
 * Gets how many characters are allowed for the listings description
 *
 * @return int
 */
function osc_max_characters_per_description()
{
    $value = getPreference('description_character_length');

    return (!empty($value) ? (int)$value : 4096);
}

/**
 * Gets if TinyMCE is enabled on frontend.
 *
 * @return boolean
 */
function osc_tinymce_frontend()
{
    return getBoolPreference('tinymce_frontend');
}

/**
 * Gets if notification are sent to admin when a send-a-friend message is sent
 *
 * @return boolean
 */
function osc_notify_contact_friends()
{
    return getBoolPreference('notify_contact_friends');
}

/**
 * Gets if notification are sent to admin when a contact message is sent
 *
 * @return boolean
 */
function osc_notify_contact_item()
{
    return getBoolPreference('notify_contact_item');
}

/**
 * Gets item attachment is enabled
 *
 * @return boolean
 */
function osc_item_attachment()
{
    return getBoolPreference('item_attachment');
}

/**
 * Gets if contact attachment is enabled
 *
 * @return boolean
 */
function osc_contact_attachment()
{
    return getBoolPreference('contact_attachment');
}

/**
 * Gets if notification are sent to admin with new item
 *
 * @return boolean
 */
function osc_notify_new_item()
{
    return getBoolPreference('notify_new_item');
}

/**
 * Whether the owner is e-mailed when an admin approves a listing that waited for moderation.
 * On until an admin turns it off.
 *
 * @return bool
 */
function osc_notify_item_approved()
{
    return getPreference('notify_item_approved') !== '0';
}

/**
 * Gets if notification are sent to admin with new user
 *
 * @return boolean
 */
function osc_notify_new_user()
{
    return getBoolPreference('notify_new_user');
}

/**
 * Gets if the mailserver requires authetification
 *
 * @return boolean
 */
function osc_mailserver_auth()
{
    return getBoolPreference('mailserver_auth');
}

/**
 * Gets if the mailserver requires authetification
 *
 * @return boolean
 */
function osc_mailserver_pop()
{
    return getBoolPreference('mailserver_pop');
}

//OTHER FUNCTIONS TO GET INFORMATION OF PREFERENCES
/**
 * Gets the rewrite rules (generated via generate_rules.php at root folder)
 *
 * @return string
 */
function osc_rewrite_rules()
{
    return getPreference('rewrite_rules');
}

/**
 * Gets max kb of uploads
 *
 * @return int
 */
function osc_max_size_kb()
{
    return (int)getPreference('maxSizeKb');
}

/**
 * Gets allowed extensions of uploads
 *
 * @return string
 */
function osc_allowed_extension()
{
    return getPreference('allowedExt');
}

/**
 * Gets if use of imagick is enabled or not
 *
 * @return bool
 */
function osc_use_imagick()
{
    return getBoolPreference('use_imagick');
}

/**
 * Gets thumbnails' dimensions
 *
 * @return string
 */
function osc_thumbnail_dimensions()
{
    return getPreference('dimThumbnail');
}

/**
 * Gets preview images' dimensions
 *
 * @return string
 */
function osc_preview_dimensions()
{
    return getPreference('dimPreview');
}

/**
 * Gets normal size images' dimensions
 *
 * @return string
 */
function osc_normal_dimensions()
{
    return getPreference('dimNormal');
}

/**
 * The saved result of the last update check for core, plugins, themes, languages or the location catalog.
 * It lives in the key-value store because preferences load on every request.
 *
 * @param string $kind 'core', 'plugins', 'themes', 'languages' or 'location'
 *
 * @return array<string,mixed> checked (time), count, to_update, downloaded; core adds available and package
 */
function osc_update_check_state(string $kind): array
{
    try {
        $state = osc_kv_get('update_check', $kind);
    } catch (\Throwable $e) {
        $state = null;
    }

    return (is_array($state) ? $state : array())
        + array('checked' => 0, 'count' => 0, 'to_update' => array(), 'downloaded' => array());
}

/**
 * Save an update check's result for $kind, and drop the preference rows it used to live in.
 *
 * @param string              $kind  as osc_update_check_state() takes it
 * @param array<string,mixed> $state as osc_update_check_state() returns it
 *
 * @return void
 */
function osc_update_check_save(string $kind, array $state): void
{
    osc_kv_set('update_check', $kind, $state, 7 * 24 * 3600);

    $legacy = match ($kind) {
        'core'     => array('update_core_available', 'update_core_json', 'last_version_check'),
        'location' => array('location_catalog_checked'),
        default    => array($kind . '_to_update', $kind . '_downloaded', $kind . '_update_count', $kind . '_last_version_check'),
    };
    $stored = Preference::getInstance()->getSection('osclass');
    $found  = array_intersect($legacy, array_keys($stored));
    foreach ($found as $name) {
        osc_delete_preference($name);
    }
    if ($found !== array()) {
        osc_reset_preferences();
    }
}

/**
 * Gets when was the last version check
 *
 * @return int
 */
function osc_last_version_check()
{
    return (int) osc_update_check_state('core')['checked'];
}

/**
 * Gets when was the last version check
 *
 * @return int
 */
function osc_themes_last_version_check()
{
    return (int) osc_update_check_state('themes')['checked'];
}

/**
 * Gets when was the last version check
 *
 * @return int
 */
function osc_plugins_last_version_check()
{
    return (int) osc_update_check_state('plugins')['checked'];
}

/**
 * Gets when was the last version check
 *
 * @return int
 */
function osc_languages_last_version_check()
{
    return (int) osc_update_check_state('languages')['checked'];
}

/**
 * Gets json response when checking if there is available a new version
 *
 * @return string
 */
function osc_update_core_json()
{
    $package = osc_update_check_state('core')['package'] ?? null;

    return is_array($package) ? (string) json_encode($package) : '';
}

/**
 * Gets current version
 *
 * @return string
 */
function osc_version()
{
    return getPreference('version');
}

/**
 * Gets website's title, in the current language
 *
 * @return string
 */
function osc_page_title()
{
    return _osc_site_text('pageTitle');
}

/**
 * The site title or description in one language: its own text, else the default language's,
 * else the single value stored before these were per language.
 *
 * @internal
 *
 * @param string      $key    pageTitle or pageDesc
 * @param string|null $locale locale code; the language of the screen being drawn when null
 */
function _osc_site_text(string $key, ?string $locale = null): string
{
    // A page prints the title and description several times, so each is kept until a preference changes.
    static $known = array(), $revision = array(-1, -1);
    $now = array(Preference::revision(), \mindstellar\cache\CacheGroup::generation('locale'));
    if ($revision !== $now) {
        $known    = array();
        $revision = $now;
    }
    $locale ??= function_exists('osc_current_ui_locale') ? osc_current_ui_locale() : '';
    // Settings has no field for a language visitors cannot pick, such as an admin-only one,
    // so a text stored for it earlier would never change. Read fresh, unlike Validate::localeCode().
    if ($locale !== '' && !in_array($locale, array_column(\OSCLocale::getInstance()->listAllEnabled(), 'pk_c_code'), true)) {
        $locale = osc_language();
    }

    return $known[$key . '|' . $locale] ??= osc_settings_text_value($key, 'osclass', $locale);
}

/**
 * A text stored once per language, as $key followed by the locale code: the text for
 * $locale, else the default language's, else the single value stored under $key, else ''.
 *
 * Themes use it for their own translated settings: field `title` is stored as `titlefr_FR`,
 * and the plain `title` is the single value from before. In a Customise preview a drafted
 * language wins over the stored one, looked up with $section as the settings page id.
 *
 * @param string      $key     preference name without the locale code
 * @param string      $section preference section, e.g. the theme's name
 * @param string|null $locale  locale code; the language of the screen being drawn when null
 *
 * @return string
 */
function osc_settings_text_value(string $key, string $section = 'osclass', ?string $locale = null): string
{
    $drafts = $section !== 'osclass' && function_exists('osc_customiser_draft_value');

    return _osc_locale_text(static function (string $code) use ($key, $section, $drafts) {
        if ($code === '') {
            return getPreference($key, $section);
        }
        $value = $drafts ? osc_customiser_draft_value($section, $key, $code) : null;

        return $value ?? getPreference($key . $code, $section);
    }, $locale);
}

/**
 * The one fallback for per-language text: $read($locale), else $read() for the default
 * language, else $read('') for the single value stored before the text was per language.
 *
 * @internal Shared by osc_settings_text_value() and translated widget fields.
 *
 * @param callable(string):mixed $read   the stored text for a locale code, or the single value for ''
 * @param string|null            $locale locale code; the language of the screen being drawn when null
 */
function _osc_locale_text(callable $read, ?string $locale = null): string
{
    if ($locale === null && function_exists('osc_current_ui_locale')) {
        $locale = osc_current_ui_locale();
    }
    foreach (array_unique(array((string) $locale, osc_language())) as $code) {
        if ($code === '') {
            continue;
        }
        $value = $read($code);
        if (is_scalar($value) && trim((string) $value) !== '') {
            return (string) $value;
        }
    }
    $single = $read('');

    return is_scalar($single) ? (string) $single : '';
}

/**
 * Gets website's default language
 *
 * @return string
 */
function osc_language()
{
    // Asked many times a page, so the answer is kept until a preference changes or is reloaded.
    static $known = array(array(-1, -1), '');
    $now = array(Preference::revision(), \mindstellar\cache\CacheGroup::generation('locale'));
    if ($known[0] !== $now) {
        $known = array($now, _osc_enabled_locale((string) getPreference('language'), false));
    }

    return $known[1];
}

/**
 * Gets website's admin default language
 *
 * @return string
 */
function osc_admin_language()
{
    return _osc_enabled_locale((string) getPreference('admin_language'), true);
}

/**
 * The saved default, unless it is empty or its language folder is gone: then en_US when that is
 * on, else the first language that is on. The folder check and any fallback run once per request;
 * osc_reset_preferences() clears both.
 *
 * @internal
 */
function _osc_enabled_locale(string $code, bool $admin, bool $reset = false): string
{
    static $memo = array();
    static $dirs = array();
    static $generation = -1;
    $now = \mindstellar\cache\CacheGroup::generation('locale');
    if ($generation !== $now) {
        $generation = $now;
        $memo       = array();
    }
    if ($reset) {
        $memo = array();
        $dirs = array();

        return $code;
    }
    if (!function_exists('osc_translations_path') || ($code !== '' && ($dirs[$code] ??= is_dir(osc_translations_path() . $code)))) {
        return $code;
    }
    $key = ($admin ? '1|' : '0|') . $code;
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    try {
        $enabled = array_column(\OSCLocale::getInstance()->listAllEnabled($admin), 'pk_c_code');
    } catch (\Throwable $e) {
        return $code;
    }
    if ($enabled === array() || in_array($code, $enabled, true)) {
        return $memo[$key] = $code;
    }

    return $memo[$key] = in_array('en_US', $enabled, true) ? 'en_US' : (string) $enabled[0];
}

/**
 * Gets current theme
 *
 * @return string
 */
function osc_theme()
{
    return getPreference('theme');
}

/**
 * Gets current admin theme
 *
 * @return string
 */
function osc_admin_theme()
{
    return getPreference('admin_theme');
}

/**
 * Gets website description, in the current language
 *
 * @return string
 */
function osc_page_description()
{
    return _osc_site_text('pageDesc');
}

/**
 * Gets contact email
 *
 * @return string
 */
function osc_contact_email()
{
    return getPreference('contactEmail');
}

/**
 * Gets date format
 *
 * @return string
 */
function osc_date_format()
{
    return getPreference('dateFormat');
}

/**
 * Gets time format
 *
 * @return string
 */
function osc_time_format()
{
    return getPreference('timeFormat');
}

/**
 * Gets week start day
 *
 * @return string
 */
function osc_week_starts_at()
{
    return getPreference('weekStart');
}

/**
 * Gets number of items to display on RSS
 *
 * @return int
 */
function osc_num_rss_items()
{
    return (int)getPreference('num_rss_items');
}

/**
 * Gets default currency
 *
 * @return string
 */
function osc_currency()
{
    return getPreference('currency');
}

/**
 * Gets akismet key
 *
 * @return string
 */
function osc_akismet_key()
{
    return getPreference('akismetKey');
}

/**
 * Gets recaptcha private key
 *
 * @return string
 */
function osc_recaptcha_private_key()
{
    return getPreference('recaptchaPrivKey');
}

/**
 * Gets if third party sources are allowed to install new plugins and themes
 *
 * @return bool
 * @deprecated since 7.1.0, removed in 8.0
 */
function osc_market_external_sources()
{
    return true;
}

/**
 * Gets recaptcha public key
 *
 * @return string
 */
function osc_recaptcha_public_key()
{
    return getPreference('recaptchaPubKey');
}

/**
 * Gets mailserver's type
 *
 * @return string
 */
function osc_mailserver_type()
{
    return getPreference('mailserver_type');
}

/**
 * Gets mailserver's host
 *
 * @return string
 */
function osc_mailserver_host()
{
    return getPreference('mailserver_host');
}

/**
 * Gets mailserver's port
 *
 * @return int
 */
function osc_mailserver_port()
{
    return (int)getPreference('mailserver_port');
}

/**
 * Gets mail from
 *
 * @return string
 */
function osc_mailserver_mail_from()
{
    return getPreference('mailserver_mail_from');
}

/**
 * Gets name from
 *
 * @return string
 */
function osc_mailserver_name_from()
{
    return getPreference('mailserver_name_from');
}

/**
 * Gets mailserver's username
 *
 * @return string
 */
function osc_mailserver_username()
{
    return getPreference('mailserver_username');
}

/**
 * Gets mailserver's password
 *
 * @return string
 */
function osc_mailserver_password()
{
    return getPreference('mailserver_password');
}

/**
 * Gets if use SSL on the mailserver
 *
 * @return string '1' when the mailserver connection uses SSL
 */
function osc_mailserver_ssl()
{
    return getPreference('mailserver_ssl');
}

/**
 * Gets list of active plugins
 *
 * @return string
 */
function osc_active_plugins()
{
    return getPreference('active_plugins');
}

/**
 * Gets list of installed plugins
 *
 * @return string
 */
function osc_installed_plugins()
{
    return getPreference('installed_plugins');
}

/**
 * Gets default order field at search
 *
 * @return string
 */
function osc_default_order_field_at_search()
{
    return getPreference('defaultOrderField@search');
}

/**
 * Gets default order type at search
 *
 * @return string
 */
function osc_default_order_type_at_search()
{
    return getPreference('defaultOrderType@search');
}

/**
 * Gets default show as at search
 *
 * @return string
 */
function osc_default_show_as_at_search()
{
    return getPreference('defaultShowAs@search');
}

/**
 * Gets max results per page at search
 *
 * @return int
 */
function osc_max_results_per_page_at_search()
{
    return (int)getPreference('maxResultsPerPage@search');
}

/**
 * Gets default results per page at search
 *
 * @return int
 */
function osc_default_results_per_page_at_search()
{
    return (int)getPreference('defaultResultsPerPage@search');
}

/**
 * The most matches a visitor or API search counts before it shows "1,000+" instead of the total.
 * 0 counts every match; the most it can be is Search::COUNT_CAP_MAX.
 *
 * @return int
 * @since 7.1.0
 */
function osc_search_count_cap(): int
{
    return max(0, min(\Search::COUNT_CAP_MAX, (int)getPreference('search_count_cap')));
}

/**
 * Gets max latest items
 *
 * @return int
 */
function osc_max_latest_items()
{
    return (int)getPreference('maxLatestItems@home');
}

/**
 * Gets if save searches is enabled or not
 *
 * @return boolean
 */
function osc_save_latest_searches()
{
    return getBoolPreference('save_latest_searches');
}

/**
 * Whether the search page offers distance search.
 *
 * @return bool
 */
function osc_geo_search_enabled()
{
    return getBoolPreference('geo_search');
}

/**
 * The unit distances are shown in: 'km' or 'mi'.
 *
 * @return string
 */
function osc_distance_unit()
{
    return getPreference('distance_unit') === 'mi' ? 'mi' : 'km';
}

/**
 * The unit product weights are shown and typed in: 'metric' (g, kg) or 'imperial' (oz, lb).
 * Weights are always stored in grams.
 *
 * @return string
 * @since 7.1.0
 */
function osc_weight_unit(): string
{
    return \mindstellar\listing\Weight::unit();
}

/**
 * Grams in one of a weight unit: 'g', 'kg', 'oz' or 'lb'.
 *
 * @param string $unit
 *
 * @return float
 * @since 7.1.0
 */
function osc_weight_grams_per(string $unit): float
{
    return \mindstellar\listing\Weight::gramsPer($unit);
}

/**
 * A weight for display: "450 g" or "1.25 kg"; "8 oz" or "1.5 lb" on an imperial site.
 *
 * @param int $grams
 *
 * @return string
 * @since 7.1.0
 */
function osc_weight_display(int $grams): string
{
    return \mindstellar\listing\Weight::display($grams);
}

/**
 * A stored weight as a form field shows it, in the small unit: grams, or ounces on an imperial site.
 *
 * @param int $grams
 *
 * @return string
 * @since 7.1.0
 */
function osc_weight_input(int $grams): string
{
    return \mindstellar\listing\Weight::input($grams);
}

/**
 * A weight typed in the form's small unit as whole grams; ounces are rounded. Text that is not a
 * number gives 0.
 *
 * @param mixed $value
 *
 * @return int
 * @since 7.1.0
 */
function osc_weight_parse($value): int
{
    return \mindstellar\listing\Weight::parse($value);
}

/**
 * The started kilos a weight in grams takes, or started pounds on an imperial site. A pound
 * counts as 454 g, the whole grams 16 oz are stored as, so a product typed as 1 lb is one pound.
 *
 * @param int       $grams
 * @param bool|null $imperial null follows the site's unit
 *
 * @return int
 * @since 7.1.0
 */
function osc_weight_started(int $grams, ?bool $imperial = null): int
{
    return \mindstellar\listing\Weight::started($grams, $imperial);
}

/**
 * How long latest searches are kept before they are purged.
 *
 * @return string
 */
function osc_purge_latest_searches()
{
    return getPreference('purge_latest_searches');
}

/**
 * Whether admin activity logging (t_log) is enabled. Defaults to on when the
 * preference has never been set, so existing installs keep logging as before.
 *
 * @return bool
 */
function osc_is_admin_log_enabled()
{
    $v = osc_get_preference('admin_log_enabled', 'osclass');

    return $v === '' ? true : ((int) $v === 1);
}

/**
 * Retention window for admin activity logs, in days. 0 keeps rows forever.
 * Defaults to 90 days when unset, so the log cannot grow without bound.
 *
 * @return int
 */
function osc_admin_log_retention_days()
{
    $v = osc_get_preference('admin_log_retention_days', 'osclass');
    if ($v === '' || $v === null) {
        return 90;
    }

    return max(0, (int) $v);
}

/**
 * Whether listing view counting is enabled. Defaults to on when the preference
 * has never been set, so existing installs keep counting as before.
 *
 * This covers only the two traffic counters (listing views and premium-block
 * views), which are written on every render. The moderation counters are always
 * recorded: they drive the reported-listings screen and the report threshold,
 * so switching them off would break moderation rather than save space.
 *
 * @return bool
 */
function osc_item_views_enabled()
{
    $v = osc_get_preference('item_views_enabled', 'osclass');

    return $v === '' ? true : ((int) $v === 1);
}

/**
 * Whether requests from crawlers count as listing views. Defaults to off — a
 * crawler is not a reader, and on a well-indexed site bots are the majority of
 * traffic, so counting them both inflates the numbers and multiplies the writes.
 *
 * @return bool
 */
function osc_count_bot_views()
{
    $v = osc_get_preference('count_bot_views', 'osclass');

    return $v === '' ? false : ((int) $v === 1);
}

/**
 * Retention window for the site-wide daily stats rollup, in days. 0 keeps rows
 * forever, which is the default: the rollup is a handful of rows per day for the
 * whole site regardless of its size, and the admin reports chart looks back as
 * far as ten months.
 *
 * @return int
 */
function osc_item_stats_retention_days()
{
    $v = osc_get_preference('item_stats_retention_days', 'osclass');
    if ($v === '' || $v === null) {
        return 0;
    }

    return max(0, (int) $v);
}

/**
 * Whether failed sign-ins are counted and limited. On unless turned off.
 *
 * @return bool
 */
function osc_login_throttle_enabled()
{
    $v = osc_get_preference('login_throttle_enabled', 'security');

    return $v === '' || $v === null ? true : (bool)(int)$v;
}

/**
 * How far back failures are counted, in minutes. Doubles as how long a block
 * lasts, since a block lifts once enough attempts have aged past the window.
 *
 * @return int
 */
function osc_login_throttle_window()
{
    $v = (int)osc_get_preference('login_throttle_window', 'security');

    return $v > 0 ? $v : 15;
}

/**
 * Failures from one address within the window before it is blocked. Counts
 * every account the address tried, so it is the looser of the two limits --
 * a shared office or NAT address is several people behind one IP.
 *
 * @return int
 */
function osc_login_throttle_max_ip()
{
    $v = (int)osc_get_preference('login_throttle_max_ip', 'security');

    return $v > 0 ? $v : 20;
}

/**
 * Failures against one account within the window before it needs a captcha,
 * or is blocked where no captcha can be shown.
 *
 * @return int
 */
function osc_login_throttle_max_account()
{
    $v = (int)osc_get_preference('login_throttle_max_account', 'security');

    return $v > 0 ? $v : 10;
}

/**
 * How long recorded attempts are kept, in days, before the daily cron drops
 * them. Only the window matters to the limiter; the rest is history. 0 keeps
 * them forever.
 *
 * @return int
 */
function osc_login_attempt_retention_days()
{
    $v = osc_get_preference('login_attempt_retention_days', 'security');
    if ($v === '' || $v === null) {
        return 7;
    }

    return max(0, (int)$v);
}

/**
 * Gets how many seconds between item post to not consider it SPAM
 *
 * @return int
 */
function osc_item_spam_delay()
{
    return (int)60; // need to be changed
}

/**
 * Gets how many seconds between comment post to not consider it SPAM
 *
 * @return int
 */
function osc_comment_spam_delay()
{
    return (int)60; // need to be changed
}

/**
 * Gets if parent categories are enabled or not. A shop always allows them; the stored
 * value is kept for when the site goes back to classifieds.
 *
 * @return string|bool '1' or true when a parent category may be selected
 */
function osc_selectable_parent_categories()
{
    if (osc_is_shop_mode()) {
        return true;
    }

    return getPreference('selectable_parent_categories');
}

/**
 * Return max. number of latest items displayed at home index
 *
 * @return int
 */
function osc_max_latest_items_at_home()
{
    return (int)getPreference('maxLatestItems@home');
}

/**
 * A number preference: $default while it is unset, and never below $min (no floor unless one is given).
 *
 * @param string $key
 * @param int    $default
 * @param int    $min
 * @param string $section
 *
 * @return int
 */
function osc_get_int_preference($key, int $default, int $min = PHP_INT_MIN, $section = 'osclass'): int
{
    $value = getPreference($key, $section);

    return $value === '' || $value === null ? $default : max($min, (int) $value);
}

/**
 * generic function to retrieve preferences
 *
 * @param string $key
 * @param string $section
 *
 * @return string Empty string when the preference is not set
 */
function osc_get_preference($key, $section = 'osclass')
{
    return getPreference($key, $section);
}

/**
 * generic function to retrieve preferences as bool
 *
 * @param string $key
 * @param string $section
 *
 * @return bool
 */
function osc_get_bool_preference($key, $section = 'osclass')
{
    $var = getPreference($key, $section);
    if ($var == 1 || $var == '1' || $var == 'true' || $var == true) {
        return true;
    }

    return false;
}

/**
 * generic function to retrieve preferences
 *
 * @param string $section
 *
 * @return array<string,string> Empty when the section is not loaded
 */
function osc_get_preference_section($section = 'osclass')
{
    $_P = Preference::getInstance();

    return $_P->getSection($section);
}

/**
 * generic function to insert/update preferences
 *
 * @param string $key
 * @param mixed  $value
 * @param string $section
 * @param string $type
 *
 * @return boolean
 */
function osc_set_preference($key, $value = '', $section = 'osclass', $type = 'STRING')
{
    return Preference::getInstance()->replace($key, $value, $section, $type);
}

/**
 * generic function to delete preferences
 *
 * @param string $key
 * @param string $section
 *
 * @return int|false Rows deleted, or false when the delete could not run
 */
function osc_delete_preference($key = '', $section = 'osclass')
{
    return Preference::getInstance()->delete(array('s_name' => $key, 's_section' => $section));
}

/**
 * Reload preferences from the table. Call it after writing t_preference with raw SQL: it
 * also refreshes the copy other requests read from a persistent object cache.
 *
 * @return bool False when nothing could be read
 */
function osc_reset_preferences()
{
    _osc_enabled_locale('', false, true);

    return Preference::getInstance()->toArray();
}

/**
 * Return if need mark images with text
 *
 * @return boolean
 */
function osc_is_watermark_text()
{
    $text = getPreference('watermark_text');

    return $text != '';
}

/**
 * Return if need mark images with image
 *
 * @return boolean
 */
function osc_is_watermark_image()
{
    $image = getPreference('watermark_image');

    return $image != '';
}

/**
 * Return watermark text color
 *
 * @return string
 */
function osc_watermark_text_color()
{
    return getPreference('watermark_text_color');
}

/**
 * Return watermark text
 *
 * @return string
 */
function osc_watermark_text()
{
    return getPreference('watermark_text');
}

/**
 * Return watermark place
 *
 * @return string
 */
function osc_watermark_place()
{
    return getPreference('watermark_place');
}

/**
 * How opaque the watermark is, in percent: 10 to 100, and 100 when unset.
 *
 * @return int
 */
function osc_watermark_opacity(): int
{
    return \mindstellar\image\Processor::opacity(getPreference('watermark_opacity'));
}

/**
 * What the site is for: 'classifieds' (the default) or 'shop'.
 *
 * @return string
 */
function osc_site_mode(): string
{
    return \mindstellar\site\SiteMode::normalize((string) getPreference('site_mode'));
}

/**
 * Whether the site is a shop: only admins add products, and shoppers buy them.
 *
 * @return bool
 * @since 7.1.0
 */
function osc_is_shop_mode(): bool
{
    return osc_site_mode() === \mindstellar\site\SiteMode::SHOP;
}

/**
 * Pick the wording for the site mode. Pass both strings through __() at the call site.
 *
 * @param string $classifieds Text for a classifieds site
 * @param string $shop        Text for a shop
 *
 * @return string
 * @since 7.1.0
 */
function osc_mode_text(string $classifieds, string $shop): string
{
    return osc_is_shop_mode() ? $shop : $classifieds;
}

/**
 * Return subdomain type
 *
 * @return string
 */
function osc_subdomain_type()
{
    return getPreference('subdomain_type');
}

/**
 * Return subdomain host
 *
 * @return string
 */
function osc_subdomain_host()
{
    return getPreference('subdomain_host');
}

/**
 * Return version of recaptcha
 *
 * @return string
 * @deprecated since 7.1.0, removed in 8.0
 */
function osc_recaptcha_version()
{
    return getPreference('recaptcha_version');
}

/**
 * Gets the configured captcha provider preference.
 *
 * Raw stored value, one of 'auto' | 'recaptcha' | 'turnstile' | 'none'. An
 * unset preference reads as '', which is treated as 'auto' by
 * osc_captcha_provider().
 *
 * @return string
 */
function osc_captcha_provider_pref()
{
    return getPreference('captchaProvider');
}

/**
 * Gets the Cloudflare Turnstile site key (public, safe for markup).
 *
 * @return string
 */
function osc_turnstile_site_key()
{
    return getPreference('turnstileSiteKey');
}

/**
 * Gets the Cloudflare Turnstile secret key.
 *
 * Secret: read only server-side inside the captcha verification path, never
 * emitted to markup or JavaScript.
 *
 * @return string
 */
function osc_turnstile_secret_key()
{
    return getPreference('turnstileSecretKey');
}

//PRIVATE FUNCTION (if there was a class :P)
/**
 * Gets preference
 *
 * @param string $key
 *
 * @return boolean
 */
function getBoolPreference($key)
{
    $_P = Preference::getInstance();

    if ($_P->get($key)) {
        return true;
    }

    return false;
}

/**
 * Whether the billing section is switched on.
 *
 * Always on for a shop, whatever is stored. A classifieds site is off until an admin
 * turns it on. Everything billing does is gated on this one answer.
 *
 * @return bool
 */
function osc_billing_enabled()
{
    if (osc_is_shop_mode()) {
        return true;
    }

    return (bool)(int)osc_get_preference(
        \mindstellar\billing\Billing::PREF_ENABLED,
        \mindstellar\billing\Billing::PREF_GROUP
    );
}

// PRIVATE FUNCTION FOR GETTING NO BOOLEAN INFORMATION (if there was a class :P)
/**
 * Gets preference
 *
 * @param string $key
 * @param string $section
 *
 * @return string
 */
function getPreference($key, $section = 'osclass')
{
    $_P = Preference::getInstance();

    return $_P->get($key, $section);
}
