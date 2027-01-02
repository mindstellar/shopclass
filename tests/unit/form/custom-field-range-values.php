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
 * Pins the from/to pair a range custom field (a number on the search form, a date interval)
 * shows after a search.
 *
 * The search form blanked the pair and then refilled it for date intervals only, so a number
 * range came back to an empty pair of boxes while every other field kept what was typed. The
 * blank pair also defeated the generic "take it from the request" fallback below it: an array
 * of two empty strings is still a non-empty array.
 *
 * Usage: php tests/unit/form/custom-field-range-values.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

require_once ABS_PATH . 'oc-includes/osclass/classes/form/FieldForm.php';

$range = static function ($meta, $fieldId = 52): array {
    Params::setParam('meta', $meta);

    return FieldForm::rangeFromRequest($fieldId);
};

harness_section('what was searched for comes back');

pin(
    'both ends',
    array('from' => '2015', 'to' => '2020'),
    $range(array(52 => array('from' => '2015', 'to' => '2020')))
);
pin(
    'one end only',
    array('from' => '3', 'to' => ''),
    $range(array(52 => array('from' => '3')))
);
pin(
    'decimals survive; an int cast would have rounded them',
    array('from' => '2.5', 'to' => '7.25'),
    $range(array(52 => array('from' => '2.5', 'to' => '7.25')))
);
pin(
    'spaces around a number are trimmed',
    array('from' => '10', 'to' => '20'),
    $range(array(52 => array('from' => ' 10 ', 'to' => "20\t")))
);
pin(
    'a negative bound is kept',
    array('from' => '-40', 'to' => '-5'),
    $range(array(52 => array('from' => '-40', 'to' => '-5')))
);

harness_section('nothing searched for leaves the boxes empty');

pin('no meta at all', array('from' => '', 'to' => ''), $range(null));
pin('meta without this field', array('from' => '', 'to' => ''), $range(array(99 => array('from' => '1'))));
pin('empty strings stay empty, never 0', array('from' => '', 'to' => ''), $range(array(52 => array('from' => '', 'to' => ''))));

harness_section('a crafted request cannot reshape the pair');

pin('an array where a bound belongs', array('from' => '', 'to' => '5'), $range(array(52 => array('from' => array('x'), 'to' => '5'))));
pin('a scalar where the pair belongs', array('from' => '', 'to' => ''), $range(array(52 => 'oops')));
pin('meta itself is a scalar', array('from' => '', 'to' => ''), $range('oops'));
pin('extra keys are dropped', array('from' => '1', 'to' => '2'), $range(array(52 => array('from' => '1', 'to' => '2', 'evil' => 'x'))));

harness_section('the render path resolves both range types through it');

Params::setParam('meta', array(52 => array('from' => '2.5', 'to' => '7.25'), 53 => array('from' => '2020-01-01', 'to' => '2020-02-01')));
$field = static fn (int $id, string $type): array => array('pk_i_id' => $id, 'e_type' => $type, 's_name' => 'Year', 's_slug' => 'year' . $id, 's_options' => '', 'b_required' => 0, 's_meta' => '');
$values = static fn (string $html, int $id): array => array(
    preg_match('/name="meta\[' . $id . '\]\[from\]"[^>]*value="([^"]*)"/', $html, $from) === 1 ? $from[1] : null,
    preg_match('/name="meta\[' . $id . '\]\[to\]"[^>]*value="([^"]*)"/', $html, $to) === 1 ? $to[1] : null,
);
pin('a number on the search form shows the pair that was searched, decimals kept', array('2.5', '7.25'), $values(html_of(static fn () => FieldForm::meta($field(52, 'NUMBER'), true)), 52));
pin('a date interval on the search form does too', array('2020-01-01', '2020-02-01'), $values(html_of(static fn () => FieldForm::meta($field(53, 'DATEINTERVAL'), true)), 53));
Params::setParam('meta', array(52 => array('from' => array('x'), 'to' => ' 5 ')));
pin('...read through the same pair check, so a crafted bound shows empty', array('', '5'), $values(html_of(static fn () => FieldForm::meta($field(52, 'NUMBER'), true)), 52));
check('a number on the listing form is one box, not a pair', !str_contains(html_of(static fn () => FieldForm::meta($field(52, 'NUMBER') + array('s_value' => '3'))), 'meta[52][from]'));

exit(harness_result());
