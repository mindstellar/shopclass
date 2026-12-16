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
 * The "Your roles" block of My account, from the view variable user_roles the profile action sets.
 * Prints nothing when the site offers no role and the user has none. Every action is a small POST form.
 */

$accountRoles = (array) __get('user_roles');
if ($accountRoles === array()) {
    return;
}
$rolesAction = osc_base_url(true);
$rolesBack   = osc_user_profile_url();
/** The hidden fields of one role action. */
$roleFields = static function (string $action, string $roleId): void { ?>
    <input type="hidden" name="page" value="user" />
    <input type="hidden" name="action" value="<?php echo osc_esc_html($action); ?>" />
    <input type="hidden" name="role" value="<?php echo osc_esc_html($roleId); ?>" />
<?php };
/** The "Ask" button and the note box it opens. */
$roleAsk = static function (array $accountRole, string $button) use ($roleFields, $rolesAction, $rolesBack): void { ?>
    <details class="oe-role-ask">
        <summary class="oe-btn oe-secondary"><?php echo osc_esc_html($button); ?></summary>
        <form action="<?php echo osc_esc_html($rolesAction); ?>" method="post"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
            <?php $roleFields('role_ask_post', (string) $accountRole['id']);
            $roleNote = array('name' => 'role_note', 'role' => (string) $accountRole['id'], 'hint' => (string) $accountRole['note_hint']);
            require __DIR__ . '/role-note.php'; ?>
            <div class="oe-actions">
                <button type="submit" class="oe-btn"><?php echo osc_esc_html(_m('Send request')); ?></button>
                <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html($rolesBack); ?>"><?php echo osc_esc_html(_m('Cancel')); ?></a>
            </div>
        </form>
    </details>
<?php };
$roleStates = array(
    'held'    => _m('You have this role'),
    'asked'   => _m('Waiting for the site'),
    'refused' => _m('Not approved'),
);
?>
<section class="oe-roles" id="roles" aria-labelledby="oe-roles-h">
    <h2 id="oe-roles-h"><?php echo osc_esc_html(_m('Your roles')); ?></h2>
    <p><?php echo osc_esc_html(_m('A role lets you do more on this site.')); ?></p>
    <ul class="oe-role-list">
        <?php foreach ($accountRoles as $accountRole) {
            $accountRoleState = (string) $accountRole['state']; ?>
            <li class="oe-role-item">
                <h3><?php echo osc_esc_html((string) $accountRole['label']);
                if (isset($roleStates[$accountRoleState])) { ?><span class="oe-role-state <?php echo osc_esc_html($accountRoleState); ?>"><?php
                    echo osc_esc_html($roleStates[$accountRoleState]); ?></span><?php } ?></h3>
                <?php if ((string) $accountRole['about'] !== '') { ?>
                    <p><?php echo osc_esc_html((string) $accountRole['about']); ?></p>
                <?php } ?>
                <?php if ($accountRoleState === 'can_ask') {
                    $roleAsk($accountRole, _m('Ask'));
                } elseif ($accountRoleState === 'can_take') { ?>
                    <div class="oe-role-act">
                        <form action="<?php echo osc_esc_html($rolesAction); ?>" method="post"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
                            <?php $roleFields('role_take_post', (string) $accountRole['id']); ?>
                            <button type="submit" class="oe-btn"><?php echo osc_esc_html(_m('Start')); ?></button>
                        </form>
                    </div>
                <?php } elseif ($accountRoleState === 'held') {
                    if ((string) $accountRole['link'] !== '') { ?>
                        <div class="oe-role-act">
                            <a class="oe-btn" href="<?php echo osc_esc_html((string) $accountRole['link']); ?>"><?php
                                echo osc_esc_html((string) $accountRole['link_label']); ?></a>
                        </div>
                    <?php }
                } elseif ($accountRoleState === 'asked') { ?>
                    <div class="oe-role-act">
                        <span class="oe-muted"><?php echo osc_esc_html(sprintf(_m('Asked on %s'), osc_format_date((string) $accountRole['date']))); ?></span>
                        <form action="<?php echo osc_esc_html($rolesAction); ?>" method="post"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
                            <?php $roleFields('role_cancel_post', (string) $accountRole['id']); ?>
                            <button type="submit" class="oe-link-btn"><?php echo osc_esc_html(_m('Cancel request')); ?></button>
                        </form>
                    </div>
                    <?php if ((string) $accountRole['note'] !== '') { ?>
                        <p class="oe-role-reason"><b><?php echo osc_esc_html(_m('Your note')); ?></b><?php echo osc_esc_html((string) $accountRole['note']); ?></p>
                    <?php }
                } elseif ($accountRoleState === 'refused') {
                    if (!empty($accountRole['ask_again'])) {
                        $roleAsk($accountRole, _m('Ask again'));
                    }
                    $roleWait = !empty($accountRole['ask_wait']);
                    if ((string) $accountRole['note'] !== '' || $roleWait) { ?>
                        <p class="oe-role-reason">
                            <?php if ((string) $accountRole['note'] !== '') { ?>
                                <b><?php echo osc_esc_html(sprintf(_m('The site’s answer, %s'), osc_format_date((string) $accountRole['date']))); ?></b><?php
                                echo osc_esc_html((string) $accountRole['note']);
                            }
                            if ($roleWait) {
                                echo (string) $accountRole['note'] !== '' ? '<br />' : ''; ?>
                                <span class="oe-muted"><?php echo osc_esc_html(sprintf(_m('You can ask again on %s.'), osc_format_date((string) $accountRole['again']))); ?></span>
                            <?php } ?>
                        </p>
                    <?php }
                } ?>
            </li>
        <?php } ?>
    </ul>
</section>
