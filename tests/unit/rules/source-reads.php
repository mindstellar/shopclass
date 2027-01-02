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
 * Every test that reads core files as text is on tests/fixtures/source-reads.txt: a rule with a
 * row in tests/README.md ("Tests that read source code"), a test whose every read states where
 * it runs (`// Runs:`, which a reviewer checks), or a todo whose count of reads may only shrink.
 * DB-free.  Usage: php tests/unit/rules/source-reads.php [--write]   (--write only lowers or drops todo lines)
 */

require_once __DIR__ . '/../../lib/harness.php';

const READS_FIXTURE = __DIR__ . '/../../fixtures/source-reads.txt';
const READS_README  = __DIR__ . '/../../README.md';

/** PHP calls that read a file or a folder, in lower case. */
const READ_CALLS = array('file_get_contents', 'file', 'md5_file', 'fopen', 'php_strip_whitespace', 'highlight_file', 'shell_exec', 'exec', 'passthru', 'system', 'proc_open', 'popen', 'harness_class_files', 'harness_method_source', 'harness_action_source', 'harness_code_only', 'token_get_all', 'tokenize', 'glob', 'recursivedirectoryiterator', 'splfileobject');

/** The calls among them that start a command, and the commands that read a file. A command that runs PHP, node or Chrome runs the code. */
const READ_SHELL_CALLS = array('shell_exec', 'exec', 'passthru', 'system', 'proc_open', 'popen');
const READ_SHELL_TOOLS = '~\\b(grep|cat|sed|awk|head|tail|find|wc|diff|strings)\\s~';

/** The reads among them that are classes, made with `new`. */
const READ_CLASSES = array('recursivedirectoryiterator', 'splfileobject');

/** Node calls that read a file, or hand one to the browser. */
const READ_SCRIPT_CALLS = '~\b(readFileSync|addScriptTag)\s*\(~';

/** Files of tests/lib that theme and plugin repos load, and the boot; they are not tests. */
const READS_NOT_TESTS = array('harness.php', 'scratchdb.php', 'stubs.php', 'api-admin-kit.php', 'action-standins.php', 'boot.php');

/** An argument that names core. */
const READS_CORE = '~getFileName|ABS_PATH|LIB_PATH|oc-includes|oc-admin|oc-content|index\.php|config-sample\.php|\.github|\.docker|docs/|dirname\s*\(\s*__DIR__\s*,\s*[3-9]\s*\)|dirname\s*\(\s*dirname\s*\(\s*dirname\s*\(|__DIR__\s*\.\s*[\'"]/\.\./\.\./\.\.~';

/** An argument that names a temporary folder, a web address, a fixture, or a file the site writes, which do not count. */
const READS_NOT_CORE = '~sys_get_temp_dir|test_temp_dir|tempnam|tmpdir|mkdtemp|https?://|fixtures/|\.log\b|oc-content/(uploads|downloads)|\.maintenance~i';

/**
 * What one file holds: what its variables, constants and functions are set to, its reads, and the
 * files of tests/lib it names.
 *
 * @param list<string> $libs the file names in tests/lib
 *
 * @return array{values: array<string,string>, calls: list<array{args:string, call:string, marked:bool, line:int}>, libs: list<string>}
 */
function reads_parse(string $path, string $source, array $libs = array()): array
{
    preg_match_all('~([\w.-]+\.(?:php|mjs|js))[\'"]~', $source, $named);
    $parsed = array('values' => array(), 'calls' => array(), 'libs' => array_values(array_intersect($libs, $named[1])));
    if (!str_ends_with($path, '.php')) {
        return reads_parse_script($source) + $parsed;
    }
    if (!str_starts_with($path, 'tests/lib/') && preg_match('~\b(' . implode('|', READ_CALLS) . '|readFileSync|addScriptTag)\s*\(~i', $source) !== 1) {
        return $parsed;
    }
    $all    = PhpToken::tokenize($source);
    $tokens = array_values(array_filter($all, static fn (PhpToken $t): bool => !$t->is(array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG))));
    $parsed['values'] = reads_values($tokens);
    foreach ($tokens as $i => $token) {
        if (!$token->is(array(T_STRING, T_NAME_FULLY_QUALIFIED)) || ($tokens[$i + 1]->text ?? '') !== '(') {
            continue;
        }
        $name = strtolower(ltrim($token->text, '\\'));
        $prev = $tokens[$i - 1]->text ?? '';
        if (in_array($name, READ_CALLS, true)
            && !in_array($prev, array('->', '?->', 'function', 'const'), true)
            && ($prev === '::') === ($name === 'tokenize')
            && ($prev === 'new') === in_array($name, READ_CLASSES, true)
        ) {
            $parsed['calls'][] = array('args' => reads_until_close($tokens, $i + 1), 'call' => $name, 'marked' => reads_marked_php($all, $tokens, $i), 'line' => $token->line);
        }
    }
    foreach ($all as $i => $token) {
        if ($token->is(T_START_HEREDOC)) {
            $script = '';
            for ($end = $i + 1; isset($all[$end]) && !$all[$end]->is(T_END_HEREDOC); $end++) {
                $script .= $all[$end]->text;
            }
            $inner            = reads_parse_script($script);
            $parsed['calls']  = array_merge($parsed['calls'], $inner['calls']);
            $parsed['values'] = array_merge($inner['values'], $parsed['values']);
        }
    }

    return $parsed;
}

/**
 * The same for a node script: its constants, and each readFileSync() or addScriptTag() with
 * whether a `// Runs:` note is in its statement or on its line.
 *
 * @return array{values: array<string,string>, calls: list<array{args:string, call:string, marked:bool, line:int}>}
 */
function reads_parse_script(string $script): array
{
    $parsed = array('values' => array(), 'calls' => array());
    if (preg_match_all(READ_SCRIPT_CALLS, $script, $calls, PREG_OFFSET_CAPTURE) === 0) {
        return $parsed;
    }
    if (preg_match_all('~\b(?:const|let|var)\s+(\w+)\s*=\s*([^;]+);~', $script, $sets, PREG_SET_ORDER) > 0) {
        foreach ($sets as $set) {
            $parsed['values'][$set[1]] = ($parsed['values'][$set[1]] ?? '') . ' ' . $set[2];
        }
    }
    foreach ($calls[0] as [$call, $at]) {
        $depth = 0;
        for ($end = $at + strlen($call) - 1; $end < strlen($script); $end++) {
            $depth += array('(' => 1, ')' => -1)[$script[$end]] ?? 0;
            if ($depth === 0) {
                break;
            }
        }
        $before = substr($script, 0, $at);
        $start  = (int) max(strrpos($before, ';'), strrpos($before, '{'), strrpos($before, '}'));
        $close  = strpos($script, "\n", $end);
        $parsed['calls'][] = array(
            'args'   => substr($script, $at, $end - $at + 1),
            'call'   => 'script',
            'marked' => str_contains(substr($script, $start, ($close === false ? strlen($script) : $close) - $start), 'Runs:'),
            'line'   => substr_count($before, "\n") + 1,
        );
    }

    return $parsed;
}

/**
 * What each variable, constant and function of a PHP file is set to, as source text: `$a = ...`,
 * `foreach (... as $a)`, `const A = ...`, `define('A', ...)`, what `function a()` returns, and
 * what its calls pass to each parameter.
 *
 * @param list<PhpToken> $tokens
 *
 * @return array<string,string>
 */
function reads_values(array $tokens): array
{
    $values   = array();
    $params   = array();
    $function = '';
    $add      = static function (string $name, string $text) use (&$values): void {
        $values[$name] = ($values[$name] ?? '') . ' ' . $text;
    };
    foreach ($tokens as $i => $token) {
        $next = $tokens[$i + 1]->text ?? '';
        if ($token->is(T_VARIABLE) && in_array($next, array('=', '.=', '??='), true)) {
            $add($token->text, reads_until_end($tokens, $i + 2));
            $fn = ($tokens[$i + 2]->text ?? '') === 'static' ? $i + 3 : $i + 2;
            if (isset($tokens[$fn]) && $tokens[$fn]->is(array(T_FUNCTION, T_FN))) {
                $params[$token->text] = array_map(static fn (string $arg): string => (string) strstr(trim($arg) . ' ', '$'), reads_arguments($tokens, $fn + 1));
            }
        } elseif ($token->is(T_CONST) && ($tokens[$i + 2]->text ?? '') === '=') {
            $add($next, reads_until_end($tokens, $i + 3));
        } elseif ($token->text === 'define' && $next === '(') {
            $add(trim($tokens[$i + 2]->text, '\'"'), reads_until_end($tokens, $i + 4));
        } elseif ($token->is(T_FUNCTION) && $tokens[$i + 1]->is(T_STRING)) {
            $function          = $next;
            $params[$function] = array_map(static fn (string $arg): string => (string) strstr(trim($arg) . ' ', '$'), reads_arguments($tokens, $i + 2));
        } elseif ($token->is(T_RETURN) && $function !== '') {
            $add($function, reads_until_end($tokens, $i + 1));
        } elseif ($token->is(T_FOREACH)) {
            $list = '';
            for ($j = $i + 2; isset($tokens[$j]) && !$tokens[$j]->is(T_AS); $j++) {
                $list .= $tokens[$j]->text . ' ';
            }
            for (; isset($tokens[$j]) && $tokens[$j]->text !== ')'; $j++) {
                if ($tokens[$j]->is(T_VARIABLE)) {
                    $add($tokens[$j]->text, $list);
                }
            }
        }
    }
    foreach ($tokens as $i => $token) {
        if (isset($params[$token->text]) && ($tokens[$i + 1]->text ?? '') === '(' && !$tokens[$i - 1]->is(T_FUNCTION)) {
            foreach (reads_arguments($tokens, $i + 1) as $n => $arg) {
                $param = strtok($params[$token->text][$n] ?? '', ' =');
                if ($param !== false && $param !== '') {
                    $add($param, $arg);
                }
            }
        }
    }

    return $values;
}

/**
 * The arguments of the call or the parameters of the function whose ( is at $i, as source text.
 *
 * @param list<PhpToken> $tokens
 *
 * @return list<string>
 */
function reads_arguments(array $tokens, int $i): array
{
    $args  = array('');
    $depth = 0;
    for (; isset($tokens[$i]); $i++) {
        $depth += array('(' => 1, '[' => 1, '{' => 1, ')' => -1, ']' => -1, '}' => -1)[$tokens[$i]->text] ?? 0;
        if ($depth === 0) {
            break;
        }
        if ($depth === 1 && $tokens[$i]->text === ',') {
            $args[] = '';
        } elseif ($depth > 1 || $tokens[$i]->text !== '(') {
            $args[count($args) - 1] .= $tokens[$i]->text . ' ';
        }
    }

    return $args === array('') ? array() : $args;
}

/**
 * The text from the ( at $i to the ) that closes it.
 *
 * @param list<PhpToken> $tokens
 */
function reads_until_close(array $tokens, int $i): string
{
    $text  = '';
    $depth = 0;
    for (; isset($tokens[$i]); $i++) {
        $depth += array('(' => 1, '[' => 1, ')' => -1, ']' => -1)[$tokens[$i]->text] ?? 0;
        $text  .= $tokens[$i]->text . ' ';
        if ($depth === 0) {
            break;
        }
    }

    return $text;
}

/**
 * The text of an expression from $i to its end: a ; or a , outside brackets, or a bracket it did not open.
 *
 * @param list<PhpToken> $tokens
 */
function reads_until_end(array $tokens, int $i): string
{
    $text  = '';
    $depth = 0;
    for (; isset($tokens[$i]); $i++) {
        $depth += array('(' => 1, '[' => 1, '{' => 1, ')' => -1, ']' => -1, '}' => -1)[$tokens[$i]->text] ?? 0;
        if ($depth < 0 || ($depth === 0 && in_array($tokens[$i]->text, array(';', ','), true))) {
            break;
        }
        $text .= $tokens[$i]->text . ' ';
    }

    return $text;
}

/**
 * Whether a read in PHP has a `// Runs:` comment on its line, or in its statement above it.
 *
 * @param list<PhpToken> $all
 * @param list<PhpToken> $tokens the same without comments and whitespace
 */
function reads_marked_php(array $all, array $tokens, int $i): bool
{
    $line = $tokens[$i]->line;
    for ($j = $i - 1; $j >= 0 && !in_array($tokens[$j]->text, array(';', '{', '}'), true); $j--) {
    }
    $from = $j >= 0 ? $tokens[$j]->line : 0;
    foreach ($all as $token) {
        if ($token->is(array(T_COMMENT, T_DOC_COMMENT)) && str_contains($token->text, 'Runs:')
            && ($token->line === $line || ($token->line >= $from && $token->line < $line))
        ) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the arguments of a read reach core, with what the file's names are set to put in, three
 * levels deep for core and five for a temporary folder, which a test site is built in.
 * harness_class_files() with no folder reads the class trees.
 *
 * @param array<string,string> $values
 */
function reads_core(array $call, array $values): bool
{
    if ($call['call'] === 'harness_class_files' && preg_match('~^\(\s*(null\s*)?[,)]~', $call['args']) === 1) {
        return true;
    }
    $text = $call['args'];
    $seen = array();
    $core = '';
    for ($level = 0; $level < 5; $level++) {
        $core = $level === 3 ? $text : $core;
        preg_match_all('~\$?\b\w+\b~', (string) preg_replace('~\'[^\']*\'|"[^"]*"~', '', $text), $names);
        foreach (array_diff(array_unique($names[0]), $seen) as $name) {
            $seen[] = $name;
            $text  .= ' ' . ($values[$name] ?? '');
        }
    }

    if (in_array($call['call'], READ_SHELL_CALLS, true) && preg_match(READ_SHELL_TOOLS, $text) !== 1) {
        return false;
    }

    return preg_match(READS_CORE, $core) === 1 && preg_match(READS_NOT_CORE, $text) !== 1;
}

/**
 * The reads of core in each test file, also those of the tests/lib files it loads.
 *
 * @param array<string,string> $files path => source; tests/lib files are not counted on their own
 *
 * @return array<string,array{reads:int, unmarked:int}> the tests with at least one read
 */
function reads_found(array $files): array
{
    $libs = array();
    foreach (array_keys($files) as $path) {
        if (str_starts_with($path, 'tests/lib/')) {
            $libs[basename($path)] = $path;
        }
    }
    $parsed = array();
    foreach ($files as $path => $source) {
        $parsed[$path] = reads_parse($path, $source, array_keys($libs));
    }
    $found = array();
    foreach ($parsed as $path => $one) {
        if (str_starts_with($path, 'tests/lib/')) {
            continue;
        }
        $loaded = array($path);
        for ($i = 0; isset($loaded[$i]); $i++) {
            foreach ($parsed[$loaded[$i]]['libs'] as $lib) {
                if (!in_array($libs[$lib], $loaded, true)) {
                    $loaded[] = $libs[$lib];
                }
            }
        }
        $values = array_merge(...array_map(static fn (string $p): array => $parsed[$p]['values'], array_reverse($loaded)));
        $count  = array('reads' => 0, 'unmarked' => 0);
        foreach ($loaded as $file) {
            foreach ($parsed[$file]['calls'] as $call) {
                if (reads_core($call, $file === $path ? $values : $parsed[$file]['values'])) {
                    $count['reads']++;
                    $count['unmarked'] += $call['marked'] ? 0 : 1;
                }
            }
        }
        if ($count['reads'] > 0) {
            $found[$path] = $count;
        }
    }
    ksort($found);

    return $found;
}

/**
 * The test files of tests/README.md's table "Tests that read source code", as tests/... paths.
 *
 * @return list<string>
 */
function reads_rule_rows(string $readme): array
{
    $section = preg_match('~^## Tests that read source code\n(.*?)(?=^## |\z)~ms', $readme, $m) === 1 ? $m[1] : '';
    preg_match_all('~^\|\s*`([^`]+)`~m', $section, $rows);

    return array_map(static fn (string $path): string => 'tests/' . $path, $rows[1]);
}

/**
 * What the list should say of each test that reads core: rule when the README names it, runs
 * when every read is marked, else todo with its count.
 *
 * @param array<string,array{reads:int, unmarked:int}> $found
 * @param list<string>                                  $rules
 *
 * @return array<string,string> path => kind
 */
function reads_kinds(array $found, array $rules): array
{
    $kinds = array();
    foreach ($found as $path => $one) {
        $kinds[$path] = match (true) {
            in_array($path, $rules, true) => 'rule',
            $one['unmarked'] === 0        => 'runs',
            default                       => 'todo ' . $one['reads'],
        };
    }
    ksort($kinds);

    return $kinds;
}

/**
 * Where the scan and the list disagree, one line each.
 *
 * @param array<string,array{reads:int, unmarked:int}> $found
 * @param array<string,string>                         $listed path => kind
 * @param list<string>                                 $rules
 *
 * @return list<string>
 */
function reads_problems(array $found, array $listed, array $rules): array
{
    $problems = array();
    foreach ($found as $path => $one) {
        $kind = $listed[$path] ?? '';
        if ($kind === '') {
            $problems[] = "$path reads core and is not on the list: run what it reads, or make it a rule";
        } elseif ($kind === 'rule' && !in_array($path, $rules, true)) {
            $problems[] = "$path is a rule without a row in the README table";
        } elseif ($kind === 'runs' && $one['unmarked'] > 0) {
            $problems[] = "$path has {$one['unmarked']} read(s) without a // Runs: note";
        } elseif (preg_match('~^todo (\d+)$~', $kind, $m) === 1 && $one['reads'] > (int) $m[1]) {
            $problems[] = "$path has {$one['reads']} reads, listed $m[1]";
        }
    }
    foreach ($listed as $path => $kind) {
        if (!isset($found[$path])) {
            $problems[] = "$path reads no core any more: run --write";
        }
    }
    foreach ($rules as $path) {
        if (($listed[$path] ?? '') !== 'rule') {
            $problems[] = "the README row $path is not a rule on the list";
        }
    }

    return $problems;
}

/**
 * The todo lines --write would add or raise: a todo may only shrink or go.
 *
 * @param array<string,string> $kinds  path => kind, from the scan
 * @param array<string,string> $listed path => kind, from the list
 *
 * @return list<string>
 */
function reads_grown(array $kinds, array $listed): array
{
    $grown = array();
    foreach ($kinds as $path => $kind) {
        if (preg_match('~^todo (\d+)$~', $kind, $now) !== 1) {
            continue;
        }
        if (preg_match('~^todo (\d+)$~', $listed[$path] ?? '', $was) !== 1 || (int) $now[1] > (int) $was[1]) {
            $grown[] = "$path would be $kind, listed " . ($listed[$path] ?? 'not at all') . ': run what it reads, or make it a rule';
        }
    }

    return $grown;
}

$scan = static fn (string $code, string $path = 'x.php'): array => reads_found(array($path => $code))[$path] ?? array('reads' => 0, 'unmarked' => 0);

harness_section('What counts as a read of core');
pin('a read of a core file', array('reads' => 1, 'unmarked' => 1), $scan('<?php $s = file_get_contents(ABS_PATH . "oc-includes/osclass/helpers/hUtils.php");'));
pin('a read through a variable', 1, $scan('<?php $root = dirname(__DIR__, 3); $s = file_get_contents($root . "/x.php");')['reads']);
pin('a read through a constant', 1, $scan('<?php const VIEW = __DIR__ . "/../../../oc-admin/x.php"; $s = file(VIEW);')['reads']);
pin('a read through a parameter of a function of the test', 1, $scan('<?php function body(string $path, $x = 1) { return file_get_contents($path); } body(ABS_PATH . "oc-admin/x.php");')['reads']);
pin('a read through a function of the test', 1, $scan('<?php function view(): string { return dirname(__DIR__, 3) . "/oc-admin"; } $s = file_get_contents(view() . "/x.php");')['reads']);
pin('a glob and a folder walk of core', 2, $scan('<?php foreach (glob(LIB_PATH . "*.php") as $f) {} new RecursiveDirectoryIterator(ABS_PATH . "oc-admin");')['reads']);
pin('each file of a loop over core files', 1, $scan('<?php foreach (array("oc-admin/a.php", "oc-admin/b.php") as $f) { $s = file_get_contents($root . $f); }')['reads']);
pin('the class trees, which harness_class_files() reads with no folder named', 2, $scan('<?php $all = harness_class_files(); $some = harness_class_files(null, $filter);')['reads']);
pin('PhpToken::tokenize() of a core file is two reads', 2, $scan('<?php $t = PhpToken::tokenize(file_get_contents(ABS_PATH . "x.php"));')['reads']);
pin('a node script in a heredoc', 1, $scan("<?php \$js = <<<'JS'\nconst root = new URL('../..', import.meta.url);\nconst code = readFileSync(root + 'oc-admin/themes/modern/js/osc.js', 'utf8');\nJS;\n")['reads']);
pin('a node test, also a core script handed to the browser', 2, $scan("import { readFileSync } from 'node:fs';\nconst src = readFileSync(new URL('../../oc-admin/themes/modern/js/osc.js', import.meta.url), 'utf8');\nawait tab.addScriptTag({ path: root + 'oc-admin/themes/modern/js/forms.js' });\n", 'x.test.mjs')['reads']);
pin('a read through a closure of the test', 1, $scan('<?php $read = static fn (string $p): string => file_get_contents($p); $s = $read(LIB_PATH . "x.php");')['reads']);
pin('a stream, a file object and a stripped file', 3, $scan('<?php $s = stream_get_contents(fopen(ABS_PATH . "x.php", "r")); $f = new SplFileObject(ABS_PATH . "x.php"); $t = php_strip_whitespace(LIB_PATH . "x.php");')['reads']);
pin('a shell command over core', 2, $scan('<?php $n = shell_exec("grep -c x " . escapeshellarg(ABS_PATH . "oc-includes/x.php")); exec("grep -rl y " . ABS_PATH . "oc-admin", $out);')['reads']);
pin('not a command that runs PHP', 0, $scan('<?php $out = shell_exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg(ABS_PATH . "oc-cli.php"));')['reads']);
pin('the file of a reflected class', 1, $scan('<?php $m = new ReflectionMethod(Foo::class, "bar"); $lines = file((string) $m->getFileName());')['reads']);
pin('not a temporary file, a fixture, a log or a web address', 0, $scan('<?php $tmp = test_temp_dir("x"); $site = $tmp . "/site"; $a = file_get_contents($site . "/oc-content/x"); $b = file(__DIR__ . "/../../fixtures/oc-admin.txt"); $c = file_get_contents("https://example.test/index.php"); $d = file_get_contents(ABS_PATH . "oc-content/debug.log");')['reads']);
pin('not a file of a temporary site, however many names lead to it', 0, $scan('<?php $base = sys_get_temp_dir() . "/x"; $site = $base . "/site"; $content = $site . "/oc-content"; function dir_of(): string { return $content . "/uploads/b/"; } $s = file_get_contents(dir_of() . "a.zip");')['reads']);
pin('not a file of the tests', 0, $scan('<?php $a = file_get_contents(__DIR__ . "/../../lib/x.js"); $b = harness_class_files("tests");')['reads']);
pin('not a method of the same name or a text that names one', 0, $scan('<?php $x->file(ABS_PATH); Storage::file(ABS_PATH); $s = "file_get_contents(ABS_PATH)";')['reads']);
$lib = array('tests/lib/page.php' => '<?php function page_root(): string { return dirname(__DIR__, 2) . "/oc-admin"; } function page_src(): string { return file_get_contents(page_root() . "/x.php"); }');
pin('a read in a tests/lib file counts for each test that loads it', array('tests/unit/a.php' => array('reads' => 1, 'unmarked' => 1)), reads_found($lib + array('tests/unit/a.php' => '<?php require __DIR__ . "/../../lib/page.php";', 'tests/unit/b.php' => '<?php $x = 1;')));
pin('...and so does a read in the test of a path a function of the lib gives', 2, reads_found($lib + array('tests/unit/a.php' => '<?php require __DIR__ . "/../../lib/page.php"; $s = file(page_root() . "/y.php");'))['tests/unit/a.php']['reads']);

harness_section('The // Runs: note');
pin('on the line', 0, $scan('<?php $code = file_get_contents(ABS_PATH . "oc-includes/x.js"); // Runs: in node below')['unmarked']);
pin('above the statement', 0, $scan("<?php\n// Runs: the whole file in node.\n\$code = file_get_contents(\n    ABS_PATH . 'oc-includes/x.js'\n);")['unmarked']);
pin('not above another statement', 1, $scan("<?php\n// Runs: the whole file in node.\n\$a = 1;\n\$code = file_get_contents(ABS_PATH . 'oc-includes/x.js');")['unmarked']);
pin('in a node test', 0, $scan("const a = 1;\n// Runs: the whole file in the vm.\nconst code = readFileSync(new URL('../../oc-admin/x.js', import.meta.url), 'utf8');\n", 'x.test.mjs')['unmarked']);

harness_section('The list');
$one  = array('reads' => 2, 'unmarked' => 0);
$bare = array('reads' => 2, 'unmarked' => 2);
pin('kinds: rule when the README names it, runs when every read is marked, else todo', array('a.php' => 'rule', 'b.php' => 'runs', 'c.php' => 'todo 2'), reads_kinds(array('c.php' => $bare, 'b.php' => $one, 'a.php' => $bare), array('a.php')));
pin('agree', array(), reads_problems(array('a.php' => $bare, 'b.php' => $one, 'c.php' => $bare), array('a.php' => 'rule', 'b.php' => 'runs', 'c.php' => 'todo 3'), array('a.php')));
pin('a test not on the list', 1, count(reads_problems(array('a.php' => $one), array(), array())));
pin('a rule file not in the README', array('a.php is a rule without a row in the README table'), reads_problems(array('a.php' => $one), array('a.php' => 'rule'), array()));
pin('a README row whose file is not a rule', array('the README row a.php is not a rule on the list'), reads_problems(array('a.php' => $one), array('a.php' => 'runs'), array('a.php')));
pin('a runs file with a read without // Runs:', array('a.php has 2 read(s) without a // Runs: note'), reads_problems(array('a.php' => $bare), array('a.php' => 'runs'), array()));
pin('a todo that grew', array('a.php has 2 reads, listed 1'), reads_problems(array('a.php' => $bare), array('a.php' => 'todo 1'), array()));
pin('a listed file that reads no core any more', array('a.php reads no core any more: run --write'), reads_problems(array(), array('a.php' => 'todo 1'), array()));
pin('--write may lower a todo and drop one', array(), reads_grown(array('a.php' => 'todo 1', 'b.php' => 'runs'), array('a.php' => 'todo 2', 'b.php' => 'todo 1', 'c.php' => 'todo 1')));
pin('...but not raise one or add one', array('a.php would be todo 3, listed todo 2: run what it reads, or make it a rule', 'b.php would be todo 1, listed runs: run what it reads, or make it a rule', 'c.php would be todo 1, listed not at all: run what it reads, or make it a rule'), reads_grown(array('a.php' => 'todo 3', 'b.php' => 'todo 1', 'c.php' => 'todo 1'), array('a.php' => 'todo 2', 'b.php' => 'runs')));
pin('the README table rows', array('tests/unit/rules/a.php', 'tests/models/b.php'), reads_rule_rows("## Tests that read source code\n\n| Test | Holds |\n|---|---|\n| `unit/rules/a.php` | x |\n| `models/b.php` | y |\n\n## Next\n\n| `unit/c.php` | z |\n"));

harness_section('The tests');
// This test reads only test files; its sample sources name core.
$files = harness_class_files('tests', static fn (string $path): bool => preg_match('~^tests/(unit|models)/|^tests/lib/[^/]+$~', $path) === 1 && !in_array(substr($path, 10), READS_NOT_TESTS, true) && $path !== 'tests/unit/rules/source-reads.php');
foreach (array_merge(glob(dirname(__DIR__, 2) . '/js/*.mjs') ?: array(), glob(dirname(__DIR__, 2) . '/lib/*.mjs') ?: array()) as $script) {
    $files['tests/' . basename(dirname($script)) . '/' . basename($script)] = (string) file_get_contents($script);
}
$found = reads_found($files);
$rules = reads_rule_rows((string) file_get_contents(READS_README));
$listed = array();
foreach (is_file(READS_FIXTURE) ? file(READS_FIXTURE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : array() as $line) {
    [$path, $kind] = explode(' ', $line, 2) + array(1 => '');
    $listed[$path] = $kind;
}
if (in_array('--write', $argv, true)) {
    $kinds = reads_kinds($found, $rules);
    $grown = reads_grown($kinds, $listed);
    if ($grown !== array()) {
        echo "Not written: --write only shrinks the todo lines.\n    " . implode("\n    ", $grown) . "\n";
        $GLOBALS['harnessDone'] = true;
        exit(1);
    }
    file_put_contents(READS_FIXTURE, implode('', array_map(static fn (string $path, string $kind): string => "$path $kind\n", array_keys($kinds), $kinds)));
    echo 'Wrote ' . count($kinds) . ' tests to ' . READS_FIXTURE . ".\n";
    $GLOBALS['harnessDone'] = true;
    exit(0);
}
check('the list is there (run --write)', $listed !== array());
check('the scan finds the tests that read core', isset($found['tests/unit/rules/no-core-fakes.php'], $found['tests/js/address-form-js.test.mjs']));
$problems = reads_problems($found, $listed, $rules);
pin('the list matches the tests', array(), $problems);
echo $problems === array() ? '' : '    ' . implode("\n    ", $problems) . "\n";

exit(harness_result());
