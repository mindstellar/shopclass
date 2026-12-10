<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin;

use mindstellar\admin\form\ApiSettingsScreen;
use mindstellar\admin\form\CommentSettingsScreen;
use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\admin\ui\Field;
use mindstellar\currency\CurrencyCode;
use mindstellar\database\Db;
use mindstellar\exception\InvalidException;
use mindstellar\settings\SettingsPageRegistry;

/**
 * The settings `/admin/settings` reads and changes: a fixed list, never a secret (keys,
 * passwords, signing secrets), and never the switch that turns the API off. A change is
 * saved through the settings screen's own form, so its checks, clean-up and save hooks run
 * as when an admin presses Save.
 */
final class ExposedSettings
{
    /**
     * API member => [the form that owns it, its field, its schema]. The form is a screen class,
     * or "Class::method" for a screen with more than one page; page() turns either into the page id.
     *
     * @var array<string,array{0:string,1:string,2:array<string,mixed>}>
     */
    public const FIELDS = [
        'site_title'                   => [MainSettingsScreen::class, 'pageTitle', ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]],
        'site_description'             => [MainSettingsScreen::class, 'pageDesc', ['type' => 'string', 'maxLength' => 1000]],
        'site_title_translations'      => [MainSettingsScreen::class, 'pageTitle', ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200], 'description' => 'Locale => site title. `site_title` is the default language\'s.']],
        'site_description_translations' => [MainSettingsScreen::class, 'pageDesc', ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 1000], 'description' => 'Locale => site description. `site_description` is the default language\'s.']],
        'contact_email'                => [MainSettingsScreen::class, 'contactEmail', ['type' => 'string', 'format' => 'email', 'maxLength' => 100]],
        'language'                     => [MainSettingsScreen::class, 'language', ['type' => 'string', 'pattern' => '^[A-Za-z]{2,3}_[A-Za-z]{2}$', 'description' => 'One of the site\'s languages.']],
        'currency'                     => [MainSettingsScreen::class . '::registerMoney', 'currency', ['type' => 'string', 'pattern' => CurrencyCode::PATTERN, 'description' => 'One of the site\'s currencies.']],
        'timezone'                     => [MainSettingsScreen::class, 'timezone', ['type' => 'string', 'maxLength' => 64]],
        'week_start'                   => [MainSettingsScreen::class, 'weekStart', ['type' => 'integer', 'minimum' => 0, 'maximum' => 6, 'description' => '0 is Sunday.']],
        'date_format'                  => [MainSettingsScreen::class, 'dateFormat', ['type' => 'string', 'maxLength' => 50, 'description' => 'A PHP date() format.']],
        'time_format'                  => [MainSettingsScreen::class, 'timeFormat', ['type' => 'string', 'maxLength' => 50, 'description' => 'A PHP date() format.']],
        'rss_items'                    => [MainSettingsScreen::class, 'num_rss_items', ['type' => 'integer', 'minimum' => 0]],
        'latest_listings_at_home'      => [MainSettingsScreen::class, 'max_latest_items_at_home', ['type' => 'integer', 'minimum' => 0]],
        'results_per_page'             => [MainSettingsScreen::class, 'default_results_per_page', ['type' => 'integer', 'minimum' => 0]],
        'selectable_parent_categories' => [MainSettingsScreen::class, 'selectable_parent_categories', ['type' => 'boolean']],
        'contact_attachments'          => [MainSettingsScreen::class, 'enabled_attachment', ['type' => 'boolean']],
        'comments_enabled'             => [CommentSettingsScreen::class, 'enabled_comments', ['type' => 'boolean']],
        'comments_need_account'        => [CommentSettingsScreen::class, 'reg_user_post_comments', ['type' => 'boolean']],
        'comments_captcha'             => [CommentSettingsScreen::class, 'enabled_recaptcha_comments', ['type' => 'boolean']],
        'comments_ratings'             => [CommentSettingsScreen::class, 'comment_ratings', ['type' => 'boolean']],
        'comments_per_page'            => [CommentSettingsScreen::class, 'comments_per_page', ['type' => 'integer', 'minimum' => 0, 'description' => '0 shows every comment.']],
        'comments_notify_admin'        => [CommentSettingsScreen::class, 'notify_new_comment', ['type' => 'boolean']],
        'comments_notify_seller'       => [CommentSettingsScreen::class, 'notify_new_comment_user', ['type' => 'boolean']],
        'api_cors_origins'             => [ApiSettingsScreen::class, 'api_cors_origins', ['type' => 'string', 'maxLength' => 4000, 'description' => 'One origin per line.']],
        'api_rate_limit_default'       => [ApiSettingsScreen::class, 'api_rate_limit_default', ['type' => 'integer', 'minimum' => 1]],
        'api_rate_limit_anon'          => [ApiSettingsScreen::class, 'api_rate_limit_anon', ['type' => 'integer', 'minimum' => 1]],
        'api_rate_limit_write'         => [ApiSettingsScreen::class, 'api_rate_limit_write', ['type' => 'integer', 'minimum' => 1]],
        'api_listing_rate'             => [ApiSettingsScreen::class, 'api_listing_rate', ['type' => 'integer', 'minimum' => 0]],
        'api_cache_max_age'            => [ApiSettingsScreen::class, 'api_cache_max_age', ['type' => 'integer', 'minimum' => 0]],
        'api_hide_phone'               => [ApiSettingsScreen::class, 'api_hide_phone', ['type' => 'boolean']],
        'api_photo_urls'               => [ApiSettingsScreen::class, 'api_photo_urls', ['type' => 'boolean']],
        'api_user_keys'                => [ApiSettingsScreen::class, 'api_user_keys', ['type' => 'boolean']],
        'api_registration'             => [ApiSettingsScreen::class, 'api_registration', ['type' => 'boolean']],
    ];

    /**
     * The settings page a FIELDS entry belongs to.
     */
    public static function page(string $form): string
    {
        return str_contains($form, '::') ? $form() : $form::register();
    }

    /**
     * The members' schemas, for the Settings component.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function schemas(): array
    {
        return array_map(static fn (array $entry): array => $entry[2], self::FIELDS);
    }

    /**
     * Every exposed setting as it is stored now, typed.
     *
     * @return array<string,mixed>
     */
    public function read(): array
    {
        $values = [];
        $out    = [];
        foreach (self::FIELDS as $member => [$form, $field, $schema]) {
            $page = self::page($form);
            $values[$page] ??= osc_settings_values($page);
            $out[$member] = self::typed(self::shape($values[$page][$field] ?? null, $schema), (string) $schema['type']);
        }
        // A shop always allows parent categories, whatever is stored.
        $out['selectable_parent_categories'] = (bool) osc_selectable_parent_categories();

        return $out;
    }

    /**
     * Change some settings, all or none: each form they belong to is saved whole, with its
     * stored values and the sent ones over them.
     *
     * @param array<string,mixed> $patch member => value, already checked against the schema
     *
     * @throws InvalidException with what the forms refused
     */
    public function save(array $patch): void
    {
        $byPage = [];
        $errors = [];
        $stored = [];
        // A plain value for a translated field (site_title) is the default language's text,
        // applied after any locale map (site_title_translations) so it wins over it.
        $ordered = array_filter($patch, 'is_array') + $patch;
        foreach ($ordered as $member => $value) {
            [$form, $field] = self::FIELDS[$member];
            $page = self::page($form);
            $stored[$page] ??= osc_settings_values($page);
            if (!is_array($stored[$page][$field] ?? null)) {
                $byPage[$page][$field] = $value;
                continue;
            }
            $current = $byPage[$page][$field] ?? $stored[$page][$field];
            $value = is_array($value) ? $value : [osc_language() => $value];
            foreach ($value as $code => $text) {
                if (!array_key_exists((string) $code, $current)) {
                    $errors[] = ['pointer' => '/' . $member . '/' . $code, 'code' => 'invalid', 'message' => _m('That language is not enabled on this site.')];
                    continue;
                }
                $current[(string) $code] = (string) $text;
            }
            $byPage[$page][$field] = $current;
        }
        if ($errors !== []) {
            throw InvalidException::all($errors);
        }
        Db::transaction(static function () use ($byPage): void {
            $errors = [];
            foreach ($byPage as $page => $changes) {
                $post   = self::post(osc_settings_values($page), $changes, SettingsPageRegistry::getInstance()->fields($page));
                $result = \Params::withRequest($post, static fn () => osc_settings_save($page));
                foreach ((array) ($result['errors'] ?? []) as $error) {
                    $errors[] = ['pointer' => '', 'code' => 'rejected', 'message' => trim(\mindstellar\utility\Sanitize::stripTags((string) $error))];
                }
            }
            if ($errors !== []) {
                throw InvalidException::all($errors);
            }
        });
    }

    /**
     * A form's whole submission as a browser would post it: a ticked box is present, an
     * unticked one absent, everything else a string.
     *
     * @param array<string,mixed>                $stored  field => stored value
     * @param array<string,mixed>                $changes field => new value
     * @param array<string,array<string,mixed>>  $fields  the form's declared fields
     *
     * @return array<string,string>
     */
    private static function post(array $stored, array $changes, array $fields): array
    {
        $post = [];
        foreach (array_replace($stored, $changes) as $name => $value) {
            if (is_array($value) && !empty($fields[$name]['translate'])) {
                foreach ($value as $code => $text) {
                    $post[Field::translatedName($fields[$name], (string) $code)] = (string) $text;
                }
                continue;
            }
            if (is_array($value) || $value === null) {
                continue;
            }
            if (($fields[$name]['type'] ?? '') === 'checkbox') {
                if ($value === true || (string) $value === '1') {
                    $post[$name] = '1';
                }
                continue;
            }
            $post[$name] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        return $post;
    }

    /**
     * A translated field's value as one member asks for it: the whole locale map for an
     * object member, the default language's text for a plain one.
     *
     * @param array<string,mixed> $schema
     */
    private static function shape(mixed $value, array $schema): mixed
    {
        if (!is_array($value) || $schema['type'] === 'object') {
            return $value;
        }

        return $value[osc_language()] ?? (reset($value) ?: '');
    }

    private static function typed(mixed $value, string $type): mixed
    {
        return match ($type) {
            'object'  => is_array($value) ? array_map('strval', $value) : [],
            'boolean' => $value === true || (string) $value === '1',
            'integer' => (int) $value,
            default   => $value === null ? '' : (string) $value,
        };
    }
}
