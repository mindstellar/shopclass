<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Language packs are judged on `requires` / `requires_php` as plugins are, and a locale_list.json
 * entry's `versions` gives each site the newest build that fits it.
 *
 * Usage: php tests/unit/language/language-pack-compat.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OSCLASS_VERSION', '7.1.0.rc2');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stubs.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hUtils.php';

use mindstellar\language\LanguageService;

$list = json_encode(array(
    array('locale_code' => 'aa_AA', 'name' => 'Plain', 'version' => '1.0.0'),
    array('locale_code' => 'bb_BB', 'name' => 'Future', 'version' => '1.0.0', 'requires' => '9.0.0'),
    array('locale_code' => 'cc_CC', 'name' => 'Split', 'version' => '1.0.5', 'versions' => array(
        array('version' => '2.0.0', 'requires' => '7.1.0', 'path' => 'src/7.1/translations/cc_CC/'),
        array('version' => '1.5.0', 'requires' => '7.0.0', 'requires_php' => '8.0'),
        array('version' => '3.0.0', 'requires' => '7.2.0'),
    )),
    array('locale_code' => 'dd_DD', 'name' => 'Php', 'version' => '1.0.0', 'requires_php' => '99.0'),
));
$fetch = static fn (string $url) => str_ends_with($url, 'locale_list.json') ? $list : false;

harness_section('a pack that does not fit');

$on71 = LanguageService::published($fetch, '7.1.0', '8.3.0');
pin('...is marked blocked with the plugin reason', array(true, 'Requires Shopclass 9.0.0 or newer (you have 7.1.0).'), array($on71['bb_BB']['blocked'], $on71['bb_BB']['reason']));
pin('...and a PHP floor too', 'Requires PHP 99.0 (you have 8.3.0).', $on71['dd_DD']['reason']);
$service = (new ReflectionClass(LanguageService::class))->newInstanceWithoutConstructor();
$asked   = array();
$result  = $service->importPublished('bb_BB', $on71['bb_BB'], static function (string $url) use (&$asked) {
    $asked[] = $url;

    return false;
});
pin('the server refuses to import it, before any fetch', array(false, 'Requires Shopclass 9.0.0 or newer (you have 7.1.0.rc2).', array()), array($result['saved'], $result['refused'], $asked));
pin('an unsafe path is refused too', false, $service->importPublished('aa_AA', array('path' => '../../etc') + $on71['aa_AA'], $fetch)['saved']);
pin('a pack with no fields is allowed', array(false, ''), array($on71['aa_AA']['blocked'], $on71['aa_AA']['reason']));
pin('a locale.json with no fields has no refusal', null, LanguageService::refusal(array('version' => '1.0.0'), '7.0.0', '8.0.0'));

harness_section('versions');

pin('7.1 gets the newest item that fits, with its own path', array('2.0.0', 'src/7.1/translations/cc_CC/', false), array($on71['cc_CC']['version'], $on71['cc_CC']['path'], $on71['cc_CC']['blocked']));
pin('...and keeps the plain entry\'s name and code', array('Split', 'cc_CC'), array($on71['cc_CC']['name'], $on71['cc_CC']['locale_code']));
$on70 = LanguageService::published($fetch, '7.0.23', '8.0.30');
pin('7.0 gets the 7.0 item', array('1.5.0', false), array($on70['cc_CC']['version'], isset($on70['cc_CC']['path'])));
pin('6.4 falls back to the plain entry', '1.0.5', LanguageService::published($fetch, '6.4.9', '8.0.30')['cc_CC']['version']);
pin('an rc core counts as its release', array('2.0.0', false), array(
    LanguageService::published($fetch, '7.1.0.rc3', '8.3.0')['cc_CC']['version'],
    LanguageService::published($fetch, '9.0.0.rc1', '8.3.0')['bb_BB']['blocked'],
));
pin('the plain entry stays a candidate when it is the newest that fits', '1.2.0', LanguageService::resolve(array(
    'locale_code' => 'ee_EE', 'version' => '1.2.0', 'versions' => array(array('version' => '1.1.0'), array('version' => '5.0.0', 'requires' => '9.0.0')),
), '7.1.0', '8.3.0')['version']);

exit(harness_result());
