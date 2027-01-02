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

// One card for each built-in form, drawn from the form registry. Fields can be edited and dragged inside
// their group, not removed. Groups can be dragged too, and the site's own fields go anywhere.
require_once __DIR__ . '/ui.php';

$settings = new \mindstellar\form\FormSettings();
$first = true;
foreach (\mindstellar\form\FormRegistry::getInstance()->all() as $builtinId => $formSpec) {
    $body = '';
    $slot = $formSpec['slot'] ?? array('name' => '', 'label' => '');
    $many = count($formSpec['groups']) > 1;
    foreach ($settings->layout($builtinId) as $groupId => $names) {
        $label = (string) $formSpec['groups'][$groupId];
        $body .= '<div class="fb-part"><h3 class="fb-group">' . ($many ? cfields_ui_grip($label, ' fb-part-grip') : '') . osc_esc_html($label) . '</h3>'
            . cfields_ui_rows(array('builtin' => $builtinId, 'group' => $groupId), implode('', array_map(
                static fn (string $name): string => $name === $slot['name'] ? cfields_ui_slot_row($builtinId, $name, $slot['label']) : cfields_ui_builtin_row($builtinId, $name),
                $names
            ))) . '</div>';
    }
    $note = (string) ($formSpec['note'] ?? '');
    if ($builtinId === 'listing' && osc_is_shop_mode()) {
        $note .= ' ' . __('A shop has no post form, so the order changes nothing on your site.');
    }
    echo cfields_ui_card(array(
        'class'    => $first ? 'is-current' : '',
        'builtin'  => $builtinId,
        'title'    => $formSpec['title'],
        'count'    => count($formSpec['fields']),
        'metaHtml' => osc_esc_html($note),
    ), '<div class="fb-parts">' . $body . '</div>');
    $first = false;
}
