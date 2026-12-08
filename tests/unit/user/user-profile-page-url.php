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
 * The page links of a public profile carry one query string: with friendly URLs off the profile
 * address already has one, so the page and the items-per-page are joined to it with &.
 *
 * DB-free.  Usage: php tests/unit/user/user-profile-page-url.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// A shop has no public profile, so the links are tested on a classifieds site.
osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
View::getInstance()->_exportVariableToView('user', array('pk_i_id' => '7'));
// With friendly URLs on the address names the user, so the table is asked.
test_instance(User::class, new class () extends User {
    public function __construct()
    {
    }

    public function findByPrimaryKey($id, $locale = null)
    {
        return array('pk_i_id' => '7', 's_username' => 'ana');
    }
});

harness_section('friendly URLs off');
$profile = osc_user_public_profile_url();
pin('the profile address has a query string', 'http://localhost/index.php?page=user&action=pub_profile&id=7', $profile);
pin('a page and a page size are added with &', $profile . '&itemsPerPage=20&iPage=2', osc_user_list_items_pub_profile_url(2, 20));
pin('a page alone is added with &', $profile . '&iPage=2', osc_user_list_items_pub_profile_url(2));
pin('a page size alone is added with &', $profile . '&itemsPerPage=20', osc_user_list_items_pub_profile_url('', 20));
pin('no page and no size is the profile address', $profile, osc_user_list_items_pub_profile_url());

harness_section('friendly URLs on');
osc_set_preference('rewriteEnabled', '1');
osc_set_preference('rewrite_user_profile', 'user/profile');
osc_reset_preferences();
$friendly = osc_user_public_profile_url();
check('the profile address has no query string', !str_contains($friendly, '?'), $friendly);
pin('the page is a path segment, the size a query', rtrim($friendly, '/') . '/2?itemsPerPage=20', osc_user_list_items_pub_profile_url(2, 20));

exit(harness_result());

/* file end: ./tests/unit/user/user-profile-page-url.php */
