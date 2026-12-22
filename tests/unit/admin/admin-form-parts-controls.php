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
 * Modern's control parts print what Field::control() (checkbox: osc_admin_checkbox()) prints,
 * built from Field::data() alone, for every kind and option set.
 *
 * DB-free.
 *
 * Usage: php tests/unit/admin/admin-form-parts-controls.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\FormParts;
use mindstellar\admin\ui\Field;

osc_set_preference('admin_theme', 'modern');
AdminThemes::getInstance()->setCurrentTheme('modern');

/** The control the long way, as the helpers print it today. */
function legacy_control(array $spec): string
{
    $type = $spec['type'] ?? 'text';
    $id   = Field::idFor($spec);
    ob_start();
    if ($type === 'checkbox') {
        osc_admin_checkbox($spec + array('id' => $id));
    } else {
        Field::control($type, $id, $spec);
    }

    return (string) ob_get_clean();
}

/** The control from the part, fed only the field data. */
function part_control(array $spec): string
{
    $data = (new Field($spec))->data(true);

    return FormParts::render(FormParts::fieldPart($data['kind']), $data);
}

function same(string $label, array $spec): void
{
    $legacy = legacy_control($spec);
    pin($label, $legacy, part_control($spec));
    check($label . ' printed something', $legacy !== '');
}

$bad = '"quoted" <b>&';

harness_section('text kinds');
foreach (array('text', 'email', 'url', 'tel') as $type) {
    same($type, array('type' => $type, 'name' => 'f_' . $type, 'value' => 'v'));
}
same('text with every option', array(
    'type' => 'text', 'name' => 'a', 'id' => 'my-id', 'value' => $bad, 'width' => 'key', 'class' => 'x y',
    'placeholder' => $bad, 'maxlength' => 40, 'required' => true, 'disabled' => true,
    'attrs' => array('readonly' => true, 'data-x' => $bad, 'autocomplete' => 'off'), 'purify' => false,
));
same('text with an unknown width', array('type' => 'text', 'name' => 'a', 'width' => 'nope'));
same('text with width num', array('type' => 'text', 'name' => 'a', 'width' => 'num'));
same('text without a name', array('type' => 'text', 'id' => 'only-id'));
same('text with an error', array('type' => 'text', 'name' => 'a', 'error' => 'Bad value'));
same('text maxlength dropped when purified', array('type' => 'text', 'name' => 'a', 'maxlength' => 10));
same('selected key as value', array('type' => 'text', 'name' => 'a', 'selected' => 'old'));

harness_section('number, color, hidden');
same('number', array('type' => 'number', 'name' => 'n', 'value' => 5, 'min' => 1, 'max' => 9, 'step' => '0.5'));
same('number min 0', array('type' => 'number', 'name' => 'n', 'min' => 0, 'required' => true));
same('number plain', array('type' => 'number', 'name' => 'n'));
same('color', array('type' => 'color', 'name' => 'c', 'value' => '#aabbcc', 'class' => 'z'));
same('hidden', array('type' => 'hidden', 'name' => 'h', 'value' => $bad, 'required' => true));
same('hidden with an error prints no aria', array('type' => 'hidden', 'name' => 'h', 'error' => 'Bad'));

harness_section('secret');
same('secret', array('type' => 'secret', 'name' => 's'));
same('secret reveal', array('type' => 'secret', 'name' => 's', 'reveal' => true));
same('secret saved with reveal', array('type' => 'secret', 'name' => 's', 'stored' => true, 'reveal' => true, 'placeholder' => 'hint'));
same('secret saved by value', array('type' => 'secret', 'name' => 's', 'value' => 'x'));
same('secret with a hint', array('type' => 'secret', 'name' => 's', 'placeholder' => 'hint', 'maxlength' => 8));
same('secret with autocomplete', array('type' => 'secret', 'name' => 's', 'attrs' => array('autocomplete' => 'new-password')));
same('secret that can be removed', array('type' => 'secret', 'name' => 's', 'label' => 'A <b> key', 'stored' => true, 'reveal' => true, 'removable' => true));
same('and disabled', array('type' => 'secret', 'name' => 's', 'stored' => true, 'removable' => true, 'disabled' => true));
check('a removable secret with nothing saved has no remove box', strpos(part_control(array('type' => 'secret', 'name' => 's', 'removable' => true)), 's_remove') === false);
check('secret never prints its value', strpos(part_control(array('type' => 'secret', 'name' => 's', 'value' => 'topsecret')), 'topsecret') === false);

harness_section('textarea and richtext');
same('textarea', array('type' => 'textarea', 'name' => 't', 'value' => $bad));
same('textarea rows, mono, maxlength', array('type' => 'textarea', 'name' => 't', 'rows' => 9, 'monospace' => true, 'maxlength' => 50, 'purify' => false));
same('richtext', array('type' => 'richtext', 'name' => 'r', 'value' => '<p>hi "x"</p>'));
same('richtext preset and height', array('type' => 'richtext', 'name' => 'r', 'preset' => 'full', 'height' => 300, 'rows' => 4, 'required' => true));

harness_section('select');
$options = array('a' => 'Alpha', 'b' => $bad, 'c' => 'Gamma');
same('select', array('type' => 'select', 'name' => 'sel', 'value' => 'b', 'options' => $options));
same('select with placeholder', array('type' => 'select', 'name' => 'sel', 'placeholder' => '- none -', 'options' => $options, 'required' => true));
same('select with groups', array('type' => 'select', 'name' => 'sel', 'value' => 'x2', 'options' => array(
    'First' => array('x1' => 'One', 'x2' => 'Two'), 'z' => 'Loose', 'Second' => array('y1' => $bad),
)));
same('select with width and disabled', array('type' => 'select', 'name' => 'sel', 'width' => 'full', 'disabled' => true, 'options' => $options));

harness_section('radio and checkbox');
same('radio', array('type' => 'radio', 'name' => 'rd', 'label' => $bad, 'value' => '2', 'options' => array('1' => 'One', '2' => 'Two')));
same('radio options with custom html, id and disabled', array('type' => 'radio', 'name' => 'rd', 'value' => 'b', 'options' => array(
    'a' => array('label' => 'A', 'custom_html' => '<em>x</em>', 'id' => 'own-id'),
    'b' => array('label' => $bad, 'disabled' => true),
)));
same('radio without a label', array('type' => 'radio', 'name' => 'rd', 'options' => array('1' => 'One')));
same('radio disabled', array('type' => 'radio', 'name' => 'rd', 'disabled' => true, 'options' => array('1' => 'One', '2' => 'Two')));
same('checkbox', array('type' => 'checkbox', 'name' => 'cb', 'label' => $bad));
same('checkbox checked with value and help', array('type' => 'checkbox', 'name' => 'cb', 'label' => 'L', 'checked' => true, 'value' => 'yes', 'help' => $bad));
same('checkbox with warning help_html and label_html', array(
    'type' => 'checkbox', 'name' => 'cb', 'label' => 'L', 'label_html' => 'L <a href="#">x</a>', 'disabled' => true,
    'help_html' => '<b>care</b>', 'help_tone' => 'warning', 'attrs' => array('data-x' => $bad, 'readonly' => true),
));
same('checkbox with an own id', array('type' => 'checkbox', 'name' => 'cb', 'id' => 'my-cb', 'label' => 'L'));

harness_section('image');
same('image', array('type' => 'image', 'name' => 'img', 'label' => 'Logo'));
same('image stored', array('type' => 'image', 'name' => 'img', 'label' => $bad, 'value' => '7', 'preview_url' => 'https://e.test/a.png?x=1&y="2"', 'required' => true));
same('image stored, disabled, own remove name', array('type' => 'image', 'name' => 'img', 'value' => '7', 'disabled' => true, 'remove_name' => 'drop_it', 'class' => 'k'));
same('image with an error', array('type' => 'image', 'name' => 'img', 'error' => 'Too big'));

harness_section('custom and category_modes');
$runs = 0;
$spec = array('type' => 'custom', 'name' => 'cu', 'render' => static function () use (&$runs) {
    $runs++;
    echo '<span class="mine">custom & <b>raw</b></span>';
});
pin('custom prints its callback output', '<span class="mine">custom & <b>raw</b></span>', part_control($spec));
pin('the callback ran once through the part', 1, $runs);
pin('custom without a callback prints nothing', '', part_control(array('type' => 'custom', 'name' => 'cu')));
same('category_modes', array('type' => 'category_modes', 'name' => 'cat', 'modes' => array('all' => 'All', 'some' => 'Some'), 'value' => 'all', 'categories' => array()));

harness_section('described by');
$two = part_control(array('type' => 'text', 'name' => 'dd', 'error' => 'Bad', 'attrs' => array('aria-describedby' => 'mine other')));
pin('declared ids and the error id share one attribute', 1, substr_count($two, 'aria-describedby='));
check('the declared ids come first', str_contains($two, 'aria-describedby="mine other field-dd-error"'));
check('declared ids stay when there is no error', str_contains(part_control(array('type' => 'text', 'name' => 'dd', 'attrs' => array('aria-describedby' => 'mine'))), 'aria-describedby="mine"'));

harness_section('files');
check('every kind has a part file', count(array_filter(array_keys(FormParts::KINDS), static function ($k) {
    return is_file(AdminThemes::fallbackPath() . FormParts::fieldPart($k));
})) === count(FormParts::KINDS));
check('an unknown type draws as text', (new Field(array('type' => 'file', 'name' => 'ff')))->data()['kind'] === 'text');

exit(harness_result());
