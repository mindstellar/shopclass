<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Which ajax-uploaded photos a post may attach.
 *
 * The names arrive in `ajax_photos[]` and become paths under `uploads/temp/`. They were taken
 * at face value: any name that pointed at a readable file was attached, and after the post
 * finished `uploadItemResources()` unlinks every temp file it was handed. So a name reaching
 * outside the folder, or naming a file somebody else staged, meant attaching and then deleting
 * a file the poster never uploaded.
 *
 * Two things now have to hold: the name is a bare filename, and it was staged under this
 * form's own upload token.
 *
 * The staging table is a scratch database.  Usage: php tests/unit/media/ajax-photo-attach.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$_COOKIE['oc_upload'] = md5('this-form');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

use mindstellar\auth\Actor;
use mindstellar\listing\ListingInput;
use mindstellar\listing\UploadTmpStore;

scratchdb_session('osc_ajax_photo_attach');
$tmpDir = osc_content_path();
@mkdir($tmpDir . 'uploads/temp/', 0777, true);
osc_set_preference('numImages@items', '4');

/**
 * The names a post would attach, from the real request reader.
 *
 * @param array $ajaxPhotos
 *
 * @return array the names that would be attached
 */
function attach(array $ajaxPhotos): array
{
    $build = new ReflectionMethod(ListingInput::class, 'build');
    $item  = $build->invoke(null, array('ajax_photos' => $ajaxPhotos), Actor::guest('192.0.2.1'), true, array());

    return $item['photos']['name'] ?? array();
}

/** Put a file in uploads/temp/ and say who staged it. */
$stage = static function (string $name, ?string $token) use ($tmpDir): void {
    file_put_contents($tmpDir . 'uploads/temp/' . $name, 'x');
    if ($token !== null) {
        UploadTmpStore::stage(md5($token), md5($name), $name, time());
    }
};

$stage('mine.jpg', 'this-form');
$stage('cover.jpg', 'this-form');
$stage('second.jpg', 'this-form');
$stage('someone-elses.jpg', 'another-form');
$stage('never-staged.jpg', null);

// A file outside the folder, of the kind a traversal would reach.
file_put_contents($tmpDir . 'outside.jpg', 'x');

harness_section('What may be attached');

pin('a photo staged under this form is attached', array('mine.jpg'), attach(array('mine.jpg')));
pin('and several are', array('mine.jpg', 'mine.jpg'), attach(array('mine.jpg', 'mine.jpg')));

harness_section('What may not');

// The one that mattered: the file exists and is readable, and was somebody else's upload.
pin('a photo staged under another form is refused', array(), attach(array('someone-elses.jpg')));
pin('a file nobody staged is refused', array(), attach(array('never-staged.jpg')));
pin('a name reaching out of the folder is refused', array(), attach(array('../outside.jpg')));
pin('...including a deeper one', array(), attach(array('../../../../etc/passwd')));
pin('an absolute path is refused', array(), attach(array('/etc/passwd')));
pin('a backslash path is refused', array(), attach(array('..\\outside.jpg')));
pin('an empty name is refused', array(), attach(array('')));
pin('a name that is not there is refused', array(), attach(array('absent.jpg')));
pin('the current directory is not a photo', array(), attach(array('.')));
pin('nor the parent', array(), attach(array('..')));
pin('a null byte in the name is refused', array(), attach(array("mine.jpg\0.php")));
pin('an array where a name should be is refused', array(), attach(array(array('mine.jpg'))));

harness_section('The list cannot be unbounded');

// prepareData() runs before the CSRF check, so the length of this array is chosen by
// an anonymous POST. It costs one lookup per name, so it stops at the site's photo cap.
pin(
    'no more names are considered than the site allows photos',
    array('mine.jpg', 'mine.jpg', 'mine.jpg', 'mine.jpg'),
    attach(array_fill(0, 500, 'mine.jpg'))
);

// Zero is the setting's word for unlimited, and it used to clamp to one -- so a site that
// had turned the cap off attached the first photo and dropped the rest without saying so.
osc_set_preference('numImages@items', '0');
check('a zero cap attaches more than one', count(attach(array_fill(0, 12, 'mine.jpg'))) === 12);
check('and is still bounded', count(attach(array_fill(0, 500, 'mine.jpg'))) === 100);
osc_set_preference('numImages@items', '4');

harness_section('The order chooses the cover');

// Nothing stores a photo order, so the cover is whichever photo is attached first. The
// grid says which that is by the order it posts ajax_photos[], and the guard must hand
// that order on untouched -- a filter that sorted or de-duplicated would silently move
// the cover to a photo the administrator did not choose.
pin(
    'the order posted is the order attached',
    array('cover.jpg', 'second.jpg', 'mine.jpg'),
    attach(array('cover.jpg', 'second.jpg', 'mine.jpg'))
);
pin(
    'moving a photo to the front moves the cover with it',
    array('second.jpg', 'cover.jpg'),
    attach(array('second.jpg', 'cover.jpg'))
);
pin(
    'a refused name does not become the cover, and does not shift the one that is',
    array('cover.jpg', 'second.jpg'),
    attach(array('someone-elses.jpg', 'cover.jpg', 'second.jpg'))
);

harness_section('One bad name does not take the good ones with it');

pin(
    'the staged photo is still attached beside a refused one',
    array('mine.jpg'),
    attach(array('../outside.jpg', 'mine.jpg', 'someone-elses.jpg'))
);

array_map('unlink', glob($tmpDir . 'uploads/temp/*'));
@unlink($tmpDir . 'outside.jpg');

exit(harness_result());
