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
 * Core front-end templates keep the page language: a form that posts to the bare index.php
 * prints the hidden lang field, and no link points home with osc_base_url().
 *
 * DB-free.  Usage: php tests/unit/rules/front-forms-keep-language.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';

/**
 * The 1-based lines of the forms in $src that post to osc_base_url() without the lang field.
 *
 * @return int[]
 */
function forms_without_language(string $src): array
{
    $lines  = array();
    $offset = 0;
    while (($start = strpos($src, '<form', $offset)) !== false) {
        $end    = strpos($src, '</form>', $start);
        $body   = substr($src, $start, $end === false ? null : $end - $start);
        $action = preg_match('/action="([^"]*)"/', $body, $m) === 1 ? $m[1] : '';
        $offset = $start + 5;
        if (str_contains($action, 'osc_base_url(') && !str_contains($body, 'RequestLocale::formField()')) {
            $lines[] = substr_count($src, "\n", 0, $start) + 1;
        }
    }

    return $lines;
}

/**
 * The 1-based lines of $src that use osc_base_url() as a link.
 *
 * @return int[]
 */
function home_links_without_language(string $src): array
{
    preg_match_all("/(?:href=\"<\\?php echo osc_esc_html\\(|'href'\\s*=>\\s*)osc_base_url\\(\\)/", $src, $m, PREG_OFFSET_CAPTURE);

    return array_map(static fn (array $hit): int => substr_count($src, "\n", 0, $hit[1]) + 1, $m[0]);
}

harness_section('The scan');

$form = '<form action="<?php echo osc_esc_html(osc_base_url(true)); ?>" method="post">';
pin('catches a form with no field', array(1), forms_without_language($form . '</form>'));
pin('reads the action after the method', array(1), forms_without_language('<form method="post" action="<?php echo osc_esc_html(osc_base_url(true)); ?>"></form>'));
pin('lets the field through', array(), forms_without_language($form . '<?php echo \mindstellar\language\RequestLocale::formField(); ?></form>'));
pin('lets a localized action through', array(), forms_without_language('<form action="<?php echo osc_esc_html(osc_contact_url()); ?>" method="post"></form>'));
pin('catches an href', array(1), home_links_without_language('<a href="<?php echo osc_esc_html(osc_base_url()); ?>">'));
pin('catches a button href', array(2), home_links_without_language("x\narray('href' => osc_base_url(),"));
pin('lets osc_home_url() through', array(), home_links_without_language('<a href="<?php echo osc_esc_html(osc_home_url()); ?>">'));

harness_section('Core templates');

$files = array();
$it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABS_PATH . 'oc-includes/osclass/gui', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() === 'php') {
        $files[] = $file->getPathname();
    }
}
$forms = array();
$links = array();
foreach ($files as $path) {
    $src  = (string) file_get_contents($path);
    $name = substr($path, strlen(ABS_PATH));
    foreach (forms_without_language($src) as $line) {
        $forms[] = $name . ':' . $line;
    }
    foreach (home_links_without_language($src) as $line) {
        $links[] = $name . ':' . $line;
    }
}
check('the scan reads the templates', count($files) > 50, (string) count($files));
pin('every form to index.php keeps the language', array(), $forms);
pin('no home link drops the language', array(), $links);

exit(harness_result());
