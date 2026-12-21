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

namespace mindstellar\admin;

/**
 * What one admin sees in the bell: active and hidden notices, action group first, then newest.
 */
final readonly class AdminNoticeView
{
    /** @var AdminNotice[] */
    public array $active;

    /** @var AdminNotice[] */
    public array $hidden;

    /**
     * @param AdminNotice[] $active
     * @param AdminNotice[] $hidden
     */
    public function __construct(array $active = [], array $hidden = [])
    {
        $this->active = self::ordered($active);
        $this->hidden = self::ordered($hidden);
    }

    public function count(): int
    {
        return count($this->active);
    }

    public function actionCount(): int
    {
        return count($this->attention());
    }

    /**
     * @return AdminNotice[] critical notices, for the band; never hidden
     */
    public function critical(): array
    {
        return array_values(array_filter($this->active, static fn (AdminNotice $n): bool => $n->level === 'critical'));
    }

    /**
     * @return AdminNotice[] action and critical notices, never hidden
     */
    public function attention(): array
    {
        return array_values(array_filter($this->active, static fn (AdminNotice $n): bool => $n->group() === 'action'));
    }

    /**
     * Where a notice's link goes: an admin page or a full http(s) address; '' for anything else.
     */
    public static function href(AdminNotice $n): string
    {
        if (str_starts_with($n->link, '?page=')) {
            return osc_admin_base_url(true) . $n->link;
        }

        return preg_match('#^https?://#i', $n->link) === 1 ? $n->link : '';
    }

    /**
     * The link and the Hide or Show button of one notice, the same on the panel and the screen.
     */
    public static function actions(AdminNotice $n, bool $hidden, bool $withLink = true): string
    {
        $href = self::href($n);
        $link = !$withLink || $href === '' ? ''
            : '<a href="' . osc_esc_html($href) . '">' . osc_esc_html($n->linkLabel !== '' ? $n->linkLabel : __('See details')) . '</a>';
        if (!$hidden && !$n->canHide()) {
            return $link;
        }
        [$attr, $word, $name] = $hidden
            ? ['data-osc-notice-show', __('Show again'), __('Show again: %s')]
            : ['data-osc-notice-hide', __('Hide for 7 days'), __('Hide for 7 days: %s')];

        return $link . '<button type="button" class="osc-notice-btn" ' . $attr . '="' . osc_esc_html($n->id) . '"'
            . ' aria-label="' . osc_esc_html(sprintf($name, $n->text)) . '">' . osc_esc_html($word) . '</button>';
    }

    private static function rank(AdminNotice $n): int
    {
        return (int) array_search($n->level, AdminNotice::LEVELS, true);
    }

    /**
     * @param AdminNotice[] $notices
     *
     * @return AdminNotice[]
     */
    private static function ordered(array $notices): array
    {
        usort(
            $notices,
            static fn (AdminNotice $a, AdminNotice $b): int => [-self::rank($a), -$a->since, $a->id] <=> [-self::rank($b), -$b->since, $b->id]
        );

        return $notices;
    }
}
