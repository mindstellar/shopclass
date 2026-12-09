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
 * Pins installer step 1: one verdict line with the checks folded away when all pass, only the
 * failures (with their fixes) when something does not, and no inline handlers in the shell.
 *
 * DB-free.  Usage: php tests/unit/install/install-requirements-view.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/install-page.php';

use mindstellar\admin\SystemChecks;

$gui = ABS_PATH . 'oc-includes/osclass/installer/gui';

$rows = static function (int $total, array $failAt = array()): array {
    $out = array();
    for ($i = 1; $i <= $total; $i++) {
        $bad = in_array($i, $failAt, true);
        $out[] = array(
            'requirement' => 'Check number <code>' . $i . '</code>',
            'fn'          => !$bad,
            'solution'    => $bad ? 'Fix number <a href="https://example.test/' . $i . '">' . $i . '</a>' : '',
        );
    }

    return $out;
};
$render = static function (array $requirements) use ($gui): string {
    ob_start();
    include $gui . '/install-requirements.php';

    return (string) ob_get_clean();
};
$dom = static function (string $html): DOMXPath {
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');

    return new DOMXPath($d);
};

harness_section('All checks pass');
$html = $render($rows(13));
$x = $dom($html);
check('partial exists and renders', is_file($gui . '/install-requirements.php') && $html !== '');
check('one verdict, not marked bad', $x->query('//*[contains(concat(" ",@class," ")," ins-verdict ")]')->length === 1 && $x->query('//*[contains(@class,"is-bad")]')->length === 0);
check('verdict says all 13 passed', str_contains($html, 'All 13 checks passed.'));
check('no problem list', $x->query('//*[contains(@class,"ins-problems")]')->length === 0);
check('all 13 labels sit inside details.ins-reqs-more', $x->query('//details[contains(@class,"ins-reqs-more")]//ul[contains(@class,"ins-reqs")]/li')->length === 13 && substr_count($html, 'Check number') === 13);
check('summary names the count', str_contains($html, 'Show all 13 checks') && str_contains($html, 'Hide the checks'));
check('have-these-ready block has 2 items', str_contains($html, 'Have these ready') && $x->query('//*[contains(@class,"ins-ready")]//ol/li')->length === 2);
check('each ready item has one child so the grid keeps two columns', $x->query('//*[contains(@class,"ins-ready")]//ol/li[count(node()[not(self::text()[normalize-space()=""])]) = 1]/span')->length === 2);

harness_section('Two of 13 fail');
$html = $render($rows(13, array(3, 9)));
$x = $dom($html);
check('verdict is bad and counts the failures', $x->query('//*[contains(concat(" ",@class," ")," ins-verdict ") and contains(concat(" ",@class," ")," is-bad ")]')->length === 1 && str_contains($html, '2 things need fixing first'));
check('exactly 2 problems, each with its fix', $x->query('//ul[contains(@class,"ins-problems")]/li')->length === 2 && $x->query('//*[contains(@class,"ins-problem-fix")]')->length === 2 && str_contains($html, 'Fix number'));
check('no passing label is listed', !str_contains($html, 'Check number <code>1</code>') && !str_contains($html, 'Check number <code>13</code>') && $x->query('//details')->length === 0);
check('passed line says 11', str_contains($html, '11 other checks passed.'));
check('no "have these ready" on failure', !str_contains($html, 'Have these ready'));

harness_section('One fails');
$html = $render($rows(13, array(5)));
check('singular verdict', str_contains($html, '1 thing needs fixing first'));
check('passed line says 12', str_contains($html, '12 other checks passed.'));
$html = $render($rows(1, array(1)));
check('passed line omitted when nothing else passed', !str_contains($html, 'ins-passed-line'));

harness_section('A failure with its own title');
$req = $rows(3, array(2));
$req[1]['problem'] = 'The <code>oc-content/downloads</code> folder can&#039;t be written to';
$html = $render($req);
check('the failed row leads with the problem, not the passed-state label', str_contains($html, '<p class="ins-problem-title">The <code>oc-content/downloads</code> folder') && !str_contains($html, 'Check number <code>2</code>'));
$src = (string) file_get_contents(ABS_PATH . 'oc-includes/osclass/install-functions.php');
check('no fix tells the owner to run chmod or mkdir', !str_contains($src, 'chmod 0755') && !str_contains($src, '<code>mkdir'));

harness_section('The PHP row');
$php = get_requirements()['PHP version'] ?? array();
pin('names the floor', sprintf('PHP version >= %s', SystemChecks::PHP_FLOOR), $php['requirement'] ?? null);
pin('passes on this PHP, which is above it', install_php_version_supported(PHP_VERSION), $php['fn'] ?? null);

harness_section('Step 1 page');
$html = test_install_page(1, array('requirements' => $rows(3), 'jsonLocales' => array('en_US' => 'English', 'de_DE' => 'Deutsch')));
$x    = test_install_xpath($html);
pin('no inline onclick', 0, $x->query('//*[@onclick]')->length);
pin('the step 1 form holds the requirements', 1, $x->query('//form[@id="ins-requirements-form"]//*[contains(concat(" ",@class," ")," ins-verdict ")]')->length);
pin('the step line counts the steps', 'Step 1 of 6', trim($x->query('//*[@id="ins-mstep-count"]')->item(0)?->textContent ?? ''));
pin('the language select is in the top bar and tied to the form', 1, $x->query('//header//select[@id="install_locale"][@form="ins-requirements-form"]')->length);
pin('the rail names step 2 Database', 'Database', trim($x->query('//li[@data-rail="2"]//*[contains(@class,"ins-step-label")]')->item(0)?->textContent ?? ''));
$i18n = json_decode((string) ($x->query('//script[@id="ins-i18n"]')->item(0)?->textContent ?? ''), true);
check('the script texts carry checking and creatingTables', isset($i18n['checking'], $i18n['creatingTables']));
$head = (string) ($x->query('//head/script[not(@src)][not(@type)]')->item(0)?->textContent ?? '');
check('the head script defines window.insTheme', str_contains($head, 'window.insTheme = {'));
$stores = 0;
foreach ($x->query('//script') as $script) {
    $stores += str_contains($script->textContent, 'localStorage') && !str_contains($script->textContent, 'window.insTheme = {') ? 1 : 0;
}
pin('localStorage is used only by the insTheme script', 0, $stores);

$html = test_install_page(1, array('requirements' => $rows(3, array(2))));
$x    = test_install_xpath($html);
pin('with a failure Continue is disabled and Check again, a link to step 1, is the main button', array('Continue', 'install.php?step=1'), array(
    trim($x->query('//div[contains(@class,"ins-actions")]/button[@type="submit"][@disabled][contains(@class,"ins-btn-secondary")]')->item(0)?->textContent ?? ''),
    $x->query('//div[contains(@class,"ins-actions")]/a[@id="ins-check-again"][contains(@class,"ins-btn-primary")]')->item(0)?->getAttribute('href'),
));

exit(harness_result());
