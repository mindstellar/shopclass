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
 * Writes the listing form setting of a DB-free test, so the real rules run. Price and photos
 * are on. Load boot.php first.
 *
 * Usage:  listing_form_setting(array('contact_name' => 'required'), array('title' => array('help' => 'Short')));
 */

/**
 * @param array<string,string>               $modes field => mode (required, optional, off)
 * @param array<string,array<string,string>> $words field => word => text, in en_US
 */
function listing_form_setting(array $modes = array(), array $words = array()): void
{
    $fields = array();
    foreach ($modes as $name => $mode) {
        $fields[$name]['mode'] = $mode;
    }
    foreach ($words as $name => $text) {
        $fields[$name]['locale']['en_US'] = $text;
    }
    osc_set_preference('enableField#f_price@items', '1');
    osc_set_preference('enableField#images@items', '1');
    osc_set_preference('form_listing', (string) json_encode(array('v' => 1, 'fields' => $fields)));
}

/* file end: ./tests/lib/listing-form-stubs.php */
