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
$c = require __DIR__ . '/_attrs.php';
$attrs = $c['attrs']($field);
$common = $c['common']($field);

echo '<input type="password"' . $common . ' class="' . $c['class']($field, 'secret') . '"'
    . ' value=""' . (isset($field['attrs']['autocomplete']) ? '' : ' autocomplete="off"')
    . ' spellcheck="false"'
    . ($field['saved'] ? ' placeholder="••••••••"' : '')
    . $attrs . ' />';
if ($field['reveal']) {
    echo '<button type="button" class="btn btn-sm btn-secondary" data-osc-reveal="'
        . osc_esc_html($field['id']) . '" aria-controls="' . osc_esc_html($field['id']) . '"'
        . ' aria-pressed="false" data-label-show="' . osc_esc_html($field['show_label']) . '"'
        . ' data-label-hide="' . osc_esc_html($field['hide_label']) . '">'
        . osc_esc_html($field['show_label']) . '</button>';
}
if ($field['removable']) {
    $removeId = osc_esc_html($field['remove_id']);
    echo '<span class="field-secret-remove"><input type="checkbox" class="btn-check" id="' . $removeId . '"'
        . ' name="' . osc_esc_html($field['remove_name']) . '" value="1"'
        . ' aria-describedby="' . $removeId . '-note"' . (empty($field['disabled']) ? '' : ' disabled') . ' />'
        . '<label class="btn btn-sm btn-secondary" for="' . $removeId . '">' . osc_esc_html($field['remove_label'])
        . '<span class="visually-hidden">: ' . osc_esc_html($field['label']) . '</span></label>'
        . '<span class="field-secret-note" id="' . $removeId . '-note">'
        . osc_esc_html($field['remove_note']) . '</span></span>';
}
