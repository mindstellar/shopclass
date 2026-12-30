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
 * Class CAdminLogin
 */
class CAdminLogin extends AdminBaseModel
{
    /**
     * Let plugins hook the admin login before anything is dispatched.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_admin_login');
    }

    //Business Layer...

    /**
     * Dispatch the login screen and its post, plus the forgot- and recover-password
     * forms and their posts.
     *
     * @return false|null false when the recover form was refused and must be shown again
     */
    public function doModel()
    {
        switch ($this->action) {
            case ('login_post'):     //post execution for the login
                osc_csrf_check();
                osc_run_hook('before_login_admin');
                $url_redirect  = osc_pop_admin_login_redirect();
                $page_redirect = '';
                $password      = Params::getParam('password', false, false);
                if (preg_match('|[?&]page=([^&]+)|', $url_redirect . '&', $match)) {
                    $page_redirect = $match[1];
                }
                if ($page_redirect == '' || $page_redirect === 'login' || $url_redirect == '') {
                    $url_redirect = osc_admin_base_url();
                }

                if (Params::getParam('user') == '') {
                    osc_add_flash_error_message(_m('The username field is empty'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                }

                if (Params::getParam('password', false, false) == '') {
                    osc_add_flash_error_message(_m('The password field is empty'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                }

                if (osc_captcha_enabled() && !osc_check_captcha()) {
                    osc_add_flash_error_message(_m('Please complete the security check.'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                }

                // fields are not empty
                // Before the account is looked up and before any password is
                // hashed, so that a refused attempt costs neither.
                $throttle = \mindstellar\security\LoginThrottle::evaluate('admin', Params::getParam('user'), osc_captcha_enabled());
                if ($throttle['status'] === \mindstellar\security\LoginThrottle::BLOCKED) {
                    osc_add_flash_error_message(osc_login_throttle_message($throttle['retry_after']), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                }

                $admin = Admin::newInstance()->findByUsername(Params::getParam('user'));

                // An unknown account and a wrong password must answer the same way,
                // and take about as long, or the form tells anyone who asks which
                // administrator names exist.
                $authenticated = !$admin
                    ? osc_dummy_password_verify($password)
                    : osc_verify_password($password, $admin['s_password']);

                if (!$authenticated) {
                    // Counted against the name as submitted, so one nobody holds
                    // accumulates exactly like a real one.
                    \mindstellar\security\LoginThrottle::recordFailure('admin', Params::getParam('user'));
                    osc_add_flash_error_message(sprintf(
                        _m('Sorry, incorrect username or password. <a href="%s">Have you lost your password?</a>'),
                        osc_admin_base_url(true) . '?page=login&amp;action=recover'
                    ), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                } elseif (@$admin['s_password'] != '') {
                    $needs_rehash = true;
                    if (preg_match('|\$2y\$([0-9]{2})\$|', $admin['s_password'], $cost)) {
                        $needs_rehash = ((int)$cost[1] !== BCRYPT_COST);
                    }
                    if ($needs_rehash) {
                        // Mirror the rehash into the in-memory row so the remember-me token below
                        // binds to the hash actually persisted, not the stale one.
                        $admin['s_password'] = osc_hash_password($password);
                        Admin::newInstance()->update(
                            array('s_password' => $admin['s_password']),
                            array('pk_i_id' => $admin['pk_i_id'])
                        );
                    }
                }

                \mindstellar\security\LoginThrottle::clear('admin', Params::getParam('user'));

                $remember = (bool)Params::getParam('remember');
                $locale   = (string)Params::getParam('locale');
                if (\mindstellar\security\AdminTwoFactor::enabled($admin)) {
                    // The password is right, but nothing is signed in until the code passes.
                    Session::newInstance()->_set('admin2fa', array(
                        'id'       => (int)$admin['pk_i_id'],
                        'remember' => $remember,
                        'locale'   => $locale,
                        'redirect' => $url_redirect,
                        'until'    => time() + 300,
                    ));
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login&action=2fa');
                }

                $this->signIn($admin, $remember, $locale);
                $this->redirectTo($url_redirect);
                break;
            case ('2fa'):
                if ($this->pendingTwoFactor() === null) {
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                }
                View::newInstance()->_exportVariableToView('login_admin_page_title', osc_page_title() . ' &raquo; ' . __('Two-step sign-in'));
                View::newInstance()->_exportVariableToView('login_admin_form', 'gui/two_factor.php');
                $this->doView();
                break;
            case ('2fa_post'):
                osc_csrf_check();
                $pending = $this->pendingTwoFactor();
                $admin   = $pending === null ? false : Admin::newInstance()->findByPrimaryKey($pending['id']);
                if (!$admin) {
                    Session::newInstance()->_drop('admin2fa');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                }
                if (!\mindstellar\security\AdminTwoFactor::check($admin, Params::getParamString('code'))) {
                    \mindstellar\security\AdminTwoFactor::noteFailure($admin);
                    osc_add_flash_error_message(\mindstellar\security\AdminTwoFactor::refusedMessage(), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login&action=2fa');
                }
                Session::newInstance()->_drop('admin2fa');
                $this->signIn($admin, $pending['remember'], $pending['locale']);
                $this->redirectTo($pending['redirect']);
                break;
            case ('recover'):        // form to recover the password (in this case we have the form in /gui/)
                View::newInstance()->_exportVariableToView('login_admin_page_title', osc_page_title().' &raquo;'. __('Lost your password'));
                View::newInstance()->_exportVariableToView('login_admin_form', 'gui/recover.php');
                $this->doView();
                break;
            case ('recover_post'):
                if ($this->refuseOnDemo(osc_admin_base_url())) {
                    break;
                }
                osc_csrf_check();

                // post execution to recover the password

                // The security check runs before the account is looked up. Inside the
                // branch below it would only ever fail for names that exist, which
                // would hand back the answer the shared message is meant to withhold.
                if (osc_captcha_enabled() && !osc_check_captcha()) {
                    osc_add_flash_error_message(_m('Please complete the security check.'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login&action=recover');

                    return false; // BREAK THE PROCESS, THE CAPTCHA IS WRONG
                }

                // Counted on its own, so that reset requests cannot lock anyone
                // out of signing in. Every request counts, not only the ones
                // that match an account: sending mail to an address someone else
                // owns is the abuse being bounded here, and that only happens
                // when the address does match.
                $recoverAccount = trim((string)Params::getParam('email'));
                $throttle       = \mindstellar\security\LoginThrottle::evaluate('admin-recover', $recoverAccount, osc_captcha_enabled());
                if ($throttle['status'] === \mindstellar\security\LoginThrottle::BLOCKED) {
                    osc_add_flash_error_message(osc_login_throttle_message($throttle['retry_after']), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login&action=recover');

                    return false;
                }
                \mindstellar\security\LoginThrottle::recordFailure('admin-recover', $recoverAccount);

                $admin = Admin::newInstance()->findByEmail(Params::getParam('email'));
                if (!isset($admin['pk_i_id'])) {
                    $admin = Admin::newInstance()->findByUsername(Params::getParam('email'));
                }
                if (isset($admin['pk_i_id'])) {
                    require_once osc_lib_path() . 'osclass/helpers/hSecurity.php';
                    // The link works for as long as a user's reset link.
                    $newPassword = \mindstellar\security\SignedPayload::pack('admin-reset', array('c' => osc_genRandomPassword(40), 'e' => hash('sha256', (string) $admin['s_email'])), 86400);

                    // Persist only a fingerprint; the plaintext code lives solely in the emailed link.
                    Admin::newInstance()->update(
                        array('s_secret' => \mindstellar\security\ActionToken::hash($newPassword)),
                        array('pk_i_id' => $admin['pk_i_id'])
                    );
                    $password_url = osc_forgot_admin_password_confirm_url($admin['pk_i_id'], $newPassword);

                    osc_run_hook('hook_email_user_forgot_password', $admin, $password_url);
                }

                osc_add_flash_ok_message(_m('A new password has been sent to your e-mail'), 'admin');
                $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                break;
            case ('forgot'):         // form to recover the password (in this case we have the form in /gui/)
                $admin = $this->adminByResetCode();
                if (!$admin) {
                    osc_add_flash_error_message(_m('Sorry, the link is not valid'), 'admin');
                    $this->redirectTo(osc_admin_base_url());
                }
                View::newInstance()->_exportVariableToView('login_admin_page_title', osc_page_title().' &raquo;'. __('Change your password'));
                View::newInstance()->_exportVariableToView('login_admin_form', 'gui/forgot_password.php');
                $this->doView();
                break;
            case ('forgot_post'):
                osc_csrf_check();
                $admin = $this->adminByResetCode();
                if (!$admin) {
                    osc_add_flash_error_message(_m('Sorry, the link is not valid'), 'admin');
                    $this->redirectTo(osc_admin_base_url());
                }

                if (Params::getParamString('new_password', false, false) === '') {
                    osc_add_flash_warning_message(_m('Password cannot be blank'), 'admin');
                    $this->redirectTo(osc_forgot_admin_password_confirm_url(
                        Params::getParamInt('adminId'),
                        Params::getParamString('code')
                    ));
                }

                if (Params::getParam('new_password', false, false) === Params::getParam(
                    'new_password2',
                    false,
                    false
                )) {
                    // Consume the reset code (single-use) by replacing its fingerprint with a
                    // fresh dead one, alongside the new password.
                    Admin::newInstance()->update(
                        array(
                            's_secret'   => \mindstellar\security\ActionToken::hash(osc_genRandomPassword(40)),
                            's_password' => osc_hash_password(Params::getParam('new_password', false, false))
                        ),
                        array('pk_i_id' => $admin['pk_i_id'])
                    );
                    osc_add_flash_ok_message(_m('The password has been changed'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=login');
                } else {
                    osc_add_flash_error_message(_m("Error, the passwords don't match"), 'admin');
                    $this->redirectTo(osc_forgot_admin_password_confirm_url(
                        Params::getParam('adminId'),
                        Params::getParam('code')
                    ));
                }
                break;
            default:
                //osc_run_hook( 'init_admin' );
                View::newInstance()->_exportVariableToView('login_admin_page_title', osc_page_title().' &raquo;'. __('Log in'));
                View::newInstance()->_exportVariableToView('login_admin_form', 'gui/login.php');
                // Signed cookie instead of the session, so opening the admin login page does
                // not start a session; keep a destination the auth gate already recorded.
                osc_set_admin_login_redirect(osc_get_http_referer(), true);
                $this->doView();
                break;
        }
    }

    //in this case, this function is prepared for the "recover your password" form

    /**
     * The admin a reset link was mailed to.
     *
     * @return array|false false when the link is wrong, used, too old or mailed to another address
     */
    private function adminByResetCode()
    {
        $code = Params::getParamString('code');
        $payload = \mindstellar\security\SignedPayload::unpack('admin-reset', $code);
        if ($payload === null) {
            return false;
        }
        $admin = Admin::newInstance()->findByIdSecret(Params::getParamInt('adminId'), \mindstellar\security\ActionToken::hash($code));

        return $admin && hash_equals(hash('sha256', (string) $admin['s_email']), (string) ($payload['e'] ?? '')) ? $admin : false;
    }

    /**
     * Sign the administrator in: session, remember-me cookie and locale.
     *
     * @param array<string,mixed> $admin
     * @param bool                $remember
     * @param string              $locale
     *
     * @return void
     */
    private function signIn(array $admin, bool $remember, string $locale): void
    {
        // A new session id for the signed-in session, so one planted before sign-in is useless.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $is_valid_locale = osc_validate_locale($locale, true);
        if ($remember) {
            Cookie::newInstance()->set_expires(osc_time_cookie());
            Cookie::newInstance()->push('oc_adminId', $admin['pk_i_id']);
            Cookie::newInstance()->push(
                'oc_adminSecret',
                \mindstellar\security\RememberMe::issue(
                    'admin',
                    $admin['pk_i_id'],
                    \mindstellar\security\AdminTwoFactor::rememberBinding($admin),
                    osc_time_cookie()
                )
            );
            if ($is_valid_locale === true) {
                Cookie::newInstance()->push('oc_adminLocale', $locale);
            } else {
                Cookie::newInstance()->push('oc_adminLocale', osc_admin_language());
            }
            Cookie::newInstance()->set();
        }

        // we are logged in... let's go!
        Session::newInstance()->_set('adminId', $admin['pk_i_id']);
        Session::newInstance()->_set('adminUserName', $admin['s_username']);
        Session::newInstance()->_set('adminName', $admin['s_name']);
        Session::newInstance()->_set('adminEmail', $admin['s_email']);
        if ($is_valid_locale === true) {
            Session::newInstance()->_set('adminLocale', $locale);
        } else {
            Session::newInstance()->_set('adminLocale', osc_admin_language());
        }
        osc_run_hook('login_admin', $admin);
    }

    /**
     * The sign-in waiting for its second step, or null when there is none or it expired.
     *
     * @return array{id:int,remember:bool,locale:string,redirect:string,until:int}|null
     */
    private function pendingTwoFactor(): ?array
    {
        $pending = Session::newInstance()->_get('admin2fa');
        if (!is_array($pending) || (int)($pending['until'] ?? 0) < time()) {
            return null;
        }

        return $pending;
    }

    /**
     * Render one of the logged-out admin screens, wrapped in the login chrome.
     *
     * @param string $file Path under the admin base path
     *
     * @return void
     */
    public function doView($file = 'gui/main.php')
    {
        $login_admin_title = osc_apply_filter('login_admin_title', 'Shopclass');
        $login_admin_url   = osc_apply_filter('login_admin_url', 'https://github.com/mindstellar/shopclass/');
        $login_admin_image = osc_apply_filter('login_admin_image', osc_admin_base_url() . 'images/shopclass-logo.svg');

        View::newInstance()->_exportVariableToView('login_admin_title', $login_admin_title);
        View::newInstance()->_exportVariableToView('login_admin_url', $login_admin_url);
        View::newInstance()->_exportVariableToView('login_admin_image', $login_admin_image);

        osc_run_hook('before_admin_html');
        require osc_admin_base_path() . $file;
        osc_run_hook('after_admin_html');
    }

}
/* file end: ./oc-admin/CAdminLogin.php */
