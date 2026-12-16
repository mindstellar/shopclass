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
 * A fresh install starts with 4:3 photo sizes. Switching on a theme during the install takes its
 * sizes and queues the example photos for a rebuild; a live site or unchanged sizes queue nothing.
 *
 * Usage:  php tests/models/install/install-photo-sizes.php       (standalone, own scratch database)
 *         php tests/run-models.php install-photo-sizes   (as part of the suite)
 */

use mindstellar\image\ImageSizes;
use mindstellar\listing\PhotoRebuild;
use mindstellar\market\PluginDependencies;

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_install_photo_sizes');

$p     = DB_TABLE_PREFIX;
$count = static fn (string $sql): int => (int) $admin->query($sql)->fetch_row()[0];
$jobs  = static fn (): int => $count("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'storage.regenerate'");

harness_section('what a new site starts with');
$seed = scratchdb_install_sql();
scratchdb_truncate_all($admin);
$admin->multi_query($seed);
do {
    $admin->store_result();
} while ($admin->more_results() && $admin->next_result());
scratchdb_forget_cache();
osc_reset_preferences();
pin(
    'the three sizes are 4:3',
    array('thumbnail' => '480x360', 'preview' => '960x720', 'normal' => '1600x1200'),
    ImageSizes::current()
);

harness_section('switching on a theme with other sizes');
foreach (array('tall' => '480x600\', \'preview\' => \'960x1200\', \'normal\' => \'1440x1800', 'same' => '480x600\', \'preview\' => \'960x1200\', \'normal\' => \'1440x1800') as $slug => $sizes) {
    @mkdir(osc_themes_path() . $slug, 0700, true);
    file_put_contents(osc_themes_path() . $slug . '/index.php', "<?php\n/*\nTheme Name: " . $slug . "\n*/\n");
    file_put_contents(osc_themes_path() . $slug . '/functions.php', "<?php\nosc_add_theme_support('image-sizes', ['thumbnail' => '" . $sizes . "']);\n");
}
for ($i = 0; $i < 3; $i++) {
    $admin->query("INSERT INTO {$p}t_resource (s_owner_type, i_owner_id, s_extension, s_path, i_width, i_height, dt_created) VALUES ('item', " . ($i + 1) . ", 'webp', 'oc-content/uploads/', 1600, 1200, NOW())");
}
$switch = static fn (string $slug): string => (new PluginDependencies(array(), array(), array()))->activateTheme($slug, array(), true);

pin('a live site switches the theme', 'live', $switch('tall'));
pin('...and keeps its sizes', '480x360', ImageSizes::current()['thumbnail']);
pin('...so nothing is rebuilt', 0, $jobs());

define('OSC_INSTALLING', true);
$switch('tall');
pin('an install takes the theme\'s sizes', array('thumbnail' => '480x600', 'preview' => '960x1200', 'normal' => '1440x1800'), ImageSizes::current());
pin('...and queues every example photo to be rebuilt', 3, $jobs());
pin('...whose sizes are forgotten until then', 3, $count("SELECT COUNT(*) FROM {$p}t_resource WHERE i_width IS NULL"));
$admin->query("DELETE FROM {$p}t_job_queue WHERE s_type = 'storage.regenerate'");
$switch('same');
pin('a theme with the sizes the site has queues nothing', 0, $jobs());
$admin->query("DELETE FROM {$p}t_resource");

harness_section('photos made before the theme changed the sizes');
for ($i = 0; $i < 3; $i++) {
    $admin->query("INSERT INTO {$p}t_resource (s_owner_type, i_owner_id, s_extension, s_path, dt_created) VALUES ('item', " . ($i + 1) . ", 'webp', 'oc-content/uploads/', NOW())");
}
$before = PhotoRebuild::settings();
pin('sizes unchanged queues nothing', 0, PhotoRebuild::afterSizeChange($before));
pin('and no job exists', 0, $jobs());
osc_set_preference('dimPreview', '960x1300');
pin('sizes changed queues every photo', 3, PhotoRebuild::afterSizeChange($before));
pin('as one job each', 3, $jobs());
pin('a second change queues no photo twice', 3, array(osc_set_preference('dimPreview', '960x1000'), PhotoRebuild::afterSizeChange($before), $jobs())[2]);

exit(harness_result());
