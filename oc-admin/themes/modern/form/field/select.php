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
$option = static function (array $o): string {
    return '<option value="' . osc_esc_html($o['value']) . '"' . ($o['selected'] ? ' selected' : '') . '>'
        . osc_esc_html($o['label']) . '</option>';
};

echo '<select' . $common . ' class="' . $c['class']($field, 'select') . '"' . $attrs . '>';
if ($field['placeholder'] !== null) {
    echo '<option value="">' . osc_esc_html($field['placeholder']) . '</option>';
}
foreach ($field['options'] as $item) {
    if (isset($item['group'])) {
        echo '<optgroup label="' . osc_esc_html($item['group']) . '">';
        foreach ($item['options'] as $sub) {
            echo $option($sub);
        }
        echo '</optgroup>';
        continue;
    }
    echo $option($item);
}
echo '</select>';
