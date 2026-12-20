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
 * The critical band and the bell panel's critical group, drawn with a fake view,
 * and the bell using a theme's own panel.
 *
 * Usage: php tests/unit/admin/admin-notice-band.php
 */

declare(strict_types=1);

use mindstellar\admin\AdminNotice;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeView;

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

test_sign_in_admin(1);

function band_notice(string $id, string $type, string $level, array $over = array()): AdminNotice
{
    return AdminNotice::fromArray($over + array('id' => $id, 'type' => $type, 'level' => $level, 'text' => 'Text ' . $id . '.', 'link' => '?page=tools', 'linkLabel' => 'Open ' . $id, 'since' => 100));
}

function band_render(string $part, AdminNoticeView $view): string
{
    $service = new AdminNotices();
    (new ReflectionProperty($service, 'views'))->setValue($service, array('1:0' => $view));
    test_instance(AdminNotices::class, $service);

    return mindstellar\admin\NoticeParts::render($part);
}

harness_section('the band');
$view = new AdminNoticeView(array(
    band_notice('crit', 'error', 'critical', array('title' => 'Disk <full>')),
    band_notice('act', 'error', 'action'),
    band_notice('up', 'warning', 'headsup'),
));
$band = band_render('notices-band.php', $view);
check('shows the critical notice', str_contains($band, 'data-osc-notice="crit"'));
check('shows no other level', !str_contains($band, '"act"') && !str_contains($band, '"up"'));
check('the title is escaped', str_contains($band, 'Disk &lt;full&gt;') && !str_contains($band, '<full>'));
check('the text follows the title', str_contains($band, 'Text crit.'));
check('the link is kept', str_contains($band, 'Open crit'));
check('no Hide button', !str_contains($band, 'data-osc-notice-hide'));
check('no html comments', !str_contains($band, '<!--'));
$band = band_render('notices-band.php', new AdminNoticeView(array(band_notice('act', 'error', 'action'))));
pin('no critical notice, no markup', '', trim($band));

harness_section('the panel');
$panel = band_render('notices-panel.php', $view);
check('Critical comes before Needs action', strpos($panel, 'Critical') < strpos($panel, 'Needs action') && strpos($panel, 'Needs action') < strpos($panel, 'Heads-up'));
check('critical row class', str_contains($panel, 'osc-notice-row is-critical'));
pin('Hide only on the two hideable rows', 2, substr_count($panel, 'data-osc-notice-hide='));
check('the critical row has no Hide', !str_contains($panel, 'data-osc-notice-hide="crit"'));
check('Needs action counts action only', (bool) preg_match('~Needs action<span class="osc-notice-n">1</span>~', $panel));

harness_section('theme override');
$dir = AdminThemes::getInstance()->getCurrentThemePath();
$panelFile = $dir . 'parts/notices-panel.php';
$target    = is_link($panelFile) ? readlink($panelFile) : null;
$original  = (string) file_get_contents($panelFile);
if ($target !== null) {
    unlink($panelFile);
}
file_put_contents($panelFile, '<?php echo "THEME-PANEL";');
pin('the panel part comes from the theme', 'THEME-PANEL', band_render('notices-panel.php', $view));
$html = html_of(static fn () => osc_current_admin_theme_path('parts/notices-bell.php'));
check('the bell draws the theme panel on first load', str_contains($html, 'THEME-PANEL'));
unlink($panelFile);
$target !== null ? symlink($target, $panelFile) : file_put_contents($panelFile, $original);

exit(harness_result());
