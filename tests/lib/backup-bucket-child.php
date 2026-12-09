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
 * Router for PHP's built-in server: a signed-in admin posts the download of a backup that sits in a
 * bucket (a fake one), so a test can read the real redirect and its headers. No database.
 */

define('OC_ADMIN', true);
require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/fake-s3.php';

use mindstellar\backup\BackupBucket;
use mindstellar\storage\S3Storage;

$name   = date('Y-m-d-His', time() - 3600) . '-database-abcdefghijklmnop.zip';
$s3     = new FakeS3Client();
$bucket = new S3Storage(array('endpoint' => 'https://s3.example', 'bucket' => 'shop-backups', 'access_key' => 'k', 'secret_key' => 's', 'client' => $s3));
BackupBucket::useBase('https://shop.example/');
BackupBucket::use($bucket);
$s3->objects[BackupBucket::key($name)] = 'zip';
// The admin toolbar counts comments, which needs a database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST']      = (string) preg_replace('~^https?://([^/]+).*$~', '$1', WEB_PATH);
$_GET     = ['page' => 'tools', 'action' => 'backup_download'];
$_POST    = ['name' => $name, 'from' => 'bucket'] + test_csrf_fields();
$_REQUEST = $_POST + $_GET;
Params::init();
(new CAdminTools())->doModel();
echo '[returned]';
