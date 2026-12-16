<?php

if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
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

use mindstellar\admin\form\CoreSettings;
use mindstellar\admin\form\MediaSettingsScreen;
use mindstellar\image\ImageSizes;
use mindstellar\listing\PhotoRebuild;

/**
 * Class CAdminSettingsMedia
 */
class CAdminSettingsMedia extends AdminSecBaseModel
{
    /**
     * Boots the admin controller and fires the init_admin_settings_media hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_admin_settings_media');
    }

    //Business Layer...
    /**
     * Draws the media settings screen, saves its declared form, uses the theme's suggested sizes, or queues every image to be rebuilt.
     *
     * @return void
     */
    public function doModel()
    {
        switch ($this->action) {
            case ('media'):
                $this->drawForm();
                break;
            case ('media_post'):
                osc_csrf_check();

                // A bad watermark file is refused in validation with everything else, so
                // nothing is written; a good one that cannot be moved is reported by the
                // after_save, beside the values that did save.
                $before = PhotoRebuild::settings();
                $result = CoreSettings::attempt(MediaSettingsScreen::register());
                if ($result['errors'] !== array()) {
                    $this->drawForm($result['values']);
                    break;
                }
                $this->flashRebuild(PhotoRebuild::afterSizeChange($before));

                $lowered = MediaSettingsScreen::lowered();
                if ($lowered !== null) {
                    osc_add_flash_warning_message(
                        sprintf(
                            _m('You cannot set a maximum file size higher than the one allowed in the PHP configuration: <b>%d KB</b>'),
                            $lowered
                        ),
                        'admin'
                    );
                } elseif (!MediaSettingsScreen::uploadFailed()) {
                    osc_add_flash_ok_message(_m('Media config has been updated'), 'admin');
                }

                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=media');
                break;
            case ('images_post'):
                if ($this->refuseOnDemo(osc_admin_base_url(true) . '?page=settings&action=media')) {
                    break;
                }
                osc_csrf_check();

                $queued = PhotoRebuild::queueAll();
                if ($queued === 0) {
                    osc_add_flash_info_message(_m('There are no photos to rebuild.'), 'admin');
                }
                $this->flashRebuild($queued);

                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=media');
                break;
            case ('image_sizes_post'):
                if ($this->refuseOnDemo(osc_admin_base_url(true) . '?page=settings&action=media')) {
                    break;
                }
                osc_csrf_check();

                $before = PhotoRebuild::settings();
                ImageSizes::apply();
                osc_add_flash_ok_message(_m('Photo sizes updated.'), 'admin');
                $this->flashRebuild(PhotoRebuild::afterSizeChange($before));

                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=media');
                break;
        }
    }

    /**
     * Say how many photos were queued to be rebuilt, and that photos without a kept original cannot grow.
     */
    private function flashRebuild(int $queued): void
    {
        if ($queued < 1) {
            return;
        }
        osc_add_flash_info_message(
            sprintf(_m('%d photos will be rebuilt in the background. Photos uploaded without keeping the full size cannot get larger than they are now.'), $queued),
            'admin'
        );
    }

    /**
     * Exports the media settings form and renders its view.
     *
     * @param array|null $values values a rejected save is handing back
     *
     * @return void
     */
    private function drawForm(?array $values = null)
    {
        // The name a replaced admin theme's own copy of the view still reads.
        $this->_exportVariableToView('max_size_upload', MediaSettingsScreen::uploadLimitKb());
        $this->_exportVariableToView('media_form', MediaSettingsScreen::formVars($values));
        $this->doView('settings/media.php');
    }
}

// EOF: ./oc-admin/controller/settings/CAdminSettingsMedia.php
