<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\form;

use mindstellar\admin\review\ReviewMail;
use mindstellar\base\SettingsScreen;
use mindstellar\currency\CurrencyService;
use mindstellar\security\Demo;
use mindstellar\site\SiteMode;
use mindstellar\utility\Utils;

/**
 * The general settings screen: what the site is called, how it counts and formats things,
 * and the handful of keys and switches that have nowhere better to live.
 *
 * Three of its controls are not what they look like. The date and time formats are picked
 * from a list of samples or typed by hand, and the page's own script writes the answer into
 * a hidden field -- so the samples are drawn by hand and the hidden field is what is stored.
 * And the contact address is the one preference a demo install refuses to write, so on one
 * it is declared as a control that is stored nowhere rather than left off the screen.
 *
 * Four controls keep the names the screen has always posted while their values go on living
 * under the preference keys every reader uses.
 *
 * @package mindstellar\admin\form
 */
final class MainSettingsScreen extends SettingsScreen
{
    public const PAGE_ID = 'core.settings_main';
    public const PAGE_MONEY = 'core.settings_money';
    protected const ACTION    = 'update';
    protected const FORM_NAME = 'settings_form';

    /** The date formats offered as samples; anything else is the free-text box. */
    public const DATE_FORMATS = array('F j, Y', 'Y/m/d', 'm/d/Y', 'd/m/Y');

    /** The time formats offered as samples; anything else is the free-text box. */
    public const TIME_FORMATS = array('g:i a', 'g:i A', 'H:i');

    /** The id of the line currencyLink() prints. */
    public const CURRENCY_LINK_ID = 'currency-link';

    /**
     * The formats the samples should be drawn against: what is stored, or what was just
     * submitted and refused. Read at render time rather than captured, because the
     * declaration is built once per request and a rejected save redraws it.
     *
     * @var array<string,string>
     */
    private static array $shown = array();

    /**
     * The switches of plugin review kinds, by field name: [section, preference]. They are saved
     * to the plugin's own preference after the page saves.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private static array $pluginSwitches = array();

    protected static function declareFields(): void
    {
        $shop = osc_is_shop_mode();
        $form = CoreSettings::page(self::PAGE_ID, __('General Settings'))
            // A changed channel offers different releases, so the saved answer is dropped and
            // the next update check asks again. With an address lookup set up, older listings
            // are queued for their map positions once per provider.
            ->onAfterSave(static function ($values) {
                self::saveSingleSiteText((array) $values);
                \mindstellar\language\LanguageService::make()->syncPrefixes();
                self::savePluginSwitches((array) $values);
                osc_update_check_save('core', array('checked' => 0));
                \mindstellar\listing\ListingGeocode::queueForNewProvider();
            });

        $form
            // One per language. A language with nothing saved shows the single value older
            // versions stored, which is also what the site falls back to.
            ->text('pageTitle', __('Page title'))
                ->translate()
                ->default((string) getPreference('pageTitle'))
                ->required()
                ->validate(static fn ($value) => osc_validate_text($value) ? null : _m('Page title field is required'))
            ->text('pageDesc', __('Page description'), __('Search engines show it under your home page. Left empty, the home page has no description.'))
                ->translate()
                ->default((string) getPreference('pageDesc'))
            ->email('contactEmail', __('Contact email'))
                ->required();

        if (Demo::active()) {
            // A demo install shows the address and refuses to change it, which is what the
            // hand-written controller did by stepping over one write.
            $form->persist(false);
        }

        $form
            ->group(__('Admin email'))
            ->radio('admin_review_mail', __('Send admin emails'), array(
                'each' => __('Each time'),
                'hourly' => __('One summary per hour'),
                'off' => __('Off'),
            ), __('One summary per hour needs Automatic cron below or a cron job.'))
                ->default('each')
            ->number('admin_review_mail_max', __('Most emails per hour, per kind'), __('More go into the next summary. 0 sends every one.'))
                ->set('min', 0)
                ->set('max', ReviewMail::FLOOD_CAP)
                ->sanitize(static fn ($value) => min(ReviewMail::FLOOD_CAP, max(0, (int) $value)))
                ->default(ReviewMail::FLOOD)
            ->custom('notify_row_open', static function () {
                osc_admin_form_row_open(__('Email the admin when'));
            })
                ->set('row', false)
            ->checkbox('notify_new_item', osc_mode_text(__('A new listing is added'), __('A new product is added')))
                ->set('row', false)
                ->default(true)
            ->checkbox('notify_new_comment', __('A new comment is posted'))
                ->set('row', false)
                ->default(true)
            ->checkbox('notify_new_user', __('A new user is registered'))
                ->set('row', false)
                ->default(true)
            ->checkbox('notify_review_listings', osc_mode_text(__('Reported listings and listings hidden by the keyword filter'), __('Reported products and products hidden by the keyword filter')))
                ->set('row', false)
                ->default(true)
            ->checkbox('notify_review_messages', __('Held messages and reported conversations'))
                ->set('row', false)
                ->default(true);
        self::declareReviewSwitches($form);
        $form
            ->custom('notify_row_close', static function () {
                osc_admin_form_row_close();
            })
                ->set('row', false)
            ->group()
            ->radio('site_mode', __('Site type'), array(
                SiteMode::CLASSIFIEDS => array(
                    'label'       => __('Classifieds site'),
                    'custom_html' => '<span class="field-choice-desc">'
                        . osc_esc_html(__('Users sign up and post listings. Buyers contact the seller; there is no cart.')) . '</span>',
                ),
                SiteMode::SHOP        => array(
                    'label'       => __('Shop (only admins add products)'),
                    'custom_html' => '<span class="field-choice-desc">'
                        . osc_esc_html(__('You add the products. Buyers pay through a cart and checkout.')) . '</span>',
                ),
            ), __('Switching changes the wording, the admin menus, cart and checkout, and who can post. Your theme and plugins say which of these they work for.'))
                ->default(SiteMode::CLASSIFIEDS);
        // Under "Site type": for each mode, who does not say they work with it. The shared
        // dependsOn() shows the one for the chosen mode, before anything is saved.
        foreach (self::modeNotices() as $mode => $html) {
            $form
                ->custom('site_mode_notice_' . $mode, static function () use ($html) {
                    osc_admin_field_help(array('help_html' => $html, 'help_tone' => 'warning'));
                }, '')
                    ->dependsOn('site_mode', $mode);
        }
        $form
            ->select('language', __('Default language'), self::locales())
            ->select('admin_language', __('Default admin language'), self::adminLocales(), __('The language the admin sign-in page offers when the browser has not chosen one.'));
        self::declareAdminTheme($form);
        $form
            ->custom('currency_link', static function () {
                echo self::currencyLink(__('The site currency is %1$s. Change it on %2$s.'), CurrencyService::siteCode());
            }, __('Currency'))
                ->set('link_id', self::CURRENCY_LINK_ID)
            ->select('weekStart', __('Week starts on'), array(
                '0' => __('Sunday'),
                '1' => __('Monday'),
                '2' => __('Tuesday'),
                '3' => __('Wednesday'),
                '4' => __('Thursday'),
                '5' => __('Friday'),
                '6' => __('Saturday'),
            ), __('For calendars in plugins and themes.'))
            ->select('timezone', __('Timezone'), self::timezones())
                ->width('text')
            ->custom('date_time_formats', static function () {
                self::drawFormats();
            }, __('Date & time format'))
                ->set('link_id', 'date')
            // The two ids the page's own script writes the chosen format into. Derived
            // from the name they would be field-dateFormat, and the lookup would find
            // nothing: the samples would stop writing anything and the old value would be
            // submitted back unchanged.
            ->hidden('dateFormat', __('Date format'))
                ->set('id', 'dateFormat')
            ->hidden('timeFormat', __('Time format'))
                ->set('id', 'timeFormat')
            ->number('num_rss_items', osc_mode_text(__('Listings in the RSS feed'), __('Products in the RSS feed')))
                ->set('min', 0)
                ->suffix(__('at most'))
                ->sanitize(self::intOrZero())
                ->default(0)
            ->number('max_latest_items_at_home', osc_mode_text(__('Latest listings on the home page'), __('Latest products on the home page')))
                ->column('maxLatestItems@home')
                ->set('min', 0)
                ->suffix(__('at most'))
                ->sanitize(self::intOrZero())
                ->default(0)
            ->number('default_results_per_page', __('Results per page'))
                ->column('defaultResultsPerPage@search')
                ->set('min', 0)
                ->suffix(__('at most'))
                ->sanitize(self::intOrZero())
                ->default(0)
            ->checkbox('geo_search', __('Visitors can search within a distance of a city or of where they are'))
                ->rowLabel(__('Distance search'))
            ->select('distance_unit', __('Distances in'), array(
                'km' => __('Kilometres'),
                'mi' => __('Miles'),
            ))
            ->group(__('Category settings'))
            ->checkbox(
                'selectable_parent_categories',
                osc_mode_text(__('Allow users to select a parent category as a category
                            when inserting or editing a listing '), __('Allow a parent category to be picked for a product'))
            )
                ->rowLabel(__('Parent categories'))
                ->disabled($shop)
                ->writeOnly($shop)
                ->default($shop)
                ->set('help', $shop ? __('Always on for a shop.') : '')
                ->persist(static fn ($value) => osc_is_shop_mode() ? null : ($value ? '1' : '0'))
            ->group(__('Contact settings'))
            ->checkbox('enabled_attachment', __('Allow people to attach a file to the contact form'))
                ->column('contact_attachment')
                ->rowLabel(__('Attachments'))
            ->number(
                'attachment_max_mb',
                __('Largest attached file'),
                __('For the contact form and the contact publisher form. Pictures, PDF, text and office documents only.')
            )
                ->clampMin(1)
                ->suffix(__('MB'))
                ->default(\mindstellar\storage\UploadMimes::DEFAULT_ATTACHMENT_MAX_MB)
            ->checkbox(
                'guest_message_confirm',
                __('Guests confirm their email before a message is sent'),
                __('Stops most spam from the contact forms, and proves the address belongs to the sender. When it is off, messages are sent at once.')
            )
                ->rowLabel(__('Guest messages'))
                ->default(true)
            ->group(__('Cron settings'))
            ->checkbox('auto_cron')
                ->rowLabel(__('Automatic cron process'))
                ->set('label_html', sprintf(
                    __('Allow ShopClass to run a built-in <a href="%s" target="_blank" rel="noopener">cron</a>'
                       . ' automatically without setting crontab'),
                    'https://en.wikipedia.org/wiki/Cron'
                ))
                ->set(
                    'help_html',
                    __('It is <b>recommended</b> to have this option enabled, because some features require it.')
                )
            ->group(__('Maps'))
            ->select('map_type', osc_mode_text(__('Map on listings'), __('Map on products')), array(
                '0'          => __('None'),
                'google'     => __('Google Maps'),
                'openstreet' => __('OpenStreetMap'),
            ), osc_mode_text(__('The map your theme shows on a listing page. It does not find addresses.'), __('The map your theme shows on a product page. It does not find addresses.')))
                ->default('0')
            // Not a secret: a Maps JavaScript key is public by design -- it ships in the
            // page source -- so masking it would only hide it from the administrator who
            // has to check it.
            ->text('googlemaps_api_key', __('Google Maps key'), __('Needed only for Google Maps. Use a Maps JavaScript API key.'))
                ->width('key')
            ->select(
                \mindstellar\location\GeocodeProviderRegistry::PREF,
                __('Address lookup'),
                self::geocodeProviders(),
                osc_mode_text(
                    __('A plugin that finds the exact map position of a listing from its street address. It works with any map. Without one, a listing is placed at its city centre.'),
                    __('A plugin that finds the exact map position of a product from its street address. It works with any map. Without one, a product is placed at its city centre.')
                )
            )
                ->default('')
            ->group(__('Software updates'))
            ->custom('version_check', static function () {
                self::drawVersionCheck();
            })
            ->select('update_channel', __('Update channel'), array(
                \mindstellar\upgrade\ReleaseChannel::STABLE => __('Stable releases only'),
                \mindstellar\upgrade\ReleaseChannel::RC     => __('Stable and release candidates'),
                \mindstellar\upgrade\ReleaseChannel::BETA   => __('Stable, release candidates and betas'),
            ), __('Which new versions this site is offered. Betas and release candidates are for testing.'))
                ->default(\mindstellar\upgrade\ReleaseChannel::STABLE)
            ->checkbox(
                'auto_security_updates',
                __('Install security updates by themselves.'),
                __('A security fix for the version you run (6.4.0 to 6.4.1) is installed at night once it is a day old, and the contact email is told how it went. Off by default.')
            )
                ->rowLabel(__('Security updates'))
            ->custom('layout_clear', static function () {
                echo '<div class="clear"></div>';
            })
                ->set('row', false)
            ->register();
    }

    /**
     * @param array<string,mixed> $values
     */
    private static function savePluginSwitches(array $values): void
    {
        foreach (self::$pluginSwitches as $field => [$section, $name]) {
            osc_set_preference($name, !empty($values[$field]) ? '1' : '0', $section, 'BOOLEAN');
        }
    }

    private static function declareAdminTheme(\mindstellar\admin\ui\FormSpec $form): void
    {
        $themes = \AdminThemes::choices();
        if ($themes === []) {
            return;
        }
        $demo = Demo::active();
        $form
            ->select(
                'admin_theme',
                __('Admin theme'),
                array(\AdminThemes::FALLBACK_THEME => 'Modern') + array_map(static fn (array $info): string => $info['name'] . ' ' . $info['version'], $themes),
                __('For the sign-in page and for every admin who has not chosen a theme. Each admin can choose one: account menu, My admin layout.')
            )
                ->disabled($demo)
                ->persist($demo ? false : static fn ($value) => ($value === \AdminThemes::themeOrModern((string) osc_admin_theme()) ? null : $value));
    }

    /**
     * The switches of the kinds that are not core's old ones: role requests while a role is registered, and each
     * plugin kind that has a mail switch, saved to the plugin's own preference.
     */
    private static function declareReviewSwitches(\mindstellar\admin\ui\FormSpec $form): void
    {
        self::$pluginSwitches = array();
        foreach (\mindstellar\admin\review\ReviewQueue::getInstance()->allKinds() as $kind) {
            if ($kind->mailPref === null) {
                continue;
            }
            [$section, $name] = $kind->mailPref;
            if ($kind->id === 'role.request') {
                $form->checkbox($name, __('A user asks for a role'), __('Role requests are answered in Users → Requests.'))
                    ->set('row', false)
                    ->default(true);
                continue;
            }
            $field = 'review_mail_' . str_replace('.', '_', $kind->id);
            $form->checkbox($field, $kind->mailLabel())
                ->set('label_html', osc_esc_html($kind->mailLabel()) . ' <span class="text-muted">(' . osc_esc_html($kind->source) . ')</span>')
                ->set('row', false)
                ->persist(false)
                ->default((bool) getPreference($name, $section));
            self::$pluginSwitches[$field] = array($section, $name);
        }
    }

    /**
     * The quiet line the Listings, Comments and Users screens show where the admin e-mail
     * switches used to be.
     */
    public static function mailPointer(): void
    {
        $link = '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=settings') . '">'
            . osc_esc_html(__('Settings → General')) . '</a>';
        echo '<div class="help-box">' . sprintf(osc_esc_html(__('Admin emails are set in %s.')), $link) . '</div>';
    }

    /**
     * The money page of Settings > Currencies: the site currency, and on a classifieds site the
     * currency fees are charged in. Saving makes the site currency offered to sellers.
     *
     * @return string the page id
     */
    public static function registerMoney(): string
    {
        if (osc_settings_page(self::PAGE_MONEY) !== null) {
            return self::PAGE_MONEY;
        }

        $shop = osc_is_shop_mode();
        $form = CoreSettings::page(self::PAGE_MONEY, __('Money on this site'))
            ->onAfterSave(static function ($values) {
                $code = strtoupper((string) (((array) $values)['currency'] ?? ''));
                if ($code !== '') {
                    CurrencyService::make()->setOffered($code, true);
                }
            })
            ->group(__('Money on this site'))
            ->select(
                'currency',
                __('Site currency'),
                self::currencies(),
                $shop
                    ? __('Products, orders and invoices all use it. Shop mode has one currency.')
                    : __('New listings start in it. The post form lists the currencies offered to sellers below.')
            )
                // The id the screen has always had, kept for scripts that look it up.
                ->set('id', 'currency_admin');
        if (!$shop) {
            $form->select(
                'billing_currency',
                __('Site fees are charged in'),
                array('' => sprintf(__('Same as the site currency (%s)'), CurrencyService::siteCode())) + self::currencies(CurrencyService::storedFeesCode()),
                __('Posting fees, promotions and packages.')
            )
                ->default('');
        }
        $form->register();

        return self::PAGE_MONEY;
    }

    /**
     * What the Currencies screen needs to draw the money form.
     *
     * @param array<string,mixed>|null $values values a rejected save is handing back
     *
     * @return array<string,mixed> view variables for osc_admin_settings_form()
     */
    public static function moneyVars(?array $values = null): array
    {
        $vars = CoreSettings::vars(
            self::registerMoney(),
            'currencies',
            $values,
            array('name' => 'money_form', 'actions' => array(array('label' => __('Save changes'), 'type' => 'submit')))
        );
        $vars['route']['type'] = 'money';

        return $vars;
    }

    /**
     * A quiet line that names a currency and links to the Currencies screen, where it is set.
     *
     * @param string $sentence translated, with %1$s for the code and %2$s for the link
     */
    public static function currencyLink(string $sentence, string $code): string
    {
        $link = '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=settings&action=currencies') . '">'
            . osc_esc_html(__('Currencies')) . '</a>';

        return '<div class="help-box" id="' . self::CURRENCY_LINK_ID . '">' . sprintf(osc_esc_html($sentence), '<strong>' . osc_esc_html($code) . '</strong>', $link) . '</div>';
    }

    /**
     * Keep the single pageTitle and pageDesc preferences equal to the default language's
     * text, for plugins that read them directly.
     *
     * @param array<string,mixed> $values the saved values
     */
    private static function saveSingleSiteText(array $values): void
    {
        $default = (string) ($values['language'] ?? osc_language());
        foreach (array('pageTitle', 'pageDesc') as $key) {
            if (is_array($values[$key] ?? null) && isset($values[$key][$default])) {
                osc_set_preference($key, (string) $values[$key][$default]);
            }
        }
    }

    /**
     * What the view needs to draw the form.
     *
     * @param array<string,mixed>|null $values values a rejected save is handing back, or null
     *                                         for the stored ones
     *
     * @return array<string,mixed> view variables for osc_admin_settings_form()
     */
    public static function formVars(?array $values = null): array
    {
        $vars = parent::formVars($values);

        // The samples are drawn against whatever the hidden fields are carrying, so a
        // refused save redraws the choice that was made rather than the one on file.
        self::$shown = array(
            'dateFormat' => (string)($vars['values']['dateFormat'] ?? ''),
            'timeFormat' => (string)($vars['values']['timeFormat'] ?? ''),
        );

        return $vars;
    }

    /**
     * Every enabled locale, code => name.
     *
     * @return array<string,string>
     */
    private static function locales(): array
    {
        $options = array();
        foreach (\OSCLocale::getInstance()->listAllEnabled() as $locale) {
            $options[$locale['pk_c_code']] = $locale['s_name'];
        }

        return self::orStored($options, (string)osc_language());
    }

    /**
     * Every locale that is on for oc-admin, code => name. A stored one that was turned off is
     * not offered, so the next save replaces it.
     *
     * @return array<string,string>
     */
    private static function adminLocales(): array
    {
        $options = array();
        foreach (osc_get_admin_locales() as $locale) {
            $options[$locale['pk_c_code']] = $locale['s_name'];
        }

        return self::orStored($options, (string)osc_admin_language());
    }

    /**
     * Every currency the site knows, code => "EUR · Euro". A stored code that is not in the
     * table stays a choice, so a save does not silently change it.
     *
     * @param string $keep a stored code to keep in the list
     *
     * @return array<string,string>
     */
    private static function currencies(string $keep = ''): array
    {
        $options = array();
        foreach (\Currency::getInstance()->listAll() as $currency) {
            $name = trim((string) $currency['s_name']);
            $options[$currency['pk_c_code']] = $currency['pk_c_code'] . ($name !== '' ? ' · ' . $name : '');
        }
        if ($keep !== '' && !isset($options[$keep])) {
            $options[$keep] = $keep;
        }
        ksort($options);

        return self::orStored($options, (string)osc_currency());
    }

    /**
     * A choice list that came back empty falls back to what is stored. A select with no
     * options is a spec error, and a spec error here is the whole settings screen gone --
     * far worse than a list with one entry on an install that somehow has no others.
     *
     * @param array<string,string> $options
     * @param string               $current the stored value, used as the sole option when
     *                                      the list is empty
     *
     * @return array<string,string>
     */
    private static function orStored(array $options, string $current): array
    {
        return $options === array() ? array($current => $current) : $options;
    }

    /**
     * Every timezone, by its own name.
     *
     * @return array<string,string>
     */
    private static function timezones(): array
    {
        $options = array();
        foreach (Utils::timezoneList() as $timezone) {
            $options[$timezone] = $timezone;
        }

        return $options;
    }

    /**
     * A blank box is zero here, which is what the screen has always stored for one; a
     * negative number is left negative so the declared minimum refuses it.
     *
     * @return callable(mixed):int
     */
    private static function intOrZero(): callable
    {
        return static function ($value) {
            return (int)$value;
        };
    }

    /**
     * For each mode that has packages not saying they work with it, the sentence naming them.
     *
     * @return array<string,string> mode => html
     */
    private static function modeNotices(): array
    {
        // Declaring the form must not fail where the theme and plugin lists cannot be read.
        try {
            $packages = self::declaredModes();
        } catch (\Throwable $e) {
            return array();
        }
        $notices = array();
        foreach (SiteMode::ALL as $mode) {
            $lacking = array_filter($packages, static fn ($pkg) => !SiteMode::declares($mode, $pkg['modes']));
            if ($lacking !== array()) {
                $notices[$mode] = self::modeNoticeText($lacking, SiteMode::noun($mode));
            }
        }

        return $notices;
    }

    /**
     * The sentence for one mode: the name for one package, a count and the names for several.
     *
     * @param array<string,array{modes:list<string>,url:string,theme:bool}> $lacking
     * @param string                                                        $noun   "shop sites"
     *
     * @return string html
     */
    private static function modeNoticeText(array $lacking, string $noun): string
    {
        $links   = array();
        $themes  = false;
        $onlyThm = true;
        foreach ($lacking as $name => $pkg) {
            $links[] = '<a href="' . osc_esc_html($pkg['url']) . '">' . osc_esc_html($name) . '</a>';
            $themes  = $themes || $pkg['theme'];
            $onlyThm = $onlyThm && $pkg['theme'];
        }
        $updates = osc_esc_html(osc_admin_base_url(true) . ($onlyThm ? '?page=appearance' : '?page=plugins') . '#market-tab-updates');
        if (count($links) === 1) {
            return sprintf(
                osc_esc_html(__('%1$s does not say it works with %2$s. It may still work; %3$s.')),
                $links[0],
                osc_esc_html($noun),
                '<a href="' . $updates . '">' . osc_esc_html(__('check for an update')) . '</a>'
            );
        }
        $check = ' <a href="' . $updates . '">' . osc_esc_html(__('Check for updates')) . '</a>';
        $count = count($links);
        $head  = $themes
            ? _n(
                '%1$d package does not say it works with %2$s:',
                '%1$d packages do not say they work with %2$s:',
                $count
            )
            : _n(
                '%1$d plugin does not say it works with %2$s:',
                '%1$d plugins do not say they work with %2$s:',
                $count
            );

        return sprintf(osc_esc_html($head), $count, osc_esc_html($noun)) . ' ' . implode(', ', $links) . '.' . $check;
    }

    /**
     * The modes the active theme and each active plugin declare, by name, with where to find
     * each on its own screen.
     *
     * @return array<string,array{modes:list<string>,url:string,theme:bool}>
     */
    private static function declaredModes(): array
    {
        $declared = array();
        $theme    = \WebThemes::getInstance()->loadThemeInfo((string) osc_theme());
        if (is_array($theme)) {
            $declared[(string) ($theme['name'] ?? osc_theme())] = array(
                'modes' => (array) ($theme['modes'] ?? array()),
                'url'   => osc_admin_base_url(true) . '?page=appearance',
                'theme' => true,
            );
        }
        foreach (\Plugins::listEnabled() as $path) {
            $info = \Plugins::getInfo($path);
            $slug = dirname($path) !== '.' ? dirname($path) : $path;
            $declared[(string) ($info['plugin_name'] ?? $path)] = array(
                'modes' => (array) ($info['modes'] ?? array()),
                'url'   => osc_admin_base_url(true) . '?page=plugins#pkg-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $slug),
                'theme' => false,
            );
        }

        return $declared;
    }

    /**
     * The date and time sample lists, and the free-text box beside each. The page's own
     * script copies whichever is chosen into the hidden field that carries the value.
     *
     * @return void
     */
    private static function drawFormats()
    {
        echo '<div class="custom-date-time">';
        self::drawFormatGroup(
            'date',
            'df',
            __('Date'),
            __('Custom date format'),
            self::DATE_FORMATS,
            (string)(self::$shown['dateFormat'] ?? '')
        );
        self::drawFormatGroup(
            'time',
            'tf',
            __('Time'),
            __('Custom time format'),
            self::TIME_FORMATS,
            (string)(self::$shown['timeFormat'] ?? '')
        );
        echo '</div>';
        echo '<div class="help-box">'
            . '<a href="https://php.net/date" target="_blank" rel="noopener">'
            . osc_esc_html(__('Documentation on date and time formatting'))
            . '</a></div>';
    }

    /**
     * One of the two sample lists.
     *
     * @param string   $wrapperId   id of the wrapper the page's script targets
     * @param string   $group       the radio group's name, and the prefix of its custom entry
     * @param string   $label
     * @param string   $customLabel accessible name of the free-text box
     * @param string[] $formats     the samples offered
     * @param string   $current     the format in force, selecting a sample or filling the box
     *
     * @return void
     */
    private static function drawFormatGroup(
        string $wrapperId,
        string $group,
        string $label,
        string $customLabel,
        array $formats,
        string $current
    ) {
        $options = array();
        foreach ($formats as $format) {
            $options[$format] = date($format);
        }
        $isCustom                     = !in_array($current, $formats, true);
        $options[$group . '_custom'] = array(
            'label'       => __('Custom'),
            'custom_html' => '<input type="text" name="' . $group . '_custom_text" id="' . $group . '_custom_text"'
                . ' class="input-text field-inline-text"'
                . ' aria-label="' . osc_esc_html($customLabel) . '"'
                . ' value="' . ($isCustom ? osc_esc_html($current) : '') . '" />',
        );

        echo '<div id="' . osc_esc_html($wrapperId) . '">';
        echo '<div class="form-sublabel">' . osc_esc_html($label) . '</div>';
        osc_admin_radio_group(array(
            'row'      => false,
            'name'     => $group,
            'label'    => $label,
            'selected' => $isCustom ? $group . '_custom' : $current,
            'options'  => $options,
        ));
        echo '<span id="custom_' . osc_esc_html($wrapperId) . '"></span>';
        echo '</div>';
    }

    /**
     * When core last looked for a new release, and the button that looks again.
     *
     * @return void
     */
    private static function drawVersionCheck()
    {
        $last = osc_last_version_check();
        echo '<div class="field-inline"><span id="last-version-check">'
            . osc_esc_html(__('Last checked on ') . ($last > 0
                ? osc_format_date(date('d-m-Y h:i:s', $last))
                : __('never')))
            . '</span>';
        osc_admin_action_button(array(
            'label'   => __('Check updates'),
            'type'    => 'button',
            'variant' => 'secondary',
            'attrs'   => array('id' => 'check-updates'),
        ));
        echo '</div>';
    }

    /**
     * The address lookup choices: none, then each provider a plugin registered.
     *
     * @return array<string,string>
     */
    private static function geocodeProviders(): array
    {
        $choices = array('' => __('None (city centres only)'));
        foreach (\mindstellar\location\GeocodeProviderRegistry::getInstance()->all() as $id => $provider) {
            $choices[$id] = $provider->isConfigured()
                ? $provider->label()
                : sprintf(__('%s (not set up yet)'), $provider->label());
        }
        // Keep a pick whose plugin is switched off, so saving this screen does not drop it.
        $current = (string) osc_get_preference(\mindstellar\location\GeocodeProviderRegistry::PREF);
        if ($current !== '' && !isset($choices[$current])) {
            $choices[$current] = sprintf(__('%s (plugin not active)'), $current);
        }

        return $choices;
    }
}
