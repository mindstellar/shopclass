<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * osc_is_moderator() for each kind of admin row.
 *
 * DB-free.  Usage: php tests/moderator-check.php
 */

define('ABS_PATH', dirname(__DIR__) . '/');

require_once __DIR__ . '/lib/harness.php';

class Admin
{
    /** @var array<string,string>|false */
    public static $row = false;

    public static function newInstance(): self
    {
        return new self();
    }

    public static function getInstance(): self
    {
        return new self();
    }

    public function findByPrimaryKey($id)
    {
        return self::$row;
    }
}

function osc_logged_admin_id()
{
    return $GLOBALS['adminId'];
}

require_once ABS_PATH . 'oc-includes/osclass/helpers/hDefines.php';

$is = static function (int $id, $row): bool {
    $GLOBALS['adminId'] = $id;
    Admin::$row = $row;

    return osc_is_moderator();
};
pin('a full admin is not a moderator', false, $is(3, array('pk_i_id' => '3', 'b_moderator' => '0')));
pin('a moderator is', true, $is(3, array('pk_i_id' => '3', 'b_moderator' => '1')));
pin('an admin whose row is gone has only the rights of a moderator', true, $is(3, false));
pin('a table from before moderators has full admins', false, $is(3, array('pk_i_id' => '3')));
pin('nobody signed in is no moderator', false, $is(0, false));

exit(harness_result());
