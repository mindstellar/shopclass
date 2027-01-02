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
 * osc_show_flash_message() enqueues core's dismiss script when it prints a dismiss button,
 * and only then. The markup of the button is unchanged.
 *
 * DB-free. Usage:  php tests/unit/core/flash-dismiss.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$show = static function (array $messages): string {
    Scripts::getInstance()->queue = array();
    (new ReflectionProperty(Session::class, 'messages'))->setValue(Session::getInstance(), array('pubMessages' => $messages));
    ob_start();
    osc_show_flash_message();

    return (string) ob_get_clean();
};

harness_section('a message with a dismiss button');

$html = $show(array(array('msg' => 'Saved', 'type' => 'ok')));
pin('enqueues the dismiss script', array('osc-flash-dismiss'), array_values(Scripts::getInstance()->queue));
check('the button markup is unchanged', str_contains($html, '<a class="btn ico btn-mini ico-close" data-oc-close-label="Dismiss">x</a>'));

harness_section('core registers the script');

Scripts::init();
pin('osc-flash-dismiss is registered after Scripts::init()', 'http://localhost/oc-includes/assets/osclass/flash-dismiss.js?v=' . filemtime(ABS_PATH . 'oc-includes/assets/osclass/flash-dismiss.js'), Scripts::getInstance()->registered['osc-flash-dismiss']['url'] ?? null);
check('the script file ships with core', is_file(ABS_PATH . 'oc-includes/assets/osclass/flash-dismiss.js'));

harness_section('no dismiss button');

$html = $show(array(array('msg' => 'Waiting for payment', 'type' => 'info', 'dismissible' => false)));
check('a message that stays has no button', str_contains($html, 'Waiting for payment') && !str_contains($html, 'ico-close'));
pin('and enqueues nothing', array(), Scripts::getInstance()->queue);

$show(array('Plain string message'));
pin('a plain string message enqueues nothing', array(), Scripts::getInstance()->queue);
$show(array());
pin('no messages enqueue nothing', array(), Scripts::getInstance()->queue);

exit(harness_result());

/* file end: ./tests/unit/core/flash-dismiss.php */
