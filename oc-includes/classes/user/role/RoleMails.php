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

use mindstellar\container\Container;
use mindstellar\mail\CoreEmails;
use mindstellar\user\role\event\RoleRequestDecided;
use mindstellar\user\UserStore;

/**
 * Tells a user how their role request ended. A cancelled request sends nothing.
 */
final class RoleMails
{
    /**
     * `RoleRequestDecided`: mail the user once the answer is committed. Never throws.
     */
    public static function onRoleRequestDecided(RoleRequestDecided $event): void
    {
        if ($event->outcome() === RoleRequestDecided::CANCELLED) {
            return;
        }
        try {
            $c    = Container::root();
            $role = $c->get(UserRoles::class)->get($event->roleId());
            $user = UserStore::find($event->userId());
            if ($role === null || !is_array($user)) {
                return;
            }
            $locale = osc_language();
            if ($event->outcome() === RoleRequestDecided::APPROVED) {
                CoreEmails::roleApproved($user, $role->label(), $role->link(), $role->linkLabel(), $locale);

                return;
            }
            $row   = $c->get(UserRoleStore::class)->detailsOf($event->userId())[$event->roleId()] ?? null;
            $again = $c->get(RolePolicy::class)->askAgainAt($row['date'] ?? date('Y-m-d H:i:s'));
            CoreEmails::roleRefused($user, $role->label(), $event->reason(), osc_format_date(date('Y-m-d', $again)), $locale);
        } catch (\Throwable $e) {
            error_log('RoleMails: ' . $e->getMessage());
        }
    }
}
