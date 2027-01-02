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
 * The custom field editor in the Forms pane: what it prints, that posting the printed form saves the
 * field row and its s_meta, and that a save answers with the new list row.
 * Usage: php tests/models/form/field-editor-builder.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\AjaxRegistry;
use mindstellar\admin\ajax\FieldAjax;

$admin = api_admin_boot('osc_models_field_editor_builder');
$p = DB_TABLE_PREFIX;
$en = seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
Preference::getInstance()->set('language', $en);
scratchdb_forget_cache();
osc_reset_preferences();
osc_set_preference('admin_language', 'en_US');

/** A controller that records the view instead of printing a page. */
final class FieldEditorRecorder extends CAdminAjax
{
    public string $file = '';

    public function __construct()
    {
    }

    public function _exportVariableToView($key, $value)
    {
        View::getInstance()->_exportVariableToView($key, $value);
    }

    public function doView($file)
    {
        $this->file = $file;
    }
}

$set = static function (array $post): void {
    foreach (array('id', 'form', 's_name', 'field_type', 's_options', 'field_required', 'field_searchable', 'b_hidden', 'b_new_tab', 'width', 'class', 'field_slug', 'meta_s_name',
        'rule_action', 'rule_field', 'rule_op', 'rule_value', 'cfg_cascade_parent', 'cfg_cascade_map', 'cfg_help_text', 'cfg_link_page', 'cfg_placeholder', 'cfg_default', 'cfg_pattern', 'cfg_min') as $k) {
        Params::setParam($k, null);
    }
    foreach ($post as $k => $v) {
        Params::setParam($k, $v);
    }
};
/** The editor's HTML for one field, opened from a form. */
$editor = static function (int $id, int $form = 0) use ($set): string {
    $set(array('id' => (string) $id, 'form' => (string) $form));
    $rec = new FieldEditorRecorder();
    (new FieldAjax($rec))->editIframe();
    ob_start();
    include ABS_PATH . 'oc-admin/themes/modern/' . $rec->file;

    return (string) ob_get_clean();
};
/** What a browser would post for the printed form: every named control that is on, hidden ones too. */
$posted = static function (string $html): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $pairs = array();
    foreach ((new DOMXPath($doc))->query('//form[@data-fb-editor="field"]//*[@name]') as $el) {
        $name = $el->getAttribute('name');
        $type = strtolower($el->getAttribute('type'));
        if ($el->nodeName === 'select') {
            $value = null;
            foreach ($el->getElementsByTagName('option') as $o) {
                if ($value === null || $o->hasAttribute('selected')) {
                    $value = $o->getAttribute('value');
                }
            }
        } elseif (in_array($type, array('checkbox', 'radio'), true)) {
            if (!$el->hasAttribute('checked')) {
                continue;
            }
            $value = $el->getAttribute('value');
        } else {
            $value = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
        }
        $pairs[] = rawurlencode($name) . '=' . rawurlencode((string) $value);
    }
    parse_str(implode('&', $pairs), $out);

    return $out;
};
$save = static function (array $post) use ($set): array {
    $set($post);
    ob_start();
    (new FieldAjax(new FieldEditorRecorder()))->editPost();

    return json_decode((string) ob_get_clean(), true) ?? array('unparsed' => true);
};
$row  = static fn (int $id): array => $admin->query("SELECT * FROM {$p}t_meta_fields WHERE pk_i_id = $id")->fetch_assoc();
$meta = static fn (int $id): array => json_decode((string) $row($id)['s_meta'], true) ?: array();

$fuel  = seed_meta_field($admin, 'Fuel', 'DROPDOWN', null, 'fuel');
$gear  = seed_meta_field($admin, 'Gearbox', 'DROPDOWN', null, 'gearbox');
$admin->query("UPDATE {$p}t_meta_fields SET s_options = 'Petrol,Diesel', b_required = 1 WHERE pk_i_id = $fuel");
$admin->query("UPDATE {$p}t_meta_fields SET s_meta = '" . $admin->real_escape_string((string) json_encode(array(
    'type'           => 'DROPDOWN',
    'locale'         => array($en => array('s_name' => 'Fuel <b>type</b>'), 'fr_FR' => array('s_name' => 'Carburant')),
    'rules'          => array('show_when' => array('field' => 'gearbox', 'op' => 'eq', 'value' => 'Automatic')),
    'cascade_parent' => 'gearbox',
    'cascade_map'    => array('Automatic' => array('Petrol', 'Diesel')),
    'width'          => 'half',
    'class'          => 'fuel-box',
    'help_text'      => 'Pick one',
))) . "' WHERE pk_i_id = $fuel");
scratchdb_forget_cache();
$formId = (int) FieldGroup::getInstance()->insertGroup('Vehicle <details>', 'vehicle');

harness_section('routes');
pin('the editor is routed to the field handler, the save needs CSRF', array(FieldAjax::class, FieldAjax::class, true), array(
    AjaxRegistry::route('field_categories_iframe')['handler'] ?? null,
    AjaxRegistry::route('field_categories_post')['handler'] ?? null,
    AjaxRegistry::route('field_categories_post')['csrf'] ?? null,
));
pin('a moderator reaches neither', array(false, false), array(AjaxRegistry::moderatorMay('field_categories_iframe'), AjaxRegistry::moderatorMay('field_categories_post')));

harness_section('what it prints');
$html = $editor($fuel, $formId);
$pos  = static fn (string $needle): int|false => strpos($html, $needle);
check('title is the field name, the sub line names type and form (escaped)', str_contains($html, '<h2 id="fb-pane-title"') && str_contains($html, 'Dropdown · in Vehicle &lt;details&gt;'), $html);
check('sections come in order: Basics, Words, When to show it, Layout and code, More', $pos('Basics') < $pos('Words posters see') && $pos('Words posters see') < $pos('When to show it')
    && $pos('When to show it') < $pos('Layout and code') && $pos('Layout and code') < $pos('>More<'), $html);
check('every language has a name box, the saved name escaped', str_contains($html, 'name="meta_s_name[en_US]"') && str_contains($html, 'name="meta_s_name[fr_FR]"') && str_contains($html, 'value="Fuel &lt;b&gt;type&lt;/b&gt;"'), $html);
check('Required / Optional is a radiogroup with the saved one checked', (bool) preg_match('/name="field_required" value="1" checked/', $html) && substr_count($html, 'name="field_required"') === 2, $html);
check('the search filter check is ticked and has its hint', (bool) preg_match('/name="field_searchable" value="1" checked/', $html) && str_contains($html, 'narrow a search'), $html);
check('When to show it holds the rule and its value line says so', str_contains($html, 'Shown only when Gearbox is Automatic') && (bool) preg_match('/id="cf_rule_action".*value="show_when" selected/s', $html), $html);
check('Layout fold value shows width and class', str_contains($html, 'Half width · fuel-box'), $html);
check('choice-only blocks are tied to the choice types and shown for this one', (bool) preg_match('/data-fb-types="DROPDOWN RADIO"(?! hidden)[^>]*>\s*<label for="s_options"/', $html), $html);
check('a text-only block is hidden for a dropdown', (bool) preg_match('/data-fb-types="[^"]*" hidden><label for="fb_cfg_maxlength"/', $html), $html);
check('the danger zone has both buttons with their lines', str_contains($html, 'Remove from Vehicle &lt;details&gt;') && str_contains($html, 'Delete this field everywhere') && str_contains($html, 'data-fb-delete-field="' . $fuel . '"'), $html);
check('no old look: no card header, tabs, form rows or inline script, no category tree', !str_contains($html, 'card-header') && !str_contains($html, 'form-row') && !str_contains($html, '<script') && !str_contains($html, 'cat_tree'), $html);
$html = $editor($fuel);
check('opened from no form there is no Remove button, Delete stays', !str_contains($html, 'data-fb-remove-field') && str_contains($html, 'data-fb-delete-field'), $html);

harness_section('posting the printed form');
$html = $editor($fuel, $formId);
$r    = $save($posted($html));
pin('an untouched form saves ok', true, isset($r['ok']));
$m = $meta($fuel);
pin('options, required and searchable are kept', array('Petrol,Diesel', 1, 1), array($row($fuel)['s_options'], (int) $row($fuel)['b_required'], (int) $row($fuel)['b_searchable']));
pin('the rule is kept', array('show_when' => array('field' => 'gearbox', 'op' => 'eq', 'value' => 'Automatic')), $m['rules'] ?? null);
pin('the cascade is kept', array('gearbox', array('Automatic' => array('Petrol', 'Diesel'))), array($m['cascade_parent'] ?? null, $m['cascade_map'] ?? null));
pin('width, class and help text are kept', array('half', 'fuel-box', 'Pick one'), array($m['width'] ?? null, $m['class'] ?? null, $m['help_text'] ?? null));
pin('both language names are kept (tags are stripped on the way in)', array('Fuel type', 'Carburant'), array($m['locale'][$en]['s_name'] ?? null, $m['locale']['fr_FR']['s_name'] ?? null));

harness_section('changing it');
$post = $posted($html);
$post['meta_s_name'][$en] = 'Fuel';
$post['field_required']   = '0';
unset($post['field_searchable']);
$post['rule_action']      = 'required_when';
$post['rule_op']          = 'filled';
$post['cfg_cascade_map']  = "Automatic: Petrol\n\nManual: Diesel, Petrol";
$post['field_slug']       = 'fuel-kind';
$post['b_hidden']         = '1';
$r = $save($post);
$m = $meta($fuel);
pin('required off, search filter off, slug and hidden saved', array(0, 0, 'fuel-kind', 1), array((int) $row($fuel)['b_required'], (int) $row($fuel)['b_searchable'], $row($fuel)['s_slug'], (int) ($m['b_hidden'] ?? 0)));
pin('"is filled" saves a rule with no value', array('required_when' => array('field' => 'gearbox', 'op' => 'filled')), $m['rules'] ?? null);
pin('the cascade map is parsed per line', array('Automatic' => array('Petrol'), 'Manual' => array('Diesel', 'Petrol')), $m['cascade_map'] ?? null);
$post['rule_action'] = '';
$post['cfg_cascade_parent'] = '';
$save($post);
$m = $meta($fuel);
pin('"Always show" and "Not cascading" clear the rule and the cascade', array(false, false, false), array(!empty($m['rules']), !empty($m['cascade_parent']), !empty($m['cascade_map'])));

harness_section('the reply');
$post['meta_s_name'][$en] = 'Fuel "kind" & more';
$post['field_required']   = '1';
$r = $save($post);
check('the reply carries the new row: name and type escaped, Required pill, field id', isset($r['row']) && str_contains($r['row'], 'Fuel &quot;kind&quot; &amp; more') && str_contains($r['row'], 'Dropdown')
    && str_contains($r['row'], 'Required') && str_contains($r['row'], 'data-field-id="' . $fuel . '"') && !str_contains($r['row'], '"kind"'), (string) ($r['row'] ?? ''));
$post['field_required'] = '0';
$r = $save($post);
check('Optional shows the Optional pill', str_contains((string) ($r['row'] ?? ''), 'Optional'), (string) ($r['row'] ?? ''));
pin('the old reply keys are still there', array(true, true, true), array(isset($r['ok']), isset($r['field_id']), isset($r['type_label'])));
$post['field_searchable'] = '1';
$hidden = $save($post);
$post['b_hidden'] = '0';
pin('the reply says whether the field is a search filter; a hidden one never is', array(false, true), array($hidden['filter'] ?? null, $save($post)['filter'] ?? null));

harness_section('refusals');
$bad = $post;
$bad['meta_s_name'] = array($en => '', 'fr_FR' => '');
$r = $save($bad);
pin('no name at all is refused', true, isset($r['error']) && !isset($r['row']));
$bad = $post;
$bad['s_options'] = '';
$bad['field_type'] = 'DROPDOWN';
$r = $save($bad);
pin('a dropdown with no options is refused', true, isset($r['error']));
$bad = $post;
$bad['field_type'] = 'TEXT';
$bad['s_options'] = 'a,b';
$save($bad);
pin('options are dropped from a text field', '', $row($fuel)['s_options']);
$set(array('id' => (string) $fuel, 'rule_action' => 'show_when', 'rule_field' => '"><script>', 'rule_op' => 'eq', 'field_type' => 'TEXT', 'meta_s_name' => array($en => 'Fuel')));
ob_start();
(new FieldAjax(new FieldEditorRecorder()))->editPost();
ob_end_clean();
pin('a rule target that is not a slug is dropped', true, empty($meta($fuel)['rules']));

harness_section('radio buttons');
$bad = $post;
$bad['field_type'] = 'RADIO';
$bad['s_options']  = '';
pin('radio buttons with no options are refused', true, isset($save($bad)['error']));
$bad['s_options'] = 'Yes,No';
$save($bad);
pin('radio buttons keep their options', 'Yes,No', $row($fuel)['s_options']);

harness_section('rules');
$post['rule_action'] = 'required_when';
$post['rule_field']  = 'gearbox';
$post['rule_op']     = 'eq';
$post['rule_value']  = 'Manual';
$save($post);
pin('required_when saves with its value', array('required_when' => array('field' => 'gearbox', 'op' => 'eq', 'value' => 'Manual')), $meta($fuel)['rules'] ?? null);
$both = array('show_when' => array('field' => 'gearbox', 'op' => 'neq', 'value' => 'None'), 'required_when' => array('field' => 'gearbox', 'op' => 'eq', 'value' => 'Manual'));
Field::getInstance()->updateJsonMeta($fuel, 'rules', $both);
scratchdb_forget_cache();
$r = $save($posted($editor($fuel, $formId)));
pin('a field with both rules keeps both through an untouched save', $both, $meta($fuel)['rules'] ?? null);
$post = $posted($editor($fuel, $formId));
$post['rule_action'] = '';
$save($post);
pin('Always show clears only the rule the editor showed', array('show_when' => $both['show_when']), $meta($fuel)['rules'] ?? null);

harness_section('a checkbox with a link to a page');
$terms = seed_page($admin, 'terms', 'Terms & "rules" <b>');
$mail  = seed_page($admin, 'email_secret', 'Mail text', 0, 1);
$admin->query("INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES ($terms, 'fr_FR', 'Conditions', 'x')");
$agree = seed_meta_field($admin, 'I agree', 'CHECKBOX', null, 'agree');
scratchdb_forget_cache();
/** The field as the post form prints it. */
$shown = static function (bool $search = false) use ($row, $meta, $agree): string {
    ob_start();
    FieldForm::meta($row($agree) + $meta($agree), $search);

    return (string) ob_get_clean();
};
$html = $editor($agree);
check('the editor lists the pages, and no email text', str_contains($html, '<option value="' . $terms . '">Terms &amp; &quot;rules&quot;') && !str_contains($html, 'Mail text'), $html);
check('a dropdown does not offer it', (bool) preg_match('/data-fb-types="CHECKBOX" hidden><label for="fb_cfg_link_page"/', $editor($gear)), $html);
check('with no page there is no link', !str_contains($shown(), '<a '), $shown());
$post = $posted($html);
$save(array('cfg_link_page' => (string) $terms, 'cfg_help_text' => 'Read them') + $post);
check('the saved page is selected', str_contains($editor($agree), '<option value="' . $terms . '" selected>'));
$out = $shown();
check('the post form shows the title as a link after the help text, escaped, in a new tab', (bool) preg_match('~Read them<br><a href="[^"]*' . $terms . '[^"]*" target="_blank" rel="noopener">Terms &amp; &quot;rules&quot;[^<]*</a></p>~', $out), $out);
$admin->query("UPDATE {$p}t_pages_description SET s_title = '' WHERE fk_i_pages_id = $terms AND fk_c_locale_code = '$en'");
check('an empty title in this language falls back to another one', str_contains($shown(), '>Conditions</a>'), $shown());
$admin->query("UPDATE {$p}t_pages_description SET s_title = '' WHERE fk_i_pages_id = $terms");
scratchdb_forget_cache();
check('a page with no title gives no link, and the editor lists its internal name', !str_contains($shown(), '<a ') && str_contains($editor($agree), '>terms</option>'), $shown());
check('the search form has no link', !str_contains($shown(true), '<a '), $shown(true));
Params::setParam('cfg_link_page', null);
$save(array('cfg_link_page' => (string) $mail) + $post);
check('an email text is never linked', !str_contains($shown(), '<a '), $shown());
$save(array('cfg_link_page' => '"><script>') + $post);
pin('a value that is no page is not kept', true, empty($meta($agree)['link_page']));
$save(array('cfg_link_page' => (string) $terms) + $post);
Page::getInstance()->deleteByPrimaryKey($terms);
check('a deleted page leaves the checkbox without a link', !str_contains($shown(), '<a ') && str_contains($shown(), 'type="checkbox"'), $shown());

harness_section('a plugin type with options');
osc_register_field_type('acme.swatch', array('label' => 'Swatch', 'storage' => 'TEXT', 'has_options' => true));
$colour = seed_meta_field($admin, 'Colour', 'TEXT', null, 'colour');
$admin->query("UPDATE {$p}t_meta_fields SET s_options = 'Red,Blue', s_meta = '{\"type\":\"acme.swatch\"}' WHERE pk_i_id = $colour");
scratchdb_forget_cache();
$html = $editor($colour);
check('its Options box is shown', (bool) preg_match('/data-fb-types="[^"]*\bacme\.swatch"><label for="s_options"/', $html), $html);
$post = $posted($html);
$save($post);
pin('an untouched save keeps its options and type', array('Red,Blue', 'TEXT', 'acme.swatch'), array($row($colour)['s_options'], $row($colour)['e_type'], $meta($colour)['type'] ?? null));
pin('it needs options too', true, isset($save(array('s_options' => ' ') + $post)['error']));
$save(array('rule_action' => 'show_when', 'rule_field' => 'gearbox', 'rule_op' => 'filled') + $post);
pin('a type with no settings of its own can still have a rule', array('show_when' => array('field' => 'gearbox', 'op' => 'filled')), $meta($colour)['rules'] ?? null);

harness_section('a field whose plugin is off');
$admin->query("UPDATE {$p}t_meta_fields SET e_type = 'RADIO', s_options = 'Red,Blue', s_meta = '{\"type\":\"gone.swatch\",\"shape\":\"round\"}' WHERE pk_i_id = $colour");
scratchdb_forget_cache();
$html = $editor($colour);
check('the type list has its type, selected', str_contains($html, '<option value="gone.swatch" selected>'), $html);
$post = $posted($html);
$post['meta_s_name'][$en] = 'Colour 2';
$post['s_options']        = '';
$r = $save($post);
pin('an edit saves the name and keeps the type, its storage, options and settings', array('Colour 2', 'RADIO', 'Red,Blue', 'gone.swatch', 'round'), array(
    $r['text'] ?? null, $row($colour)['e_type'], $row($colour)['s_options'], $meta($colour)['type'] ?? null, $meta($colour)['shape'] ?? null,
));
$save(array('field_type' => 'TEXT') + $post);
pin('it can still be changed to another type', array('TEXT', '', false), array($row($colour)['e_type'], $row($colour)['s_options'], isset($meta($colour)['type'])));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
