<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

if (!defined('OC_ADMIN') || !OC_ADMIN) {
    exit;
}
?>
async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        osc.notify('error', '<?php echo osc_esc_js(__('Could not copy. Select the text and copy it manually.')); ?>');
        return;
    }
    osc.toast('<?php echo osc_esc_js(__('Copied')); ?>');
}
