<?php

if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
}

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\admin\ListPaging;
use mindstellar\database\DbException;
use mindstellar\exception\NotFoundException;
use mindstellar\exception\RefusedException;
use mindstellar\location\CountryCode;
use mindstellar\location\LocationAdminQuery;
use mindstellar\location\LocationAdminView;
use mindstellar\location\LocationCatalog;
use mindstellar\location\LocationImporter;
use mindstellar\location\LocationImportJob;
use mindstellar\location\LocationNamesJob;
use mindstellar\location\LocationNamesRun;
use mindstellar\location\LocationNameStore;
use mindstellar\location\LocationQuery;
use mindstellar\location\LocationService;
use mindstellar\security\Demo;
use mindstellar\utility\AjaxResponse;

/**
 * Class CAdminSettingsLocations
 */
class CAdminSettingsLocations extends AdminSecBaseModel
{
    /** Forms the screen can show, as ?form=… */
    private const FORMS = array('add', 'edit', 'delete');

    /** Seconds an import or preview may run; the largest countries take under a minute. */
    private const IMPORT_TIME_LIMIT = 300;

    /** Session key holding a preview report between its POST and the page that shows it. */
    private const PREVIEW_SESSION = 'osc_location_preview';

    /**
     * Boots the admin controller and fires the init_admin_settings_locations hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_admin_settings_locations');
    }

    //Business Layer...

    /**
     * Routes the location actions: add/edit/delete for countries, regions and cities, plus the importer.
     * Without a write it renders the list, or only its list or form partial for `partial=list|form`.
     *
     * @return void
     * @throws \Exception
     */
    public function doModel()
    {
        $this->runWrite();

        $partial = Params::getParamString('partial');
        $tab     = Params::getParamString('tab') === 'data' ? 'data' : 'browse';

        // Import moved from a dialog to the Data tab.
        if ($partial === '' && Params::getParamString('form') === 'import') {
            $this->redirectTo($this->dataUrl());
        }

        // Old deep links named the country twice (country_code=IN&country=India).
        if ($partial === '' && Params::getParamString('country_code') !== '') {
            $this->redirectTo($this->listUrl(array(
                'country' => Params::getParamString('country_code'),
                'region'  => Params::getParamInt('region'),
            ) + $this->keep()));
        }

        if ($partial === 'data') {
            $this->_exportVariableToView('locationData', $this->dataModel());
            header('X-Osc-Partial: data');
            header('Cache-Control: no-store');
            osc_current_admin_theme_path('settings/locations/data.php');

            return;
        }

        $list = $this->listModel();
        $this->_exportVariableToView('locations', $list);
        $form = $this->formModel($list, $partial !== 'form');
        $this->_exportVariableToView('locationForm', $form);
        $this->_exportVariableToView('locationTab', $tab);
        $this->_exportVariableToView('locationData', $tab === 'data' && $partial === '' ? $this->dataModel() : null);

        if (!$list['found'] && $tab === 'browse') {
            http_response_code(404);
        }

        if ($partial === 'list' || $partial === 'form') {
            // An empty form partial is not marked, so the script falls back to a full page load.
            if ($partial === 'list' || $form !== null) {
                header('X-Osc-Partial: ' . $partial);
            }
            header('Cache-Control: no-store');
            osc_current_admin_theme_path('settings/locations/' . $partial . '.php');

            return;
        }

        $this->doView('settings/locations.php');
    }

    /**
     * Run the write a form asked for with `type`, if any. Each write answers the request itself.
     *
     * @return void
     */
    private function runWrite(): void
    {
        switch (Params::getParamString('type')) {
            case ('add_country'):
                $this->guard();
                $this->addCountry();
                break;
            case ('edit_country'):
                $this->guard();
                $this->editCountry();
                break;
            case ('delete_country'):
                $this->guard();
                $this->deleteLocations('country');
                break;
            case ('add_region'):
                $this->guard();
                $this->addRegion();
                break;
            case ('edit_region'):
                $this->guard();
                $this->editRegion();
                break;
            case ('delete_region'):
                $this->guard();
                $this->deleteLocations('region');
                break;
            case ('add_city'):
                $this->guard();
                $this->addCity();
                break;
            case ('edit_city'):
                $this->guard();
                $this->editCity();
                break;
            case ('delete_city'):
                $this->guard();
                $this->deleteLocations('city');
                break;
            case ('locations_import'):
                $this->guard();
                $this->importLocation();
                break;
            case ('locations_preview'):
                $this->guard();
                $this->previewLocation();
                break;
            case ('locations_names'):
                $this->guard();
                $this->fillNames();
                break;
        }
    }

    /**
     * The level on screen: its parent path, one page of rows and the totals.
     *
     * @return array<string,mixed>
     * @throws \mindstellar\database\DbException
     */
    private function listModel(): array
    {
        $query    = new LocationAdminQuery();
        $page     = ListPaging::page();
        $per      = self::perPage();
        $regionId = Params::getParamInt('region');
        $country  = strtoupper(trim(Params::getParamString('country_code') ?: Params::getParamString('country')));
        // Bound as a LIKE prefix and escaped on output, so read without the tag filter.
        $search = LocationAdminView::search(
            Params::getParamString('q', false, false, false),
            Params::getParamString('scope')
        );

        $model = array(
            'base'       => $this->listUrl(),
            'level'      => 'country',
            'found'      => true,
            'missing'    => null,
            'country'    => null,
            'region'     => null,
            'q'          => $search['q'],
            'scope'      => $search['scope'],
            'hits'       => null,
            'hitsMore'   => null,
            'levelTotal' => 0,
            'initials'   => null,
        );

        if ($regionId > 0) {
            $model['level'] = 'city';
            $fetch          = static fn (string $q, int $p, int $n = 0): array => $query->cities($regionId, $q, $p, $n ?: $per);
        } elseif ($country !== '') {
            $model['level'] = 'region';
            $fetch          = static fn (string $q, int $p, int $n = 0): array => $query->regions($country, $q, $p, $n ?: $per);
        } else {
            $fetch = static fn (string $q, int $p, int $n = 0): array => $query->countries($q, $p, $n ?: $per);
        }

        if ($search['scope'] === 'all') {
            // Everywhere lists no rows of this level; one is read for its parent and total.
            $result         = $fetch('', 1, 1);
            $result['rows'] = array();
            $split             = LocationAdminView::splitHits($query->searchAll($search['q'], LocationAdminView::HITS_PER_LEVEL + 1));
            $model['hits']     = $split['hits'];
            $model['hitsMore'] = $split['more'];
        } else {
            $result = $fetch($search['q'], $page);
            // A page past the end (after a delete, or a stale link) shows the last page instead.
            if ($result['rows'] === array() && $result['total'] > 0 && $page > 1) {
                $result = $fetch($search['q'], (int) ceil($result['total'] / $per));
            }
        }
        $model['levelTotal'] = $search['q'] === '' || $search['scope'] === 'all'
            ? $result['total']
            : $fetch('', 1, 1)['total'];

        if ($model['level'] !== 'country') {
            $parent = $result['parent'] ?? null;
            if ($parent === null) {
                $model['found']   = false;
                $model['missing'] = $model['level'] === 'city'
                    ? array('level' => 'region', 'id' => (string) $regionId)
                    : array('level' => 'country', 'id' => $country);
            } elseif ($model['level'] === 'city') {
                $model['region']  = array('id' => (int) $parent['id'], 'name' => (string) $parent['name']);
                $model['country'] = $parent['country'] === null ? null : array(
                    'code' => (string) $parent['country']['code'],
                    'name' => (string) ($parent['country']['name'] ?? $parent['country']['code']),
                );
            } else {
                $model['country'] = array('code' => (string) $parent['id'], 'name' => (string) $parent['name']);
            }
        }

        if ($model['found'] && LocationAdminView::showAlphabet($model['levelTotal'], $search['scope'])) {
            $model['initials'] = $query->initials(
                $model['level'],
                $model['level'] === 'city' ? $regionId : ($model['level'] === 'region' ? $country : null)
            );
        }

        return $model + array(
            'rows'  => $result['rows'],
            'total' => $result['total'],
            'page'  => $result['page'],
            'per'   => $result['per'],
        );
    }

    /**
     * The add/edit/delete/import form asked for with ?form=…, or null.
     *
     * @param array<string,mixed> $list       the list model the form belongs to
     * @param bool                $withCounts false when the script fetches the edit form's counts itself
     *
     * @return array<string,mixed>|null
     * @throws \mindstellar\database\DbException
     */
    private function formModel(array $list, bool $withCounts): ?array
    {
        $kind = Params::getParamString('form');
        if (!in_array($kind, self::FORMS, true) || !$list['found']) {
            return null;
        }

        $level = $list['level'];
        $form  = array('kind' => $kind, 'level' => $level, 'error' => null);
        $query = new LocationAdminQuery();

        switch ($kind) {
            case 'add':
                $form['names'] = LocationAdminView::nameFields(osc_get_locales(), array(), osc_language());
                break;
            case 'edit':
                $record = $query->record($level, Params::getParamString('id', false, false, false), $withCounts);
                if ($record === null) {
                    $form['error'] = __('This location no longer exists.');
                }
                $form['record'] = $record;
                $locales        = osc_get_locales();
                $form['names']  = $record === null || !LocationAdminView::hasNameFields($locales) ? array() : LocationAdminView::nameFields(
                    $locales,
                    (new LocationNameStore())->all($level, $record['id']),
                    osc_language()
                );
                break;
            case 'delete':
                $ids = Params::getParamArray('id', false, false, false);
                if ($ids === array() && Params::getParamString('id', false, false, false) !== '') {
                    $ids = array(Params::getParamString('id', false, false, false));
                }
                $form['ids'] = array();
                if ($ids === array()) {
                    $form['error'] = __('Select at least one location to delete.');
                    break;
                }
                try {
                    $impact = $query->impact($level, $ids);
                } catch (InvalidArgumentException $e) {
                    $form['error'] = $e->getCode() === LocationAdminQuery::ERR_TOO_MANY
                        ? __('Too many locations selected')
                        : __('Invalid location id');
                    break;
                }
                if ($impact['found'] < $impact['requested']) {
                    $form['error'] = __('Some of the selected locations no longer exist');
                    break;
                }
                $form['impact'] = $impact;
                $form['ids']    = array_values(array_unique(array_map(
                    static fn ($id): string => $level === 'country' ? strtoupper(trim((string) $id)) : (string) (int) $id,
                    $ids
                )));
                $form['record']  = count($form['ids']) === 1 ? $query->record($level, $form['ids'][0], false) : null;
                $form['confirm'] = LocationAdminView::confirmPhrase(
                    $impact,
                    $form['record'] === null ? null : (string) $form['record']['name']
                );
                break;
        }

        return $form;
    }

    /**
     * Demo sites refuse every write; every write needs a valid CSRF token.
     *
     * @return void
     */
    private function guard(): void
    {
        if (Demo::active()) {
            $this->respond('warning', Demo::message(), $this->backUrl());
        }
        // A fetch() caller reads the CSRF refusal as JSON rather than following a redirect.
        if ($this->isXhrRequest() && !defined('IS_AJAX')) {
            define('IS_AJAX', true);
        }
        osc_csrf_check();
    }

    /**
     * @return void
     */
    private function addCountry(): void
    {
        $countryCode = strtoupper(trim(Params::getParamString('c_country')));
        $countryName = trim(Params::getParamString('country'));

        // The add form's secondary button: take the country from the catalog instead.
        if (Params::getParamString('import_instead') === '1') {
            $status = $this->catalogStatus();
            switch (LocationAdminView::importInsteadRefusal($countryCode, $status)) {
                case 'malformed':
                    $this->respond('error', _m('The country code must be two letters, like IN or DE'), $this->listUrl());
                    // no break
                case 'unknown':
                    $this->respond(
                        'error',
                        sprintf(_m('The catalog has no country with the code %s. Add it by hand instead.'), $countryCode),
                        $this->listUrl()
                    );
                    // no break
                case 'installed':
                    $this->respond(
                        'error',
                        sprintf(
                            _m('%s is already installed. Preview its update on the Data tab before importing it again.'),
                            LocationAdminView::importOffer($countryCode, $status)['name']
                        ),
                        $this->dataUrl()
                    );
            }
            $this->runImport($countryCode, $this->listUrl());
        }

        $names = $this->postedNames();
        $this->write(
            static fn (LocationService $editor) => $editor->addCountry($countryCode, $countryName, $names),
            $this->listUrl(),
            _m('There were some problems adding the country')
        );
        $this->respond('ok', sprintf(_m('%s has been added as a new country'), $countryName), $this->listUrl());
    }

    /**
     * @return void
     */
    private function editCountry(): void
    {
        $code    = Params::getParamString('country_code');
        $name    = Params::getParamString('e_country');
        $slug    = Params::getParamString('e_country_slug');
        $back    = $this->listUrl($this->keep());
        $problem = _m('There were some problems editing the country');

        try {
            (new LocationService())->editCountry($code, $name, $slug, $this->postedNames());
        } catch (NotFoundException | DbException $e) {
            $this->respond('error', $problem, $back);
        } catch (RefusedException $e) {
            $this->respond('error', $e->getMessage(), $back);
        }
        $this->respond('ok', _m('Country has been edited'), $back);
    }

    /**
     * @return void
     */
    private function addRegion(): void
    {
        $regionName  = Params::getParamString('region');
        $countryCode = Params::getParamString('country_c_parent');
        $country     = Country::getInstance()->findByCode($countryCode);
        if (!isset($country['pk_c_code'])) {
            $this->respond('error', _m('This location no longer exists.'), $this->listUrl());
        }
        $back = $this->listUrl(array('country' => $country['pk_c_code']) + $this->keep());
        $names = $this->postedNames();
        $this->write(static fn (LocationService $editor) => $editor->addRegion($countryCode, $regionName, $names), $back);
        $this->respond('ok', sprintf(_m('%s has been added as a new region'), $regionName), $back);
    }

    /**
     * @return void
     */
    private function editRegion(): void
    {
        $newRegion = Params::getParamString('e_region');
        $regionId  = Params::getParamInt('region_id');
        $aRegion   = $regionId > 0 ? Region::getInstance()->findByPrimaryKey($regionId) : false;
        if (!is_array($aRegion)) {
            $this->respond('error', _m('This location no longer exists.'), $this->listUrl());
        }
        $back = $this->listUrl(array('country' => $aRegion['fk_c_country_code']) + $this->keep());
        $slug  = Params::getParamString('e_region_slug');
        $names = $this->postedNames();
        $this->write(static fn (LocationService $editor) => $editor->editRegion($regionId, $newRegion, $slug, $names), $back);
        $this->respond('ok', sprintf(_m('%s has been edited'), $newRegion), $back);
    }

    /**
     * @return void
     */
    private function addCity(): void
    {
        $regionId = Params::getParamInt('region_parent');
        $region   = $regionId > 0 ? Region::getInstance()->findByPrimaryKey($regionId) : false;
        $newCity  = Params::getParamString('city');
        if (!is_array($region)) {
            $this->respond('error', _m('This location no longer exists.'), $this->listUrl());
        }
        $back = $this->listUrl(array('country' => $region['fk_c_country_code'], 'region' => $regionId) + $this->keep());
        $names = $this->postedNames();
        $this->write(static fn (LocationService $editor) => $editor->addCity($regionId, $newCity, $names), $back);
        $this->respond('ok', sprintf(_m('%s has been added as a new city'), $newCity), $back);
    }

    /**
     * @return void
     */
    private function editCity(): void
    {
        $newCity = Params::getParamString('e_city');
        $cityId  = Params::getParamInt('city_id');
        $city    = $cityId > 0 ? City::getInstance()->findByPrimaryKey($cityId) : false;
        if (!is_array($city)) {
            $this->respond('error', _m('This location no longer exists.'), $this->listUrl());
        }
        $region = Region::getInstance()->findByPrimaryKey($city['fk_i_region_id']);
        $back   = $this->listUrl(array(
            'country' => is_array($region) ? $region['fk_c_country_code'] : '',
            'region'  => (int) $city['fk_i_region_id'],
        ) + $this->keep());
        $slug  = Params::getParamString('e_city_slug');
        $names = $this->postedNames();
        $this->write(static fn (LocationService $editor) => $editor->editCity($cityId, $newCity, $slug, $names), $back);
        $this->respond('ok', sprintf(_m('%s has been edited'), $newCity), $back);
    }

    /**
     * The posted names[], or null when the form sent none, so the stored names are left alone.
     * LocationService checks them.
     *
     * @return array<mixed,mixed>|null
     */
    private function postedNames(): ?array
    {
        return Params::existParam('names') ? Params::getParamArray('names') : null;
    }

    /**
     * Run one location write; a refusal is answered with its reason.
     * With $failed, a database error is answered with it too.
     *
     * @param callable(LocationService): mixed $write
     */
    private function write(callable $write, string $back, ?string $failed = null): void
    {
        try {
            $write(new LocationService());
        } catch (RefusedException $e) {
            $this->respond('error', $e->getMessage(), $e instanceof NotFoundException ? $this->listUrl() : $back);
        } catch (DbException $e) {
            if ($failed === null) {
                throw $e;
            }
            $this->respond('error', $failed, $back);
        }
    }

    /**
     * Delete the posted id[] at one level; each model cascades to what lives under it.
     *
     * @param string $level country|region|city
     *
     * @return void
     */
    private function deleteLocations(string $level): void
    {
        $posted = Params::getParamArray('id');
        if ($posted === array() && Params::getParamString('id') !== '') {
            $posted = array(Params::getParamString('id'));
        }
        $posted = array_values(array_filter(
            array_map(static fn ($id): string => is_string($id) ? trim($id) : '', $posted),
            static fn (string $id): bool => $id !== ''
        ));

        switch ($level) {
            case 'country':
                $model = Country::getInstance();
                $none  = _m('No country was selected');
                break;
            case 'region':
                $model = new Region();
                $none  = _m('No region was selected');
                break;
            default:
                $model = new City();
                $none  = _m('No city was selected');
                break;
        }

        // Only well-formed ids of rows that still exist are deleted or counted.
        $rows = array();
        foreach ($posted as $id) {
            if ($level === 'country') {
                $code = strtoupper($id);
                $row  = CountryCode::valid($code) ? $model->findByCode($code) : array();
                if (isset($row['pk_c_code'])) {
                    $rows[$code] = $row;
                }
            } elseif (ctype_digit($id) && (int) $id > 0) {
                $row = $model->findByPrimaryKey((int) $id);
                if (is_array($row)) {
                    $rows[(int) $id] = $row;
                }
            }
        }

        // The list the delete form was opened from; older callers post no parent, so derive it.
        $country = strtoupper(Params::getParamString('country'));
        $region  = Params::getParamInt('region');
        if ($country === '' && $region === 0 && $rows !== array() && $level !== 'country') {
            $first   = reset($rows);
            $parent  = $level === 'city' ? Region::getInstance()->findByPrimaryKey($first['fk_i_region_id']) : $first;
            $country = is_array($parent) ? (string) $parent['fk_c_country_code'] : '';
            $region  = $level === 'city' ? (int) $first['fk_i_region_id'] : 0;
        }
        $back = $this->listUrl(array(
            'country' => $level === 'country' ? '' : $country,
            'region'  => $level === 'city' ? $region : 0,
        ) + $this->keep());

        if ($posted === array()) {
            $this->respond('error', $none, $back);
        }
        if ($rows === array()) {
            $this->respond('error', _m('This location no longer exists.'), $back);
        }

        $deleted = 0;
        $failed  = 0;
        $editor  = new LocationService();
        foreach (array_keys($rows) as $id) {
            try {
                $editor->delete($level, $id);
                $deleted++;
            } catch (RefusedException | RuntimeException $e) {
                $failed++;
            }
        }

        if ($failed > 0) {
            $this->respond('error', _m('There was a problem deleting locations'), $back);
        }
        $this->respond(
            'ok',
            sprintf(_n('One location has been deleted', '%s locations have been deleted', $deleted), $deleted),
            $back
        );
    }

    /**
     * Install or update one country from the catalog (`location` is its code, or an old file name).
     *
     * @return void
     */
    private function importLocation(): void
    {
        $location = trim(Params::getParamString('location'));
        if ($location === '') {
            $this->respond('error', _m('Select a country to import'), $this->backUrl());
        }
        $this->runImport($location, $this->backUrl());
    }

    /**
     * @param string $location country code or published file name
     * @param string $back     where the answer sends the admin
     *
     * @return void
     */
    private function runImport(string $location, string $back): void
    {
        $status = $this->catalogStatus();
        $entry  = LocationAdminView::catalogEntry($location, $status);
        if ($entry === null) {
            $this->respond('error', $status === array()
                ? _m('The location catalog could not be reached. Try again in a few minutes.')
                : _m('The catalog has no such country'), $back);
        }

        if ($this->batched()) {
            $result   = $this->importBatch($entry, false, $back);
            $entry    = $result['entry'] ?? $entry;
            $imported = true;
        } else {
            $this->allowLongRun();
            $this->releaseSession();
            $imported = osc_install_json_locations((string) $entry['code']) === true;
            $this->resumeSession();
        }
        if (!$imported) {
            $this->respond('error', _m('There was a problem importing the selected location'), $back);
        }
        $this->respond(
            'ok',
            sprintf(
                !empty($entry['installed']) ? _m('%s is updated from the catalog') : _m('%s is installed with its regions and cities'),
                (string) $entry['name']
            ),
            $back
        );
    }

    /**
     * Run the importer as a dry run for one catalog country and show what it would change:
     * JSON with the rendered report for the script, otherwise a redirect to the Data tab
     * that shows it once.
     *
     * @return void
     * @throws \Exception
     */
    private function previewLocation(): void
    {
        $code   = strtoupper(trim(Params::getParamString('location')));
        $status = $this->catalogStatus();
        if ($status === array()) {
            $this->respond('error', _m('The location catalog could not be reached. Try again in a few minutes.'), $this->dataUrl());
        }
        $offer = LocationAdminView::importOffer($code, $status);
        if ($offer === null) {
            $this->respond('error', sprintf(_m('The catalog has no country with the code %s'), $code), $this->dataUrl());
        }

        $entry = null;
        foreach ($status as $row) {
            if (strcasecmp((string) $row['code'], $offer['code']) === 0) {
                $entry = $row;
                break;
            }
        }

        if ($this->batched()) {
            $report = (array) $this->importBatch($entry, true, $this->dataUrl())['report'];
        } else {
            $this->allowLongRun();
            $this->releaseSession();
            $report = (new LocationImporter(true))->importCountry(new LocationCatalog(), $entry);
            $this->resumeSession();
        }
        $preview = LocationAdminView::previewReport($report, $this->renamedNames($report['renames'] ?? array())) + $offer;

        if (isset($preview['error'])) {
            $this->respond('error', sprintf(_m('%s could not be read from the catalog'), $offer['name']), $this->dataUrl());
        }

        if ($this->isXhrRequest()) {
            $this->_exportVariableToView('locationPreview', $preview);
            ob_start();
            osc_current_admin_theme_path('settings/locations/preview.php');
            $this->respond('ok', '', $this->dataUrl(), array('html' => (string) ob_get_clean()));
        }

        Session::getInstance()->_set(self::PREVIEW_SESSION, $preview);
        $this->redirectTo($this->dataUrl(array('preview' => $offer['code'])));
    }

    /**
     * Fill one language's place names from the catalog, for every installed country
     * (`location` is the language code).
     *
     * @return void
     */
    private function fillNames(): void
    {
        $locale    = Params::getParamString('location');
        $languages = array_column(osc_get_locales(), 's_name', 'pk_c_code');
        if (!isset($languages[$locale]) || (new LocationCatalog())->namesLanguage($locale) === null) {
            $this->respond('error', _m('The catalog has no place names in this language'), $this->dataUrl());
        }
        $codes = array_map('strtoupper', array_keys((new LocationQuery())->countriesWithRegions()));

        if ($this->batched()) {
            $this->releaseSession();
            $result = (new LocationNamesJob())->run($locale, $codes, Params::getParamInt('batch'));
            $this->resumeSession();
            if (!$result['done']) {
                $this->respond('ok', '', $this->dataUrl(), array('more' => true, 'progress' => $result['progress']));
            }
        } else {
            $this->allowLongRun();
            $this->releaseSession();
            $run    = new LocationNamesRun();
            $result = $run->step($run->start(array($locale), $codes));
            $this->resumeSession();
        }
        if ($result['read'] === 0 && $result['failed'] !== array()) {
            $this->respond('error', _m('The place names could not be read from the catalog. Try again in a few minutes.'), $this->dataUrl());
        }
        $message = LocationAdminView::namesReport((string) $languages[$locale], $result['report']);
        if ($result['failed'] !== array()) {
            $message .= ' ' . sprintf(_m('Some countries could not be read: %s.'), implode(', ', $result['failed']));
        }
        $this->respond($result['failed'] === array() ? 'ok' : 'warning', $message, $this->dataUrl());
    }

    /**
     * The site languages the catalog has place names for, with how many names each has here.
     *
     * @return array<int,array{code:string,name:string,count:int}>
     */
    private function nameLanguages(LocationCatalog $catalog): array
    {
        $counts    = null;
        $languages = array();
        foreach (osc_get_locales() as $locale) {
            $code = (string) $locale['pk_c_code'];
            if ($catalog->namesLanguage($code) === null) {
                continue;
            }
            $counts ??= (new LocationNameStore())->counts();
            $languages[] = array('code' => $code, 'name' => (string) $locale['s_name'], 'count' => $counts[$code] ?? 0);
        }

        return $languages;
    }

    /**
     * What the Data tab shows: the catalog with its filter, whether it could be read, the
     * release, the counts recalculation and a preview waiting to be shown.
     *
     * @return array<string,mixed>
     */
    private function dataModel(): array
    {
        $catalog   = new LocationCatalog();
        $reachable = false;
        $status    = array();
        $release   = '';
        try {
            $reachable = $catalog->manifest(Params::getParamInt('refresh') === 1) !== null;
            if ($reachable) {
                $status  = $catalog->status();
                $release = LocationAdminView::releaseDate($catalog->release());
            }
        } catch (Throwable $e) {
            $reachable = false;
        }

        $rows   = LocationAdminView::catalogRows($status);
        $counts = LocationAdminView::catalogCounts($rows);
        $filter = LocationAdminView::catalogFilter(
            Params::getParamString('find', false, false, false),
            Params::getParamString('show'),
            $counts['installed']
        );

        $preview = null;
        $code    = strtoupper(Params::getParamString('preview'));
        $stored  = Session::getInstance()->_get(self::PREVIEW_SESSION);
        if ($code !== '' && is_array($stored)) {
            Session::getInstance()->_drop(self::PREVIEW_SESSION);
            $preview = ($stored['code'] ?? '') === $code ? $stored : null;
            $this->_exportVariableToView('locationPreview', $preview);
        }

        return array(
            'base'      => osc_admin_base_url(true) . '?page=settings&action=locations',
            'url'       => $this->dataUrl(),
            'reachable' => $reachable,
            'release'   => $release,
            'rows'      => $rows,
            'counts'    => $counts,
            'find'      => $filter['find'],
            'show'      => $filter['show'],
            'preview'   => $preview,
            'languages' => $reachable && $counts['installed'] > 0 ? $this->nameLanguages($catalog) : array(),
            'recalc'    => LocationAdminView::recalcProgress(
                \mindstellar\location\LocationRecountJobs::pending(),
                (int) osc_get_preference('location_todo')
            ),
        );
    }

    /**
     * The catalog rows, or none when the catalog cannot be read.
     *
     * @return array<int,array<string,mixed>>
     */
    private function catalogStatus(): array
    {
        try {
            return (new LocationCatalog())->status();
        } catch (Throwable $e) {
            return array();
        }
    }

    /**
     * Current names of the rows a preview renames, looked up after its rollback.
     *
     * @param array<int,array<string,mixed>> $renames
     *
     * @return array<string,array<int,string>>
     */
    private function renamedNames(array $renames): array
    {
        $ids = array('REGION' => array(), 'CITY' => array());
        foreach (array_slice($renames, 0, LocationAdminView::PREVIEW_RENAMES) as $rename) {
            if (isset($ids[$rename['type'] ?? ''])) {
                $ids[$rename['type']][] = (int) $rename['id'];
            }
        }

        $names = array();
        foreach (array('REGION' => LocationQuery::REGION, 'CITY' => LocationQuery::CITY) as $type => $level) {
            $found = (new LocationQuery())->names($level, $ids[$type]);
            if ($found !== array()) {
                $names[$type] = $found;
            }
        }

        return $names;
    }

    /**
     * Unlock the session file for the length of an import, so the admin's other requests
     * (another tab, the Data tab reloading) are not queued behind it.
     *
     * @return void
     */
    private function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * Whether the script asks for the import a batch per request, so no request runs into a gateway timeout.
     *
     * @return bool
     */
    private function batched(): bool
    {
        return $this->isXhrRequest() && Params::existParam('batch');
    }

    /**
     * Run one batch of a catalog import. Answers "more" and stops while batches remain, and
     * answers the error when one fails; returns the finished job otherwise.
     *
     * @param array<string,mixed> $entry  the catalog row
     * @param bool                $dryRun a preview
     * @param string              $back   where the answer sends the admin
     *
     * @return array<string,mixed> the last step's answer: report and entry
     */
    private function importBatch(array $entry, bool $dryRun, string $back): array
    {
        $job = new LocationImportJob($dryRun);
        $this->releaseSession();
        $result = $job->run($entry, Params::getParamInt('batch'));
        $this->resumeSession();
        if (!$result['ok']) {
            $this->respond('error', $dryRun
                ? sprintf(_m('%s could not be read from the catalog'), (string) $entry['name'])
                : _m('There was a problem importing the selected location'), $back);
        }
        if (!$result['done']) {
            $this->respond('ok', '', $back, array('more' => true, 'progress' => $result['progress']));
        }

        return $result;
    }

    /**
     * Take the session back after an import, so its flash message is saved.
     *
     * @return void
     */
    private function resumeSession(): void
    {
        if (session_status() === PHP_SESSION_NONE && session_id() !== '' && !headers_sent()) {
            session_start();
        }
    }

    /**
     * @return void
     */
    private function allowLongRun(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(self::IMPORT_TIME_LIMIT);
        }
    }

    /**
     * Finish a write: JSON for a fetch() caller, otherwise a flash message and a redirect.
     *
     * @param string              $status   ok|error|warning
     * @param string              $message
     * @param string              $redirect the list the write belongs to
     * @param array<string,mixed> $extra    more fields for the JSON answer
     *
     * @return never
     */
    private function respond(string $status, string $message, string $redirect, array $extra = array())
    {
        if ($this->isXhrRequest()) {
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            // Tags escaped, so the CSRF injector finds no <form> inside the JSON.
            AjaxResponse::json(
                array('ok' => $status === 'ok', 'message' => $message, 'redirect' => $redirect) + $extra,
                flags: JSON_HEX_TAG
            );
            exit;
        }

        // Messages name posted places and language codes, and flash messages print as HTML.
        $message = osc_esc_html($message);
        switch ($status) {
            case 'ok':
                osc_add_flash_ok_message($message, 'admin');
                break;
            case 'warning':
                osc_add_flash_warning_message($message, 'admin');
                break;
            default:
                osc_add_flash_error_message($message, 'admin');
                break;
        }
        $this->redirectTo($redirect);
        exit;
    }

    /**
     * The page and search a write came from, so its redirect lands back on them.
     *
     * @return array<string,string|int>
     */
    private function keep(): array
    {
        $search = LocationAdminView::search(Params::getParamString('q', false, false, false), '');

        return array('q' => $search['q'], 'iPage' => ListPaging::page());
    }

    /**
     * The Data tab URL, with extra query values.
     *
     * @param array<string,string> $params
     *
     * @return string
     */
    private function dataUrl(array $params = array()): string
    {
        return osc_admin_base_url(true) . '?page=settings&action=locations&tab=data'
            . ($params === array() ? '' : '&' . http_build_query($params));
    }

    /**
     * Where a write answers to: the Data tab when it was posted from there, else the list.
     *
     * @return string
     */
    private function backUrl(): string
    {
        return Params::getParamString('tab') === 'data' ? $this->dataUrl() : $this->listUrl();
    }

    /** Rows per page from iDisplayLength: 50 when missing or bad, at most 100. */
    private static function perPage(): int
    {
        return ListPaging::length(LocationAdminQuery::DEFAULT_PER, 'iDisplayLength', 100);
    }

    /**
     * The canonical list URL: country=…&region=…&iPage=…, empty values left out.
     *
     * @param array<string,string|int> $params
     *
     * @return string
     */
    private function listUrl(array $params = array()): string
    {
        if (isset($params['iPage']) && (int) $params['iPage'] <= 1) {
            unset($params['iPage']);
        }
        // Some rows store the country code lowercase; every URL this builds carries it upper.
        if (isset($params['country']) && is_string($params['country'])) {
            $params['country'] = strtoupper($params['country']);
        }
        if (self::perPage() !== LocationAdminQuery::DEFAULT_PER) {
            $params += array('iDisplayLength' => self::perPage());
        }
        $params = array_filter($params, static fn ($v): bool => $v !== '' && $v !== 0 && $v !== null);

        return osc_admin_base_url(true) . '?page=settings&action=locations'
            . ($params === array() ? '' : '&' . http_build_query($params));
    }
}

// EOF: ./oc-admin/controller/settings/CAdminSettingsLocations.php
