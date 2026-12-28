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

namespace mindstellar\moderation;

use mindstellar\auth\Actor;
use mindstellar\billing\ListingCheckout;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\ListingStore;
use mindstellar\listing\SavedListing;
use mindstellar\utility\Clock;
use mindstellar\utility\DeferredMail;
use mindstellar\utility\SystemClock;

/**
 * What an admin does to a listing's status, for the listings screen and the API alike: run
 * through ListingService in one transaction, so stats, hooks and e-mails follow. A listing
 * already in the asked state is left alone; a change is logged under the admin who made it.
 */
final class ListingModeration
{
    /** Each action and what it does. */
    public const ACTIONS = [
        'activate'   => 'Activate a listing that waits for moderation',
        'deactivate' => 'Send a listing back to moderation',
        'enable'     => 'Unblock a listing',
        'disable'    => 'Block a listing',
        'spam'       => 'Mark a listing as spam',
        'unspam'     => 'Clear a listing\'s spam mark',
        'premium'    => 'Make a listing premium, with no end date',
        'unpremium'  => 'End a listing\'s premium status',
        'bump'       => 'Move a listing to the top of "newest first"',
    ];

    /** Each status flag => [its action when true, when false]; StatusFlags orders them. */
    public const FLAG_ACTIONS = [
        'blocked' => ['disable', 'enable'],
        'active'  => ['activate', 'deactivate'],
        'spam'    => ['spam', 'unspam'],
        'premium' => ['premium', 'unpremium'],
    ];

    public function __construct(private Clock $clock)
    {
    }

    public static function make(): self
    {
        return new self(new SystemClock());
    }

    /**
     * Run one of ACTIONS on a listing; a first approval tells the owner (ListingApproval).
     * Premium has no end date; a bump fires `item_bumped` as a bought bump does and keeps the first publish date.
     *
     * @param string $note what the activity log says the change came through, e.g. `API key #4`
     *
     * @return bool whether the listing changed
     * @throws NotFoundException for no such listing
     * @throws ConflictException when activating a blocked listing
     * @throws \LogicException for an action not in ACTIONS
     * @throws \RuntimeException when the write fails
     */
    public function apply(string $action, int $id, int $adminId, string $note): bool
    {
        if (!isset(self::ACTIONS[$action])) {
            throw new \LogicException('Unknown listing action ' . $action . '.');
        }
        $at      = date('Y-m-d H:i:s', $this->clock->now());
        $changed = (bool) DeferredMail::transaction(static function () use ($action, $id, $at): bool {
            // Locked, so an admin who blocks while another approves acts on what the other left.
            $row = ListingStore::find($id, ['pk_i_id', 'fk_i_user_id', 'fk_i_category_id', 'b_active', 'b_enabled', 'b_spam', 'b_premium', 'dt_first_pub_date'], true);
            if ($row === null) {
                throw new NotFoundException(_m('No such listing.'));
            }
            $row = Db::stringifyRow($row);
            // Before the first plain read: it may wait for the listing's jobs.
            if ($action === 'enable' && ListingHoldJobs::unblock($id, $row)) {
                // Publishing locks the seller before the listing, so it waits for this transaction to end.
                Db::afterCommit(static fn () => ListingCheckout::onUnblocked($id));

                return true;
            }
            $why    = in_array($action, ['activate', 'enable'], true) ? ListingApproval::why($id) : null;
            $result = self::change($action, $id, $row, new ListingService(), $at);
            if ($result === false) {
                throw new \RuntimeException('The listing could not be changed.');
            }
            // One approved earlier is announced by ListingApproval::settle() when it goes live.
            if ($result === true && $why !== null && $why !== ListingApproval::APPROVED) {
                ListingApproval::approved($id, $why);
            }

            return $result === true;
        });
        if ($changed) {
            // The change has committed; a failed log line must not turn it into an error.
            try {
                \Log::getInstance()->insertLog('item', $action, $id, $note, 'admin', $adminId);
            } catch (\Throwable $e) {
                error_log('ListingModeration: the ' . $action . ' of listing ' . $id . ' was not logged: ' . $e->getMessage());
            }
        }

        return $changed;
    }

    /**
     * Set several status flags at once, all or none: an unblock first, a block last, and a flag
     * already as asked left alone.
     *
     * @param array<string,bool> $flags keys of FLAG_ACTIONS
     *
     * @return string[] the actions that ran
     * @throws NotFoundException for no such listing
     * @throws ConflictException when activating a listing that stays blocked
     * @throws \LogicException for an unknown flag
     * @throws \RuntimeException when a write fails
     */
    public function applyFlags(int $id, array $flags, int $adminId, string $note): array
    {
        $row = ListingStore::find($id, ['pk_i_id', 'fk_i_user_id', 'fk_i_category_id', 'b_active', 'b_enabled', 'b_spam', 'b_premium', 'dt_first_pub_date'], true);
        if ($row === null) {
            throw new NotFoundException(_m('No such listing.'));
        }
        // A listing that is off for its account, its category, an approval or payment is not blocked yet; a Block outlasts those.
        $unpaid = ListingStatus::isHeld(Db::stringifyRow($row));
        if ($unpaid) {
            // A Block cancels these jobs, and may not wait for them after another flag's plain read.
            ListingHoldJobs::lock($id);
        }
        if (!empty($flags['blocked']) && !(int) $row['b_enabled']) {
            $reasons = ListingOffReasons::of(Db::stringifyRow($row));
            if (!ListingOffReasons::hasBlock($reasons) || in_array(ListingOffReasons::REFUSED, $reasons, true)) {
                $row['b_enabled'] = 1;
            }
        }

        return StatusFlags::run($flags, Db::stringifyRow($row), self::FLAG_ACTIONS, fn (string $action) => $this->apply($action, $id, $adminId, $note));
    }

    /**
     * An admin's edit and status flags, all or none: the edit saves first, then the flags change
     * as applyFlags() changes them.
     *
     * @param array<string,mixed>|null $data  listing data as ListingInput makes it; null for no edit
     * @param array<string,bool>       $flags keys of FLAG_ACTIONS
     *
     * @return bool false when the edit's write failed; nothing is kept then
     * @throws InvalidException with the edit's errors
     * @throws NotFoundException for no such listing
     * @throws ConflictException when activating a listing that stays blocked
     * @throws \RuntimeException when a status change fails
     */
    public function edit(int $id, ?array $data, Actor $actor, array $flags, int $adminId, string $note, ?ListingService $listings = null): bool
    {
        $setFlags = function () use ($id, $flags, $adminId, $note): void {
            if ($flags !== []) {
                $this->applyFlags($id, $flags, $adminId, $note);
            }
        };
        if ($data === null) {
            DeferredMail::transaction($setFlags);

            return true;
        }
        $notSaved = new \RuntimeException('The listing could not be saved.');
        try {
            // The edit opens the transaction after its pre hooks, and the flags join it.
            ($listings ?? new ListingService())->update($data, $actor, false, false, static function (SavedListing $saved) use ($setFlags, $notSaved): void {
                if ($saved->rows() === false) {
                    throw $notSaved;
                }
                $setFlags();
            });
        } catch (\RuntimeException $e) {
            if ($e !== $notSaved) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * @param array<string,string> $row the listing's status columns
     *
     * @return bool|null null when there is nothing to do, false when the write failed
     * @throws ConflictException when activating a blocked listing, or changing a held one
     */
    private static function change(string $action, int $id, array $row, ListingService $listings, string $at): ?bool
    {
        if (in_array($action, ['activate', 'enable', 'bump'], true) && ListingHoldJobs::holds($id, $row)) {
            throw new ConflictException(_m('The listing is waiting for payment. Publish it instead.'));
        }
        $is = static fn (string $column, int $value): bool => (int) $row[$column] === $value;
        if (in_array($action, ['deactivate', 'bump'], true) && ListingHoldJobs::blocked($id, $row)) {
            return null;
        }

        if ($action === 'disable') {
            $unpaid = ListingHoldJobs::block($id, $row);
            // A listing that waits for approval is hidden already; blocking it is the admin's no.
            $waited = ListingApproval::drop($id);
            if ($unpaid) {
                return true;
            }
            if ($is('b_enabled', 0)) {
                // Off for its owner, its category or an approval is not blocked yet: the mark makes it so.
                return (!ListingHoldJobs::blocked($id, $row) && ListingOffReasons::block($id)) || $waited ?: null;
            }
        }

        return match ($action) {
            'activate'   => ($is('b_active', 1) ? null : self::activate($id, $row, $listings)),
            'deactivate' => ($is('b_active', 0) ? null : $listings->deactivate($id)),
            'enable'     => ($is('b_enabled', 1) ? null : self::enable($id, $row, $listings)),
            'disable'    => $listings->disable($id),
            'spam'       => ($is('b_spam', 1) ? null : $listings->spam($id, true)),
            'unspam'     => ($is('b_spam', 0) ? null : $listings->spam($id, false)),
            'premium'    => ($is('b_premium', 1) ? null : $listings->premium($id, true)),
            'unpremium'  => ($is('b_premium', 0) ? null : $listings->premium($id, false)),
            'bump'       => self::bump($id, $at, $listings),
            default      => throw new \InvalidArgumentException('Unknown listing action'),
        };
    }

    /**
     * Unblock or approve. A listing whose owner or category is off stays off: that is a change when a
     * block or an approval ended, and nothing to do otherwise.
     *
     * @param array<string,string> $row
     */
    private static function enable(int $id, array $row, ListingService $listings): ?bool
    {
        $reasons = ListingOffReasons::of($row);
        if ($listings->enable($id)) {
            return true;
        }
        if (array_intersect($reasons, ListingOffReasons::PARENTS) === []) {
            return false;
        }

        return ListingOffReasons::hasBlock($reasons) || in_array(ListingOffReasons::APPROVAL, $reasons, true) ?: null;
    }

    /**
     * @param array<string,string> $row
     *
     * @throws ConflictException when the listing is blocked
     */
    private static function activate(int $id, array $row, ListingService $listings): bool
    {
        // One that is off only with its owner or its category is not blocked.
        $reasons = (int) $row['b_enabled'] === 1 ? [] : ListingOffReasons::of($row);
        if ((int) $row['b_enabled'] !== 1 && !ListingOffReasons::onlyParents($reasons)) {
            throw new ConflictException(ListingOffReasons::awaitsApproval($reasons)
                ? _m('The listing is waiting for approval. Approve it first.')
                : _m('The listing is blocked. Unblock it first.'));
        }

        return $listings->activate($id) === true;
    }

    private static function bump(int $id, string $at, ListingService $listings): bool
    {
        $listings->bump($id, $at);

        return true;
    }
}
