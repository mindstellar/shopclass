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
