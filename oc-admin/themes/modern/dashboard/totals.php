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
/** Dashboard body: a tile per row with an all-time number. `$widget['data']['rows']`: `{id, label, url, all, report, flag}`. */
$rows = is_array($widget['data']['rows'] ?? null) ? $widget['data']['rows'] : array();
?>
<div class="dash-stats">
    <?php foreach ($rows as $row) {
        if ($row['all'] === null) {
            continue;
        } ?>
    <a class="dash-stat<?php echo !empty($row['flag']) ? ' dash-stat-flag' : ''; ?>" href="<?php echo osc_esc_html((string) $row['url']); ?>">
        <span class="dash-stat-body">
            <span class="dash-stat-value"><?php echo number_format((int) $row['all']); ?></span>
            <span class="dash-stat-label"><?php echo osc_esc_html((string) $row['label']); ?></span>
        </span>
    </a>
    <?php } ?>
</div>
