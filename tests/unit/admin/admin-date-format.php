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
 * Pure functions: osc_date_format()/osc_time_format()/osc_apply_filter() are stubbed,
 * osc_format_date() and the two under test run for real.
 *   php tests/unit/admin/admin-date-format.php
 */

$GLOBALS['adminDateFilter'] = null;
$GLOBALS['dateFormat']      = 'F j, Y';
$GLOBALS['timeFormat']      = 'g:i a';

function osc_date_format()
{
    return $GLOBALS['dateFormat'];
}
function osc_time_format()
{
    return $GLOBALS['timeFormat'];
}
function osc_apply_filter($hook, $content, ...$args)
{
    if ($hook === 'admin_date_format' && $GLOBALS['adminDateFilter'] !== null) {
        return $GLOBALS['adminDateFilter'];
    }

    return $content;
}
$GLOBALS['locale']  = 'en_US';
function osc_current_user_locale()
{
    return $GLOBALS['locale'];
}
function osc_current_admin_locale()
{
    return $GLOBALS['locale'];
}
function osc_current_ui_locale(): string
{
    return $GLOBALS['locale'];
}
$GLOBALS['tr']      = array();
$GLOBALS['trCalls'] = 0;
function __($key, $domain = 'core')
{
    $GLOBALS['trCalls']++;

    return $GLOBALS['tr'][$key] ?? $key;
}
require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../../oc-includes/osclass/helpers/hSanitize.php';
// After hSanitize.php, so its real osc_esc_html() is not shadowed by stubs.php's.
require_once __DIR__ . '/../../lib/stubs.php';
require_once __DIR__ . '/../../../oc-includes/osclass/helpers/hUtils.php';
require_once __DIR__ . '/../../lib/harness.php';

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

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

$GLOBALS['adminDateFilter'] = 'd/m/Y H:i';
pin('a plugin can change the compact format', 'd/m/Y H:i', osc_admin_date_format());
check(
    'the override reaches osc_admin_date()',
    strpos(osc_admin_date($dt), '>14/09/2026 06:14<') !== false,
    osc_admin_date($dt)
);
$GLOBALS['adminDateFilter'] = null;

harness_section('escaping');

// A literal quote in the site's date format (date() passes non-letters through as-is)
// must not break out of the title attribute.
$GLOBALS['dateFormat'] = '"Y-m-d"';
$GLOBALS['timeFormat'] = 'H:i';
check(
    'a quote in the long title is escaped',
    strpos(osc_admin_date($dt), 'title="&quot;2026-09-14&quot; 06:14"') !== false,
    osc_admin_date($dt)
);
$GLOBALS['dateFormat'] = 'F j, Y';
$GLOBALS['timeFormat'] = 'g:i a';

harness_section('osc_format_date names');

pin('English names', 'Monday, September 14', osc_format_date('2026-09-14 06:14:00', 'l, F j'));
$GLOBALS['trCalls'] = 0;
osc_format_date('2026-09-15 06:14:00', 'l, F j');
check('a second date in the same language does not translate every name again', $GLOBALS['trCalls'] <= 3,
    $GLOBALS['trCalls'] . ' calls');
foreach (array('D, d M Y g:i a', 'l \\t\\h\\e jS \\o\\f F Y h:i:s A', 'Y-m-d H:i', 'M', 'a A \\M\\a\\y') as $fmt) {
    pin('in English "' . $fmt . '" matches date()', date($fmt, strtotime('2026-05-03 18:07:09')), osc_format_date('2026-05-03 18:07:09', $fmt));
}
$GLOBALS['tr'] = array('Monday' => 'Maandag');
$GLOBALS['locale'] = 'nl_NL';
pin('another language whose sample words match still gets its own names', 'Maandag, September 14',
    osc_format_date('2026-09-14 06:14:00', 'l, F j'));
$GLOBALS['locale'] = 'en_US';
$GLOBALS['tr'] = array('January' => 'Januar', 'September' => 'September', 'Monday' => 'Montag', 'Mon' => 'Mo');
pin('a language switch in the same request uses the new names', 'Montag, September 14',
    osc_format_date('2026-09-14 06:14:00', 'l, F j'));
$GLOBALS['locale'] = 'de_AT';
$GLOBALS['tr'] = array('January' => 'Jänner', 'October' => 'Oktober', 'Oct' => 'Okt', 'Thursday' => 'Donnerstag',
    'Thu' => 'Do', 'PM' => 'NM', 'pm' => 'nm');
pin('each name letter is translated: l D F M A a', 'Donnerstag Do Oktober Okt NM nm',
    osc_format_date('2026-10-15 18:07:00', 'l D F M A a'));

exit(harness_result());

/* file end: ./tests/unit/admin/admin-date-format.php */
