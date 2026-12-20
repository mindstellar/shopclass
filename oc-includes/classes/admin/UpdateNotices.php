<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin;

/**
 * Heads-up notices for waiting plugin, theme and language updates, read from the saved update checks.
 */
final class UpdateNotices
{
    /** Id prefix of these notices. */
    public const PREFIX = 'update:';

    /**
     * Add one standing check for each kind. They are for admins only, not moderators.
     *
     * @param null|callable(string):array<string,mixed> $state reads a saved check; osc_update_check_state() by default
     */
    public static function register(?AdminNotices $notices = null, ?callable $state = null): void
    {
        $notices ??= AdminNotices::getInstance();
        $state   ??= static fn (string $kind): array => osc_update_check_state($kind);
        $count     = static function (string $kind) use ($state): int {
            try {
                return max(0, (int) ($state($kind)['count'] ?? 0));
            } catch (\Throwable) {
                return 0;
            }
        };

        foreach (self::kinds() as $kind => $def) {
            $notices->addCheck(
                [
                    'id'         => self::PREFIX . $kind,
                    'type'       => 'info',
                    'level'      => 'headsup',
                    'text'       => static fn (): string => $def['text']($count($kind)),
                    'link'       => $def['link'],
                    'link_label' => __('Update'),
                    'menu'       => $def['menu'],
                    'source'     => $def['source'](),
                ],
                static fn (): bool => $count($kind) > 0
            );
        }
    }

    /**
     * @return array<string,array{text:callable(int):string,link:string,menu:string,source:callable():string}>
     */
    private static function kinds(): array
    {
        return [
            'plugins'   => [
                'text' => static fn (int $n): string => sprintf(_n('%d plugin update', '%d plugin updates', $n), $n),
                'link' => '?page=plugins',
                'menu' => 'plugins',
                'source' => static fn (): string => __('Plugins'),
            ],
            'themes'    => [
                'text' => static fn (int $n): string => sprintf(_n('%d theme update', '%d theme updates', $n), $n),
                'link' => '?page=appearance',
                'menu' => 'appearance',
                'source' => static fn (): string => __('Appearance'),
            ],
            'languages' => [
                'text' => static fn (int $n): string => sprintf(_n('%d language update', '%d language updates', $n), $n),
                'link' => '?page=languages',
                'menu' => 'settings',
                'source' => static fn (): string => __('Languages'),
            ],
        ];
    }
}
