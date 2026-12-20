<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Admin notices: site problems and plugin warnings in the admin bell.
 *
 *     osc_add_admin_notice('error', 'The export failed.', array('id' => 'acme:export', 'link' => '?page=plugins'));
 *     osc_clear_admin_notice('acme:export');
 *     osc_add_admin_check('acme:no_key', 'warning', 'No key is set.', static fn (): bool => $noKey);
 *
 * A standing check is not stored, and its `when` runs on each admin page.
 */

use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeView;

if (!function_exists('osc_add_admin_notice')) {
    /**
     * Add a notice to the admin bell.
     *
     * @param string          $type    error, warning or info
     * @param string|callable $text    one plain sentence; a callable runs when the notice is shown
     * @param array<string,mixed> $options id, title, level, detail, link, link_label, menu, submenu,
     *                                 source, moderator, ttl. detail and link_label may be callables.
     *                                 A `when` callable here does what osc_add_admin_check() does.
     *                                 level is headsup, action or critical; a critical notice cannot be
     *                                 hidden, so the plugin must clear it.
     */
    function osc_add_admin_notice(string $type, string|callable $text, array $options = array()): void
    {
        if (!isset($options['when'])) {
            AdminNotices::getInstance()->raise($type, $text, $options);

            return;
        }
        if (is_callable($options['when'])) {
            osc_add_admin_check((string) ($options['id'] ?? ''), $type, $text, $options['when'], $options);
        } else {
            error_log('Admin notice check skipped: when is not callable');
        }
    }
}

if (!function_exists('osc_add_admin_check')) {
    /**
     * Add a standing check: shown while $when returns true, not stored, ignored outside the admin.
     *
     * @param string          $id      lowercase letters, digits and _ . : -
     * @param string          $type    error, warning or info
     * @param string|callable $text    one plain sentence; a callable runs when the notice is shown
     * @param callable        $when    must be cheap: it runs on each admin page
     * @param array<string,mixed> $options title, level, detail, link, link_label, menu, submenu, source, moderator.
     */
    function osc_add_admin_check(string $id, string $type, string|callable $text, callable $when, array $options = array()): void
    {
        AdminNotices::getInstance()->addCheck(array('id' => $id, 'type' => $type, 'text' => $text) + $options, $when);
    }
}

if (!function_exists('osc_clear_admin_notice')) {
    /**
     * Remove a notice for every admin.
     */
    function osc_clear_admin_notice(string $id): void
    {
        AdminNotices::getInstance()->clear($id);
    }
}

if (!function_exists('osc_admin_notices')) {
    /**
     * The notices of the signed-in admin.
     */
    function osc_admin_notices(): AdminNoticeView
    {
        try {
            [$admin, $moderator] = osc_admin_notice_viewer();
        } catch (\Throwable $e) {
            error_log('Admin notice role unknown: ' . $e->getMessage());

            return new AdminNoticeView();
        }

        return $admin > 0 ? AdminNotices::getInstance()->view($admin, $moderator) : new AdminNoticeView();
    }
}

if (!function_exists('osc_admin_notice_viewer')) {
    /**
     * Who is looking at the notices. The role is read once a request.
     *
     * @return array{0:int, 1:bool} the signed-in admin's id, 0 when nobody is, and whether a moderator
     */
    function osc_admin_notice_viewer(): array
    {
        static $roles = array();
        $admin = (int) osc_logged_admin_id();
        if ($admin <= 0) {
            return array(0, false);
        }
        $roles[$admin] ??= (bool) osc_is_moderator();

        return array($admin, $roles[$admin]);
    }
}

if (!function_exists('osc_admin_notice_name')) {
    /**
     * How a count of notices is named to a screen reader: "8 notices, 1 needs action". Empty for none.
     */
    function osc_admin_notice_name(int $count, int $action): string
    {
        if ($count < 1) {
            return '';
        }
        $text = sprintf(_n('%d notice', '%d notices', $count), $count);
        if ($action > 0) {
            $text .= ', ' . sprintf(_n('%d needs action', '%d need action', $action), $action);
        }

        return $text;
    }
}

if (!function_exists('osc_admin_bell_name')) {
    /**
     * The bell's name for a screen reader: "Notices, 8 notices, 1 needs action".
     */
    function osc_admin_bell_name(int $count, int $action): string
    {
        if ($count < 1) {
            return __('Notices, nothing needs attention');
        }

        return sprintf(__('Notices, %s'), osc_admin_notice_name($count, $action));
    }
}

osc_add_hook('init_admin', static function (): void {
    \mindstellar\admin\review\ReviewChecks::register();
    \mindstellar\admin\UpdateNotices::register();
});

if (!function_exists('osc_review_changed')) {
    /**
     * Tell Needs your review that something of a plugin's kind started or stopped waiting, so the counts are
     * read again. With $text, the admins are also mailed as the kind's switch says; an unknown kind does nothing.
     *
     * @param string      $kind      The kind's id, such as `lms.course`.
     * @param int         $subjectId What waits; one e-mail per subject a day.
     * @param string|null $text      One plain line for the e-mail, such as "Algebra 101 waits for approval".
     */
    function osc_review_changed(string $kind, int $subjectId = 0, ?string $text = null): void
    {
        $queue = \mindstellar\admin\review\ReviewQueue::getInstance();
        try {
            $found = $queue->kind($kind);
        } catch (\Throwable $e) {
            error_log('osc_review_changed: ' . $e->getMessage());

            return;
        }
        if ($found === null) {
            return;
        }
        $queue->changed($kind);
        if ($text !== null) {
            \mindstellar\admin\review\ReviewMail::getInstance()->notifyGeneric($kind, $subjectId, static fn (): array => ['text' => $text, 'path' => $found->link]);
        }
    }
}
