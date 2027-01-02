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
 * Switches the site's image engine inside a test. The container keeps the engine it built first,
 * so setting use_imagick alone would leave the test on the old engine. Load boot.php first.
 */

use mindstellar\container\Container;
use mindstellar\image\Engine;
use mindstellar\image\Processor;

/**
 * Use ImageMagick (when it is loaded) or GD for the next photo the site opens.
 */
function test_image_engine(bool $imagick): void
{
    osc_set_preference('use_imagick', $imagick ? '1' : '0');
    $container = Container::root();
    $container->set(Engine::class, static fn (): Engine => Processor::siteEngine());
    $container->set(Processor::class, static fn (Container $c): Processor => new Processor($c->get(Engine::class)));
}

/* file end: ./tests/lib/image-engine.php */
