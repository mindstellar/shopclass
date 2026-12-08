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
 * Assertion harness shared by the model characterization tests.
 *
 * The pin/check/report/describe core is the same micro-harness
 * tests/unit/database/dao-contract.php established; it is extracted here so the per-model
 * tests and the runner share one implementation and one pass/fail tally.
 * dao-contract.php keeps its own copy and stays standalone.
 *
 * Every function is guarded, so including this file after a script that already
 * defined the originals is harmless.
 *
 * Usage: see tests/models/ for the per-model pattern, tests/run-models.php for
 * the aggregate runner.
 */

// Tests that load classes by hand have no autoloader; registries now live in the container.
foreach (array('ContainerInterface', 'NotFoundException', 'Container') as $containerFile) {
    require_once dirname(__DIR__, 2) . '/oc-includes/classes/core/container/' . $containerFile . '.php';
}

if (!isset($GLOBALS['okCount'])) {
    $GLOBALS['okCount'] = 0;
}
if (!isset($GLOBALS['failCount'])) {
    $GLOBALS['failCount'] = 0;
}
if (!isset($GLOBALS['failLabels'])) {
    $GLOBALS['failLabels'] = array();
}

if (!function_exists('harness_export')) {
    /**
     * Render a value var_export-style: quoted strings, bare numbers, bracketed arrays.
     *
     * Nesting stops at $maxDepth and the caller bounds the length, so a large or deeply
     * nested value cannot flood the log.
     *
     * @param mixed $v
     * @param int   $depth
     * @param int   $maxDepth
     *
     * @return string
     */
    function harness_export($v, int $depth = 0, int $maxDepth = 3): string
    {
        if (is_array($v)) {
            if ($v === array()) {
                return '[]';
            }
            if ($depth >= $maxDepth) {
                return 'array(' . count($v) . ')';
            }
            $isList = array_keys($v) === range(0, count($v) - 1);
            $parts  = array();
            foreach ($v as $k => $item) {
                $parts[] = ($isList ? '' : harness_export($k, $depth + 1, $maxDepth) . ' => ')
                    . harness_export($item, $depth + 1, $maxDepth);
            }

            return '[' . implode(', ', $parts) . ']';
        }
        if (is_object($v)) {
            return 'object(' . get_class($v) . ')';
        }
        if (is_string($v)) {
            return "'" . $v . "'";
        }
        if ($v === null || is_bool($v) || is_int($v) || is_float($v)) {
            return var_export($v, true);
        }

        return gettype($v);
    }
}

if (!function_exists('describe')) {
    /**
     * Render a value as type + content for assertion output.
     *
     * Arrays carry their contents, not just a count: two arrays of the same length that
     * differ say nothing useful when both sides print as array(2).
     *
     * @param mixed $v
     *
     * @return string
     */
    function describe($v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return 'bool(' . ($v ? 'true' : 'false') . ')';
        }
        if (is_int($v)) {
            return 'int(' . $v . ')';
        }
        if (is_float($v)) {
            return 'float(' . $v . ')';
        }
        if (is_string($v)) {
            return 'string("' . $v . '")';
        }
        if (is_array($v)) {
            $body = harness_export($v);
            if (strlen($body) > 400) {
                $body = substr($body, 0, 397) . '...';
            }

            return 'array(' . count($v) . ')' . $body;
        }
        if (is_object($v)) {
            return 'object(' . get_class($v) . ')';
        }

        return gettype($v);
    }
}

if (!function_exists('report')) {
    /**
     * Record one assertion result.
     *
     * @param string $label
     * @param bool   $ok
     * @param string $expected
     * @param string $actual
     */
    function report(string $label, bool $ok, string $expected, string $actual): void
    {
        if ($ok) {
            $GLOBALS['okCount']++;
            echo "PASS  $label\n";

            return;
        }

        $GLOBALS['failCount']++;
        $GLOBALS['failLabels'][] = $label;
        echo "FAIL  $label\n        expected: $expected\n        actual:   $actual\n";
    }
}

if (!function_exists('pin')) {
    /**
     * Pin a value with a strict === comparison, reporting type and content.
     *
     * @param string $label
     * @param mixed  $expected
     * @param mixed  $actual
     */
    function pin(string $label, $expected, $actual): void
    {
        $ok = gettype($expected) === gettype($actual) && $expected === $actual;
        report($label, $ok, describe($expected), describe($actual));
    }
}

if (!function_exists('check')) {
    /**
     * Assert a boolean condition, with an optional detail shown on failure.
     *
     * @param string $label
     * @param bool   $ok
     * @param string $detail
     */
    function check(string $label, bool $ok, string $detail = ''): void
    {
        report($label, $ok, 'true', $ok ? 'true' : ('false' . ($detail !== '' ? " ($detail)" : '')));
    }
}

if (!function_exists('all_values_string')) {
    /**
     * True when every value in an assoc row is a string or null, which is what
     * the legacy query path always produced.
     *
     * @param array $row
     *
     * @return bool
     */
    function all_values_string(array $row): bool
    {
        foreach ($row as $v) {
            if ($v !== null && !is_string($v)) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('all_rows_string')) {
    /**
     * all_values_string() across a list of rows. Empty list passes.
     *
     * @param array $rows
     *
     * @return bool
     */
    function all_rows_string(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!is_array($row) || !all_values_string($row)) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('harness_section')) {
    /**
     * Print a section header.
     *
     * @param string $title
     */
    function harness_section(string $title): void
    {
        echo "\n== $title ==\n";
    }
}

if (!function_exists('harness_reset_container')) {
    /**
     * Make a fresh site-wide container with core's services in it, so a section starts with no
     * listeners or fakes left by the one before. Returns the container it replaced.
     */
    function harness_reset_container(): \mindstellar\container\Container
    {
        $fresh = new \mindstellar\container\Container();
        \mindstellar\boot\CoreServices::register($fresh);

        return \mindstellar\container\Container::use($fresh);
    }
}

if (!function_exists('harness_method_signature')) {
    /**
     * Build a stable, comparable signature string for one public method.
     *
     * Pins invariant C2: a converted model must not add, remove, rename or
     * re-type any method a caller or plugin could be relying on. The rendered
     * form covers visibility, static-ness, parameter names, type hints,
     * by-reference, variadics, optionality and the return type.
     *
     * @param string $class
     * @param string $method
     *
     * @return string Signature, or a marker string when the method is absent
     */
    function harness_method_signature(string $class, string $method): string
    {
        if (!class_exists($class)) {
            return "MISSING CLASS $class";
        }
        if (!method_exists($class, $method)) {
            return "MISSING METHOD $class::$method";
        }

        $r     = new ReflectionMethod($class, $method);
        $parts = array();
        foreach ($r->getParameters() as $p) {
            $t = $p->hasType() ? ((string)$p->getType() . ' ') : '';
            $s = $t
                . ($p->isPassedByReference() ? '&' : '')
                . ($p->isVariadic() ? '...' : '')
                . '$' . $p->getName();
            if ($p->isDefaultValueAvailable()) {
                $d = $p->getDefaultValue();
                $s .= ' = ' . (is_array($d) ? 'array' : var_export($d, true));
            } elseif ($p->isOptional()) {
                $s .= ' = <optional>';
            }
            $parts[] = $s;
        }

        $vis = $r->isPublic() ? 'public' : ($r->isProtected() ? 'protected' : 'private');
        $ret = $r->hasReturnType() ? (': ' . (string)$r->getReturnType()) : '';

        return $vis . ($r->isStatic() ? ' static' : '') . ' ' . $method
            . '(' . implode(', ', $parts) . ')' . $ret;
    }
}

if (!function_exists('harness_public_method_map')) {
    /**
     * Signature map of every public method a class exposes, sorted by name.
     * Pins the whole surface at once rather than method by method.
     *
     * @param string $class
     *
     * @return array<string,string>
     */
    function harness_public_method_map(string $class): array
    {
        if (!class_exists($class)) {
            return array('MISSING CLASS' => $class);
        }

        $map = array();
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            $map[$m->getName()] = harness_method_signature($class, $m->getName());
        }
        ksort($map);

        return $map;
    }
}

if (!function_exists('harness_method_source')) {
    /**
     * The source of one method or function in a PHP file, from `function` to its closing
     * brace; '' when there is none. Lets a test read one method instead of a span of text.
     */
    function harness_method_source(string $file, string $method): string
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $count  = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j] ?? null) || $tokens[$j][1] !== $method) {
                continue;
            }
            $out   = '';
            $depth = 0;
            for ($k = $i; $k < $count; $k++) {
                $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                $out .= $text;
                if ($text === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return $out;
                    }
                }
            }
        }

        return '';
    }
}

if (!function_exists('harness_code_only')) {
    /**
     * PHP source without its comments, line numbers kept, so a scan matches code only.
     */
    function harness_code_only(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
                $code .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}

if (!function_exists('harness_class_files')) {
    /**
     * Every PHP file under a folder of the repository, sorted, as relative path => source.
     *
     * @param string|null                  $dir    a folder relative to the repository root; null scans both class trees
     * @param (callable(string): bool)|null $filter keeps a relative path when it returns true
     *
     * @return array<string,string>
     */
    function harness_class_files(?string $dir = null, ?callable $filter = null): array
    {
        $root  = dirname(__DIR__, 2) . '/';
        $files = array();
        foreach ($dir === null ? array('oc-includes/osclass/classes', 'oc-includes/classes') : array($dir) as $tree) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $tree, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $path = substr($file->getPathname(), strlen($root));
                if ($file->getExtension() === 'php' && ($filter === null || $filter($path))) {
                    $files[$path] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($files);

        return $files;
    }
}

if (!function_exists('harness_shrink_only')) {
    /**
     * Compare what a scan found with the list kept in a fixture file: nothing may be added,
     * and anything that went away must be taken off the list. With --write, save the list
     * instead. A list of names, or name => count where a count may only go down.
     *
     * @param array<int|string,string|int> $found
     */
    function harness_shrink_only(string $fixture, array $found, string $what): void
    {
        $counted = $found !== array() && array_keys($found) !== range(0, count($found) - 1);
        if (in_array('--write', $GLOBALS['argv'] ?? array(), true)) {
            $lines = $counted ? array_map(static fn ($k, $v): string => "$k $v", array_keys($found), $found) : $found;
            file_put_contents($fixture, implode("\n", $lines) . "\n");
            echo 'Wrote ' . count($found) . " entries to $fixture.\n";
            $GLOBALS['harnessDone'] = true;
            exit(0);
        }
        if (!is_file($fixture)) {
            check("the list $fixture exists (run with --write)", false);

            return;
        }
        $listed = array();
        foreach (array_filter(array_map('trim', file($fixture))) as $line) {
            if (preg_match('/^(\S+) (\d+)$/', $line, $m) === 1) {
                $listed[$m[1]] = (int) $m[2];
            } else {
                $listed[$line] = 1;
            }
        }
        $now   = $counted ? $found : array_fill_keys($found, 1);
        $grown = array();
        $gone  = array();
        foreach ($now as $name => $count) {
            if ($count > ($listed[$name] ?? 0)) {
                $grown[] = $counted ? "$name: $count, listed " . ($listed[$name] ?? 0) : (string) $name;
            }
        }
        foreach ($listed as $name => $count) {
            if (($now[$name] ?? 0) < $count) {
                $gone[] = $counted ? "$name: " . ($now[$name] ?? 0) . ", listed $count" : (string) $name;
            }
        }
        pin("no new $what", array(), $grown);
        pin("the list names nothing that is gone (run --write)", array(), $gone);
    }
}

if (!function_exists('harness_action_source')) {
    /**
     * The source of the method a controller's ACTIONS map gives an action; '' when the map
     * does not name it.
     */
    function harness_action_source(string $file, string $action): string
    {
        $source = (string) file_get_contents($file);
        if (!preg_match('/const ACTIONS = array\((.*?)\);/s', $source, $map)
            || !preg_match("/'" . preg_quote($action, '/') . "'\\s*=>\\s*'(\\w+)'/", $map[1], $method)
        ) {
            return '';
        }

        return harness_method_source($file, $method[1]);
    }
}

if (!function_exists('harness_questions')) {
    /**
     * Read the session's cumulative statement counter off the singleton handle.
     *
     * @return int
     */
    function harness_questions(): int
    {
        $db  = DBConnectionClass::newInstance()->getOsclassDb();
        $res = $db->query("SHOW SESSION STATUS LIKE 'Questions'");
        if (!$res) {
            return -1;
        }
        $row = $res->fetch_assoc();
        $res->free();

        return (int)($row['Value'] ?? -1);
    }
}

if (!function_exists('harness_sql_mode')) {
    /**
     * Read the effective session sql_mode off the singleton handle.
     *
     * @return string[] Uppercase mode names, empty when the probe fails
     */
    function harness_sql_mode(): array
    {
        $db  = DBConnectionClass::newInstance()->getOsclassDb();
        $res = $db->query('SELECT @@SESSION.sql_mode AS m');
        if (!$res) {
            return array();
        }
        $row = $res->fetch_assoc();
        $res->free();
        $raw = (string)($row['m'] ?? '');

        return $raw === '' ? array() : array_map('strtoupper', explode(',', $raw));
    }
}

if (!function_exists('harness_strict_writes')) {
    /**
     * Whether the connection rejects out-of-range and mistyped writes instead of
     * coercing them. Several models are pinned twice because the two outcomes are
     * both real: which one a site gets depends on OSC_DB_STRICT_MODE.
     *
     * @return bool
     */
    function harness_strict_writes(): bool
    {
        $modes = harness_sql_mode();

        return in_array('STRICT_TRANS_TABLES', $modes, true)
            || in_array('STRICT_ALL_TABLES', $modes, true)
            || in_array('TRADITIONAL', $modes, true);
    }
}

if (!function_exists('harness_query_count')) {
    /**
     * Count the statements $fn sends to the server.
     *
     * Reads SHOW SESSION STATUS 'Questions' either side of the callable on the
     * singleton connection, so it needs no instrumentation in production code
     * and counts both legacy and parameterized queries — they share one handle.
     * The probe's own cost is measured at call time and subtracted, rather than
     * assumed.
     *
     * Counts ARE comparable across a conversion: MySQL's Questions counter
     * excludes COM_STMT_PREPARE, so a prepared statement contributes exactly one
     * (the execute), the same as a legacy query(). tests/unit/database/db-typed-rows.php pins
     * this. An N+1 assertion may therefore pin an absolute count, not merely a
     * growth rate — though harness_assert_no_n_plus_1() is still the more robust
     * form, since it cannot be fooled by a fixture that happens to have one row.
     *
     * @param callable $fn
     *
     * @return int Statements attributable to $fn, or -1 if the probe failed
     */
    function harness_query_count(callable $fn): int
    {
        $a = harness_questions();
        $b = harness_questions();
        if ($a < 0 || $b < 0) {
            return -1;
        }
        $overhead = $b - $a;

        $before = harness_questions();
        $fn();
        $after = harness_questions();
        if ($before < 0 || $after < 0) {
            return -1;
        }

        return ($after - $before) - $overhead;
    }
}

if (!function_exists('harness_assert_no_n_plus_1')) {
    /**
     * Assert that a callable's query count does not grow with the row count.
     *
     * $run receives the fixture size and must exercise the code path over
     * exactly that many rows. Two sizes are measured; a batched implementation
     * costs the same for both, an N+1 costs roughly (large - small) more.
     *
     * @param string   $label
     * @param callable $run   fn(int $n): void
     * @param int      $small
     * @param int      $large
     */
    function harness_assert_no_n_plus_1(string $label, callable $run, int $small = 2, int $large = 8): void
    {
        $qSmall = harness_query_count(static function () use ($run, $small) {
            $run($small);
        });
        $qLarge = harness_query_count(static function () use ($run, $large) {
            $run($large);
        });

        report(
            $label,
            $qSmall >= 0 && $qLarge >= 0 && $qSmall === $qLarge,
            "same count at n=$small and n=$large",
            "n=$small -> $qSmall queries, n=$large -> $qLarge queries"
        );
    }
}

if (!function_exists('harness_zone_off_db_date')) {
    /**
     * Move PHP to a zone whose date today differs from the database's, so a write
     * that used the database clock lands on the wrong day. Returns the old zone.
     */
    function harness_zone_off_db_date(mysqli $db): string
    {
        $old    = date_default_timezone_get();
        $dbDate = $db->query('SELECT CURDATE() AS d')->fetch_assoc()['d'];
        foreach (array('Pacific/Kiritimati', 'Pacific/Pago_Pago') as $zone) {
            date_default_timezone_set($zone);
            if (date('Y-m-d') !== $dbDate) {
                break;
            }
        }

        return $old;
    }
}

if (!function_exists('harness_result')) {
    /**
     * Print the tally. Returns the process exit code.
     *
     * @return int
     */
    function harness_result(): int
    {
        $GLOBALS['harnessDone'] = true;
        echo "\n----------------------------------------\n";
        echo "RESULT: {$GLOBALS['okCount']} passed, {$GLOBALS['failCount']} failed\n";
        if ($GLOBALS['failCount'] > 0) {
            foreach ($GLOBALS['failLabels'] as $l) {
                echo "  FAILED: $l\n";
            }
        }

        return $GLOBALS['failCount'] === 0 ? 0 : 1;
    }

    // Product code can end the process with exit and code 0, which would look like a pass.
    $GLOBALS['harnessDone'] = false;
    register_shutdown_function(static function (int $owner): void {
        // Registered now so it runs last: a test may report from a shutdown function, and exit() skips the rest.
        register_shutdown_function(static function () use ($owner): void {
            if (!$GLOBALS['harnessDone'] && getmypid() === $owner && $GLOBALS['okCount'] + $GLOBALS['failCount'] > 0) {
                echo "\nFAIL  the test stopped before harness_result()\n";
                exit(1);
            }
        });
    }, getmypid());
}

if (!function_exists('test_browser')) {
    /**
     * A Chrome or Chromium binary this machine has ($CHROME first), or '' when it has none.
     */
    function test_browser(): string
    {
        if (!function_exists('shell_exec')) {
            return '';
        }
        foreach (array((string) getenv('CHROME'), '/opt/google/chrome/chrome', 'google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser') as $c) {
            if ($c === '') {
                continue;
            }
            if (strpos($c, '/') !== false) {
                if (is_executable($c)) {
                    return $c;
                }
                continue;
            }
            $found = trim((string) shell_exec('command -v ' . escapeshellarg($c) . ' 2>/dev/null'));
            if ($found !== '' && is_executable($found)) {
                return $found;
            }
        }

        return '';
    }
}

if (!function_exists('test_puppeteer')) {
    /**
     * The puppeteer-core folder that npm ci installs (a devDependency), or PUPPETEER_CORE when
     * set. Empty when it or node is missing.
     */
    function test_puppeteer(): string
    {
        $pc = (string) getenv('PUPPETEER_CORE');
        if ($pc === '') {
            $pc = ABS_PATH . 'node_modules/puppeteer-core';
        }
        if (!is_file($pc . '/lib/puppeteer/puppeteer-core.js') || !function_exists('shell_exec')) {
            return '';
        }

        return trim((string) shell_exec('command -v node 2>/dev/null')) === '' ? '' : $pc;
    }
}

if (!function_exists('html_of')) {
    /** What a callable echoes. */
    function html_of(callable $fn): string
    {
        ob_start();
        $fn();

        return (string) ob_get_clean();
    }
}

if (!function_exists('squeeze')) {
    /** Markup with runs of whitespace closed up, so a test can compare it. */
    function squeeze(string $html): string
    {
        $html = (string) preg_replace('/\s+/', ' ', $html);

        return trim((string) preg_replace(array('/>\s+/', '/\s+</'), array('>', '<'), $html));
    }
}

if (!function_exists('test_script')) {
    /**
     * Runs tests/js/<name>.test.mjs and pins that it exits 0, printing its output when it does not.
     * Without node it prints a skip line, and fails when CI is set.
     */
    function test_script(string $name, ?string $label = null): void
    {
        $label ??= "$name passes";
        $node  = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            if ((string) getenv('CI') !== '') {
                check("node is available for $name", false, 'install node');
            }
            echo "  (skipped: no node for $name)\n";

            return;
        }
        $out = array();
        exec(escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__) . '/js/' . $name . '.test.mjs') . ' 2>&1', $out, $code);
        pin($label, 0, $code);
        if ($code !== 0) {
            echo implode("\n", $out) . "\n";
        }
    }
}

/* file end: ./tests/lib/harness.php */
