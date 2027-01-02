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
 * Tests run core's real functions and classes. One that fakes a core name, makes one with eval(),
 * or loads a fake kit without boot.php above it is listed with its count in
 * tests/fixtures/core-fakes.txt; a count may only shrink. A fake that has to be there is a
 * "Local fake:", with the parameters of the real one (tests/README.md).
 * DB-free.  Usage: php tests/unit/rules/no-core-fakes.php [--write]
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';

const FAKES_FIXTURE = __DIR__ . '/../../fixtures/core-fakes.txt';

/** The kits of theme and plugin repos. Their fakes are guarded, so after boot.php they do nothing. */
const FAKE_KITS = array('stubs.php', 'api-admin-kit.php', 'action-standins.php');

/** Files theme and plugin repos load, so they keep their fakes. */
const FAKES_ALLOWED = array('lib/scratchdb.php', 'lib/stubs.php', 'lib/api-admin-kit.php', 'lib/action-standins.php');

/**
 * Every function and named class a source declares, also inside an if or another function.
 *
 * @return list<array<string,mixed>> kind, name, line, params, returns, guarded, comment, and for a
 *                                   class methods: name => line, params, returns, public
 */
function fakes_declared(string $source): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => !$t->is(T_WHITESPACE)));
    $found  = array();
    $frames = array();  // what each open { belongs to: the class index, 'guard', 'class' or ''
    $opens  = null;     // what the next { at this bracket depth belongs to
    $depth  = 0;
    $ns     = '';
    $doc    = '';
    $public = true;
    foreach ($tokens as $i => $token) {
        $next = $tokens[$i + 1] ?? null;
        if ($token->is(array(T_COMMENT, T_DOC_COMMENT))) {
            $doc = $token->text;
            continue;
        }
        if ($token->is(array(T_PUBLIC, T_PROTECTED, T_PRIVATE, T_FINAL, T_ABSTRACT, T_READONLY, T_STATIC))) {
            $public = $public && !$token->is(array(T_PROTECTED, T_PRIVATE));
            continue;
        }
        if ($token->text === '(' || $token->text === ')') {
            $depth += $token->text === '(' ? 1 : -1;
        } elseif ($token->text === '{' || $token->is(array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES))) {
            $body     = $token->text === '{' && $opens !== null && $opens[1] === $depth;
            $frames[] = $body ? $opens[0] : '';
            $opens    = $body ? null : $opens;
        } elseif ($token->text === '}') {
            array_pop($frames);
        } elseif ($token->is(T_NAMESPACE)) {
            $ns = $next->text === '{' ? '' : $next->text . '\\';
        } elseif ($token->is(T_IF)) {
            $condition = fakes_until($tokens, $i + 1);
            if (preg_match('/(function|class)_exists/', $condition) === 1) {
                $opens = array('guard', $depth);
            }
        } elseif ($token->is(array(T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM)) && !$tokens[$i - 1]->is(T_DOUBLE_COLON)) {
            $opens = array('class', $depth);
            if ($next->is(T_STRING) && !$tokens[$i - 1]->is(T_NEW)) {
                $opens   = array(count($found), $depth);
                $found[] = array('kind' => 'class', 'name' => $ns . $next->text, 'line' => $token->line, 'guarded' => in_array('guard', $frames, true), 'comment' => $doc, 'methods' => array());
            }
        } elseif ($token->is(T_FUNCTION) && !$tokens[$i - 1]->is(T_USE)) {
            $at = $next->text === '&' ? $i + 2 : $i + 1;
            if ($tokens[$at]->text !== '(' && ($tokens[$at + 1]->text ?? '') === '(') {
                [$params, $returns] = fakes_signature($tokens, $at + 1);
                $name = $tokens[$at]->text;
                $top  = end($frames);
                if (is_int($top)) {
                    $found[$top]['methods'][strtolower($name)] = array('line' => $token->line, 'params' => $params, 'returns' => $returns, 'public' => $public);
                } elseif ($top !== 'class') {
                    $found[] = array('kind' => 'function', 'name' => $ns . $name, 'line' => $token->line, 'params' => $params, 'returns' => $returns, 'guarded' => in_array('guard', $frames, true), 'comment' => $doc);
                }
            }
        }
        $doc    = '';
        $public = true;
    }

    return $found;
}

/**
 * The text from the ( at $i to the ) that closes it, without comments.
 *
 * @param list<PhpToken> $tokens
 */
function fakes_until(array $tokens, int $i): string
{
    $text  = '';
    $depth = 0;
    for (; isset($tokens[$i]); $i++) {
        $text  .= $tokens[$i]->is(array(T_COMMENT, T_DOC_COMMENT)) ? '' : $tokens[$i]->text . ' ';
        $depth += array('(' => 1, ')' => -1)[$tokens[$i]->text] ?? 0;
        if ($depth === 0) {
            break;
        }
    }

    return $text;
}

/**
 * What callers see of a parameter list: for each one & and ... and the default, but not its name or type.
 *
 * @param list<PhpToken> $tokens
 *
 * @return array{0: list<string>, 1: bool} the parameters, and whether there is a return type
 */
function fakes_signature(array $tokens, int $i): array
{
    $params  = array();
    $depth   = 0;
    $current = '';
    $default = false;
    $seen    = false;
    for (; isset($tokens[$i]); $i++) {
        $text = $tokens[$i]->text;
        if ($tokens[$i]->is(array(T_COMMENT, T_DOC_COMMENT))) {
            continue;
        }
        $closing = in_array($text, array(')', ']'), true);
        $depth  -= $closing ? 1 : 0;
        if ($depth === 0 || ($depth === 1 && $text === ',')) {
            if ($closing || $text === ',') {
                if ($seen) {
                    $params[] = strtr(strtolower($current), array('array()' => '[]', '"' => "'", '\\' => ''));
                }
                [$current, $default, $seen] = array('', false, false);
                if ($closing) {
                    break;
                }
                continue;
            }
        }
        $depth += in_array($text, array('(', '[', '#['), true) ? 1 : 0;
        if ($default) {
            $current .= $text;
        } elseif ($text === '=' && $seen) {
            $current .= '=';
            $default  = true;
        } elseif ($tokens[$i]->is(T_VARIABLE)) {
            $seen = true;
        } elseif ($text === '...' || ($text === '&' && in_array($tokens[$i + 1]->text[0], array('$', '.'), true))) {
            $current .= $text;
        }
    }

    return array($params, ($tokens[$i + 1]->text ?? '') === ':');
}

/**
 * The strings of each expression put together, so code in them can be read: 'function ' . $fn . '()'
 * gives "function $fn()". With the line, and the eval, require or include it belongs to.
 *
 * @return list<array{text:string, line:int, by:string}>
 */
function fakes_strings(string $source): array
{
    $found = array();
    $now   = array('text' => '', 'line' => 0, 'by' => '');
    foreach (PhpToken::tokenize($source . ';') as $token) {
        // A comma ends one argument or array item, but an eval() is read whole.
        if ($token->text === ';' || ($token->text === ',' && $now['by'] === '') || $token->is(T_CLOSE_TAG)) {
            if ($now['text'] !== '') {
                $found[] = $now;
            }
            $now = array('text' => '', 'line' => 0, 'by' => '');
        } elseif (in_array($token->text, array('=', '.=', '=>'), true)) {
            $now['text'] = '';
        } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
            $inner        = substr($token->text, 1, -1);
            $now['text'] .= $token->text[0] === "'" ? strtr($inner, array('\\\\' => '\\', "\\'" => "'")) : stripcslashes($inner);
        } elseif ($token->is(array(T_ENCAPSED_AND_WHITESPACE, T_VARIABLE))) {
            $now['text'] .= $token->text;
        } elseif ($token->is(array(T_EVAL, T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE))) {
            $now = array('text' => '', 'line' => $token->line, 'by' => $token->is(T_EVAL) ? 'eval' : 'require');
        }
        $now['line'] = $now['line'] ?: $token->line;
    }

    return $found;
}

/**
 * The core names a string of code declares; a name with a $ in it can be any.
 *
 * @param array<string,array<int,mixed>> $core
 *
 * @return array{core: list<string>, own: int}
 */
function fakes_in_string(string $code, array $core): array
{
    $ns   = preg_match('/\bnamespace\s+([\w\\\\]+)/', $code, $m) === 1 ? $m[1] . '\\' : '';
    $hits = array();
    $own  = 0;
    preg_match_all('/\b(function|class)\s+&?([\w$]+)\s*(?:\([^{}]*\)[^{};()]*|(?:(?:extends|implements)[^{};()]*)?)\{/', $code, $all, PREG_SET_ORDER);
    foreach ($all as $m) {
        if (str_contains($m[2], '$') || fakes_real($m[1], $ns . $m[2], $core) !== array()) {
            $hits[] = $m[1] . ' ' . $m[2];
        } else {
            $own++;
        }
    }
    preg_match_all('/\bclass_alias\s*\([^;]*?,\s*[\'"]?\\\\?([\w\\\\]+)/', $code, $all);
    foreach (str_replace('\\\\', '\\', $all[1]) as $name) {
        if (isset($core[fakes_key('class', $name)])) {
            $hits[] = 'class_alias ' . $name;
        }
    }

    return array('core' => $hits, 'own' => $own);
}

/** The key of a function or class in the core index; PHP ignores the case of both. */
function fakes_key(string $kind, string $name): string
{
    return $kind . ' ' . strtolower($name);
}

/**
 * The product's own ones that a function or class of this name stands in for. A function in a
 * namespace replaces the global one for the code of that namespace, so its short name counts too.
 *
 * @param array<string,list<array<string,mixed>>> $core
 *
 * @return list<array<string,mixed>>
 */
function fakes_real(string $kind, string $name, array $core): array
{
    $short = $kind === 'function' ? substr((string) strrchr('\\' . $name, '\\'), 1) : $name;

    return $core[fakes_key($kind, $name)] ?? $core[fakes_key($kind, $short)] ?? array();
}

/**
 * The names a source gives to other classes with class_alias().
 *
 * @return list<array{name:string, line:int}>
 */
function fakes_aliases(string $source): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => !$t->isIgnorable()));
    $found  = array();
    foreach ($tokens as $i => $token) {
        if (!in_array(strtolower($token->text), array('class_alias', '\\class_alias'), true) || ($tokens[$i + 1]->text ?? '') !== '(') {
            continue;
        }
        $alias = preg_split('/ , /', rtrim(fakes_until($tokens, $i + 1), ' )') . ' ')[1] ?? '';
        $name  = ltrim(str_replace('\\\\', '\\', trim((string) preg_replace('/ :: class.*$/s', '', $alias), " '\"")), '\\');
        if (!str_contains($alias, "'") && !str_contains($alias, '"') && preg_match('/^use ([\w\\\\]+\\\\)?' . preg_quote($name, '/') . ';/m', $source, $m) === 1) {
            $name = ($m[1] ?? '') . $name;
        }
        $found[] = array('name' => $name, 'line' => $token->line);
    }

    return $found;
}

/**
 * Where the product declares each function and class.
 *
 * @param array<string,string> $files path => source
 *
 * @return array<string,list<array<string,mixed>>>
 */
function fakes_core(array $files): array
{
    $core = array();
    foreach ($files as $path => $source) {
        foreach (fakes_declared($source) as $one) {
            $core[fakes_key($one['kind'], $one['name'])][] = $one + array('file' => $path);
        }
    }

    return $core;
}

/**
 * What one test file fakes, and the local fakes in it that differ from the real thing.
 *
 * @param array<string,list<array<string,mixed>>> $core
 *
 * @return array{fakes: list<string>, wrong: list<string>}
 */
function fakes_scan(string $source, array $core): array
{
    $fakes   = array();
    $wrong   = array();
    $strings = fakes_strings($source);
    $kit     = '~/(' . implode('|', array_map('preg_quote', FAKE_KITS)) . ')\b~';
    $booted  = false;
    foreach ($strings as $one) {
        $where = 'line ' . $one['line'] . ': ';
        $text  = $one['text'];
        if ($one['by'] === 'require') {
            $booted = $booted || str_contains($text, '/boot.php');
            if (!$booted && preg_match($kit, $text, $m) === 1) {
                $fakes[] = $where . 'loads ' . $m[1] . ' without boot.php above it';
            }
            continue;
        }
        $in = fakes_in_string($text, $core);
        if ($one['by'] === 'eval' && $in['core'] === array() && $in['own'] === 0 && !str_starts_with(ltrim($text), 'return')) {
            $fakes[] = $where . 'eval() of code from elsewhere';
        }
        foreach ($in['core'] as $name) {
            if ($one['by'] === 'eval' || !str_contains($name, '$')) {
                $fakes[] = $where . $name . ' in a string of code';
            }
        }
        if (preg_match('~(require|include)(_once)?\b[^;]*' . substr($kit, 1, -1) . '~', $text, $m, PREG_OFFSET_CAPTURE) === 1 && !str_contains(substr($text, 0, $m[0][1]), '/boot.php')) {
            $fakes[] = $where . 'a string of code loads ' . $m[3][0] . ' without boot.php above it';
        }
    }
    foreach (fakes_aliases($source) as $one) {
        if (isset($core[fakes_key('class', $one['name'])])) {
            $fakes[] = 'line ' . $one['line'] . ': class_alias ' . $one['name'];
        }
    }
    foreach (fakes_declared($source) as $one) {
        $real = fakes_real($one['kind'], $one['name'], $core);
        if ($real === array()) {
            continue;
        }
        $name  = $one['kind'] . ' ' . $one['name'];
        $local = preg_match('~^(/\*\*?|//|#)[\s*]*Local fake: \w~', $one['comment']) === 1;
        if (!$local || $one['guarded'] || $booted) {
            $fakes[] = 'line ' . $one['line'] . ': ' . $name;
            continue;
        }
        if ($one['kind'] === 'function') {
            if (!array_filter($real, static fn (array $r): bool => fakes_same($one, $r))) {
                $wrong[] = 'line ' . $one['line'] . ': ' . $name . '()';
            }
            continue;
        }
        foreach ($one['methods'] as $method => $mine) {
            if ($mine['public'] && !array_filter($real, static fn (array $r): bool => fakes_same($mine, fakes_real_method($r, $one['name'], $method, $core)))) {
                $wrong[] = 'line ' . $mine['line'] . ': ' . $one['name'] . '::' . $method . '()';
            }
        }
    }

    return array('fakes' => $fakes, 'wrong' => $wrong);
}

/**
 * The product's public method, also one from a parent or a trait; null when there is none.
 *
 * @param array<string,mixed>                     $class
 * @param array<string,list<array<string,mixed>>> $core
 *
 * @return array<string,mixed>|null
 */
function fakes_real_method(array $class, string $name, string $method, array $core): ?array
{
    if (isset($class['methods'][$method])) {
        return $class['methods'][$method];
    }
    if (!class_exists($name) || !method_exists($name, $method)) {
        return null;
    }
    $real = new ReflectionMethod($name, $method);
    foreach ($core as $all) {
        foreach ($all as $one) {
            if (isset($one['methods'][$method]) && $one['methods'][$method]['line'] === $real->getStartLine() && str_ends_with((string) $real->getFileName(), '/' . $one['file'])) {
                return $one['methods'][$method];
            }
        }
    }

    return null;
}

/**
 * Whether a fake can be called exactly as the real one; only it may leave out the return type.
 *
 * @param array<string,mixed>      $fake
 * @param array<string,mixed>|null $real
 */
function fakes_same(array $fake, ?array $real): bool
{
    return $real !== null && $fake['params'] === $real['params'] && ($real['returns'] || !$fake['returns']) && ($real['public'] ?? true);
}

// Made-up names, so the sources below do not count as fakes of this file.
$core = fakes_core(array('core.php' => '<?php
    function osc_sample($a, $b = array(), &$c = null) {}
    function osc_typed(string $a): string {}
    class Sample { public function get($key, $section = "osclass") {} protected function hidden() {} }
', 'deep.php' => '<?php namespace core\\deep; class Inner {}'));
$fakes = static fn (string $code): array => fakes_scan('<?php ' . $code, $core)['fakes'];
$wrong = static fn (string $code): array => fakes_scan('<?php ' . $code, $core)['wrong'];
$boot  = "require_once __DIR__ . '/../../lib/boot.php'; ";

harness_section('What counts as a fake');
pin('a function core has', array('line 1: function osc_sample'), $fakes('function osc_sample($a) {}'));
pin('in any case, behind a guard, or inside another function', 3, count($fakes('function OSC_Sample() {} if (!function_exists("osc_typed")) { function osc_typed() {} } function own() { function osc_sample() {} }')));
pin('a class core has', array('line 1: class Sample'), $fakes('final class Sample {}'));
pin('a function in a namespace, which replaces the real one for the code there', array('line 1: function mindstellar\\mail\\osc_sample'), $fakes('namespace mindstellar\\mail { function osc_sample() {} function is_uploaded_file() {} }'));
pin('...also in an eval()', 1, count($fakes('eval(\'namespace mindstellar\\mail; function osc_sample() {}\');')));
pin('a class in a namespace, in an eval() with one backslash', 1, count($fakes("eval('namespace core\\deep; final class Inner { }');")));
pin('another class under the name of a core one', array_fill(0, 8, 1), array_map(static fn (string $code): int => count($fakes($code)), array(
    'class_alias(Own::class, \core\deep\Inner::class);', "class_alias(Own::class, 'core\deep\Inner');", 'class_alias(Own::class, "core\\\\deep\\\\Inner");', "\nuse core\\deep\\Inner;\nclass_alias(Own::class, Inner::class);",
    'class_alias(Own::class, "Sample");', 'class_alias("Own", \'\\Sample\');', 'class_alias(Own::class, Sample::class, true);', 'eval("class_alias(\'Own\', \'Sample\');");',
)));
pin('not a name of its own for a core class', array(), $fakes('class_alias(Sample::class, "Own");'));
pin('not a name of its own, a method, or a class in another namespace', array(), $fakes('namespace other; function own() {} class Sample {} class Own { public function osc_sample() {} } $x = new class () { function osc_typed() {} };'));
pin('back in the global namespace it is', array('line 1: function osc_typed'), $fakes('namespace other { class Sample {} } namespace { function osc_typed() {} }'));
pin('not a class that extends the real one', array(), $fakes($boot . 'test_instance(Sample::class, new class () extends Sample { public function get($key, $section = "osclass") {} });'));
pin('a function made with eval()', array('line 1: function osc_sample in a string of code'), $fakes('eval(\'function osc_sample($a) { return 1; }\');'));
pin('one whose name is put together', 1, count($fakes('foreach ($names as $fn) { eval(\'function \' . $fn . \'(...$a) { \' . $body . \' }\'); }')));
pin('...counted once, also with a call in it', 1, count($fakes('eval(\'function osc_sample() { return \' . var_export($value, true) . \'; }\');')));
pin('core code that is lifted with eval()', array('line 1: eval() of code from elsewhere'), $fakes('eval($source);'));
pin('not an eval() of a value or of a function of its own', array(), $fakes('$v = eval("return 1;"); eval(\'function own_one() { return 1; }\');'));
pin('one in a child script, also in a heredoc', 2, count($fakes("\$a = 'function osc_sample() {}'; \$b = <<<'CODE'\nclass Sample {\n}\nCODE;")));
pin('not a text that only names it', array(), $fakes('str_contains($source, "function osc_sample(");'));
foreach (FAKE_KITS as $kit) {
    $load = "require_once __DIR__ . '/../../lib/$kit'; ";
    pin("$kit without boot.php", array("line 1: loads $kit without boot.php above it"), $fakes($load));
    pin("...and with it below, but not above", array(1, 0), array(count($fakes($load . $boot)), count($fakes($boot . $load))));
    $child = "require '\$lib/$kit';";
    pin('...and the same in a child script', array(1, 0), array(count($fakes("\$x = \"$child\";")), count($fakes("\$x = \"require '\$lib/boot.php'; $child\";"))));
}
pin('not a file with a longer name', array(), $fakes("require __DIR__ . '/listing-form-stubs.php';"));

harness_section('The local form');
$says = '/** Local fake: the installer runs before the helpers. */ ';
pin('a function that says why is not counted', array(), $fakes($says . 'function osc_sample($x, $y = [], &$z = NULL) {}'));
pin('it is when it is guarded, or when the file has the real one', array(1, 1), array(count($fakes('if (!function_exists("osc_sample")) { ' . $says . 'function osc_sample($a, $b = [], &$c = null) {} }')), count($fakes($boot . $says . 'function osc_sample($a, $b = [], &$c = null) {}'))));
pin('it is without a reason', 1, count($fakes('/** Local fake: */ function osc_sample($a, $b = [], &$c = null) {}')));
pin('the same parameters under other names are fine', array(), $wrong($says . 'function osc_sample($x, $y = [], &$z = NULL) {}'));
foreach (array(
    'one too few'          => '$a, $b = []',
    'one too many'         => '$a, $b = [], &$c = null, $d = 1',
    'not by reference'     => '$a, $b = [], $c = null',
    'not optional'         => '$a, $b, &$c = null',
    'optional'             => '$a = 1, $b = [], &$c = null',
    'another default'      => '$a, $b = [1], &$c = null',
    'all in one parameter' => '...$a',
) as $what => $params) {
    pin("parameters: $what", array('line 1: function osc_sample()'), $wrong($says . "function osc_sample($params) {}"));
}
pin('a return type only when the real one has it', array(0, 0, 1), array(count($wrong($says . 'function osc_typed($a): string {}')), count($wrong($says . 'function osc_typed($a) {}')), count($wrong($says . 'function osc_sample($a, $b = [], &$c = null): int {}'))));
pin('a class: each public method is one of the real class', array('line 1: Sample::set()', 'line 1: Sample::hidden()'), $wrong($says . 'class Sample { public function get($k, $s = \'osclass\') {} public function set() {} public function hidden() {} private function own() {} }'));
pin('...with the same parameters', array('line 1: Sample::get()'), $wrong($says . 'class Sample { public static function get($k) {} }'));

harness_section('The tests');
$core   = fakes_core(harness_class_files('oc-includes', static fn (string $path): bool => !str_starts_with($path, 'oc-includes/vendor/')) + harness_class_files('oc-admin'));
$counts = array();
$told   = array();
$wrong  = array();
foreach (harness_class_files('tests', static fn (string $path): bool => !str_starts_with($path, 'tests/fixtures/') && !in_array(substr($path, 6), FAKES_ALLOWED, true)) as $path => $source) {
    $result = fakes_scan($source, $core);
    if ($result['fakes'] !== array()) {
        $counts[$path] = count($result['fakes']);
        $told[$path]   = $result['fakes'];
    }
    foreach ($result['wrong'] as $one) {
        $wrong[] = $path . ' ' . $one;
    }
}
pin('the core functions and classes are found', array(true, true, true), array(isset($core['function osc_base_url']), isset($core['class params']), isset($core['class mindstellar\\model\\keyvalue'])));
pin('a local fake has the parameters of the real one', array(), $wrong);
$listed = is_file(FAKES_FIXTURE) ? file(FAKES_FIXTURE, FILE_IGNORE_NEW_LINES) : array();
harness_shrink_only(FAKES_FIXTURE, $counts, 'fake of a core function or class');
foreach ($told as $path => $fakes) {
    if (!in_array($path . ' ' . count($fakes), $listed, true)) {
        echo $path . "\n    " . implode("\n    ", $fakes) . "\n";
    }
}

exit(harness_result());
