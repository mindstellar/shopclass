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

echo '<div class="field-image">';
if (!empty($field['preview_url'])) {
    echo '<img class="field-image-preview" src="' . osc_esc_html($field['preview_url']) . '"'
        . ' alt="' . osc_esc_html($field['label']) . '" />';
}
echo '<span class="field-image-pick"><input type="file"' . $common
    . ' class="' . trim($c['class']($field, 'file') . ' visually-hidden field-image-input') . '"'
    . ' accept="' . osc_esc_html($field['accept']) . '"' . $attrs . ' />'
    . '<label class="btn btn-secondary btn-sm field-image-choose" for="' . osc_esc_html($field['id']) . '">'
    . osc_esc_html($field['choose_label']) . '</label>'
    . '<span class="field-image-name" aria-live="polite"></span></span>';
if ($field['kept']) {
    echo '<label class="field-choice"><input type="checkbox"'
        . ' id="' . osc_esc_html($field['remove_id']) . '"'
        . ' name="' . osc_esc_html($field['remove_name']) . '" value="1"'
        . ($field['disabled'] ? ' disabled' : '') . ' />'
        . '<span>' . osc_esc_html($field['remove_label']) . '</span></label>';
}
echo '</div>';
