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

// One card for each system form (such as Listing basics), drawn from the slot registry.
// Fields cannot be removed; they can be edited and dragged, but only inside their group.
$store = new \mindstellar\form\slot\FormSlotStore();
foreach (\mindstellar\form\slot\FormSlotRegistry::getInstance()->all() as $slotId => $slotSpec) { ?>
<div class="form-card form-card-builtin" data-form-id="<?php echo osc_esc_html($slotId); ?>">
    <div class="form-card-head">
        <button type="button" class="form-card-toggle" aria-expanded="true"
                aria-label="<?php echo osc_esc_html(__('Collapse or expand this form')); ?>"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
        <div class="form-card-heading">
            <span class="form-card-title"><?php echo osc_esc_html($slotSpec['title']); ?>
                <span class="badge-builtin"><i class="bi bi-lock-fill" aria-hidden="true"></i> <?php _e('Built-in'); ?></span></span>
            <span class="form-card-cats"><span class="cats-label"><?php _e('Applies to'); ?>:</span> <?php echo osc_esc_html($slotSpec['applies'] ?? ''); ?></span>
        </div>
        <span class="form-card-actions"><span class="form-card-status" role="status" aria-live="polite"></span></span>
    </div>
    <?php foreach ($store->orderByGroup($slotId) as $groupId => $names) {
        $groupLabel = $slotSpec['groups'][$groupId]; ?>
    <h3 class="lb-group"><?php echo osc_esc_html($groupLabel); ?></h3>
    <ul class="lb-list" data-slot="<?php echo osc_esc_html($slotId); ?>" aria-label="<?php echo osc_esc_html($groupLabel); ?>">
        <?php foreach ($names as $name) {
            View::getInstance()->_exportVariableToView('slot_id', $slotId);
            View::getInstance()->_exportVariableToView('slot_field', $slotSpec['fields'][$name]);
            require __DIR__ . '/slot_chip.php';
        } ?>
    </ul>
    <?php } ?>
    <p class="lb-foot"><?php echo osc_esc_html($slotSpec['note'] ?? ''); ?></p>
</div>
<?php } ?>
