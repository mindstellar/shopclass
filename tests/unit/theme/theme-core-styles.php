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
 * Pins the 'core-styles' theme support: core prints its fallback page sheet and the
 * comments sheet unless the theme opts out, and its standalone page stays styled.
 *
 * Both sheets print once per request, so each case runs in its own PHP process
 * against a scratch root whose content partials are fixtures.
 *
 * DB-free. Usage:  php tests/unit/theme/theme-core-styles.php
 */

require_once __DIR__ . '/../../lib/boot.php';

if (($argv[1] ?? '') === '--case') {
    [$theme, $optOut, $what] = explode(':', (string) $argv[2]);
    // Two themes in the temporary site: one with page chrome, one with none.
    foreach (array('chrome', 'bare') as $name) {
        mkdir(osc_themes_path() . $name);
        file_put_contents(osc_themes_path() . $name . '/index.php', "<?php\n/*\nTheme Name: $name\n*/\n");
    }
    file_put_contents(osc_themes_path() . 'chrome/header.php', '<head><?php osc_run_hook("header"); ?></head><body>');
    file_put_contents(osc_themes_path() . 'chrome/footer.php', '</body>');
    file_put_contents(ABS_PATH . 'partial.php', '<p>partial</p>');
    test_instance(WebThemes::class, null);
    WebThemes::getInstance()->setCurrentTheme($theme);
    if ($optOut === 'out') {
        osc_add_theme_support('core-styles', false);
    }
    if ($what === 'page') {
        osc_gui_view('', ABS_PATH . 'partial.php', array('heading' => 'Alerts'));
    } else {
        osc_set_preference('enabled_comments', '1');
        View::getInstance()->_exportVariableToView('comments', array());
        osc_show_item_comments();
    }
    exit(0);
}

require_once __DIR__ . '/../../lib/harness.php';

$run = static function (string $case): string {
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --case ' . escapeshellarg($case) . ' 2>&1');
};
$pageSheet     = '@layer shopclass';
$commentsSheet = ':where(.oe-comments)';

harness_section('a theme that declares nothing keeps core styles');
$out = $run('chrome:default:page');
check('the fallback page renders inside the chrome', str_contains($out, '<p>partial</p>'), $out);
pin('the page sheet prints once', 1, substr_count($out, $pageSheet));
$out = $run('chrome:default:comments');
check('the comments sheet prints', str_contains($out, $commentsSheet), $out);
check('...before the block', strpos($out, $commentsSheet) < strpos($out, 'class="oe-comments"'));

harness_section('a theme that opts out gets neither sheet');
$out = $run('chrome:out:page');
check('the fallback page still renders', str_contains($out, '<p>partial</p>'), $out);
check('without the page sheet', !str_contains($out, $pageSheet));
$out = $run('chrome:out:comments');
check('the comments block still renders', str_contains($out, 'class="oe-comments"'), $out);
check('without the comments sheet', !str_contains($out, $commentsSheet));

harness_section('the standalone page keeps its styles');
$out = $run('bare:out:page');
check('a theme with no chrome gets core\'s own page', str_contains($out, '<!doctype html>'), $out);
check('styled even though the theme opted out', str_contains($out, $pageSheet));

harness_section('ThemeSupports::has()');
$supports = \mindstellar\theme\ThemeSupports::getInstance();
check('false for an undeclared feature', !$supports->has('core-styles'));
$supports->add('core-styles', false);
check('true for a feature declared false, which get() cannot tell apart', $supports->has('core-styles'));
$supports->reset();

harness_section('Old billing class names keep their style');
$fallbackSheet = (string) file_get_contents(dirname(__DIR__, 3) . '/oc-includes/osclass/gui/page-style.php');
foreach (array('oe-panel' => 'oe-bill-card', 'oe-btn--primary' => 'oe-bill-btn', 'oe-empty' => 'oe-bill-empty', 'oe-pager' => 'oe-bill-pager', 'oe-num' => 'oe-bill-num') as $shared => $old) {
    check(".{$old} sits beside .{$shared} in core's fallback sheet", preg_match('/\\.' . preg_quote($shared, '/') . '\\b[^{]*\\.' . preg_quote($old, '/') . '\\b[^{]*\\{/', $fallbackSheet) === 1);
}

exit(harness_result());
