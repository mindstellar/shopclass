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
 * SettingsForm draws only through the admin theme's form parts: what it hands each part,
 * the order the hooks fire in, and the per-file fallback to Modern.
 *
 * A fixture theme prints a marker for every part and logs the data it was given.
 * DB-free.  Usage:  php tests/unit/admin/settings-form-parts.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

use mindstellar\admin\FormParts;
use mindstellar\admin\ui\PageState;
use mindstellar\admin\ui\SettingsForm;
use mindstellar\settings\SettingsPageRegistry;

test_locales(array('en_US', array('pk_c_code' => 'es_ES', 's_name' => 'Español')));
osc_set_preference('language', 'en_US');

$suffix = substr(md5((string) getmypid()), 0, 8);
$full   = 'zz-sfp-full-' . $suffix;
$only   = 'zz-sfp-text-' . $suffix;
$base   = osc_admin_base_path() . 'themes/';
$real   = realpath($base) . '/';
register_shutdown_function(static function () use ($real, $full, $only): void {
    test_remove_dir($real . $full);
    test_remove_dir($real . $only);
});

/** A part that logs its data and prints "name(children)". */
function marker(string $dir, string $file, string $var, string $inner): void
{
    $name = basename($file, '.php');
    @mkdir($dir . dirname($file), 0777, true);
    file_put_contents(
        $dir . $file,
        '<?php $GLOBALS["parts"][] = ["' . $name . '", $' . $var . ']; echo "' . $name . '[" . (' . $inner . ') . "]";'
    );
}

$dir = $real . $full . '/';
marker($dir, 'form/page.php', 'form', '$form["section_links_html"] . $form["errors_html"] . $form["sections_html"] . $form["actions_html"]');
marker($dir, 'form/section.php', 'section', '$section["fields_html"] . "|" . $section["after_html"]');
marker($dir, 'form/section-links.php', 'links', '""');
marker($dir, 'form/errors.php', 'errors', '""');
marker($dir, 'form/actions.php', 'actions', '""');
marker($dir, 'form/field/row.php', 'field', '$field["control_html"]');
marker($dir, 'form/field/translated.php', 'field', 'implode("+", array_column($field["locales"], "control_html"))');
foreach (array('text', 'number', 'color', 'secret', 'textarea', 'richtext', 'select', 'radio', 'checkbox', 'hidden', 'image', 'category-modes', 'custom') as $kind) {
    marker($dir, 'form/field/' . $kind . '.php', 'field', '$field["id"]');
}
marker($real . $only . '/', 'form/field/text.php', 'field', '"mine:" . $field["id"]');

function use_theme(string $name): void
{
    osc_set_preference('admin_theme', $name);
    AdminThemes::getInstance()->setCurrentTheme($name);
}

/** @return list<array{string,array<string,mixed>}> */
function parts_of(string $name): array
{
    return array_values(array_filter($GLOBALS['parts'], static fn ($p) => $p[0] === $name));
}

function field_of(string $name, array $extra = array()): array
{
    return $extra + array('name' => $name, 'type' => 'text', 'label' => ucfirst($name));
}

function group_of(string $title, array $fields, string $intro = ''): array
{
    return array('title' => $title, 'intro' => $intro, 'fields' => $fields);
}

function draw(array $page, array $opts = array(), array $values = array()): string
{
    $GLOBALS['parts'] = array();
    ob_start();
    SettingsForm::render($page, $values, $opts);

    return (string) ob_get_clean();
}

use_theme($full);

harness_section('core prints nothing itself');
$page = array('id' => 'p1', 'groups' => array(
    group_of('First', array(field_of('a'), field_of('b'))),
    group_of('Second', array(field_of('c'))),
));
$out = draw($page);
pin('every character comes from a part', 'page[section-links[]errors[]section[row[text[field-a]]row[text[field-b]]|]section[row[text[field-c]]|]actions[]]', $out);

harness_section('hooks fire in today\'s order, each custom render once');
$seq   = array();
$calls = 0;
osc_add_filter('admin_form_render_field', static function ($field, $pageId) use (&$seq) {
    $seq[] = 'f:' . $field['name'];

    return $field;
});
osc_add_hook('settings_page_after_group', static function ($pageId, $group, $index) use (&$seq) {
    $seq[] = 'after:' . $index;
    echo 'AFTER' . $index;
});
$custom = field_of('cx', array('type' => 'custom', 'render' => static function () use (&$calls, &$seq) {
    $calls++;
    $seq[] = 'render';
    echo 'CUSTOM';
}));
$page3 = array('id' => 'p2', 'groups' => array(
    group_of('One', array(field_of('f1'), field_of('f2'))),
    group_of('Two', array(field_of('f3'), $custom)),
    group_of('Three', array(field_of('f5'), field_of('f6'))),
));
draw($page3);
pin(
    'filter, filter, after per group',
    array('f:f1', 'f:f2', 'after:0', 'f:f3', 'f:cx', 'render', 'after:1', 'f:f5', 'f:f6', 'after:2'),
    $seq
);
pin('a custom render ran once', 1, $calls);
$sections = parts_of('section');
pin('after-group output lands in that group', 'AFTER1', $sections[1][1]['after_html']);
pin('custom html reaches its part', 'CUSTOM', parts_of('custom')[0][1]['html']);

harness_section('titles and the page title');
PageState::setHeaderTitle('Header');
draw(array('id' => 'p3', 'groups' => array(group_of('Header', array(field_of('a'))), group_of('Other', array(field_of('b'))))));
$s = parts_of('section');
check('a first group equal to the header title shows no heading', $s[0][1]['show_title'] === false);
check('a later titled group shows its heading', $s[1][1]['show_title'] === true && $s[1][1]['page_title'] === false);
pin('heading level under a header title', 2, $s[1][1]['heading_level']);
pin('anchor for a titled group', 's-other', $s[1][1]['anchor']);

$ref = new ReflectionClass(PageState::class);
foreach (array('headerTitle' => null, 'titled' => false) as $prop => $v) {
    $p = $ref->getProperty($prop === 'headerTitle' ? 'headerTitle' : 'titled');
    $p->setValue(null, $v);
}
$seenTitled = null;
osc_add_filter('admin_form_render_field', static function ($field) use (&$seenTitled) {
    $seenTitled ??= PageState::titled();

    return $field;
});
draw(array('id' => 'p4', 'groups' => array(group_of('Mine', array(field_of('a')), 'Intro text'), group_of('Next', array(field_of('b'))))));
$s = parts_of('section');
check('the first titled group is the page title', $s[0][1]['page_title'] === true);
check('later groups are not', $s[1][1]['page_title'] === false);
check('the page is marked titled before its fields filter', $seenTitled === true);
pin('heading level with no header title', 3, $s[0][1]['heading_level']);
pin('intro and field names', array('Intro text', array('a')), array($s[0][1]['intro'], $s[0][1]['field_names']));

$p = $ref->getProperty('titled');
$p->setValue(null, false);
draw(array('id' => 'p5', 'groups' => array(group_of('Quiet', array(field_of('a'))))), array('titles' => false));
$form = parts_of('page')[0][1];
$s    = parts_of('section');
check('titles => false: form not titled', $form['titled'] === false);
check('titles => false: no heading and no page title', $s[0][1]['show_title'] === false && $s[0][1]['page_title'] === false);
check('the links part gets the same sections', parts_of('section-links')[0][1]['sections'] === $form['sections']);

harness_section('the form part');
draw(
    array('id' => 'p6', 'groups' => array(group_of('G', array(field_of('pic', array('type' => 'image')))))),
    array('route' => array('page' => 'settings', 'action' => 'custom_post', 'id' => 'p6', 'empty' => '', 'extra' => 'x'), 'name' => 'f1', 'url' => '/u')
);
$form = parts_of('page')[0][1];
pin('hidden inputs: page, action, extras in order, empties dropped', array('page' => 'settings', 'action' => 'custom_post', 'id' => 'p6', 'extra' => 'x'), $form['hidden']);
check('an image field makes it multipart', $form['upload'] === true);
pin('name, url, method', array('f1', '/u', 'post'), array($form['name'], $form['url'], $form['method']));
draw($page);
check('no image: not multipart', parts_of('page')[0][1]['upload'] === false);
draw($page, array('upload' => true));
check('the caller can ask for multipart', parts_of('page')[0][1]['upload'] === true);

harness_section('actions');
draw($page, array('actions' => array(array('label' => 'Go'), array('label' => 'Back', 'url' => '/b', 'icon' => 'bi-x'))));
$a = parts_of('actions')[0][1];
pin('first primary, rest secondary', array('primary', 'secondary'), array_column($a['buttons'], 'variant'));
pin('a link keeps its url and icon', array('/b', 'bi-x'), array($a['buttons'][1]['url'], $a['buttons'][1]['icon']));
check('dirty tracking on', $a['dirty'] === true && $a['sticky'] === true && str_contains($a['dirty_many'], '%d'));
draw($page);
pin('default is one Save changes', array('Save changes'), array_column(parts_of('actions')[0][1]['buttons'], 'label'));

harness_section('errors');
$reg = SettingsPageRegistry::getInstance();
$reg->setRefusals('p7', array('Port is wrong', 'Name is empty'));
osc_add_filter('admin_form_render_field', static function ($field) {
    if ($field['name'] === 'bad') {
        $field['error'] = 'Not valid';
    }

    return $field;
});
draw(array('id' => 'p7', 'groups' => array(group_of('E', array(field_of('ok'), field_of('bad'))))));
$e = parts_of('errors')[0][1];
pin('refusals reach messages', array('Port is wrong', 'Name is empty'), $e['messages']);
pin('a field with an error is listed', array(array('id' => 'field-bad', 'error_id' => 'field-bad-error', 'label' => 'Bad', 'code' => '', 'text' => 'Not valid')), $e['fields']);
$saved = osc_settings_save('zz-unregistered');
pin('a rejected save records its refusals', $saved['errors'], $reg->refusals('zz-unregistered'));
draw($page);
pin('another page has none', array(), parts_of('errors')[0][1]['messages']);

harness_section('translated fields');
draw(array('id' => 'p8', 'groups' => array(group_of('T', array(field_of('title', array('translate' => true, 'error' => array('es_ES' => 'Falta'))))))));
$e = parts_of('errors')[0][1];
check('a locale error is listed with its code', count($e['fields']) === 1 && $e['fields'][0]['code'] === 'es_ES' && $e['fields'][0]['text'] === 'Falta');
check('translated part renders each locale control', count(parts_of('translated')) === 1 && count(parts_of('text')) === 2);

harness_section('per-file fallback');
use_theme($only);
$modern = $base . 'modern/';
pin('the theme\'s text part is used', $base . $only . '/form/field/text.php', FormParts::path('form/field/text.php'));
foreach (array(FormParts::ROW, FormParts::PAGE, 'form/field/select.php') as $part) {
    if (is_file($modern . $part)) {
        pin($part . ' falls back to Modern', $modern . $part, FormParts::path($part));
    }
}
$threw = false;
try {
    FormParts::path(FormParts::ROW);
} catch (LogicException $e) {
    $threw = true;
}
check('a part neither theme has is an error', $threw === !is_file($modern . FormParts::ROW));

exit(harness_result());
