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
 * Pins what saving an email template writes: every posted locale's subject and message,
 * nothing at all when no locale has a subject, and never the internal name -- core finds
 * a template to send by that name.
 *
 * DB-free: the page store records its calls instead of writing.  Usage:  php tests/unit/mail/admin-email-save.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminEmails.php';

/** Records every write, so a pin can say exactly what a save touched. */
$recorder = static fn (): Page => new class () extends Page {
    public array $calls = array();

    public function __construct()
    {
    }

    public function updateDescription($id, $locale, $title, $text)
    {
        $this->calls[] = array('updateDescription', $id, $locale, $title, $text);
    }

    public function updateInternalName($id, $name)
    {
        $this->calls[] = array('updateInternalName', $id, $name);
    }
};

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

harness_section('reading the posted form');

pin(
    'each locale gets its subject and message',
    array(
        'en_US' => array('s_title' => 'Hi', 's_text' => '<p>Hello</p>'),
        'hi_IN' => array('s_title' => '', 's_text' => ''),
    ),
    CAdminEmails::descriptions(array(
        'page'            => 'emails',
        'id'              => '4',
        's_internal_name' => 'renamed',
        'en_US#s_title'   => 'Hi',
        'en_US#s_text'    => '<p>Hello</p>',
        'hi_IN#s_title'   => '',
        'hi_IN#s_text'    => '',
    ))
);
pin(
    'an array smuggled in under a locale field is dropped',
    array(),
    CAdminEmails::descriptions(array('en_US#s_title' => array('x')))
);

harness_section('saving');

$pages = $recorder();
$saved = CAdminEmails::save(4, array(
    'en_US' => array('s_title' => 'Hi', 's_text' => '<p>Hello</p>'),
    'hi_IN' => array('s_title' => '', 's_text' => ''),
), $pages);
pin('a template with one subject saves', true, $saved);
pin(
    'every posted locale is written, the empty one too',
    array(
        array('updateDescription', 4, 'en_US', 'Hi', '<p>Hello</p>'),
        array('updateDescription', 4, 'hi_IN', '', ''),
    ),
    $pages->calls
);

$pages = $recorder();
pin(
    'a template with no subject in any locale is refused',
    false,
    CAdminEmails::save(4, array(
        'en_US' => array('s_title' => '', 's_text' => '<p>Hello</p>'),
        'hi_IN' => array('s_title' => '', 's_text' => ''),
    ), $pages)
);
pin('and nothing is written', array(), $pages->calls);

$pages = $recorder();
CAdminEmails::save(4, array('en_US' => array('s_title' => 'Hi')), $pages);
pin(
    'a locale posted without a message is written with an empty one',
    array(array('updateDescription', 4, 'en_US', 'Hi', '')),
    $pages->calls
);

$pages = $recorder();
CAdminEmails::save(4, CAdminEmails::descriptions(array(
    's_internal_name' => 'renamed',
    'en_US#s_title'   => 'Hi',
    'en_US#s_text'    => 'Body',
)), $pages);
pin(
    'a posted internal name is never written',
    array(),
    array_values(array_filter($pages->calls, static fn ($call) => $call[0] === 'updateInternalName'))
);

// The editor shows a language that is off when the template has text in it. The save takes
// whatever locales are posted, so that edit is kept and a locale not posted is left alone.
$pages = $recorder();
CAdminEmails::save(4, CAdminEmails::descriptions(array(
    'en_GB#s_title' => 'Hi',
    'en_GB#s_text'  => '<p>Copied over.</p>',
    'en_US#s_title' => 'Hi, edited while off',
    'en_US#s_text'  => '<p>Edited while off.</p>',
)), $pages);
pin(
    'an off language that is posted is written; one not posted is not touched',
    array(
        array('updateDescription', 4, 'en_GB', 'Hi', '<p>Copied over.</p>'),
        array('updateDescription', 4, 'en_US', 'Hi, edited while off', '<p>Edited while off.</p>'),
    ),
    $pages->calls
);

exit(harness_result());
