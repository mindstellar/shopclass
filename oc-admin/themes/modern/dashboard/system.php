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

/** @var array<string,mixed> $widget */
/** Dashboard body: server facts. `$widget['data']['rows']` is a list of `{label, value}`. */
$rows = is_array($widget['data']['rows'] ?? null) ? $widget['data']['rows'] : array();
?>
<ul class="dash-system">
    <?php foreach ($rows as $r) { ?>
        <li class="dash-system-row">
            <span class="dash-system-label"><?php echo osc_esc_html((string) $r['label']); ?></span>
            <span class="dash-system-value" dir="ltr"><?php echo osc_esc_html((string) $r['value']); ?></span>
        </li>
    <?php } ?>
</ul>
