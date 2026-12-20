<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
}
/** @var array<string, mixed> $login */

?>
<!DOCTYPE html>
<html lang="<?php echo osc_esc_html(str_replace('_', '-', (string) osc_current_admin_locale())); ?>"<?php echo osc_admin_locale_text_direction() === 'rtl' ? ' dir="rtl"' : ''; ?>>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive"/>
    <meta name="googlebot" content="noindex, nofollow, noarchive"/>
    <title><?php echo osc_esc_html($login['site_name'] . ' » ' . $login['screen_title']); ?></title>
    <link type="text/css" media="screen" rel="stylesheet"
          href="<?php echo osc_esc_html($login['theme_url'] . 'css/main.css?v=' . OSCLASS_VERSION); ?>"/>
    <link type="text/css" media="screen" rel="stylesheet"
          href="<?php echo osc_esc_html($login['theme_url'] . 'css/login.css?v=' . OSCLASS_VERSION); ?>"/>
    <link type="text/css" media="screen" rel="stylesheet"
          href="<?php echo osc_esc_html(osc_assets_url('bootstrap-icons/bootstrap-icons.css')); ?>"/>
    <?php osc_run_hook('admin_login_header'); ?>
</head>
<body class="container">
<div class="row">
    <div class="col-md-12 text-center">
        <div class="form-signin">
            <h1 class="mb-3">
                <a href="<?php echo osc_esc_html($login['url']); ?>"
                   title="<?php echo osc_esc_html($login['title']); ?>">
                    <img class="img-fluid" src="<?php echo osc_esc_html($login['image']); ?>"
                         title="<?php echo osc_esc_html($login['title']); ?>"
                         alt="<?php echo osc_esc_html($login['title']); ?>"/>
                </a>
            </h1>
            <div class="mb-3">
                <?php osc_show_flash_message('admin'); ?>
            </div>
            <?php require $login['form']; ?>
        </div>
        <script src="<?php echo osc_esc_html(osc_assets_url('osclass/flash-dismiss.js?v=' . OSCLASS_VERSION)); ?>"></script>
        <script type="text/javascript">
            // flash-dismiss.js closes `.flashmessage`. A plugin's own dismissible box still closes here.
            document.addEventListener('click', function (e) {
                var close = e.target.closest ? e.target.closest('.ico-close') : null;
                if (!close || close.closest('.flashmessage')) {
                    return;
                }
                e.preventDefault();
                var box = close.closest('.alert') || close.parentElement;
                if (box) {
                    box.style.display = 'none';
                }
            });
        </script>
        <?php osc_run_hook('admin_login_footer'); ?>
    </div>
</div>
</body>
</html>
