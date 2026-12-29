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
 * Pins how the runners find tests (tests/lib/test-files.php): run order by name, each kind of file
 * in the wrong place, a name used twice, picking by name, folder or path, and both runners
 * exiting 2 for a stray file, an unknown name or an empty tree. Also --check refusing a test that
 * could never fail, the run failing a test that printed FAIL and exited 0 or that stopped before its
 * result, and the folders of a killed test going away.
 *
 * DB-free. Usage:  php tests/unit/core/test-files.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/temp-dir.php';
require_once __DIR__ . '/../../lib/test-files.php';

/** A temporary tests/ tree with the given files, each an empty path => content. */
function tf_tree(array $files): string
{
    $root = sys_get_temp_dir() . '/osc_test_files_' . bin2hex(random_bytes(4));
    foreach ($files as $path) {
        @mkdir(dirname($root . '/' . $path), 0777, true);
        file_put_contents($root . '/' . $path, "<?php\n");
    }
    @mkdir($root, 0777, true);

    return $root;
}

/** The problems of a tree that holds a good tree plus one extra file. */
function tf_problems_with(string $extra): array
{
    $root = tf_tree(array('unit/core/a.php', 'models/user/m.php', 'js/x.test.mjs', 'lib/harness.php', 'run-unit.php', $extra));
    $out  = test_files_problems($root);
    test_remove_dir($root);

    return $out;
}

harness_section('order');

$root = tf_tree(array('unit/zeta/alpha.php', 'unit/alpha/zulu.php', 'unit/core/mid.php', 'models/b/one.php', 'models/a/two.php', 'models/c/one-more.php', 'js/p.test.mjs'));
pin('unit tests are sorted by name, not by path', array('alpha', 'mid', 'zulu'), array_keys(test_files($root, 'unit')));
pin('model tests too, by the whole file name: one-more.php comes before one.php', array('one-more', 'one', 'two'), array_keys(test_files($root, 'models')));
pin('a good tree has no problems', array(), test_files_problems($root));
test_remove_dir($root);

harness_section('wrong places');

$unit   = 'tests/unit/<folder>/<name>.php';
$models = 'tests/models/<folder>/<name>.php';
$js     = 'tests/js/<name>.test.mjs';
$wrong  = array(
    'stray.php'              => $unit,
    'other/x.php'            => $unit,
    'unit/loose.php'         => $unit,
    'unit/core/deep/x.php'   => $unit,
    'unit/core/notes.txt'    => $unit,
    'models/loose.php'       => $models,
    'models/user/deep/x.php' => $models,
    'js/helper.mjs'          => $js,
    'js/sub/y.test.mjs'      => $js,
    'x.test.mjs'             => $js,
    'unit/x.test.mjs'        => $js,
    'unit/core/x.test.mjs'   => $js,
    'models/user/x.test.mjs' => $js,
    'lib/x.test.mjs'         => $js,
    'fixtures/x.test.mjs'    => $js,
);
foreach ($wrong as $where => $place) {
    $problems = tf_problems_with($where);
    check("tests/$where is named and told where to go", count($problems) === 1 && str_contains($problems[0], "tests/$where is not in a place for tests") && str_contains($problems[0], "Move it to $place"), implode(' | ', $problems));
}
check('the runners, README, .sh files, lib/ and fixtures/ are fine', tf_problems_with('README.md') === array() && tf_problems_with('run-models.php') === array() && tf_problems_with('schema-drift.php') === array() && tf_problems_with('x.sh') === array() && tf_problems_with('fixtures/data.json') === array());
check('dot files and editor backups are ignored', tf_problems_with('.hidden') === array() && tf_problems_with('unit/core/a.php~') === array() && tf_problems_with('unit/core/.swp') === array());

harness_section('same name twice');

$problems = tf_problems_with('unit/user/a.php');
check('two unit tests of one name', count($problems) === 1 && str_contains($problems[0], 'Two unit tests are named a'));
$problems = tf_problems_with('models/user/a.php');
check('the same name in unit and models is fine', $problems === array());

harness_section('picking');

$root = tf_tree(array('unit/billing/x.php', 'unit/billing/y.php', 'unit/core/z.php', 'unit/core/billing.php', 'models/user/m.php'));
$all   = test_files($root, 'unit');
$other = test_files($root, 'models');
$pick  = test_files_pick($all, array('x'), $other);
pin('a name', array('x'), array_keys($pick['files']));
$pick = test_files_pick($all, array('x.php'), $other);
pin('a name with .php', array('x'), array_keys($pick['files']));
$pick = test_files_pick($all, array($root . '/unit/billing/y.php'), $other);
pin('a path to the file', array('y'), array_keys($pick['files']));
$pick = test_files_pick($all, array('core/'), $other);
pin('a folder with a slash', array('billing', 'z'), array_keys($pick['files']));
$pick = test_files_pick($all, array('core'), $other);
pin('a folder without a slash', array('billing', 'z'), array_keys($pick['files']));
$pick = test_files_pick($all, array('billing'), $other);
pin('a word that is a test and a folder is the test', array('billing'), array_keys($pick['files']));
check('...and says so', count($pick['notes']) === 1 && str_contains($pick['notes'][0], 'use billing/ for all of it'));
$pick = test_files_pick($all, array('billing/'), $other);
pin('billing/ is the folder', array('x', 'y'), array_keys($pick['files']));
check('...with no note', $pick['notes'] === array() && $pick['errors'] === array());
$pick = test_files_pick($all, array('z', 'x', 'z'), $other);
pin('several names, sorted, each once', array('x', 'z'), array_keys($pick['files']));

harness_section('no match');

$pick = test_files_pick($all, array('nothing'), $other);
check('an unknown name is an error that lists the folders', $pick['files'] === array() && count($pick['errors']) === 1 && str_contains($pick['errors'][0], 'No test named nothing') && str_contains($pick['errors'][0], 'billing, core'));
$pick = test_files_pick($all, array('m'), $other);
check('...and says when the other runner has it', str_contains($pick['errors'][0] ?? '', 'The other runner has a test of that name'));
$pick = test_files_pick($all, array('nope/'), $other);
check('an unknown folder is an error', $pick['files'] === array() && str_contains($pick['errors'][0] ?? '', 'No folder nope/'));
test_remove_dir($root);

harness_section('empty tree');

$root = tf_tree(array('run-unit.php'));
pin('an empty tree has no tests', array(), test_files($root, 'unit'));
pin('...and no problems', array(), test_files_problems($root));
test_remove_dir($root);
pin('a missing tree has no tests', array(), test_files('/nonexistent/tests', 'models'));

harness_section('run-unit.php in a copied tree');

$testsRoot = dirname(__DIR__, 2);
$root      = tf_tree(array());
mkdir($root . '/lib');
copy($testsRoot . '/run-unit.php', $root . '/run-unit.php');
copy($testsRoot . '/lib/mode-notes.php', $root . '/lib/mode-notes.php');
copy($testsRoot . '/lib/temp-dir.php', $root . '/lib/temp-dir.php');
copy($testsRoot . '/lib/test-files.php', $root . '/lib/test-files.php');
foreach (array('passes', 'categories-table-ui', 'category-screen', 'category-table') as $name) {
    @mkdir($root . '/unit/core', 0777, true);
    file_put_contents($root . '/unit/core/' . $name . ".php", "<?php\n/**\n * Passes.\n */\n\$fail = 0;\necho \"RESULT: 1 passed, 0 failed\\n\";\nexit(\$fail === 0 ? 0 : 1);\n");
}

/** @return array{int, string} exit code and output of a runner in the copied tree */
function tf_run(string $root, string $args = '', string $runner = 'run-unit.php'): array
{
    $out = array();
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/' . $runner) . ' ' . $args . ' 2>&1', $out, $code);

    return array($code, implode("\n", $out));
}

// A folder of a process that is gone, and one of this process.
exec(escapeshellarg(PHP_BINARY) . ' -r "echo getmypid();"', $gone);
$left = sys_get_temp_dir() . '/osc-test-site-' . $gone[0] . '-' . bin2hex(random_bytes(4));
mkdir($left . '/uploads', 0777, true);
symlink(__DIR__, $left . '/link');
$mine = test_temp_dir('mine');
[$code, $out] = tf_run($root);
pin('the run removes the folder of a killed test, not what it links to or the folder of a running one', array(false, true, true), array(is_dir($left), is_file(__FILE__), is_dir($mine)));
check('a clean tree runs and exits 0', $code === 0 && str_contains($out, '4 files, 4 passed'), "exit $code: $out");
[$code, $out] = tf_run($root, 'passes');
check('one name runs one test', $code === 0 && str_contains($out, '1 files, 1 passed'), "exit $code: $out");
[$code] = tf_run($root, 'nothing');
pin('a name that is not there exits 2', 2, $code);
[$code, $out] = tf_run($root, '--check');
check('--check passes on a clean tree', $code === 0, "exit $code: $out");

$tail = array(
    'no exit at all'                          => array("echo 'PASS  x';\n", false),
    'exit(0)'                                 => array("exit(0);\n", false),
    'exit;'                                   => array("exit;\n", false),
    'exit(1) only'                            => array("exit(1);\n", false),
    'exit with a string'                      => array("exit('done');\n", false),
    'exit(harness_result())'                  => array("exit(harness_result());\n", true),
    'exit($fail === 0 ? 0 : 1)'               => array("exit(\$fail === 0 ? 0 : 1);\n", true),
    'exit(0) beside exit(harness_result())'   => array("if (\$x) {\n    exit(0);\n}\nexit(harness_result());\n", true),
    'an exit only in a comment or a string'   => array("// exit(harness_result());\n\$s = 'exit(harness_result());';\n", false),
);
foreach ($tail as $label => [$code_, $passes]) {
    file_put_contents($root . '/unit/core/exits.php', "<?php\n/**\n * Exits.\n */\n" . $code_);
    [$code, $out] = tf_run($root, '--check');
    check("--check " . ($passes ? 'accepts' : 'refuses') . " $label", $passes ? $code === 0 : ($code === 1 && str_contains($out, 'tests/unit/core/exits.php has no exit()')), "exit $code: $out");
}
unlink($root . '/unit/core/exits.php');

file_put_contents($root . '/unit/core/lies.php', "<?php\n/**\n * Prints FAIL and exits 0.\n */\necho \"FAIL  a check\\n\";\nexit(strlen('x') - 1);\n");
[$code, $out] = tf_run($root);
check('a test that printed FAIL and exited 0 fails the run', $code === 1 && str_contains($out, 'FAIL  lies') && str_contains($out, 'printed FAIL but exited 0'), "exit $code: $out");
[$code, $out] = tf_run($root, 'passes');
pin('...and one that did not is still fine', 0, $code);
unlink($root . '/unit/core/lies.php');

file_put_contents($root . '/unit/core/stops.php', "<?php\n/**\n * Stops half way.\n */\necho \"PASS  a check\\n\";\nexit(strlen('x') - 1);\n");
[$code, $out] = tf_run($root);
check('a test that exited 0 without its result line fails the run', $code === 1 && str_contains($out, 'FAIL  stops') && str_contains($out, 'without a RESULT line'), "exit $code: $out");
unlink($root . '/unit/core/stops.php');

foreach (array('' => array(1, 'checked nothing'), 'SKIP  no tool' => array(0, '1 skipped')) as $line => [$want, $said]) {
    file_put_contents($root . '/unit/core/none.php', "<?php\n/** Checks nothing. */\necho \"$line\\nRESULT: 0 passed, 0 failed\\n\";\nexit(strlen('x') - 1);\n");
    [$code, $out] = tf_run($root, 'none');
    check('a test that checked nothing ' . ($want === 0 ? 'and says why is skipped' : 'fails the run'), $code === $want && str_contains($out, $said), "exit $code: $out");
}
unlink($root . '/unit/core/none.php');

// The harness sees it too, for a test that is run by hand.
$stop = static function (string $body) use ($testsRoot): array {
    $code = "ob_start(); register_shutdown_function(static function () { register_shutdown_function(static function () { echo 'cleaned'; }); }); require '$testsRoot/lib/harness.php'; $body exit(0);";
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out, $exit);

    return array($exit, in_array('FAIL  the test stopped before harness_result()', $out, true), str_contains(implode("\n", $out), 'cleaned'));
};
pin('exit(0) after a check and before harness_result() fails the test, and the clean-up still runs', array(1, true, true), $stop("check('a', true);"));
pin('...not after harness_result()', array(0, false, true), $stop("check('a', true); harness_result();"));
pin('...and not in a child that ran no check', array(0, false, true), $stop(''));

file_put_contents($root . '/stray.php', "<?php\n");
[$code, $out] = tf_run($root);
check('a stray file in tests/ exits 2 and names it', $code === 2 && str_contains($out, 'tests/stray.php'), "exit $code: $out");
[$code] = tf_run($root, 'passes');
pin('...also when a name is given', 2, $code);
[$code] = tf_run($root, '--check');
pin('...also with --check', 2, $code);
unlink($root . '/stray.php');

unlink($root . '/unit/core/category-table.php');
[$code, $out] = tf_run($root);
check('a RUN_ALONE name with no file exits 2', $code === 2 && str_contains($out, 'category-table'), "exit $code: $out");
test_remove_dir($root);

$root = tf_tree(array('run-unit.php'));
mkdir($root . '/lib');
copy($testsRoot . '/run-unit.php', $root . '/run-unit.php');
copy($testsRoot . '/lib/mode-notes.php', $root . '/lib/mode-notes.php');
copy($testsRoot . '/lib/temp-dir.php', $root . '/lib/temp-dir.php');
copy($testsRoot . '/lib/test-files.php', $root . '/lib/test-files.php');
[$code, $out] = tf_run($root);
check('a tree with no tests exits 2', $code === 2 && str_contains($out, 'No unit tests found'), "exit $code: $out");
test_remove_dir($root);

/** A temporary tests/ tree with the real unit runner and an empty unit/core. */
function tf_unit_tree(string $testsRoot): string
{
    $root = tf_tree(array('run-unit.php'));
    mkdir($root . '/lib');
    mkdir($root . '/unit/core', 0777, true);
    foreach (array('run-unit.php', 'lib/mode-notes.php', 'lib/temp-dir.php', 'lib/test-files.php') as $file) {
        copy($testsRoot . '/' . $file, $root . '/' . $file);
    }

    return $root;
}

harness_section('run-unit.php --both-modes');

$root = tf_unit_tree($testsRoot);
// A shop run says 2 passed.
$fake = static fn (string $asks, string $fails): string => strtr(<<<'PHP'
<?php
/** Fake. */
require dirname(__DIR__, 2) . '/lib/mode-notes.php';
ASKS
$mode = getenv('OSC_TEST_SITE_MODE') ?: 'classifieds';
echo "$mode\nRESULT: " . ($mode === 'shop' ? 2 : 1) . " passed, 0 failed\n";
exit($mode === 'FAILS' ? 1 : 0);
PHP, array('ASKS' => $asks, 'FAILS' => $fails));
foreach (array('categories-table-ui', 'category-screen', 'category-table') as $name) {
    file_put_contents($root . '/unit/core/' . $name . '.php', $fake('', ''));
}
file_put_contents($root . '/unit/core/asks.php', $fake('test_note_mode();', ''));
file_put_contents($root . '/unit/core/never.php', $fake('', ''));
[$code, $out] = tf_run($root, '--both-modes');
pin('all run as classifieds, and only the one that asks runs again as a shop', array(0, 5, 1), array($code, substr_count($out, 'RESULT: 1 passed'), substr_count($out, 'RESULT: 2 passed')));
[$code, $out] = tf_run($root, '--both-modes never');
pin('with none that asks, nothing runs again', array(0, 0), array($code, substr_count($out, 'RESULT: 2 passed')));
file_put_contents($root . '/unit/core/asks.php', $fake('test_note_mode();', 'shop'));
[$code] = tf_run($root, '--both-modes');
pin('a failure in shop mode alone fails the run', 1, $code);
test_remove_dir($root);

harness_section('run-unit.php --database');

$root = tf_unit_tree($testsRoot);
file_put_contents($root . '/lib/scratchdb.php', "<?php\n");
file_put_contents($root . '/lib/kit.php', "<?php\nfunction kit(): void\n{\n    require_once __DIR__ . '/scratchdb.php';\n}\n");
file_put_contents($root . '/lib/race-child.php', "<?php\n\$host = getenv('DRIFT_DB_HOST');\n");
file_put_contents($root . '/lib/plain.php', "<?php\n// Unlike scratchdb.php, needs no DRIFT_DB_HOST.\n");
$bodies = array(
    'direct'              => "require_once __DIR__ . '/../../lib/scratchdb.php';",
    'by-kit'              => "require_once __DIR__ . '/../../lib/kit.php';",
    'by-child'            => "\$child = dirname(__DIR__, 2) . '/lib/race-child.php';",
    'by-settings'         => "\$port = getenv('DRIFT_DB_PORT');",
    'only-a-comment'      => "// lib/scratchdb.php and DRIFT_DB_PORT are not used here.\nrequire_once __DIR__ . '/../../lib/plain.php';",
    'categories-table-ui' => '',
    'category-screen'     => '',
    'category-table'      => '',
);
foreach ($bodies as $name => $body) {
    file_put_contents($root . '/unit/core/' . $name . '.php', "<?php\n/** Fake. */\n$body\necho \"RESULT: 1 passed, 0 failed\\n\";\n");
}
pin('a test uses the database by itself, through a lib file, a child process or the settings', array('by-child', 'by-kit', 'by-settings', 'direct'), array_keys(test_files_on_database(test_files($root, 'unit'), $root)));
[$code, $out] = tf_run($root, '--database');
check('only those run', $code === 0 && str_contains($out, '4 of 8 tests use the database server') && str_contains($out, '4 files, 4 passed') && !str_contains($out, 'only-a-comment'), "exit $code: $out");
[$code] = tf_run($root, '--database only-a-comment');
pin('a run with nothing to do is not a pass', 2, $code);
test_remove_dir($root);

harness_section('run-models.php in a copied tree');

// Stubs stand in for the database and the harness; DATABASE in the output means the runner got past its checks.
$root = tf_tree(array('models/b/one.php', 'models/a/two.php', 'models/b/three.php', 'unit/core/u.php', 'lib/harness.php'));
copy($testsRoot . '/run-models.php', $root . '/run-models.php');
copy($testsRoot . '/lib/test-files.php', $root . '/lib/test-files.php');
file_put_contents($root . '/lib/harness.php', "<?php\n\$okCount = \$failCount = 0;\nfunction check(string \$label, bool \$ok): void\n{\n    \$GLOBALS[\$ok ? 'okCount' : 'failCount']++;\n}\nfunction harness_result(): int\n{\n    return \$GLOBALS['failCount'] === 0 ? 0 : 1;\n}\n");
foreach (array('b/one', 'a/two', 'b/three') as $name) {
    file_put_contents($root . "/models/$name.php", "<?php\ncheck('a', true);\n");
}
file_put_contents($root . '/lib/boot.php', "<?php\n");
file_put_contents($root . '/lib/fresh-request.php', "<?php\nfunction test_fresh_request(): Closure\n{\n    return static function (): void {\n    };\n}\n");
file_put_contents($root . '/lib/scratchdb.php', <<<'PHP'
<?php
function scratchdb_bootstrap(string $name): object
{
    echo "DATABASE\n";

    return new class () {
        public function query(string $sql): void
        {
        }
    };
}
function scratchdb_name(string $base): string
{
    return $base;
}
function scratchdb_create(object $admin, string $name): void
{
}
function scratchdb_drop_on_exit(object $admin, string $name): void
{
}
PHP);

/** The model tests a run started, in order. */
$ran = static function (string $out): array {
    preg_match_all('~^#{10} (?!summary)(\S+) #{10}$~m', $out, $m);

    return $m[1];
};

[$code, $out] = tf_run($root, '', 'run-models.php');
pin('a clean tree runs every model test by name and no unit test', array(0, array('one', 'three', 'two')), array($code, $ran($out)));
file_put_contents($root . '/models/a/two.php', "<?php\n\$files = array();\ncheck('a', true);\n");
[$code, $out] = tf_run($root, '', 'run-models.php');
check('the file count is right when a test sets $files itself', $code === 0 && str_contains($out, "\n3 files in "), $out);
[$code, $out] = tf_run($root, 'two', 'run-models.php');
pin('one name runs one test', array(0, array('two')), array($code, $ran($out)));
[$code, $out] = tf_run($root, 'b/', 'run-models.php');
pin('a folder runs its tests', array(0, array('one', 'three')), array($code, $ran($out)));
file_put_contents($root . '/models/a/two.php', "<?php\n");
[$code] = tf_run($root, 'two', 'run-models.php');
pin('a model test that checks nothing fails the run', 1, $code);
file_put_contents($root . '/models/a/two.php', "<?php\ncheck('a', true);\n");

$refused = array('an unknown name' => array('nothing', 'No test named nothing'), 'an unknown folder' => array('nope/', 'No folder nope/'), 'a good and an unknown name' => array('one nothing', 'No test named nothing'));
foreach ($refused as $label => [$args, $message]) {
    [$code, $out] = tf_run($root, $args, 'run-models.php');
    check("$label exits 2 before the database is made", $code === 2 && str_contains($out, $message) && !str_contains($out, 'DATABASE'), "exit $code: $out");
}

foreach (array('stray.php', 'models/loose.php') as $stray) {
    file_put_contents($root . '/' . $stray, "<?php\n");
    foreach (array('', 'one') as $args) {
        [$code, $out] = tf_run($root, $args, 'run-models.php');
        check("tests/$stray exits 2 and is named" . ($args === '' ? '' : ', also when a name is given'), $code === 2 && str_contains($out, "tests/$stray") && !str_contains($out, 'DATABASE'), "exit $code: $out");
    }
    unlink($root . '/' . $stray);
}

test_remove_dir($root . '/models');
[$code, $out] = tf_run($root, '', 'run-models.php');
check('a tree with no model tests exits 2', $code === 2 && str_contains($out, 'No model tests found') && !str_contains($out, 'DATABASE'), "exit $code: $out");
test_remove_dir($root);

exit(harness_result());

/* file end: ./tests/unit/core/test-files.php */
