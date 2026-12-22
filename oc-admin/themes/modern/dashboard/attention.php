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
/** Dashboard body: the notices that need action. The `review` rows are not repeated here; the tiles and menu count them. */
$data    = is_array($widget['data'] ?? null) ? $widget['data'] : array();
$notices = is_array($data['notices'] ?? null) ? $data['notices'] : array();
if ($notices === array()) {
    return;
}
?>
<section class="dash-attention" aria-labelledby="dashAttentionTitle">
    <h2 class="dash-attention-title" id="dashAttentionTitle"><?php _e('Needs attention'); ?></h2>
    <ul class="dash-attention-list">
        <?php foreach ($notices as $notice) {
            $href  = \mindstellar\admin\AdminNoticeView::href($notice);
            $label = $notice->title !== '' ? $notice->title : $notice->text; ?>
        <li class="dash-attention-row<?php echo $notice->level === 'critical' ? ' dash-attention-critical' : ''; ?>">
            <?php if ($href !== '') { ?>
            <a class="dash-attention-text" href="<?php echo osc_esc_html($href); ?>"><?php echo osc_esc_html($label); ?></a>
            <?php } else { ?>
            <span class="dash-attention-text"><?php echo osc_esc_html($label); ?></span>
            <?php } ?>
            <?php if ($notice->since > 0) { ?>
            <span class="dash-attention-age"><?php echo osc_esc_html(osc_admin_duration(time() - $notice->since)); ?></span>
            <?php } ?>
        </li>
        <?php } ?>
    </ul>
</section>
