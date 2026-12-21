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
echo '<div class="field-choices"'
    . ($field['label'] === '' ? '' : ' role="group" aria-label="' . osc_esc_html($field['label']) . '"')
    . '>';
foreach ($field['options'] as $option) {
    echo '<label class="field-choice">'
        . '<input type="radio" id="' . osc_esc_html($option['id']) . '"'
        . ' name="' . osc_esc_html($field['name']) . '" value="' . osc_esc_html($option['value']) . '"'
        . ($option['checked'] ? ' checked' : '')
        . ($option['disabled'] ? ' disabled' : '') . ' />'
        . '<span>' . osc_esc_html($option['label']) . '</span>'
        . $option['custom_html']
        . '</label>';
}
echo '</div>';
