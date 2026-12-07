<?php if (!defined('OC_ADMIN')) {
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

// One built-in field's chip. The card prints it, and the edit panel's save answers with it.
$slotId   = (string) __get('slot_id');
$field    = (array) __get('slot_field');
$store    = new \mindstellar\form\slot\FormSlotStore();
$mode     = $store->mode($slotId, $field['name']);
$sub      = $store->sub($slotId, $field['name']);
$label    = $store->label($slotId, $field['name'], osc_current_admin_locale());
$modeName = \mindstellar\form\slot\FormSlotRegistry::modeWords()[$mode][0];
$edit     = osc_esc_html(sprintf(__('Edit %s'), $label));
$locked   = osc_esc_html(__('Built-in: it cannot be removed'));
$reorder  = osc_esc_html(sprintf(__('Reorder %s with the arrow keys'), $label)); ?>
<li class="field-chip is-builtin<?php echo $mode === 'off' ? ' is-off' : ''; ?>" data-builtin="<?php echo osc_esc_html($field['name']); ?>">
    <div class="field-chip-row">
        <button type="button" class="chip-grip" tabindex="-1" title="<?php echo osc_esc_html(__('Drag to reorder, or focus and use the arrow keys')); ?>"
                aria-label="<?php echo $reorder; ?>"><i class="bi bi-grip-vertical" aria-hidden="true"></i></button>
        <span class="chip-name"><span class="chip-label"><?php echo osc_esc_html($label); ?></span><?php
        if ($sub !== '') { ?><span class="chip-sub"><?php echo osc_esc_html($sub); ?></span><?php } ?></span>
        <span class="chip-show is-<?php echo osc_esc_html($mode); ?>"><?php if ($mode === 'off') { ?><i class="bi bi-eye-slash" aria-hidden="true"></i> <?php } echo osc_esc_html($modeName); ?></span>
        <span class="chip-actions">
            <button type="button" class="chip-btn chip-edit" data-slot="<?php echo osc_esc_html($slotId); ?>"
                    title="<?php echo $edit; ?>" aria-label="<?php echo $edit; ?>" aria-expanded="false"><i class="bi bi-pencil-fill" aria-hidden="true"></i></button>
            <span class="chip-btn chip-lock" title="<?php echo $locked; ?>" role="img" aria-label="<?php echo $locked; ?>"><i class="bi bi-lock-fill" aria-hidden="true"></i></span>
        </span>
    </div>
    <div class="field-chip-editor edit" hidden></div>
</li>
