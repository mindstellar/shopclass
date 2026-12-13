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

defined('ABS_PATH') || exit;

/** @var \mindstellar\theme\AccountLayout $account */
$options = $account->options;
?>
<div class="oe-account">
    <?php if ($options['navigation'] !== 'none') { ?>
        <?php if ($options['mobile'] === 'drawer' || !empty($options['collapse'])) { ?>
            <button type="button" class="oe-account-toggle" aria-controls="oe-account-sidebar" aria-expanded="true">
                <?php echo osc_esc_html(_m('Menu')); ?>
            </button>
        <?php } ?>
        <aside class="oe-account-aside" id="oe-account-sidebar">
            <?php if ($options['mobile'] === 'drawer') { ?>
                <button type="button" class="oe-account-close" popovertarget="oe-account-sidebar" popovertargetaction="hide">
                    <?php echo osc_esc_html(_m('Close')); ?>
                </button>
            <?php }
            $account->identity();
            $account->navigation();
            $account->widgets(); ?>
        </aside>
    <?php } ?>
    <div class="oe-account-main">
        <?php $account->heading();
        $account->content(); ?>
    </div>
</div>
