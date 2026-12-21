<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * FormParts and the shared theme-or-Modern step (AdminThemes::partPath).
 *
 * DB-free.  Usage:  php tests/unit/admin/admin-form-parts.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

use mindstellar\admin\FormParts;
use mindstellar\admin\LoginParts;
use mindstellar\admin\NoticeParts;

$suffix = substr(md5((string) getmypid()), 0, 8);
$theme  = 'zz-form-parts-' . $suffix;
$base   = osc_admin_base_path() . 'themes/';
$real   = realpath($base) . '/';
$mine   = $real . $theme . '/';
$modern = $base . 'modern/';

register_shutdown_function(static function () use ($real, $theme): void {
    test_remove_dir($real . $theme);
});

mkdir($mine . 'form/field', 0777, true);
mkdir($mine . 'parts', 0777, true);
file_put_contents($mine . 'form/field/text.php', '<?php echo "TEXT:" . $field["id"] . "|" . implode(",", array_keys(get_defined_vars()));');
file_put_contents($mine . 'form/field/boom.php', '<?php ob_start(); echo "x"; throw new RuntimeException("boom");');
file_put_contents($mine . 'form/page.php', '<?php echo "PAGE:" . $form["page_id"] . "|" . implode(",", array_keys(get_defined_vars()));');
file_put_contents($mine . 'parts/notices-panel.php', 'MINE');

function use_theme(string $name): void
{
    osc_set_preference('admin_theme', $name);
    AdminThemes::getInstance()->setCurrentTheme($name);
}

harness_section('partPath');
use_theme($theme);
pin('a theme file wins', $base . $theme . '/' . 'form/field/text.php', AdminThemes::partPath('form/field/text.php'));
pin('a file the theme lacks comes from Modern', $modern . 'parts/notices-band.php', AdminThemes::partPath('parts/notices-band.php'));
pin('a file nobody has is null', null, AdminThemes::partPath('form/zz-none.php'));
pin('fallbackPath is Modern', $modern, AdminThemes::fallbackPath());
pin('a path with .. is refused', null, AdminThemes::partPath('../modern/parts/notices-band.php'));
use_theme('../modern');
pin('a theme name with .. gives Modern', $modern . 'parts/notices-band.php', AdminThemes::partPath('parts/notices-band.php'));
use_theme('zz-no-such-theme');
pin('an unknown theme gives Modern', $modern . 'parts/notices-band.php', AdminThemes::partPath('parts/notices-band.php'));

harness_section('FormParts paths');
use_theme($theme);
pin('a theme part is used', $base . $theme . '/' . 'form/field/text.php', FormParts::path('form/field/text.php'));
pin('email maps to text.php', 'form/field/text.php', FormParts::fieldPart('email'));
pin('url maps to text.php', 'form/field/text.php', FormParts::fieldPart('url'));
pin('tel maps to text.php', 'form/field/text.php', FormParts::fieldPart('tel'));
pin('category_modes has a dash', 'form/field/category-modes.php', FormParts::fieldPart('category_modes'));
pin('number', 'form/field/number.php', FormParts::fieldPart('number'));
check('every kind maps to a form/field file', count(array_filter(array_keys(FormParts::KINDS), static fn ($k) => str_starts_with(FormParts::fieldPart($k), 'form/field/'))) === 16);
$threw = false;
try {
    FormParts::fieldPart('nope');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check('an unknown kind throws', $threw);
$threw = false;
try {
    FormParts::path('form/zz-none.php');
} catch (LogicException $e) {
    $threw = true;
}
check('a part neither theme has throws', $threw);
$modernRow = is_file($modern . FormParts::ROW);
check('Modern has the row part', $modernRow);
pin('a part the theme lacks comes from Modern', $modern . FormParts::ROW, FormParts::path(FormParts::ROW));
use_theme('../modern');
$threw = false;
try {
    FormParts::path('form/field/text.php');
    $got = FormParts::path('form/field/text.php');
} catch (LogicException $e) {
    $threw = true;
    $got = '';
}
check('a theme name with .. does not reach outside', $threw || $got === $modern . 'form/field/text.php');

harness_section('FormParts render');
use_theme($theme);
pin('a part sees only its own variable', 'TEXT:field-a|field', FormParts::render('form/field/text.php', array('id' => 'field-a')));
pin('the page part reads $form', 'PAGE:p1|form', FormParts::render(FormParts::PAGE, array('page_id' => 'p1')));
$level = ob_get_level();
$threw = false;
try {
    FormParts::render('form/field/boom.php', array());
} catch (RuntimeException $e) {
    $threw = true;
}
check('a throwing part rethrows', $threw);
pin('a throwing part leaves no open buffer', $level, ob_get_level());

harness_section('NoticeParts and LoginParts');
use_theme($theme);
pin('a theme notices-panel wins', 'MINE', NoticeParts::render(NoticeParts::PANEL));
use_theme('modern');
check('Modern gives its own panel', NoticeParts::render(NoticeParts::PANEL) !== 'MINE');
osc_set_preference('admin_theme', $theme);
pin('a partial login set gives Modern', $modern, LoginParts::dir());

exit(harness_result());
