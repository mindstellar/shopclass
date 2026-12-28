#!/usr/bin/env bash
#
# This file is part of Shopclass (Mindstellar).
# Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
#
# Distributed under the GNU General Public License v3.0 or later. See LICENSE.
#
# SPDX-License-Identifier: GPL-3.0-or-later
#
## Starts a built production image with a database and checks that it installs itself,
## answers, and has every PHP extension it needs.
##
## Usage:  bash tests/image-smoke.sh <image>
## Env:    SMOKE_WAIT  seconds the container may take to become healthy, default 180

set -euo pipefail

IMAGE=${1:?usage: tests/image-smoke.sh <image>}
WAIT=${SMOKE_WAIT:-180}
NAME="shopclass-image-smoke-$$"

cleanup() {
    docker rm -fv "$NAME-app" "$NAME-db" > /dev/null 2>&1 || true
    docker network rm "$NAME" > /dev/null 2>&1 || true
}
trap cleanup EXIT

die() {
    echo "FAIL  $1" >&2
    docker logs --tail 40 "$NAME-app" 2>&1 | grep -v 'No such container' >&2 || true
    exit 1
}

# 1. The parts of PHP the app uses, before anything needs a database.
docker run --rm -i --entrypoint php "$IMAGE" <<'PHP' || die "PHP extensions"
<?php
$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
    echo $ok ? 'ok    ' : 'FAIL  ', $what, "\n";
    $failed += $ok ? 0 : 1;
};
echo 'PHP ', PHP_VERSION, "\n";
$needed = ['apcu', 'bcmath', 'curl', 'exif', 'fileinfo', 'gd', 'gettext', 'igbinary', 'imagick', 'intl',
    'mbstring', 'memcached', 'mysqli', 'redis', 'Zend OPcache', 'zip'];
foreach ($needed as $name) {
    $check("extension $name", extension_loaded($name));
}
if (extension_loaded('redis')) {
    $check('redis can use igbinary', defined('Redis::SERIALIZER_IGBINARY'));
}
if (extension_loaded('intl')) {
    $check('intl knows other languages', (new NumberFormatter('de', NumberFormatter::DECIMAL))->format(1234.5) === '1.234,5');
}
$check('gd draws text from a font file', function_exists('imagettftext') && gd_info()['FreeType Support']);
foreach (['jpeg', 'png', 'webp', 'gif'] as $type) {
    if (extension_loaded('gd')) {
        ob_start();
        $made = ('image' . $type)(imagecreatetruecolor(8, 8));
        $check("gd writes and reads $type", $made && imagecreatefromstring((string) ob_get_clean()) !== false);
    }
    if (extension_loaded('imagick')) {
        try {
            $image = new Imagick();
            $image->newImage(8, 8, 'red', $type);
            $copy = new Imagick();
            $check("imagick writes and reads $type", $copy->readImageBlob($image->getImageBlob()));
        } catch (ImagickException $e) {
            $check("imagick writes and reads $type: " . $e->getMessage(), false);
        }
    }
}
foreach (extension_loaded('imagick') ? ['svg', 'pdf', 'tiff', 'bmp'] : [] as $type) {
    try {
        $image = new Imagick();
        $image->newImage(8, 8, 'red', $type);
        $image->getImageBlob();
        $check("imagick refuses $type", false);
    } catch (ImagickException) {
        $check("imagick refuses $type", true);
    }
}
exit($failed ? 1 : 0);
PHP

# 2. The container installs itself on an empty database and answers.
docker network create "$NAME" > /dev/null
docker run -d --name "$NAME-db" --network "$NAME" --network-alias db \
    -e MARIADB_DATABASE=shopclass -e MARIADB_USER=shopclass -e MARIADB_PASSWORD=shopclass -e MARIADB_ROOT_PASSWORD=root \
    mariadb:11 > /dev/null
docker run -d --name "$NAME-app" --network "$NAME" --health-interval 3s \
    -e DB_HOST=db -e DB_NAME=shopclass -e DB_USER=shopclass -e DB_PASSWORD=shopclass \
    -e WEB_PATH=http://localhost/ -e OSC_ADMIN_USER=admin -e OSC_ADMIN_EMAIL=admin@example.com \
    -e OSC_ADMIN_PASSWORD=smoke-pass-1 "$IMAGE" > /dev/null

health=starting
for ((i = 0; i < WAIT; i += 2)); do
    read -r running health < <(docker inspect -f '{{.State.Running}} {{.State.Health.Status}}' "$NAME-app")
    [ "$running" = true ] || die "the container stopped"
    [ "$health" != healthy ] || break
    sleep 2
done
[ "$health" = healthy ] || die "not healthy after ${WAIT}s ($health)"
echo "ok    the container is healthy"

# The health check also passes on a redirect to the installer, so ask for the pages themselves.
for path in / /oc-admin/; do
    code=$(docker exec "$NAME-app" curl -sL -o /dev/null -w '%{http_code}' "http://localhost$path")
    [ "$code" = 200 ] || die "$path answered $code"
    echo "ok    $path answers 200"
done
again=$(docker exec "$NAME-app" php /application/oc-cli.php install --unattended || true)
grep -qi 'already installed' <<< "$again" || die "the site is not installed"
echo "ok    the site is installed"
