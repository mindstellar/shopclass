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

error_reporting(E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_PARSE);

define('ABS_PATH', dirname(dirname(__DIR__)) . '/');
define('LIB_PATH', ABS_PATH . 'oc-includes/');
define('CONTENT_PATH', ABS_PATH . 'oc-content/');
define('TRANSLATIONS_PATH', CONTENT_PATH . 'languages/');
define('OSC_INSTALLING', 1);
if (!is_file(LIB_PATH . 'vendor/autoload.php')) {
    http_response_code(503);
    die('Shopclass is not built yet. Run composer install and npm run build, or install from a release zip.');
}
require_once LIB_PATH . 'vendor/autoload.php';
mindstellar\logger\ErrorHandler::getInstance()->register();
// Helper load order mirrors the main bootstrap (oc-load.php) and is
// dependency-ordered: hDefines (osc_plugins_path et al.) before hPlugins, and
// hPlugins (the hook API) before hCache, which registers item-cache
// invalidation onto lifecycle hooks at load time. Getting this order wrong
// leaves the installer unable to render.
require_once LIB_PATH . 'osclass/helpers/hErrors.php';
require_once LIB_PATH . 'osclass/helpers/hDatabaseInfo.php';
require_once LIB_PATH . 'osclass/helpers/hDatabase.php';
require_once LIB_PATH . 'osclass/helpers/hKv.php';
if (extension_loaded('mysqli')) {
    require_once LIB_PATH . 'osclass/helpers/hPreference.php';
}
require_once LIB_PATH . 'osclass/helpers/hDefines.php';
require_once LIB_PATH . 'osclass/helpers/hLocale.php';
require_once LIB_PATH . 'osclass/helpers/hSearch.php';
require_once LIB_PATH . 'osclass/helpers/hUtils.php';
require_once LIB_PATH . 'osclass/helpers/hTranslations.php';
require_once LIB_PATH . 'osclass/helpers/hSanitize.php';
// Path constants (PLUGINS_PATH, THEMES_PATH, ...) must exist before hPlugins/
// hCache: registering a hook resolves osc_plugins_path(), which reads
// PLUGINS_PATH. default-constants.php only defines guarded constants from
// CONTENT_PATH and calls no helper, so it is safe this early.
require_once LIB_PATH . 'osclass/default-constants.php';
require_once LIB_PATH . 'osclass/helpers/hPlugins.php';
require_once LIB_PATH . 'osclass/helpers/hCache.php';
require_once LIB_PATH . 'osclass/install-functions.php';
require_once LIB_PATH . 'osclass/utils.php';
require_once LIB_PATH . 'osclass/locales.php';
define('WEB_PATH', osc_get_absolute_url());
Params::init();
Session::getInstance()->session_start();

$step = Params::getParamInt('step');
if ($step < 1) {
    $step = 1;
}

$locales = osc_listLocales();
// Languages the installer can offer: the ones already bundled, plus the ones the i18n
// repository publishes for download. The index is read from that repository and not from
// the location catalog — those are unrelated documents, and reading the latter as this
// one offered the installer a list of countries to pick a language from.
//
// The published index is a list of locale objects; every reader here wants it keyed by
// code, so it is reshaped once rather than searched at each use.
$jsonLocales = array();
foreach ($locales as $localeCode => $localeInfo) {
    $jsonLocales[$localeCode] = $localeInfo['name'] ?? $localeCode;
}

$publishedLocales = array_filter(mindstellar\language\LanguageService::published() ?? array(), static fn (array $entry): bool => !$entry['blocked']);
foreach ($publishedLocales as $code => $publishedLocale) {
    $jsonLocales[$code] = (string) ($publishedLocale['name'] ?? $code);
}
asort($jsonLocales);
$install_locale = Params::getParamString('install_locale');

if (Params::getParamString('install_locale') && !(strlen($install_locale) > 5)) {
    Session::getInstance()->_set('userLocale', Params::getParamString('install_locale'));
    Session::getInstance()->_set('adminLocale', Params::getParamString('install_locale'));
}

if (
    Session::getInstance()->_get('adminLocale')
    && array_key_exists(Session::getInstance()->_get('adminLocale'), $locales)
) {
    $current_locale = Session::getInstance()->_get('adminLocale');
} elseif (isset($locales['en_US'])) {
    $current_locale = 'en_US';
} elseif (key($locales)) {
    $current_locale = key($locales);
} else {
    $current_locale = 'en_US';
}
Session::getInstance()->_set('userLocale', $current_locale);
Session::getInstance()->_set('adminLocale', $current_locale);

Translation::getInstance(true);

// Installer nonce for this session, embedded into every form and the test-db
// request. Created here so it exists for both the rendered pages and the guards.
$install_nonce = install_nonce();

$already_installed = is_osclass_installed();
// A site whose database is down must not offer the installer to whoever visits.
$db_unreachable = !$already_installed && install_database_unreachable();
if ($db_unreachable) {
    http_response_code(503);
}

// AJAX: test the database settings entered on step 2 without committing to them.
// Answered as JSON and handled before any HTML is produced. Guarded by the
// installer nonce (osc_csrf_check() cannot work yet — no preferences exist).
if (!$already_installed && !$db_unreachable && Params::getParam('action') === 'test_db') {
    header('Content-Type: application/json; charset=utf-8');
    if (!install_nonce_check()) {
        echo json_encode(array(
            'ok'      => false,
            'level'   => 'error',
            'message' => __('Your session expired. Reload the page and try again.'),
            'field'   => null,
        ));
        exit;
    }
    echo json_encode(install_test_db_connection());
    exit;
}

// Already installed: render the calm "already installed" card, never the form.
if ($already_installed || $db_unreachable) {
    include_once LIB_PATH . 'osclass/installer/gui/install.php';
    exit;
}

switch ($step) {
    case 1:
        $requirements = get_requirements();
        $error        = !requirements_met($requirements);
        if (
            $error === false && $install_locale && !array_key_exists($install_locale, $locales)
            && isset($publishedLocales[$install_locale])
        ) {
            mindstellar\language\LanguageService::downloadFiles($install_locale, null, (string) ($publishedLocales[$install_locale]['path'] ?? ''));
            header('Location: ?' . http_build_query(array('step' => 1, 'install_locale' => $install_locale)));
            die;
        }
        break;
    case 2:
        if (Params::getParam('save_stats') == '1' || isset($_COOKIE['osclass_save_stats'])) {
            setcookie('osclass_save_stats', '1', time() + (24 * 60 * 60));
        } else {
            setcookie('osclass_save_stats', '0', time() + (24 * 60 * 60));
        }

        if (isset($_COOKIE['osclass_ping_engines'])) {
            setcookie('osclass_ping_engines', '1', time() + (24 * 60 * 60));
        }

        break;
    case 3:
        if (Params::getParam('dbname') != '') {
            if (!install_nonce_check()) {
                $error = array('error' => __('Your session expired — please submit the form again.'));
            } else {
                $error = oc_install();
            }
        }
        if (!isset($error['error']) && Session::getInstance()->_get('install_db_done')) {
            $shop_offer = mindstellar\install\ShopSetup::probe()->offer();
        }
        break;
    case 4:
        $site_choice_saved = install_nonce_check() && Session::getInstance()->_get('install_db_done');
        if ($site_choice_saved) {
            install_save_site_choice(mindstellar\install\ShopSetup::fromCache()->offer());
        }
        break;
    case 5:
        $password = Params::getParam('password', false, false);
        $error    = trim(Params::getParamString('result'));
        if (install_nonce_check() && Session::getInstance()->_get('install_db_done')) {
            install_discard_sample_photos();
            install_record_lost_steps(Params::getParamArray('lost'));
        }
        break;
    default:
        break;
}
include_once LIB_PATH . 'osclass/installer/gui/install.php';
