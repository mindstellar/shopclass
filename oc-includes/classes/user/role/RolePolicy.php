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

use mindstellar\database\Db;
use mindstellar\utility\Clock;

/**
 * Which roles a user holds. Only a held row of a registered role counts, and only while the account
 * is confirmed and not blocked; one query per user per request outside transactions.
 */
final class RolePolicy
{
    /** Days after a refusal before the user may ask again. */
    public const WAIT_DAYS = 30;

    /** Reasons mayAsk() gives. */
    public const NOT_OFFERED = 'not_offered';

    public const HELD = 'held';

    public const WAITING = 'waiting';

    public const TOO_SOON = 'too_soon';

    /** States forAccount() gives besides the row states. */
    public const CAN_ASK = 'can_ask';

    public const CAN_TAKE = 'can_take';

    /** @var array<int, list<string>> user id => held role ids, registered or not */
    private array $held = [];

    public function __construct(
        private UserRoles $roles,
        private UserRoleStore $store,
        private RoleSettings $settings,
        private Clock $clock
    ) {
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
        if (Db::inTransaction()) {
            return $this->registered($this->store->heldByLiveUser($userId));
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
     * @return array{badges:list<string>,choices:list<array{id:string,label:string,plugin:string,held:bool,off:bool}>,requests:list<array{role:string,label:string,note:string,date:string}>}
     */
    public function forEditor(int $userId): array
    {
        $rows    = $this->store->detailsOf($userId);
        $held    = array_keys(array_filter($rows, static fn (array $row): bool => $row['state'] === UserRoleStore::HELD));
        $choices = [];
        foreach ($this->roles->all() as $id => $role) {
            $choices[] = ['id' => $id, 'label' => $role->label(), 'plugin' => $role->plugin, 'held' => in_array($id, $held, true), 'off' => false];
        }
        foreach ($held as $id) {
            if (!$this->roles->has($id)) {
                $choices[] = ['id' => $id, 'label' => $id, 'plugin' => '', 'held' => true, 'off' => true];
            }
        }

        return [
            'badges'   => array_values($this->labelsFor($held)),
            'choices'  => $choices,
            'requests' => $this->waitingRequests($rows),
        ];
    }

    /**
     * Why the user may not ask for the role now: '' when they may, else NOT_OFFERED (unknown role or not in
     * "ask" mode), HELD, WAITING or TOO_SOON (refused less than self::WAIT_DAYS days ago).
     */
    public function mayAsk(int $userId, string $roleId): string
    {
        if (!$this->roles->has($roleId)) {
            return self::NOT_OFFERED;
        }

        return $this->askRefusal($this->settings->mode($roleId), $this->store->detailsOf($userId)[$roleId] ?? null);
    }

    /** @param array{state:string,date:string,note:?string}|null $row */
    private function askRefusal(string $mode, ?array $row): string
    {
        if ($row !== null && $row['state'] === UserRoleStore::HELD) {
            return self::HELD;
        }
        if ($row !== null && $row['state'] === UserRoleStore::ASKED) {
            return self::WAITING;
        }
        if ($mode !== RoleSettings::ASK) {
            return self::NOT_OFFERED;
        }
        if ($row !== null && $this->clock->now() < $this->askAgainAt($row['date'])) {
            return self::TOO_SOON;
        }

        return '';
    }

    /**
     * Roles the sign-up form offers: those in "ask" or "open" mode.
     *
     * @return list<array{id:string,label:string,about:string,mode:string,note_hint:string}>
     */
    public function forSignUp(): array
    {
        $out = [];
        foreach ($this->roles->all() as $id => $role) {
            $mode = $this->settings->mode($id);
            if ($mode === RoleSettings::ASK || $mode === RoleSettings::OPEN) {
                $out[] = ['id' => $id, 'label' => $role->label(), 'about' => $role->about(), 'mode' => $mode, 'note_hint' => $role->noteHint()];
            }
        }

        return $out;
    }

    /**
     * The roles block of My account: roles in "ask" or "open" mode, and those the user has a row for.
     * State is CAN_ASK, CAN_TAKE or the row's state; `again` is when a refused user may ask again.
     *
     * @return list<array{id:string,label:string,about:string,state:string,date:string,note:string,again:string,ask_again:bool,ask_wait:bool,link:string,link_label:string,note_hint:string}>
     */
    public function forAccount(int $userId): array
    {
        if (!$this->roles->any()) {
            return [];
        }
        $rows = $userId > 0 ? $this->store->detailsOf($userId) : [];
        $out  = [];
        foreach ($this->roles->all() as $id => $role) {
            $mode  = $this->settings->mode($id);
            $row   = $rows[$id] ?? null;
            $state = $row['state'] ?? null;
            if ($state !== UserRoleStore::HELD && $mode === RoleSettings::OPEN) {
                $state = self::CAN_TAKE;
            } elseif ($state === null && $mode === RoleSettings::ASK) {
                $state = self::CAN_ASK;
            }
            if (!in_array($state, [self::CAN_ASK, self::CAN_TAKE, UserRoleStore::ASKED, UserRoleStore::HELD, UserRoleStore::REFUSED], true)) {
                continue;
            }
            $refused = $state === UserRoleStore::REFUSED;
            $why = $refused ? $this->askRefusal($mode, $row) : self::NOT_OFFERED;
            $out[]   = [
                'id'         => $id,
                'label'      => $role->label(),
                'about'      => $role->about(),
                'state'      => $state,
                'date'       => $row === null || $state === self::CAN_TAKE ? '' : $row['date'],
                'note'       => $refused || $state === UserRoleStore::ASKED ? (string) $row['note'] : '',
                'again'      => $refused ? date('Y-m-d H:i:s', $this->askAgainAt($row['date'])) : '',
                'ask_again'  => $why === '',
                'ask_wait'   => $why === self::TOO_SOON,
                'link'       => $role->link(),
                'link_label' => $role->linkLabel(),
                'note_hint'  => $role->noteHint(),
            ];
        }

        return $out;
    }

    /**
     * The user's requests that wait, for registered roles, for the admin's edit form.
     *
     * @return list<array{role:string,label:string,note:string,date:string}>
     */
    public function requestsOf(int $userId): array
    {
        return $this->waitingRequests($this->store->detailsOf($userId));
    }

    /**
     * @param array<string,array{state:string,date:string,note:?string}> $rows
     *
     * @return list<array{role:string,label:string,note:string,date:string}>
     */
    private function waitingRequests(array $rows): array
    {
        $out = [];
        foreach ($rows as $id => $row) {
            $role = $this->roles->get($id);
            if ($role !== null && $row['state'] === UserRoleStore::ASKED) {
                $out[] = ['role' => $id, 'label' => $role->label(), 'note' => (string) $row['note'], 'date' => $row['date']];
            }
        }

        return $out;
    }

    /**
     * Drop what this request remembers of the user, after a write.
     */
    public function forget(int $userId): void
    {
        unset($this->held[$userId]);
    }

    /**
     * When a user refused on $refusedOn may ask again, as a timestamp.
     */
    public function askAgainAt(string $refusedOn): int
    {
        return (int) strtotime($refusedOn) + self::WAIT_DAYS * 86400;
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
