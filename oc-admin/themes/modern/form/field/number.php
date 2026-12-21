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
foreach (array('min', 'max', 'step') as $key) {
    if ($field[$key] !== null) {
        $attrs .= ' ' . $key . '="' . osc_esc_html($field[$key]) . '"';
    }
}

echo '<input type="number"' . $common . ' class="' . $c['class']($field, 'number') . '"'
    . ' value="' . osc_esc_html($field['value']) . '"' . $attrs . ' />';
