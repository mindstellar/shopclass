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
 * A listing or static page asked for with ?lang= is shown in that language because the URL
 * decided it. The controllers neither write nor poke the language cookie.
 *
 * Usage:  php tests/models/language/page-language-from-url.php
 *         php tests/run-models.php page-language-from-url
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

if (api_admin_isolated(__FILE__)) {
    return;
}

ob_start();
$admin = api_admin_boot('osc_models_page_language_from_url');
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

seed_locale($admin);
seed_locale($admin, 'es_ES', 'Spanish');
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$owner = seed_user($admin, 'olga', 'olga@example.test');
$item  = seed_item($admin, seed_category($admin), $owner, 'Blue bike');
$page  = seed_page($admin, 'about', 'About us');
osc_set_preference('language', 'en_US');
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'en_US' => array('p' => '', 'old' => array()),
    'es_ES' => array('p' => 'es', 'old' => array()),
)));
View::getInstance()->_erase('locales');

/** The real listing controller with the template only named. */
final class LangItem extends CWebItem
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/** The real page controller with the template only named. */
final class LangPage extends CWebPage
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/**
 * One GET through RequestLocale and a controller, as oc-load.php runs them.
 *
 * @return array{locale: string, cookie: array<mixed>, view: ?string}
 */
function page_language_visit(callable $controller, array $get): array
{
    $_COOKIE         = array();
    $GLOBALS['view'] = null;
    test_public_request(static function () use ($controller): void {
        RequestLocale::init();
        $controller()->doModel();
    }, $get);

    return array('locale' => osc_current_user_locale(), 'cookie' => $_COOKIE, 'view' => $GLOBALS['view']);
}

harness_section('a listing');
$r = page_language_visit(static fn () => new LangItem(), array('page' => 'item', 'id' => (string) $item, 'lang' => 'es'));
pin('?lang=es shows it in Spanish, with no cookie', array('es_ES', array(), 'item.php'), array($r['locale'], $r['cookie'], $r['view']));
$r = page_language_visit(static fn () => new LangItem(), array('page' => 'item', 'id' => (string) $item, 'lang' => 'es_ES'));
pin('the old ?lang=es_ES too', array('es_ES', array()), array($r['locale'], $r['cookie']));
$r = page_language_visit(static fn () => new LangItem(), array('page' => 'item', 'id' => (string) $item));
pin('no language in the URL is the default', array('en_US', array()), array($r['locale'], $r['cookie']));

harness_section('a static page');
$r = page_language_visit(static fn () => new LangPage(), array('page' => 'page', 'id' => (string) $page, 'lang' => 'es_ES'));
pin('?lang=es_ES shows it in Spanish, with no cookie', array('es_ES', array(), 'page.php'), array($r['locale'], $r['cookie'], $r['view']));
check('its canonical is the Spanish page', str_contains((string) View::getInstance()->_get('canonical'), 'es_ES'));

$result = harness_result();
ob_end_flush();
exit($result);
