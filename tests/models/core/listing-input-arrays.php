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
 * A listing form that sends a scalar field as an array (key[]=x) is read without a TypeError:
 * the field becomes empty, the per-locale title and description stay arrays, and the photos
 * staged by ajax are still read from their list.
 *
 * Usage:  php tests/models/core/listing-input-arrays.php
 *         php tests/run-models.php listing-input-arrays
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\auth\Actor;
use mindstellar\listing\ListingInput;

scratchdb_session('osc_models_listing_input_arrays');

$staged = 'listing-input-arrays-' . getmypid() . '.jpg';
file_put_contents(osc_content_path() . 'uploads/temp/' . $staged, 'x');
ItemTmpUpload::getInstance()->add(osc_upload_token(), 'uuid-' . getmypid(), $staged);

$_POST = array(
    'contactName' => array('x'),
    'city'        => array('Paris'),
    'price'       => array('10'),
    'secret'      => array('s'),
    'title'       => array('en_US' => 'A bike'),
    'ajax_photos' => array($staged, '../x.jpg'),
);
$_GET     = array();
$_REQUEST = $_POST;
Params::init();

harness_section('ListingInput reads scalar fields as scalars');
$data  = array();
$error = '';
try {
    $data = ListingInput::read(false, false, Actor::guest());
} catch (TypeError $e) {
    $error = $e->getMessage();
}
pin('reading the form throws no TypeError', '', $error);
pin('a scalar field sent as an array is empty', array('', '', ''), array($data['contactName'], $data['secret'], (string) $data['city']));
pin('...and the price is no price', null, $data['price']);
pin('the per-locale title stays an array', array('en_US' => 'A bike'), $data['title']);
pin('the staged ajax photos are read from their list', array($staged), $data['photos']['name'] ?? null);

@unlink(osc_content_path() . 'uploads/temp/' . $staged);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
