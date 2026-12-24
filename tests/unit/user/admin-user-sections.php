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

/**
 * A user editor with sections keeps all panels and plugin fields in the profile form.
 * Usage: php tests/unit/user/admin-user-sections.php
 */

define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

$db = api_admin_boot('osc_admin_user_sections');
seed_locale($db);
osc_set_preference('version', OSCLASS_VERSION);
$id = seed_user($db);
$adminId = api_admin_seed_admin($db, 'owner');
test_sign_in_admin($adminId);
AdminThemes::getInstance()->declare(['features' => ['profile-sections']]);
osc_add_hook('register_user_roles', static function (): void {
    osc_register_user_role('editor', ['label' => 'Editor']);
});
osc_add_hook('user_profile_form', static function (): void {
    echo '<input name="additional_field"/>';
});
$result = test_admin_request(static fn () => (new CAdminUsers())->doModel(), 'users', 'edit', [], ['id' => $id]);
$tree = test_html_xpath($result['html']);
$form = "//form[@id='register']";
$panel = static fn (string $name): string => "$form//section[contains(@class,'osc-user-$name')]";
pin('no placeholder date on a new account', 'Never', $tree->evaluate("normalize-space(" . $panel('account') . "//dt[.='Last seen']/following-sibling::dd)"));
foreach (['roles' => 'roles[]', 'profile' => 's_email', 'location' => 'address', 'password' => 's_password2', 'more' => 'additional_field'] as $group => $field) {
    $control = $panel($group) . "//input[@name='$field' and not(@disabled or ancestor::fieldset[@disabled]) and (not(@form) or @form='register')]";
    if ($group === 'roles') {
        $control .= "[@value='editor' and @type='checkbox']";
    }
    pin("$group submits $field", 1.0, $tree->evaluate("count($control)"));
}
pin('the save action follows every section', 1.0, $tree->evaluate("count($form//button[@type='submit' and not(ancestor::section) and not(following::section)])"));

$admins = test_admin_request(static fn () => (new CAdminAdmins())->doModel(), 'admins', '');
$boxes = test_html_xpath($admins['html']);
pin('the admin selector names its account', 'Select owner', $boxes->evaluate("string(//input[@name='id[]' and @value='$adminId']/@aria-label)"));

exit(harness_result());
