<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Shop mode over the API: a teacher's token posts no product whatever role members it sends, and the
 * owner's PATCH, DELETE, photo remove and photo add on their product are refused with the product unchanged. An admin
 * key still edits and deletes it.
 *
 * Usage:  php tests/models/api/api-role-posting.php     (standalone, own scratch database)
 *         php tests/run-models.php api-role-posting     (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\apikey\ApiSettings;
use mindstellar\auth\Actor;
use mindstellar\exception\ForbiddenException;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\listing\PhotoService;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles2_t6_api');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Baking', seed_category($admin, 'Courses'));
foreach ([
    'enabled_users'                => '1',
    'currency'                     => 'USD',
    'enableField#f_price@items'    => '1',
    'enableField#images@items'     => '1',
    'numImages@items'              => '3',
    'allowedExt'                   => 'png,gif,jpg,jpeg,webp',
    'moderate_items'               => '-1',
    'items_wait_time'              => '0',
    'description_character_length' => '5000',
    'language'                     => 'en_US',
] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.82';

$teacher = seed_user($admin, 'tess', 'tess@example.test');
$hash    = password_hash('open sesame', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
$admin->query("UPDATE {$p}t_user SET s_password = '" . $admin->real_escape_string($hash) . "'");
(new UserRoleStore())->put($teacher, 'teacher', 'held', null, '2026-12-01 10:00:00');
role_kit_load();

$actor  = Actor::user($teacher, '192.0.2.82')->postingAs('teacher');
$course = (new ListingService())->create(ListingInput::fromArray([
    'catId'       => (string) $cat,
    'countryId'   => 'US',
    'country'     => 'United States',
    'title'       => ['en_US' => 'Learn to bake bread'],
    'description' => ['en_US' => 'Six lessons on flour, water, salt and time.'],
    'price'       => '25',
    'product'     => ['sell' => '1'],
], $actor, true), $actor)->id();
(new ListingService())->enable($course);

$call    = api_admin_caller(static fn (): ApiSettings => new ApiSettings(true, userKeys: true, registration: true));
$token   = (string) ($call('POST', 'auth/token', ['grant_type' => 'password', 'username' => 'tess@example.test', 'password' => 'open sesame'])->body()['access_token'] ?? '');
$boss    = api_admin_key(api_admin_seed_admin($admin, 'boss'));
$row     = static fn (): array => (array) $admin->query("SELECT i.i_price, i.b_enabled, d.s_title FROM {$p}t_item i JOIN {$p}t_item_description d ON d.fk_i_item_id = i.pk_i_id WHERE i.pk_i_id = $course")->fetch_assoc();
$count   = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_item")->fetch_row()[0];
$listing = [
    'category_id' => $cat,
    'title'       => 'Learn to bake cake',
    'description' => 'Four lessons on sponge, cream and patience.',
    'price'       => '30',
    'currency'    => 'USD',
    'country'     => 'US',
];
check('the teacher signs in', $token !== '');

harness_section('POST /listings');
$before = $count();
pin('a plain post: 403 feature_disabled', '403 feature_disabled', api_admin_code($call('POST', 'listings', $listing, $token)));
foreach (['role', 'posting_as', 'postingRole'] as $member) {
    $r = $call('POST', 'listings', $listing + [$member => 'teacher'], $token);
    pin("$member is refused as an unknown member", [422, ['/' . $member]], [$r->status(), array_column($r->body()['errors'] ?? [], 'pointer')]);
}
pin('no product was made', $before, $count());

harness_section('PATCH and DELETE /listings/{id} by the owner');
$stored = $row();
pin('PATCH: 403 feature_disabled', '403 feature_disabled', api_admin_code($call('PATCH', 'listings/' . $course, ['price' => '1'], $token)));
pin('DELETE: 403 feature_disabled', '403 feature_disabled', api_admin_code($call('DELETE', 'listings/' . $course, null, $token)));
pin('the product is unchanged', $stored, $row());

harness_section('photos of the product by the owner');
$photo  = seed_photo($admin, $course);
$photos = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_resource WHERE s_owner_type = 'item' AND i_owner_id = $course")->fetch_row()[0];
$jpeg   = sys_get_temp_dir() . '/role-photo-' . bin2hex(random_bytes(4)) . '.jpg';
imagejpeg(imagecreatetruecolor(64, 48), $jpeg, 80);
$file = ['name' => ['a.jpg'], 'type' => ['image/jpeg'], 'tmp_name' => [$jpeg], 'error' => [UPLOAD_ERR_OK], 'size' => [(int) filesize($jpeg)]];
$add  = static function () use ($course, $file, $teacher): string {
    try {
        (new PhotoService())->add($course, $file, Actor::user($teacher, '192.0.2.82'));
    } catch (ForbiddenException $e) {
        return $e->reason();
    }

    return 'allowed';
};
pin('adding a photo, as POST photos does: refused', ForbiddenException::DISABLED, $add());
@unlink($jpeg);
pin('DELETE a photo: 403 feature_disabled', '403 feature_disabled', api_admin_code($call('DELETE', 'listings/' . $course . '/photos/' . $photo, null, $token)));
pin('the photos are unchanged', 1, $photos());

harness_section('an admin key');
pin('PATCH /admin/listings/{id}: 200', 200, $call('PATCH', 'admin/listings/' . $course, ['price' => '20'], $boss)->status());
pin('the price changed', (string) (20 * 1000000), $row()['i_price'] ?? null);
pin('DELETE /admin/listings/{id}: 204', 204, $call('DELETE', 'admin/listings/' . $course, null, $boss)->status());
pin('the product is gone', [], $row());

exit(harness_result());
