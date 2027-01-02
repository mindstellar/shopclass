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
 * On the search form a custom field's heading names its control: the control (or the radio
 * group) points at the heading with aria-labelledby.
 *
 * Usage: php tests/unit/form/custom-field-search-labels.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('UTC');

$field = static function (int $id, string $slug, string $type): array {
    return array(
        'pk_i_id'      => $id,
        's_slug'       => $slug,
        's_name'       => ucfirst($slug),
        'e_type'       => $type,
        's_value'      => '',
        's_options'    => 'red,green',
        'fk_i_item_id' => 0,
        'b_required'   => 0,
    );
};

$render = static function (array $f): string {
    ob_start();
    FieldForm::meta($f, true);

    return (string) ob_get_clean();
};

foreach (array('TEXT', 'DROPDOWN', 'TEXTAREA', 'RADIO') as $i => $type) {
    $html = $render($field(70 + $i, strtolower($type), $type));
    $ok   = preg_match('/aria-labelledby="([^"]+)"/', $html, $m) === 1
        && preg_match('/<h6[^>]*\bid="' . preg_quote($m[1], '/') . '"/', $html) === 1;
    check($type . ' search control is labelled by its heading', $ok, $html);
}

$search = $render($field(80, 'colour', 'DROPDOWN'));
check('a search dropdown starts at Any, like the other filters', str_contains($search, '<option value="">Any</option>'), $search);
ob_start();
FieldForm::meta($field(81, 'colour', 'DROPDOWN'));
$post = (string) ob_get_clean();
check('the post form still asks to Select', str_contains($post, '<option value="">Select</option>'), $post);

exit(harness_result());
