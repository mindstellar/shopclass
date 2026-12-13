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
 * Class CWebRegister
 */
class CWebRegister extends BaseModel
{
    /**
     * Boots the base controller, bounces the visitor home when registration is unavailable
     * or they are already signed in, and fires the `init_register` hook.
     */
    public function __construct()
    {
        parent::__construct();

        $closed = \mindstellar\user\AccountService::signUpOpen();
        if ($closed !== null) {
            osc_add_flash_error_message($closed);
            $this->redirectTo(osc_base_url());
        }

        if (osc_is_web_user_logged_in()) {
            $this->redirectTo(osc_base_url());
        }
        osc_run_hook('init_register');
    }

    /**
     * Renders the registration form, processes a registration post, or validates an
     * account from an emailed link.
     *
     * @return void
     */
    public function doModel()
    {
        switch ($this->action) {
            // No action is the form: ?page=register with nothing else is a URL a person
            // can type, and without this it falls through the switch to an empty 200.
            // Core's own links carry the action.
            default:
            case ('register'):       //register user
                $this->doView(osc_locate_template(array('user-register.php'), 'user-register'));
                break;
            case ('register_post'):  //register user
                osc_csrf_check();
                $userActions = new UserActions(false);
                $success     = $userActions->add();
                $roleLine    = $userActions->signUpRoleMode !== null ? \mindstellar\user\role\RoleService::signUpMessage($userActions->signUpRoleMode) : '';
                if ($success == 1) {
                    if (\mindstellar\mail\Mailer::secretLinksBlocked()) {
                        osc_add_flash_warning_message(_m('The user has been created, but the activation email could not be sent. Please contact the site.'));
                    } else {
                        osc_add_flash_ok_message(_m('The user has been created. An activation email has been sent'));
                    }
                    if ($roleLine !== '') {
                        osc_add_flash_ok_message($roleLine);
                    }
                    // A checkout or listing page sent them here; the validate link takes them back.
                    $return = osc_login_return_path();
                    if ($return !== '') {
                        osc_set_login_redirect(\mindstellar\auth\SignIn::returnUrl($return));
                    }
                    $this->redirectTo($return !== '' ? osc_user_login_url($return) : osc_base_url());
                } elseif ($success == 2) {
                    osc_add_flash_ok_message(_m('Your account has been created successfully'));
                    if ($roleLine !== '') {
                        osc_add_flash_ok_message($roleLine);
                    }
                    Params::setParam('action', 'login_post');
                    Params::setParam('email', Params::getParamString('s_email'));
                    Params::setParam('password', Params::getParamString('s_password', false, false));
                    $do = new CWebLogin();
                    $do->doModel();
                } else {
                    osc_add_flash_error_message($success);
                    $this->redirectTo(osc_register_account_url(osc_login_return_path()));
                }
                break;
            case ('validate'):       //validate account
                try {
                    $user = (new \mindstellar\user\AccountService())->confirm(
                        Params::getParamInt('id'),
                        Params::getParamString('code')
                    );
                } catch (\mindstellar\exception\RefusedException $e) {
                    osc_add_flash_error_message($e->getMessage());
                    $this->redirectTo(osc_base_url());

                    return;
                }

                // Auto-login via the signed, session-free identity cookie.
                osc_web_user_login($user);

                osc_run_hook('hook_email_user_registration', $user);
                osc_run_hook('validate_user', $user);

                osc_add_flash_ok_message(_m('Your account has been validated'));
                $this->redirectTo(osc_pop_login_redirect() ?: osc_base_url());
                break;
        }
    }

    /**
     * Renders the account template, marked noindex.
     *
     * @param string $file Absolute path to the located template
     *
     * @return void
     */
    public function doView($file)
    {
        $this->_exportVariableToView('meta_noindex', true);
        osc_run_hook('before_html');
        if (!osc_gui_account_view($file)) {
            osc_current_web_theme_path($file);
        }
        Session::getInstance()->_clearVariables();
        osc_run_hook('after_html');
    }
}

/* file end: ./CWebRegister.php */
