<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\form;

use mindstellar\base\SettingsScreen;

/**
 * The comment settings screen.
 *
 * One preference is two controls: 'moderate_comments' holds -1 when moderation is off and
 * otherwise the number of approved comments an author needs before theirs appear. So the
 * switch owns the key and derives its value from the box beside it, and the box itself is
 * stored nowhere -- which is what the hand-written controller did with an if, said in the
 * declaration instead.
 *
 * @package mindstellar\admin\form
 */
final class CommentSettingsScreen extends SettingsScreen
{
    public const PAGE_ID = 'core.settings_comments';
    protected const ACTION    = 'comments_post';
    protected const FORM_NAME = 'comments_form';

    /** What 'moderate_comments' holds while moderation is switched off. */
    public const MODERATION_OFF = '-1';

    /**
     * Whether the active theme declared osc_add_theme_support('comments', false), saying
     * it shows no comments. An undeclared or true value means it does.
     *
     * @return bool
     */
    public static function themeHidesComments(): bool
    {
        $supports = \mindstellar\theme\ThemeSupports::getInstance();

        return $supports->has('comments') && $supports->get('comments') === false;
    }

    protected static function declareFields(): void
    {
        $moderated = osc_moderate_comments();

        $form = CoreSettings::page(self::PAGE_ID, __('Comment settings'));

        $form
            ->group(__('Comment settings'))
            // Five switches and a number under one label, as the screen has always drawn
            // them: the row is opened and closed around them rather than once per control.
            ->custom('default_row_open', static function () {
                osc_admin_form_row_open(__('Default comment settings'));
            })
                ->set('row', false)
            ->checkbox('enabled_comments', __('Allow people to post comments on listings'))
                ->set('row', false)
            ->checkbox('reg_user_post_comments', __('Users must be registered and logged in to comment'))
                ->set('row', false)
            ->checkbox(
                'enabled_recaptcha_comments',
                __('Require a CAPTCHA to post a comment'),
                sprintf(__('Needs a CAPTCHA provider configured under %s; otherwise no challenge is shown.'), osc_admin_captcha_settings_path())
            )
                ->set('row', false)
            ->checkbox('comment_ratings', __('Allow signed-in users to add a star rating (1 to 5) to a comment'))
                ->set('row', false)
                ->default(osc_comment_ratings_enabled())
            ->checkbox('moderate_comments', __('A comment is being held for moderation'))
                ->set('row', false)
                // The key is this switch's, and its value comes from the box below: off is
                // the -1 every reader already understands.
                ->persist(static function ($value, array $values) {
                    return $value ? (string)($values['num_moderate_comments'] ?? '') : self::MODERATION_OFF;
                })
                // The stored form is a count, not a tick, so the control cannot read it back.
                ->writeOnly()
                ->default($moderated != self::MODERATION_OFF)
            ->custom('approved_open', static function () {
                echo '<div class="form-label-checkbox-offset comments_approved">';
            })
                ->set('row', false)
            ->number(
                'num_moderate_comments',
                __('Moderated comments'),
                __('If the value is zero, an administrator must always approve comments')
            )
                ->set('row', false)
                ->prefix(__('Before a comment appears, comment author must have at least'))
                ->suffix(__('previously approved comments'))
                ->required()
                // On screen only while moderation is on. The browser refuses to submit a
                // form holding a required control it cannot show, so Save would look dead.
                ->dependsOn('moderate_comments')
                ->set('min', 0)
                ->sanitize(CoreSettings::wholeNumber())
                // Not a preference of its own: it is where the switch above gets its value.
                ->persist(false)
                ->default($moderated == self::MODERATION_OFF ? 0 : $moderated)
            ->custom('approved_close', static function () {
                echo '</div>';
            })
                ->set('row', false)
            ->custom('default_row_close', static function () {
                osc_admin_form_row_close();
            })
                ->set('row', false)
            ->number('comments_per_page', __('Comments per page'), __('If the value is zero all comments are shown'))
                ->rowLabel(__('Other comment settings'))
                ->prefix(__('Break comments into pages with'))
                ->suffix(__('comments per page'))
                ->required()
                ->set('min', 0)
                // A count, not a measurement: without this a posted "2.5" is stored verbatim.
                ->sanitize(CoreSettings::wholeNumber())
                ->default(0)
            ->group(__('Notifications'))
            ->custom('notify_pointer', static function () {
                MainSettingsScreen::mailPointer();
            })
                ->set('row', false)
            ->checkbox('notify_new_comment_user', __("There's a new comment on their listing"))
                ->rowLabel(__('E-mail user whenever'))
            ->register();
    }
}
