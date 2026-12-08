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
 * Actor::visitor() never carries an admin, even when one is signed in; visitorOrAdmin() does.
 * Both carry the signed-in user, the request address and the secret. fromSession() picks one role.
 *
 * DB-free.  Usage: php tests/unit/user/actor-visitor.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\auth\Actor;

/** Sign the user and the admin in; 0 is nobody. */
$signIn = static function (int $user, int $admin): void {
    test_sign_in_user($user > 0 ? array('pk_i_id' => (string) $user) : null);
    test_sign_in_admin($admin);
};

$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
Params::init();

harness_section('User and admin both signed in');
$signIn(12, 3);

$visitor = Actor::visitor('s3cret');
pin('visitor() carries the user', 12, $visitor->userId());
pin('visitor() has no admin', null, $visitor->adminId());
check('visitor() is not an admin', !$visitor->isAdmin());
pin('visitor() carries the address', '203.0.113.7', $visitor->ip());
pin('visitor() carries the secret', 's3cret', $visitor->secret());

$either = Actor::visitorOrAdmin('s3cret');
pin('visitorOrAdmin() carries the user', 12, $either->userId());
pin('visitorOrAdmin() carries the admin', 3, $either->adminId());
pin('visitorOrAdmin() carries the address', '203.0.113.7', $either->ip());
pin('visitorOrAdmin() carries the secret', 's3cret', $either->secret());

harness_section('Guest');
$signIn(0, 0);
$guest = Actor::visitorOrAdmin('k');
pin('no user', null, $guest->userId());
pin('no admin', null, $guest->adminId());
check('is a guest', $guest->isGuest());
pin('still carries the secret', 'k', $guest->secret());

harness_section('fromSession');
$signIn(12, 3);
$asAdmin = Actor::fromSession(true);
pin('admin: admin id', 3, $asAdmin->adminId());
pin('admin: no user', null, $asAdmin->userId());
pin('admin: address', '203.0.113.7', $asAdmin->ip());
$asUser = Actor::fromSession(false);
pin('user: user id', 12, $asUser->userId());
pin('user: no admin', null, $asUser->adminId());
pin('user: address', '203.0.113.7', $asUser->ip());

harness_section('admin rights with no admin signed in');
$sapi = new ReflectionProperty(Actor::class, 'sapi');
$signIn(0, 0);
check('on the command line, admin 0 keeps admin rights', Actor::fromSession(true)->isAdmin());
$sapi->setValue(null, 'fpm-fcgi');
$web = Actor::fromSession(true);
check('on a public page, a guest asking for admin rights stays a guest', $web->isGuest() && !$web->isAdmin());
$signIn(12, 0);
pin('and a signed-in user stays that user', array(12, null), array(Actor::fromSession(true)->userId(), Actor::fromSession(true)->adminId()));
$signIn(0, 0);
check('a scheduled job or cron task keeps admin rights', Actor::runAsSystem(static fn (): bool => Actor::fromSession(true)->isAdmin()));
check('and gives them back when it ends', !Actor::fromSession(true)->isAdmin());
$signIn(0, 3);
pin('a signed-in admin is that admin on any page', 3, Actor::fromSession(true)->adminId());
$sapi->setValue(null, PHP_SAPI);

exit(harness_result());
