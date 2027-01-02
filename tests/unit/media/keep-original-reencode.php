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
 * "Keep the photo at its full size" re-encodes the upload instead of copying it, so bytes
 * appended after the image are dropped. Both upload paths, the listing photo and the form's
 * staged upload, are run with such a file.
 *
 * DB-free.  Usage: php tests/unit/media/keep-original-reencode.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

if (PHP_SAPI === 'cli-server') {
    // One listing-form upload, served so the script can send the photo as the request body.
    require_once __DIR__ . '/../../lib/boot.php';
    require_once __DIR__ . '/../../lib/fake-key-value.php';
    require_once __DIR__ . '/../../lib/image-engine.php';
    test_image_engine(false);
    test_sign_in_user(array());
    osc_set_preference('maxSizeKb', '2048');
    osc_set_preference('allowedExt', 'jpg,png');
    $_GET = array('page' => 'ajax', 'action' => 'ajax_upload', 'qqfile' => 'photo.jpg', 'qquuid' => 'u1');
    Params::init();
    ob_start();
    (new CWebAjax())->doModel();
    $answer = (array) json_decode((string) ob_get_clean(), true);
    $temp   = osc_content_path() . 'uploads/temp/';
    $staged = $temp . ($answer['uploadName'] ?? 'none');
    echo json_encode(array(
        'staged' => is_file($staged) ? base64_encode((string) file_get_contents($staged)) : null,
        'files'  => array_values(array_diff(scandir($temp) ?: array(), array('.', '..'))),
    ));

    return;
}

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/wait-port.php';
require_once __DIR__ . '/../../lib/image-engine.php';

// GD, so the assertions hold on a box without Imagick as well as one with it.
test_image_engine(false);

$dir = sys_get_temp_dir() . '/koreenc-' . getmypid();
@mkdir($dir, 0777, true);

// A real 40x30 JPEG, then a marker appended after its end. That is the shape of a
// polyglot: still a valid image to every decoder, carrying arbitrary trailing bytes.
$im = imagecreatetruecolor(40, 30);
imagefilledrectangle($im, 0, 0, 39, 29, imagecolorallocate($im, 10, 120, 200));
$clean = $dir . '/clean.jpg';
imagejpeg($im, $clean, 90);
imagedestroy($im);

$marker = '<?php /*SHOPCLASS_TRAILING_MARKER*/ ?>';
$poly   = $dir . '/poly.jpg';
file_put_contents($poly, file_get_contents($clean) . $marker);

harness_section('The fixture is a real polyglot');

check('the appended bytes are in the source file', strpos(file_get_contents($poly), $marker) !== false);
check('and it still decodes as an image', is_array(@getimagesize($poly)), 'getimagesize refused it');

harness_section('A copy keeps the trailing bytes (the old behaviour)');

$copied = $dir . '/copied.jpg';
copy($poly, $copied);
check('copy() carries the marker through', strpos(file_get_contents($copied), $marker) !== false);

harness_section('Re-encoding drops them');

$out = $dir . '/original.jpg';
\mindstellar\storage\ResourceUploader::saveOriginal($poly, $out, 'jpg');

$written = file_get_contents($out);
check('the re-encoded file exists and is not empty', $written !== false && $written !== '');
pin('no trailing bytes survive', false, strpos($written, $marker) !== false);
check('it is still a valid image', is_array(@getimagesize($out)), 'getimagesize refused the output');

$size = @getimagesize($out);
pin('the full size is kept, not resized', array(40, 30), array($size[0] ?? 0, $size[1] ?? 0));

harness_section('The listing photo keeps a re-encoded original');
foreach (array('keep_original_image' => '1', 'maxSizeKb' => '2048', 'allowedExt' => 'jpg,png', 'dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200') as $name => $value) {
    osc_set_preference($name, $value);
}
$upload = $dir . '/upload.jpg';
copy($poly, $upload);
$photos = new \mindstellar\listing\PhotoService();
$photos->prepare(array('error' => array(UPLOAD_ERR_OK), 'tmp_name' => array($upload), 'size' => array(filesize($upload)), 'name' => array('upload.jpg'), 'type' => array('image/jpeg')));
$kept = (new ReflectionProperty($photos, 'prepared'))->getValue($photos)[$upload]['files']['_original'] ?? '';
check('PhotoService keeps an original of the full size', $kept !== '' && (@getimagesize($kept)[0] ?? 0) === 40, $kept);
pin('...with no trailing bytes', false, $kept !== '' && str_contains((string) file_get_contents($kept), $marker));
$photos->discardPrepared();

$broken = $dir . '/broken.jpg';
file_put_contents($broken, 'not a photo');
\mindstellar\storage\ResourceUploader::saveOriginal($broken, $dir . '/broken-original.jpg', 'jpg');
pin('a file that does not open leaves no original behind', false, is_file($dir . '/broken-original.jpg'));
pin('and saveOriginal() says so', array(true, false), array(
    \mindstellar\storage\ResourceUploader::saveOriginal($poly, $out, 'jpg'),
    \mindstellar\storage\ResourceUploader::saveOriginal($broken, $dir . '/broken-original.jpg', 'jpg'),
));

harness_section('The listing form\'s upload is staged re-encoded');
$port   = test_free_port();
$server = proc_open(
    array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__),
    array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
$staged = null;
$body   = (string) file_get_contents($poly);
for ($try = 0; $try < 50 && $staged === null; $try++) {
    $answer = @file_get_contents('http://127.0.0.1:' . $port . '/', false, stream_context_create(array('http' => array(
        'method' => 'POST', 'header' => "Host: localhost\r\nContent-Type: application/octet-stream", 'content' => $body, 'ignore_errors' => true,
    ))));
    $staged = $answer === false ? null : json_decode($answer, true);
    $staged === null && usleep(100000);
}
proc_terminate($server);
proc_close($server);
$bytes = base64_decode((string) ($staged['staged'] ?? ''), true);
check('the staged copy is a whole image', is_string($bytes) && $bytes !== '' && is_array(@getimagesizefromstring($bytes)), json_encode($staged));
pin('...with no trailing bytes', false, is_string($bytes) && str_contains($bytes, $marker));
pin('...and it is the only file left of the upload', 1, count(array_filter($staged['files'] ?? array(), static fn (string $f): bool => str_starts_with($f, 'auto_') || str_starts_with($f, 'qqfile_'))));

array_map('unlink', glob($dir . '/*'));
@rmdir($dir);

exit(harness_result());
