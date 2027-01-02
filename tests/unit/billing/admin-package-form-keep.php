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
 * A refused package save draws the form again with what was typed and names each refused
 * field, instead of redirecting with nothing kept.
 * Usage: php tests/unit/billing/admin-package-form-keep.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\PackageStore;

admin_billing_site('osc_admin_package_keep');

harness_section('a refused save');
$page = drive('package_post', ['name' => '', 'amount' => 'abc', 'currency' => 'USD', 'credits' => '0', 'position' => '2']);
$html = $page['html'];
pin('no redirect', '', $page['redirect']);
check('the form is drawn again', str_contains($html, 'name="action" value="package_post"'));
check('the typed currency and position are kept', str_contains($html, 'value="USD"') && str_contains($html, 'value="2"'));
check('the typed amount is kept', str_contains($html, 'value="abc"'));
foreach (['Enter a name for this package', 'Enter a valid amount, 0 or more', 'Credits must be at least 1'] as $msg) {
    check("names the field: $msg", str_contains($html, $msg));
}
check('the fields are marked invalid', substr_count($html, 'aria-invalid="true"') === 3);

harness_section('a refused edit keeps the package id');
$id = PackageStore::create(['s_name' => 'Starter', 'i_amount' => 5000000, 's_currency' => 'USD', 'i_credits' => 10, 'i_position' => 0, 'b_enabled' => 1]);
$id = is_int($id) ? $id : (int) ($id['pk_i_id'] ?? $id);
$page = drive('package_post', ['id' => $id, 'name' => 'Starter plus', 'amount' => '-1', 'currency' => 'USD', 'credits' => '10']);
check('the name typed is shown, not the stored one', str_contains($page['html'], 'value="Starter plus"') && !str_contains($page['html'], 'value="Starter"'));
check('the id is posted again', str_contains($page['html'], 'name="id" value="' . $id . '"'));
pin('nothing was saved', 'Starter', PackageStore::find($id)['s_name']);

harness_section('a good save');
$page = drive('package_post', ['id' => $id, 'name' => 'Starter plus', 'amount' => '6', 'currency' => 'USD', 'credits' => '12']);
pin('saves and redirects', ['Starter plus', 'http://localhost/oc-admin/index.php?page=billing&action=packages'], [PackageStore::find($id)['s_name'], $page['redirect']]);

exit(harness_result());
