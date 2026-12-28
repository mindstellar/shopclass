#!/bin/sh
# Builds the PHP extensions Shopclass uses into an official php:*-fpm-alpine image.
# Both Dockerfiles run it; the compiler and the sources are gone again when it ends.
set -eu

# Extensions that are not in the PHP source: name, version, sha256. The order matters:
# igbinary compiles against apcu, and memcached and redis against igbinary. To raise one,
# take the version from https://pecl.php.net/package/<name> and the sum from
#   curl -fsSL https://pecl.php.net/get/<name>-<version>.tgz | sha256sum
PECL='
apcu      5.2.0     3ee4330c8405c30f2befa8af0824d634cd8a08abf0393f999a56d2e44069281b
igbinary  3.2.17RC1 91da821443db125282a6aea039f24588dd28ff5d71e8187f6ecc41165bceafbc
imagick   3.8.1     3a3587c0a524c17d0dad9673a160b90cd776e836838474e173b549ed864352ee
memcached 3.4.0     c163434eb0da97c8f45c7ad41d979d381f8b81c49402b1b90b063987fb37972e
redis     6.4.0     d57629a0f312a0b5e6ff7c8b68c57774c743904682ee0e7ac13a2f050cd1a97a
'

# ImageMagick gets the JPEG and WebP coders only (PNG and GIF are built in). icu-data-full
# holds every language for intl; Alpine installs English alone.
apk add --no-cache icu-data-full imagemagick imagemagick-jpeg imagemagick-webp
# shellcheck disable=SC2086
apk add --no-cache --virtual .ext-build $PHPIZE_DEPS curl cyrus-sasl-dev freetype-dev gettext-dev icu-dev \
    imagemagick-dev libjpeg-turbo-dev libmemcached-dev libpng-dev libwebp-dev libzip-dev lz4-dev \
    oniguruma-dev zlib-dev zstd-dev

# From the PHP source, only what this PHP version does not already have built in.
have=$(php -m | sed 's/^Zend OPcache$/opcache/')
missing=
for ext in bcmath exif gd gettext intl mbstring mysqli opcache zip; do
    printf '%s\n' "$have" | grep -qx "$ext" || missing="$missing $ext"
done
docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp
# shellcheck disable=SC2086
docker-php-ext-install -j"$(nproc)" $missing

src=$(mktemp -d)
printf '%s' "$PECL" | while read -r ext version sum; do
    [ -n "$ext" ] || continue
    options=
    case "$ext" in
        memcached) options='--enable-memcached-igbinary --enable-memcached-json' ;;
        redis) options='--enable-redis-igbinary --enable-redis-lzf --enable-redis-lz4 --with-liblz4 --enable-redis-zstd' ;;
    esac
    cd "$src"
    curl -fsSL --retry 3 -o "$ext.tgz" "https://pecl.php.net/get/$ext-$version.tgz"
    echo "$sum  $ext.tgz" | sha256sum -c -
    tar xzf "$ext.tgz"
    cd "$ext-$version"
    phpize
    # shellcheck disable=SC2086
    ./configure $options
    make -j"$(nproc)"
    strip --strip-all modules/*.so
    make install
    docker-php-ext-enable "$ext"
done
rm -rf "$src"

# Keep the libraries the extensions load, then drop everything needed only to compile.
libs=$(scanelf --needed --nobanner --format '%n#p' --recursive "$(php-config --extension-dir)" \
    | tr ',' '\n' | sort -u | sed 's/^/so:/')
# shellcheck disable=SC2086
apk add --no-cache $libs
apk del --no-network .ext-build
