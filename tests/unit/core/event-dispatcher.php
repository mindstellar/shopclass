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
 * Pins the typed event dispatcher and the hook bridge: priority order, stopPropagation(),
 * listeners on a parent class or interface, lazy [Class::class, 'method'] pairs resolved through
 * the container on the first event, and osc_add_hook() callbacks on a name an event owns: a
 * callback typed with the event gets the event, any other gets the old arguments, and
 * removeHook(), hasHook() and callbacks() reach them.
 *
 * DB-free.  Usage: php tests/unit/core/event-dispatcher.php
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\event\Bridged;
use mindstellar\event\Dispatcher;
use mindstellar\event\DispatcherInterface;
use mindstellar\event\Event;
use mindstellar\event\HookBridge;

interface EdTagged
{
}

class EdBase extends Event
{
    /** @var list<string> */
    public array $log = [];
}

final class EdChild extends EdBase implements EdTagged
{
}

/** A filter-like event owning two old names: ed_words folds a returned list, ed_ping calls with no return. */
final class EdWords extends Event implements Bridged
{
    /** @var list<string> */
    public array $words = [];

    public function __construct(public string $who = 'ann')
    {
    }

    public static function legacyNames(): array
    {
        return ['ed_words', 'ed_ping'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        if ($name === 'ed_words') {
            $this->words = $fn($this->words, $this->who);
        } else {
            $fn($this->who);
        }
    }
}

final class EdRival extends Event implements Bridged
{
    public static function legacyNames(): array
    {
        return ['ed_words'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
    }
}

class EdListener
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function onBase(EdBase $e): void
    {
        $e->log[] = 'instance';
    }

    public static function onBaseStatic(EdBase $e): void
    {
        $e->log[] = 'static';
    }

    private function hidden(EdBase $e): void
    {
        $e->log[] = 'private';
    }

    protected function guarded(EdBase $e): void
    {
        $e->log[] = 'protected';
    }

    public function typedWords(EdWords $e): void
    {
        $e->words[] = 'typed-pair';
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    public static function oldWords(array $words, string $who): array
    {
        $words[] = 'old-pair:' . $who;

        return $words;
    }
}

final class EdInvokeTyped
{
    public function __invoke(EdWords $e): void
    {
        $e->words[] = 'invoke-typed';
    }
}

final class EdInvokeOld
{
    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    public function __invoke(array $words, string $who): array
    {
        $words[] = 'invoke-old:' . $who;

        return $words;
    }
}

final class EdMagic
{
    /**
     * @param list<mixed> $args
     *
     * @return list<string>
     */
    public function __call(string $name, array $args): array
    {
        $args[0][] = 'magic:' . $args[1];

        return $args[0];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<string>
     */
    public static function __callStatic(string $name, array $args): array
    {
        $args[0][] = 'magic-static:' . $args[1];

        return $args[0];
    }
}

final class EdStringTyped
{
    public static function typedStatic(EdWords $e): void
    {
        $e->words[] = 'string-typed';
    }
}

function ed_mark(string $tag): Closure
{
    return static function (EdBase $e) use ($tag): void {
        $e->log[] = $tag;
    };
}

harness_section('Priority');

$d = new Dispatcher(new Container());
check('the dispatcher has the PSR-14 shape', $d instanceof DispatcherInterface);
$d->listen(EdBase::class, ed_mark('at20'), 20);
$d->listen(EdBase::class, ed_mark('at5'));
$d->listen(EdBase::class, ed_mark('atminus1'), -1);
$d->listen(EdBase::class, ed_mark('first7'), 7);
$d->listen(EdBase::class, ed_mark('second7'), 7);
$e = new EdBase();
check('dispatch() returns the same event', $d->dispatch($e) === $e);
pin('lowest priority first, default 5, equal priorities keep the order added', ['atminus1', 'at5', 'first7', 'second7', 'at20'], $e->log);

$same = ed_mark('once');
$d    = new Dispatcher(new Container());
$d->listen(EdBase::class, $same);
$d->listen(EdBase::class, $same, 9);
pin('the same listener on the same class is added once', ['once'], $d->dispatch(new EdBase())->log);
check('remove() reports a listener that was there', $d->remove(EdBase::class, $same));
pin('a removed listener does not run', [], $d->dispatch(new EdBase())->log);
check('remove() reports one that was not', !$d->remove(EdBase::class, $same));

harness_section('Parents and interfaces');

$d = new Dispatcher(new Container());
$d->listen(EdChild::class, ed_mark('child'), 5);
$d->listen(EdBase::class, ed_mark('base'), 5);
$d->listen(EdTagged::class, ed_mark('tagged'), 1);
$d->listen(Event::class, ed_mark('any'), 9);
pin('a child event reaches listeners on its parents and interfaces, by priority then order added', ['tagged', 'child', 'base', 'any'], $d->dispatch(new EdChild())->log);
pin('a parent event does not reach a child listener', ['base', 'any'], $d->dispatch(new EdBase())->log);
check('hasListeners() counts listeners on parents', $d->hasListeners(EdChild::class) && !$d->hasListeners(stdClass::class));
$late = ed_mark('late');
$d->listen(EdBase::class, $late, 0);
pin('a listener added after a dispatch is picked up', ['late', 'tagged', 'child', 'base', 'any'], $d->dispatch(new EdChild())->log);

harness_section('Stopping');

$d = new Dispatcher(new Container());
$d->listen(EdBase::class, ed_mark('one'), 1);
$d->listen(EdBase::class, static function (EdBase $e): void {
    $e->log[] = 'stopper';
    $e->stopPropagation();
}, 2);
$d->listen(EdBase::class, ed_mark('three'), 3);
$e = $d->dispatch(new EdBase());
pin('stopPropagation() ends the run', ['one', 'stopper'], $e->log);
check('and the event says so', $e->isPropagationStopped());
$stopped = new EdBase();
$stopped->stopPropagation();
pin('an event stopped before dispatch reaches no listener', [], $d->dispatch($stopped)->log);
$plain = new stdClass();
$d->listen(stdClass::class, static function (stdClass $o): void {
    $o->seen = true;
});
check('any object can be dispatched', ($d->dispatch($plain)->seen ?? false) === true);

harness_section('Lazy pairs');

$c = new Container();
$d = new Dispatcher($c);
EdListener::$built = 0;
$d->listen(EdBase::class, [EdListener::class, 'onBase'], 2);
$d->listen(EdBase::class, EdListener::class . '::onBaseStatic', 1);
pin('nothing is built when a pair is added', 0, EdListener::$built);
pin('a static method runs as is, an instance method on the container\'s object', ['static', 'instance'], $d->dispatch(new EdBase())->log);
pin('the object is built once, on the first event', 1, EdListener::$built);
$d->dispatch(new EdBase());
pin('and shared after', 1, EdListener::$built);

$fake = new class () extends EdListener {
    public function onBase(EdBase $e): void
    {
        $e->log[] = 'fake';
    }
};
$c2 = new Container();
$c2->instance(EdListener::class, $fake);
$d2 = new Dispatcher($c2);
$d2->listen(EdBase::class, [EdListener::class, 'onBase']);
pin('a fake put in the container takes the pair', ['fake'], $d2->dispatch(new EdBase())->log);

$warned = '';
set_error_handler(static function (int $no, string $msg) use (&$warned): bool {
    $warned = $msg;

    return true;
}, E_USER_WARNING);
$d3 = new Dispatcher(new Container());
$d3->listen(EdBase::class, [EdListener::class, 'noSuchMethod'], 1);
$d3->listen(EdBase::class, ed_mark('after'), 2);
pin('an invalid listener is skipped and the rest still run', ['after'], $d3->dispatch(new EdBase())->log);
check('with a warning', strpos($warned, 'Invalid listener') !== false);
foreach (['hidden' => 'private', 'guarded' => 'protected'] as $method => $what) {
    $warned = '';
    $d4     = new Dispatcher(new Container());
    $d4->listen(EdBase::class, [EdListener::class, $method], 1);
    $d4->listen(EdBase::class, ed_mark('later'), 2);
    pin("a $what listener method is skipped and later listeners still run", ['later'], $d4->dispatch(new EdBase())->log);
    check("with a warning for the $what one", strpos($warned, 'Invalid listener') !== false);
}
restore_error_handler();

harness_section('Bridge: owning names');

$root = Container::root();
$c    = new Container();
Container::use($c);

Plugins::addHook('ed_words', static function ($words) {
    $words[] = 'early';

    return $words;
}, 3);
CoreServices::register($c);
$bridge = HookBridge::active();
$events = $c->get(Dispatcher::class);
$core = $bridge->owners();
check('core events own their names', $core !== [] && array_keys($core) === array_merge(...array_map(static fn (string $e): array => $e::legacyNames(), CoreServices::events())));
$bridge->own(EdWords::class);
pin('the event owns its names', ['ed_words' => EdWords::class, 'ed_ping' => EdWords::class], array_diff_key($bridge->owners(), $core));
pin('a callback added before the name was owned moves over', ['early'], $events->dispatch(new EdWords())->words);
pin('and is gone from the old store', 'xs', Plugins::applyFilter('ed_words', 'xs'));

$thrown = '';
try {
    $bridge->own(EdRival::class);
} catch (LogicException $e) {
    $thrown = $e->getMessage();
}
check('a second event cannot own a name another owns', strpos($thrown, 'ed_words') !== false);
$thrown = '';
try {
    $bridge->own(EdBase::class);
} catch (InvalidArgumentException $e) {
    $thrown = $e->getMessage();
}
check('a class that is not Bridged cannot own names', $thrown !== '');
$bridge->own(EdWords::class);
check('owning the same names again is harmless', $bridge->eventFor('ed_ping') === EdWords::class);

harness_section('Bridge: old and typed callbacks');

harness_reset_container();
$c      = Container::root();
$bridge = HookBridge::active();
$bridge->own(EdWords::class);
$events = $c->get(Dispatcher::class);

EdListener::$built = 0;
$old = static function ($words, $who) {
    $words[] = 'old:' . $who;

    return $words;
};
osc_add_filter_like('ed_words', $old, 4);
osc_add_filter_like('ed_words', static function (EdWords $e): void {
    $e->words[] = 'typed';
}, 2);
osc_add_filter_like('ed_words', [EdListener::class, 'typedWords'], 6);
osc_add_filter_like('ed_words', [EdListener::class, 'oldWords'], 8);
osc_add_filter_like('ed_words', static function ($words) {
    $words[] = 'untyped';

    return $words;
}, 1);
$events->listen(EdWords::class, static function (EdWords $e): void {
    $e->words[] = 'direct';
}, 7);
pin('nothing is built when a pair is added through osc_add_filter', 0, EdListener::$built);
pin(
    'old and typed callbacks on one name run in one list, by priority',
    ['untyped', 'typed', 'old:bo', 'typed-pair', 'direct', 'old-pair:bo'],
    $events->dispatch(new EdWords('bo'))->words
);
check('hasHook() sees callbacks on an owned name', Plugins::hasHook('ed_words'));
pin('callbacks() lists them by priority', 5, count(Plugins::callbacks('ed_words')));
check('callbacks() puts each in its priority place', Plugins::callbacks('ed_words')[2] === $old);
check('getActive() does not carry owned names', !isset(Plugins::getActive()['ed_words']));

osc_add_filter_like('ed_words', $old, 9);
pin('the same callback on the same name is added once', 5, count(Plugins::callbacks('ed_words')));
Plugins::removeHook('ed_words', $old);
pin('removeHook() takes an old callback off an owned name', 4, count(Plugins::callbacks('ed_words')));
check('and it no longer runs', !in_array('old:bo', $events->dispatch(new EdWords('bo'))->words, true));
Plugins::removeHook('ed_words', [EdListener::class, 'typedWords']);
check('removeHook() takes a pair off too', !in_array('typed-pair', $events->dispatch(new EdWords('bo'))->words, true));

$pinged = [];
osc_add_filter_like('ed_ping', static function ($who) use (&$pinged): void {
    $pinged[] = 'old:' . $who;
}, 5);
osc_add_filter_like('ed_ping', static function (EdWords $e) use (&$pinged): void {
    $pinged[] = 'typed:' . $e->who;
    $e->stopPropagation();
}, 4);
$events->dispatch(new EdWords('cy'));
pin('a typed listener that stops the event keeps later old callbacks from running', ['typed:cy'], $pinged);
check('a name nothing owns or uses has no hook', !Plugins::hasHook('ed_unused') && $bridge->eventFor('ed_unused') === null);

$probe = new EdWords();
check('an invokable typed with the event takes it', HookBridge::takesEvent(new EdInvokeTyped(), $probe));
check('an old-style invokable does not', !HookBridge::takesEvent(new EdInvokeOld(), $probe));
check('a Class::method string typed with the event takes it', HookBridge::takesEvent(EdStringTyped::class . '::typedStatic', $probe));
check('a union type naming the event takes it', HookBridge::takesEvent(static function (EdWords|null $e): void {
}, $probe));
check('a __call method is treated as old-style', !HookBridge::takesEvent([new EdMagic(), 'foo'], $probe));
check('a __callStatic string is treated as old-style', !HookBridge::takesEvent(EdMagic::class . '::bar', $probe));

foreach (['ed_words', 'ed_ping'] as $name) {
    foreach (Plugins::callbacks($name) as $fn) {
        Plugins::removeHook($name, $fn);
    }
}
osc_add_filter_like('ed_words', new EdInvokeTyped(), 1);
osc_add_filter_like('ed_words', new EdInvokeOld(), 2);
osc_add_filter_like('ed_words', EdStringTyped::class . '::typedStatic', 3);
osc_add_filter_like('ed_words', static function (EdWords|null $e): void {
    $e->words[] = 'union';
}, 4);
osc_add_filter_like('ed_words', [new EdMagic(), 'foo'], 5);
osc_add_filter_like('ed_words', EdMagic::class . '::bar', 6);
pin(
    'invokables, strings, unions and magic methods each get the right arguments',
    ['invoke-typed', 'invoke-old:di', 'string-typed', 'union', 'magic:di', 'magic-static:di', 'direct'],
    $events->dispatch(new EdWords('di'))->words
);

$warned = '';
set_error_handler(static function (int $no, string $msg) use (&$warned): bool {
    $warned = $msg;

    return true;
}, E_USER_WARNING);
osc_add_filter_like('ed_ping', 'ed_no_such_function', 1);
osc_add_filter_like('ed_ping', static function ($who) use (&$pinged): void {
    $pinged[] = 'after-bad:' . $who;
}, 2);
$pinged = [];
$events->dispatch(new EdWords('ev'));
restore_error_handler();
check('a non-callable added with osc_add_hook on an owned name warns', strpos($warned, 'Invalid callable on hook ed_ping') !== false);
pin('and the callbacks after it still run', ['after-bad:ev'], $pinged);
Plugins::removeHook('ed_ping', 'ed_no_such_function');

Plugins::addHook('ed_plain', static fn ($v) => $v . '!', 5);
pin('a name no event owns keeps the old path', 'hi!', Plugins::applyFilter('ed_plain', 'hi'));

harness_section('Bridge: one callback on two names');

foreach (['ed_words', 'ed_ping'] as $name) {
    foreach (Plugins::callbacks($name) as $fn) {
        Plugins::removeHook($name, $fn);
    }
}
$runs  = [];
$typed = static function (EdWords $e) use (&$runs): void {
    $runs[] = 'typed';
};
$old = static function ($v = null) use (&$runs) {
    $runs[] = 'old';

    return $v;
};
foreach (['ed_words', 'ed_ping'] as $name) {
    osc_add_filter_like($name, $typed);
    osc_add_filter_like($name, $old);
}
$events->dispatch(new EdWords());
pin('a typed callback on two names of one event runs once; an old one runs per name', ['typed', 'old', 'old'], $runs);
check('both names still list the typed callback', in_array($typed, Plugins::callbacks('ed_words'), true) && in_array($typed, Plugins::callbacks('ed_ping'), true));
Plugins::removeHook('ed_ping', $typed);
$runs = [];
$events->dispatch(new EdWords());
pin('removing it from one name removes it from both', ['old', 'old'], $runs);
check('and neither name lists it', !in_array($typed, Plugins::callbacks('ed_words'), true) && !in_array($typed, Plugins::callbacks('ed_ping'), true));

$other = new HookBridge(new Dispatcher(new Container()));
$other->claim(['ed_words' => EdWords::class]);
check('a new bridge keeps names claimed by the first', HookBridge::claims('ed_ping'));
$thrown = false;
try {
    $other->claim(['ed_ping' => EdWords::class, 'ed_words' => EdRival::class]);
} catch (LogicException $e) {
    $thrown = true;
}
check('a later map cannot change a hook owner', $thrown);
pin('a conflicting map adds none of its names', ['ed_words' => EdWords::class], $other->owners());
$other->claim(['ed_ping' => EdWords::class]);
pin('a second map extends the first', ['ed_words' => EdWords::class, 'ed_ping' => EdWords::class], $other->owners());

Container::use($root);

/**
 * osc_add_filter() as hPlugins.php defines it, without loading the helpers.
 *
 * @param mixed $fn
 */
function osc_add_filter_like(string $hook, $fn, int $priority = 5): void
{
    Plugins::addHook($hook, $fn, $priority);
}

exit(harness_result());
