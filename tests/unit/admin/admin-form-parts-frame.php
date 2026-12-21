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
 * Modern's frame parts (form/page, section, actions, field/row, field/translated) print the same
 * bytes as the helpers the other forms still use, so Modern and plugins look the same.
 *
 * DB-free: the languages are in memory.
 *
 * Usage: php tests/unit/admin/admin-form-parts-frame.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\FormParts;
use mindstellar\admin\ui\Field;
use mindstellar\admin\ui\PageState;

test_locales(array(
    'en_US',
    array('pk_c_code' => 'es_ES', 's_name' => 'Español'),
    array('pk_c_code' => 'fr_FR', 's_name' => 'Français'),
));
osc_set_preference('admin_theme', 'modern');
AdminThemes::getInstance()->setCurrentTheme('modern');

function speaks(string $site, string $admin): void
{
    osc_set_preference('language', $site);
    Session::getInstance()->_setEphemeral('adminLocale', $admin);
}

/** Forget what the request drew of its page title. */
function page_state(?string $header, bool $titled = false): void
{
    $ref = new ReflectionClass(PageState::class);
    $ref->getProperty('headerTitle')->setValue(null, $header);
    $ref->getProperty('titled')->setValue(null, $titled || $header !== null);
    $sections = new ReflectionProperty(\mindstellar\admin\ui\Form::class, 'sections');
    $sections->setValue(null, 0);
}

function same(string $label, string $legacy, string $part): void
{
    check($label . ' (output is not empty)', $legacy !== '');
    pin($label, $legacy, $part);
}

harness_section('page');
$hidden = array('page' => 'settings', 'action' => 'custom_post', 'id' => 'p1');
$base   = array(
    'page_id' => 'p1', 'url' => osc_admin_base_url(true), 'method' => 'post', 'name' => '', 'upload' => false,
    'hidden' => $hidden, 'titled' => true, 'sections' => array(),
    'section_links_html' => '', 'errors_html' => '', 'sections_html' => '<b>S</b>', 'actions_html' => '<i>A</i>',
);
foreach (array(
    'plain'      => array(array(), array()),
    'named'      => array(array('name' => 'f1'), array('name' => 'f1')),
    'upload'     => array(array('upload' => true), array('upload' => true)),
    'custom url' => array(array('url' => 'http://x/?a=1&b="2"'), array('url' => 'http://x/?a=1&b="2"')),
) as $label => [$data, $opts]) {
    $legacy = html_of(static function () use ($opts, $hidden): void {
        osc_admin_form_open($opts + array(
            'page' => 'settings', 'action' => 'custom_post', 'fields' => array('id' => 'p1'), 'stack' => true,
        ));
        echo '<b>S</b><i>A</i>';
        osc_admin_form_close();
    });
    same("page: $label", $legacy, FormParts::render(FormParts::PAGE, $data + $base));
}
$out = FormParts::render(FormParts::PAGE, $base + array());
check('page: the children print in order', strpos($out, '<b>S</b>') < strpos($out, '<i>A</i>'));
$out = FormParts::render(FormParts::PAGE, array('section_links_html' => 'L', 'errors_html' => 'E') + $base);
check('page: links and errors come before the sections', strpos($out, 'L') !== false && strpos($out, 'E') < strpos($out, '<b>S</b>'));
check('page: a quote in a hidden value is escaped', strpos(FormParts::render(FormParts::PAGE, array('hidden' => array('x' => 'a"<b')) + $base), 'a&quot;&lt;b') !== false);
pin('links and errors print nothing', array('', ''), array(
    FormParts::render(FormParts::SECTION_LINKS, array('page_id' => 'p1', 'titled' => true, 'sections' => array())),
    FormParts::render(FormParts::ERRORS, array('page_id' => 'p1', 'messages' => array('x'), 'fields' => array())),
));

harness_section('section');
$sec = static fn (array $over = array()): array => $over + array(
    'page_id' => 'p1', 'index' => 0, 'title' => 'Server rules', 'anchor' => \mindstellar\admin\ui\Form::anchor('Server rules'),
    'intro' => '', 'show_title' => true, 'page_title' => false, 'heading_level' => 2, 'field_names' => array('a'),
    'fields_html' => '<F/>', 'after_html' => '<AFTER/>',
);
$legacyGroup = static function (array $group, bool $titled, ?string $header, bool $drawn = false): string {
    page_state($header, $drawn);

    return html_of(static function () use ($group, $titled): void {
        $title  = $group['title'];
        $anchor = $title !== '' ? \mindstellar\admin\ui\Form::anchor($title) : '';
        if ($titled && $title !== '' && !PageState::titled()) {
            osc_admin_section('', array('id' => $anchor));
            osc_admin_page_head($title);
            if ($group['intro'] !== '') {
                echo '<p class="form-intro osc-section-intro">' . osc_esc_html($group['intro']) . '</p>';
            }
        } else {
            osc_admin_section($titled ? $title : '', array('id' => $anchor, 'intro' => $group['intro']));
        }
        echo '<F/><AFTER/>';
        osc_admin_section_close();
    });
};
$partGroup = static function (array $data, ?string $header, bool $drawn = false): string {
    page_state($header, $drawn);

    return FormParts::render(FormParts::SECTION, $data);
};
$g = array('title' => 'Server rules', 'intro' => '');
same('section: titled under a header', $legacyGroup($g, true, 'Other', true), $partGroup($sec(), 'Other'));
same('section: titled with an intro', $legacyGroup(array('intro' => 'About "it"') + $g, true, 'Other', true), $partGroup($sec(array('intro' => 'About "it"')), 'Other'));
$none = array('title' => '', 'intro' => '');
same('section: untitled', $legacyGroup($none, true, 'Other', true), $partGroup($sec(array('title' => '', 'anchor' => '', 'show_title' => false)), 'Other'));
same('section: titles => false', $legacyGroup($g, false, 'Other', true), $partGroup($sec(array('show_title' => false)), 'Other'));
same('section: the header already drew this title', $legacyGroup($g, false, 'Server rules', true), $partGroup($sec(array('show_title' => false)), 'Server rules'));
same('section: no header, level 3 title', $legacyGroup($g, true, null, true), $partGroup($sec(), null, true));
same('section: the page title', $legacyGroup($g, true, null), $partGroup($sec(array('page_title' => true)), null));
same('section: the page title with an intro', $legacyGroup(array('intro' => 'Hello') + $g, true, null), $partGroup($sec(array('page_title' => true, 'intro' => 'Hello')), null));
check('section: a < in the title is escaped', strpos($partGroup($sec(array('title' => 'A<b>', 'anchor' => 's-a-b')), 'Other'), 'A&lt;b&gt;') !== false);
check('section: fields come before the after-group output', strpos($partGroup($sec(), 'Other'), '<F/>') < strpos($partGroup($sec(), 'Other'), '<AFTER/>'));

harness_section('actions');
$buttons = static function (array $list): array {
    foreach ($list as $i => &$b) {
        $b += array('label' => '', 'type' => 'submit', 'variant' => $i === 0 ? 'primary' : 'secondary', 'url' => '', 'icon' => '', 'title' => '', 'class' => '', 'attrs' => array());
    }

    return $list;
};
$act = static fn (array $list, array $over = array()): array => $over + array(
    'buttons' => $buttons($list), 'dirty' => true, 'dirty_one' => __('1 unsaved change'), 'dirty_many' => __('%d unsaved changes'), 'sticky' => true,
);
foreach (array(
    'default'    => array(array(array('label' => __('Save changes'))), array()),
    'two'        => array(array(array('label' => 'Save'), array('label' => 'Reset', 'type' => 'button')), array()),
    'a link'     => array(array(array('label' => 'Save'), array('label' => 'Back "x"', 'url' => 'http://x/?a=1&b=2')), array()),
    'an icon'    => array(array(array('label' => 'Go', 'icon' => 'bi-play', 'title' => 'Run <it>', 'class' => 'js-go', 'attrs' => array('data-x' => '1', 'disabled' => true))), array()),
    'danger'     => array(array(array('label' => 'Save'), array('label' => 'Del', 'variant' => 'danger'), array('label' => 'Q', 'variant' => 'outline-danger'), array('label' => 'D', 'variant' => 'dim')), array()),
) as $label => [$list, $over]) {
    $legacy = html_of(static function () use ($list): void {
        osc_admin_form_actions($list === array(array('label' => __('Save changes'))) ? array() : $list, array('dirty' => true));
    });
    same("actions: $label", $legacy, FormParts::render(FormParts::ACTIONS, $act($list, $over)));
}
$legacy = html_of(static function (): void {
    osc_admin_form_actions(array(), array('sticky' => false));
});
same('actions: not dirty and not sticky', $legacy, FormParts::render(FormParts::ACTIONS, $act(array(array('label' => __('Save changes'))), array('dirty' => false, 'sticky' => false))));

harness_section('row');
speaks('en_US', 'en_US');
$control = static function (array $spec): string {
    $type = $spec['type'] ?? 'text';
    $id   = Field::idFor($spec);
    if ($type === 'checkbox') {
        $spec['id'] = $id;

        return html_of(static fn () => osc_admin_checkbox($spec));
    }

    return html_of(static fn () => Field::control($type, $id, $spec));
};
$rowCase = static function (string $label, array $spec) use ($control): void {
    $data = (new Field($spec))->data(true);
    $data['control_html'] = $control($spec);
    same("row: $label", html_of(static fn () => osc_admin_field($spec)), FormParts::render(FormParts::ROW, $data));
};
$t = array('type' => 'text', 'name' => 'a_name', 'label' => 'Site "name"', 'value' => 'x<y');
$rowCase('plain text', $t);
$rowCase('prefix and suffix', $t + array('prefix' => 'Keep', 'suffix' => 'days'));
$rowCase('help', $t + array('help' => 'Say <it>'));
$rowCase('help_html wins', $t + array('help' => 'no', 'help_html' => 'A <a href="#">link</a>'));
$rowCase('warning help', $t + array('help' => 'Careful', 'help_tone' => 'warning'));
$rowCase('error then help', $t + array('error' => 'Bad "value"', 'help' => 'Hint'));
$rowCase('depends', $t + array('depends' => 'master'));
$rowCase('depends with values', $t + array('depends' => 'master', 'depends_value' => array('a', 'b&"c')));
$rowCase('label_html', $t + array('label_html' => 'Name <em>here</em>'));
$rowCase('row_label', $t + array('row_label' => 'Row label'));
$rowCase('no row', $t + array('row' => false, 'help' => 'Hint'));
$rowCase('stacked', $t + array('layout' => 'stacked', 'required' => true, 'help' => 'Hint'));
$rowCase('stacked with label_html', $t + array('layout' => 'stacked', 'label_html' => 'L <b>x</b>'));
$rowCase('stacked without a label', array('label' => '') + $t + array('layout' => 'stacked'));
$rowCase('hidden', array('type' => 'hidden', 'name' => 'h', 'value' => 'v', 'prefix' => 'p', 'help' => 'never', 'error' => 'never'));
$rowCase('checkbox', array('type' => 'checkbox', 'name' => 'c', 'label' => 'Yes "please"', 'checked' => true, 'row_label' => 'Switch', 'help' => 'Hint'));
$rowCase('checkbox with an error', array('type' => 'checkbox', 'name' => 'c', 'label' => 'Yes', 'error' => 'No', 'depends' => 'm'));
$rowCase('checkbox without a row label', array('type' => 'checkbox', 'name' => 'c', 'label' => 'Yes', 'label_html' => 'ignored'));
$rowCase('stacked checkbox', array('type' => 'checkbox', 'name' => 'c', 'label' => 'Yes', 'layout' => 'stacked'));
$rowCase('number', array('type' => 'number', 'name' => 'n', 'label' => 'N', 'value' => 3, 'min' => 1, 'suffix' => 'x'));
$rowCase('select', array('type' => 'select', 'name' => 's', 'label' => 'S', 'options' => array('a' => 'A', 'b' => 'B"'), 'value' => 'b'));
$rowCase('radio (plain-text affixes)', array('type' => 'radio', 'name' => 'r', 'label' => 'R', 'options' => array('1' => 'One', '2' => 'Two'), 'value' => '2', 'prefix' => 'Pick', 'suffix' => 'now'));
$rowCase('textarea', array('type' => 'textarea', 'name' => 'ta', 'label' => 'T', 'value' => '<x>'));
$rowCase('secret with reveal', array('type' => 'secret', 'name' => 'k', 'label' => 'Key', 'reveal' => true, 'stored' => true));
$rowCase('image', array('type' => 'image', 'name' => 'im', 'label' => 'Logo', 'value' => '', 'preview_url' => ''));
$rowCase('custom with an id', array('type' => 'custom', 'name' => 'cu', 'id' => 'cu-id', 'label' => 'Custom', 'render' => static function (): void {
    echo '<span>mine</span>';
}));
$rowCase('custom without an id', array('type' => 'custom', 'name' => 'cu', 'label' => 'Custom', 'render' => static function (): void {
    echo '<span>mine</span>';
}, 'prefix' => 'Before'));

$cat = (new Field(array('type' => 'category_modes', 'name' => 'cm', 'label' => 'Cats', 'help' => 'Pick one')))->data();
$cat['control_html'] = '<CATS/>';
$out = FormParts::render(FormParts::ROW, $cat);
check('category_modes: help comes before the picker and nothing after', strpos($out, 'help-box') < strpos($out, '<CATS/>') && substr_count($out, 'help-box') === 1);
check('category_modes: it is a row', strpos($out, '<div class="form-row">') === 0);

harness_section('translated');
$marked = static function (string $html): string {
    $n = 0;

    return (string)preg_replace_callback('/<input\b[^>]*>|<textarea\b[^>]*>[^<]*<\/textarea>/', static function () use (&$n): string {
        return '{{' . $n++ . '}}';
    }, $html);
};
$tCase = static function (string $label, array $spec, ?string $site = null, ?string $admin = null) use ($marked): void {
    speaks($site ?? 'en_US', $admin ?? 'en_US');
    $legacyRow = html_of(static fn () => osc_admin_field($spec));
    $data      = (new Field($spec))->data(true);
    foreach ($data['locales'] as $i => $loc) {
        $data['locales'][$i]['control_html'] = '{{' . $i . '}}';
    }
    $part = FormParts::render(FormParts::TRANSLATED, $data);
    $data['control_html'] = $part;
    $legacyTranslated = html_of(static function () use ($spec): void {
        Field::translated(Field::idFor($spec), $spec, Field::localesFor($spec));
    });
    same("translated: $label", $marked($legacyTranslated), $part);
    same("translated row: $label", $marked($legacyRow), FormParts::render(FormParts::ROW, $data));
};
$locales = array('en_US' => 'English', 'es_ES' => 'Español', 'fr_FR' => 'Français');
$tr = array('type' => 'text', 'name' => 'title_', 'label' => 'Title "x"', 'translate' => true, 'locales' => $locales, 'value' => array('en_US' => 'a', 'es_ES' => 'b'));
$tCase('three locales', $tr);
$tCase('the admin\'s language is marked', $tr, 'en_US', 'es_ES');
$tCase('the open tab follows the site language', $tr, 'fr_FR', 'en_US');
$tCase('no tab strip', $tr + array('tabs' => false));
$tCase('one locale', array('locales' => array('en_US' => 'English')) + $tr);
$tCase('an error on one locale', $tr + array('error' => array('es_ES' => 'Too "long"')));
$tCase('a locale note', $tr + array('locale_notes' => array('es_ES' => '<p class="n">Note</p>')));
$tCase('stacked', $tr + array('layout' => 'stacked', 'required' => true));
$tCase('stacked with a label_html', $tr + array('layout' => 'stacked', 'label_html' => 'T <i>x</i>'));
$tCase('a locale name with markup', array('locales' => array('en_US' => 'En<g>', 'es_ES' => 'Es"p')) + $tr);
$tCase('a textarea', array('type' => 'textarea') + $tr);

exit(harness_result());
