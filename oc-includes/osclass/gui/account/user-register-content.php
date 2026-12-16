<?php
if (!defined('ABS_PATH')) {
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
/**
 * The account registration form -- markup only.
 *
 * name="register" is required: UserForm::js_validation() selects the form by
 * that name, and its error list looks for #error_list. The POST is
 * register_post and is CSRF-checked.
 */
?>
<div class="oe-form-page">
    <?php osc_show_flash_message(); ?>

    <ul class="oe-list" id="error_list" role="alert"></ul>

    <form action="<?php echo osc_esc_html(osc_base_url(true)); ?>" method="post" name="register"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
        <input type="hidden" name="page" value="register" />
        <input type="hidden" name="action" value="register_post" />

        <?php osc_gui_field('s_name', _m('Name'), UserForm::name_text(...)); ?>
        <?php osc_gui_field('s_email', _m('Email address'), UserForm::email_text(...)); ?>
        <?php osc_gui_field('s_password', _m('Password'), UserForm::password_text(...)); ?>
        <?php osc_gui_field('s_password2', _m('Repeat password'), UserForm::check_password_text(...)); ?>

        <?php
        $signUpRoles = \mindstellar\container\Container::root()->get(\mindstellar\user\role\RolePolicy::class)->forSignUp();
        if ($signUpRoles !== array()) {
            $keptRole   = (string) Session::getInstance()->_getForm('user_signup_role');
            $keptNote   = (string) Session::getInstance()->_getForm('user_signup_role_note');
            $pickedRole = in_array($keptRole, array_column($signUpRoles, 'id'), true) ? $keptRole : 'member';
            ?>
            <fieldset class="oe-role-pick">
                <legend><?php echo osc_esc_html(_m('I am signing up as')); ?></legend>
                <label class="oe-role-choice"><input type="radio" name="signup_role" value="member"<?php
                    echo $pickedRole === 'member' ? ' checked' : ''; ?>><b><?php echo osc_esc_html(_m('Member')); ?></b><small><?php
                    echo osc_esc_html(_m('A normal account.')); ?></small></label>
                <?php foreach ($signUpRoles as $signUpRole) { ?>
                    <label class="oe-role-choice"><input type="radio" name="signup_role" value="<?php echo osc_esc_html($signUpRole['id']); ?>"<?php
                        echo $pickedRole === $signUpRole['id'] ? ' checked' : ''; ?>><b><?php echo osc_esc_html($signUpRole['label']); ?></b><?php
                        if ($signUpRole['about'] !== '') { ?><small><?php echo osc_esc_html($signUpRole['about']); ?></small><?php } ?></label>
                <?php } ?>
            </fieldset>
            <?php foreach ($signUpRoles as $signUpRole) {
                if ($signUpRole['mode'] === \mindstellar\user\role\RoleSettings::ASK) {
                    $roleNote = array(
                        'role_label' => $signUpRole['label'],
                        'role'  => $signUpRole['id'],
                        'value' => $pickedRole === $signUpRole['id'] ? $keptNote : '',
                        'hint'  => $signUpRole['note_hint'],
                        'max'   => \mindstellar\user\role\RoleService::NOTE_MAX,
                        'error' => $pickedRole === $signUpRole['id'] && mb_strlen(trim($keptNote)) > \mindstellar\user\role\RoleService::NOTE_MAX
                            ? _m('Keep the note to 500 characters.') : '',
                    );
                    require __DIR__ . '/parts/role-note.php';
                } else { ?>
                    <p class="oe-role-ok" data-role-ok="<?php echo osc_esc_html($signUpRole['id']); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg><?php
                        echo osc_esc_html(_m('You can start right away.')); ?></p>
                <?php }
            }
        } ?>

        <?php osc_run_hook('user_register_form'); ?>
        <?php if (osc_captcha_enabled()) {
            osc_show_captcha('register');
        } ?>

        <?php osc_gui_actions(array(array('label' => _m('Create account')))); ?>
    </form>
    <?php osc_run_hook('user_register_form_after'); ?>

    <p class="oe-muted"><?php echo osc_esc_html(_m('Already have an account?')); ?>
        <a href="<?php echo osc_esc_html(osc_user_login_url(osc_login_return_path())); ?>"><?php
            echo osc_esc_html(_m('Sign in')); ?></a></p>

    <?php UserForm::js_validation(); ?>
</div>
