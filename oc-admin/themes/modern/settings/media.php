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

/**
 * The chrome around the declared media form. The form itself -- its fields, the two
 * watermark blocks and the submit row -- is core's; the regenerate button and the
 * keep-original recommendation stay here.
 */

$form = __get('media_form');

// Watermarks are stamped onto the stored image, so recommend keeping the original whenever
// one is chosen with the original switched off.
$media_js = static function () {
    ?>
    <script type="text/javascript">
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.querySelector('form[name=media_form]');
            var keep = form && form.querySelector('input[name="keep_original_image"]');
            if (!keep) {
                return;
            }
            function warn() {
                var none = form.querySelector('#watermark_none');
                if (!keep.checked && none && !none.checked) {
                    document.getElementById('dialog-watermark-warning').showModal();
                }
            }
            ['#watermark_text', '#watermark_image'].forEach(function (id) {
                var radio = form.querySelector(id);
                if (radio) {
                    radio.addEventListener('change', warn);
                }
            });
            keep.addEventListener('change', warn);
        });
    </script>
    <?php
};

osc_add_hook('admin_footer', $media_js, 10);

osc_admin_page(array(
    'section' => __('Media'),
    'heading' => __('Media Settings'),
    'title'   => __('Media Settings'),
    'docs'    => 'use/media-and-storage/#image-sizes',
    'help'    => __('Manage the options for the images users can upload along with their listings. You can limit their size, '
                    . 'the number of images per ad, include a watermark, etc.'),
));

osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(array('id' => 'general-settings')); ?>
        <?php osc_admin_settings_form($form['id'], $form); ?>
        <?php
        $media_suggested = \mindstellar\admin\form\MediaSettingsScreen::suggested();
if ($media_suggested !== array()) {
    $media_current = \mindstellar\image\ImageSizes::current();
    $media_labels  = array('thumbnail' => __('Thumbnail size'), 'preview' => __('Preview size'), 'normal' => __('Normal size'));
    $media_rows    = '';
    foreach ($media_suggested as $media_name => $media_size) {
        $media_rows .= '<li>' . osc_esc_html(sprintf(
            __('%1$s: %2$s to %3$s'),
            $media_labels[$media_name],
            str_replace('x', ' × ', $media_current[$media_name] ?? ''),
            str_replace('x', ' × ', $media_size)
        )) . '</li>';
    }
    osc_admin_action_section(array(
        'title'     => __('Sizes from your theme'),
        'intro'     => __('Your theme looks sharpest with these sizes:'),
        'body_html' => '<ul>' . $media_rows . '</ul>',
        'actions'   => array(
            array(
                'label'   => __('Use suggested sizes'),
                'variant' => 'dim',
                'page'    => 'settings',
                'action'  => 'image_sizes_post',
                'help'    => __('Saves these sizes now and rebuilds your photos in the background. Unsaved changes in the form above are lost.'),
            ),
        ),
    ));
}
$media_waiting = \mindstellar\listing\PhotoRebuild::waiting();
$media_unsized = $media_waiting > 0 ? 0 : \mindstellar\listing\PhotoRebuild::unsized();
$media_status  = '';
if ($media_waiting > 0) {
    $media_status = sprintf(__('%d photos are waiting to be rebuilt.'), $media_waiting);
} elseif ($media_unsized > 0) {
    $media_status = sprintf(__('%d photos show one size only until they are rebuilt.'), $media_unsized);
}
osc_admin_action_section(array(
    'title'     => __('Regenerate images'),
    'intro'     => __('Rebuild the sizes of photos you already have. It runs in the background, one photo at a time. '
                    . 'Photos uploaded without keeping the full size cannot get larger than they are now.'),
    'body_html' => $media_status === '' ? '' : '<p>' . osc_esc_html($media_status) . '</p>',
    'actions'   => array(
        array(
            'label'   => __('Regenerate'),
            'variant' => 'dim',
            'url'     => osc_admin_base_url(true) . '?page=settings&action=images_post&' . osc_csrf_token_url(),
        ),
    ),
)); ?>
<?php osc_admin_body_close(); ?>
    <dialog id="dialog-watermark-warning" class="osc-dialog">
        <div class="osc-dialog-body">
            <p class="osc-dialog-title"><?php echo osc_esc_html(__('Recommendation')); ?></p>
            <p class="osc-dialog-text"><?php _e("We highly recommend you have the 'Keep original image' option active when you use watermarks."); ?></p>
        </div>
        <div class="osc-dialog-actions">
            <button type="button" class="btn btn-dim btn-sm" data-osc-dialog-close><?php _e('Cancel'); ?></button>
        </div>
    </dialog>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>