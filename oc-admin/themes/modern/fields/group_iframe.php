<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__ . '/ui.php';

$group      = (array) __get('group');
$categories = __get('categories');
$selected   = __get('selected');
if (!is_array($selected)) {
    $selected = array();
}
$groupId     = (int) ($group['pk_i_id'] ?? 0);
$groupName   = (string) ($group['s_name'] ?? '');
$groupSlug   = (string) ($group['s_slug'] ?? '');
$groupMeta   = (isset($group['s_meta']) && $group['s_meta'] !== '') ? json_decode($group['s_meta'], true) : array();
$isPlaceable = is_array($groupMeta) && !empty($groupMeta['placeable']);

$body = cfields_ui_sec(
    __('Basics'),
    cfields_ui_field(__('Form name'), cfields_ui_input('group_name', 'group_name', $groupName, array('autocomplete' => 'off', 'required' => true)), '', 'group_name')
    . cfields_ui_cat_field(is_array($categories) ? $categories : array(), $selected)
    . cfields_ui_check('group_placeable', __('Available as a block (place this form on pages and layouts)'), $isPlaceable)
)
    . cfields_ui_fold(
        __('Layout and code'),
        $groupSlug,
        cfields_ui_field(__('Identifier name'), cfields_ui_input('group_slug', 'group_slug', $groupSlug), __('Only alphanumeric characters are allowed [a-z0-9_-]'), 'group_slug')
    )
    . '<div class="fb-danger">' . cfields_ui_btn('danger', __('Delete form'), array('data-fb-delete-form' => (string) $groupId))
    . '<p>' . osc_esc_html(__('Removes the form. Its fields stay in your field list.')) . '</p></div>';

echo '<form class="fb-form" id="edit_group_form" data-fb-editor="form" action="' . osc_esc_html(osc_admin_base_url(true)) . '" method="post">'
    . '<input type="hidden" name="page" value="ajax">'
    . '<input type="hidden" name="action" value="group_post">'
    . '<input type="hidden" name="id" value="' . $groupId . '">'
    . cfields_ui_pane($groupName, __('Form'), $body)
    . '</form>';
