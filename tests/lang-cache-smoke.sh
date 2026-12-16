#!/usr/bin/env bash
#
# This file is part of Shopclass (Mindstellar).
# Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
#
# Distributed under the GNU General Public License v3.0 or later. See LICENSE.
#
# SPDX-License-Identifier: GPL-3.0-or-later
#
## Checks that the language in the URL works with the nginx page cache on the prod image.
## Needs a running throwaway stack with OSC_MICROCACHE on, for example
## `docker compose -f docker-compose.prod.yml up -d --build`. It adds es_ES and en_AU, one
## listing with a text in each, and one user, then runs twice: friendly URLs on (`/`, `/es/`,
## `/en-au/`) and off (`/`, `/?lang=es`, `/?lang=en-au`). Each run checks that
##   1. every language answers in its own language, even with an old oc_userLocale cookie that
##      says another one
##   2. a second request is an X-Cache HIT, also with that old cookie
##   3. editing the listing and purging the URLs core lists refreshes every language version
##   4. a signed-in request, a session cookie and the bypass flag skip the cache
##   5. en_US and en_AU stay apart
## Use a throwaway stack: it changes settings. It is run by hand, not in CI.
##
## Usage:  bash tests/lang-cache-smoke.sh [base url]      (default http://localhost:8080)
## Env:    COMPOSE  the compose command, default "docker compose -f docker-compose.prod.yml"
##         APP      the app service name, default "app"

set -u

BASE=${1:-http://localhost:8080}
BASE=${BASE%/}
COMPOSE=${COMPOSE:-docker compose -f docker-compose.prod.yml}
APP=${APP:-app}
PASS=smoke-pass-1
RUN=$(date +%s)
TMP=$(mktemp -d)
pass=0
fail=0
trap 'rm -rf "$TMP"' EXIT

check() {
    if [ "$1" = 0 ]; then
        pass=$((pass + 1))
        echo "ok    $2"
    else
        fail=$((fail + 1))
        echo "FAIL  $2"
    fi
}

# php_run ARG...: runs PHP read from stdin inside the app container, after the core is loaded.
php_run() {
    {
        echo '<?php'
        echo "define('CLI', true); require '/application/oc-load.php';"
        cat
    } | $COMPOSE exec -T "$APP" sh -c "php /dev/stdin $*"
}

# fetch URL [curl args]: prints "<X-Cache> <marker>" for the page, where the marker is the
# first "Cachebike XX" in the body, or "-" when there is none.
fetch() {
    local url=$1
    shift
    curl -s -D "$TMP/h" -o "$TMP/b" "$@" "$BASE$url"
    local cache marker
    cache=$(tr -d '\r' < "$TMP/h" | awk 'tolower($1) == "x-cache:" { print $2 }')
    marker=$(grep -o 'Cachebike [A-Z][A-Z]' "$TMP/b" | head -1)
    echo "${cache:--} ${marker:--}"
}

wait_ready() {
    local i
    for i in $(seq 1 90); do
        [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/")" = 200 ] && return 0
        sleep 1
    done
    return 1
}

wait_ready || { echo "FAIL  $BASE does not answer"; exit 1; }
echo "Seeding languages, a listing and a user on $BASE"
SEED=$(php_run "$RUN" << 'PHP' | tail -1
use mindstellar\database\Db;
use mindstellar\language\LanguageService;
$run = $argv[1];
$locales = OSCLocale::newInstance();
$en = $locales->findByCode('en_US')[0];
foreach (['es_ES' => 'Espanol', 'en_AU' => 'English (AU)'] as $code => $name) {
    if ($locales->findByCode($code) === []) {
        Db::table(DB_TABLE_PREFIX . 't_locale')->insert(array_merge($en, [
            'pk_c_code' => $code, 's_name' => $name, 's_short_name' => $name, 'b_enabled' => 1, 'b_enabled_bo' => 1,
        ]));
    }
}
LanguageService::make()->syncPrefixes();
$user = Db::table(DB_TABLE_PREFIX . 't_user')->insert([
    'dt_reg_date' => date('Y-m-d H:i:s'), 's_name' => 'Cache', 's_username' => "cache$run",
    's_password' => osc_hash_password('smoke-pass-1'), 's_email' => "cache$run@example.test",
    'b_enabled' => 1, 'b_active' => 1,
]);
$item = Item::newInstance()->insertGetId([
    'fk_i_user_id' => $user, 'fk_i_category_id' => 1, 'dt_pub_date' => date('Y-m-d H:i:s'),
    'dt_mod_date' => date('Y-m-d H:i:s'), 'dt_expiration' => date('Y-m-d H:i:s', time() + 86400 * 30),
    'fk_c_currency_code' => 'USD', 's_contact_name' => 'Cache', 's_contact_email' => "cache$run@example.test",
    's_ip' => '127.0.0.1', 'b_enabled' => 1, 'b_active' => 1, 'b_spam' => 0, 's_secret' => "cache$run",
]);
foreach (['en_US' => 'EN', 'es_ES' => 'ES', 'en_AU' => 'AU'] as $code => $tag) {
    Item::newInstance()->insertLocale($item, $code, "Cachebike $tag one", "A bike for the language cache test, $tag.");
}
osc_set_preference('enabled_messaging', '0');
echo $item . "\n";
PHP
)
ITEM=${SEED##* }
if ! [[ "$ITEM" =~ ^[0-9]+$ ]]; then
    echo "FAIL  could not seed (got: $SEED)"
    exit 1
fi
echo "listing $ITEM"

# set_friendly 1|0: switches friendly URLs and clears the object cache and the nginx cache.
set_friendly() {
    php_run "$1" << 'PHP' > /dev/null
osc_set_preference('rewriteEnabled', $argv[1] === '1' ? '1' : '0');
osc_purge_page_cache('smoke');
PHP
    $COMPOSE exec -T "$APP" php /application/oc-cli.php cache:flush > /dev/null 2>&1
    sleep 1
    curl -s -o /dev/null -X PURGE -H 'Host: localhost' "$BASE/" 2> /dev/null
}

# item_urls: every path and query core lists for a listing, in each language, default first.
item_urls() {
    php_run "$ITEM" << 'PHP'
$item = Item::newInstance()->findByPrimaryKey((int) $argv[1]);
foreach (['en_US' => 'EN', 'es_ES' => 'ES', 'en_AU' => 'AU'] as $code => $tag) {
    $item['locale'][$code] = ['s_title' => "Cachebike $tag one"];
}
foreach (mindstellar\cache\PurgeUrls::item($item) as $url) {
    $parts = parse_url($url);
    echo ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '') . "\n";
}
PHP
}

# purge_path PATH: removes one cached page, the way the nginx-cache plugin does.
purge_path() {
    $COMPOSE exec -T "$APP" curl -s -o /dev/null -H 'Host: localhost' "http://127.0.0.1/purge$1"
}

login_jar() { # login_jar JAR
    local page name tok
    page=$(curl -s -c "$1" -b "$1" "$BASE/index.php?page=login")
    name=$(grep -o "name='CSRFName' value='[^']*'" <<< "$page" | sed "s/.*value='//;s/'//")
    tok=$(grep -o "name='CSRFToken' value='[^']*'" <<< "$page" | sed "s/.*value='//;s/'//")
    curl -s -o /dev/null -c "$1" -b "$1" --data-urlencode "CSRFName=$name" --data-urlencode "CSRFToken=$tok" \
        -d "page=login&action=login_post&email=cache$RUN@example.test&password=$PASS" "$BASE/index.php"
}

run_mode() { # run_mode NAME FRIENDLY ES_SUFFIX AU_SUFFIX (path prefix or query for each language)
    local name=$1 friendly=$2 es=$3 au=$4 got
    echo
    echo "== $name =="
    set_friendly "$friendly"
    mapfile -t ALL < <(item_urls)
    mapfile -t URLS < <(printf '%s\n' "${ALL[@]}" | grep -i "cachebike\|page=item&id=$ITEM\b")
    local u_en="" u_es="" u_au="" u
    for u in "${URLS[@]}"; do
        case $u in
            *en-au* | *cachebike-au*) u_au=$u ;;
            */es/* | *lang=es* | *cachebike-es*) u_es=$u ;;
            *) u_en=$u ;;
        esac
    done
    echo "item urls: $u_en | $u_es | $u_au"
    [ -n "$u_en" ] && [ -n "$u_es" ] && [ -n "$u_au" ]
    check $? "core lists three listing URLs (one per language)"
    [ -n "$u_en" ] && [ -n "$u_es" ] && [ -n "$u_au" ] || { echo "stopping this run: no listing URLs"; return; }

    # The warm-up call comes first; each language must be served in its own language.
    local -A want=([en]="Cachebike EN" [es]="Cachebike ES" [au]="Cachebike AU")
    local -A path=([en]="$u_en" [es]="$u_es" [au]="$u_au")
    local k
    for k in en es au; do
        got=$(fetch "${path[$k]}")
        [ "${got#* }" = "${want[$k]}" ]
        check $? "$k item page is in its own language (${got#* })"
    done

    # Old cookies must change nothing, in either direction, and must not defeat the cache.
    got=$(fetch "${path[en]}" -H 'Cookie: oc_userLocale=es_ES')
    [ "${got#* }" = "${want[en]}" ] && [ "${got%% *}" = HIT ]
    check $? "default URL with an old es_ES cookie: English and X-Cache HIT (got $got)"
    got=$(fetch "${path[es]}" -H 'Cookie: oc_userLocale=en_US')
    [ "${got#* }" = "${want[es]}" ] && [ "${got%% *}" = HIT ]
    check $? "Spanish URL with an old en_US cookie: Spanish and X-Cache HIT (got $got)"
    got=$(fetch "${path[au]}" -H 'Cookie: oc_userLocale=en_US')
    [ "${got#* }" = "${want[au]}" ] && [ "${got%% *}" = HIT ]
    check $? "en_AU URL with an old en_US cookie: its own text and HIT (got $got)"
    got=$(fetch "${path[en]}")
    [ "${got#* }" = "${want[en]}" ] && [ "${got%% *}" = HIT ]
    check $? "en_US and en_AU stay apart: the default URL is still English (got $got)"

    # The home page in each language is cached under its own key.
    local home_es="/?lang=$es" home_au="/?lang=$au"
    [ "$friendly" = 1 ] && { home_es="/$es/"; home_au="/$au/"; }
    for k in / "$home_es" "$home_au"; do
        fetch "$k" > /dev/null
        got=$(fetch "$k" -H 'Cookie: oc_userLocale=es_ES')
        [ "${got%% *}" = HIT ]
        check $? "home $k is a HIT with an old cookie (got $got)"
    done

    # Edit the listing, then purge the URLs core lists: every language must show the new text.
    php_run "$ITEM" "$name" << 'PHP' > /dev/null
foreach (['en_US' => 'EN', 'es_ES' => 'ES', 'en_AU' => 'AU'] as $code => $tag) {
    Item::newInstance()->updateLocaleForce((int) $argv[1], $code, "Cachebike $tag one", "Edited text, $tag.");
}
PHP
    for k in en es au; do
        got=$(fetch "${path[$k]}")
        [ "${got%% *}" = HIT ]
        check $? "$k page is still the cached copy before the purge (got $got)"
    done
    for k in "${ALL[@]}"; do
        purge_path "$k"
    done
    for k in en es au; do
        got=$(fetch "${path[$k]}")
        grep -q "Edited text, ${k^^}" "$TMP/b"
        check $? "$k page shows the edit after the purge (got $got)"
    done

    # Requests that carry identity or a session must skip the cache.
    local jar="$TMP/$name.jar"
    : > "$jar"
    login_jar "$jar"
    got=$(fetch "${path[es]}" -b "$jar")
    [ "${got%% *}" = BYPASS ]
    check $? "a signed-in request to the Spanish URL skips the cache (got $got)"
    got=$(fetch "${path[es]}" -H 'Cookie: PHPSESSID=abc')
    [ "${got%% *}" = BYPASS ]
    check $? "a session cookie skips the cache (got $got)"
    got=$(fetch "${path[es]}" -H 'Cookie: oc_cache_bypass=1')
    [ "${got%% *}" = BYPASS ]
    check $? "the bypass flag skips the cache (got $got)"
}

run_mode "friendly URLs on" 1 es en-au
run_mode "friendly URLs off" 0 es en-au
set_friendly 0

echo
echo "$pass passed, $fail failed"
[ "$fail" = 0 ]
