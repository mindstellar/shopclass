<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** @var array<string,mixed> $field */
$warn = $field['help_tone'] === 'warning';
$help = '';
if (!empty($field['help_html']) || !empty($field['help'])) {
    $help = '<div class="help-box' . ($warn ? ' help-box--warning' : '') . '">'
        . ($warn ? '<i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ' : '')
        . (!empty($field['help_html']) ? $field['help_html'] : osc_esc_html($field['help']))
        . '</div>';
}

echo '<div class="form-label-checkbox"><label>'
    . '<input type="checkbox" name="' . osc_esc_html($field['name']) . '"'
    . ($field['id'] !== '' ? ' id="' . osc_esc_html($field['id']) . '"' : '')
    . ' value="' . osc_esc_html($field['value']) . '"'
    . ($field['checked'] ? ' checked="checked"' : '')
    . ($field['disabled'] ? ' disabled' : '')
    . osc_admin_field_attrs($field['attrs']) . ' /> '
    . ($field['label_html'] !== '' ? $field['label_html'] : osc_esc_html($field['label']))
    . '</label>'
    . $help
    . '</div>';
