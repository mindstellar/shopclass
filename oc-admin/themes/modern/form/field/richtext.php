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

echo '<textarea' . $common . ' class="' . $c['class']($field, 'richtext') . '"'
    . ' rows="' . (int) $field['rows'] . '"'
    . ' data-osc-richtext="' . osc_esc_html($field['editor_config']) . '"'
    . $attrs . '>' . osc_esc_html($field['value']) . '</textarea>';
