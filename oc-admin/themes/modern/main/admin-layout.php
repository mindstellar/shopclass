<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

if (!defined('OC_ADMIN') || !OC_ADMIN) {
    exit;
}

$title = __('My admin layout');
osc_admin_page(['section' => __('Dashboard'), 'heading' => $title, 'title' => $title]);
osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open();
?>
<form method="post" action="<?php echo osc_esc_html(osc_admin_base_url(true) . '?action=admin_layout'); ?>">
    <p><?php _e('Only your account changes. You can switch back here at any time.'); ?></p>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary" name="admin_layout" value="modern"><?php echo osc_esc_html(sprintf(__('Use %s'), 'Modern')); ?></button>
        <?php foreach (__get('themes') as $theme => $info) { ?>
            <button type="submit" class="btn btn-secondary" name="admin_layout" value="<?php echo osc_esc_html((string) $theme); ?>"><?php echo osc_esc_html(sprintf(__('Use %s'), $info['name'] . ' ' . $info['version'])); ?></button>
        <?php } ?>
    </div>
</form>
<?php
osc_admin_body_close();
osc_current_admin_theme_path('parts/footer.php');
