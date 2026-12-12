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

/**
 * Which roles a user holds. Only a held row of a registered role counts, and only while the account
 * is confirmed and not blocked; one query per user per request.
 */
final class RolePolicy
{
    /** @var array<int, list<string>> user id => held role ids, registered or not */
    private array $held = [];

    public function __construct(private UserRoles $roles, private UserRoleStore $store)
    {
    }

    /**
     * Whether the user holds the role. The store keeps the account rule (confirmed, not blocked); this class adds
     * that only registered roles count.
     */
    public function holds(int $userId, string $roleId): bool
    {
        return in_array($roleId, $this->rolesOf($userId), true);
    }

    /**
     * @return list<string> Registered roles the user holds
     */
    public function rolesOf(int $userId): array
    {
        if ($userId <= 0 || !$this->roles->any()) {
            return [];
        }
        $this->held[$userId] ??= $this->store->heldByLiveUser($userId);

        return $this->registered($this->held[$userId]);
    }

    /**
     * Held, registered roles of each user, for a list. The account state is not checked.
     *
     * @param list<int> $userIds
     *
     * @return array<int, list<string>> Every positive id, with [] for a user who holds none
     */
    public function rolesOfMany(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !$this->roles->any()) {
            return array_fill_keys($ids, []);
        }
        $rows = $this->store->heldByUsers($ids);
        $out  = [];
        foreach ($ids as $id) {
            $out[$id] = $this->registered($rows[$id] ?? []);
        }

        return $out;
    }

    /**
     * Labels of the registered roles among $ids, in the order the roles are registered. Other ids are left out.
     *
     * @param list<string> $ids
     *
     * @return array<string,string> role id => label
     */
    public function labelsFor(array $ids): array
    {
        return array_intersect_key($this->roles->labels(), array_flip($ids));
    }

    /**
     * What the user editor shows: badges of the held, registered roles, and a tick box per registered role
     * plus one per held role whose plugin is off (`off`), which an admin may untick to take it away.
     *
     * @return array{badges:list<string>,choices:list<array{id:string,label:string,plugin:string,held:bool,off:bool}>}
     */
    public function forEditor(int $userId): array
    {
        $rows    = $this->store->rowsOf($userId);
        $held    = array_keys(array_filter($rows, static fn (string $state): bool => $state === UserRoleStore::HELD));
        $held    = array_map('strval', $held);
        $choices = [];
        foreach ($this->roles->all() as $id => $role) {
            $choices[] = ['id' => $id, 'label' => $role->label(), 'plugin' => $role->plugin, 'held' => in_array($id, $held, true), 'off' => false];
        }
        foreach ($held as $id) {
            if (!$this->roles->has($id)) {
                $choices[] = ['id' => $id, 'label' => $id, 'plugin' => '', 'held' => true, 'off' => true];
            }
        }

        return ['badges' => array_values($this->labelsFor($held)), 'choices' => $choices];
    }

    /**
     * Drop what this request remembers of the user, after a write.
     */
    public function forget(int $userId): void
    {
        unset($this->held[$userId]);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function registered(array $ids): array
    {
        return array_values(array_filter($ids, fn (string $id): bool => $this->roles->has($id)));
    }
}
