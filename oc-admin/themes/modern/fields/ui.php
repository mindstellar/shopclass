<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// The Forms screen's markup pieces, styled by scss/forms-builder.scss. Load with require_once.
// Each function returns a string; text is escaped, arguments named *Html are trusted markup.

/** One escaped attribute, or nothing when the value is empty. */
function cfields_ui_attr(string $name, $value): string
{
    return $value === '' || $value === null ? '' : ' ' . $name . '="' . osc_esc_html((string) $value) . '"';
}

/** Escaped attributes from name => value; true prints the bare name. */
function cfields_ui_attrs(array $attrs): string
{
    $out = '';
    foreach ($attrs as $name => $value) {
        $out .= $value === true ? ' ' . $name : cfields_ui_attr((string) $name, $value === false ? '' : $value);
    }

    return $out;
}

/** The data attributes that say which form or built-in form a card or list belongs to. */
function cfields_ui_target(array $t): string
{
    return cfields_ui_attr('data-fb-form', $t['form'] ?? '') . cfields_ui_attr('data-fb-builtin', $t['builtin'] ?? '')
        . cfields_ui_attr('data-fb-group', $t['group'] ?? '');
}

/** A bootstrap icon, hidden from screen readers; the words beside it carry the meaning. $class adds more classes. */
function cfields_ui_icon(string $icon, string $class = ''): string
{
    return '<i class="bi ' . osc_esc_html(trim($icon . ' ' . $class)) . '" aria-hidden="true"></i>';
}

/** A button. $kind: save, cancel, add, plain, danger or link. $attrs adds attributes; a class adds to the kind's own. */
function cfields_ui_btn(string $kind, string $label, array $attrs = array(), string $icon = ''): string
{
    $kinds = array(
        'save'   => 'btn btn-submit',
        'cancel' => 'btn btn-dim',
        'add'    => 'btn btn-outline-primary btn-sm',
        'plain'  => 'btn btn-outline-secondary btn-sm',
        'danger' => 'btn btn-outline-danger btn-sm',
        'link'   => 'btn btn-link btn-sm p-0',
    );
    $attrs['class'] = trim($kinds[$kind] . ' ' . ($attrs['class'] ?? ''));

    return '<button' . cfields_ui_attrs(array_merge(array('type' => 'button'), $attrs)) . '>'
        . ($icon !== '' ? cfields_ui_icon($icon) . ' ' : '') . osc_esc_html($label) . '</button>';
}

/** A text box. $attrs adds attributes such as type, placeholder or maxlength. */
function cfields_ui_input(string $id, string $name, string $value, array $attrs = array()): string
{
    return '<input' . cfields_ui_attrs(array_merge(array('type' => 'text', 'id' => $id, 'name' => $name, 'class' => 'form-control form-control-sm'), $attrs))
        . ' value="' . osc_esc_html($value) . '">';
}

/** A select. $options is value => text. */
function cfields_ui_select(string $id, string $name, array $options, string $current, array $attrs = array()): string
{
    $out = '<select' . cfields_ui_attrs(array_merge(array('id' => $id, 'name' => $name, 'class' => 'form-select form-select-sm'), $attrs)) . '>';
    foreach ($options as $value => $text) {
        $out .= '<option value="' . osc_esc_html((string) $value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . osc_esc_html((string) $text) . '</option>';
    }

    return $out . '</select>';
}

/**
 * A pane head: title and sub line, with Back and Close when it heads an editor. The summary head has
 * "More actions" instead; it stays hidden until a script gives it a form to open (data-fb-form).
 */
function cfields_ui_pane_head(string $title, string $sub = '', bool $editor = true): string
{
    $back  = '<button type="button" class="fb-back" aria-label="' . osc_esc_html(__('Back')) . '">' . cfields_ui_icon('bi-arrow-left') . '</button>';
    $close = '<button type="button" class="fb-x" aria-label="' . osc_esc_html(__('Close')) . '">' . cfields_ui_icon('bi-x-lg') . '</button>';
    $more  = '<button type="button" class="fb-icon-btn fb-more" data-fb-edit="form" aria-label="' . osc_esc_html(__('More actions')) . '">' . cfields_ui_icon('bi-three-dots') . '</button>';

    return '<div class="fb-pane-head">' . ($editor ? $back : '')
        . '<div class="fb-pane-title"><h2 id="fb-pane-title" tabindex="-1">' . osc_esc_html($title) . '</h2>'
        . ($sub !== '' ? '<p>' . osc_esc_html($sub) . '</p>' : '') . '</div>' . ($editor ? $close : $more) . '</div>';
}

/** The pane's Edit and Preview tabs and their panels; the Preview panel is filled when shown. With $tabs false (no form to preview) only the body. */
function cfields_ui_pane_panels(string $bodyHtml, bool $tabs = true): string
{
    if (!$tabs) {
        return '<div class="fb-pane-body" id="fb-panel-edit">' . $bodyHtml . '</div>';
    }
    $strip = '';
    foreach (array('edit' => array(__('Edit'), 'bi-sliders'), 'preview' => array(__('Preview'), 'bi-eye')) as $id => $tab) {
        $strip .= '<button type="button" role="tab" id="fb-tab-' . $id . '" class="fb-pane-tab" data-fb-tab="' . $id . '" aria-controls="fb-panel-' . $id . '"'
            . ' aria-selected="' . ($id === 'edit' ? 'true' : 'false') . '">' . cfields_ui_icon($tab[1]) . ' ' . osc_esc_html($tab[0]) . '</button>';
    }

    return '<div class="fb-pane-tabs" role="tablist" aria-label="' . osc_esc_html(__('Edit or preview')) . '">' . $strip . '</div>'
        . '<div class="fb-pane-body" id="fb-panel-edit" role="tabpanel" aria-labelledby="fb-tab-edit">' . $bodyHtml . '</div>'
        . '<div class="fb-preview-panel" id="fb-panel-preview" role="tabpanel" aria-labelledby="fb-tab-preview" hidden></div>';
}

/** An editor in the side pane: head, tabs, body, and a foot with Save, Cancel and a note for "Saving...". */
function cfields_ui_pane(string $title, string $sub, string $bodyHtml, bool $tabs = true): string
{
    return cfields_ui_pane_head($title, $sub) . cfields_ui_pane_panels($bodyHtml, $tabs) . '<div class="fb-pane-foot">'
        . cfields_ui_btn('save', __('Save changes'), array('type' => 'submit'))
        . cfields_ui_btn('cancel', __('Cancel'), array('class' => 'fb-cancel'))
        . '<span class="fb-quiet fb-save-note" role="status"></span></div>';
}

/** A pane section with its heading; $endHtml sits at the heading's far end (a language picker, a link). */
function cfields_ui_sec(string $title, string $bodyHtml, string $endHtml = ''): string
{
    return '<section class="fb-sec"><div class="fb-sec-head"><h3 class="fb-sec-title">' . osc_esc_html($title) . '</h3>' . $endHtml . '</div>'
        . $bodyHtml . '</section>';
}

/** A closed section whose summary shows its current value. */
function cfields_ui_fold(string $title, string $value, string $bodyHtml): string
{
    return '<details class="fb-fold"><summary><b>' . osc_esc_html($title) . '</b>'
        . '<span class="fb-fold-value">' . osc_esc_html($value) . '</span></summary><div class="fb-fold-body">' . $bodyHtml . '</div></details>';
}

/** A label, a control ($controlHtml) and an optional hint. $for is the control's id; $attrs are trusted attributes for the wrapper. */
function cfields_ui_field(string $label, string $controlHtml, string $hint = '', string $for = '', string $attrs = ''): string
{
    return '<div class="fb-field"' . $attrs . '><label' . cfields_ui_attr('for', $for) . '>' . osc_esc_html($label) . '</label>' . $controlHtml
        . ($hint !== '' ? '<p class="fb-hint">' . osc_esc_html($hint) . '</p>' : '') . '</div>';
}

/** A checkbox with its label and an optional hint. */
function cfields_ui_check(string $name, string $label, bool $checked, string $hint = '', string $value = '1'): string
{
    return '<label class="fb-check"><input type="checkbox"' . cfields_ui_attr('name', $name) . ' value="' . osc_esc_html($value) . '"' . ($checked ? ' checked' : '') . '>'
        . '<span>' . osc_esc_html($label) . ($hint !== '' ? '<small class="fb-hint">' . osc_esc_html($hint) . '</small>' : '') . '</span></label>';
}

/** The icons of the three ways to show a field, by mode. */
const CFIELDS_UI_MODE_ICONS = array('required' => 'bi-circle-fill', 'optional' => 'bi-circle', 'off' => 'bi-eye-slash');

/**
 * The shared segmented switch as a radio group. $options is value => label; ids are built from $name.
 * $icons is value => icon name for the options that show one.
 */
function cfields_ui_segmented(string $name, array $options, string $current, string $label, array $icons = array()): string
{
    $out = '<div class="osc-segmented" role="radiogroup"' . cfields_ui_attr('aria-label', $label) . '>';
    $i   = 0;
    foreach ($options as $value => $text) {
        $id   = 'fb-seg-' . preg_replace('/[^A-Za-z0-9_-]/', '', $name) . '-' . $i++;
        $out .= '<input type="radio" id="' . osc_esc_html($id) . '"' . cfields_ui_attr('name', $name) . ' value="' . osc_esc_html((string) $value) . '"'
            . ((string) $value === $current ? ' checked' : '') . '><label for="' . osc_esc_html($id) . '">'
            . (isset($icons[$value]) ? cfields_ui_icon($icons[$value]) . ' ' : '') . osc_esc_html((string) $text) . '</label>';
    }

    return $out . '</div>';
}

/** The language picker for a section heading. $locales is code => [name, hasSavedWords]. */
function cfields_ui_lang(array $locales, string $current): string
{
    $out = '<label class="fb-lang">' . osc_esc_html(__('Language')) . ' <select class="form-select form-select-sm" data-fb-lang>';
    foreach ($locales as $code => $info) {
        $out .= '<option value="' . osc_esc_html((string) $code) . '"' . ((string) $code === $current ? ' selected' : '') . '>'
            . osc_esc_html((string) $info[0] . ($info[1] ? ' •' : '')) . '</option>';
    }

    return $out . '</select></label>';
}

/** The quiet one-line message used for empty lists and small notices. */
function cfields_ui_quiet(string $text): string
{
    return '<p class="fb-quiet">' . osc_esc_html($text) . '</p>';
}

/** A wrapping list of name chips, the look of the Built in tag. */
function cfields_ui_chips(array $names): string
{
    return '<ul class="fb-chips"><li>' . implode('</li><li>', array_map('osc_esc_html', $names)) . '</li></ul>';
}

/**
 * One link in the navigator. $o: href, name, count (optional), sub (a line under the name), current,
 * icon (before the name, for the "more" links), lock (a built-in form), warn (a form shown nowhere).
 */
function cfields_ui_nav_item(array $o): string
{
    return '<li><a class="fb-nav-item"' . cfields_ui_attr('href', $o['href']) . (empty($o['current']) ? '' : ' aria-current="true"') . '><span class="fb-nav-name">'
        . (($o['icon'] ?? '') !== '' ? cfields_ui_icon((string) $o['icon'], 'fb-nav-lead') : '') . osc_esc_html((string) $o['name'])
        . (empty($o['lock']) ? '' : cfields_ui_icon('bi-lock-fill')) . (empty($o['warn']) ? '' : cfields_ui_icon('bi-exclamation-circle', 'fb-warn'))
        . (($o['sub'] ?? '') !== '' ? '<small>' . osc_esc_html((string) $o['sub']) . '</small>' : '') . '</span>'
        . (isset($o['count']) ? osc_admin_count((int) $o['count']) : '') . '</a></li>';
}

/**
 * A form's card. $o: form (a custom form's id) or builtin (a built-in form's id, adds the "Built in" tag), title, count, class (more classes),
 * metaHtml (line under the title), actionsHtml, empty (the foot line when the form has no fields).
 */
function cfields_ui_card(array $o, string $bodyHtml, string $footHtml = ''): string
{
    // A built-in form has one list per group, so only a custom form's single list has an id to point at.
    $rows = isset($o['form']) ? ' aria-controls="fb-rows-' . osc_esc_html(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $o['form'])) . '"' : '';

    return '<section class="fb-card' . (($o['class'] ?? '') !== '' ? ' ' . osc_esc_html((string) $o['class']) : '') . '"' . cfields_ui_target($o) . (($o['empty'] ?? '') !== '' ? ' data-fb-empty="' . osc_esc_html((string) $o['empty']) . '"' : '') . '><div class="fb-card-head">'
        . '<button type="button" class="fb-toggle" aria-expanded="true"' . $rows . ' aria-label="' . osc_esc_html(__('Collapse or expand this form')) . '">'
        . '<i class="bi bi-chevron-down" aria-hidden="true"></i></button>'
        . '<div class="fb-card-heading"><h2 class="fb-card-title">' . osc_esc_html((string) $o['title'])
        . (empty($o['builtin']) ? '' : ' <span class="fb-tag">' . cfields_ui_icon('bi-lock-fill') . ' ' . osc_esc_html(__('Built in')) . '</span>')
        . osc_admin_count((int) ($o['count'] ?? 0)) . '</h2>'
        . (($o['metaHtml'] ?? '') !== '' ? '<p class="fb-card-meta">' . $o['metaHtml'] . '</p>' : '') . '</div>'
        . (($o['actionsHtml'] ?? '') !== '' ? '<div class="fb-card-actions">' . $o['actionsHtml'] . '</div>' : '')
        . '</div>' . $bodyHtml . ($footHtml !== '' ? '<div class="fb-card-foot">' . $footHtml . '</div>' : '') . '</section>';
}

/** The list a card's rows sit in. $t: form or builtin (the id), optional group. */
function cfields_ui_rows(array $t, string $rowsHtml): string
{
    $id = isset($t['form']) ? ' id="fb-rows-' . osc_esc_html(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $t['form'])) . '"' : '';

    return '<ul class="fb-rows"' . $id . cfields_ui_target($t) . '>' . $rowsHtml . '</ul>';
}

/** The button that moves a row, or a group of rows with $class. */
function cfields_ui_grip(string $name, string $class = ''): string
{
    return '<button type="button" class="fb-grip' . $class . '" title="' . osc_esc_html(__('Drag to reorder, or focus and use the arrow keys')) . '" aria-label="'
        . osc_esc_html(sprintf(__('Reorder %s with the arrow keys'), $name)) . '"><i class="bi bi-grip-vertical" aria-hidden="true"></i></button>';
}

/** The row that marks where a built-in form prints the site's own fields. It moves, and has nothing to edit. */
function cfields_ui_slot_row(string $builtinId, string $name, string $label): string
{
    return '<li class="fb-row fb-row-slot"' . cfields_ui_attr('data-fb-builtin', $builtinId) . cfields_ui_attr('data-fb-field', $name) . '>' . cfields_ui_grip($label)
        . '<span class="fb-name"><b>' . osc_esc_html($label) . '</b><small>' . osc_esc_html(__('The fields of your own forms show here.')) . '</small></span></li>';
}

/**
 * One field, built-in or custom. $o: name, sub, type, mode (required, optional, off), selected, and
 * either id (a custom field) or builtin + field (a built-in field's form and name).
 */
function cfields_ui_row(array $o): string
{
    $words = \mindstellar\form\FormRegistry::modeWords();
    $state = array('required' => 'new', 'optional' => 'read', 'off' => 'inactive');
    $mode  = (string) ($o['mode'] ?? 'optional');
    $name  = (string) $o['name'];
    $sel   = !empty($o['selected']);
    $data  = isset($o['id']) ? cfields_ui_attr('data-field-id', $o['id'])
        : cfields_ui_attr('data-fb-builtin', $o['builtin'] ?? '') . cfields_ui_attr('data-fb-field', $o['field'] ?? '');

    return '<li class="fb-row' . ($mode === 'off' ? ' is-off' : '') . ($sel ? ' is-selected' : '') . '"' . $data . '>'
        . cfields_ui_grip($name)
        . '<button type="button" class="fb-open" aria-expanded="' . ($sel ? 'true' : 'false') . '" aria-controls="fb-pane">'
        . '<span class="fb-name"><b>' . osc_esc_html($name) . '</b>' . (($o['sub'] ?? '') !== '' ? '<small>' . osc_esc_html((string) $o['sub']) . '</small>' : '') . '</span>'
        . '<span class="fb-type">' . osc_esc_html((string) ($o['type'] ?? '')) . '</span>'
        . \mindstellar\admin\ui\Form::statusBadge($state[$mode] ?? 'read', osc_esc_html($words[$mode][0] ?? $words['optional'][0])) . '<i class="bi bi-chevron-right fb-chev" aria-hidden="true"></i></button></li>';
}

/** The row of one built-in field, with its saved label, sub line and mode. */
function cfields_ui_builtin_row(string $builtinId, string $name): string
{
    $settings = new \mindstellar\form\FormSettings();

    return cfields_ui_row(array(
        'builtin' => $builtinId,
        'field'   => $name,
        'name'    => $settings->label($builtinId, $name, osc_current_admin_locale()),
        'sub'     => $settings->sub($builtinId, $name),
        'mode'    => $settings->mode($builtinId, $name),
    ));
}

/** The Layout and code fold's one-line value, for example "Auto width · no CSS class". */
function cfields_ui_layout_value(string $width, string $class): string
{
    $words = array('' => __('Auto width'), 'full' => __('Full width'), 'half' => __('Half width'));

    return ($words[$width] ?? $words['']) . ' · ' . ($class !== '' ? $class : __('no CSS class'));
}

/** The Width and CSS class fields of a field editor. $width is '' for Auto; $autoLabel is the Auto choice's text. */
function cfields_ui_width_class(string $width, string $autoLabel, string $class): string
{
    return cfields_ui_field(__('Width'), cfields_ui_segmented('width', array('' => $autoLabel, 'full' => __('Full'), 'half' => __('Half')), $width, __('Width')))
        . cfields_ui_field(
            __('CSS class'),
            cfields_ui_input('cf_class', 'class', $class, array('maxlength' => '100')),
            __('Class names separated by spaces; letters, digits, - and _.'),
            'cf_class'
        );
}

/** One type button of the Add field popover and its grid. Types come from the registry; a type with no icon gets a text-box icon. */
function cfields_ui_type_grid(): string
{
    $out = '<div class="fb-types">';
    foreach (osc_field_types() as $id => $spec) {
        $icon = (string) ($spec['icon'] ?? '');
        $out .= '<button type="button" class="fb-type-btn" data-fb-type="' . osc_esc_html((string) $id) . '">'
            . cfields_ui_icon('bi-' . ($icon !== '' ? $icon : 'input-cursor')) . '<span>' . osc_esc_html(\mindstellar\fields\FieldTypeRegistry::label((string) $id)) . '</span></button>';
    }

    return $out . '</div>';
}

/**
 * The Add field popover, printed once in a template and copied next to each Add field button; forms-add.js sets its title and id.
 * With $reuse it also lists the fields to reuse, one `li > button.fb-reuse-item[data-fb-reuse]` per field, filled by the script.
 */
function cfields_ui_pop(bool $reuse = true): string
{
    $hint = osc_esc_html($reuse ? __('Find a field, or name a new one') : __('Enter field name'));

    return '<div class="fb-pop" role="dialog" aria-label="' . osc_esc_html(__('Add a field')) . '" hidden>'
        . '<label class="fb-pop-search"><span class="visually-hidden">' . $hint . '</span>' . cfields_ui_icon($reuse ? 'bi-search' : 'bi-input-cursor-text')
        . '<input type="' . ($reuse ? 'search' : 'text') . '" class="form-control form-control-sm" autocomplete="off" placeholder="' . $hint . '"></label>'
        . '<p class="fb-pop-error fb-quiet" role="alert" hidden></p>'
        . '<h4 class="fb-pop-title">' . osc_esc_html(__('Create a new field as')) . '</h4>' . cfields_ui_type_grid()
        . ($reuse ? '<h4 class="fb-pop-title">' . osc_esc_html(__('Or reuse a field you already have')) . '</h4><ul class="fb-reuse"></ul>' : '') . '</div>';
}

/** One field of the preview. $o: label, controlHtml (trusted), help, req, half, on, key (the field's id or name). */
function cfields_ui_pv_field(array $o): string
{
    return '<div class="fb-pv-field' . (empty($o['half']) ? '' : ' is-half') . (empty($o['on']) ? '' : ' is-on') . '"' . cfields_ui_attr('data-fb-pv', $o['key'] ?? '') . '>'
        . '<label>' . osc_esc_html((string) $o['label']) . (empty($o['req']) ? '' : ' <span class="fb-req" aria-label="' . osc_esc_html(__('required')) . '">*</span>') . '</label>'
        . ($o['controlHtml'] ?? '') . (($o['help'] ?? '') !== '' ? '<small class="fb-hint">' . osc_esc_html((string) $o['help']) . '</small>' : '') . '</div>';
}

/** A form's preview: its name and the fields ($fieldsHtml, from cfields_ui_pv_field). It cannot be clicked or typed in. */
function cfields_ui_preview(string $title, string $fieldsHtml, string $hint): string
{
    return '<p class="fb-hint">' . osc_esc_html($hint) . '</p><div class="fb-preview" inert><h3>' . osc_esc_html($title) . '</h3><div class="fb-pv-grid">' . $fieldsHtml . '</div></div>';
}

/** A category's subcategories in the tree. */
function cfields_ui_tree_kids(array $node): array
{
    return is_array($node['categories'] ?? null) ? $node['categories'] : array();
}

/** The category checkboxes of one level of the tree, and below them each parent's children. */
function cfields_ui_tree_level(array $nodes, array $selected): string
{
    $out = '<ul>';
    foreach ($nodes as $node) {
        $id       = (int) $node['pk_i_id'];
        $children = cfields_ui_tree_kids($node);
        $out     .= '<li><div class="fb-tree-row">'
            . ($children !== array() ? '<button type="button" class="fb-tree-fold" aria-expanded="false" aria-label="' . osc_esc_html(sprintf(__('Subcategories of %s'), (string) $node['s_name'])) . '">' . cfields_ui_icon('bi-chevron-right') . '</button>' : '<span class="fb-tree-fold"></span>')
            . '<label class="fb-check"><input type="checkbox" name="categories[]" value="' . $id . '"' . (in_array($id, $selected, true) ? ' checked' : '') . '><span>' . osc_esc_html((string) $node['s_name']) . '</span></label>'
            . '<span class="fb-tree-n"></span></div>' . ($children !== array() ? cfields_ui_tree_level($children, $selected) : '') . '</li>';
    }

    return $out . '</ul>';
}

/** How many categories sit in this tree, at every level. */
function cfields_ui_tree_size(array $nodes): int
{
    $n = 0;
    foreach ($nodes as $node) {
        $n += 1 + cfields_ui_tree_size(cfields_ui_tree_kids($node));
    }

    return $n;
}

/** The category tree for a form: the whole category tree with the selected ids ticked. Posts categories[]. */
function cfields_ui_cat_tree(array $tree, array $selected): string
{
    $selected = array_map('intval', $selected);
    $total    = cfields_ui_tree_size($tree);

    return '<div class="fb-tree"><div class="fb-tree-top"><span data-fb-tree-count>'
        . osc_esc_html(sprintf(__('%1$d of %2$d selected'), count($selected), $total)) . '</span>'
        . '<input type="search" class="form-control form-control-sm" autocomplete="off" aria-label="' . osc_esc_html(__('Find a category')) . '" placeholder="' . osc_esc_html(__('Find a category')) . '"></div>'
        . ($tree === array() ? cfields_ui_quiet(__('There are no categories yet.')) : cfields_ui_tree_level($tree, $selected)) . '</div>';
}

/** The "Show it on these categories" field: the category tree, its label and hint. Used by the New form dialog and the form editor. */
function cfields_ui_cat_field(array $tree, array $selected): string
{
    $label = __('Show it on these categories');

    return cfields_ui_field($label, cfields_ui_cat_tree($tree, $selected), __('Subcategories are included when you tick a parent.'), '', ' role="group" aria-label="' . osc_esc_html($label) . '"');
}

/** The All fields table, hidden while it has no rows. $rows: id, name, type (label), forms (names; none prints "In no form"), filter (bool), position (the saved order). */
function cfields_ui_fields_table(array $rows): string
{
    $body = array();
    foreach ($rows as $row) {
        $used   = $row['forms'] === array() ? '<span class="fb-none">' . cfields_ui_icon('bi-exclamation-circle') . ' ' . osc_esc_html(__('In no form')) . '</span>'
            : cfields_ui_chips($row['forms']);
        $body[] = array(
            'attrs' => array('data-field-id' => (string) $row['id'], 'data-fb-used' => $row['forms'] === array() ? '0' : '1', 'data-fb-filter' => $row['filter'] ? '1' : '0', 'data-fb-position' => (string) $row['position']),
            'cells' => array(
                'field'  => array('html' => '<button type="button" class="fb-table-open">' . osc_esc_html((string) $row['name']) . '</button>'),
                'type'   => array('html' => osc_esc_html((string) $row['type'])),
                'used'   => array('html' => $used),
                'filter' => array('html' => $row['filter'] ? osc_esc_html(__('Yes')) : '—'),
            ),
        );
    }
    ob_start();
    osc_admin_table(
        array(
            'field'  => __('Field'),
            'type'   => array('label' => __('Type'), 'td_class' => 'fb-type'),
            'used'   => __('Used in'),
            'filter' => array('label' => __('Filter'), 'class' => 'fb-filter', 'td_class' => 'fb-type'),
        ),
        $body,
        array('class' => 'fb-table', 'wrap' => false)
    );

    return '<div class="fb-table-wrap" data-fb-yes="' . osc_esc_html(__('Yes')) . '"' . ($rows === array() ? ' hidden' : '') . '>' . ob_get_clean() . '</div>';
}
