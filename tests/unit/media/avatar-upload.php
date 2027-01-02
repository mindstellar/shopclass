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
 * Pins the shared avatar upload handler used by the profile page and the admin
 * user editor.
 *
 * remove_avatar deletes even with the feature off; the feature switch gates
 * uploads; an oversize file flashes in the caller's scope and stores nothing; a
 * valid file replaces the old avatar. Both controllers must delegate here.
 *
 * Real uploader and image check on a scratch database. Usage:  php tests/unit/media/avatar-upload.php
 */

namespace mindstellar\storage {
    // CLI has no real uploads; the handler calls this unqualified, so the namespaced function wins.
    function is_uploaded_file($file): bool
    {
        return $file !== '';
    }
}

namespace {

    require_once __DIR__ . '/../../lib/boot.php';
    require_once __DIR__ . '/../../lib/harness.php';
    require_once __DIR__ . '/../../lib/scratchdb.php';

    use mindstellar\model\Resource;
    use mindstellar\storage\AvatarUpload;

    $GLOBALS['okCount']    = 0;
    $GLOBALS['failCount']  = 0;
    $GLOBALS['failLabels'] = array();

    $db = scratchdb_session('osc_avatar_upload');
    osc_set_preference('maxSizeKb', '100');
    osc_set_preference('dimNormal', '640x480');

    $dir = sys_get_temp_dir() . '/avatar-test-' . getmypid() . '/';
    mkdir($dir);
    $jpg = $dir . 'ok.jpg';
    imagejpeg(imagecreatetruecolor(300, 200), $jpg, 90);
    $notImage = $dir . 'not-an-image.jpg';
    file_put_contents($notImage, 'x');

    /** The avatar rows of a user, as [id, 'normal and thumbnail file sizes']. */
    $avatars = static function (int $user = 7) use ($db): array {
        $rows = array();
        foreach ($db->query('SELECT * FROM ' . DB_TABLE_PREFIX . "t_resource WHERE s_owner_type = 'user' AND i_owner_id = $user ORDER BY pk_i_id")->fetch_all(MYSQLI_ASSOC) as $row) {
            $file = osc_base_path() . $row['s_path'] . $row['pk_i_id'];
            $size = static fn (string $f): string => is_file($f) ? implode('x', array_slice(getimagesize($f), 0, 2)) : 'missing';
            $rows[] = array((int) $row['pk_i_id'], $size($file . '.jpg') . ' ' . $size($file . '_thumbnail.jpg'));
        }

        return $rows;
    };
    /** The flash messages of a scope, as [scope, text]. */
    $flashes = static function (string ...$scopes): array {
        $out = array();
        foreach ($scopes as $scope) {
            foreach (Session::getInstance()->_getMessage($scope) ?: array() as $message) {
                $out[] = array($scope, $message['msg']);
            }
        }

        return $out;
    };

    /**
     * One scenario: the request, the feature switch, and no flash messages left over.
     */
    function avatar_scenario(array $post, array $files, bool $enabled): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET    = array();
        $_POST   = $post;
        $_FILES  = $files;
        Params::init();
        osc_set_preference('enabled_user_avatars', $enabled ? '1' : '');
        osc_set_preference('avatar_dimensions', '');
        foreach (array('pubMessages', 'admin') as $scope) {
            Session::getInstance()->_dropMessage($scope);
        }
    }

    function avatar_file(string $tmp, int $size): array
    {
        return array('avatar' => array(
            'name'     => 'me.jpg',
            'tmp_name' => $tmp,
            'size'     => $size,
            'error'    => UPLOAD_ERR_OK,
        ));
    }

    /** A real avatar for user 7 to start from; the upload consumes its file, so it gets a copy. */
    $start = static function () use ($jpg, $dir): void {
        copy($jpg, $dir . 'start.jpg');
        avatar_scenario(array(), array(), true);
        AvatarUpload::store(7, $dir . 'start.jpg');
    };

    harness_section('remove_avatar');
    $start();
    $first = $avatars();
    pin('the avatar is there before', 1, count($first));
    avatar_scenario(array('remove_avatar' => '1'), array(), false);
    AvatarUpload::handle(7, 'admin');
    pin('deletes with the feature off', array(), $avatars());

    $start();
    copy($jpg, $dir . 'again.jpg');
    avatar_scenario(array('remove_avatar' => '1'), avatar_file($dir . 'again.jpg', 10), true);
    AvatarUpload::handle(7);
    pin('removal skips the upload', array(), $avatars());

    $start();
    $before = $avatars();
    avatar_scenario(array('remove_avatar' => '1'), array(), true);
    AvatarUpload::handle(0);
    pin('no user id does nothing', $before, $avatars());
    avatar_scenario(array('remove_avatar' => '1'), array(), true);
    AvatarUpload::handle(7);

    harness_section('feature switch');
    copy($jpg, $dir . 'off.jpg');
    avatar_scenario(array(), avatar_file($dir . 'off.jpg', 10), false);
    AvatarUpload::handle(7);
    pin('disabled feature stores nothing', array(), $avatars());
    pin('disabled feature flashes nothing', array(), $flashes('pubMessages', 'admin'));

    harness_section('rejected files');
    $tooBig = 100 * 1024 + 1;
    avatar_scenario(array(), avatar_file($jpg, $tooBig), true);
    AvatarUpload::handle(7, 'admin');
    pin('oversize stores nothing', array(), $avatars());
    pin(
        'oversize flashes in the admin scope',
        array(array('admin', 'The avatar you tried to upload exceeds the maximum size')),
        $flashes('pubMessages', 'admin')
    );

    avatar_scenario(array(), avatar_file($jpg, $tooBig), true);
    AvatarUpload::handle(7);
    pin(
        'oversize flashes in the public scope by default',
        array(array('pubMessages', 'The avatar you tried to upload exceeds the maximum size')),
        $flashes('pubMessages', 'admin')
    );

    avatar_scenario(array(), avatar_file($notImage, 10), true);
    AvatarUpload::handle(7, 'admin');
    pin('invalid image stores nothing', array(), $avatars());
    pin(
        'invalid image flashes in the passed scope',
        array(array('admin', 'The avatar you tried to upload is not a valid image')),
        $flashes('pubMessages', 'admin')
    );

    avatar_scenario(array(), array('avatar' => array('tmp_name' => $jpg, 'size' => 10, 'error' => UPLOAD_ERR_NO_FILE)), true);
    AvatarUpload::handle(7);
    pin('upload error stores nothing', array(), $avatars());

    harness_section('valid upload');
    copy($jpg, $dir . 'valid.jpg');
    avatar_scenario(array(), avatar_file($dir . 'valid.jpg', 10), true);
    AvatarUpload::handle(7, 'admin');
    pin(
        'replaces the old avatar and uploads with default variants',
        array('200x200 64x64'),
        array_column($avatars(), 1)
    );
    pin('valid upload flashes nothing', array(), $flashes('pubMessages', 'admin'));
    $old = $avatars()[0][0];
    copy($jpg, $dir . 'valid2.jpg');
    avatar_scenario(array(), avatar_file($dir . 'valid2.jpg', 10), true);
    AvatarUpload::handle(7, 'admin');
    pin('a second upload replaces the first', array(1, true), array(count($avatars()), $avatars()[0][0] > $old));

    harness_section('store() from a file on disk');
    $ok  = $dir . 'disk.jpg';
    copy($jpg, $ok);
    avatar_scenario(array(), array(), true);
    pin('stores and returns true', true, AvatarUpload::store(7, $ok));
    pin('replaces the old avatar, same sizes as an upload', array('200x200 64x64'), array_column($avatars(), 1));
    check('the file it was given is left alone', is_file($ok));
    check('and no copy is left in the temp folder', glob(osc_uploads_path() . 'temp/avatar_*') === array());

    $kept = $avatars();
    // User 700 keeps their pictures in a folder of their own, which is blocked here by a file.
    $row = (new Resource())->insertResource('user', 700, array('s_path' => 'oc-content/uploads/user/7/', 's_name' => 'old', 's_extension' => 'jpg', 's_content_type' => 'image/jpeg', 's_storage' => 'local', 'dt_created' => date('Y-m-d H:i:s')));
    $blocker = osc_uploads_path() . 'user/7';
    file_put_contents($blocker, 'x');
    avatar_scenario(array(), array(), true);
    pin('a failed store returns false', false, AvatarUpload::store(700, $ok));
    unlink($blocker);
    pin('a failed store keeps the old avatar', array((int) $row), array_column($avatars(700), 0));
    check('and leaves no copy in the temp folder', glob(osc_uploads_path() . 'temp/avatar_*') === array());

    avatar_scenario(array(), array(), false);
    pin('feature off returns false', false, AvatarUpload::store(7, $ok));
    pin('feature off keeps the avatar', $kept, $avatars());

    avatar_scenario(array(), array(), true);
    pin('not an image returns false', false, AvatarUpload::store(7, $notImage));
    pin('not an image keeps the old avatar', $kept, $avatars());
    pin('missing file returns false', false, AvatarUpload::store(7, $ok . '-gone'));
    pin('no user returns false', false, AvatarUpload::store(0, $ok));

    harness_section('controllers delegate');
    $web   = file_get_contents(__DIR__ . '/../../../oc-includes/osclass/classes/controller/CWebUser.php');
    $admin = file_get_contents(__DIR__ . '/../../../oc-includes/osclass/classes/controller/admin/CAdminUsers.php');
    check('CWebUser calls the shared handler', strpos($web, "AvatarUpload::handle((int)\$userId, 'pubMessages')") !== false);
    check('CAdminUsers calls the shared handler', strpos($admin, "AvatarUpload::handle((int)\$userId, 'admin')") !== false);
    check('CWebUser keeps no copy', strpos($web, 'is_uploaded_file') === false && strpos($web, 'deleteByOwner') === false);
    check('CAdminUsers keeps no copy', strpos($admin, 'is_uploaded_file') === false && strpos($admin, 'deleteByOwner') === false);

    array_map('unlink', glob($dir . '*'));
    rmdir($dir);

    exit(harness_result());
}
