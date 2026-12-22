<?php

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

/**
 * EmailVariables class
 *
 * @since      3.0
 * @package    Shopclass
 * @subpackage classes
 * @author     Shopclass
 */
class EmailVariables
{
    use \mindstellar\base\SharedInstance;

    /** The placeholders osc_mailBeauty() fills in every email, whatever the template. */
    public const COMMON = array('{WEB_URL}', '{WEB_TITLE}', '{WEB_LINK}', '{CURRENT_DATE}', '{HOUR}', '{IP_ADDRESS}');

    private $variables;

    /**
     * A plain name for a core e-mail template, for the templates list. A template a plugin
     * adds, which has no name here, shows its internal name with the underscores as spaces.
     *
     * @param string $internalName the template key, such as email_item_inquiry
     *
     * @return string
     */
    public static function label(string $internalName): string
    {
        $labels = array(
            'email_item_inquiry'                      => __('Question about a listing'),
            'email_contact_user'                      => __('Message to a user'),
            'email_send_friend'                       => __('Listing sent to a friend'),
            'email_user_registration'                 => __('Welcome, new account'),
            'email_user_validation'                   => __('Confirm your account'),
            'email_user_forgot_password'              => __('Password reset'),
            'email_new_email'                         => __('Confirm a new e-mail address'),
            'email_item_validation'                   => __('Confirm a new listing'),
            'email_item_validation_non_register_user' => __('Confirm a new listing, guest'),
            'email_new_item_non_register_user'        => __('Listing posted, guest'),
            'email_alert_validation'                  => __('Confirm a search alert'),
            'email_comment_validated'                 => __('Comment approved'),
            'email_new_comment_user'                  => __('New comment on your listing'),
            'email_new_comment_admin'                 => __('New comment, to the admin'),
            'email_admin_new_item'                    => __('New listing, to the admin'),
            'email_admin_edited_item'                 => __('Edited listing, to the admin'),
            'email_admin_new_user'                    => __('New user, to the admin'),
            'email_admin_review_item'                 => __('Waiting for review, to the admin'),
            'email_admin_review_summary'              => __('Summary of what waits for review, to the admin'),
            'email_new_admin'                         => __('New admin account'),
            'email_warn_expiration'                   => __('Listing about to expire'),
            'email_listing_unpaid_reminder'           => __('Unpaid listing reminder'),
            'email_item_approved'                     => __('Listing approved'),
            'email_role_approved'                     => __('Role request approved'),
            'email_role_refused'                      => __('Role request refused'),
            'alert_email_hourly'                      => __('Search alert, hourly'),
            'alert_email_daily'                       => __('Search alert, daily'),
            'alert_email_weekly'                      => __('Search alert, weekly'),
        );

        return $labels[$internalName] ?? ucfirst(str_replace('_', ' ', $internalName));
    }

    /**
     * A template's subject as plain words: the site-name prefix is dropped and any other
     * placeholder reads as {item title} rather than {ITEM_TITLE}.
     *
     * @param string $subject
     *
     * @return string
     */
    public static function plainSubject(string $subject): string
    {
        $subject = preg_replace('/^\s*\{WEB_TITLE\}\s*[-:\x{2013}\x{2014}]?\s*/u', '', $subject) ?? $subject;

        return preg_replace_callback(
            '/\{([A-Z0-9_]+)\}/',
            static fn (array $m): string => '{' . strtolower(str_replace('_', ' ', $m[1])) . '}',
            $subject
        ) ?? $subject;
    }

    /**
     * The subject for the templates list as safe HTML: escaped, with each placeholder as an
     * italic word, e.g. `New comment on <em>listing title</em>`.
     */
    public static function plainSubjectHtml(string $subject): string
    {
        $html = '';
        foreach (self::subjectParts($subject) as $i => $part) {
            $html .= $i % 2 === 1 ? '<em>' . osc_esc_html($part) . '</em>' : osc_esc_html($part);
        }

        return $html;
    }

    /**
     * The words plainSubjectHtml() shows, as plain text for searching.
     */
    public static function subjectText(string $subject): string
    {
        return html_entity_decode(implode('', self::subjectParts($subject)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * @return array<int,string> text at even keys, placeholders as words at odd keys
     */
    private static function subjectParts(string $subject): array
    {
        $subject = preg_replace('/^\s*\{WEB_TITLE\}\s*[-:\x{2013}\x{2014}]?\s*/u', '', $subject) ?? $subject;
        $parts   = preg_split('/\{([A-Z0-9_]+)\}/', $subject, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($subject);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $parts[$i] = (string) preg_replace('/\bitem\b/', 'listing', strtolower(str_replace('_', ' ', $part)));
            }
        }

        return $parts;
    }

    /**
     * Populate the variable list with the built-in placeholders.
     */
    public function __construct()
    {
        $this->variables = array();
        $this->init();
    }

    /**
     *  Initialize menu representation.
     *
     * @return void
     */
    public function init()
    {
        $this->variables = array(
            '{USER_NAME}'                      => __('User name'),
            '{USER_EMAIL}'                     => __('User email'),
            '{VALIDATION_LINK}'                => __('Link for account validation.'),
            '{VALIDATION_URL}'                 => __('Url for account validation.'),
            '{ADS}'                            => __('List of listings, used when send alerts'),
            '{UNSUB_LINK}'                     => __('Unsubscribe link.'),
            '{WEB_URL}'                        => __('Site home page url.'),
            '{WEB_LINK}'                       => __('Site home page link.'),
            '{WEB_TITLE}'                      => __('Title of your site'),
            '{CURRENT_DATE}'                   => __('Current date'),
            '{HOUR}'                           => __('Hour'),
            '{IP_ADDRESS}'                     => __('User ip address'),
            '{REVIEW_KIND}'                    => __('What waits for review'),
            '{REVIEW_TEXT}'                    => __('Short description of the item'),
            '{REVIEW_LINK}'                    => __('Link to the item in the admin.'),
            '{REVIEW_URL}'                     => __('Url of the item in the admin.'),
            '{REVIEW_LIST}'                    => __('List of items new since the last summary'),
            '{REVIEW_COUNTS}'                  => __('List of what waits for you now, with links'),
            '{REVIEW_COUNT}'                   => __('Number of items listed'),
            '{ROLE}'                           => __('Name of the role'),
            '{ROLE_LINK}'                      => __('Link where a holder of the role starts'),
            '{ROLE_ANSWER}'                    => __('The site\'s answer to a refused request, empty when none was given'),
            '{ASK_AGAIN_DATE}'                 => __('Date from which the role can be asked for again'),
            '{ACCOUNT_LINK}'                   => __('Link to My account'),
            '{COMMENT_AUTHOR}'                 => __('Comment author name'),
            '{COMMENT_EMAIL}'                  => __('Comment author email'),
            '{COMMENT_TITLE}'                  => __('Comment title'),
            '{COMMENT_TEXT}'                   => __('Comment text content'),
            '{COMMENT_BODY}'                   => __('Comment body'),
            '{ITEM_URL}'                       => __('Listing url'),
            '{ITEM_EXPIRATION_DATE}'           => __('Item expiration date'),
            '{ITEM_LINK}'                      => __('Listing list'),
            '{ITEM_TITLE}'                     => __('Listing title'),
            '{ITEM_ID}'                        => __('Listing id'),
            '{CREDITS}'                        => __('Credits the listing costs'),
            '{DEADLINE}'                       => __('Date the unpaid listing is deleted'),
            '{PAY_URL}'                        => __('Url to pay for the listing'),
            '{PAY_LINK}'                       => __('Link to pay for the listing'),
            '{EDIT_LINK}'                      => __('Link for edit listing'),
            '{EDIT_URL}'                       => __('Url for edit listing'),
            '{DELETE_LINK}'                    => __('Delete listing link'),
            '{DELETE_URL}'                     => __('Delete listing url'),
            '{PASSWORD_LINK}'                  => __('Change user password link'),
            '{PASSWORD_URL}'                   => __('change user password url'),
            '{DATE_TIME}'                      => __('Date time'),
            '{FRIEND_NAME}'                    => __('Name of the friend who wants send'),
            '{FRIEND_EMAIL}'                   => __('Email of the friend who wants send'),
            '{COMMENT}'                        => __('Question about your listing'),
            '{CONTACT_NAME}'                   => __('Contact name'),
            '{USER_PHONE}'                     => __('User phone number'),
            '{ITEM_DESCRIPTION}'               => __('Listing description'),
            '{ITEM_DESCRIPTION_ALL_LANGUAGES}' => __('Listing description in all languages'),
            '{ITEM_PRICE}'                     => __('Listing price'),
            '{ITEM_COUNTRY}'                   => __('Listing country'),
            '{ITEM_REGION}'                    => __('Listing region'),
            '{ITEM_CITY}'                      => __('Listing city'),
            '{SELLER_NAME}'                    => __('Seller name'),
            '{SELLER_EMAIL}'                   => __('Seller email'),
            '{CONTACT_EMAIL}'                  => __('Contact name'),
        );
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Add new email variable and description
     *
     * @param string $key         Placeholder, braces included
     * @param string $description
     *
     * @return void
     */
    public function add($key, $description)
    {
        $this->variables[$key] = $description;
    }

    /**
     * Remove email variable from the array
     *
     * @param string $key
     *
     * @return void
     */
    public function remove($key)
    {
        unset($this->variables[$key]);
    }

    /**
     * The placeholders an email template may use, keyed by placeholder and described.
     *
     * @param array<string,mixed> $email Email template row; only s_internal_name is read
     *
     * @return array<string,string>
     */
    public function getVariables($email)
    {
        $array     = array();
        $variables = array(
            'email_alert_validation'                  => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{VALIDATION_LINK}'
            ),
            'alert_email_hourly'                      => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ADS}',
                '{UNSUB_LINK}'
            ),
            'alert_email_daily'                       => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ADS}',
                '{UNSUB_LINK}'
            ),
            'alert_email_weekly'                      => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ADS}',
                '{UNSUB_LINK}'
            ),
            'email_comment_validated'                 => array(
                '{COMMENT_AUTHOR}',
                '{COMMENT_EMAIL}',
                '{COMMENT_TITLE}',
                '{COMMENT_BODY}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{ITEM_TITLE}'
            ),
            'email_new_item_non_register_user'        => array(
                '{ITEM_ID}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ITEM_TITLE}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{EDIT_LINK}',
                '{EDIT_URL}',
                '{DELETE_LINK}',
                '{DELETE_URL}'
            ),
            'email_user_forgot_password'              => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{PASSWORD_LINK}',
                '{PASSWORD_URL}',
                '{DATE_TIME}'
            ),
            'email_user_registration'                 => array(
                '{USER_NAME}',
                '{USER_EMAIL}'
            ),
            'email_new_email'                         => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}'
            ),
            'email_user_validation'                   => array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}'
            ),
            'email_send_friend'                       => array(
                '{FRIEND_NAME}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{FRIEND_EMAIL}',
                '{ITEM_TITLE}',
                '{COMMENT}',
                '{ITEM_URL}',
                '{ITEM_LINK}'
            ),
            'email_item_inquiry'                      => array(
                '{CONTACT_NAME}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{USER_PHONE}',
                '{ITEM_TITLE}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{COMMENT}'
            ),
            'email_new_comment_admin'                 => array(
                '{COMMENT_AUTHOR}',
                '{COMMENT_EMAIL}',
                '{COMMENT_TITLE}',
                '{COMMENT_TEXT}',
                '{ITEM_TITLE}',
                '{ITEM_ID}',
                '{ITEM_URL}',
                '{ITEM_LINK}'
            ),
            'email_item_validation'                   => array(
                '{ITEM_DESCRIPTION_ALL_LANGUAGES}',
                '{ITEM_DESCRIPTION}',
                '{ITEM_COUNTRY}',
                '{ITEM_PRICE}',
                '{ITEM_REGION}',
                '{ITEM_CITY}',
                '{ITEM_ID}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ITEM_TITLE}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}'
            ),
            'email_admin_new_item'                    => array(
                '{EDIT_LINK}',
                '{EDIT_URL}',
                '{ITEM_DESCRIPTION_ALL_LANGUAGES}',
                '{ITEM_DESCRIPTION}',
                '{ITEM_COUNTRY}',
                '{ITEM_PRICE}',
                '{ITEM_REGION}',
                '{ITEM_CITY}',
                '{ITEM_ID}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ITEM_TITLE}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}'
            ),
            'email_admin_edited_item'                 => array(
                '{EDIT_LINK}',
                '{EDIT_URL}',
                '{ITEM_DESCRIPTION_ALL_LANGUAGES}',
                '{ITEM_DESCRIPTION}',
                '{ITEM_COUNTRY}',
                '{ITEM_PRICE}',
                '{ITEM_REGION}',
                '{ITEM_CITY}',
                '{ITEM_ID}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ITEM_TITLE}',
                '{ITEM_URL}',
                '{ITEM_LINK}'
            ),
            'email_item_validation_non_register_user' => array(
                '{ITEM_DESCRIPTION_ALL_LANGUAGES}',
                '{ITEM_DESCRIPTION}',
                '{ITEM_COUNTRY}',
                '{ITEM_PRICE}',
                '{ITEM_REGION}',
                '{ITEM_CITY}',
                '{ITEM_ID}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{ITEM_TITLE}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}',
                '{EDIT_LINK}',
                '{EDIT_URL}',
                '{DELETE_LINK}',
                '{DELETE_URL}'
            ),
            'email_admin_new_user'                    => array(
                '{USER_NAME}',
                '{USER_EMAIL}'
            ),
            'email_contact_user'                      => array(
                '{CONTACT_NAME}',
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{USER_PHONE}',
                '{COMMENT}'
            ),
            'email_new_comment_user'                  => array(
                '{COMMENT_AUTHOR}',
                '{COMMENT_EMAIL}',
                '{COMMENT_TITLE}',
                '{COMMENT_TEXT}',
                '{ITEM_TITLE}',
                '{ITEM_ID}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{SELLER_NAME}',
                '{SELLER_EMAIL}'
            ),
            'email_new_admin'                         => array(
                '{ADMIN_NAME}',
                '{USERNAME}',
                '{PASSWORD}',
                '{WEB_ADMIN_LINK}'
            ),
            'email_warn_expiration'                   => array(
                '{USER_NAME}',
                '{ITEM_TITLE}',
                '{ITEM_ID}',
                '{ITEM_EXPIRATION_DATE}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{SELLER_NAME}',
                '{SELLER_EMAIL}',
                '{CONTACT_NAME}',
                '{CONTACT_EMAIL}'
            ),
            'email_listing_unpaid_reminder'           => array(
                '{USER_NAME}',
                '{ITEM_TITLE}',
                '{ITEM_ID}',
                '{CREDITS}',
                '{DEADLINE}',
                '{PAY_URL}',
                '{PAY_LINK}'
            ),
            'email_item_approved'                     => array(
                '{USER_NAME}',
                '{ITEM_TITLE}',
                '{ITEM_ID}',
                '{ITEM_URL}',
                '{ITEM_LINK}'
            ),
            'email_role_approved'                     => array(
                '{USER_NAME}',
                '{ROLE}',
                '{ROLE_LINK}'
            ),
            'email_role_refused'                      => array(
                '{USER_NAME}',
                '{ROLE}',
                '{ROLE_ANSWER}',
                '{ASK_AGAIN_DATE}',
                '{ACCOUNT_LINK}'
            ),
            'email_admin_review_item'                 => array(
                '{REVIEW_KIND}',
                '{REVIEW_TEXT}',
                '{REVIEW_LINK}',
                '{REVIEW_URL}'
            ),
            'email_admin_review_summary'              => array(
                '{REVIEW_LIST}',
                '{REVIEW_COUNTS}',
                '{REVIEW_COUNT}'
            )
        );

        if (isset($email['s_internal_name']) && isset($variables[$email['s_internal_name']])) {
            foreach ($variables[$email['s_internal_name']] as $word) {
                $array[$word] = $this->variables[$word];
            }
        }

        return osc_apply_filter('email_legend_words', $array, @$email['s_internal_name']);
    }

    /**
     * The placeholders every email gets, with what each one is.
     *
     * @return array<string,string>
     */
    public function getCommonVariables()
    {
        $array = array();
        foreach (self::COMMON as $word) {
            $array[$word] = $this->variables[$word] ?? '';
        }

        return $array;
    }

    /**
     * Empty the variables array
     *
     * @return void
     */
    public function clear_menu()
    {
        $this->variables = array();
    }
}
