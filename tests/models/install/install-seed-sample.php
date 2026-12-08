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
 * The installer's sample data: custom field groups reach child categories, every sample
 * listing is saved active with its field values, products carry stock and variants,
 * the ids are recorded as they are made, and a second run adds nothing.
 *
 * Usage:  php tests/models/install/install-seed-sample.php       (standalone, own scratch database)
 *         php tests/run-models.php install-seed-sample   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_install_seed_sample');
if (!function_exists('osc_base_path')) {
    function osc_base_path()
    {
        return UPLOADS_PATH;
    }
}
foreach (array('hItems', 'hUtils', 'hKv') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}
require_once ABS_PATH . 'oc-includes/osclass/install-functions.php';

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
foreach (array('enableField#f_price@items' => '1', 'enableField#images@items' => '1', 'moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'admin_language' => 'en_US',
    'title_character_length' => '100', 'description_character_length' => '5000', 'currency' => 'USD',
    'maxSizeKb' => '2048', 'allowedExt' => 'png,gif,jpg,jpeg,webp', 'dimThumbnail' => '240x200', 'dimPreview' => '480x340', 'dimNormal' => '640x480') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.71';

$count = static fn (string $sql): int => (int) $admin->query($sql)->fetch_row()[0];

$pack = sys_get_temp_dir() . '/sample-pack-' . getmypid() . '/';
mkdir($pack);
imagewebp(imagecreatetruecolor(640, 480), $pack . 'car-hatchback.webp');
// Starts like a webp but is not one, so the image library refuses it.
file_put_contents($pack . 'bike-trek.webp', 'RIFF' . pack('V', 100) . 'WEBP' . str_repeat('x', 100));
$temps = static fn (): int => count(glob(sys_get_temp_dir() . '/sample??????') ?: array());
$tempsBefore = $temps();

harness_section('core services');
// The installer starts with an empty container; the sample step must fill it.
\mindstellar\container\Container::use(new \mindstellar\container\Container());
\mindstellar\boot\Boot::services();
$dispatcher = \mindstellar\container\Container::root()->get(\mindstellar\event\DispatcherInterface::class);
\mindstellar\boot\Boot::services();
check('a second services() call keeps the same dispatcher', \mindstellar\container\Container::root()->get(\mindstellar\event\DispatcherInterface::class) === $dispatcher);
\mindstellar\container\Container::use(new \mindstellar\container\Container());

harness_section('classifieds sample');
install_seed_categories('classifieds');
$result = install_seed_sample('classifieds', $pack);
$photoErrors = array_values(array_filter($result['errors'], static fn (string $e): bool => str_starts_with($e, 'bike-trek: ')));
check('the only error names the corrupt photo', count($photoErrors) === 1 && count($result['errors']) === 1);
check('26 listings made', $result['listings'] === 26 && $result['failed'] === 0);
check('the listing with the corrupt photo is saved without it', $count("SELECT COUNT(*) FROM {$p}t_item_description WHERE s_title LIKE 'Hybrid commuter bike%'") === 1);
check('no temp copy is left', $temps() === $tempsBefore);
check('every priced sample listing has a currency', $count("SELECT COUNT(*) FROM {$p}t_item WHERE i_price IS NOT NULL AND (fk_c_currency_code IS NULL OR fk_c_currency_code = '')") === 0);
check('26 listings active', $count("SELECT COUNT(*) FROM {$p}t_item WHERE b_active = 1 AND b_enabled = 1") === 26);
check('the kv group holds the item ids', count(osc_kv_get('sample', 'items', array())) === 26);
check('the kv group holds every field id', count(osc_kv_get('sample', 'fields', array())) === $count("SELECT COUNT(*) FROM {$p}t_meta_fields"));
check('the kv group holds 7 group ids', count(osc_kv_get('sample', 'groups', array())) === 7);

$cars = $count("SELECT fk_i_category_id FROM {$p}t_category_description WHERE s_name = 'Cars'");
$names = array_column(\Field::getInstance()->findByCategory($cars), 's_name');
check('Vehicle fields reach the Cars category', in_array('Make', $names, true) && in_array('Mileage', $names, true));
$names = array_column(\Field::getInstance()->findByCategory(
    $count("SELECT fk_i_category_id FROM {$p}t_category_description WHERE s_name = 'Mobile Phones'")
), 's_name');
check('Item fields reach Mobile Phones', $names === array('Brand', 'Condition', 'Colour'));
check('field values were stored', $count("SELECT COUNT(*) FROM {$p}t_item_meta m JOIN {$p}t_meta_fields f ON f.pk_i_id = m.fk_i_field_id WHERE f.s_name = 'Make' AND m.s_value = 'Ford'") === 1);
check('a date value is a timestamp', $count("SELECT COUNT(*) FROM {$p}t_item_meta m JOIN {$p}t_meta_fields f ON f.pk_i_id = m.fk_i_field_id WHERE f.s_name = 'Available from' AND m.s_value > UNIX_TIMESTAMP()") === 1);

check('the Ford has its photo', $count("SELECT COUNT(*) FROM {$p}t_resource WHERE s_owner_type = 'item'") === 1);
check('the pack file is still there', is_file($pack . 'car-hatchback.webp'));

harness_section('second run');
$fields = $count("SELECT COUNT(*) FROM {$p}t_meta_fields");
$again  = install_seed_sample('classifieds');
check('reports nothing made', $again['listings'] === 0 && $again['failed'] === 0);
check('no listing was added', $count("SELECT COUNT(*) FROM {$p}t_item") === 26);
check('no field was added', $count("SELECT COUNT(*) FROM {$p}t_meta_fields") === $fields);
check('no group was added', $count("SELECT COUNT(*) FROM {$p}t_meta_group") === 7);

harness_section('a run cut short resumes');
scratchdb_truncate_all($admin);
seed_locale($admin);
seed_currency($admin);
scratchdb_forget_cache();
osc_reset_preferences();
install_seed_categories('classifieds');
$sample = new \mindstellar\install\SampleData();
check('26 listings come in 6 batches', $sample->batches('classifieds') === 6);
$first = $sample->installBatch('classifieds', 0);
check('a batch adds 5 listings', $first['listings'] === 5 && $count("SELECT COUNT(*) FROM {$p}t_item") === 5);
check('the batch ids are recorded at once', count(osc_kv_get('sample', 'items', array())) === 5);
check('the fields came with the first batch', $count("SELECT COUNT(*) FROM {$p}t_meta_fields") === $fields);
check('the same batch again adds nothing', $sample->installBatch('classifieds', 0)['listings'] === 0);
$rest = $sample->install('classifieds');
check('the rest are added once', $rest['listings'] === 21 && $count("SELECT COUNT(*) FROM {$p}t_item") === 26);
check('the fields are not added twice', $count("SELECT COUNT(*) FROM {$p}t_meta_fields") === $fields);
check('all 26 ids are recorded', count(osc_kv_get('sample', 'items', array())) === 26);

harness_section('chosen country');
scratchdb_truncate_all($admin);
seed_locale($admin);
seed_currency($admin);
scratchdb_forget_cache();
osc_reset_preferences();
install_seed_categories('classifieds');
$admin->query("INSERT INTO {$p}t_country (pk_c_code, s_name, s_slug) VALUES ('IN', 'India', 'india')");
$admin->query("INSERT INTO {$p}t_region (pk_i_id, fk_c_country_code, s_name, s_slug) VALUES (5, 'IN', 'Goa', 'goa')");
$admin->query("INSERT INTO {$p}t_city (pk_i_id, fk_i_region_id, fk_c_country_code, s_name, s_slug) VALUES (7, 5, 'IN', 'Panaji', 'panaji')");
// Names that sort first but are not places anyone lists from.
$admin->query("INSERT INTO {$p}t_city (pk_i_id, fk_i_region_id, fk_c_country_code, s_name, s_slug) VALUES (8, 5, 'IN', 'Aa Junction', 'aa-junction'), (9, 5, 'IN', 'A and F Trailer Park', 'a-and-f-trailer-park')");
$located = (new \mindstellar\install\SampleData())->installBatch('classifieds', 0, null, 'IN');
check('the batch is made', $located['listings'] === 5);
check('every example has the chosen country', $count("SELECT COUNT(*) FROM {$p}t_item_location WHERE fk_c_country_code = 'IN'") === 5);
check('and the imported region and city', $count("SELECT COUNT(*) FROM {$p}t_item_location WHERE fk_i_region_id = 5 AND fk_i_city_id = 7") === 5);
$bare = (new \mindstellar\install\SampleData())->installBatch('classifieds', 1, null, 'ZZ');
check('an unknown country adds no location', $bare['listings'] === 5 && $count("SELECT COUNT(*) FROM {$p}t_item_location WHERE fk_c_country_code IS NULL OR fk_c_country_code = ''") === 5);

harness_section('shop sample');
scratchdb_truncate_all($admin);
seed_locale($admin);
seed_currency($admin);
scratchdb_forget_cache();
osc_reset_preferences();
install_seed_categories('shop');
$result = install_seed_sample('shop');
check('no errors: ' . implode('; ', $result['errors']), $result['errors'] === array());
check('16 products made', $result['listings'] === 16);
check('every product is for sale', $count("SELECT COUNT(DISTINCT fk_i_item_id) FROM {$p}t_item_variant") === 16);
check('every product has a currency', $count("SELECT COUNT(*) FROM {$p}t_item WHERE fk_c_currency_code IS NULL OR fk_c_currency_code = ''") === 0);
check('the t-shirt has 6 variants', $count("SELECT COUNT(*) FROM {$p}t_item_variant v JOIN {$p}t_item_description d ON d.fk_i_item_id = v.fk_i_item_id WHERE d.s_title = 'Cotton t-shirt' AND v.s_options IS NOT NULL") === 6);
check('one product is low on stock', $count("SELECT COUNT(*) FROM {$p}t_item_variant WHERE i_stock <= 3 AND s_options IS NULL") >= 1);

foreach (glob(UPLOADS_PATH . '0/*') ?: array() as $file) {
    unlink($file);
}
@rmdir(UPLOADS_PATH . '0');
unlink($pack . 'car-hatchback.webp');
unlink($pack . 'bike-trek.webp');
rmdir($pack);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
