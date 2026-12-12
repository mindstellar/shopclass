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

use mindstellar\auth\Actor;
use mindstellar\auth\AdminStore;
use mindstellar\event\DispatcherInterface;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\user\role\event\UserRoleChanged;
use mindstellar\user\UserQuery;
use mindstellar\utility\Clock;

/**
 * The only writer of roles. Only a full admin (not a moderator) may give or take one.
 */
final class RoleService
{
    public function __construct(
        private UserRoles $roles,
        private UserRoleStore $store,
        private RolePolicy $policy,
        private DispatcherInterface $events,
        private Clock $clock,
        private UserQuery $users
    ) {
    }

    /**
     * Make the role held, whatever state its row was in.
     *
     * @return bool True when something changed
     *
     * @throws ForbiddenException  when $by is not a full admin
     * @throws InvalidException    for a role no plugin registered
     * @throws NotFoundException   for a user that does not exist
     */
    public function give(int $userId, string $roleId, Actor $by): bool
    {
        $adminId = $this->fullAdmin($by);

        return $this->giveAs($userId, $roleId, $adminId, $by, $this->store->rowsOf($userId));
    }

    /**
     * Remove a held role. A row in any other state is left as it is; a role whose plugin is off may be taken.
     *
     * @return bool True when something changed
     *
     * @throws ForbiddenException when $by is not a full admin
     */
    public function take(int $userId, string $roleId, Actor $by): bool
    {
        $adminId = $this->fullAdmin($by);

        return $this->takeAs($userId, $roleId, $adminId, $by, $this->store->rowsOf($userId));
    }

    /**
     * Give and take so the user's held roles are $ticked. An unregistered id is never given, but a held role
     * whose plugin is off is taken when it is not ticked.
     *
     * @param list<string> $ticked
     *
     * @return array{given:list<string>,taken:list<string>}
     *
     * @throws ForbiddenException when $by is not a full admin
     * @throws NotFoundException  when a role is to be given to a user that does not exist
     */
    public function setHeld(int $userId, array $ticked, Actor $by): array
    {
        $adminId = $this->fullAdmin($by);
        $rows    = $this->store->rowsOf($userId);
        $out     = ['given' => [], 'taken' => []];
        $known   = array_keys($this->roles->all());
        foreach ($known as $roleId) {
            if (in_array($roleId, $ticked, true)) {
                if ($this->giveAs($userId, $roleId, $adminId, $by, $rows)) {
                    $out['given'][] = $roleId;
                }
            } elseif ($this->takeAs($userId, $roleId, $adminId, $by, $rows)) {
                $out['taken'][] = $roleId;
            }
        }
        foreach (array_diff(array_map('strval', array_keys($rows)), $known) as $roleId) {
            if (!in_array($roleId, $ticked, true) && $this->takeAs($userId, $roleId, $adminId, $by, $rows)) {
                $out['taken'][] = $roleId;
            }
        }

        return $out;
    }

    /**
     * @param array<string,string> $rows role id => state, the user's rows before this call
     */
    private function giveAs(int $userId, string $roleId, int $adminId, Actor $by, array $rows): bool
    {
        if (!$this->roles->has($roleId)) {
            throw new InvalidException('/role', 'unknown', __('No plugin has added this role.'));
        }
        if (($rows[$roleId] ?? null) === UserRoleStore::HELD) {
            return false;
        }
        if (!$this->users->exists($userId)) {
            throw new NotFoundException(__('The user was not found.'));
        }
        $this->store->put($userId, $roleId, UserRoleStore::HELD, null, date('Y-m-d H:i:s', $this->clock->now()));
        $this->changed($userId, $roleId, true, $adminId, $by);

        return true;
    }

    /**
     * @param array<string,string> $rows role id => state, the user's rows before this call
     */
    private function takeAs(int $userId, string $roleId, int $adminId, Actor $by, array $rows): bool
    {
        if (($rows[$roleId] ?? null) !== UserRoleStore::HELD || !$this->store->remove($userId, $roleId)) {
            return false;
        }
        $this->changed($userId, $roleId, false, $adminId, $by);

        return true;
    }

    private function changed(int $userId, string $roleId, bool $held, int $adminId, Actor $by): void
    {
        $this->policy->forget($userId);
        \Log::getInstance()->insertLog('user', $held ? 'role_give' : 'role_take', $userId, $roleId, $by->logRole(), $by->logId());
        $this->events->dispatch(new UserRoleChanged($userId, $roleId, $held, $adminId));
    }

    /**
     * The admin's id when $by is a signed-in admin whose account is not a moderator's.
     *
     * @throws ForbiddenException
     */
    private function fullAdmin(Actor $by): int
    {
        $adminId = (int) $by->adminId();
        $row     = $adminId > 0 ? AdminStore::find($adminId, ['pk_i_id', 'b_moderator']) : null;
        if ($row === null || !empty($row['b_moderator'])) {
            throw new ForbiddenException(__('Only a full admin can give or take roles.'));
        }

        return $adminId;
    }
}
