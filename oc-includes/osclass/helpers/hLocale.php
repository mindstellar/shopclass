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
 * Helper Locales
 *
 * @package    Shopclass
 * @subpackage Helpers
 * @author     Shopclass
 */

/**
 * Gets locale generic field
 *
 * @param string $field
 * @param string $locale
 *
 * @return mixed Empty string when the field is not set
 */
function osc_locale_field($field, $locale = '')
{
    return osc_field(osc_locale(), $field, $locale);
}

/**
 * Gets locale object
 *
 * @return array<string,mixed>|null
 */
function osc_locale()
{
    $locale = null;
    if (View::getInstance()->_exists('locales')) {
        $locale = View::getInstance()->_current('locales');
    } elseif (View::getInstance()->_exists('locale')) {
        $locale = View::getInstance()->_get('locale');
    }

    return $locale;
}

/**
 * Gets list of locales
 *
 * @return array<int,array<string,mixed>>
 */
function osc_get_locales()
{
    if (!View::getInstance()->_exists('locales')) {
        $locale = OSCLocale::getInstance()->listAllEnabled();
        View::getInstance()->_exportVariableToView('locales', $locale);
    } else {
        $locale = View::getInstance()->_get('locales');
    }

    return $locale;
}

/**
 * Private function to count locales
 *
 * @return int
 */
function osc_priv_count_locales()
{
    return View::getInstance()->_count('locales');
}

/**
 * Reset iterator of locales
 *
 * @return void
 */
function osc_goto_first_locale()
{
    View::getInstance()->_reset('locales');
}

/**
 * Gets number of enabled locales for website
 *
 * @return int
 */
function osc_count_web_enabled_locales()
{
    osc_get_locales();

    return osc_priv_count_locales();
}

/**
 * Iterator for enabled locales for website
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_web_enabled_locales()
{
    osc_get_locales();

    return View::getInstance()->_next('locales');
}

/**
 * Gets current locale's code
 *
 * @return string
 */
function osc_locale_code()
{
    return osc_locale_field('pk_c_code');
}

/**
 * Gets current locale's name
 *
 * @return string
 */
function osc_locale_name()
{
    return osc_locale_field('s_name');
}

/**
 * The name of an enabled language, for a message; its code when it has none or is not enabled.
 *
 * @param string $code e.g. en_US
 *
 * @return string
 * @since 7.1.0
 */
function osc_locale_name_of(string $code): string
{
    try {
        foreach (osc_get_locales() as $locale) {
            if (($locale['pk_c_code'] ?? '') === $code && ($locale['s_name'] ?? '') !== '') {
                return (string) $locale['s_name'];
            }
        }
    } catch (\Throwable) {
        // No database yet: the code is all there is.
    }

    return $code;
}

/**
 * The visitor's language row, or the first enabled language when theirs is not listed.
 *
 * @return array<string,mixed>
 * @internal
 */
function _osc_user_locale_row(): array
{
    $locales = osc_get_locales();
    $code    = osc_current_user_locale();
    foreach ($locales as $locale) {
        if ($locale['pk_c_code'] === $code) {
            return $locale;
        }
    }

    return $locales[0];
}

/**
 * Gets current locale's currency format
 *
 * @return string
 */
function osc_locale_currency_format()
{
    return _osc_user_locale_row()['s_currency_format'];
}

/**
 * Gets current locale's decimal point
 *
 * @return string
 */
function osc_locale_dec_point()
{
    return _osc_user_locale_row()['s_dec_point'];
}

/**
 * Gets current locale's thousands separator
 *
 * @return string
 */
function osc_locale_thousands_sep()
{
    return _osc_user_locale_row()['s_thousands_sep'];
}

/**
 * Gets current locale's test direction
 *
 * @return string
 */
function osc_locale_text_direction()
{
    return _osc_user_locale_row()['s_direction'];
}

/**
 * The admin's language direction, 'rtl' or 'ltr'. The visitor's language plays no part; for the
 * visitor's, see osc_locale_text_direction().
 *
 * @return string
 */
function osc_admin_locale_text_direction(): string
{
    $code = (string) osc_current_admin_locale();
    foreach (osc_get_admin_locales() as $locale) {
        if (($locale['pk_c_code'] ?? '') === $code) {
            return ($locale['s_direction'] ?? '') === 'rtl' ? 'rtl' : 'ltr';
        }
    }

    return 'ltr';
}

/**
 * Gets current locale's number of decimals
 *
 * @return int|string
 */
function osc_locale_num_dec()
{
    return _osc_user_locale_row()['i_num_dec'];
}
/**
 * Gets list of enabled admin locales
 *
 * @return array<int,array<string,mixed>>
 * @since 4.0.0
 */
function osc_get_admin_locales()
{
    if (!View::getInstance()->_exists('adminLocales')) {
        $locale = OSCLocale::getInstance()->listAllEnabled(true);
        View::getInstance()->_exportVariableToView('adminLocales', $locale);
    } else {
        $locale = View::getInstance()->_get('adminLocales');
    }

    return $locale;
}

/**
 * Gets list of enabled locales
 *
 * @param bool $indexed_by_pk Key the list by locale code
 *
 * @return array<int|string,array<string,mixed>>
 */
function osc_all_enabled_locales_for_admin($indexed_by_pk = false)
{
    return OSCLocale::getInstance()->listAllEnabled(true, $indexed_by_pk);
}

/**
 * Gets current locale object
 *
 * @return array<string,mixed>|false False when the locale row is gone
 */
function osc_get_current_user_locale()
{
    $locale = OSCLocale::getInstance()->findByPrimaryKey(osc_current_user_locale());
    View::getInstance()->_exportVariableToView('locale', $locale);

    return $locale;
}

/**
 * The front-end language of this request: decided once from the URL, see RequestLocale.
 *
 * @return string Locale Code
 */
function osc_current_user_locale()
{
    return \mindstellar\language\RequestLocale::current();
}

/**
 * Remember the visitor's front-end language in the `oc_userLocale` cookie, and use it for the rest
 * of this request when the URL names no language. A language in the URL still wins.
 *
 * The value is validated against the enabled locales, because it is later concatenated into a
 * translation .mo file path. The cookie expires after a day: carrying it makes every response
 * personalized (see osc_cache_relevant_cookies()).
 *
 * @deprecated 7.3.0 The URL decides the language. Use Translation::inLocale() for a temporary switch.
 *
 * @param string $locale
 *
 * @return void
 */
function osc_set_current_user_locale($locale)
{
    if (!is_string($locale) || !(new \mindstellar\utility\Validate())->localeCode($locale)) {
        return;
    }

    // The cookie write goes when the cookie fallback is removed in a later phase.
    Cookie::write('oc_userLocale', $locale, time() + 86400);
    \mindstellar\language\RequestLocale::prefer($locale);
}

/**
 * Get the actual locale of the admin.
 *
 * You get the right locale code. If an admin is using the website in another language different of the default one, or
 * the admin uses the default one, you'll get it.
 *
 * @return string OSCLocale Code
 */
function osc_current_admin_locale()
{
    if (Session::getInstance()->_get('adminLocale') != '') {
        return Session::getInstance()->_get('adminLocale');
    }

    return osc_admin_language();
}

/**
 * The language of the screen being drawn: the admin's inside the admin, the visitor's elsewhere.
 *
 * @return string Locale code
 */
function osc_current_ui_locale(): string
{
    return (string)(defined('OC_ADMIN') && OC_ADMIN ? osc_current_admin_locale() : osc_current_user_locale());
}
