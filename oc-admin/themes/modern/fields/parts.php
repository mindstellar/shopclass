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

// The parts every Forms tab shares: page head and tabs, navigator, field row and the script config.
// Load with require_once.
require_once __DIR__ . '/ui.php';

use mindstellar\fields\FieldTypeRegistry;

/** The names of the forms that hold each field, as field id => form id => name. $forms: pk_i_id, s_name, field_ids. */
function cfields_forms_by_field(array $forms): array
{
    $byField = array();
    foreach ($forms as $form) {
        foreach ((array) $form['field_ids'] as $fieldId) {
            $byField[(int) $fieldId][(int) $form['pk_i_id']] = (string) $form['s_name'];
        }
    }

    return $byField;
}

/** One custom field's row. $alsoIn names the other forms that hold the field. */
function cfields_field_row(array $field, array $alsoIn = array()): string
{
    return cfields_ui_row(array(
        'id'   => (int) $field['pk_i_id'],
        'name' => (string) $field['s_name'],
        'type' => FieldTypeRegistry::label(osc_field_resolve_type($field)),
        'mode' => !empty($field['b_required']) ? 'required' : 'optional',
        'sub'  => $alsoIn !== array() ? sprintf(__('Also in %s'), implode(', ', $alsoIn)) : '',
    ));
}

/** The main button can sit in the page header or beside the tabs. */
function cfields_page_action(string $current): void
{
    if ($current === 'forms') {
        osc_admin_action_button(array('label' => __('New form'), 'icon' => 'bi-plus-lg', 'variant' => 'primary', 'attrs' => array('id' => 'add-form-button', 'data-fb-new' => 'form')));
    } else { ?>
            <div class="fb-add"><?php osc_admin_action_button(array('label' => __('Add field'), 'icon' => 'bi-plus-lg', 'variant' => 'primary', 'attrs' => array('data-fb-add' => '', 'aria-haspopup' => 'dialog', 'aria-expanded' => 'false'))); ?></div>
            <?php }
}

/**
 * The page head: intro line and the tab's main button, then the tabs. $current is forms (search and New form) or fields (Add field).
 */
function cfields_page_head(string $current, int $formCount, int $fieldCount): void
{
    $base = osc_admin_base_url(true) . '?page=cfields';
    ?>
    <div class="fb-head">
        <p class="fb-intro"><?php echo osc_esc_html(__("Edit your site's forms: rename or switch off built-in fields, and add your own.")); ?></p>
        <div class="fb-head-actions">
            <?php if ($current === 'forms') { ?>
            <label class="fb-search"><span class="visually-hidden"><?php _e('Find a field or form'); ?></span>
                <?php echo cfields_ui_icon('bi-search'); ?>
                <input type="search" class="form-control form-control-sm" id="fb-search" autocomplete="off" placeholder="<?php echo osc_esc_html(__('Find a field or form')); ?>">
            </label>
                <?php }
            if (!AdminThemes::getInstance()->supports('header-actions')) {
                cfields_page_action($current);
            } ?>
        </div>
    </div>
    <?php osc_admin_tab_nav(array(
        array('label' => __('Forms'), 'url' => $base, 'active' => $current === 'forms', 'count' => $formCount),
        array('label' => __('All fields'), 'url' => $base . '&action=fields', 'active' => $current === 'fields', 'count' => $fieldCount),
    ), '', array('aria_label' => __('Forms')));
}

/** The names of a form's categories, in the order saved. */
function cfields_category_names(array $categoryIds, array $catNames): array
{
    $names = array();
    foreach ($categoryIds as $cid) {
        if (isset($catNames[(int) $cid])) {
            $names[] = (string) $catNames[(int) $cid];
        }
    }

    return $names;
}

/**
 * The "Shown on: ..." line of a custom form: the first names, then "+N" for the rest; a click opens the form editor.
 * The script refills the two spans after a save.
 */
function cfields_form_cats(array $names): string
{
    return '<button type="button" class="fb-cats' . ($names === array() ? ' is-none' : '') . '" data-fb-edit="form">'
        . cfields_ui_icon('bi-tags') . cfields_ui_icon('bi-exclamation-circle')
        . '<span class="fb-cats-names">' . osc_esc_html(__('Shown on') . ': ' . implode(', ', array_slice($names, 0, 3))) . '</span>'
        . '<span class="fb-cats-more">' . (count($names) > 3 ? ' +' . (count($names) - 3) : '') . '</span>'
        . '<span class="fb-cats-none">' . osc_esc_html(__('Not shown anywhere yet')) . ' · <u>' . osc_esc_html(__('Choose categories')) . '</u></span></button>';
}

/**
 * One custom form's card from $form (pk_i_id, s_name, field_ids, category_ids) and its drawn rows.
 * The page's card template is this with __id__ and __name__ in place of the id and name.
 */
function cfields_form_card(array $form, string $rowsHtml, array $catNames): string
{
    $fid   = (string) $form['pk_i_id'];
    $cats  = cfields_category_names((array) $form['category_ids'], $catNames);
    $empty = $cats === array() ? __('No fields yet.') : sprintf(__('No fields yet. Fields you add show on %s listings.'), implode(', ', array_slice($cats, 0, 3)));
    $more  = sprintf(__('More actions for %s'), (string) $form['s_name']);

    return cfields_ui_card(
        array(
            'form'        => $fid,
            'title'       => (string) $form['s_name'],
            'count'       => count((array) $form['field_ids']),
            'empty'       => $empty,
            'metaHtml'    => cfields_form_cats($cats),
            'actionsHtml' => '<span class="fb-save-note fb-quiet" role="status"></span><button type="button" class="fb-icon-btn" data-fb-edit="form" aria-label="'
                . osc_esc_html($more) . '" title="' . osc_esc_html(__('Rename, categories, use as a block, delete')) . '">' . cfields_ui_icon('bi-three-dots') . '</button>',
        ),
        cfields_ui_rows(array('form' => $fid), $rowsHtml),
        '<div class="fb-add">' . cfields_ui_btn('add', __('Add field'), array('data-fb-add' => true, 'aria-haspopup' => 'dialog', 'aria-expanded' => 'false'), 'bi-plus-lg')
            . '</div>' . ($rowsHtml === '' ? cfields_ui_quiet($empty) : '')
    );
}

/**
 * The part of the summary pane that follows the current form: its name, counts and categories.
 * $formId is a custom form's id ("0" for a form made on this visit), empty for a built-in form.
 */
function cfields_summary_part(string $name, int $fields, int $required, array $chips, string $formId = ''): string
{
    $change = $formId !== '' ? cfields_ui_btn('link', __('Change'), array('data-fb-edit' => 'form', 'data-fb-form' => $formId)) : '';

    return '<p class="fb-summary"><b>' . osc_esc_html($name) . '</b> · '
        . osc_esc_html(sprintf(_n('%d field', '%d fields', $fields), $fields) . ' · ' . sprintf(__('%d required'), $required)) . '</p>'
        . cfields_ui_sec(
            __('Shown on'),
            $chips === array() ? cfields_ui_quiet(__('Not shown anywhere yet')) : cfields_ui_chips($chips),
            $change
        );
}

/**
 * The navigator items for every built-in form, then every custom form, linking to its card on the Forms tab.
 * $forms: pk_i_id, s_name, field_ids, category_ids. $current names the item to mark ("builtin-<id>" or "form-<id>"; "" marks none).
 */
function cfields_form_nav_items(array $builtins, array $forms, array $catNames, string $current = ''): array
{
    $base  = osc_admin_base_url(true) . '?page=cfields';
    $items = array();
    foreach ($builtins as $builtinId => $spec) {
        $items[] = array('href' => $base . '#fb-builtin-' . $builtinId, 'name' => (string) $spec['title'], 'count' => count($spec['fields']), 'current' => $current === 'builtin-' . $builtinId, 'lock' => true);
    }
    foreach ($forms as $form) {
        $id      = (string) $form['pk_i_id'];
        $shown   = cfields_category_names((array) $form['category_ids'], $catNames) !== array();
        $items[] = array('href' => $base . '#fb-form-' . $id, 'name' => (string) $form['s_name'], 'sub' => $shown ? '' : __('Not shown anywhere yet'), 'warn' => !$shown, 'count' => count((array) $form['field_ids']), 'current' => $current === 'form-' . $id);
    }

    return $items;
}

/**
 * The navigator: one link per form ($items, see cfields_ui_nav_item), then All fields.
 * $current is forms or fields; fields marks the All fields link.
 */
function cfields_nav(array $items, string $current, int $fieldCount): void
{
    $base = osc_admin_base_url(true) . '?page=cfields';
    ?>
        <nav class="fb-nav" aria-label="<?php echo osc_esc_html(__('Forms')); ?>">
            <h2 class="fb-nav-title"><?php _e('Forms'); ?></h2>
            <ul>
                <?php echo implode('', array_map('cfields_ui_nav_item', $items)); ?>
            </ul>
            <ul class="fb-nav-more">
                <?php echo cfields_ui_nav_item(array('href' => $base . '&action=fields', 'name' => __('All fields'), 'icon' => 'bi-collection', 'count' => $fieldCount, 'current' => $current === 'fields')); ?>
            </ul>
        </nav>
    <?php
}

/**
 * Everything the scripts read from #fb-config: addresses, the CSRF query, words, and every field for the
 * Add field popover. A reuse entry holds its finished row, so the browser never builds row markup.
 */
function cfields_config(array $fields, array $forms, array $catNames): array
{
    $byField = cfields_forms_by_field($forms);
    $reuse   = array();
    foreach ($fields as $f) {
        $id      = (int) $f['pk_i_id'];
        $reuse[] = array(
            'id'   => $id,
            'name' => (string) $f['s_name'],
            'type' => FieldTypeRegistry::label(osc_field_resolve_type($f)),
            'row'  => cfields_field_row($f, $byField[$id] ?? array()),
        );
    }

    return array(
        'base'     => osc_admin_base_url(true),
        'csrf'     => osc_csrf_token_url(),
        'catNames' => (object) $catNames,
        'forms'    => (object) array_column($forms, 's_name', 'pk_i_id'),
        'fields'   => $reuse,
        'strings'  => array(
            'ajaxError'  => __('The request failed. Check your connection and try again.'),
            'nameNeeded' => __('Give it a name.'),
            'saving'     => __('Saving…'),
            'saved'      => __('Saved'),
            'fieldsN'    => \mindstellar\admin\AdminText::pluralForms(static fn (int $n): string => _n('%d field', '%d fields', $n)),
            'required'   => __('%d required'),
            'shownOn'    => __('Shown on'),
            'inForms'    => __('In %s'),
            'notInForm'  => __('Not in any form'),
            'notShown'   => __('Not shown anywhere yet'),
            'autoWidth'  => __('Auto width'),
            'fullWidth'  => __('Full width'),
            'halfWidth'  => __('Half width'),
            'noClass'    => __('no CSS class'),
            'alwaysShown' => __('Always shown'),
            'rules'      => \mindstellar\admin\ui\RuleText::sentences(),
            'hiddenFromVisitors' => __('Hidden from visitors'),
            'visibleToVisitors'  => __('Visible to visitors'),
            'moved'      => __('Moved to position %1$d of %2$d.'),
            'allAdded'   => __('Every field is already in this form.'),
            'addFieldTo' => __('Add a field to %s'),
            'createNew'  => __('Create a new field as'),
            'createAs'   => __('Create “%s” as'),
            'typeNameFirst' => __('Type a name first.'),
            'fieldsMatch' => \mindstellar\admin\AdminText::pluralForms(static fn (int $n): string => _n('%d field matches', '%d fields match', $n)),
            'newForm'    => __('New form'),
            'noFields'   => __('No fields yet.'),
            'noMatch'    => __('Nothing matches.'),
            'treeCount'  => __('%1$d of %2$d selected'),
            'treeSome'   => __('%1$d · %2$d selected'),
        ),
    );
}
