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
 * The row builders of tests/lib/seeds.php: each row reads back through the product's own model,
 * with its defaults and an override.
 * Usage: php tests/unit/core/test-seeds.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\fields\FieldQuery;
use mindstellar\model\Resource;
use mindstellar\security\BanRuleStore;

$admin  = api_admin_boot('osc_test_seeds');
$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat  = seed_category($admin, 'Goods', null, $locale);
$user = seed_user($admin, 'sue', 'sue@example.test');
$item = seed_item($admin, $cat, $user, 'Tee');
$item2 = seed_item($admin, $cat, $user, 'Mug');

harness_section('seed_admin');
$id  = seed_admin($admin);
$row = Admin::newInstance()->findByPrimaryKey($id);
pin('defaults: name, username, email, not a moderator', array('A', 'a', 'a@example.test', 0), array($row['s_name'], $row['s_username'], $row['s_email'], (int) $row['b_moderator']));
$mod = seed_admin($admin, 'mod', array('b_moderator' => 1, 's_email' => 'm@x.test'));
$row = Admin::newInstance()->findByUsername('mod');
pin('overrides: moderator and email', array($mod, 1, 'm@x.test'), array((int) $row['pk_i_id'], (int) $row['b_moderator'], $row['s_email']));

harness_section('seed_item_meta');
$field = seed_meta_field($admin, 'Colour', 'TEXT', $cat);
pin('a value row is written', 0, seed_item_meta($admin, $item, $field, 'Red'));
$values = array_column(FieldQuery::forItem($item), 's_value');
pin('the listing reads it back', array('Red'), $values);

harness_section('seed_alert');
$a = seed_alert($admin, 'tom@example.test');
$found = Alerts::newInstance()->findByEmail('tom@example.test');
pin('defaults: one active daily alert', array(1, 'DAILY', 1), array(count($found), $found[0]['e_type'], (int) $found[0]['b_active']));
seed_alert($admin, 'ann@example.test', array('e_type' => 'WEEKLY', 'fk_i_user_id' => $user));
pin('overrides: type and user', array('WEEKLY', $user), array(Alerts::newInstance()->findByEmail('ann@example.test')[0]['e_type'], (int) Alerts::newInstance()->findByUser($user)[0]['fk_i_user_id']));

harness_section('seed_comment');
$c   = seed_comment($admin, $item);
$all = ItemComment::newInstance()->findByItemIDAll($item);
pin('defaults: a visible comment by Bo', array(1, 'Bo', 1, 1), array(count($all), $all[0]['s_author_name'], (int) $all[0]['b_active'], (int) $all[0]['b_enabled']));
seed_comment($admin, $item2, array('b_active' => 0, 'i_rating' => 4, 'fk_i_user_id' => $user));
$row = ItemComment::newInstance()->findByItemIDAll($item2)[0] ?? null;
check('overrides: a held comment is not in the list', $row === null || (int) $row['b_active'] === 0);
pin('...and the rating is stored', 4, (int) $admin->query('SELECT i_rating FROM ' . DB_TABLE_PREFIX . 't_item_comment WHERE fk_i_item_id = ' . $item2)->fetch_row()[0]);

harness_section('seed_resource');
$r   = seed_resource($admin, 'user', $user, array('s_path' => 'avatars/'));
$row = (new Resource())->findByPrimaryKey($r);
pin('any owner: type, owner, path and default name', array('user', $user, 'avatars/', 'photo'), array($row['s_owner_type'], (int) $row['i_owner_id'], $row['s_path'], $row['s_name']));
pin('...found by its owner', array($r), array_map(static fn (array $x): int => (int) $x['pk_i_id'], (new Resource())->findByOwner('user', $user)));

harness_section('seed_city_area');
$region = seed_region($admin, 'US', 'Texas');
$city   = seed_city($admin, $region, 'Austin');
$area   = seed_city_area($admin, $city);
$row    = CityArea::newInstance()->findByPrimaryKey($area);
pin('default name and city', array('Downtown', $city), array($row['s_name'], (int) $row['fk_i_city_id']));
pin('a fixed id is kept', 77, seed_city_area($admin, $city, 'Uptown', 77));
pin('the city lists both', array('Downtown', 'Uptown'), array_column(CityArea::newInstance()->findByCity($city), 's_name'));

harness_section('seed_ban_rule');
$b = seed_ban_rule($admin, 'spam', '1.2.3.4');
BanRuleStore::forget();
$rule = array_values(array_filter(BanRuleStore::all(), static fn (array $r): bool => (int) $r['pk_i_id'] === $b))[0];
pin('name, ip, empty email and scope all', array('spam', '1.2.3.4', '', 'all'), array($rule['s_name'], $rule['s_ip'], $rule['s_email'], $rule['s_scope']));
seed_ban_rule($admin, 'mail', '', 'a@x.test', array('s_scope' => 'register'));
BanRuleStore::forget();
pin('overrides: scope', array('all', 'register'), array_column(BanRuleStore::all(), 's_scope'));

harness_section('seed_meta_group');
$f1 = seed_meta_field($admin, 'Make', 'TEXT');
$f2 = seed_meta_field($admin, 'Year', 'NUMBER');
$g  = seed_meta_group($admin, 'Vehicle', array('position' => 5, 'fields' => array($f2, $f1), 'categories' => array($cat)));
$grp = FieldGroup::newInstance()->findByPrimaryKey($g);
pin('name, slug and position', array('Vehicle', 'vehicle', 5), array($grp['s_name'], $grp['s_slug'], (int) $grp['i_position']));
pin('its fields come back in the order given', array('Year', 'Make'), array_column(Field::newInstance()->findByGroup($g), 's_name'));
pin('its categories come back', array($cat), FieldGroup::newInstance()->categories($g));

harness_section('seed_item_stats');
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_item_stats WHERE fk_i_item_id = ' . $item2);
pin('a stats row with counters', 0, seed_item_stats($admin, $item2, array('i_num_views' => 9)));
pin('the model reads the views', 9, (int) ItemStats::newInstance()->getViews($item2));

harness_section('seed_order');
$m      = static fn (int $units): int => $units * 1000000;
$lines  = array(
    array('kind' => 'item', 'item_id' => $item, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)),
    array('kind' => 'shipping', 'title' => 'Post', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)),
);
$paid = seed_order($user, $lines);
pin('total is the sum of the lines, paid, goods', array($m(35), Order::STATUS_PAID, Order::KIND_GOODS), array($paid->getAmount(), $paid->getStatus(), $paid->getMeta()['_kind']));
pin('both lines are stored', array('Tee', 'Post'), array_column(OrderLineStore::ofOrder($paid->getId()), 'title'));
$open = seed_order($user, $lines, array('paid' => false, 'gateway' => 'cod'));
pin('paid false leaves it pending on its gateway', array(Order::STATUS_PENDING, 'cod'), array($open->getStatus(), $open->getGateway()));
$settled = seed_order($user, $lines, array('paid' => 'settle'));
pin('settle marks it paid through the store', Order::STATUS_PAID, OrderStore::find($settled->getId())->getStatus());

exit(harness_result());
