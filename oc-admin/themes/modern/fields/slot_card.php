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

// One card for each built-in form, drawn from the slot registry. Fields can be edited and dragged inside
// their group, not removed.
require_once __DIR__ . '/ui.php';

$store = new \mindstellar\form\slot\FormSlotStore();
$first = true;
foreach (\mindstellar\form\slot\FormSlotRegistry::getInstance()->all() as $slotId => $slotSpec) {
    $body = '';
    foreach ($store->orderByGroup($slotId) as $groupId => $names) {
        $body .= '<h3 class="fb-group">' . osc_esc_html((string) $slotSpec['groups'][$groupId]) . '</h3>'
            . cfields_ui_rows(array('slot' => $slotId, 'group' => $groupId), implode('', array_map(
                static fn (string $name): string => cfields_ui_slot_row($slotId, $name),
                $names
            )));
    }
    echo cfields_ui_card(array(
        'class'    => $first ? 'is-current' : '',
        'slot'     => $slotId,
        'title'    => $slotSpec['title'],
        'count'    => count($slotSpec['fields']),
        'builtin'  => true,
        'metaHtml' => osc_esc_html($slotSpec['note'] ?? ''),
    ), $body);
    $first = false;
}
