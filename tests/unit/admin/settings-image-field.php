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
 * Pins the 'image' field of a declared settings page: what a spec may say, what the page
 * draws, every way a save can change the stored image, and osc_settings_image_url().
 *
 * Every failure here is quiet on a live site: a replaced logo whose old file is never
 * deleted, a rejected save that still uploads, a remove box that deletes a listing photo a
 * hand-edited preference pointed at, or a front-end call to the save pipeline that uploads.
 *
 * DB-backed, with real images. The front-end context runs in a child process, because
 * OC_ADMIN is a constant.
 *
 * Usage:  php tests/unit/admin/settings-image-field.php
 */

namespace mindstellar\settings {

    // CLI has no real uploads; SettingsImage calls this unqualified, so the namespaced stub wins.
    function is_uploaded_file($file): bool
    {
        return $file !== '' && strpos($file, 'not-uploaded') === false;
    }
}

namespace {

    $front = getenv('SETTINGS_IMAGE_FRONT') === '1';
    define('OC_ADMIN', !$front);

    require_once __DIR__ . '/../../lib/boot.php';
    require_once __DIR__ . '/../../lib/harness.php';
    require_once __DIR__ . '/../../lib/scratchdb.php';
    require_once __DIR__ . '/../../lib/seeds.php';
    require_once __DIR__ . '/../../lib/settings-kit.php';

    use mindstellar\admin\ui\FormSpec;
    use mindstellar\admin\ui\SettingsForm;
    use mindstellar\model\Resource;
    use mindstellar\settings\SettingsPageRegistry;

    $admin = scratchdb_session($front ? 'osc_settings_image_front' : 'osc_settings_image');
    // Ids below this are the rows image_seed() writes.
    $admin->query('ALTER TABLE ' . DB_TABLE_PREFIX . 't_resource AUTO_INCREMENT = 100');
    $root      = seed_admin($admin);
    $moderator = seed_admin($admin, 'mod', array('b_moderator' => 1));
    test_sign_in_admin($root);
    osc_set_preference('maxSizeKb', '100');

    $GLOBALS['db']        = $admin;
    $GLOBALS['tmp']       = test_temp_dir('images');
    $GLOBALS['events']    = array();
    $GLOBALS['hooks']     = array();
    $GLOBALS['lastId']    = 0;
    $GLOBALS['prefFails'] = false;

    // An upload the uploader starts, what it stored, and a delete with the logo stored at that moment.
    osc_add_filter('upload_image_extension', static function ($extension) {
        $GLOBALS['events'][] = array('upload');

        return $extension;
    });
    osc_add_hook('uploaded_resource', static function ($row): void {
        $GLOBALS['events'][] = array('uploaded', $row['s_owner_type'], (int) $row['i_owner_id']);
        $GLOBALS['lastId']   = (int) $row['pk_i_id'];
    });
    osc_add_hook('delete_resource', static function ($row): void {
        $GLOBALS['events'][] = array('delete', (int) $row['pk_i_id']);
        $GLOBALS['events'][] = array('logo-then', settings_stored('brand')['logo'] ?? null);
    });
    foreach (array('admin_form_after_save', 'admin_form_save_failed') as $hook) {
        osc_add_hook($hook, static function (...$args) use ($hook): void {
            $GLOBALS['hooks'][] = array($hook, $args);
        });
    }

    /** Settings that cannot be written, as when the table is read only. */
    final class UnwritablePreference extends Preference
    {
        public function replace($key, $value, $section = 'osclass', $type = 'STRING')
        {
            return false;
        }
    }

    /** Register a page, returning the exception message when the spec is refused. */
    function image_register(string $id, array $spec): ?string
    {
        try {
            SettingsPageRegistry::getInstance()->register($id, $spec);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** A stored image with no file behind it. */
    function image_seed(int $id, string $ownerType = 'setting'): void
    {
        seed_resource($GLOBALS['db'], $ownerType, 0, array(
            'pk_i_id'        => $id,
            's_extension'    => 'png',
            's_content_type' => 'image/png',
            's_path'         => 'oc-content/uploads/' . $ownerType . '/0/',
        ));
        (new Resource())->invalidateOwnerCache($ownerType, 0);
    }

    /** The ids in t_resource. */
    function image_ids(): array
    {
        return array_map('intval', array_column($GLOBALS['db']->query('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_resource ORDER BY pk_i_id')->fetch_all(MYSQLI_ASSOC), 'pk_i_id'));
    }

    /**
     * One posted file, as PHP puts it in $_FILES: a real picture, unless its name says it is not one.
     * The uploader cannot write a size of one named uploader-fails.
     */
    function image_file(string $name, int $sizeKb = 10, int $error = UPLOAD_ERR_OK, int $width = 40): array
    {
        $tmp = $name === '' ? '' : $GLOBALS['tmp'] . $name;
        if (str_starts_with($name, 'not-an-image')) {
            file_put_contents($tmp, 'text');
        } elseif ($name !== '') {
            imagepng(imagecreatetruecolor($width, intdiv($width, 2)), $tmp);
        }
        if (str_starts_with($name, 'uploader-fails') && !is_dir($tmp . '_normal')) {
            mkdir($tmp . '_normal');
        }

        return array('name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'size' => $sizeKb * 1024, 'error' => $error);
    }

    /**
     * Put a submission and a stored preference in place, then save.
     *
     * @param array<string,mixed> $preferences section/key => stored value
     */
    function image_save(string $pageId, array $params, array $files, array $preferences = array()): array
    {
        image_store($preferences);
        $_FILES = $files;
        settings_request($params);
        $GLOBALS['events'] = array();
        $GLOBALS['hooks']  = array();
        $GLOBALS['before'] = image_written(array());
        $real              = $GLOBALS['prefFails'] ? test_instance(Preference::class, new UnwritablePreference()) : null;
        $result            = osc_settings_save($pageId);
        if ($real !== null) {
            test_instance(Preference::class, $real);
        }

        return $result;
    }

    /** Make these the only stored values of the pages: section/key => value. */
    function image_store(array $preferences): void
    {
        settings_clear();
        foreach ($preferences as $key => $value) {
            osc_set_preference(explode('/', $key)[1], $value, explode('/', $key)[0]);
        }
    }

    /** What the last save wrote: the settings that are not as they were before it. */
    function image_written(?array $before = null): array
    {
        $now = array();
        foreach (array_keys(SettingsPageRegistry::getInstance()->all()) as $section) {
            foreach (settings_stored($section) as $name => $value) {
                $now[$section . '/' . $name] = $value;
            }
        }

        return array_diff_assoc($now, $before ?? $GLOBALS['before']);
    }

    /** The events of one kind, in order. */
    function image_events(string $kind): array
    {
        return array_values(array_filter($GLOBALS['events'], static fn ($e) => $e[0] === $kind));
    }

    /** The values the named hook was last handed. */
    function image_hook_values(string $hook): ?array
    {
        $found = null;
        foreach ($GLOBALS['hooks'] as [$name, $args]) {
            if ($name === $hook) {
                $found = $hook === 'admin_form_save_failed' ? $args[2] : $args[1];
            }
        }

        return $found;
    }

    function image_render(string $pageId, array $values): string
    {
        ob_start();
        SettingsForm::render(osc_settings_page($pageId), $values);

        return (string)ob_get_clean();
    }

    (new FormSpec('brand'))
        ->title('Brand')
        ->checkbox('show_logo', 'Show a logo')
        ->image('logo', 'Logo', 'Shown in the header.')->dependsOn('show_logo')
        ->image('icon', 'Icon')->required()
        ->text('tagline', 'Tagline')
        ->number('width', 'Width')->set('min', 1)
        ->register();

    if ($front) {
        harness_section('front end: the save pipeline cannot upload or delete');
        image_seed(5);
        image_seed(6);
        $stored = array('brand/show_logo' => '1', 'brand/logo' => '5', 'brand/icon' => '6');
        $result = image_save(
            'brand',
            array('show_logo' => '1', 'logo_remove' => '1', 'width' => '3'),
            array('icon' => image_file('front.png')),
            $stored
        );
        pin('the save reports no error', array(), $result['errors']);
        pin('nothing is uploaded', array(), image_events('upload'));
        pin('nothing is deleted', array(), image_events('delete'));
        pin('the stored logo is untouched', '5', settings_stored('brand')['logo']);
        pin('the stored icon is untouched', '6', settings_stored('brand')['icon']);
        pin('both resources are still there', array(5, 6), image_ids());

        harness_section('front end: reading still works');
        osc_set_preference('icon', '6', 'folio-unregistered');
        pin('osc_settings_image_url() answers', 'http://localhost/oc-content/uploads/setting/0/5.png', osc_settings_image_url('brand', 'logo'));
        pin('an unregistered page reads its own section', 'http://localhost/oc-content/uploads/setting/0/6_thumbnail.png', osc_settings_image_url('folio-unregistered', 'icon', 'thumbnail'));

        exit(harness_result());
    }

    harness_section('registry and builder');
    check('image is a field type', in_array('image', SettingsPageRegistry::FIELD_TYPES, true));
    pin(
        'the builder writes the array a hand would',
        array('groups' => array(array('fields' => array(array('type' => 'image', 'name' => 'logo', 'label' => 'Logo', 'help' => 'Hint'))))),
        osc_admin_form('t')->image('logo', 'Logo', 'Hint')->toArray()
    );
    check('the brand page registered', osc_settings_page('brand') !== null);
    check('required, depends, column and max_kb are accepted', image_register('ok1', array('title' => 'X', 'fields' => array(
        array('type' => 'checkbox', 'name' => 'on'),
        array('type' => 'image', 'name' => 'a', 'required' => true, 'depends' => 'on', 'column' => 'a_key', 'max_kb' => 50, 'help' => 'H'),
    ))) === null);
    foreach (array('default' => 'x', 'sanitize' => 'trim', 'validate' => 'trim', 'persist' => false, 'write_only' => true) as $key => $value) {
        pin(
            'an image refuses ' . $key,
            'SettingsPageRegistry: page "no-' . $key . '" field "a" is an image and cannot set ' . $key,
            image_register('no-' . $key, array('title' => 'X', 'fields' => array(array('type' => 'image', 'name' => 'a', $key => $value))))
        );
    }
    foreach (array('zero' => 0, 'a string' => '50', 'negative' => -1) as $label => $value) {
        pin(
            'max_kb of ' . $label . ' is refused',
            'SettingsPageRegistry: page "kb-' . $value . '" field "a" max_kb must be a positive integer',
            image_register('kb-' . $value, array('title' => 'X', 'fields' => array(array('type' => 'image', 'name' => 'a', 'max_kb' => $value))))
        );
    }
    pin(
        'max_kb on a field that takes no file is refused',
        'SettingsPageRegistry: page "kb-text" field "a" cannot set max_kb: only an image field takes a file',
        image_register('kb-text', array('title' => 'X', 'fields' => array(array('type' => 'text', 'name' => 'a', 'max_kb' => 5))))
    );
    pin(
        'a table store is refused',
        'SettingsPageRegistry: page "tbl" field "a" is an image, which only a preference page stores',
        image_register('tbl', array('title' => 'X', 'store' => array('table' => 't_x', 'pk' => 'pk_i_id'), 'fields' => array(array('type' => 'image', 'name' => 'a'))))
    );
    pin(
        'an image cannot be a depends master',
        'SettingsPageRegistry: page "master" field "b" depends on image field "a", which is not a switch',
        image_register('master', array('title' => 'X', 'fields' => array(
            array('type' => 'image', 'name' => 'a'),
            array('type' => 'text', 'name' => 'b', 'depends' => 'a'),
        )))
    );
    pin(
        'a field named like the remove box is refused',
        'SettingsPageRegistry: page "clash" field "a_remove" clashes with the remove box of image field "a"',
        image_register('clash', array('title' => 'X', 'fields' => array(
            array('type' => 'image', 'name' => 'a'),
            array('type' => 'checkbox', 'name' => 'a_remove'),
        )))
    );

    harness_section('render');
    image_seed(7);
    $empty = image_render('brand', array('show_logo' => true, 'logo' => '', 'icon' => '', 'tagline' => '', 'width' => ''));
    check('a page with an image field posts multipart without asking', strpos($empty, 'enctype="multipart/form-data"') !== false, $empty);
    check('the file input takes images', strpos($empty, '<input type="file" id="field-logo" name="logo" class="visually-hidden field-image-input" accept="image/*" />') !== false, $empty);
    check('an empty required image asks the browser for one', strpos($empty, 'name="icon" class="visually-hidden field-image-input" accept="image/*" required />') !== false, $empty);
    check('nothing stored draws no preview', strpos($empty, '<img') === false, $empty);
    check('nothing stored draws no remove box', strpos($empty, '_remove') === false, $empty);

    $stored = image_render('brand', array('show_logo' => true, 'logo' => 7, 'icon' => 999, 'tagline' => '', 'width' => ''));
    check(
        'a stored image draws its thumbnail',
        strpos($stored, '<img class="field-image-preview" src="http://localhost/oc-content/uploads/setting/0/7_thumbnail.png" alt="Logo" />') !== false,
        $stored
    );
    check('and a remove box under the field\'s own name', strpos($stored, 'name="logo_remove" value="1"') !== false, $stored);
    check('a stored required image no longer asks the browser for a file', strpos($stored, 'name="icon" class="" accept="image/*" required') === false, $stored);
    check('an id with no resource behind it draws no preview', substr_count($stored, '<img') === 1, $stored);
    check('but can still be cleared', strpos($stored, 'name="icon_remove"') !== false, $stored);

    image_register('plain', array('title' => 'Plain', 'fields' => array(array('type' => 'text', 'name' => 'a'))));
    check('a page with no image field stays urlencoded', strpos(image_render('plain', array('a' => '')), 'enctype') === false);

    harness_section('save: a first upload');
    $base   = array('brand/show_logo' => '1', 'brand/icon' => '7');
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2'), array('logo' => image_file('a.png', width: 2000)), $base);
    pin('no error', array(), $result['errors']);
    pin('the file goes through the uploader as a settings image', array(array('uploaded', 'setting', 0)), image_events('uploaded'));
    $newId = $GLOBALS['lastId'];
    pin('the new id is stored', (string)$newId, settings_stored('brand')['logo'] ?? null);
    pin('and counted as a change', true, $result['updated'] >= 1);
    pin('nothing is deleted', array(), image_events('delete'));
    pin('the after_save hook is handed the resource id', $newId, image_hook_values('admin_form_after_save')['logo'] ?? null);
    $size = static fn (string $variant): array => array_slice(getimagesize(osc_uploads_path() . 'setting/0/' . $newId . $variant . '.png') ?: array(), 0, 2);
    pin('a logo is fitted, never padded onto the listing photo canvas', array(1600, 800), $size(''));
    pin('at its own sizes, not the listing photo sizes', array(array(800, 400), array(240, 120)), array($size('_preview'), $size('_thumbnail')));

    harness_section('save: replacing a stored image');
    image_seed(8);
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2'), array('logo' => image_file('b.png')), $base + array('brand/logo' => '8'));
    $newId  = $GLOBALS['lastId'];
    pin('no error', array(), $result['errors']);
    pin('the new id replaces the old one', (string)$newId, settings_stored('brand')['logo']);
    pin('the old image is deleted', array(array('delete', 8)), image_events('delete'));
    pin('and only after the new id was written', array(array('logo-then', (string) $newId)), image_events('logo-then'));

    harness_section('save: nothing posted');
    image_seed(9);
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2'), array(), $base + array('brand/logo' => '9', 'brand/width' => '2', 'brand/tagline' => ''));
    pin('no error', array(), $result['errors']);
    pin('the stored id is kept', '9', settings_stored('brand')['logo']);
    pin('which is not a change', 0, $result['updated']);
    pin('no uploader call at all', array(), array_merge(image_events('upload'), image_events('delete')));
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2'), array('logo' => image_file('', 0, UPLOAD_ERR_NO_FILE)), $base + array('brand/logo' => '9'));
    pin('an empty file input is the same as none', array('9', array()), array(settings_stored('brand')['logo'], image_events('upload')));

    harness_section('save: remove');
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2', 'logo_remove' => '1'), array(), $base + array('brand/logo' => '9'));
    pin('no error', array(), $result['errors']);
    pin('the stored image is deleted', array(array('delete', 9)), image_events('delete'));
    pin('and the field stored empty', '', settings_stored('brand')['logo']);
    image_seed(10);
    image_save('brand', array('show_logo' => '1', 'width' => '2', 'logo_remove' => '1'), array('logo' => image_file('c.png')), $base + array('brand/logo' => '10'));
    pin('a new file and the remove box together replace rather than clear', (string)$GLOBALS['lastId'], settings_stored('brand')['logo']);
    image_seed(11, 'user');
    image_save('brand', array('show_logo' => '1', 'width' => '2', 'logo_remove' => '1'), array(), $base + array('brand/logo' => '11'));
    pin('an id naming somebody else\'s resource is never deleted', array(), image_events('delete'));
    check('and the avatar is still there', in_array(11, image_ids(), true));

    harness_section('save: a refused file');
    image_seed(12);
    $withLogo = $base + array('brand/logo' => '12');
    $refusals = array(
        'not an image'           => array(image_file('not-an-image.png'), 'Logo is not a valid image'),
        'over the site limit'    => array(image_file('big.png', 101), 'Logo must be 100 KB or smaller'),
        'over PHP\'s limit'      => array(image_file('big.png', 1, UPLOAD_ERR_INI_SIZE), 'Logo must be 100 KB or smaller'),
        'not an uploaded file'   => array(image_file('not-uploaded.png'), 'Logo could not be uploaded'),
        'a partial upload'       => array(image_file('p.png', 1, UPLOAD_ERR_PARTIAL), 'Logo could not be uploaded'),
        'refused by the uploader' => array(image_file('uploader-fails.png'), 'Logo is not a valid image'),
    );
    $started = array();
    foreach ($refusals as $label => [$file, $message]) {
        $result = image_save('brand', array('show_logo' => '1', 'width' => '2'), array('logo' => $file), $withLogo);
        pin($label . ': the save is refused with a field error', array($message), $result['errors']);
        pin($label . ': nothing is written', array(), image_written());
        pin($label . ': nothing is deleted', array(), image_events('delete'));
        pin($label . ': the page redraws the stored image', 12, $result['values']['logo']);
        $started[] = count(image_events('upload'));
    }
    pin('only the uploader refusal reached the uploader', array(0, 0, 0, 0, 0, 1), $started);

    $result = image_save('brand', array('show_logo' => '1', 'width' => '0'), array('logo' => image_file('d.png')), $withLogo);
    pin('another field\'s error means no upload at all', array(array('Width must be 1 or more'), array()), array($result['errors'], image_events('upload')));

    harness_section('save: max_kb');
    image_register('sized', array('title' => 'Sized', 'fields' => array(
        array('type' => 'image', 'name' => 'big', 'label' => 'Big', 'max_kb' => 500),
        array('type' => 'image', 'name' => 'small', 'label' => 'Small', 'max_kb' => 50),
    )));
    $result = image_save('sized', array(), array('big' => image_file('e.png', 200)));
    pin('a field\'s max_kb lifts the site limit', array(array(), 1), array($result['errors'], count(image_events('upload'))));
    $result = image_save('sized', array(), array('small' => image_file('f.png', 60)));
    pin('and lowers it', array('Small must be 50 KB or smaller'), $result['errors']);
    $result = image_save('sized', array(), array('big' => image_file('n.png'), 'small' => image_file('uploader-fails.png')));
    pin('one upload failing refuses the save', array('Small is not a valid image'), $result['errors']);
    pin('and deletes the other one it already stored', array(array('delete', $GLOBALS['lastId'])), image_events('delete'));
    pin('so nothing is written', array(), image_written());

    harness_section('save: required');
    $noIcon = array('brand/show_logo' => '1');
    $result = image_save('brand', array('width' => '2'), array(), $noIcon);
    pin('an empty required image with no upload is an error', array('Icon cannot be left empty'), $result['errors']);
    $result = image_save('brand', array('width' => '2'), array('icon' => image_file('g.png')), $noIcon);
    pin('an upload satisfies it', array(), $result['errors']);
    image_seed(13);
    $result = image_save('brand', array('width' => '2'), array(), array('brand/icon' => '13'));
    pin('so does an image already stored', array(), $result['errors']);
    $result = image_save('brand', array('width' => '2', 'icon_remove' => '1'), array(), array('brand/icon' => '13'));
    pin('removing a required image is refused', array('Icon cannot be left empty'), $result['errors']);
    pin('and deletes nothing', array(array(), '13'), array(image_events('delete'), settings_stored('brand')['icon']));
    pin('the failed hook sees the stored id, not the cleared one', 13, image_hook_values('admin_form_save_failed')['icon'] ?? null);
    $result = image_save('brand', array('width' => '2'), array('icon' => image_file('not-an-image.png')), $noIcon);
    pin('a refused file on an empty required image reports once', array('Icon is not a valid image'), $result['errors']);

    harness_section('save: depends');
    image_seed(14);
    $result = image_save('brand', array('width' => '2', 'logo_remove' => '1'), array('logo' => image_file('h.png')), array('brand/icon' => '7', 'brand/logo' => '14'));
    pin('master off: no error', array(), $result['errors']);
    pin('master off: the posted file is ignored', array(), image_events('upload'));
    pin('master off: the remove box is ignored', array(), image_events('delete'));
    pin('master off: the stored image is untouched', '14', settings_stored('brand')['logo']);
    $result = image_save('brand', array('width' => '2'), array('logo' => image_file('not-an-image.png')), array('brand/icon' => '7'));
    pin('master off: a bad file is not even checked', array(), $result['errors']);

    harness_section('save: the write does not land');
    image_seed(15);
    $GLOBALS['prefFails'] = true;
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2'), array('logo' => image_file('i.png')), $base + array('brand/logo' => '15'));
    $GLOBALS['prefFails'] = false;
    $newId = $GLOBALS['lastId'];
    pin('the new upload is deleted and the old one kept', array(array('delete', $newId)), image_events('delete'));
    check('the old resource is still there', in_array(15, image_ids(), true));

    image_seed(16);
    $beforeSaw = null;
    $drop      = static function (array $values) use (&$beforeSaw) {
        $beforeSaw = $values['logo'] ?? null;
        unset($values['logo']);

        return $values;
    };
    osc_add_filter('admin_form_before_save', $drop);
    image_save('brand', array('show_logo' => '1', 'width' => '2'), array('logo' => image_file('j.png')), $base + array('brand/logo' => '16'));
    osc_remove_filter('admin_form_before_save', $drop);
    $newId = $GLOBALS['lastId'];
    pin('before_save is handed the new resource id', $newId, $beforeSaw);
    pin('a listener dropping it leaves the old image stored', '16', settings_stored('brand')['logo']);
    pin('and the orphaned upload is deleted', array(array('delete', $newId)), image_events('delete'));

    harness_section('save: only an admin with the page\'s capability');
    image_seed(17);
    test_sign_in_admin(0);
    $result = image_save('brand', array('show_logo' => '1', 'width' => '2', 'logo_remove' => '1'), array('icon' => image_file('k.png')), $base + array('brand/logo' => '17'));
    test_sign_in_admin($root);
    pin('signed out: no upload and no delete', array(), array_merge(image_events('upload'), image_events('delete')));
    pin('signed out: the stored ids are untouched', array('17', '7'), array(settings_stored('brand')['logo'], settings_stored('brand')['icon']));

    test_sign_in_admin($moderator);
    image_save('brand', array('show_logo' => '1', 'width' => '2', 'logo_remove' => '1'), array('icon' => image_file('l.png')), $base + array('brand/logo' => '17'));
    pin('a moderator on an administrator page: no upload and no delete', array(), array_merge(image_events('upload'), image_events('delete')));
    image_register('mod', array('title' => 'Mod', 'capability' => 'moderator', 'fields' => array(array('type' => 'image', 'name' => 'pic'))));
    image_save('mod', array(), array('pic' => image_file('m.png')));
    pin('a moderator on a moderator page may upload', 1, count(image_events('upload')));
    test_sign_in_admin($root);

    harness_section('osc_settings_image_url()');
    image_seed(18);
    image_store(array('brand/logo' => '18', 'brand/tagline' => '18', 'folio/logo' => '18', 'brand/icon' => '999'));
    pin('the main image', 'http://localhost/oc-content/uploads/setting/0/18.png', osc_settings_image_url('brand', 'logo'));
    pin('the thumbnail', 'http://localhost/oc-content/uploads/setting/0/18_thumbnail.png', osc_settings_image_url('brand', 'logo', 'thumbnail'));
    pin('the preview', 'http://localhost/oc-content/uploads/setting/0/18_preview.png', osc_settings_image_url('brand', 'logo', 'preview'));
    pin('a variant core does not write is empty', '', osc_settings_image_url('brand', 'logo', 'original'));
    pin('an id with no resource is empty', '', osc_settings_image_url('brand', 'icon'));
    pin('a field that is not an image is empty', '', osc_settings_image_url('brand', 'tagline'));
    pin('a name the registered page does not declare is empty', '', osc_settings_image_url('brand', 'nope'));
    pin('an unregistered page reads the preference in its own section', 'http://localhost/oc-content/uploads/setting/0/18.png', osc_settings_image_url('folio', 'logo'));
    osc_set_preference('logo', '', 'brand');
    pin('nothing stored is empty', '', osc_settings_image_url('brand', 'logo'));
    image_seed(19, 'item');
    osc_set_preference('logo', '19', 'folio');
    pin('an id naming a listing photo is empty', '', osc_settings_image_url('folio', 'logo'));

    harness_section('front end (child process)');
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);
    $out = array();
    $code = 0;
    exec('SETTINGS_IMAGE_FRONT=1 ' . $cmd . ' 2>&1', $out, $code);
    $childOk = 0;
    foreach ($out as $line) {
        if (preg_match('/^RESULT: (\d+) passed, 0 failed$/', $line, $m)) {
            $childOk = (int)$m[1];
        }
    }
    check('the front-end run passes', $code === 0 && $childOk === 8, implode("\n", $out));

    exit(harness_result());
}
