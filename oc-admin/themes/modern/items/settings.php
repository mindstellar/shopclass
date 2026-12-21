<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

$form = __get('item_form');

osc_admin_page(array(
    'section' => osc_mode_text(__('Listings'), __('Products')),
    'heading' => static fn () => (string) (osc_settings_page($form['id'])['groups'][0]['title'] ?? ''),
    'title'   => osc_mode_text(__('Listing Settings'), __('Product Settings')),
    'docs'    => osc_mode_text('use/listings-and-moderation/#the-listing-rules', 'use/shop/'),
    'help'    => osc_mode_text(
        __('Modify the general settings for your listings. Decide if users have to register in order to publish something, the number of pictures allowed for each listing, etc.'),
        __('General settings for your products: moderation, notifications, text lengths and the number of photos per product.')
    ),
));

//customize Head
/**
 * Emit the listing-settings script: the moderation toggle shows and resets the moderated-listing count,
 * and the approved-listing mail switch shows only while a moderation switch is on.
 *
 * @return void
 */
function customHead()
{
    ?>
    <script type="text/javascript">
        document.addEventListener('DOMContentLoaded', function () {
            var moderate = document.querySelector('input[name="moderate_items"]');
            function setRows(display) {
                document.querySelectorAll('.num-moderated-items').forEach(function (el) { el.style.display = display; });
            }
            if (moderate) {
                moderate.addEventListener('change', function () {
                    if (moderate.checked) {
                        setRows('');
                        var num = document.querySelector('input[name="num_moderate_items"]');
                        if (num) { num.value = 0; }
                    } else {
                        var lv = document.querySelector('input[name="logged_user_item_validation"]');
                        if (lv) { lv.checked = false; }
                        setRows('none');
                    }
                });
                if (!moderate.checked) {
                    setRows('none');
                }
            }
            var holds = [moderate, document.querySelector('input[name="moderate_admin_post"]')].filter(Boolean);
            function setApprovedMail() {
                var on = holds.some(function (el) { return el.checked; });
                document.querySelectorAll('.item-approved-mail').forEach(function (el) { el.style.display = on ? '' : 'none'; });
            }
            holds.forEach(function (el) { el.addEventListener('change', setApprovedMail); });
            setApprovedMail();
        });
    </script>
    <?php
}

osc_add_hook('admin_header', 'customHead', 10);

osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(array('id' => 'item-settings')); ?>
    <?php osc_admin_settings_form($form['id'], $form); ?>
<?php osc_admin_body_close(); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>
