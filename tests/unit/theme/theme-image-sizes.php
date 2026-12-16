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
 * The photo sizes a theme suggests: child over parent per size, the read at theme switch, applying
 * them only on a site with no photos, and the bell note after a switch.
 *
 * DB-free.  Usage: php tests/unit/theme/theme-image-sizes.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

use mindstellar\admin\AdminNotice;
use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\image\ImageSizes;
use mindstellar\model\KeyValue;
use mindstellar\theme\ThemeFunctions;
use mindstellar\theme\ThemeSupports;

/** A site with $count listing photos. */
function photos(int $count): void
{
    test_instance(ItemResource::class, new class ($count) extends ItemResource {
        public function __construct(private int $count)
        {
        }

        public function countResources($itemId = null)
        {
            return (string) $this->count;
        }
    });
}

/** The site's sizes, as the Media screen shows them. */
function site_sizes(string $thumbnail, string $preview, string $normal): void
{
    osc_set_preference('dimThumbnail', $thumbnail);
    osc_set_preference('dimPreview', $preview);
    osc_set_preference('dimNormal', $normal);
}

/** Core's own rows are not in play here. */
final class NoFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$supports = ThemeSupports::getInstance();
$dir      = rtrim(osc_themes_path(), '/');

harness_section('child over parent, per size');
$supports->reset();
$supports->add('image-sizes', ['preview' => '960x720']);
$supports->beginInherited();
$supports->add('image-sizes', ['thumbnail' => '480x360', 'preview' => '800x600', 'normal' => '1600x1200']);
$supports->endInherited();
pin('the child keeps its preview, the parent fills the rest', ['thumbnail' => '480x360', 'preview' => '960x720', 'normal' => '1600x1200'], ImageSizes::suggested());
pin('get() still answers with the child\'s whole value', ['preview' => '960x720'], $supports->get('image-sizes'));
pin('inherited() holds the parent\'s value', '800x600', $supports->inherited('image-sizes')['preview'] ?? null);

$supports->reset();
$supports->inheritFrom('base');
$supports->beginInherited();
$supports->add('image-sizes', ['thumbnail' => '480x360', 'normal' => '1600x1200']);
$supports->endInherited();
Plugins::runAs('theme', 'kid', static fn () => $supports->add('image-sizes', ['normal' => '2000x1500']));
pin('a child declaring on init after the parent still merges per size', ['thumbnail' => '480x360', 'normal' => '2000x1500'], ImageSizes::suggested());
$supports->remove('image-sizes');
pin('remove() drops the parent\'s value too', [], ImageSizes::suggested());

$supports->reset();
$supports->beginInherited();
$supports->add('image-sizes', ['thumbnail' => '1x1']);
$supports->add('image-sizes', ['thumbnail' => '2x2']);
$supports->endInherited();
pin('a parent declaring twice: the later value wins', ['thumbnail' => '2x2'], ImageSizes::suggested());
$supports->reset();
$supports->add('image-sizes', ['thumbnail' => '9x9']);
$supports->beginInherited();
$supports->add('image-sizes', ['thumbnail' => '1x1', 'normal' => '1x1']);
$supports->add('image-sizes', ['thumbnail' => '2x2', 'normal' => '2x2']);
$supports->endInherited();
pin('...and the child still beats both', ['thumbnail' => '9x9', 'normal' => '2x2'], ImageSizes::suggested());

$supports->reset();
$supports->add('image-sizes', ['thumbnail' => 'big', 'preview' => '0' . 'x10', 'normal' => '1600X1200 ', 'large' => '3000x2000', 'extra' => 5]);
pin('bad values and unknown names are dropped', ['normal' => '1600x1200'], ImageSizes::suggested());
$supports->add('image-sizes', '960x720');
pin('a declaration that is not an array suggests nothing', [], ImageSizes::suggested());
$supports->reset();

harness_section('reading functions.php without running it');
$write = static function (string $name, string $code) use ($dir): string {
    file_put_contents($dir . '/' . $name, "<?php\n" . $code . "\n");

    return $dir . '/' . $name;
};
pin('a short array', ['preview' => '960x720', 'normal' => '1600x1200'], ThemeFunctions::arraySupport($write('a.php', "osc_add_theme_support('image-sizes', ['preview' => '960x720', 'normal' => \"1600x1200\",]);"), 'image-sizes'));
pin('array() and a leading backslash', ['thumbnail' => '480x360'], ThemeFunctions::arraySupport($write('b.php', "\\osc_add_theme_support( 'image-sizes' , array( 'thumbnail' => '480x360' ) );"), 'image-sizes'));
pin('comments are not read, the last call wins', ['normal' => '1x1'], ThemeFunctions::arraySupport($write('c.php', "// osc_add_theme_support('image-sizes', ['normal' => '9x9']);\nosc_add_theme_support('image-sizes', ['normal' => '2x2']);\nosc_add_theme_support('image-sizes', ['normal' => '1x1']);"), 'image-sizes'));
pin('a value worked out at run time is not guessed', null, ThemeFunctions::arraySupport($write('d.php', "osc_add_theme_support('image-sizes', ['normal' => \$size]);"), 'image-sizes'));
pin('a call left open is not read', null, ThemeFunctions::arraySupport($write('e.php', "osc_add_theme_support('image-sizes', ['normal' => '1x1'] + \$more);"), 'image-sizes'));
pin('another feature is not read', null, ThemeFunctions::arraySupport($write('f.php', "osc_add_theme_support('menus', ['main' => 'Main']);"), 'image-sizes'));
pin('a missing file reads as nothing', null, ThemeFunctions::arraySupport($dir . '/gone.php', 'image-sizes'));

harness_section('the read at theme switch equals the live read');
foreach (['kid' => "Parent Theme: base\n", 'base' => ''] as $slug => $head) {
    @mkdir($dir . '/' . $slug, 0700, true);
    file_put_contents($dir . '/' . $slug . '/index.php', "<?php\n/*\nTheme Name: " . $slug . "\n" . $head . "*/\n");
}
file_put_contents($dir . '/kid/functions.php', "<?php\nosc_add_theme_support('image-sizes', ['preview' => '960x720']);\n");
file_put_contents($dir . '/base/functions.php', "<?php\nosc_add_theme_support('image-sizes', ['thumbnail' => '480x360', 'preview' => '800x600', 'normal' => '1600x1200']);\n");
$supports->reset();
osc_set_preference('theme', 'kid');
WebThemes::init();
$live = ImageSizes::suggested();
pin('the live read merges child over parent', ['thumbnail' => '480x360', 'preview' => '960x720', 'normal' => '1600x1200'], $live);
pin('the static read gives the same', $live, ImageSizes::readFrom([$dir . '/kid/functions.php', $dir . '/base/functions.php']));

harness_section('a theme switch');
photos(0);
site_sizes('240x200', '480x340', '640x480');
osc_set_preference(ImageSizes::NOTE, '');
ImageSizes::activated('kid');
pin('a site with no photos takes the sizes at once', ['thumbnail' => '480x360', 'preview' => '960x720', 'normal' => '1600x1200'], ImageSizes::current());
pin('...with no note', '', (string) osc_get_preference(ImageSizes::NOTE));

photos(12);
site_sizes('240x200', '480x340', '640x480');
ImageSizes::activated('kid');
pin('a site with photos keeps its sizes', ['thumbnail' => '240x200', 'preview' => '480x340', 'normal' => '640x480'], ImageSizes::current());
pin('...and gets the note', '1', (string) osc_get_preference(ImageSizes::NOTE));
@mkdir($dir . '/plain', 0700, true);
file_put_contents($dir . '/plain/index.php', "<?php\n/*\nTheme Name: plain\n*/\n");
file_put_contents($dir . '/plain/functions.php', "<?php\n");
ImageSizes::activated('plain');
$supports->reset();
pin('a theme that suggests nothing shows no note', false, ImageSizes::noteShown());
@mkdir($dir . '/dyn', 0700, true);
file_put_contents($dir . '/dyn/index.php', "<?php\n/*\nTheme Name: dyn\n*/\n");
file_put_contents($dir . '/dyn/functions.php', "<?php\n\$size = '960x720';\nosc_add_theme_support('image-sizes', ['preview' => \$size]);\n");
osc_set_preference(ImageSizes::NOTE, '');
ImageSizes::activated('dyn');
$supports->add('image-sizes', ['preview' => '960x720']);
pin('a theme whose sizes are worked out at run time still gets the note', true, ImageSizes::noteShown());
$supports->reset();
$supports->add('image-sizes', $live);
ImageSizes::activated('kid');
site_sizes('480x360', '800x600', '1600x1200');
ImageSizes::activated('base');
pin('a switch to sizes the site already has clears it', '', (string) osc_get_preference(ImageSizes::NOTE));

harness_section('apply');
site_sizes('240x200', '480x340', '640x480');
osc_set_preference(ImageSizes::NOTE, '1');
pin('apply writes the suggestion', true, ImageSizes::apply());
pin('...all three sizes', ['thumbnail' => '480x360', 'preview' => '960x720', 'normal' => '1600x1200'], ImageSizes::current());
pin('...and clears the note', '', (string) osc_get_preference(ImageSizes::NOTE));
pin('a second apply changes nothing', false, ImageSizes::apply());
pin('bad sizes are not written', [false, '480x360'], [ImageSizes::apply(['thumbnail' => '0' . 'x0']), ImageSizes::current()['thumbnail']]);

harness_section('the bell note');
KeyValue::$rows = [];
$clock   = static fn (): int => 1_800_000_000;
$notices = static function () use ($clock): AdminNotices {
    $service = new AdminNotices(new AdminNoticeStore(new KeyValue(), $clock), new NoFeed(), $clock, true);
    ImageSizes::register($service);

    return $service;
};
$shown = static fn (): array => array_map(static fn (AdminNotice $n): string => $n->id, $notices()->view(1, false)->active);
site_sizes('240x200', '480x340', '640x480');
osc_set_preference(ImageSizes::NOTE, '1');
pin('shown after a switch while the sizes differ', [ImageSizes::CHECK_ID], $shown());
$row = $notices()->view(1, false)->active[0];
check('it links to Settings > Media', str_contains($row->link, 'page=settings&action=media'), $row->link);
pin('a moderator does not see it', 0, $notices()->view(1, true)->count());
site_sizes('480x360', '960x720', '1600x1200');
pin('hidden once the sizes match', [], $shown());
site_sizes('240x200', '480x340', '640x480');
osc_set_preference(ImageSizes::NOTE, '');
pin('hidden without the note', [], $shown());

harness_section('hooks');
check('theme_activate runs ImageSizes::activated', in_array([ImageSizes::class, 'activated'], Plugins::callbacks('theme_activate'), true));
check('init_admin registers the note', in_array([ImageSizes::class, 'register'], Plugins::callbacks('init_admin'), true));

exit(harness_result());
