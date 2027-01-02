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
use mindstellar\database\Db;
use mindstellar\event\DispatcherInterface;
use mindstellar\event\Event;
use mindstellar\exception\BlockedException;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\model\KeyValue;
use mindstellar\security\RateLimit;
use mindstellar\user\role\event\RoleRequestDecided;
use mindstellar\user\role\event\RoleRequested;
use mindstellar\user\role\event\UserRoleChanged;
use mindstellar\user\UserQuery;
use mindstellar\user\UserStore;
use mindstellar\utility\Clock;

/**
 * The only writer of roles. A full admin (not a moderator) gives, takes, approves and refuses; a user asks,
 * cancels or takes an open role only for themself. Events fire once the write is committed.
 */
final class RoleService
{
    public const NOTE_MAX = 500;

    /** Asks, cancels and takes a user may make in an hour. */
    public const CHANGES_PER_HOUR = 20;

    /**
     * t_key_value group: users whose sign-up role is announced once the account is confirmed; kept a year. The
     * value is the role taken in "open" mode, or null for a request.
     */
    private const UNANNOUNCED = 'user_role_unannounced';

    public function __construct(
        private UserRoles $roles,
        private UserRoleStore $store,
        private RolePolicy $policy,
        private RoleSettings $settings,
        private DispatcherInterface $events,
        private Clock $clock,
        private UserQuery $users,
        private KeyValue $kv
    ) {
    }

    /**
     * Make the role held, whatever state its row was in. An open request counts as approved.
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

        if (!$this->roles->has($roleId)) {
            throw new InvalidException('/role', 'unknown', __('No plugin has added this role.'));
        }

        return Db::transaction(fn (): bool => $this->giveAs($userId, $roleId, $adminId, $by, $this->lockedRows($userId)));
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

        return Db::transaction(fn (): bool => $this->takeAs($userId, $roleId, $adminId, $by, $this->store->rowsOf($userId)));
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
     * @throws NotFoundException  when the user does not exist
     */
    public function setHeld(int $userId, array $ticked, Actor $by): array
    {
        $adminId = $this->fullAdmin($by);
        $known   = array_keys($this->roles->all());

        return Db::transaction(function () use ($userId, $ticked, $by, $adminId, $known): array {
            $rows = $this->lockedRows($userId);
            $out  = ['given' => [], 'taken' => []];
            foreach ($known as $roleId) {
                if (in_array($roleId, $ticked, true)) {
                    if ($this->giveAs($userId, $roleId, $adminId, $by, $rows)) {
                        $out['given'][] = $roleId;
                    }
                } elseif ($this->takeAs($userId, $roleId, $adminId, $by, $rows)) {
                    $out['taken'][] = $roleId;
                }
            }
            foreach (array_diff(array_map('strval', array_keys($rows)), $known, $ticked) as $roleId) {
                if ($this->takeAs($userId, $roleId, $adminId, $by, $rows)) {
                    $out['taken'][] = $roleId;
                }
            }

            return $out;
        });
    }

    /** @return array<string,string> Role states after locking the account for the whole edit. */
    private function lockedRows(int $userId): array
    {
        if (!UserStore::lock($userId)) {
            throw new NotFoundException(__('The user was not found.'));
        }

        return $this->store->rowsOf($userId);
    }

    /**
     * The user asks for a role in "ask" mode, with an optional note.
     *
     * @throws ForbiddenException when $by is not that user
     * @throws InvalidException   when the role cannot be asked for now, or the note is too long
     */
    public function ask(int $userId, string $roleId, string $note, Actor $by): void
    {
        $this->self($userId, $by);
        $clean = self::cleanNote($note);
        $why   = $this->policy->mayAsk($userId, $roleId);
        if ($why !== '') {
            throw new InvalidException('/role', $why, self::refusal($why));
        }
        $this->throttle($userId);
        $refused = ($this->store->rowsOf($userId)[$roleId] ?? null) === UserRoleStore::REFUSED;
        if (!Db::transaction(fn (): bool => $this->writeAsk($userId, $roleId, $clean, $by, $refused))) {
            throw new InvalidException('/role', 'changed', __('Your roles changed meanwhile. Reload the page and try again.'));
        }
    }

    /**
     * The user withdraws a request that waits. A refused row stays, as it carries the wait.
     *
     * @return bool True when a request was removed
     *
     * @throws ForbiddenException when $by is not that user
     */
    public function cancel(int $userId, string $roleId, Actor $by): bool
    {
        $this->self($userId, $by);
        $this->throttle($userId);

        return Db::transaction(function () use ($userId, $roleId, $by): bool {
            if (!$this->store->removeIn($userId, $roleId, UserRoleStore::ASKED)) {
                return false;
            }
            $this->log($userId, 'role_cancel', $roleId, $by);
            $this->fire(new RoleRequestDecided($userId, $roleId, RoleRequestDecided::CANCELLED, '', 0));

            return true;
        });
    }

    /**
     * The user takes a role in "open" mode; a request or refusal they had for it is replaced.
     *
     * @return bool True when the role became held
     *
     * @throws ForbiddenException when $by is not that user
     * @throws InvalidException   when the role is not open to take
     */
    public function takeOpen(int $userId, string $roleId, Actor $by): bool
    {
        $this->self($userId, $by);
        if (!$this->isOpen($roleId)) {
            throw new InvalidException('/role', RolePolicy::NOT_OFFERED, self::refusal(RolePolicy::NOT_OFFERED));
        }
        $state = $this->store->rowsOf($userId)[$roleId] ?? null;
        if ($state === UserRoleStore::HELD) {
            return false;
        }
        $this->throttle($userId);

        return Db::transaction(fn (): bool => $this->writeOpen($userId, $roleId, $state, $by));
    }

    /**
     * The role a sign-up form picked, when the form offers it ("ask" or "open" mode), with its note cleaned.
     *
     * @return array{id:string,mode:string,note:?string}|null
     *
     * @throws InvalidException when the note of an "ask" role is too long
     */
    public function validateSignUp(string $roleId, string $note): ?array
    {
        if ($roleId === '') {
            return null;
        }
        foreach ($this->policy->forSignUp() as $role) {
            if ($role['id'] === $roleId) {
                return ['id' => $roleId, 'mode' => $role['mode'], 'note' => $role['mode'] === RoleSettings::ASK ? self::cleanNote($note) : null];
            }
        }

        return null;
    }

    /**
     * What the sign-up message adds for a role picked in this mode.
     */
    public static function signUpMessage(string $mode): string
    {
        return $mode === RoleSettings::ASK
            ? _m('We will e-mail you when your request is answered.')
            : _m('You can start right away.');
    }

    /**
     * Record the role picked on the sign-up form, by the role's mode: "ask" writes a request, "open" makes it
     * held. Any other mode, or an id no plugin registered, writes nothing.
     *
     * @throws InvalidException when the note is too long
     */
    public function atSignUp(int $userId, string $roleId, string $note): void
    {
        $by = Actor::user($userId);
        if ($this->policy->mayAsk($userId, $roleId) === '') {
            $clean = self::cleanNote($note);
            Db::transaction(fn (): bool => $this->writeAsk($userId, $roleId, $clean, $by, false));
        } elseif ($this->isOpen($roleId)) {
            Db::transaction(fn (): bool => $this->writeOpen($userId, $roleId, null, $by));
        }
    }

    /** Forget cached roles on every transition. Only a live account announces its sign-up role. */
    public function accountStateChanged(int $userId): void
    {
        $this->policy->forget($userId);
        $announcement = $this->kv->get(self::UNANNOUNCED, (string) $userId);
        if ($announcement === null || !$this->live($userId) || $this->kv->delete(self::UNANNOUNCED, (string) $userId) === 0) {
            return;
        }
        $open = $announcement['value'];
        foreach ($this->store->detailsOf($userId) as $roleId => $row) {
            if (!$this->roles->has($roleId)) {
                continue;
            }
            if ($row['state'] === UserRoleStore::ASKED) {
                $this->fire(new RoleRequested($userId, $roleId, (string) $row['note']));
            } elseif ($row['state'] === UserRoleStore::HELD && $roleId === $open) {
                $this->fire(new UserRoleChanged($userId, $roleId, true, 0));
            }
        }
    }

    /**
     * Turn a waiting request into the held role.
     *
     * @return bool False when no request waited
     *
     * @throws ForbiddenException when $by is not a full admin
     * @throws InvalidException   for a role no plugin registered
     */
    public function approve(int $userId, string $roleId, Actor $by): bool
    {
        $adminId = $this->fullAdmin($by);
        if (!$this->roles->has($roleId)) {
            throw new InvalidException('/role', 'unknown', __('No plugin has added this role.'));
        }

        return $this->approveAs($userId, $roleId, $adminId, $by);
    }

    /**
     * Approve several waiting requests; pairs whose role no plugin registered, or with no request, are skipped.
     *
     * @param list<array{int,string}> $pairs user id and role id
     *
     * @return int how many were approved
     *
     * @throws ForbiddenException when $by is not a full admin
     */
    public function approveMany(array $pairs, Actor $by): int
    {
        $adminId = $this->fullAdmin($by);
        $done    = 0;
        foreach ($pairs as [$userId, $roleId]) {
            if ($userId > 0 && $this->roles->has($roleId) && $this->approveAs($userId, $roleId, $adminId, $by)) {
                $done++;
            }
        }

        return $done;
    }

    /**
     * Refuse a waiting request, with an optional reason the user is shown.
     *
     * @return bool False when no request waited
     *
     * @throws ForbiddenException when $by is not a full admin
     * @throws InvalidException   when the reason is too long
     */
    public function refuse(int $userId, string $roleId, string $reason, Actor $by): bool
    {
        $adminId = $this->fullAdmin($by);
        $clean   = self::cleanNote($reason, __('Keep the reason to 500 characters.'));
        $now     = $this->now();

        return Db::transaction(function () use ($userId, $roleId, $clean, $now, $adminId, $by): bool {
            if (!$this->store->move($userId, $roleId, UserRoleStore::ASKED, UserRoleStore::REFUSED, $clean, $now)) {
                return false;
            }
            $this->log($userId, 'role_refuse', $roleId, $by);
            $this->fire(new RoleRequestDecided($userId, $roleId, RoleRequestDecided::REFUSED, (string) $clean, $adminId));

            return true;
        });
    }

    /**
     * A note or reason as stored: trimmed, null when empty.
     *
     * @throws InvalidException when it is longer than NOTE_MAX characters
     */
    public static function cleanNote(string $note, ?string $tooLong = null): ?string
    {
        $note = trim($note);
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX) {
            throw new InvalidException('/note', 'too_long', $tooLong ?? __('Keep the note to 500 characters.'));
        }

        return $note === '' ? null : $note;
    }

    /**
     * Write a request, from no row or from a refused one, and announce it. Runs inside a transaction.
     */
    private function writeAsk(int $userId, string $roleId, ?string $clean, Actor $by, bool $fromRefused): bool
    {
        $now = $this->now();
        $ok  = $fromRefused
            ? $this->store->move($userId, $roleId, UserRoleStore::REFUSED, UserRoleStore::ASKED, $clean, $now)
            : $this->store->insertNew($userId, $roleId, UserRoleStore::ASKED, $clean, $now);
        if ($ok) {
            $this->log($userId, 'role_ask', $roleId, $by);
            $this->announce($userId, $roleId, (string) $clean);
        }

        return $ok;
    }

    /**
     * Make an open role held, from no row or from the state $from. A request it replaces counts as cancelled.
     * Runs inside a transaction; an account not confirmed yet hears of it in accountStateChanged().
     */
    private function writeOpen(int $userId, string $roleId, ?string $from, Actor $by): bool
    {
        $now = $this->now();
        $ok  = $from === null
            ? $this->store->insertNew($userId, $roleId, UserRoleStore::HELD, null, $now)
            : $this->store->move($userId, $roleId, $from, UserRoleStore::HELD, null, $now);
        if (!$ok) {
            return false;
        }
        $this->policy->forget($userId);
        $this->log($userId, 'role_open', $roleId, $by);
        if ($from === UserRoleStore::ASKED) {
            $this->fire(new RoleRequestDecided($userId, $roleId, RoleRequestDecided::CANCELLED, '', 0));
        }
        if ($this->live($userId)) {
            $this->fire(new UserRoleChanged($userId, $roleId, true, 0));
        } else {
            $this->kv->set(self::UNANNOUNCED, (string) $userId, $roleId, $this->clock->now() + 365 * 86400);
        }

        return true;
    }

    private function isOpen(string $roleId): bool
    {
        return $this->roles->has($roleId) && $this->settings->mode($roleId) === RoleSettings::OPEN;
    }

    /**
     * @throws BlockedException when the user made too many role changes this hour
     */
    private function throttle(int $userId): void
    {
        if (!RateLimit::hit('role_request', (string) $userId, self::CHANGES_PER_HOUR, 3600)) {
            throw BlockedException::rateLimit(__('Too many role changes. Try again later.'), 3600 - (time() % 3600));
        }
    }

    /**
     * @param array<string,string> $rows role id => state, the user's rows before this call
     */
    private function giveAs(int $userId, string $roleId, int $adminId, Actor $by, array $rows): bool
    {
        $state = $rows[$roleId] ?? null;
        if ($state === UserRoleStore::HELD) {
            return false;
        }
        if ($state === UserRoleStore::ASKED) {
            return $this->writeApproval($userId, $roleId, $adminId, $by);
        }
        $this->store->put($userId, $roleId, UserRoleStore::HELD, null, $this->now());
        $this->changed($userId, $roleId, true, $adminId, $by);

        return true;
    }

    private function approveAs(int $userId, string $roleId, int $adminId, Actor $by): bool
    {
        return Db::transaction(fn (): bool => $this->writeApproval($userId, $roleId, $adminId, $by));
    }

    /** Approve one request in the caller's transaction. */
    private function writeApproval(int $userId, string $roleId, int $adminId, Actor $by): bool
    {
        if (!$this->store->move($userId, $roleId, UserRoleStore::ASKED, UserRoleStore::HELD, null, $this->now())) {
            return false;
        }
        $this->policy->forget($userId);
        $this->log($userId, 'role_approve', $roleId, $by);
        $this->fire(new RoleRequestDecided($userId, $roleId, RoleRequestDecided::APPROVED, '', $adminId));
        $this->fire(new UserRoleChanged($userId, $roleId, true, $adminId));

        return true;
    }

    /**
     * @param array<string,string> $rows role id => state, the user's rows before this call
     */
    private function takeAs(int $userId, string $roleId, int $adminId, Actor $by, array $rows): bool
    {
        if (($rows[$roleId] ?? null) !== UserRoleStore::HELD || !$this->store->removeIn($userId, $roleId, UserRoleStore::HELD)) {
            return false;
        }
        $this->changed($userId, $roleId, false, $adminId, $by);

        return true;
    }

    private function changed(int $userId, string $roleId, bool $held, int $adminId, Actor $by): void
    {
        $this->policy->forget($userId);
        $this->log($userId, $held ? 'role_give' : 'role_take', $roleId, $by);
        $this->fire(new UserRoleChanged($userId, $roleId, $held, $adminId));
    }

    /**
     * Fire RoleRequested now when the account is live; otherwise accountStateChanged() fires it later.
     */
    private function announce(int $userId, string $roleId, string $note): void
    {
        if ($this->live($userId)) {
            $this->fire(new RoleRequested($userId, $roleId, $note));

            return;
        }
        $open = $this->kv->get(self::UNANNOUNCED, (string) $userId)['value'] ?? null;
        $this->kv->set(self::UNANNOUNCED, (string) $userId, $open, $this->clock->now() + 365 * 86400);
    }

    private function live(int $userId): bool
    {
        $row = $this->users->statusRow($userId);

        return $row !== null && $row['b_active'] === '1' && $row['b_enabled'] === '1';
    }

    /**
     * Dispatch once the write commits. A listener's exception is logged, so the saved change still reads as done; an Error is a bug and is not caught.
     */
    private function fire(Event $event): void
    {
        Db::afterCommit(function () use ($event): void {
            try {
                $this->events->dispatch($event);
            } catch (\Exception $e) {
                error_log('Role event ' . $event::class . ' listener failed: ' . $e->getMessage());
            }
        });
    }

    private function log(int $userId, string $action, string $roleId, Actor $by): void
    {
        \Log::getInstance()->insertLog('user', $action, $userId, $roleId, $by->logRole(), $by->logId());
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', $this->clock->now());
    }

    /**
     * @throws ForbiddenException unless $by is the user $userId, not an admin
     */
    private function self(int $userId, Actor $by): void
    {
        if ($userId <= 0 || $by->isAdmin() || $by->userId() !== $userId) {
            throw new ForbiddenException(__('You can only change your own roles.'));
        }
    }

    private static function refusal(string $why): string
    {
        return match ($why) {
            RolePolicy::HELD     => __('You already have this role.'),
            RolePolicy::WAITING  => __('You have already asked for this role. You will get an e-mail with the answer.'),
            RolePolicy::TOO_SOON => sprintf(_n('You can ask for this role again %d day after it was refused.', 'You can ask for this role again %d days after it was refused.', RolePolicy::WAIT_DAYS), RolePolicy::WAIT_DAYS),
            default              => __('This role cannot be asked for.'),
        };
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
