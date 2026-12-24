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

osc_add_hook('admin_header', 'customHead', 10);

return static function (string $id, array $rows): void {
    $height = str_starts_with($id, 'by_') ? 200 : 150;
    ?>
    <div id="<?php echo osc_esc_html($id); ?>" class="graph-placeholder" style="height:<?php echo $height; ?>px">
        <?php if (!$rows) {
            _e('There are no statistics yet');
        } ?>
    </div>
    <?php
};
