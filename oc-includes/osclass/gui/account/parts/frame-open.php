<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

// Direct includes need the original frame. The shared layout supplies its own.
if (!defined('ABS_PATH') || ($oscAccountBodyOnly ?? false) === true) {
    return;
}
?>
<div class="oe-account">
    <div class="oe-account-main">
