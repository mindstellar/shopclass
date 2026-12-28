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

namespace mindstellar\admin\form;

use mindstellar\base\SettingsScreen;
use mindstellar\container\Container;
use mindstellar\user\AccountService;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoles;
use mindstellar\user\role\UserRoleStore;

/**
 * The user settings screen (Users > Settings).
 */
final class UserSettingsScreen extends SettingsScreen
{
    public const PAGE_ID = 'core.settings_users';
    protected const ACTION    = 'settings_post';
    protected const FORM_NAME = 'users_form';

    protected static function declareFields(): void
    {
        CoreSettings::page(self::PAGE_ID, __('User Settings'))
            ->onAfterSave(static function () {
                self::saveRoleModes();
            })
            ->group(__('User Settings'))
            ->custom('settings_row_open', static function () {
                osc_admin_form_row_open(__('Registration and messaging'));
            })
                ->set('row', false)
            ->checkbox('enabled_users', __('Users enabled'))
                ->set('row', false)
                ->set('id', 'enabled_users')
            ->checkbox('enabled_user_registration', __('Anyone can register'))
                ->set('row', false)
                ->set('id', 'enabled_user_registration')
            ->checkbox('enabled_user_validation', __('Users need to validate their account'))
                ->set('row', false)
                ->set('id', 'enabled_user_validation')
            ->checkbox('user_login_email_only', __('Users sign in with their email only'))
                ->set('row', false)
                ->set('id', 'user_login_email_only')
                ->hint(__('Users can no longer sign in with a username, choose one or change it. Admins keep theirs.'))
            ->checkbox('enabled_messaging', __('Users can message sellers on the site'))
                ->set('row', false)
                ->set('id', 'enabled_messaging')
            ->checkbox('enabled_push', __('Send browser notifications for new messages'))
                ->set('row', false)
                ->set('id', 'enabled_push')
                // Off while messaging is off: there are no messages to notify about.
                ->attrs(array('data-osc-needs' => 'enabled_messaging'))
                ->hint(__('Needs HTTPS and "Users can message sellers" on. Users turn it on per browser from their messages page.'))
            ->custom('settings_row_close', static function () {
                osc_admin_form_row_close();
            })
                ->set('row', false)
            ->custom('notify_pointer', static function () {
                MainSettingsScreen::mailPointer();
            })
                ->set('row', false)
            ->text('username_blacklist', __('Username blacklist'), __('List of terms not allowed in usernames, separated by commas'))
                ->set('id', 'username_blacklist')
                ->width('key')
                ->sanitize(static function ($value) {
                    return implode(',', array_map(
                        static fn ($term) => strtolower(trim($term)),
                        explode(',', (string)$value)
                    ));
                })
            ->number('password_min_length', __('Minimum password length'))
                ->suffix(__('characters'))
                ->required()
                ->clampMin(AccountService::MIN_PASSWORD_LENGTH)
                ->set('max', AccountService::MAX_PASSWORD_MINIMUM)
                ->default(AccountService::MIN_PASSWORD_LENGTH)
                ->hint(__('Applies when a user or admin sets a new password. Current passwords keep working.'))
            ->group(__('Roles'))
            ->custom('role_modes', static function () {
                self::roleRows();
            })
                ->set('row', false)
            ->register();
    }

    /**
     * Store the mode picked for each role. A moderator saves nothing.
     */
    private static function saveRoleModes(): void
    {
        if (osc_is_moderator()) {
            return;
        }
        $posted = \Params::getParamArray('role_mode');
        Container::root()->get(RoleSettings::class)->save(array_map('strval', array_filter($posted, 'is_scalar')));
    }

    /**
     * One row per registered role: the mode, how many users hold it, and a line saying what the mode means.
     */
    private static function roleRows(): void
    {
        $c     = Container::root();
        $roles = $c->get(UserRoles::class);
        if (!$roles->any()) {
            echo '<p class="help-box">' . osc_esc_html(__('No plugin has added a role yet.')) . '</p>';

            return;
        }
        $settings = $c->get(RoleSettings::class);
        $counts   = $c->get(UserRoleStore::class)->counts();
        $labels   = array(
            RoleSettings::ADMIN => __('Only the admin gives it'),
            RoleSettings::ASK   => __('Users ask, admin approves'),
            RoleSettings::OPEN  => __('Open to everyone'),
        );
        $help = array(
            RoleSettings::ADMIN => __("Only you give it, on the user's edit page."),
            RoleSettings::ASK   => __('Users ask at sign-up or in My account. You approve or refuse in Users → Requests.'),
            RoleSettings::OPEN  => __('Anyone can take it at sign-up or in My account, with no check.'),
        );

        echo '<p class="help-box" style="margin-block-end:.75rem">'
            . osc_esc_html(__('Plugins add roles. Choose how users get each one.')) . '</p>';
        foreach ($roles->all() as $role) {
            $id      = osc_esc_html($role->id);
            $mode    = $settings->mode($role->id);
            $held    = $counts[$role->id] ?? 0;
            $options = '';
            $lines   = '';
            foreach ($labels as $value => $text) {
                $options .= '<option value="' . $value . '"' . ($value === $mode ? ' selected' : '') . '>' . osc_esc_html($text) . '</option>';
                $lines   .= '<div class="help-box osc-role-help" data-mode="' . $value . '"' . ($value === $mode ? '' : ' hidden') . '>'
                    . osc_esc_html($help[$value]) . '</div>';
            }
            if ($held > 0) {
                $count = '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=users&role=' . rawurlencode($role->id)) . '">'
                    . osc_esc_html(sprintf(_n('%d user holds it', '%d users hold it', $held), $held)) . '</a>';
            } else {
                $count = osc_esc_html(__('No user holds it yet'));
            }
            echo '<div class="form-row osc-role-row"><div class="form-label"><label for="mode_' . $id . '">'
                . osc_esc_html($role->label())
                . ($role->plugin !== '' ? '<small>' . osc_esc_html(sprintf(__('From %s'), $role->plugin)) . '</small>' : '')
                . '</label></div><div class="form-controls"><label class="visually-hidden" for="mode_' . $id . '">'
                . osc_esc_html(__('How users get it')) . '</label><select id="mode_' . $id . '" name="role_mode[' . $id
                . ']" class="form-select form-select-sm" data-osc-role-mode>' . $options . '</select><span class="osc-role-held">'
                . $count . '</span>' . $lines . '</div></div>';
        }
    }

    /**
     * What the view needs to draw the form. It posts to the users controller.
     *
     * @param array<string,mixed>|null $values values a rejected save is handing back
     *
     * @return array<string,mixed>
     */
    public static function formVars(?array $values = null): array
    {
        $vars          = parent::formVars($values);
        $vars['route'] = array('page' => 'users', 'action' => self::ACTION);

        return $vars;
    }
}
