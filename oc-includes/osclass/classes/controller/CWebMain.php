<?php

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
 * Class CWebMain
 */
class CWebMain extends BaseModel
{
    /**
     * Boots the base controller and fires the `init_main` hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_main');
    }

    //Business Layer...
    /**
     * Logs the visitor out and redirects home on the `logout` action; otherwise renders the
     * homepage template.
     *
     * @return void
     */
    public function doModel()
    {
        $i = $this->action;
        if ($i === 'logout' && !\mindstellar\auth\SignOut::linkAllowed()) {
            $this->redirectTo(osc_home_url());
        } elseif ($i === 'logout') {         // unset only the required parameters in Session
            osc_run_hook('logout');

            Session::getInstance()->_drop('userId');
            Session::getInstance()->_drop('userName');
            Session::getInstance()->_drop('userEmail');
            Session::getInstance()->_drop('userPhone');
            Session::getInstance()->session_end();

            Cookie::getInstance()->pop('oc_userId');
            Cookie::getInstance()->pop('oc_userSecret');
            Cookie::getInstance()->set();

            $this->redirectTo(osc_base_url());
        } else {
            // Self-referential canonical for the homepage (SEO).
            $this->_exportVariableToView('canonical', osc_base_url());
            // Public homepage: a shared cache may hold it briefly for anonymous visitors.
            osc_mark_response_cacheable();
            $this->doView(osc_locate_template(array('main.php'), 'home'));
        }
    }

    //hopefully generic...

    /**
     * Renders the given theme template between the `before_html` and `after_html` hooks.
     *
     * @param string $file Absolute path to the located template
     *
     * @return void
     */
    public function doView($file)
    {
        osc_run_hook('before_html');
        osc_current_web_theme_path($file);
        Session::getInstance()->_clearVariables();
        osc_run_hook('after_html');
    }
}

/* file end: ./CWebMain.php */
