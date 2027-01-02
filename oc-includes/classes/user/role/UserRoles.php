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

namespace mindstellar\user\role;

use Closure;
use InvalidArgumentException;
use mindstellar\event\DispatcherInterface;
use mindstellar\user\role\event\RolesCollecting;

/**
 * The roles plugins have registered. The first read fires `register_user_roles` (event RolesCollecting); while it
 * runs, register() adds each role to that event, and the result is kept for the request. A read before the
 * plugins are loaded fires the hook but keeps nothing, so a later read still sees every plugin's roles.
 */
final class UserRoles
{
    public const HOOK = 'register_user_roles';

    /** @var array<string,UserRole>|null */
    private ?array $roles = null;

    private ?RolesCollecting $collecting = null;

    private Closure $ready;

    /**
     * @param (Closure():bool)|null $ready whether the plugins are loaded; default Plugins::loaded()
     */
    public function __construct(private DispatcherInterface $events, ?Closure $ready = null)
    {
        $this->ready = $ready ?? static fn (): bool => \Plugins::loaded();
    }

    /**
     * @return array<string,UserRole>
     */
    public function all(): array
    {
        if ($this->roles !== null) {
            return $this->roles;
        }
        if ($this->collecting !== null) {
            return $this->collecting->roles();
        }
        $event            = new RolesCollecting();
        $this->collecting = $event;
        try {
            $this->events->dispatch($event);
        } finally {
            $this->collecting = null;
        }
        if (($this->ready)()) {
            $this->roles = $event->roles();
        }

        return $event->roles();
    }

    /**
     * @return array<string,string> role id => label, in the order the roles are registered
     */
    public function labels(): array
    {
        return array_map(static fn (UserRole $role): string => $role->label(), $this->all());
    }

    public function get(string $id): ?UserRole
    {
        return $this->all()[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->all()[$id]);
    }

    public function any(): bool
    {
        return $this->all() !== [];
    }

    /**
     * Add a role from $spec while the hook runs; outside it, or with a bad id, nothing is added and it is logged.
     *
     * @param array<string,mixed> $spec label, about, plugin, public, posts_products, link, link_label, note_hint
     */
    public function register(string $id, array $spec): void
    {
        if ($this->collecting === null) {
            error_log('The role "' . $id . '" was registered outside the ' . self::HOOK . ' hook and was ignored.');

            return;
        }
        try {
            $this->collecting->add(new UserRole(
                $id,
                self::text($spec['label'] ?? $id),
                self::text($spec['about'] ?? ''),
                (string) ($spec['plugin'] ?? ''),
                !empty($spec['public']),
                !empty($spec['posts_products']),
                isset($spec['link']) ? self::text($spec['link']) : null,
                isset($spec['link_label']) ? self::text($spec['link_label']) : null,
                isset($spec['note_hint']) ? self::text($spec['note_hint']) : null
            ));
        } catch (InvalidArgumentException $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * @param mixed $value a string or a closure that gives one
     */
    private static function text($value): Closure
    {
        return $value instanceof Closure ? $value : static fn (): string => (string) $value;
    }
}
