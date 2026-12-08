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
 * Shop mode has no public user profile: the route answers 404 for everyone, the profile URL
 * helpers and the API link are empty, and the sitemap lists none. Classifieds mode is unchanged.
 * DB-free.  Usage: php tests/unit/user/shop-no-profile.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

/** Set the site mode, with an admin signed in and no user. */
$mode = static function (string $mode): void {
    osc_set_preference('site_mode', $mode);
    osc_reset_preferences();
};
test_sign_in_admin(1);
View::getInstance()->_exportVariableToView('user', array('pk_i_id' => '7'));
// No user in the table, whoever is asked for.
test_instance(User::class, new class () extends User {
    public function __construct()
    {
    }

    public function findByPrimaryKey($id, $locale = null)
    {
        return null;
    }

    public function findByUsername($username, $locale = null)
    {
        return null;
    }
});

/** The real controller, with what it was told to do recorded. */
$profile = static function (): array {
    $probe = new class () extends CWebUserNonSecure {
        public array $log = [];

        public function __construct()
        {
        }

        public function do404()
        {
            $this->log[] = '404';
        }

        protected function redirectShopperHome(): void
        {
            $this->log[] = 'shopper';
        }
    };
    (new ReflectionMethod(CWebUserNonSecure::class, 'publicProfile'))->invoke($probe);

    return $probe->log;
};

harness_section('route');
$mode('shop');
pin('shop mode: 404 before any admin, shopper or guest rule', ['404'], $profile());
$mode('classifieds');
pin('classifieds mode still runs the shopper check, then looks the user up', ['shopper', '404'], $profile());

harness_section('url helpers');
$mode('shop');
pin('shop mode: profile url is empty', '', osc_user_public_profile_url(7));
pin('shop mode: profile url of the current user is empty', '', osc_user_public_profile_url());
pin('shop mode: paged profile url is empty', '', osc_user_list_items_pub_profile_url(2, 20));
$mode('classifieds');
pin('classifieds mode: profile url', 'http://localhost/index.php?page=user&action=pub_profile&id=7', osc_user_public_profile_url(7));
pin('classifieds mode: paged profile url', 'http://localhost/index.php?page=user&action=pub_profile&id=7&itemsPerPage=20&iPage=2', osc_user_list_items_pub_profile_url(2, 20));

harness_section('API link');
$links = new mindstellar\api\serializer\SiteLinks();
$mode('shop');
pin('shop mode: the user link is empty', '', $links->user(7, 'ana'));
$mode('classifieds');
pin('classifieds mode: the user link', 'http://localhost/index.php?page=user&action=pub_profile&id=7', $links->user(7, 'ana'));

harness_section('sitemap');
$sitemap = harness_code_only((string) file_get_contents(ABS_PATH . 'oc-includes/osclass/classes/Sitemap.php'));
check('the sitemap builds no profile url', !str_contains($sitemap, 'profile'));

harness_section('API: GET users/{id} in shop mode');

$visible = new ReflectionMethod(\mindstellar\api\controller\UsersController::class, 'visible');
$visible->setAccessible(true);
$seen = static function (array $user, \mindstellar\apikey\Credential $who, bool $profiles) use ($visible): bool {
    try {
        $visible->invoke(null, $user, $who, $profiles);
    } catch (\mindstellar\api\ProblemException $e) {
        return false;
    }

    return true;
};
$live  = ['pk_i_id' => 7, 'b_enabled' => 1, 'b_active' => 1];
$guest = \mindstellar\apikey\Credential::anonymous(['listings:read']);
$self  = new \mindstellar\apikey\Credential(\mindstellar\apikey\CredentialKind::USER, ['listings:read'], 7);
check('classifieds: a visitor sees a live user', $seen($live, $guest, true));
check('shop mode: a visitor gets 404 for a live user', !$seen($live, $guest, false));
check('shop mode: the user still sees themself', $seen($live, $self, false));

exit(harness_result());

/* file end: ./tests/unit/user/shop-no-profile.php */
