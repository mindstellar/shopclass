<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Every section and field the admin search lists links to an id its screen really has, on a
 * control the admin can see. Each screen is drawn by its own controller, one per process.
 *
 * Usage: php tests/unit/admin/finder-links.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\SettingsSearch;
use mindstellar\admin\ui\Field;

// A page of a plugin: every kind of field that has no single control named after it.
osc_register_settings_page('links', array('title' => 'Links', 'groups' => array(
    array('title' => 'Choices', 'fields' => array(
        array('name' => 'tone', 'type' => 'radio', 'label' => 'Tone', 'options' => array('a' => 'A', 'b' => 'B')),
        array('name' => 'motto', 'type' => 'text', 'label' => 'Motto', 'translate' => true),
        array('name' => 'note', 'type' => 'custom', 'label' => 'Note', 'render' => static function (): void {
            echo 'Text only';
        }),
        array('name' => 'carried', 'type' => 'hidden', 'label' => 'Carried'),
    )),
)));

if (($argv[1] ?? '') === '--draw') {
    [, , $database, $adminId, $query] = $argv;
    scratchdb_bootstrap($database)->select_db($database);
    scratchdb_register_services();
    api_admin_env();
    test_sign_in_admin((int) $adminId);
    parse_str($query, $params);
    $controller = 'CAdmin' . ucfirst((string) $params['page']);
    $drawn      = test_admin_request(static function () use ($controller): void {
        (new $controller())->doModel();
    }, (string) $params['page'], (string) ($params['action'] ?? ''), array(), $params);
    echo $drawn['html'];
    exit($drawn['html'] === '' ? 1 : 0);
}

$admin = api_admin_boot('osc_admin_finder_links');
seed_locale($admin);
seed_locale($admin, 'es_ES', 'Spanish');
seed_currency($admin);
$adminId = api_admin_seed_admin($admin, 'root');
test_sign_in_admin($adminId);
foreach (array('language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'admin_theme' => 'modern', 'version' => OSCLASS_VERSION, 'rewriteEnabled' => '1') as $name => $value) {
    osc_set_preference($name, $value);
}
osc_reset_preferences();
AdminMenu::getInstance()->init();

$links = array();
$plain = array();
foreach (SettingsSearch::build() as $row) {
    [$url, $id] = explode('#', $row[3], 2) + array(1 => '');
    if ($id !== '') {
        $links[(string) parse_url($url, PHP_URL_QUERY)][$id] = $row[1];
    } elseif ($row[0] === SettingsSearch::TYPE_FIELD) {
        $plain[] = $row[1] . ' (' . $url . ')';
    }
}
check('the index has links on many screens', count($links) > 12, (string) count($links));
check('a hidden field is not listed', !in_array('Carried', array_merge(...array_map('array_values', array_values($links))), true));
pin('every field has a place on its screen', array(), $plain);

osc_set_preference('language', 'es_ES');
$motto = array('name' => 'motto', 'type' => 'text', 'label' => 'Motto', 'translate' => true, 'locales' => array('en_US' => 'English', 'es_ES' => 'Spanish'));
pin('a label and a link go to the open language, also when it is not the first', array('field-mottoes_ES', 'field-mottoes_ES'), array((new Field($motto))->data()['label_for'], Field::linkId($motto)));
osc_set_preference('language', 'en_US');

foreach ($links as $query => $targets) {
    $html = (string) shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __FILE__, '--draw', DB_NAME, (string) $adminId, $query))) . ' 2>&1');
    $page = new DOMDocument();
    @$page->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($page);
    $bad   = array();
    foreach ($targets as $id => $label) {
        $found = $xpath->query('//*[@id="' . $id . '"]')->item(0);
        if (!$found instanceof DOMElement || $found->getAttribute('type') === 'hidden') {
            $bad[$id] = $label;
        }
    }
    check($query . ': ' . count($targets) . ' links', $bad === array(), json_encode($bad) . ' in ' . strlen($html) . ' bytes ' . ($bad === $targets ? substr($html, -400) : ''));
}

exit(harness_result());
