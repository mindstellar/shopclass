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
 * The optional note box of a role request, for the sign-up form and the profile block.
 * Set $roleNote first: name, role, value, label, hint, check, error and max; all are printed escaped.
 * Without role-note.js every box shows and posts.
 */

// Counted per request, not per include: a part's own statics restart in every calling scope.
$GLOBALS['oe_role_note_seq'] = (int) ($GLOBALS['oe_role_note_seq'] ?? 0) + 1;
$roleNoteFirst = $GLOBALS['oe_role_note_seq'] === 1;

$roleNote   = (array) ($roleNote ?? array());
$noteName   = (string) ($roleNote['name'] ?? 'signup_role_note');
$noteRole   = (string) ($roleNote['role'] ?? '');
$noteRoleLabel = '';
if ($noteName === 'signup_role_note' && $noteRole !== '') {
    $noteName .= '[' . $noteRole . ']';
    $noteRoleLabel = $roleNote['role_label'] ?? \mindstellar\container\Container::root()
        ->get(\mindstellar\user\role\UserRoles::class)->get($noteRole)?->label() ?? '';
}
$noteValue  = (string) ($roleNote['value'] ?? '');
$noteMax    = max(1, (int) ($roleNote['max'] ?? 500));
$noteLabel  = (string) ($roleNote['label'] ?? '') !== '' ? (string) $roleNote['label'] : _m('Tell us about yourself');
$noteHint   = (string) ($roleNote['hint'] ?? '');
$noteCheck  = (string) ($roleNote['check'] ?? '') !== '' ? (string) $roleNote['check'] : _m('The site checks this before you can start.');
$noteError  = (string) ($roleNote['error'] ?? '');
$noteId     = 'oe-role-note-' . $GLOBALS['oe_role_note_seq'];
$noteCount  = mb_strlen($noteValue);
?>
<div class="oe-role-more" data-role-note="<?php echo osc_esc_html($noteRole); ?>">
    <label for="<?php echo osc_esc_html($noteId); ?>"><?php
        if ($noteRoleLabel !== '') {
            echo '<noscript>' . osc_esc_html($noteRoleLabel) . ' — </noscript>';
        }
        echo osc_esc_html($noteLabel); ?> <span class="oe-muted"><?php echo osc_esc_html(_m('(optional)')); ?></span></label>
    <textarea id="<?php echo osc_esc_html($noteId); ?>" name="<?php echo osc_esc_html($noteName); ?>"
              maxlength="<?php echo $noteMax; ?>" rows="4"
              data-count="<?php echo osc_esc_html($noteId); ?>-count"
              aria-describedby="<?php echo osc_esc_html($noteId); ?>-hint"><?php echo osc_esc_html($noteValue); ?></textarea>
    <span class="oe-hint" id="<?php echo osc_esc_html($noteId); ?>-hint">
        <span><?php echo osc_esc_html($noteHint); ?></span>
        <span id="<?php echo osc_esc_html($noteId); ?>-count" data-max="<?php echo $noteMax; ?>"><?php
            echo $noteCount . ' / ' . $noteMax; ?></span>
    </span>
    <?php if ($noteError !== '') { ?>
        <span class="oe-hint oe-field-error" role="alert"><?php echo osc_esc_html($noteError); ?></span>
    <?php } ?>
    <p><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg><?php echo osc_esc_html($noteCheck); ?></p>
</div>
<?php if ($roleNoteFirst) { ?>
<script src="<?php echo osc_esc_html(osc_asset_url_versioned(osc_assets_url('osclass/role-note.js'))); ?>" defer></script>
<?php } ?>
