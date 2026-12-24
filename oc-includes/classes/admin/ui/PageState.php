<?php

declare(strict_types=1);

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\ui;

/**
 * What one admin request has drawn of its page title: the title the header drew in its row,
 * and whether any page title is drawn yet. Heading levels below the title are picked from it.
 */
final class PageState
{
    private static ?string $headerTitle = null;
    private static bool $titled = false;

    /** @var array<string,mixed> Page size choices supplied by the toolbar for the next list footer. */
    private static array $pageSize = [];

    /** @param array<string,mixed> $options */
    public static function deferPageSize(array $options): void
    {
        self::$pageSize = $options;
    }

    /** @return array<string,mixed> */
    public static function takePageSize(): array
    {
        $options = self::$pageSize;
        self::$pageSize = [];

        return $options;
    }

    /** Register the page, help and title callbacks after the theme chooses the options. */
    public static function register(array $opts): void
    {
        osc_admin_page_declared($opts);
        $section   = $opts['section'] ?? '';
        $actions   = $opts['actions'] ?? array();
        $help      = $opts['help'] ?? null;
        $heading   = $opts['heading'] ?? null;
        $docsUrl   = \mindstellar\utility\ProjectLinks::docs((string) ($opts['docs'] ?? ''));
        $helpTitle = (string) ($opts['help_title'] ?? '');

        if ($section !== '' || $actions !== array() || $heading !== null) {
            osc_add_hook('admin_page_header', static function () use ($section, $actions, $help, $heading, $docsUrl, $helpTitle, $opts) {
                osc_admin_page_header($section, array(
                    'actions'      => $actions,
                    'icons_first'  => !empty($opts['icons_first']),
                    'help'         => $help !== null,
                    'help_title'   => $helpTitle,
                    'docs_url'     => $docsUrl,
                    'heading'      => $heading,
                    'buttons'      => $opts['buttons'] ?? array(),
                    'buttons_html' => $opts['buttons_html'] ?? null,
                ));
            });
        }

        if ($help !== null) {
            osc_add_hook('help_box', static function () use ($help, $helpTitle, $docsUrl) {
                if ($helpTitle !== '') {
                    echo '<h2>' . osc_esc_html($helpTitle) . '</h2>';
                }
                if (!is_string($help) && is_callable($help)) {
                    $help();
                } else {
                    echo '<p>' . $help . '</p>';
                }
                if ($docsUrl !== '') {
                    echo '<p><a href="' . osc_esc_html($docsUrl) . '" target="_blank" rel="noopener">'
                        . osc_esc_html(__('Read the docs')) . '</a></p>';
                }
            });
        }

        if (!empty($opts['title'])) {
            $prefix = (string) $opts['title'];
            osc_add_filter('admin_title', static function ($title) use ($prefix) {
                return sprintf(__('%1$s &raquo; %2$s'), $prefix, $title);
            });
        }
    }

    /** Records the title the header drew as the page's h1. */
    public static function setHeaderTitle(string $title): void
    {
        self::$headerTitle = $title;
        self::$titled      = true;
    }

    /** The title the header drew, or null when it drew none. */
    public static function headerTitle(): ?string
    {
        return self::$headerTitle;
    }

    /** Records that the page title is drawn. */
    public static function markTitled(): void
    {
        self::$titled = true;
    }

    /** Whether the page title is drawn yet. */
    public static function titled(): bool
    {
        return self::$titled;
    }
}
