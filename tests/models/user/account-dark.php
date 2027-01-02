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
 * Core's account pages follow dark mode: the dashboard is drawn in core's own shell and inside a
 * theme's chrome, and the dark token rules of the printed stylesheet are matched against it. The
 * shell follows the system setting; inside chrome the theme's data-theme decides, so a light theme
 * stays light.
 *
 * Usage:  php tests/models/user/account-dark.php      (standalone, own scratch database)
 *         php tests/run-models.php account-dark  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = scratchdb_session('osc_models_account_dark');
scratchdb_pin_site_mode($admin, 'classifieds');
seed_locale($admin);
$sam = seed_user($admin, 'sam', 'sam@example.test');
Preference::getInstance()->replace('enabled_users', '1', 'osclass');
scratchdb_forget_cache();
osc_reset_preferences();
WebThemes::init();
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';
$_SERVER['REMOTE_ADDR'] = '203.0.113.82';
test_sign_in_user(User::getInstance()->findByPrimaryKey($sam));

/** The dashboard as the signed-in user, through the real controller. */
$dashboard = static function (): string {
    $r = test_public_request(static fn () => (new class () extends CWebUser {
        use StopsAtRedirect;
    })->doModel(), array('page' => 'user', 'action' => 'dashboard'));

    return $r['redirect'] === '' ? $r['html'] : 'REDIRECT ' . $r['redirect'];
};

/** Split $s on $sep where it is not inside brackets or quotes. */
$split = static function (string $s, string $sep): array {
    $out   = array();
    $depth = 0;
    $quote = '';
    $cur   = '';
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $ch = $s[$i];
        if ($quote !== '') {
            $quote = $ch === $quote ? '' : $quote;
        } elseif ($ch === '"' || $ch === "'") {
            $quote = $ch;
        } elseif ($ch === '(' || $ch === '[') {
            $depth++;
        } elseif ($ch === ')' || $ch === ']') {
            $depth--;
        } elseif ($depth === 0 && ($sep === ' ' ? ctype_space($ch) : $ch === $sep)) {
            if (trim($cur) !== '') {
                $out[] = trim($cur);
            }
            $cur = '';
            continue;
        }
        $cur .= $ch;
    }
    if (trim($cur) !== '') {
        $out[] = trim($cur);
    }

    return $out;
};

/** An XPath predicate for one compound selector; the forms the dark rules use, and nothing else. */
$compound = static function (string $c) use (&$compound, $split): string {
    $preds = array();
    while ($c !== '') {
        if (preg_match('/^([a-z][a-z0-9]*)/', $c, $m)) {
            $preds[] = "local-name()='{$m[1]}'";
        } elseif (preg_match('/^\.([\w-]+)/', $c, $m)) {
            $preds[] = "contains(concat(' ',normalize-space(@class),' '),' {$m[1]} ')";
        } elseif (preg_match('/^\[([\w-]+)="([^"]*)"\]/', $c, $m)) {
            $preds[] = "@{$m[1]}='{$m[2]}'";
        } elseif (preg_match('/^\[([\w-]+)\]/', $c, $m)) {
            $preds[] = "@{$m[1]}";
        } elseif (preg_match('/^:root/', $c, $m)) {
            $preds[] = 'not(parent::*)';
        } elseif (preg_match('/^:(not|is|has)\(/', $c, $m)) {
            $depth = 0;
            for ($i = strlen($m[0]) - 1; $i < strlen($c); $i++) {
                $depth += $c[$i] === '(' ? 1 : ($c[$i] === ')' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
            }
            $inner = array_map($compound, $split(substr($c, strlen($m[0]), $i - strlen($m[0])), ','));
            $preds[] = match ($m[1]) {
                'not' => 'not(' . implode(' or ', $inner) . ')',
                'is'  => '(' . implode(' or ', $inner) . ')',
                'has' => '(' . implode(' or ', array_map(static fn (string $p): string => ".//*[$p]", $inner)) . ')',
            };
            $m[0] = substr($c, 0, $i + 1);
        } else {
            throw new RuntimeException("selector form the test does not read: $c");
        }
        $c = (string) substr($c, strlen($m[0]));
    }

    return implode(' and ', $preds);
};

/**
 * The dark token rules of the stylesheet in $html: selectors that hold with the system setting
 * on dark ('media') and those that hold whatever it is ('always').
 */
$darkRules = static function (string $html) use ($split): array {
    preg_match_all('~<style>(.*?)</style>~s', $html, $sm);
    $css = preg_replace('~/\*.*?\*/~s', '', implode("\n", $sm[1]));
    $found = array('media' => array(), 'always' => array());
    $at    = strpos((string) $css, '@media (prefers-color-scheme:dark){');
    $media = '';
    if ($at !== false) {
        $start = $at + strlen('@media (prefers-color-scheme:dark){');
        for ($depth = 1, $i = $start; $depth > 0 && $i < strlen($css); $i++) {
            $depth += $css[$i] === '{' ? 1 : ($css[$i] === '}' ? -1 : 0);
        }
        $media = substr($css, $start, $i - 1 - $start);
        $css   = substr($css, 0, $at) . substr($css, $i);
    }
    foreach (array('media' => $media, 'always' => $css) as $where => $text) {
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', (string) $text, $rules, PREG_SET_ORDER);
        foreach ($rules as $rule) {
            if (str_contains($rule[2], '--oe-bench:#1c222b')) {
                $found[$where] = array_merge($found[$where], $split(trim($rule[1]), ','));
            }
        }
    }

    return $found;
};

/** Whether a dark token rule reaches the account block of $html, with the system set to $system. */
$darkOnAccount = static function (string $html, array $rules, string $system) use ($split, $compound): bool {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML($html);
    libxml_clear_errors();
    $xp      = new DOMXPath($doc);
    $account = $xp->query("//*[contains(concat(' ',normalize-space(@class),' '),' oe-account ')]")->item(0);
    if ($account === null) {
        return false;
    }
    $selectors = $system === 'dark' ? array_merge($rules['media'], $rules['always']) : $rules['always'];
    foreach ($selectors as $selector) {
        $path = implode('', array_map(static fn (string $part): string => '//*[' . $compound($part) . ']', $split($selector, ' ')));
        foreach ($xp->query($path) as $hit) {
            foreach ($xp->query('ancestor-or-self::*', $account) as $up) {
                if ($up->isSameNode($hit)) {
                    return true;
                }
            }
        }
    }

    return false;
};

harness_section("core's own shell");

$shell = $dashboard();
check('the dashboard draws in core\'s shell', str_contains($shell, '<body class="oe-page">') && str_contains($shell, 'class="oe-account"'), substr($shell, 0, 200));
$rules = $darkRules($shell);
check('the stylesheet has dark token rules under the system setting and the theme attribute', $rules['media'] !== array() && $rules['always'] !== array());
pin('the shell follows the system setting', array('light' => false, 'dark' => true), array(
    'light' => $darkOnAccount($shell, $rules, 'light'),
    'dark'  => $darkOnAccount($shell, $rules, 'dark'),
));
$tokens = (string) preg_match_all('~--oe-bench:#1c222b~', $shell);
pin('the dark token set is printed once per condition, from one definition', '2', $tokens);

harness_section("a theme's chrome");

$theme = osc_themes_path() . 'darkcheck/';
mkdir($theme);
file_put_contents($theme . 'index.php', "<?php\n/*\nTheme Name: Dark check\n*/\n");
file_put_contents($theme . 'header.php', '<!doctype html><html<?php echo $GLOBALS[\'testDataTheme\'] === null ? \'\' : \' data-theme="\' . $GLOBALS[\'testDataTheme\'] . \'"\'; ?>><head><title>t</title></head><body class="theme">');
file_put_contents($theme . 'footer.php', '</body></html>');
WebThemes::getInstance()->setCurrentTheme('darkcheck');
\mindstellar\theme\ThemeSupports::getInstance()->reset();

$seen = array();
foreach (array('none' => null, 'light' => 'light', 'dark' => 'dark', 'auto' => 'auto') as $label => $attr) {
    $GLOBALS['testDataTheme'] = $attr;
    $html = $dashboard();
    check("the dashboard draws inside the chrome with data-theme $label", str_contains($html, '<body class="theme">') && str_contains($html, 'class="oe-account"'), substr($html, 0, 200));
    $seen[$label] = array('light' => $darkOnAccount($html, $rules, 'light'), 'dark' => $darkOnAccount($html, $rules, 'dark'));
}
pin('a light theme stays light, a dark one is dark, auto follows the system, no attribute stays light', array(
    'none'  => array('light' => false, 'dark' => false),
    'light' => array('light' => false, 'dark' => false),
    'dark'  => array('light' => true, 'dark' => true),
    'auto'  => array('light' => false, 'dark' => true),
), $seen);

exit(harness_result());
