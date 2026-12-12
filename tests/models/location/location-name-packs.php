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
 * Filling place names from a catalog names file: only empty names are filled, typed names are kept,
 * a place must match by id and by slug or position, and no region shows one name twice.
 *
 * Usage:  php tests/models/location/location-name-packs.php
 *         php tests/run-models.php location-name-packs
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\exception\RefusedException;
use mindstellar\location\LocationCatalog;
use mindstellar\location\LocationImporter;
use mindstellar\location\LocationImportJob;
use mindstellar\location\LocationNameImporter;
use mindstellar\location\LocationNameQuery;
use mindstellar\location\LocationNamesJob;
use mindstellar\location\LocationNamesRun;
use mindstellar\location\LocationNameStore;
use mindstellar\location\LocationService;

$admin = scratchdb_session('osc_models_location_name_packs');
$p     = DB_TABLE_PREFIX;
seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'el_GR', 'Greek');
seed_country($admin, 'GR', 'Greece');
seed_country($admin, 'CY', 'Cyprus');
$place = static function (string $table, array $row) use ($admin, $p): int {
    $admin->query("INSERT INTO {$p}{$table} (" . implode(',', array_keys($row)) . ') VALUES ('
        . implode(',', array_map(static fn ($v) => $v === null ? 'NULL' : "'" . $admin->real_escape_string((string) $v) . "'", $row)) . ')');

    return (int) $admin->insert_id;
};
$region = static fn (string $name, ?int $source, string $country = 'GR'): int => $place('t_region', array(
    'fk_c_country_code' => $country, 's_name' => $name, 's_slug' => strtolower($name), 'i_source_id' => $source, 'b_active' => 1));
$city = static fn (int $region, string $name, ?int $source, string $slug, ?float $lat = null, ?float $lng = null, string $country = 'GR', int $active = 1): int => $place('t_city', array(
    'fk_i_region_id' => $region, 'fk_c_country_code' => $country, 's_name' => $name, 's_slug' => $slug,
    'i_source_id' => $source, 'd_coord_lat' => $lat, 'd_coord_long' => $lng, 'b_active' => $active));

$attica  = $region('Attica', 100);
$crete   = $region('Crete', 101);
$athens  = $city($attica, 'Athens', 1, 'athens');
$piraeus = $city($attica, 'Pireas', 2, 'an-old-slug', 37.95, 23.64);
$wrong   = $city($attica, 'Elsewhere', 3, 'elsewhere', 10.0, 10.0);
$noPos   = $city($attica, 'Nowhere', 4, 'nowhere');
$own     = $city($attica, 'Κηφισιά', null, 'kifisia-mine');
$kifisia = $city($attica, 'Kifisia', 5, 'kifisia');
$typed   = $city($attica, 'Megara', 6, 'megara');
$agios   = $city($crete, 'Agios (A)', 7, 'agios-a');
$agios2  = $city($crete, 'Agios (B)', 8, 'agios-b');
$chania  = $city($crete, 'Chania', 9, 'chania');
$retired = $city($crete, 'Heraklion old', null, 'heraklion-old', null, null, 'GR', 0);
$admin->query("UPDATE {$p}t_city SET s_name = 'Ηράκλειο' WHERE pk_i_id = $retired");
$heraklion = $city($crete, 'Heraklion', 10, 'heraklion');
$nicosia   = $city($region('Nicosia', 100, 'CY'), 'Nicosia', 1, 'athens', null, null, 'CY');

harness_reset_container();
$store = new LocationNameStore();
$store->set('city', $typed, 'el_GR', 'My Megara');
$row  = static fn (string $type, int $id, string $slug, string $name, float $lat = 37.0, float $lng = 23.0): array => array(
    'type' => $type, 'id' => $id, 'slug' => $slug, 'latitude' => sprintf('%.6f', $lat), 'longitude' => sprintf('%.6f', $lng), 'name' => $name);
$admin->query("UPDATE {$p}t_city SET fk_c_country_code = NULL WHERE pk_i_id = $piraeus");
$rows = array(
    $row('country', 41, 'greece', 'Ελλάδα'),
    $row('region', 100, 'attica', 'Αττική'),
    $row('region', 101, 'crete', 'Κρήτη'),
    $row('region', 999, 'epirus', 'Ήπειρος'),
    $row('settlement', 1, 'athens', 'Αθήνα'),
    $row('settlement', 2, 'piraeus', 'Πειραιάς', 37.94, 23.65),
    $row('settlement', 3, 'volos', 'Βόλος', 39.36, 22.94),
    $row('settlement', 4, 'lamia', 'Λαμία'),
    $row('settlement', 5, 'kifisia', 'Κηφισιά'),
    $row('settlement', 6, 'megara', 'Μέγαρα'),
    $row('settlement', 7, 'agios-a', 'Άγιος'),
    $row('settlement', 8, 'agios-b', 'Άγιος'),
    $row('settlement', 9, 'chania', str_repeat('Χ', 101)),
    $row('settlement', 10, 'heraklion', 'Ηράκλειο'),
);
$files = array();
$file  = static function (array $rows) use (&$files): string {
    $files[] = $path = (string) tempnam(sys_get_temp_dir(), 'loc-names-');
    file_put_contents($path, implode('', array_map(static fn (array $r): string => json_encode($r, JSON_UNESCAPED_UNICODE) . "\n", $rows)));

    return $path;
};
$path = $file($rows);
$el   = static fn (int $id): ?string => $store->names('city', array($id), 'el_GR')[(string) $id] ?? null;

harness_section('a dry run counts and writes nothing');
$want = array('filled' => 7, 'updated' => 0, 'already' => 1, 'clash' => 2, 'unmatched' => 3, 'changed' => 0);
pin('the counts', $want, (new LocationNameImporter(true))->import($path, 'GR', 'el_GR')['report']);
pin('only the typed name is stored', array('el_GR' => 1), $store->counts());

harness_section('a fill');
$result = (new LocationNameImporter())->import($path, 'GR', 'el_GR');
pin('the counts are the same', $want, $result['report']);
check('one pass is enough', $result['done']);
pin('the country', array('gr' => 'Ελλάδα'), $store->names('country', array('GR'), 'el_GR'));
pin('the regions', array('Αττική', 'Κρήτη'), array_values($store->names('region', array($attica, $crete), 'el_GR')));
pin('a city that matches by id and slug', 'Αθήνα', $el($athens));
pin('a legacy city with a null country matches by region, id and position', 'Πειραιάς', $el($piraeus));
pin('a city with the same id but another slug and position', null, $el($wrong));
pin('a city with the same id, another slug and no position', null, $el($noPos));
pin('a name an admin typed is kept', 'My Megara', $el($typed));
pin('a name another city in the region already shows is skipped', null, $el($kifisia));
pin('of two cities with one name, only the first gets it', array('Άγιος', null), array($el($agios), $el($agios2)));
pin('a name too long for the column is passed over', null, $el($chania));
pin('a hidden city does not block a name', 'Ηράκλειο', $el($heraklion));
pin('the same id in another country is left alone', null, $el($nicosia));
pin('slugs stay as they were', 'athens', $admin->query("SELECT s_slug FROM {$p}t_city WHERE pk_i_id = $athens")->fetch_row()[0]);
pin('stored names stay as they were', 'Athens', $admin->query("SELECT s_name FROM {$p}t_city WHERE pk_i_id = $athens")->fetch_row()[0]);
check('the site knows it has names now', osc_get_preference('location_names') === '1');

$admin->query("UPDATE {$p}t_city SET fk_c_country_code = 'GR' WHERE pk_i_id = $piraeus");
harness_section('a later release');
$rows[4]['name'] = 'Αθήναι';
$rows[5]['name'] = 'Πειραιεύς';
$store->set('city', $piraeus, 'el_GR', 'My Piraeus');
$report = (new LocationNameImporter())->import($file($rows), 'GR', 'el_GR')['report'];
pin('corrects a name that came from the catalog', 'Αθήναι', $el($athens));
pin('keeps one an admin changed since', 'My Piraeus', $el($piraeus));
pin('one revised catalog spelling behind an override', 1, $report['changed']);
pin('the revised spelling is available for reset', 'Πειραιεύς', $store->withSource('city', [$piraeus], 'el_GR')[$piraeus]['pack']);
pin('and counts them', array(0, 1), array($report['filled'], $report['updated']));
(new \mindstellar\location\LocationService())->editCity($athens, 'Athens', 'athens', array('el_GR' => 'Αθήναι'));
pin('saving the edit form with the name unchanged keeps it a catalog name', 'Αθήναι', $store->withSource('city', array($athens), 'el_GR')[(string) $athens]['pack']);
$again = (new LocationNameImporter())->import($files[1], 'GR', 'el_GR')['report'];
pin('a repeated fill reports no revised overrides', 0, $again['changed']);
pin('the same file again changes nothing', array(0, 0), array($again['filled'], $again['updated']));

harness_section('names that move between places');
$west = $region('West', 102);
$x    = $city($west, 'X', 21, 'x');
$y    = $city($west, 'Y', 22, 'y');
$z    = $city($west, 'Z', 23, 'z');
$move = static fn (array $to): array => (new LocationNameImporter())->import($file(array_map(
    static fn (int $id, string $name): array => $row('settlement', $id, array(21 => 'x', 22 => 'y', 23 => 'z')[$id], $name),
    array_keys($to),
    $to
)), 'GR', 'el_GR')['report'];
$move(array(21 => 'Α', 22 => 'Β'));
$move(array(21 => 'Β', 22 => 'Α'));
pin('two places can swap names in one run', array('Β', 'Α'), array($el($x), $el($y)));
$report = $move(array(21 => 'Γ', 22 => 'Y', 23 => 'Β'));
pin('a name set free in the same run can be used', array('Γ', 'Y', 'Β'), array($el($x), $el($y), $el($z)));
$store->set('city', $x, 'el_GR', 'Δ');
$move(array(22 => 'Δ', 23 => 'Y'));
pin('a place kept back by a typed name keeps back the one that wanted its name', array('Δ', 'Y', 'Β'), array($el($x), $el($y), $el($z)));
$store->forget('city', $x);

harness_section('names a later release no longer has');
$store->set('city', $z, 'el_GR', 'Typed');
$keep = $file(array($row('region', 100, 'attica', 'Αττική'), $row('settlement', 1, 'athens', 'Αθήναι')));
pin('a dry run counts them', 5, (new LocationNameImporter(true))->prune($keep, 'GR', 'el_GR')['removed']);
pin('and they go: the country, a region and three cities', 5, (new LocationNameImporter())->prune($keep, 'GR', 'el_GR')['removed']);
pin('a name still listed stays', array('Αθήναι', 'Αττική'), array($el($athens), $store->names('region', array($attica), 'el_GR')[(string) $attica]));
pin('a withdrawn one goes back to the stored name', array(null, null, array()), array($el($agios), $el($y), $store->names('country', array('GR'), 'el_GR')));
pin('typed names stay', array('Typed', 'My Megara'), array($el($z), $el($typed)));

pin('withdrawal clears the catalog behind an override', null, $store->withSource('city', [$z], 'el_GR')[$z]['pack']);
$store->fill('city', 'el_GR', [$z => 'typed']);
$move([23 => 'Y']);
pin('case alone protects an override', 'Typed', $el($z));
pin('an override keeps even a conflicting catalog spelling', 'Y', $store->withSource('city', [$z], 'el_GR')[$z]['pack']);
$store->set('city', $z, 'el_GR', 'Y');
$move([23 => 'Ω']);
pin('matching the catalog resumes updates', 'Ω', $el($z));
$store->set('city', $z, 'el_GR', 'Typed');

harness_section('a large file, in parts');
$many = array();
$admin->query('START TRANSACTION');
for ($i = 1; $i <= 1200; $i++) {
    $city($crete, "Village $i", 5000 + $i, "village-$i");
    $many[] = $row('settlement', 5000 + $i, "village-$i", "Χωριό $i");
}
$admin->query('COMMIT');
$big    = $file($many);
$offset = 0;
$parts  = array();
do {
    $part    = (new LocationNameImporter())->import($big, 'GR', 'el_GR', $offset, microtime(true));
    $offset  = $part['offset'];
    $parts[] = $part['report']['filled'];
} while (!$part['done'] && count($parts) < 20);
pin('each part does one chunk', array(500, 500, 200), $parts);
$small = harness_query_count(static fn () => (new LocationNameImporter(true))->import($file(array_slice($many, 0, 10)), 'GR', 'el_GR'));
$large = harness_query_count(static fn () => (new LocationNameImporter(true))->import($file(array_slice($many, 0, 400)), 'GR', 'el_GR'));
pin('the number of queries does not grow with the rows', $small, $large);

harness_section('editing and exporting place names');
$editor = new LocationService();
$query = new LocationNameQuery();
$page = $query->page('el_GR', 'city', 'GR', 'Village');
pin('fifty per page', 50, count($page['rows']));
$next = $query->page('el_GR', 'city', 'GR', 'Village', false, $page['next']);
pin('pages do not overlap', [], array_intersect(array_column($page['rows'], 'id'), array_column($next['rows'], 'id')));
pin('previous retraces next', $page, $query->page('el_GR', 'city', 'GR', 'Village', false, $next['previous']));
$walk = static function (array $args, string $sort, LocationNameQuery $query): array {
    $pages = array();
    $cursor = '';
    do {
        $pages[] = $query->page(...$args, cursor: $cursor, sort: $sort);
        $cursor = end($pages)['next'];
    } while ($cursor !== '' && count($pages) < 50);
    for ($i = count($pages) - 1; $i > 0; $i--) {
        if ($query->page(...$args, cursor: $pages[$i]['previous'], sort: $sort)['rows'] !== $pages[$i - 1]['rows']) {
            return array('previous does not retrace page ' . $i);
        }
    }

    return array_merge(...array_column($pages, 'rows'));
};
$ids = static fn (array $rows): array => array_map('strval', array_column($rows, 'id'));
foreach (array(
    'cities of a country' => array('el_GR', 'city', 'GR'),
    'all cities' => array('el_GR', 'city'),
    'regions' => array('el_GR', 'region'),
    'countries' => array('el_GR', 'country'),
    'a search' => array('el_GR', 'city', 'GR', 'Village'),
    'a language with no names' => array('en_US', 'city', 'GR'),
) as $label => $args) {
    $plain = $walk($args, '', $query);
    $named = array_values(array_filter($plain, static fn (array $r): bool => $r['pack'] !== null));
    $missing = array_values(array_filter($plain, static fn (array $r): bool => $r['pack'] === null));
    foreach (array('sorting the names' => $query, 'walking the places' => new LocationNameQuery(0)) as $way => $by) {
        pin("named first, $way: $label", $ids(array_merge($named, $missing)), $ids($walk($args, 'named', $by)));
        pin("missing first, $way: $label", $ids(array_merge($missing, $named)), $ids($walk($args, 'missing', $by)));
    }
}
pin('search the shown spelling', 50, count($query->page('el_GR', 'city', '', 'Χωριό')['rows']));
pin('scope to the country', [], $query->page('el_GR', 'city', 'CY', 'Χωριό')['rows']);
pin('country and source id identify a city', 'athens', $query->source('city', 'GR', 1, 'el_GR')['slug']);
pin('legacy cities use the region country', $piraeus, (int) $query->page('el_GR', 'city', 'GR', 'Pireas')['rows'][0]['id']);
pin('region search', 'Attica', $query->page('el_GR', 'region', 'GR', 'Αττ')['rows'][0]['stored']);
$editor->saveName('country', 'gr', 'el_GR', 'Hellas');
pin('find the country by the name shown', 'Hellas', $query->page('el_GR', 'country', '', 'Hell')['rows'][0]['name']);
$editor->resetName('country', 'GR', 'el_GR');
pin('reset with no catalog removes the name', null, $query->place('country', 'GR', 'el_GR')['name']);
$editor->saveName('city', $athens, 'el_GR', 'Αθηναι');
pin('an accent changes a name', 1, count($query->page('el_GR', 'city', 'GR', 'Athens', true)['rows']));
$editor->saveName('city', $own, 'el_GR', 'Αθήναι');
foreach ([
    'refuse a reset to a sibling name' => fn () => $editor->resetName('city', $athens, 'el_GR'),
    'check the language' => fn () => $editor->saveName('city', $athens, 'de_DE', 'Test'),
    'check the length' => fn () => $editor->saveName('city', $athens, 'el_GR', str_repeat('Χ', 101)),
] as $label => $attempt) {
    try {
        $attempt();
        check($label, false);
    } catch (RefusedException $e) {
        check($label, $e->getMessage() !== '');
    }
}
pin('refusal keeps the override', 'Αθηναι', $el($athens));
$editor->resetName('city', $own, 'el_GR');
$editor->resetName('city', $athens, 'el_GR');
pin('reset restores the catalog spelling', 'Αθήναι', $el($athens));
pin('reset excluded from export', [], array_filter(iterator_to_array($query->changes('el_GR')), static fn ($r) => $r['slug'] === 'athens'));

harness_section('the job and the run');
$manifest = array('version' => 'x', 'license' => '', 'countries' => array(), 'names' => array('el' => array('file' => 'names/el.json', 'sha' => '')));
$web      = sys_get_temp_dir() . '/loc-names-web-' . getmypid();
mkdir($web . '/names/el', 0777, true);
copy($big, $web . '/names/el/GR.ndjson');
$index = json_encode(array('countries' => array(
    array('code' => 'GR', 'file' => 'names/el/GR.ndjson', 'rows' => 1200, 'sha256' => hash_file('sha256', $big)),
    array('code' => 'CY', 'file' => 'names/el/CY.ndjson', 'rows' => 5, 'sha256' => str_repeat('0', 64)),
)));
file_put_contents($web . '/names/el.json', $index);
file_put_contents($web . '/manifest.json', json_encode(array('version' => 'x', 'countries' => array(array(
    'code' => 'GR', 'name' => 'Greece', 'files' => array('data' => 'data/GR.ndjson', 'json' => 'json/GR.json'), 'sha256' => array(), 'regions' => 1, 'settlements' => 1,
)), 'names' => array('el' => array('file' => 'names/el.json', 'sha256' => hash('sha256', $index))))));
$port   = 20000 + getmypid() % 20000;
$server = proc_open(array(PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $web), array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')), $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
osc_add_filter('locations_json_url', static fn (): string => "http://127.0.0.1:$port/manifest.json");
$catalog = new LocationCatalog();
$catalog->manifest(true);
pin('a site language finds its catalog language', 'el', $catalog->namesLanguage('el_GR'));
pin('English has none', null, $catalog->namesLanguage('en_US'));
pin('a language the catalog lacks has none', null, $catalog->namesLanguage('de_DE'));
pin('the files of a language', array('GR', 'CY'), array_keys($catalog->namesIndex('el_GR')));
pin('only other languages of the site are filled', array('el_GR'), LocationNamesRun::siteLocales());

$admin->query("DELETE FROM {$p}t_location_name WHERE CAST(s_name AS BINARY) = CAST(s_pack_name AS BINARY)");
$job   = static fn (int $batch): array => (new LocationNamesJob(new LocationNamesRun(new LocationCatalog())))->run('el_GR', array('GR', 'CY', 'US'), $batch, 0.0);
$steps = 0;
do {
    $state = $job($steps);
    $steps++;
} while (!$state['done'] && $steps < 20);
check('the job works through the files in steps', $steps >= 4 && $steps < 20, (string) $steps);
pin('and adds the counts up', 1200, $state['report']['filled']);
pin('a file that cannot be read is named, and stops nothing', array('CY'), $state['failed']);
pin('the last step asked for again gives the same answer', $state['report'], $job($steps)['report']);
pin('no downloaded file is left', array(), glob(osc_uploads_path() . 'locations-*.ndjson'));

harness_section('after a country import');
$admin->query("DELETE FROM {$p}t_location_name WHERE CAST(s_name AS BINARY) = CAST(s_pack_name AS BINARY)");
$data = array('code' => 'GR', 'name' => 'Greece', 'slug' => 'greece', 'regions' => array(array('id' => 101, 'name' => 'Crete', 'slug' => 'crete', 'settlements' => array_map(
    static fn (int $i): array => array('id' => 5000 + $i, 'name' => "Village $i", 'slug' => "village-$i"),
    range(1, 1200)
))));
$source = $file(array());
LocationImporter::writeNdjson($data, $source);
$entry = array('code' => 'GR', 'name' => 'Greece', 'file' => 'GR.json', 'sha' => '', 'ndjson' => 'GR.ndjson', 'installed' => true);
$import = static fn (): LocationImportJob => new LocationImportJob(false, static fn (array $entry, string $to): bool => copy($source, $to));
$import()->start($entry);
for ($i = 0; $i < 30 && !($step = $import()->step('GR'))['done']; $i++);
check('the import ends well', $step['ok'] && $step['done'] && isset($step['report']['cities']), json_encode($step));
pin('and the names are in', 1203, $store->counts()['el_GR']);

$killed = $import();
$killed->start($entry);
for ($i = 0; $i < 30; $i++) {
    $killed->step('GR');
    $job = json_decode((string) ($admin->query("SELECT s_value FROM {$p}t_key_value WHERE s_group = 'location_import' AND s_key = 'GR'")->fetch_row()[0] ?? ''), true);
    if (isset($job['names'])) {
        break;
    }
}
$admin->query("UPDATE {$p}t_key_value SET s_value = '" . $admin->real_escape_string((string) json_encode(array('tries' => 2) + $job)) . "' WHERE s_group = 'location_import' AND s_key = 'GR'");
$step = $import()->step('GR');
check('names that never finish do not hold up the import', $step['ok'] && $step['done'] && isset($step['report']['cities']), json_encode($step));

unlink($web . '/names/el.json');
$state = (new LocationNamesRun(new LocationCatalog()))->step((new LocationNamesRun(new LocationCatalog()))->start(array('el_GR'), array('GR')));
pin('a list that cannot be read counts as a failure, and removes nothing', array(array('el_GR'), 0, 1203), array($state['failed'], $state['read'], $store->counts()['el_GR']));
proc_terminate($server);
$admin->query("DELETE FROM {$p}t_location_name WHERE CAST(s_name AS BINARY) = CAST(s_pack_name AS BINARY)");
$import()->start($entry);
for ($i = 0; $i < 30 && !($step = $import()->step('GR'))['done']; $i++);
check('an import still works when the names cannot be reached', $step['ok'] && $step['done'], json_encode($step));

harness_section('paging across stored and translated matches');
$expected = [];
for ($i = 0; $i < 65; $i++) {
    $id = $city($attica, ($i < 48 ? 'Test' : 'Other') . " $i", null, "test-$i");
    $store->set('city', $id, 'el_GR', "Test edit $i");
    $expected[] = $id;
}
$first = $query->page('el_GR', 'city', 'GR', 'Test', true);
$last = $query->page('el_GR', 'city', 'GR', 'Test', true, $first['next']);
pin('stored matches precede the translated ones', [48, 2], array_values(array_count_values(array_column($first['rows'], 'phase'))));
pin('no duplicate matches', [15, ''], [count($last['rows']), $last['next']]);
pin('previous crosses back to the stored matches', $first, $query->page('el_GR', 'city', 'GR', 'Test', true, $last['previous']));
$exported = [];
foreach ($query->changes('el_GR') as $row) {
    if ($row['type'] === 'city' && str_starts_with($row['name'], 'Test edit ')) {
        $exported[] = (int) $row['id'];
    }
}
sort($exported);
pin('export walks all pages of edits once', $expected, $exported);

array_map('unlink', $files);
array_map('unlink', array($web . '/names/el/GR.ndjson', $web . '/manifest.json'));
array_map('rmdir', array($web . '/names/el', $web . '/names', $web));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
