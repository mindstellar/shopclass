<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** A controller that records the view instead of printing a page. */
final class BuiltinFormRecorder extends CAdminAjax
{
    public string $file = '';

    public function __construct()
    {
    }

    public function _exportVariableToView($key, $value)
    {
        View::getInstance()->_exportVariableToView($key, $value);
    }

    public function doView($file)
    {
        $this->file = $file;
    }
}

/* file end: ./tests/lib/form-recorder.php */
