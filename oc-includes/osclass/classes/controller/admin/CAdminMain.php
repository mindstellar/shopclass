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

/**
 * Class CAdminMain
 */
class CAdminMain extends AdminSecBaseModel
{
    /**
     * Let plugins hook the dashboard before anything is dispatched.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_admin_main');
    }

    //Business Layer...

    /**
     * Log the administrator out, otherwise draw the dashboard with its counters.
     *
     * @return void
     */
    public function doModel()
    {
        switch ($this->action) {
            case 'admin_layout':
                $this->chooseLayout();
                break;
            case 'admin_layout_later':
                $this->hideOffer();
                break;
            case ('logout'):     // unset only the required parameters in Session
                osc_run_hook('logout_admin');
                $this->logout();
                $this->redirectTo(osc_admin_base_url(true));
                break;
            default:            //default dashboard page (main page at oc-admin)
                [$admin, $moderator] = osc_admin_notice_viewer();
                $dashboard = new \mindstellar\admin\dashboard\Dashboard();
                foreach ($dashboard->viewVars($admin, $moderator) as $name => $value) {
                    $this->_exportVariableToView($name, $value);
                }

                if (function_exists('disk_free_space')) {
                    $freedisk = @disk_free_space(osc_uploads_path());
                    if ($freedisk !== false && $freedisk < 52428800) { //52428800 = 50*1024*1024
                        osc_add_flash_error_message(
                            _m('You have very few free space left, users will not be able to upload pictures'),
                            'admin'
                        );
                    }
                }

                // show messages subscribed
                $status_subscribe = Params::getParam('subscribe_osclass');
                if ($status_subscribe != '') {
                    switch ($status_subscribe) {
                        case -1:
                            osc_add_flash_error_message(_m('Entered an invalid email'), 'admin');
                            break;
                        case 0:
                            osc_add_flash_warning_message(_m("You're already subscribed"), 'admin');
                            break;
                        case 1:
                            osc_add_flash_ok_message(_m('Subscribed'), 'admin');
                            break;
                        default:
                            osc_add_flash_warning_message(_m('Could not subscribe. Try again later.'), 'admin');
                            break;
                    }
                }

                // Drawn before the header, so a widget can still queue a script or a footer hook.
                $this->_exportVariableToView('dashboard', $dashboard->board($admin, $moderator));
                //calling the view...
                $this->doView('main/index.php');
        }
    }

    /** The admin's own theme. AdminThemes draws this page in Modern, so it works when a theme does not. */
    private function chooseLayout(): void
    {
        $themes = AdminThemes::choices();
        if ($themes !== [] && Params::getServerParam('REQUEST_METHOD') !== 'POST') {
            $this->_exportVariableToView('themes', $themes);
            $this->doView('main/admin-layout.php');

            return;
        }
        if ($themes !== []) {
            osc_csrf_check();
            $theme = Params::getParamString('admin_layout');
            if ($theme === AdminThemes::FALLBACK_THEME) {
                foreach ($themes as $name => $info) {
                    $this->saveOffer((string) $name, $info['version']);
                }
            }
            if ($theme === AdminThemes::FALLBACK_THEME || isset($themes[$theme])) {
                osc_set_preference((string) osc_logged_admin_id(), $theme, 'admin_layout');
                osc_reset_preferences();
            } else {
                osc_add_flash_error_message(_m('That admin theme is unavailable.'), 'admin');
            }
        }
        $this->redirectTo(osc_admin_base_url(true));
    }

    /** "Not now" on the dashboard card. */
    private function hideOffer(): void
    {
        $theme  = Params::getParamString('admin_layout');
        $themes = AdminThemes::choices();
        if (isset($themes[$theme]) && Params::getServerParam('REQUEST_METHOD') === 'POST') {
            osc_csrf_check();
            $this->saveOffer($theme, $themes[$theme]['version']);
            osc_reset_preferences();
        }
        $this->redirectTo(osc_admin_base_url(true));
    }

    /** Keep the card for this theme away from this admin until it has another version. */
    private function saveOffer(string $theme, string $version): void
    {
        osc_set_preference(osc_logged_admin_id() . ':' . $theme, $version, 'admin_layout_later');
    }
}
