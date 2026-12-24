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
 * The admin header a screen declares with osc_admin_page(): with a 'heading' it draws one
 * title row (the h1, then buttons, then icon actions), without one it keeps the section h1.
 * A later level-2 osc_admin_page_head() does not draw a second title, and the top bar shows
 * the "Section › Page" path.
 *
 * Usage:  php tests/unit/admin/admin-page-header.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';

test_sign_in_admin(1);
$_SERVER['QUERY_STRING'] = 'page=pages';
$_GET                    = array('page' => 'pages');
Params::init();
AdminMenu::getInstance()->add_menu('Pages', osc_admin_base_url(true) . '?page=pages', 'pages', 'administrator');
AdminMenu::getInstance()->add_submenu('pages', 'Manage pages', osc_admin_base_url(true) . '?page=pages', 'pages_manage', 'administrator');

function render(callable $fn): string
{
    ob_start();
    $fn();

    return (string)ob_get_clean();
}

$add = array('icon' => 'bi-plus-circle-fill', 'url' => 'http://localhost/add', 'title' => 'Create page');

// The header title is recorded once per request, so the screen with no heading goes first.
harness_section('no heading');
AdminThemes::getInstance()->declare(array('features' => array('empty-headings')));
$untitled = render(static fn () => osc_admin_empty(array('title' => 'No pages')));
check('the empty heading is an h3 without an h1 title row', str_contains($untitled, '<h3 class="osc-empty-title">No pages</h3>'), $untitled);
AdminThemes::getInstance()->declare(array());
$old = render(static fn () => osc_admin_page_header('Pages', array('actions' => array($add), 'help' => true)));
check('the section is the h1', (bool)preg_match('~<h1>Pages\s*<a~', $old), $old);
check('...with the icon actions inside it, help last', preg_match('~Create page.*bi-question-circle.*</a>\s*</h1>~s', $old) === 1, $old);
check('...and no title row', !str_contains($old, 'page-head'), $old);
check('a level-2 page head still draws the page title', str_contains(render(static fn () => osc_admin_page_head('Manage pages')), '<h2 class="render-title osc-page-title">Manage pages</h2>'));

osc_admin_page(array('section' => 'Pages'));
$crumb = render(static fn () => osc_admin_breadcrumb());
check('with no heading the path is only the section', str_contains($crumb, '<a href="http://localhost/oc-admin/index.php?page=pages">Pages</a>') && !str_contains($crumb, 'aria-current'), $crumb);

harness_section('declared heading');
// The next screen is another request: forget what the first one hooked.
foreach (Plugins::callbacks('admin_page_header') as $callback) {
    osc_remove_hook('admin_page_header', $callback);
}
osc_admin_page(array(
    'section'      => 'Pages',
    'heading'      => static fn () => 'Manage pages',
    'buttons'      => array(array('label' => 'Export', 'url' => 'http://localhost/export')),
    'buttons_html' => static function () {
        echo '<span class="seg">Toggle</span>';
    },
    'actions'      => array($add),
    'help'         => 'Help text',
));
$row = render(static fn () => osc_run_hook('admin_page_header'));
check('one h1, the page title', substr_count($row, '<h1') === 1 && str_contains($row, '<h1 class="render-title osc-page-title">Manage pages</h1>'), $row);
check('the section name is not printed', !str_contains($row, '>Pages<'), $row);
check('the title sits in a title row', (bool)preg_match('~<div class="page-head">\s*<h1~', $row), $row);
$order = array(strpos($row, 'Export'), strpos($row, 'class="seg"'), strpos($row, 'Create page'), strpos($row, 'bi-question-circle'));
check('buttons, then the custom control, then icon actions, help last', $order === array_values(array_filter($order)) && $order[0] < $order[1] && $order[1] < $order[2] && $order[2] < $order[3], json_encode($order));
check('the icon actions keep their look', str_contains($row, 'class="osc-head-action osc-head-add"') && str_contains($row, 'class="osc-head-action bi bi-question-circle"'), $row);
check('the header recorded the title', osc_admin_header_title() === 'Manage pages' && osc_admin_page_titled());

$crumb = render(static fn () => osc_admin_breadcrumb());
check('the path is a breadcrumb nav with an ordered list', str_contains($crumb, '<nav class="admin-breadcrumb" aria-label="Breadcrumb"><ol>'), $crumb);
check('...the section links to its main screen', str_contains($crumb, '<li class="admin-breadcrumb-section"><a href="http://localhost/oc-admin/index.php?page=pages">Pages</a></li>'), $crumb);
check('...and the page is plain text marked current', str_contains($crumb, '<li class="admin-breadcrumb-page" aria-current="page">Manage pages</li>'), $crumb);

harness_section('the help box');
$helpBox = static function (array $opts): string {
    foreach (Plugins::callbacks('help_box') as $callback) {
        osc_remove_hook('help_box', $callback);
    }
    osc_admin_page($opts);

    return render(static fn () => osc_run_hook('help_box'));
};
pin('help alone is one paragraph', '<p>Help text</p>', $helpBox(array('help' => 'Help text')));
pin(
    'a heading goes first and the docs link last, both escaped',
    '<h2>A &lt;b&gt; title</h2><p>Help text</p><p><a href="https://mindstellar.com/docs/use/pages/&quot;x" target="_blank" rel="noopener">Read the docs</a></p>',
    $helpBox(array('help' => 'Help text', 'help_title' => 'A <b> title', 'docs' => '/use/pages/"x'))
);
pin(
    'the docs link follows help printed by a callable too',
    '<ul></ul><p><a href="https://mindstellar.com/docs/use/pages/" target="_blank" rel="noopener">Read the docs</a></p>',
    $helpBox(array('help' => static function () {
        echo '<ul></ul>';
    }, 'docs' => 'use/pages/'))
);
pin('a screen with no help has no box', '', $helpBox(array('docs' => 'use/pages/')));

harness_section('no second title');
check('a level-2 call with the same title prints nothing', render(static fn () => osc_admin_page_head('Manage pages')) === '');
$same = render(static fn () => osc_admin_page_head('Manage pages', array(array('label' => 'Settings', 'url' => 'http://x.test/s'))));
check('with actions it keeps them and draws no second title', str_contains($same, 'page-head-actions') && str_contains($same, 'Settings') && !str_contains($same, 'Manage pages'));
$other = render(static fn () => osc_admin_page_head('Other themes'));
check('one with other text is a section heading, an h2 under the header\'s h1', $other === '<h2 class="render-title osc-section-title">Other themes</h2>', $other);
check('a level-3 section is an h2 under the header\'s h1', render(static fn () => osc_admin_page_head('Rates', array(), array('level' => 3))) === '<h2 class="render-title osc-section-title">Rates</h2>');
$form = render(static fn () => \mindstellar\admin\ui\Form::heading('Notes', 'section', 'n') . \mindstellar\admin\ui\Form::heading('More', 'subsection', 'm'));
check('form sections follow it: h2, sub-sections h3', $form === '<h2 id="n" class="render-title osc-section-title">Notes</h2><h3 id="m" class="render-title osc-subsection-title">More</h3>', $form);

harness_section('a registered settings screen');
require_once __DIR__ . '/../../lib/admin-shell.php';
foreach (Plugins::callbacks('admin_page_header') as $callback) {
    osc_remove_hook('admin_page_header', $callback);
}
osc_register_settings_page('header-test', array('title' => 'Shipping rules', 'fields' => array(array('name' => 'note', 'type' => 'text', 'label' => 'Note'))));
View::getInstance()->_exportVariableToView('settings_page', osc_settings_page('header-test'));
View::getInstance()->_exportVariableToView('settings_values', array());
$screen = render(static fn () => require ABS_PATH . 'oc-includes/osclass/gui/admin/settings-page.php');
check('a registered settings screen declares its title as the header title row', (bool)preg_match('~<div class="page-head">\s*<h1 class="render-title osc-page-title">Shipping rules</h1>~', $screen), $screen);

harness_section('theme options');
AdminThemes::getInstance()->declare(array(
    'classes' => array('title' => 'page-title', 'button' => 'theme-button', 'empty' => 'blank', 'link' => 'text-link'),
    'features' => array('empty-headings'),
));
foreach (Plugins::callbacks('admin_page_header') as $callback) {
    osc_remove_hook('admin_page_header', $callback);
}
osc_admin_page(array(
    'heading' => 'Media',
    'icons_first' => true,
    'help' => 'Choose media',
    'actions' => array(array('icon' => 'bi-upload', 'title' => 'Upload <media>', 'show_title' => true)),
    'buttons' => array(array('label' => 'More')),
));
$header = render(static fn () => osc_run_hook('admin_page_header'));
check('the theme can put help and icon links before the buttons', preg_match('~bi-question-circle.*bi-upload.*<span>Upload &lt;media&gt;</span>.*More~s', $header) === 1, $header);
check('the help link gets the theme button style', str_contains($header, 'bi-question-circle theme-button" data-tone="icon"'), $header);
check('the text action is primary', str_contains($header, 'aria-label="Upload &lt;media&gt;" data-tone="primary"'), $header);
check('the page title gets the extra class', str_contains($header, 'osc-page-title page-title'), $header);
$empty = render(static fn () => osc_admin_empty(array(
    'title' => 'No <media>',
    'action' => array('label' => 'Upload', 'url' => '/upload', 'class' => 'pick', 'attrs' => array('data-pick' => 'image')),
)));
check('the empty heading follows the page h1 and escapes the title', str_contains($empty, 'class="osc-empty blank"') && str_contains($empty, '<h2 class="osc-empty-title">No &lt;media&gt;</h2>'), $empty);
check('the text action keeps its handler and target', str_contains($empty, '<a class="text-link pick" href="/upload" data-pick="image">Upload</a>'), $empty);

exit(harness_result());
