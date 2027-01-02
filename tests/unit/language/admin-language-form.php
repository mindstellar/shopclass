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
 * The Edit language screen draws a form that can be saved: it lost its submit button once.
 *
 * DB-free.  Usage: php tests/unit/language/admin-language-form.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

View::getInstance()->_exportVariableToView('aLocale', array(
    'pk_c_code' => 'en_AU', 's_version' => '1.0', 's_name' => 'English (Australia)', 's_short_name' => 'English',
    's_description' => '', 's_direction' => 'ltr', 's_currency_format' => '', 'i_num_dec' => 2, 's_dec_point' => '.',
    's_thousands_sep' => ',', 's_date_format' => 'd/m/Y', 's_stop_words' => '', 'b_enabled' => 1, 'b_enabled_bo' => 1,
));
ob_start();
include ABS_PATH . 'oc-admin/themes/modern/languages/frm.php';
$html = (string) ob_get_clean();

$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
$xpath  = new DOMXPath($dom);
$submit = $xpath->query('//form[.//input[@name="action"][@value="edit_post"]]//button[@type="submit"] | //form[.//input[@name="action"][@value="edit_post"]]//input[@type="submit"]');
pin('the edit form has one submit button', 1, $submit === false ? 0 : $submit->length);
pin('...labelled Save changes', 'Save changes', $submit !== false && $submit->length ? trim($submit->item(0)->textContent ?: (string) $submit->item(0)->getAttribute('value')) : '');

exit(harness_result());
