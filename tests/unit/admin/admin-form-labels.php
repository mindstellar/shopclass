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
 * Admin form rows tie their label to the control, select-all boxes are named, and the photo
 * uploader has a control the keyboard can reach.
 *
 * The first three checks and the stylesheet one read the source, as rules; the rest draw or run it.
 * DB-free.  Usage:  php tests/unit/admin/admin-form-labels.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';

test_sign_in_admin(1);
osc_set_preference('enableField#images@items', '1');

$theme = 'oc-admin/themes/modern/';
$files = [
    $theme . 'users/frm.php', $theme . 'users/index.php', $theme . 'fields/iframe.php',
    $theme . 'fields/group_iframe.php', $theme . 'comments/frm.php', $theme . 'tools/backup.php',
    $theme . 'languages/frm.php', $theme . 'billing/wallet.php', $theme . 'settings/keywordBlock_frm.php',
];

$controlPattern = '/<input\b|<select\b|<textarea\b|osc_admin_(?:text|select|number|textarea|checkbox|field)\(|[A-Za-z]Form::/';

$unlabelled = [];
foreach ($files as $file) {
    $src = (string) file_get_contents(ABS_PATH . $file);
    preg_match_all('/osc_admin_form_row_open\((.*?)\)\s*;?\s*\?>(.*?)osc_admin_form_row_close/s', $src, $rows, PREG_SET_ORDER);
    foreach ($rows as $row) {
        $args     = $row[1];
        $hasLabel = !preg_match("/^\s*(''|\"\")\s*(,|$)/", $args) || str_contains($args, 'label_html');
        // A group of boxes is named by the row label through aria-labelledby instead.
        if (!$hasLabel || !preg_match($controlPattern, $row[2]) || str_contains($args, "'for'") || str_contains($row[2], 'role="group" aria-labelledby=')) {
            continue;
        }
        $unlabelled[] = $file . ': ' . trim(preg_replace('/\s+/', ' ', $args));
    }
}
pin('every labelled row with a control passes for', [], $unlabelled);

$bare = [];
$dirs = [ABS_PATH . 'oc-includes/osclass/classes/datatables', ABS_PATH . 'oc-admin/themes/modern'];
foreach ($dirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        $src = (string) file_get_contents($f->getPathname());
        if (preg_match_all('/<input[^>]*id="check_all"[^>]*>/', $src, $m)) {
            foreach ($m[0] as $tag) {
                if (!str_contains($tag, 'aria-label')) {
                    $bare[] = substr($f->getPathname(), strlen(ABS_PATH)) . ': ' . $tag;
                }
            }
        }
    }
}
pin('every select-all checkbox has aria-label', [], $bare);

$uploader = html_of(static fn () => ItemForm::ajax_photos(array(array('pk_i_id' => 1, 'fk_i_item_id' => 1, 's_name' => 'front', 's_path' => 'oc-content/uploads/', 's_extension' => 'jpg'))));
preg_match('/<input type="file" class="osc-uploader-input"[^>]*>/', $uploader, $input);
pin('the uploader file input exists', true, isset($input[0]));
pin('the uploader file input is not hidden from the keyboard', false, isset($input[0]) && preg_match('/\shidden\b/', $input[0]) === 1);

$scss = (string) file_get_contents(ABS_PATH . 'oc-admin/themes/modern/scss/pages-listing.scss');
pin('the wide comment box shrinks to its column', true, (bool) preg_match('/\.input-description-wide textarea\s*\{[^}]*max-width:\s*100%/', $scss));

$unnamed = [];
$rowBoxes = glob(ABS_PATH . 'oc-includes/osclass/classes/datatables/*DataTable.php') ?: [];
$rowBoxes[] = ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminLanguages.php';
$rowBoxes[] = ABS_PATH . $theme . 'settings/currencies.php';
foreach ($rowBoxes as $path) {
    $src = (string) file_get_contents($path);
    preg_match_all('/<input type="checkbox" name="(?:id|code)\[\]"[^;]*;/', $src, $found);
    foreach ($found[0] as $stmt) {
        if (!str_contains($stmt, 'aria-label')) {
            $unnamed[] = substr($path, strlen(ABS_PATH)) . ': ' . substr($stmt, 0, 70);
        }
    }
}
pin('every row checkbox has aria-label', [], $unnamed);

$switch = html_of(static fn () => osc_admin_list_filter(array('page' => 'items', 'fields' => array(array(
    'type'    => 'switch',
    'name'    => 'shortcut-filter',
    'options' => array('oPattern' => array('label' => 'Pattern', 'name' => 'sSearch'), 'oUser' => array('label' => 'Email', 'name' => 'user')),
)))));
preg_match_all('/<input type="text" data-osc-filter-for=[^>]*>/', $switch, $switchInputs);
pin('the toolbar switch inputs are named', array(true, true), array_map(static fn (string $tag): bool => str_contains($tag, 'aria-label="'), $switchInputs[0]));

pin('a locale tab item is presentational', true, str_contains(\mindstellar\admin\ui\Field::localeTab('p', 'L', 'en_US'), 'role="presentation"'));

$view = View::getInstance();
$view->_exportVariableToView('aData', array('aRows' => array(), 'aColumns' => array(), 'iTotalDisplayRecords' => 0, 'iTotalRecords' => 0, 'iDisplayLength' => 20));
$view->_exportVariableToView('sections', array('item'));
$view->_exportVariableToView('log_form', \mindstellar\admin\form\LogSettingsScreen::formVars());
$logs = html_of(static fn () => osc_current_admin_theme_path('tools/logs.php'));
pin('the logs section select is named', true, (bool) preg_match('~<label class="visually-hidden" for="([\w-]+)">\s*Section\s*</label>\s*<select id="\1" name="section"~', $logs));

foreach (array('api_keys', 'api_scopes', 'api_key_input', 'api_webhooks', 'api_webhook_events', 'api_webhook_input', 'api_webhook_deliveries') as $name) {
    $view->_exportVariableToView($name, array());
}
$view->_exportVariableToView('api_form', \mindstellar\admin\form\ApiSettingsScreen::formVars());
$api = html_of(static fn () => osc_current_admin_theme_path('settings/api.php'));
pin('the key expiry field names its control', true, str_contains($api, '<label for="key_expires">') && str_contains($api, 'id="key_expires" name="key_expires"'));

$tabs = chrome_page_reading(
    '<div class="osc-tab"><ul><li><a href="#one">One</a></li><li><a href="#two">Two</a></li></ul><div id="one"></div><div id="two"></div></div>',
    array('ui-osc.js'),
    "document.addEventListener('DOMContentLoaded', function () { document.getElementById('osc-out').textContent = JSON.stringify("
    . "Array.from(document.querySelectorAll('.osc-tab li'), function (li) { return li.getAttribute('role'); })); });"
);
if ($tabs !== null) {
    pin('tab items are presentational in the script', array('presentation', 'presentation'), $tabs);
}

$custom = static function (array $extra): string {
    ob_start();
    (new \mindstellar\admin\ui\Field(array_merge([
        'type' => 'custom', 'name' => 'k', 'label' => 'Expires',
        'render' => static function () {
            echo '<input id="k_id">';
        },
    ], $extra)))->render();

    return (string) ob_get_clean();
};
pin('a custom field with an id labels that control', true, str_contains($custom(['id' => 'k_id']), 'for="k_id"'));
pin('a custom field without an id labels nothing', false, str_contains($custom([]), ' for="'));

exit(harness_result());
