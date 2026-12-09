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
 * Pins that request params sent as arrays (key[]=x) do not crash the reader with a TypeError.
 *
 * ListingInput runs in tests/models/core/listing-input-arrays.php. Params::getParamString() and
 * getParamInt(), which the login, language, route and CSRF readers use, never return an array.
 *
 * DB-free.  Usage: php tests/unit/core/request-array-params.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

harness_section('Readers that took a scalar no longer take getParam');

$base  = ABS_PATH . 'oc-includes/';
$sites = array(
    'classes/core/security/Csrf.php'          => array('CSRFName', 'CSRFToken'),
    'osclass/classes/controller/CWebLogin.php'                => array('email', 'password', 'new_password', 'new_password2'),
    'osclass/classes/controller/admin/CAdminLogin.php'        => array('user', 'password'),
    'osclass/classes/controller/CWebCustom.php'               => array('route', 'file'),
    'osclass/classes/controller/CWebAjax.php'                 => array('route', 'ajaxfile', 'country', 'region'),
    'osclass/classes/controller/CWebLanguage.php'             => array('locale'),
    'osclass/classes/controller/CWebPage.php'                 => array('lang'),
    'osclass/classes/controller/admin/CAdminPlugins.php'      => array('route'),
);
foreach ($sites as $file => $keys) {
    $code = file_get_contents($base . $file);
    foreach ($keys as $key) {
        pin($file . ' reads ' . $key . ' as a string', 0, preg_match("/Params::getParam\\('" . $key . "'/", $code));
    }
}

harness_section('Params readers');

foreach (array('CSRFName', 'password', 'route', 'lang') as $key) {
    Params::setParam($key, array('x'));
}
Params::setParam('id', array('7'));
pin('getParamString on an array is empty', array('', '', '', ''), array(
    Params::getParamString('CSRFName'),
    Params::getParamString('password', false, false),
    Params::getParamString('route'),
    Params::getParamString('lang'),
));
pin('getParamInt on an array is 0', 0, Params::getParamInt('id'));
Params::setParam('route', 'my_route');
pin('a scalar route is read as before', 'my_route', Params::getParamString('route'));

exit(harness_result());

/* file end: ./tests/unit/core/request-array-params.php */
