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
 * osc_admin_date() / osc_admin_date_format() — the compact date shown in admin list
 * tables, with the site's long format kept on hover and for screen readers.
 *
 * The settings, the language and a translation through the gettext filter are the real ones.
 *   php tests/unit/admin/admin-date-format.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$translated = array();
$asked      = 0;
osc_add_filter('gettext', static function ($text) use (&$translated, &$asked) {
    $asked++;

    return $translated[$text] ?? $text;
});

harness_section('format');

pin('date-time format is Y-m-d H:i', 'Y-m-d H:i', osc_admin_date_format());
pin('date-only format is Y-m-d', 'Y-m-d', osc_admin_date_format(true));

$dt = '2026-09-14 06:14:00';

pin(
    'date-time cell',
    '<time datetime="2026-09-14T06:14" title="September 14, 2026 6:14 am">2026-09-14 06:14</time>',
    osc_admin_date($dt)
);
pin(
    'date-only cell',
    '<time datetime="2026-09-14" title="September 14, 2026 6:14 am">2026-09-14</time>',
    osc_admin_date($dt, true)
);
pin('empty date renders nothing', '', osc_admin_date(''));

harness_section('filter override');

$format = static fn () => 'd/m/Y H:i';
osc_add_filter('admin_date_format', $format);
pin('a plugin can change the compact format', 'd/m/Y H:i', osc_admin_date_format());
check(
    'the override reaches osc_admin_date()',
    strpos(osc_admin_date($dt), '>14/09/2026 06:14<') !== false,
    osc_admin_date($dt)
);
osc_remove_filter('admin_date_format', $format);
pin('and without it the format is the old one', 'Y-m-d H:i', osc_admin_date_format());

harness_section('escaping');

// A literal quote in the site's date format (date() passes non-letters through as-is)
// must not break out of the title attribute.
osc_set_preference('dateFormat', '"Y-m-d"');
osc_set_preference('timeFormat', 'H:i');
check(
    'a quote in the long title is escaped',
    strpos(osc_admin_date($dt), 'title="&quot;2026-09-14&quot; 06:14"') !== false,
    osc_admin_date($dt)
);
osc_set_preference('dateFormat', 'F j, Y');
osc_set_preference('timeFormat', 'g:i a');

harness_section('osc_format_date names');

pin('English names', 'Monday, September 14', osc_format_date('2026-09-14 06:14:00', 'l, F j'));
$asked = 0;
osc_format_date('2026-09-15 06:14:00', 'l, F j');
check('a second date in the same language does not translate every name again', $asked > 0 && $asked <= 3,
    $asked . ' calls');
foreach (array('D, d M Y g:i a', 'l \\t\\h\\e jS \\o\\f F Y h:i:s A', 'Y-m-d H:i', 'M', 'a A \\M\\a\\y') as $fmt) {
    pin('in English "' . $fmt . '" matches date()', date($fmt, strtotime('2026-05-03 18:07:09')), osc_format_date('2026-05-03 18:07:09', $fmt));
}
$translated = array('Monday' => 'Maandag');
Session::getInstance()->_setEphemeral('adminLocale', 'nl_NL');
pin('another language whose sample words match still gets its own names', 'Maandag, September 14',
    osc_format_date('2026-09-14 06:14:00', 'l, F j'));
Session::getInstance()->_setEphemeral('adminLocale', 'en_US');
$translated = array('January' => 'Januar', 'September' => 'September', 'Monday' => 'Montag', 'Mon' => 'Mo');
pin('a language switch in the same request uses the new names', 'Montag, September 14',
    osc_format_date('2026-09-14 06:14:00', 'l, F j'));
Session::getInstance()->_setEphemeral('adminLocale', 'de_AT');
$translated = array('January' => 'Jänner', 'October' => 'Oktober', 'Oct' => 'Okt', 'Thursday' => 'Donnerstag',
    'Thu' => 'Do', 'PM' => 'NM', 'pm' => 'nm');
pin('each name letter is translated: l D F M A a', 'Donnerstag Do Oktober Okt NM nm',
    osc_format_date('2026-10-15 18:07:00', 'l D F M A a'));

exit(harness_result());

/* file end: ./tests/unit/admin/admin-date-format.php */
