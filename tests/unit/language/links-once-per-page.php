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
 * Pins that language work happens once per page: after the first link, building more links
 * (current or another language, friendly URLs on or off) reads no language preference, decodes
 * no prefix map and does not redo the friendly and path-safe check; they only join strings.
 *
 * DB-free.  Usage:  php tests/unit/language/links-once-per-page.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;
use mindstellar\routing\CoreRoutes;

foreach (array(
    'rewrite_item_url'   => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_page_url'   => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'    => '{CATEGORIES}',
    'rewrite_search_url' => 'search',
    'rewrite_search_pattern' => 'pattern',
    'language'           => 'en_US',
) as $name => $value) {
    osc_set_preference($name, $value);
}
test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'es_ES' => array('p' => 'es', 'old' => array()),
    'en_GB' => array('p' => 'en-gb', 'old' => array()),
)));
Rewrite::newInstance()->addRoute('demo-page', 'demo/page', 'demo/page', 'demo/page.php');

/** The settings, counting which ones are read. */
$counted = new class (Preference::getInstance()) extends Preference {
    /** @var array<string,int> */
    public array $read = array();

    public function __construct(private readonly Preference $inner)
    {
    }

    public function get($key, $section = 'osclass')
    {
        $this->read[$key] = ($this->read[$key] ?? 0) + 1;

        return $this->inner->get($key, $section);
    }
};
/** Runs $fn with the counting settings in place. */
$counting = static function (callable $fn) use ($counted): mixed {
    $real = test_instance(Preference::class, $counted);
    try {
        return $fn();
    } finally {
        test_instance(Preference::class, $real);
    }
};

$cache = new ReflectionProperty(LanguagePrefixes::class, 'request');

$item  = array('pk_i_id' => 7, 's_title' => 'Blue bike', 'fk_i_category_id' => 1);
$build = static function (?string $other): array {
    global $item;
    $urls = array();
    for ($i = 0; $i < 40; $i++) {
        $urls[] = osc_item_url_from_item($item, (string) $other);
        $urls[] = osc_search_url(array('sPattern' => 'bike'));
        $urls[] = osc_route_url('demo-page');
        $urls[] = CoreRoutes::templateUrl('page', array('PAGE_ID' => 3, 'PAGE_SLUG' => 'about', 'PAGE_TITLE' => 'About'), (string) $other);
        $urls[] = osc_home_url((string) $other);
    }

    return $urls;
};

foreach (array(true, false) as $friendly) {
    $mode = $friendly ? 'friendly URLs' : 'plain URLs';
    osc_set_preference('rewriteEnabled', $friendly ? '1' : '0');
    foreach (array(null, 'es_ES') as $current) {
        harness_section($mode . ', current language ' . ($current ?? 'default'));
        test_locale($current);
        foreach (array(null, 'en_GB') as $other) {
            $build($other);
            $built         = $cache->getValue();
            $counted->read = array();
            $urls          = $counting(static fn (): array => $build($other));
            pin('200 links, one prefix map for the page', true, $cache->getValue() === $built);
            pin('no prefix map or default language read by links', array(0, 0), array(
                $counted->read[LanguagePrefixes::PREFERENCE] ?? 0,
                $counted->read['language'] ?? 0,
            ));
            pin('200 links built', 200, count($urls));
        }
    }
}

harness_section('localizedUrl alone');
osc_set_preference('rewriteEnabled', '1');
test_locale('es_ES');
CoreRoutes::localizedUrl('x');
$counted->read = array();
$counting(static function (): void {
    for ($i = 0; $i < 200; $i++) {
        CoreRoutes::localizedUrl('x/' . $i, $i % 2 ? 'en_GB' : '');
    }
});
pin('no friendly check, permalink read or prefix read per link', array(), $counted->read);

harness_section('a switch and back');
test_locale(null);
osc_set_preference('rewriteEnabled', '1');
$in = static fn (?string $code): string => $code === null
    ? osc_item_url_from_item(array('pk_i_id' => 7, 's_title' => 'Blue bike', 'fk_i_category_id' => 1))
    : RequestLocale::run($code, static fn (): string => osc_item_url_from_item(array('pk_i_id' => 7, 's_title' => 'Blue bike', 'fk_i_category_id' => 1)));
pin('default, es, gb, default again', array(
    'http://example.com/blue-bike_i7',
    'http://example.com/es/blue-bike_i7',
    'http://example.com/en-gb/blue-bike_i7',
    'http://example.com/blue-bike_i7',
), array($in(null), $in('es_ES'), $in('en_GB'), $in(null)));

harness_section('a change made mid-request is seen');
osc_set_preference('rewriteEnabled', '0');
pin('plain URLs after friendly were switched off', 'http://example.com/index.php?page=item&id=7&lang=es', RequestLocale::run('es_ES', static fn (): string => osc_item_url_from_item(array('pk_i_id' => 7, 's_title' => 'Blue bike', 'fk_i_category_id' => 1))));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array('es_ES' => array('p' => 'sp', 'old' => array('es')))));
pin('a renamed prefix', 'http://example.com/index.php?page=item&id=7&lang=sp', RequestLocale::run('es_ES', static fn (): string => osc_item_url_from_item(array('pk_i_id' => 7, 's_title' => 'Blue bike', 'fk_i_category_id' => 1))));

test_locale(null);

exit(harness_result());

/* file end: ./tests/unit/language/links-once-per-page.php */
