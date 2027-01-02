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
 * Pins the theme language helpers: osc_home_url() gives the front page and
 * osc_language_field() prints nothing while URLs carry no language.
 *
 * DB-free.  Usage:  php tests/unit/language/language-url-helpers.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

test_locales(array('en_US', 'es_ES'));

harness_section('osc_home_url()');
pin('the front page', osc_base_url(), osc_home_url());
pin('the front page for a named language', osc_base_url(), osc_home_url('es_ES'));

harness_section('osc_language_field()');
pin('no field', '', osc_language_field());

exit(harness_result());
