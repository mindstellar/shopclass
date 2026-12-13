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

declare(strict_types=1);

namespace mindstellar\mail;

use Admin;
use Item;
use mindstellar\admin\review\ReviewMail;
use mindstellar\admin\review\ReviewRecipients;
use mindstellar\billing\Billing;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\ListingCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\Returns;
use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\currency\CurrencyService;
use mindstellar\event\DispatcherInterface;
use mindstellar\listing\ListingStatus;
use mindstellar\mail\event\MailComposing;
use mindstellar\mail\event\MailSent;
use mindstellar\utility\ProjectLinks;
use OSCLocale;
use Page;
use Params;
use Session;
use User;
use View;

/**
 * The e-mails core sends. The older ones run on their hooks (emails.php keeps the fn_email_* names).
 * The shop mails (orders, product alerts) are sent by an instance that fires MailComposing and MailSent.
 */
final class CoreEmails
{
    private DispatcherInterface $events;

    /** Set by the order mails when a send fails, so the caller can try again later. */
    private static bool $orderMailFailed = false;

    public function __construct(?DispatcherInterface $events = null)
    {
        $this->events = $events ?? CoreServices::dispatcher();
    }

    private static function instance(): self
    {
        return Container::root()->get(self::class);
    }

    /**
     * Forget an earlier failed order mail, before firing a new one.
     *
     * @return void
     */
    public static function resetOrderMailFailure(): void
    {
        self::$orderMailFailed = false;
    }

    /**
     * Whether an order mail sent since resetOrderMailFailure() failed.
     *
     * @return bool
     */
    public static function orderMailFailed(): bool
    {
        return self::$orderMailFailed;
    }

    /**
     * Email the confirmation link for a newly created search alert.
     *
     * @param array<string,mixed> $alert  Alert row; only pk_i_id is read
     * @param string              $email  Subscriber address the alert was created with
     * @param string              $secret Alert secret used to build the activation link
     *
     * @return void
     */
    public static function alertValidation($alert, $email, $secret)
    {
        $user['s_name'] = '';

        // send alert validation email
        $prefLocale       = osc_language();
        $template         = self::template('email_alert_validation', $prefLocale);
        if (null === $template) {
            return;
        }

        $_title = osc_apply_filter(
            'email_title',
            osc_apply_filter(
                'email_alert_validation_title',
                $template['s_title'],
                $alert,
                $email,
                $secret
            )
        );
        $_body  = osc_apply_filter(
            'email_description',
            osc_apply_filter(
                'email_alert_validation_description',
                $template['s_text'],
                $alert,
                $email,
                $secret
            )
        );

        $validation_link = osc_user_activate_alert_url($alert['pk_i_id'], $secret, $email);
        $validation_link = '<a href ="' . $validation_link . '" target="_blank" >' . $validation_link . '</a>';

        $words   = array();
        $words[] = array(
            '{USER_NAME}',
            '{USER_EMAIL}',
            '{VALIDATION_LINK}'
        );
        $words[] = array(
            $user['s_name'],
            $email,
            $validation_link
        );

        $title = osc_apply_filter(
            'email_alert_validation_title_after',
            osc_mailBeauty($_title, $words, $template['locale']),
            $alert,
            $email,
            $secret
        );
        $body  = osc_apply_filter(
            'email_alert_validation_description_after',
            osc_mailBeauty($_body, $words, $template['locale']),
            $alert,
            $email,
            $secret
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $email,
            'to_name'  => $user['s_name'],
            'subject'  => $title,
            'body'     => $body,
            'secret_link' => true,
        );

        osc_sendMail($emailParams + array('locale' => $template['locale']));
    }

    /**
     * The editable page a digest is written from, in the site's language.
     *
     * @param string $internalName alert_email_hourly or alert_email_weekly
     *
     * @return array<string,string>|null The s_title, s_text and locale of that page, or null when none can be found
     */
    public static function alertTemplate($internalName)
    {
        return self::template($internalName, osc_language());
    }

    /**
     * The text of an e-mail template: the page text in the given locale, else in any other
     * locale, else the bundled English text. Null (and one log line) when none exists.
     * The site title in the mail follows the language picked here.
     *
     * @param string      $internalName Template page name, such as email_user_validation
     * @param string|null $locale       Locale code; the current user locale when null
     *
     * @return array{s_title:string,s_text:string,locale:string}|null
     */
    public static function template(string $internalName, ?string $locale = null): ?array
    {
        $locale ??= osc_current_user_locale();
        $page     = Page::getInstance()->findByInternalName($internalName);
        $texts    = is_array($page) && is_array($page['locale'] ?? null) ? $page['locale'] : array();
        $row      = isset($texts[$locale]['s_title']) ? $texts[$locale] : null;
        if ($row === null) {
            foreach ($texts as $code => $candidate) {
                if (is_array($candidate) && isset($candidate['s_title'])) {
                    $row    = $candidate;
                    $locale = (string) $code;
                    break;
                }
            }
        }
        if ($row !== null) {
            return array('s_title' => (string) $row['s_title'], 's_text' => (string) ($row['s_text'] ?? ''), 'locale' => $locale);
        }

        $bundled = Page::bundledEmailTemplates()[$internalName] ?? null;
        if ($bundled !== null) {
            return $bundled + array('locale' => $locale);
        }
        error_log('E-mail template "' . $internalName . '" has no text; mail not sent.');

        return null;
    }

    /**
     * Who a digest goes to, and the placeholder values for their copy of it.
     *
     * osc_runAlert() has already looked the account up, so a registered subscriber
     * arrives as their user row. That row has no fk_i_user_id, and testing for one sent
     * every registered subscriber into the no-account branch, greeting them by address.
     * A plugin firing the hook may still hand over an alert row, so that case still
     * finds the account behind it.
     *
     * The subject is plain text and the body is HTML, so the words come twice: as
     * written for the subject, escaped for the body.
     *
     * @param array<string,mixed> $user     A user row, or an alert row
     * @param string              $ads      Rendered listings block
     * @param array<string,mixed> $s_search The alert, for its unsubscribe secret
     *
     * @return array{user:array<string,mixed>,words:array<int,array<int,string>>,htmlWords:array<int,array<int,string>>}
     */
    public static function alertRecipient($user, $ads, $s_search)
    {
        if (empty($user['s_name']) && !empty($user['fk_i_user_id'])) {
            $account = User::getInstance()->findByPrimaryKey($user['fk_i_user_id']);
            if (isset($account['s_email'])) {
                $user = $account;
            }
        }
        if (empty($user['s_name'])) {
            $user['s_name'] = $user['s_email'];
        }

        $unsub_link = osc_user_unsubscribe_alert_url(
            $s_search['pk_i_id'],
            $user['s_email'],
            $s_search['s_secret']
        );
        $unsub_link = '<a href="' . $unsub_link . '">' . __('unsubscribe alert') . '</a>';

        [$words, $htmlWords] = self::words(
            array(
                '{USER_NAME}'  => $user['s_name'],
                '{USER_EMAIL}' => $user['s_email'],
                '{ADS}'        => $ads,
                '{UNSUB_LINK}' => $unsub_link,
            ),
            array('{USER_NAME}', '{USER_EMAIL}')
        );

        return array(
            'user'      => $user,
            'words'     => $words,
            'htmlWords' => $htmlWords,
        );
    }

    /**
     * Send a finished digest. The plain-text part is the HTML one, as it always was.
     *
     * @param array<string,mixed> $user
     * @param string              $title
     * @param string              $body
     * @param string|null         $locale the language the digest is written in
     *
     * @return void
     */
    public static function alertDeliver($user, $title, $body, ?string $locale = null)
    {
        osc_sendMail(array(
            'from'     => self::fromAddress(),
            'to'       => $user['s_email'],
            'to_name'  => $user['s_name'],
            'subject'  => $title,
            'body'     => $body,
            'locale'   => $locale,
        ));
    }

    /**
     * Email one subscriber the hourly digest of new listings matching their saved search.
     *
     * @deprecated 7.0.0 Core no longer sends hourly alerts; they go out daily.
     *
     * @param array<string,mixed> $user       Recipient; s_name, s_email and fk_i_user_id are read
     * @param string              $ads        Pre-rendered HTML list of the matching listings
     * @param array<string,mixed> $s_search   Saved-search row; pk_i_id and s_secret build the unsubscribe link
     * @param array<int,array<string,mixed>> $items New listings found since the last run
     * @param int                 $totalItems Total number of matches, which may exceed count($items)
     *
     * @return void
     */
    public static function alertHourly($user, $ads, $s_search, $items, $totalItems)
    {
        $template = self::alertTemplate('alert_email_hourly');
        if (null === $template) {
            return;
        }

        $_title = osc_apply_filter(
            'email_title',
            osc_apply_filter(
                'alert_email_hourly_title',
                $template['s_title'],
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            )
        );
        $_body  = osc_apply_filter(
            'email_description',
            osc_apply_filter(
                'alert_email_hourly_description',
                $template['s_text'],
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            )
        );

        // The two filters above see the alert row; from here $user is the account it
        // belongs to, which is what the _after filters and the mail itself get.
        $recipient = self::alertRecipient($user, $ads, $s_search);
        $user      = $recipient['user'];
        $words     = $recipient['words'];
        $htmlWords = $recipient['htmlWords'];

        self::alertDeliver(
            $user,
            osc_apply_filter(
                'alert_email_hourly_title_after',
                osc_mailBeauty($_title, $words, $template['locale']),
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            ),
            osc_apply_filter(
                'alert_email_hourly_description_after',
                osc_mailBeauty($_body, $htmlWords, $template['locale']),
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            ),
            $template['locale']
        );
    }

    /**
     * Email one subscriber the daily digest of new listings matching their saved search.
     *
     * @param array<string,mixed> $user       Recipient; s_name, s_email and fk_i_user_id are read
     * @param string              $ads        Pre-rendered HTML list of the matching listings
     * @param array<string,mixed> $s_search   Saved-search row; pk_i_id and s_secret build the unsubscribe link
     * @param array<int,array<string,mixed>> $items New listings found since the last run
     * @param int                 $totalItems Total number of matches, which may exceed count($items)
     *
     * @return void
     */
    public static function alertDaily($user, $ads, $s_search, $items, $totalItems)
    {
        $template = self::alertTemplate('alert_email_daily');
        if (null === $template) {
            return;
        }

        $_title = osc_apply_filter(
            'email_title',
            osc_apply_filter(
                'alert_email_daily_title',
                $template['s_title'],
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            )
        );
        $_body  = osc_apply_filter(
            'email_description',
            osc_apply_filter(
                'alert_email_daily_description',
                $template['s_text'],
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            )
        );

        // The two filters above see the alert row; from here $user is the account it
        // belongs to, which is what the _after filters and the mail itself get.
        $recipient = self::alertRecipient($user, $ads, $s_search);
        $user      = $recipient['user'];
        $words     = $recipient['words'];
        $htmlWords = $recipient['htmlWords'];

        self::alertDeliver(
            $user,
            osc_apply_filter(
                'alert_email_daily_title_after',
                osc_mailBeauty($_title, $words, $template['locale']),
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            ),
            osc_apply_filter(
                'alert_email_daily_description_after',
                osc_mailBeauty($_body, $htmlWords, $template['locale']),
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            ),
            $template['locale']
        );
    }

    /**
     * Email one subscriber the weekly digest of new listings matching their saved search.
     *
     * @param array<string,mixed> $user       Recipient; s_name, s_email and fk_i_user_id are read
     * @param string              $ads        Pre-rendered HTML list of the matching listings
     * @param array<string,mixed> $s_search   Saved-search row; pk_i_id and s_secret build the unsubscribe link
     * @param array<int,array<string,mixed>> $items New listings found since the last run
     * @param int                 $totalItems Total number of matches, which may exceed count($items)
     *
     * @return void
     */
    public static function alertWeekly($user, $ads, $s_search, $items, $totalItems)
    {
        $template = self::alertTemplate('alert_email_weekly');
        if (null === $template) {
            return;
        }

        $_title = osc_apply_filter(
            'email_title',
            osc_apply_filter(
                'alert_email_weekly_title',
                $template['s_title'],
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            )
        );
        $_body  = osc_apply_filter(
            'email_description',
            osc_apply_filter(
                'alert_email_weekly_description',
                $template['s_text'],
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            )
        );

        // The two filters above see the alert row; from here $user is the account it
        // belongs to, which is what the _after filters and the mail itself get.
        $recipient = self::alertRecipient($user, $ads, $s_search);
        $user      = $recipient['user'];
        $words     = $recipient['words'];
        $htmlWords = $recipient['htmlWords'];

        self::alertDeliver(
            $user,
            osc_apply_filter(
                'alert_email_weekly_title_after',
                osc_mailBeauty($_title, $words, $template['locale']),
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            ),
            osc_apply_filter(
                'alert_email_weekly_description_after',
                osc_mailBeauty($_body, $htmlWords, $template['locale']),
                $user,
                $ads,
                $s_search,
                $items,
                $totalItems
            ),
            $template['locale']
        );
    }

    /**
     * Tell a comment author their comment has been approved.
     *
     * @param array<string,mixed> $aComment Comment row; s_author_name, s_author_email, s_title and s_body are read
     *
     * @return void
     */
    public static function commentValidated($aComment)
    {
        $content = self::template('email_comment_validated');

        if (null !== $content) {
            $words   = array();
            $words[] = array(
                '{COMMENT_AUTHOR}',
                '{COMMENT_EMAIL}',
                '{COMMENT_TITLE}',
                '{COMMENT_BODY}',
                '{ITEM_URL}',
                '{ITEM_LINK}',
                '{ITEM_TITLE}'
            );
            $words[] = array(
                $aComment['s_author_name'],
                $aComment['s_author_email'],
                $aComment['s_title'],
                $aComment['s_body'],
                osc_item_url(),
                '<a href="' . osc_item_url() . '">' . osc_item_url() . '</a>',
                osc_item_title()
            );

            $title = osc_apply_filter(
                'email_comment_validated_title_after',
                osc_mailBeauty(osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_comment_validated_title', $content['s_title'], $aComment)
                ), $words, $content['locale']),
                $aComment
            );
            $body  = osc_apply_filter(
                'email_comment_validated_description_after',
                osc_mailBeauty(osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_comment_validated_description', $content['s_text'], $aComment)
                ), $words, $content['locale']),
                $aComment
            );

            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $aComment['s_author_email'],
                'to_name'  => $aComment['s_author_name'],
                'subject'  => $title,
                'body'     => $body,
            );
            osc_sendMail($emailParams + array('locale' => $content['locale']));
        }
    }

    /**
     * Confirm to a guest poster that their listing was published, with its edit link.
     *
     * @param array<string,mixed> $item Listing row; pk_i_id, s_secret, s_title and the contact fields are read
     *
     * @return void
     */
    public static function newItemNonRegisterUser($item)
    {
        $content = self::template('email_new_item_non_register_user');

        if (null === $content) {
            return;
        }

        $item_url   = osc_item_url();
        $item_url   = '<a href="' . $item_url . '" >' . $item_url . '</a>';
        $edit_url   = osc_item_edit_url($item['s_secret'], $item['pk_i_id']);
        $delete_url = osc_item_delete_url($item['s_secret'], $item['pk_i_id']);

        $words   = array();
        $words[] = array(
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
        );
        $words[] = array(
            $item['pk_i_id'],
            $item['s_contact_name'],
            $item['s_contact_email'],
            $item['s_title'],
            osc_item_url(),
            $item_url,
            '<a href="' . $edit_url . '">' . $edit_url . '</a>',
            $edit_url,
            '<a href="' . $delete_url . '">' . $delete_url . '</a>',
            $delete_url
        );

        $title = osc_apply_filter(
            'email_new_item_non_register_user_title_after',
            osc_mailBeauty(osc_apply_filter(
                'email_title',
                osc_apply_filter('email_new_item_non_register_user_title', $content['s_title'], $item)
            ), $words, $content['locale']),
            $item
        );
        $body  = osc_apply_filter(
            'email_new_item_non_register_user_description_after',
            osc_mailBeauty(osc_apply_filter(
                'email_description',
                osc_apply_filter('email_new_item_non_register_user_description', $content['s_text'], $item)
            ), $words, $content['locale']),
            $item
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $item['s_contact_email'],
            'to_name'  => $item['s_contact_name'],
            'subject'  => $title,
            'body'     => $body,
            'secret_link' => true,
        );

        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Email a user the link that lets them set a new password.
     *
     * @param array<string,mixed> $user         User row; s_name and s_email are read
     * @param string              $password_url Password-recovery URL
     *
     * @return void
     */
    public static function userForgotPassword($user, $password_url)
    {
        $content = self::template('email_user_forgot_password');

        if (null !== $content) {
            $words   = array();
            $words[] = array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{PASSWORD_LINK}',
                '{PASSWORD_URL}',
                '{DATE_TIME}'
            );
            $words[] = array(
                $user['s_name'],
                $user['s_email'],
                '<a href="' . $password_url . '">' . $password_url . '</a>',
                $password_url,
                date(osc_date_format() ?: 'Y-m-d') . ' ' . date(osc_time_format() ?: 'H:i:00')
            );

            $title = osc_apply_filter(
                'email_user_forgot_pass_word_title_after',
                osc_mailBeauty(
                    osc_apply_filter(
                        'email_title',
                        osc_apply_filter('email_user_forgot_pass_word_title', $content['s_title'], $user, $password_url)
                    ),
                    $words,
                    $content['locale']
                ),
                $user,
                $password_url
            );
            $body  = osc_apply_filter(
                'email_user_forgot_password_description_after',
                osc_mailBeauty(
                    osc_apply_filter(
                        'email_description',
                        osc_apply_filter(
                            'email_user_forgot_password_description',
                            $content['s_text'],
                            $user,
                            $password_url
                        )
                    ),
                    $words,
                    $content['locale']
                ),
                $user,
                $password_url
            );

            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $user['s_email'],
                'to_name'  => $user['s_name'],
                'subject'  => $title,
                'body'     => $body,
                'secret_link' => true,
            );

            osc_sendMail($emailParams + array('locale' => $content['locale']));
        }
    }

    /**
     * Send the welcome email that follows a successful registration.
     *
     * @param array<string,mixed> $user User row; s_name and s_email are read
     *
     * @return void
     */
    public static function userRegistration($user)
    {
        $content = self::template('email_user_registration');

        if (null !== $content) {
            $words   = array();
            $words[] = array(
                '{USER_NAME}',
                '{USER_EMAIL}'
            );
            $words[] = array(
                $user['s_name'],
                $user['s_email']
            );

            $title = osc_apply_filter(
                'email_user_registration_title_after',
                osc_mailBeauty(
                    osc_apply_filter(
                        'email_title',
                        osc_apply_filter('email_user_registration_title', $content['s_title'], $user)
                    ),
                    $words,
                    $content['locale']
                ),
                $user
            );
            $body  = osc_apply_filter(
                'email_user_registration_description_after',
                osc_mailBeauty(osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_user_registration_description', $content['s_text'], $user)
                ), $words, $content['locale']),
                $user
            );

            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $user['s_email'],
                'to_name'  => $user['s_name'],
                'subject'  => $title,
                'body'     => $body,
            );

            osc_sendMail($emailParams + array('locale' => $content['locale']));
        }
    }

    /**
     * Email the confirmation link to an address a user is changing to.
     *
     * @param string $new_email      Address awaiting confirmation
     * @param string $validation_url Link that confirms the change
     *
     * @return void
     */
    public static function newEmail($new_email, $validation_url)
    {
        $content = self::template('email_new_email');

        if (null !== $content) {
            $words   = array();
            $words[] = array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}'
            );
            $words[] = array(
                Session::getInstance()->_get('userName'),
                Params::getParam('new_email'),
                '<a href="' . $validation_url . '" >' . $validation_url . '</a>',
                $validation_url
            );

            $title = osc_apply_filter(
                'email_new_email_title_after',
                osc_mailBeauty(osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_new_email_title', $content['s_title'], $new_email, $validation_url)
                ), $words, $content['locale']),
                $new_email,
                $validation_url
            );
            $body  = osc_apply_filter(
                'email_new_email_description_after',
                osc_mailBeauty(
                    osc_apply_filter(
                        'email_description',
                        osc_apply_filter('email_new_email_description', $content['s_text'], $new_email, $validation_url)
                    ),
                    $words,
                    $content['locale']
                ),
                $new_email,
                $validation_url
            );

            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $new_email,
                'to_name'  => Session::getInstance()->_get('userName'),
                'subject'  => $title,
                'body'     => $body,
                'secret_link' => true,
            );
            osc_sendMail($emailParams + array('locale' => $content['locale']));
        } else {
            osc_add_flash_error_message(
                _m('We tried to sent you an e-mail, but it failed. Please, contact an administrator')
            );
        }
    }

    /**
     * Email a new account its activation link.
     *
     * @param array<string,mixed> $user  User row; pk_i_id, s_name and s_email are read
     * @param array<string,mixed> $input Insert payload the account was created from; s_secret is read
     *
     * @return void
     */
    public static function userValidation($user, $input)
    {
        $content = self::template('email_user_validation');

        if (null !== $content) {
            $validation_url = osc_user_activate_url($user['pk_i_id'], $input['s_secret']);
            $words          = array();
            $words[]        = array(
                '{USER_NAME}',
                '{USER_EMAIL}',
                '{VALIDATION_LINK}',
                '{VALIDATION_URL}'
            );
            $words[]        = array(
                $user['s_name'],
                $user['s_email'],
                '<a href="' . $validation_url . '" >' . $validation_url . '</a>',
                $validation_url
            );

            $title = osc_apply_filter(
                'email_user_validation_title_after',
                osc_mailBeauty(osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_user_validation_title', $content['s_title'], $user, $input)
                ), $words, $content['locale']),
                $user,
                $input
            );
            $body  = osc_apply_filter(
                'email_user_validation_description_after',
                osc_mailBeauty(
                    osc_apply_filter(
                        'email_description',
                        osc_apply_filter('email_user_validation_description', $content['s_text'], $user, $input)
                    ),
                    $words,
                    $content['locale']
                ),
                $user,
                $input
            );

            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $user['s_email'],
                'to_name'  => $user['s_name'],
                'subject'  => $title,
                'body'     => $body,
                'secret_link' => true,
            );
            osc_sendMail($emailParams + array('locale' => $content['locale']));
        }
    }

    /**
     * Forward a listing to the address given in the "send to a friend" form.
     *
     * @param array<string,mixed> $aItem Form payload: yourName, yourEmail, friendName, friendEmail, message, s_title
     *
     * @return void
     */
    public static function sendFriend($aItem)
    {
        $content = self::template('email_send_friend');

        if (null === $content) {
            return;
        }

        $item_url = osc_item_url();
        $item_url = '<a href="' . $item_url . '" >' . $item_url . '</a>';

        [$titleWords, $words] = self::words(array(
            '{FRIEND_NAME}'  => $aItem['friendName'],
            '{USER_NAME}'    => $aItem['yourName'],
            '{USER_EMAIL}'   => $aItem['yourEmail'],
            '{FRIEND_EMAIL}' => $aItem['friendEmail'],
            '{ITEM_TITLE}'   => $aItem['s_title'],
            '{COMMENT}'      => $aItem['message'],
            '{ITEM_URL}'     => osc_item_url(),
            '{ITEM_LINK}'    => $item_url,
        ), array('{FRIEND_NAME}', '{USER_NAME}', '{USER_EMAIL}', '{FRIEND_EMAIL}', '{COMMENT}'));

        $title = osc_apply_filter('email_send_friend_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_send_friend_title', $content['s_title'], $aItem)
        ), $titleWords, $content['locale']), $aItem);
        $body  = osc_apply_filter(
            'email_send_friend_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_send_friend_description', $content['s_text'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );

        $emailParams = array(
            'from'      => self::fromAddress(),
            'from_name' => Mailer::siteTitle(array('locale' => $content['locale'])),
            'to'        => $aItem['friendEmail'],
            'to_name'   => $aItem['friendName'],
            'reply_to'  => $aItem['yourEmail'],
            'subject'   => $title,
            'body'      => $body . \mindstellar\security\MessageGuard::reportFooter(
                (string) $aItem['yourEmail'],
                (string) $aItem['friendEmail']
            ),
        );

        if (osc_notify_contact_friends()) {
            $emailParams['add_bcc'] = array_column(ReviewRecipients::everyone(), 'email');
        }

        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Placeholder lists for osc_mailBeauty(): one for the subject and one for the body. Text a
     * visitor typed is escaped in the body, with its line breaks kept, and has its tags removed in
     * the subject.
     *
     * @param array<string,mixed> $values  placeholder => value
     * @param string[]            $visitor the placeholders that hold what a visitor typed
     *
     * @return array{0:array<int,array<int,mixed>>,1:array<int,array<int,mixed>>} subject words, body words
     */
    public static function words(array $values, array $visitor): array
    {
        $title = $values;
        $body  = $values;
        foreach ($visitor as $key) {
            $title[$key] = \mindstellar\utility\Sanitize::stripTags((string) $values[$key]);
            $body[$key]  = nl2br(osc_esc_html((string) $values[$key]));
        }

        return array(
            array(array_keys($title), array_values($title)),
            array(array_keys($body), array_values($body)),
        );
    }

    /**
     * Deliver a listing contact-form enquiry to the seller.
     *
     * @param array<string,mixed> $aItem Form payload: id, yourName, yourEmail, phoneNumber, message
     *
     * @return void
     */
    public static function itemInquiry($aItem)
    {
        $id          = $aItem['id'];
        $yourEmail   = $aItem['yourEmail'];
        $yourName    = $aItem['yourName'];
        $phoneNumber = $aItem['phoneNumber'];
        $message     = $aItem['message'];

        $path = null;
        $item = Item::getInstance()->findByPrimaryKey($id);
        View::getInstance()->_exportVariableToView('item', $item);

        $content = self::template('email_item_inquiry');

        if (null === $content) {
            return;
        }

        $item_url  = osc_item_url();
        $item_link = '<a href="' . $item_url . '" >' . $item_url . '</a>';

        [$titleWords, $words] = self::words(array(
            '{CONTACT_NAME}' => $item['s_contact_name'],
            '{USER_NAME}'    => $yourName,
            '{USER_EMAIL}'   => $yourEmail,
            '{USER_PHONE}'   => $phoneNumber,
            '{ITEM_TITLE}'   => $item['s_title'],
            '{ITEM_URL}'     => $item_url,
            '{ITEM_LINK}'    => $item_link,
            '{COMMENT}'      => $message,
        ), array('{CONTACT_NAME}', '{USER_NAME}', '{USER_EMAIL}', '{USER_PHONE}', '{COMMENT}'));

        $title = osc_apply_filter('email_item_inquiry_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_item_inquiry_title', $content['s_title'], $aItem)
        ), $titleWords, $content['locale']), $aItem);
        $body  = osc_apply_filter(
            'email_item_inquiry_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_item_inquiry_description', $content['s_text'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );

        $emailParams = array(
            'from'      => self::fromAddress(),
            'from_name' => Mailer::siteTitle(array('locale' => $content['locale'])),
            'to'        => $item['s_contact_email'],
            'to_name'   => $item['s_contact_name'],
            'reply_to'  => $yourEmail,
            'subject'   => $title,
            'body'      => $body . \mindstellar\security\MessageGuard::reportFooter(
                (string) $yourEmail,
                (string) $item['s_contact_email']
            ),
        );

        if (osc_notify_contact_item()) {
            $emailParams['add_bcc'] = array_column(ReviewRecipients::everyone(), 'email');
        }

        if (osc_item_attachment()) {
            // CWebItem refuses a bad file before the mail is built.
            $attachment = osc_mail_upload_attachment('attachment');
            if (is_array($attachment)) {
                $emailParams['attachment'] = $attachment;
            }
        }

        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Notify every administrator that a comment was posted on a listing.
     *
     * @param array<string,mixed> $aItem Comment payload: id, title, body, authorName, authorEmail
     *
     * @return void
     */
    public static function newCommentAdmin($aItem)
    {
        $authorName  = trim(\mindstellar\utility\Sanitize::stripTags((string) $aItem['authorName']));
        $authorEmail = trim(\mindstellar\utility\Sanitize::stripTags((string) $aItem['authorEmail']));
        $body        = trim((string) $aItem['body']);
        // only \n -> <br/>
        $body   = nl2br(\mindstellar\utility\Sanitize::stripTags($body));
        $title  = $aItem['title'];
        $itemId = $aItem['id'];

        $item = Item::getInstance()->findByPrimaryKey($itemId);
        View::getInstance()->_exportVariableToView('item', $item);
        $itemURL = osc_item_url();
        $itemURL = '<a href="' . $itemURL . '" >' . $itemURL . '</a>';

        $content = self::template('email_new_comment_admin');

        if (null === $content) {
            return;
        }

        $words   = array();
        $words[] = array(
            '{COMMENT_AUTHOR}',
            '{COMMENT_EMAIL}',
            '{COMMENT_TITLE}',
            '{COMMENT_TEXT}',
            '{ITEM_TITLE}',
            '{ITEM_ID}',
            '{ITEM_URL}',
            '{ITEM_LINK}'
        );
        $words[] = array(
            $authorName,
            $authorEmail,
            $title,
            $body,
            $item['s_title'],
            $itemId,
            osc_item_url(),
            $itemURL
        );

        $title_email = osc_apply_filter(
            'email_new_comment_admin_title_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_new_comment_admin_title', $content['s_title'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );
        $body_email  = osc_apply_filter(
            'email_new_comment_admin_description_after',
            osc_mailBeauty(osc_apply_filter(
                'email_description',
                osc_apply_filter('email_new_comment_admin_description', $content['s_text'], $aItem)
            ), $words, $content['locale']),
            $aItem
        );

        foreach (ReviewRecipients::forPage(ReviewMail::page('comment.new')) as $admin) {
            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $admin['email'],
                'to_name'  => __('Admin'),
                'subject'  => $title_email,
                'body'     => $body_email,
            );
            osc_sendMail($emailParams + array('locale' => $content['locale']));
        }
    }

    /**
     * Email a registered poster the activation link for their new listing.
     *
     * @param array<string,mixed> $item Listing row; pk_i_id, s_secret, locale and the contact fields are read
     *
     * @return void
     */
    public static function itemValidation($item)
    {
        View::getInstance()->_exportVariableToView('item', $item);
        $contactEmail = $item['s_contact_email'];
        $contactName  = $item['s_contact_name'];
        $locale       = osc_current_user_locale();
        $content = self::template('email_item_validation');

        if (null === $content) {
            return;
        }

        $item_url  = osc_item_url();
        $item_link = '<a href="' . $item_url . '" >' . $item_url . '</a>';

        $all = '';

        if (isset($item['locale'])) {
            foreach ($item['locale'] as $locale => $data) {
                $locale_name = OSCLocale::getInstance()->findByCode($locale);
                $all         .= '<br/>';
                if (isset($locale_name[0]) && isset($locale_name[0]['s_name'])) {
                    $all .= __('Language') . ': ' . $locale_name[0]['s_name'] . '<br/>';
                } else {
                    $all .= __('Language') . ': ' . $locale . '<br/>';
                }
                $all .= __('Title') . ': ' . $data['s_title'] . '<br/>';
                $all .= __('Description') . ': ' . $data['s_description'] . '<br/>';
                $all .= '<br/>';
            }
        } else {
            $all .= __('Title') . ': ' . $item['s_title'] . '<br/>';
            $all .= __('Description') . ': ' . $item['s_description'] . '<br/>';
        }

        // Format activation URL
        $validation_url = osc_item_activate_url($item['s_secret'], $item['pk_i_id']);

        $words   = array();
        $words[] = array(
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
        );
        $words[] = array(
            $all,
            $item['s_description'],
            $item['s_country'],
            osc_format_price($item['i_price']),
            $item['s_region'],
            $item['s_city'],
            $item['pk_i_id'],
            $item['s_contact_name'],
            $item['s_contact_email'],
            $item['s_title'],
            $item_url,
            $item_link,
            '<a href="' . $validation_url . '" >' . $validation_url . '</a>',
            $validation_url
        );

        $title = osc_apply_filter('email_item_validation_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_item_validation_title', $content['s_title'], $item)
        ), $words, $content['locale']), $item);
        $body  = osc_apply_filter(
            'email_item_validation_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_item_validation_description', $content['s_text'], $item)
                ),
                $words,
                $content['locale']
            ),
            $item
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $contactEmail,
            'to_name'  => $contactName,
            'subject'  => $title,
            'body'     => $body,
            'secret_link' => true,
        );
        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Notify every administrator that a listing was posted.
     *
     * @param array<string,mixed> $item Listing row; pk_i_id, s_secret, locale and the contact fields are read
     *
     * @return void
     */
    public static function adminNewItem($item)
    {
        $mail = self::adminItemMail('email_admin_new_item', $item);
        if ($mail === null) {
            return;
        }
        [$content, $words] = $mail;

        $title = osc_apply_filter('email_admin_new_item_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_admin_new_item_title', $content['s_title'], $item)
        ), $words, $content['locale']), $item);
        $body  = osc_apply_filter(
            'email_admin_new_item_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_admin_new_item_description', $content['s_text'], $item)
                ),
                $words,
                $content['locale']
            ),
            $item
        );

        self::mailAdmins($title, $body, $content['locale']);
    }

    /**
     * Notify every administrator that a member's edit is held until they approve it.
     *
     * @param array<string,mixed> $item Listing row; pk_i_id, s_secret, locale and the contact fields are read
     *
     * @return void
     */
    public static function adminEditedItem($item)
    {
        $mail = self::adminItemMail('email_admin_edited_item', $item);
        if ($mail === null) {
            return;
        }
        [$content, $words] = $mail;

        $title = osc_apply_filter('email_admin_edited_item_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_admin_edited_item_title', $content['s_title'], $item)
        ), $words, $content['locale']), $item);
        $body  = osc_apply_filter(
            'email_admin_edited_item_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_admin_edited_item_description', $content['s_text'], $item)
                ),
                $words,
                $content['locale']
            ),
            $item
        );

        self::mailAdmins($title, $body, $content['locale']);
    }

    /**
     * The template and placeholder words of an admin mail about a listing, or null with no template.
     *
     * @param array<string,mixed> $item
     *
     * @return array{0:array{s_title:string,s_text:string,locale:string},1:array<int,array<int,mixed>>}|null
     */
    private static function adminItemMail(string $name, $item): ?array
    {
        View::getInstance()->_exportVariableToView('item', $item);
        $content = self::template($name);

        if (null === $content) {
            return null;
        }

        $item_url  = osc_item_url();
        $item_link = '<a href="' . $item_url . '" >' . $item_url . '</a>';

        $all = '';

        if (isset($item['locale'])) {
            foreach ($item['locale'] as $locale => $data) {
                $locale_name = OSCLocale::getInstance()->findByCode($locale);
                $all         .= '<br/>';
                if (isset($locale_name[0]) && isset($locale_name[0]['s_name'])) {
                    $all .= __('Language') . ': ' . $locale_name[0]['s_name'] . '<br/>';
                } else {
                    $all .= __('Language') . ': ' . $locale . '<br/>';
                }
                $all .= __('Title') . ': ' . $data['s_title'] . '<br/>';
                $all .= __('Description') . ': ' . $data['s_description'] . '<br/>';
                $all .= '<br/>';
            }
        } else {
            $all .= __('Title') . ': ' . $item['s_title'] . '<br/>';
            $all .= __('Description') . ': ' . $item['s_description'] . '<br/>';
        }

        // Format activation URL
        $validation_url = osc_item_activate_url($item['s_secret'], $item['pk_i_id']);

        // Format admin edit URL
        $admin_edit_url = osc_item_admin_edit_url($item['pk_i_id']);

        $words   = array();
        $words[] = array(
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
        );
        $words[] = array(
            '<a href="' . $admin_edit_url . '" >' . $admin_edit_url . '</a>',
            $admin_edit_url,
            $all,
            $item['s_description'],
            $item['s_country'],
            osc_format_price($item['i_price']),
            $item['s_region'],
            $item['s_city'],
            $item['pk_i_id'],
            $item['s_contact_name'],
            $item['s_contact_email'],
            $item['s_title'],
            $item_url,
            $item_link,
            '<a href="' . $validation_url . '" >' . $validation_url . '</a>',
            $validation_url
        );

        return array($content, $words);
    }

    /**
     * Send one mail to every administrator with an e-mail address.
     */
    private static function mailAdmins(string $title, string $body, string $locale): void
    {
        foreach (ReviewRecipients::forPage(ReviewMail::page('listing.new')) as $admin) {
            $emailParams = array(
                'from'     => self::fromAddress(),
                'to'       => $admin['email'],
                'to_name'  => __('Admin'),
                'subject'  => $title,
                'body'     => $body,
                'secret_link' => true,
            );
            osc_sendMail($emailParams + array('locale' => $locale));
        }
    }

    /**
     * Email a guest poster the activation link for their new listing.
     *
     * @param array<string,mixed> $item Listing row; pk_i_id, s_secret, locale and the contact fields are read
     *
     * @return void
     */
    public static function itemValidationNonRegisterUser($item)
    {
        View::getInstance()->_exportVariableToView('item', $item);

        $content = self::template('email_item_validation_non_register_user');

        if (null === $content) {
            return;
        }

        $item_url   = osc_item_url();
        $item_link  = '<a href="' . $item_url . '" >' . $item_url . '</a>';
        $edit_url   = osc_item_edit_url($item['s_secret'], $item['pk_i_id']);
        $delete_url = osc_item_delete_url($item['s_secret'], $item['pk_i_id']);

        $all = '';

        if (isset($item['locale'])) {
            foreach ($item['locale'] as $locale => $data) {
                $locale_name = OSCLocale::getInstance()->findByCode($locale);
                $all         .= '<br/>';
                if (isset($locale_name[0]) && isset($locale_name[0]['s_name'])) {
                    $all .= __('Language') . ': ' . $locale_name[0]['s_name'] . '<br/>';
                } else {
                    $all .= __('Language') . ': ' . $locale . '<br/>';
                }
                $all .= __('Title') . ': ' . $data['s_title'] . '<br/>';
                $all .= __('Description') . ': ' . $data['s_description'] . '<br/>';
                $all .= '<br/>';
            }
        } else {
            $all .= __('Title') . ': ' . $item['s_title'] . '<br/>';
            $all .= __('Description') . ': ' . $item['s_description'] . '<br/>';
        }

        // Format activation URL
        $validation_url = osc_item_activate_url($item['s_secret'], $item['pk_i_id']);

        $words   = array();
        $words[] = array(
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
        );
        $words[] = array(
            $all,
            $item['s_description'],
            $item['s_country'],
            osc_format_price($item['i_price']),
            $item['s_region'],
            $item['s_city'],
            $item['pk_i_id'],
            $item['s_contact_name'],
            $item['s_contact_email'],
            $item['s_title'],
            $item_url,
            $item_link,
            '<a href="' . $validation_url . '" >' . $validation_url . '</a>',
            $validation_url,
            '<a href="' . $edit_url . '">' . $edit_url . '</a>',
            $edit_url,
            '<a href="' . $delete_url . '">' . $delete_url . '</a>',
            $delete_url
        );

        $title = osc_apply_filter(
            'email_item_validation_non_register_user_title_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_item_validation_non_register_user_title', $content['s_title'], $item)
                ),
                $words,
                $content['locale']
            ),
            $item
        );
        $body  = osc_apply_filter(
            'email_item_validation_non_register_user_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_item_validation_non_register_user_description', $content['s_text'], $item)
                ),
                $words,
                $content['locale']
            ),
            $item
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $item['s_contact_email'],
            'to_name'  => $item['s_contact_name'],
            'subject'  => $title,
            'body'     => $body,
            'secret_link' => true,
        );

        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Notify every administrator that a user account was created.
     *
     * @param array<string,mixed> $user User row; s_name and s_email are read
     *
     * @return void
     */
    public static function adminNewUser($user)
    {
        $content = self::template('email_admin_new_user');

        if (null !== $content) {
            $words   = array();
            $words[] = array(
                '{USER_NAME}',
                '{USER_EMAIL}'
            );
            $words[] = array(
                $user['s_name'],
                $user['s_email']
            );

            $title = osc_apply_filter(
                'email_admin_user_registration_title_after',
                osc_mailBeauty(osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_admin_user_registration_title', $content['s_title'], $user)
                ), $words, $content['locale']),
                $user
            );
            $body  = osc_apply_filter(
                'email_admin_user_regsitration_description_after',
                osc_mailBeauty(
                    osc_apply_filter(
                        'email_description',
                        osc_apply_filter('email_admin_user_regsitration_description', $content['s_text'], $user)
                    ),
                    $words,
                    $content['locale']
                ),
                $user
            );

            foreach (ReviewRecipients::forPage(ReviewMail::page('user.new')) as $admin) {
                $emailParams = array(
                    'from'     => self::fromAddress(),
                    'to'       => $admin['email'],
                    'to_name'  => osc_page_title(),
                    'subject'  => $title,
                    'body'     => $body,
                );
                osc_sendMail($emailParams + array('locale' => $content['locale']));
            }
        }
    }

    /**
     * Deliver a message sent from a user's public profile contact form.
     *
     * @param int|string $id          Id of the user being contacted, as supplied by the request
     * @param string     $yourEmail   Sender address
     * @param string     $yourName    Sender name
     * @param string     $phoneNumber Sender phone number
     * @param string     $message     Message body
     *
     * @return void
     */
    public static function contactUser($id, $yourEmail, $yourName, $phoneNumber, $message)
    {
        $content = self::template('email_contact_user');

        if (null === $content) {
            return;
        }

        [$titleWords, $words] = self::words(array(
            '{CONTACT_NAME}' => osc_user_name(),
            '{USER_NAME}'    => $yourName,
            '{USER_EMAIL}'   => $yourEmail,
            '{USER_PHONE}'   => $phoneNumber,
            '{COMMENT}'      => $message,
        ), array('{CONTACT_NAME}', '{USER_NAME}', '{USER_EMAIL}', '{USER_PHONE}', '{COMMENT}'));

        $title = osc_apply_filter('email_item_inquiry_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter(
                'email_item_inquiry_title',
                $content['s_title'],
                $id,
                $yourEmail,
                $yourName,
                $phoneNumber,
                $message
            )
        ), $titleWords, $content['locale']), $id, $yourEmail, $yourName, $phoneNumber, $message);
        $body  = osc_apply_filter(
            'email_item_inquiry_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter(
                        'email_item_inquiry_description',
                        $content['s_text'],
                        $id,
                        $yourEmail,
                        $yourName,
                        $phoneNumber,
                        $message
                    )
                ),
                $words,
                $content['locale']
            ),
            $id,
            $yourEmail,
            $yourName,
            $phoneNumber,
            $message
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => osc_user_email(),
            'to_name'  => osc_user_name(),
            'reply_to' => $yourEmail,
            'subject'  => $title,
            'body'     => $body . \mindstellar\security\MessageGuard::reportFooter((string) $yourEmail, (string) osc_user_email()),
        );

        if (osc_notify_contact_item()) {
            $emailParams['add_bcc'] = array_column(ReviewRecipients::everyone(), 'email');
        }

        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Notify a listing's owner that a comment was posted on it.
     *
     * @param array<string,mixed> $aItem Comment payload: id, title, body, authorName, authorEmail
     *
     * @return void
     */
    public static function newCommentUser($aItem)
    {
        $authorName  = trim(\mindstellar\utility\Sanitize::stripTags((string) $aItem['authorName']));
        $authorEmail = trim(\mindstellar\utility\Sanitize::stripTags((string) $aItem['authorEmail']));
        $body        = trim(\mindstellar\utility\Sanitize::stripTags((string) $aItem['body']));
        $body        = nl2br($body);
        $title       = $aItem['title'];
        $itemId      = $aItem['id'];

        $item = Item::getInstance()->findByPrimaryKey($itemId);
        View::getInstance()->_exportVariableToView('item', $item);
        $itemURL = osc_item_url();
        $itemURL = '<a href="' . $itemURL . '" >' . $itemURL . '</a>';

        $content = self::template('email_new_comment_user');

        if (null === $content) {
            return;
        }

        $words   = array();
        $words[] = array(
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
        );
        $words[] = array(
            $authorName,
            $authorEmail,
            $title,
            $body,
            $item['s_title'],
            $itemId,
            osc_item_url(),
            $itemURL,
            $item['s_contact_name'],
            $item['s_contact_email']
        );

        $title_email = osc_apply_filter(
            'email_new_comment_user_title_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_new_comment_user_title', $content['s_title'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );
        $body_email  = osc_apply_filter(
            'email_new_comment_user_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_new_comment_user_description', $content['s_text'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $item['s_contact_email'],
            'to_name'  => $item['s_contact_name'],
            'subject'  => $title_email,
            'body'     => $body_email,
        );
        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Email a newly created administrator their account credentials.
     *
     * @param array<string,mixed> $data New admin row: s_name, s_username, s_password, s_email
     *
     * @return void
     */
    public static function newAdmin($data)
    {

        $name     = trim(\mindstellar\utility\Sanitize::stripTags((string) $data['s_name']));
        $username = trim(\mindstellar\utility\Sanitize::stripTags((string) $data['s_username']));

        $content = self::template('email_new_admin');

        if (null === $content) {
            return;
        }

        $words   = array();
        $words[] = array(
            '{ADMIN_NAME}',
            '{USERNAME}',
            '{PASSWORD}',
            '{WEB_ADMIN_LINK}'
        );
        $words[] = array(
            $name,
            $username,
            $data['s_password'],
            '<a href="' . osc_admin_base_url() . '">' . osc_page_title() . '</a>',
        );

        $title_email = osc_apply_filter('email_new_admin_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_new_admin_title', $content['s_title'], $data)
        ), $words, $content['locale']), $data);
        $body_email  = osc_apply_filter(
            'email_new_admin_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_new_admin_description', $content['s_text'], $data)
                ),
                $words,
                $content['locale']
            ),
            $data
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $data['s_email'],
            'to_name'  => $data['s_name'],
            'subject'  => $title_email,
            'body'     => $body_email,
        );
        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Warn a listing's contact that the listing is about to expire.
     *
     * @param array<string,mixed> $aItem Listing row; pk_i_id, s_title, dt_expiration and the contact fields are read
     *
     * @return void
     */
    public static function warnExpiration($aItem)
    {

        $itemId = $aItem['pk_i_id'];

        View::getInstance()->_exportVariableToView('item', $aItem);
        $itemURL = osc_item_url();
        $itemURL = '<a href="' . $itemURL . '" >' . $itemURL . '</a>';

        $content = self::template('email_warn_expiration');

        if (null === $content) {
            return;
        }

        $words       = array();
        $words[]     = array(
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
        );
        $words[]     = array(
            $aItem['s_contact_name'],
            $aItem['s_title'],
            $itemId,
            $aItem['dt_expiration'],
            osc_item_url(),
            $itemURL,
            $aItem['s_contact_name'],
            $aItem['s_contact_email'],
            $aItem['s_contact_name'],
            $aItem['s_contact_email']
        );
        $title_email = osc_apply_filter(
            'email_warn_expiration_title_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_title',
                    osc_apply_filter('email_warn_expiration_title', $content['s_title'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );
        $body_email  = osc_apply_filter(
            'email_warn_expiration_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_warn_expiration_description', $content['s_text'], $aItem)
                ),
                $words,
                $content['locale']
            ),
            $aItem
        );

        $emailParams = array(
            'from'     => self::fromAddress(),
            'to'       => $aItem['s_contact_email'],
            'to_name'  => $aItem['s_contact_name'],
            'subject'  => $title_email,
            'body'     => $body_email,
        );
        osc_sendMail($emailParams + array('locale' => $content['locale']));
    }

    /**
     * Remind the owner of a listing waiting for payment to pay before it is deleted.
     *
     * @param array<string,mixed> $item the held listing row; only its id is read
     *
     * @return bool false when the mailer refused the mail
     */
    public static function listingUnpaidReminder($item)
    {
        return self::instance()->mailListingUnpaidReminder($item);
    }

    /**
     * Tell the owner of a listing that waited for moderation that an admin approved it.
     *
     * @param array<string,mixed> $item the listing row with its title and contact fields
     *
     * @return bool false when the mailer refused the mail
     */
    public static function itemApproved(array $item): bool
    {
        return self::instance()->mailItemApproved($item);
    }

    /**
     * Tell a product alert's owner the listing is back in stock, or its price went down.
     *
     * @param array<string,mixed> $alert t_alerts row; fk_i_user_id and s_email are read
     * @param array<string,mixed> $item  the listing row, with its title
     * @param string              $kind  stock or price
     * @param int|null            $price   for a price alert, the new price in micros
     * @param int|null            $variant the variant that changed; its options follow the title
     *
     * @return void
     */
    public static function productAlert($alert, $item, $kind, $price = null, $variant = null)
    {
        self::instance()->mailProductAlert($alert, $item, (string) $kind, $price, $variant === null ? null : (int) $variant);
    }

    /**
     * Tell the buyer a goods order that waits for payment (bank transfer, cash on delivery) was received.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function orderPlaced($order)
    {
        self::instance()->mailOrder('order_placed', $order);
    }

    /**
     * Tell the buyer their order is on its way, with the tracking link when there is a safe one.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function orderShipped($order)
    {
        self::instance()->mailOrder('order_shipped', $order);
    }

    /**
     * Tell the buyer part of their order has shipped: the parcel's lines and its tracking.
     *
     * @param Order               $order
     * @param array<string,mixed> $parcel An entry of Order::shipments()
     *
     * @return void
     */
    public static function orderPartShipped($order, array $parcel)
    {
        self::instance()->mailOrder('order_part_shipped', $order, $parcel);
    }

    /**
     * Tell the buyer their order arrived, with a link to rate each product.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function orderDelivered($order)
    {
        self::instance()->mailOrder('order_delivered', $order);
    }

    /**
     * Tell the buyer their order was cancelled and what happens to a payment.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function orderCancelled($order)
    {
        self::instance()->mailOrder('order_cancelled', $order);
    }

    /**
     * Tell the buyer their order was refunded: how much, and how.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function orderRefunded($order)
    {
        self::instance()->mailOrder('order_refunded', $order);
    }

    /**
     * Tell the buyer part of their order was refunded: how much, and the credit note.
     *
     * @param Order    $order
     * @param Document $document The credit note
     *
     * @return void
     */
    public static function orderPartRefunded($order, Document $document)
    {
        self::instance()->mailOrder('order_part_refunded', $order, array(), $document);
    }

    /**
     * Tell the shop a buyer asked to return items (`return_requested`), or the buyer how the shop
     * answered (`return_accepted`, `return_refused`).
     *
     * @param string        $kind
     * @param Order         $order
     * @param ReturnRequest $return
     *
     * @return void
     */
    public static function orderReturn(string $kind, $order, ReturnRequest $return)
    {
        self::instance()->mailOrder($kind, $order, array(), null, $return);
    }

    /**
     * Send a guest the link that makes an account for their order's e-mail, or adds the order to
     * the account that has it. The text is the same either way.
     *
     * @param Order  $order
     * @param string $url the signed link
     *
     * @return void
     */
    public static function guestAccount($order, $url)
    {
        self::instance()->mailGuestAccount($order, (string) $url);
    }

    /**
     * Tell the shop owner a goods order came in that is paid or will be paid on delivery.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function adminNewOrder($order)
    {
        self::instance()->mailOrder('admin_new_order', $order);
    }

    /**
     * @param array<string,mixed> $alert
     * @param array<string,mixed> $item
     */
    public function mailProductAlert(array $alert, array $item, string $kind, ?int $price = null, ?int $variant = null): void
    {
        $user = !empty($alert['fk_i_user_id']) ? User::getInstance()->findByPrimaryKey((int) $alert['fk_i_user_id']) : false;
        $to   = is_array($user) && !empty($user['s_email']) ? (string) $user['s_email'] : (string) ($alert['s_email'] ?? '');
        $name = is_array($user) && !empty($user['s_name']) ? (string) $user['s_name'] : $to;
        if ($to === '') {
            return;
        }

        View::getInstance()->_exportVariableToView('item', $item);
        $url = osc_item_url();
        if ($kind === 'price') {
            $title = __('Price drop: {ITEM_TITLE}');
            $body  = __('<p>Hi {USER_NAME},</p><p>{ITEM_TITLE} now sells for {ITEM_PRICE}.</p><p>{ITEM_LINK}</p>');
        } else {
            $title = __('Back in stock: {ITEM_TITLE}');
            $body  = __('<p>Hi {USER_NAME},</p><p>{ITEM_TITLE} is back in stock.</p><p>{ITEM_LINK}</p>');
        }
        $body .= __('<p>You asked {WEB_TITLE} to tell you once; this alert is now off.</p>');

        [$words, $htmlWords] = self::words(
            array(
                '{USER_NAME}'  => $name,
                '{ITEM_TITLE}' => (string) ($item['s_title'] ?? '') . self::variantOptions($variant),
                '{ITEM_PRICE}' => $price === null ? '' : osc_format_price($price),
                '{ITEM_URL}'   => $url,
                '{ITEM_LINK}'  => '<a href="' . osc_esc_html($url) . '">' . osc_esc_html($url) . '</a>',
            ),
            array('{USER_NAME}', '{ITEM_TITLE}', '{ITEM_PRICE}')
        );
        $this->deliver(new MailComposing('product_alert', $to, $name, $title, $body, $words, $htmlWords, null, $alert, $item, array($alert, $item, $kind)));
    }

    /**
     * A variant's options as " (Size: M, Colour: Blue)", or '' for none.
     */
    private static function variantOptions(?int $variant): string
    {
        $row     = $variant !== null && $variant > 0 ? (\mindstellar\listing\VariantStore::byIds(array($variant))[$variant] ?? null) : null;
        $options = is_array($row) && is_string($row['s_options'] ?? null) ? json_decode($row['s_options'], true) : null;
        if (!is_array($options) || $options === array()) {
            return '';
        }
        $parts = array();
        foreach ($options as $name => $value) {
            $parts[] = $name . ': ' . $value;
        }

        return ' (' . implode(', ', $parts) . ')';
    }

    /**
     * Tell a user they have a new message. The mail holds no message text, only a link to the thread.
     *
     * @param array<string,mixed>      $conversation the t_conversation row
     * @param array<string,mixed>      $recipient    the t_user row
     * @param array<string,mixed>|null $item         the listing (pk_i_id, s_title), null when it was deleted
     */
    public function mailNewMessage(array $conversation, array $recipient, ?array $item): void
    {
        $to = (string) ($recipient['s_email'] ?? '');
        if ($to === '') {
            return;
        }
        $name  = (string) ($recipient['s_name'] ?? '') !== '' ? (string) $recipient['s_name'] : $to;
        $url   = osc_messaging_thread_url((int) $conversation['pk_i_id']);
        $title = __('New message about {ITEM_TITLE} on {WEB_TITLE}');
        $body  = __('<p>Hi {USER_NAME},</p><p>You have a new message about {ITEM_TITLE}.</p><p>{MESSAGE_LINK}</p>');

        [$words, $htmlWords] = self::words(
            array(
                '{USER_NAME}'    => $name,
                '{ITEM_TITLE}'   => (string) ($item['s_title'] ?? '') !== '' ? (string) $item['s_title'] : __('a removed listing'),
                '{MESSAGE_URL}'  => $url,
                '{MESSAGE_LINK}' => '<a href="' . osc_esc_html($url) . '">' . osc_esc_html($url) . '</a>',
            ),
            array('{USER_NAME}', '{ITEM_TITLE}')
        );
        $this->deliver(new MailComposing('new_message', $to, $name, $title, $body, $words, $htmlWords, null, null, $item, array($conversation, $recipient)));
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return bool false when the mailer refused the mail; true when it was sent or not due
     */
    public function mailListingUnpaidReminder(array $item): bool
    {
        $itemId = (int) ($item['pk_i_id'] ?? 0);
        // Read fresh: a listing paid or deleted since the caller read it gets no reminder.
        $item = $itemId > 0 ? Item::getInstance()->findByPrimaryKey($itemId) : null;
        // Without credits (billing off, or a shop) there is no pay step to link to.
        if (!is_array($item) || !ListingStatus::isHeld($item) || !osc_billing_credits_enabled()) {
            return true;
        }
        $ownerId = (int) ($item['fk_i_user_id'] ?? 0);
        $user    = $ownerId > 0 ? User::getInstance()->findByPrimaryKey($ownerId) : false;
        if (!is_array($user) || empty($user['s_email'])) {
            return true;
        }
        $to   = (string) $user['s_email'];
        $name = (string) ($user['s_name'] ?? '');

        $content = self::template('email_listing_unpaid_reminder');
        if (null === $content) {
            return true;
        }
        $title = $content['s_title'];
        $body  = $content['s_text'];

        $payUrl = osc_billing_publish_url($itemId);
        $quote  = ListingCheckout::quote($itemId, $ownerId);

        [$words, $htmlWords] = self::words(
            array(
                '{USER_NAME}'  => $name !== '' ? $name : $to,
                '{ITEM_TITLE}' => (string) ($item['s_title'] ?? ''),
                '{ITEM_ID}'    => (string) $itemId,
                '{CREDITS}'    => (string) $quote['credits'],
                '{DEADLINE}'   => osc_esc_html((string) osc_format_date((string) ($item['dt_expiration'] ?? ''))),
                '{PAY_URL}'    => osc_esc_html($payUrl),
                '{PAY_LINK}'   => '<a href="' . osc_esc_html($payUrl) . '">' . osc_esc_html($payUrl) . '</a>',
            ),
            array('{USER_NAME}', '{ITEM_TITLE}')
        );
        return $this->deliver(new MailComposing('listing_unpaid_reminder', $to, $name, $title, $body, $words, $htmlWords, null, null, $item, array($item), $content['locale']));
    }

    public function mailOrder(string $kind, Order $order, array $parcel = array(), ?Document $document = null, ?ReturnRequest $return = null): void
    {
        $extra   = array();
        $visitor = array();
        if ($kind === 'order_part_shipped') {
            $extra = self::parcelWords($order, $parcel);
        }
        if ($kind === 'order_delivered') {
            $rate = '';
            $seen = array();
            foreach (OrderLineStore::ofOrder($order->getId()) as $line) {
                $itemId = (int) ($line['item_id'] ?? 0);
                if ($line['kind'] !== OrderLineStore::KIND_ITEM || $itemId < 1 || isset($seen[$itemId])) {
                    continue;
                }
                $seen[$itemId] = true;
                $rate .= '<li>' . osc_esc_html((string) $line['title']) . ' - <a href="' . osc_esc_html(osc_item_url_ns($itemId)) . '">'
                    . osc_esc_html(__('Rate it')) . '</a></li>';
            }
            $extra = array('{ORDER_PRODUCTS}' => $rate === '' ? '' : '<ul>' . $rate . '</ul>');
        } elseif ($kind === 'order_refunded') {
            $notes = array_values(array_filter(DocumentStore::forOrder($order->getId()), static fn (Document $d): bool => $d->isCreditNote()));
            $last  = $notes === array() ? null : $notes[count($notes) - 1];
            $total = $last !== null ? DocumentStore::refundedTotal($order->getId()) : $order->getAmount();
            $extra = array('{REFUND_AMOUNT}' => osc_esc_html(CurrencyService::make()->money($total, $order->getCurrency())));
            $extra += $last !== null ? self::noteWords($last) : array('{CREDIT_NOTE_LINK}' => '', '{CREDIT_NOTE_NUMBER}' => '');
        } elseif ($kind === 'order_part_refunded' && $document !== null) {
            $extra = array('{REFUND_AMOUNT}' => osc_esc_html(CurrencyService::make()->money($document->total, $document->currency))) + self::noteWords($document);
        } elseif ($return !== null) {
            $extra   = self::returnWords($order, $return);
            $visitor = array('{RETURN_NOTE}', '{RETURN_INSTRUCTIONS}', '{RETURN_ANSWER}');
        }
        $howToPay = $kind === 'order_placed' ? PaymentGatewayRegistry::getInstance()->instructions($order) : null;
        if ($howToPay !== null) {
            $extra['{PAYMENT_INSTRUCTIONS}'] = '<p><strong>' . osc_esc_html(__('How to pay')) . '</strong><br>' . nl2br(osc_esc_html($howToPay)) . '</p>';
        }
        $mail = self::orderMail($order, $kind === 'admin_new_order' || $kind === 'return_requested', $extra, $visitor);
        if ($mail === null) {
            return;
        }
        [$title, $body] = self::orderTemplates($kind, $order);
        if ($howToPay !== null) {
            // The bank details go above the order lines, or last when a translation has none.
            $body = str_contains($body, '{ORDER_LINES}')
                ? str_replace('{ORDER_LINES}', '{PAYMENT_INSTRUCTIONS}{ORDER_LINES}', $body)
                : $body . '{PAYMENT_INSTRUCTIONS}';
        }
        $this->deliver(new MailComposing($kind, $mail['to'], $mail['toName'], $title, $body, $mail['words'], $mail['htmlWords'], $order, null, null, array($order)));
    }

    public function mailGuestAccount(Order $order, string $url): void
    {
        $to = $order->buyerEmail();
        if ($to === '') {
            return;
        }
        $name = $order->buyerName();
        [$words, $htmlWords] = self::words(
            array(
                '{USER_NAME}'    => $name !== '' ? $name : $to,
                '{ORDER_NUMBER}' => Receipts::number($order),
                '{ACCOUNT_URL}'  => osc_esc_html($url),
                '{ACCOUNT_LINK}' => '<a href="' . osc_esc_html($url) . '">' . osc_esc_html(__('Finish your account')) . '</a>',
            ),
            array('{USER_NAME}')
        );
        [$title, $body] = self::orderTemplates('guest_account', $order);
        $this->deliver(new MailComposing('guest_account', $to, $name, $title, $body, $words, $htmlWords, $order, null, null, array($order)));
    }

    /**
     * The placeholders of a return mail. The typed texts stay plain: the caller escapes them.
     *
     * @return array<string,string>
     */
    private static function returnWords(Order $order, ReturnRequest $return): array
    {
        $titles = array();
        foreach (OrderLineStore::ofOrder($order->getId()) as $line) {
            $titles[(int) $line['id']] = (string) $line['title'];
        }
        $list = '';
        foreach ($return->lines as $lineId => $qty) {
            $list .= '<li>' . osc_esc_html($titles[$lineId] ?? '') . ' &times; ' . $qty . '</li>';
        }

        return array(
            '{RETURN_LINES}'        => $list === '' ? '' : '<ul>' . $list . '</ul>',
            '{RETURN_REASON}'       => osc_esc_html($return->reasonLabel()),
            '{RETURN_NOTE}'         => $return->note,
            '{RETURN_INSTRUCTIONS}' => Returns::instructions(),
            '{RETURN_ANSWER}'       => $return->answer,
        );
    }

    /**
     * The number and link of a credit note, as escaped HTML for the refund mails.
     *
     * @return array<string,string>
     */
    private static function noteWords(Document $note): array
    {
        $url = DocumentPage::url($note);

        return array(
            '{CREDIT_NOTE_NUMBER}' => osc_esc_html($note->number),
            '{CREDIT_NOTE_LINK}'   => '<a href="' . osc_esc_html($url) . '">' . osc_esc_html(sprintf(__('View credit note %s'), $note->number)) . '</a>',
        );
    }

    /**
     * The lines and tracking of one parcel, as escaped HTML for the part-shipped mail.
     *
     * @param array<string,mixed> $parcel
     *
     * @return array<string,string>
     */
    private static function parcelWords(Order $order, array $parcel): array
    {
        $titles = array();
        foreach (OrderLineStore::ofOrder($order->getId()) as $line) {
            $titles[(int) $line['id']] = (string) $line['title'];
        }
        $list = '';
        foreach (is_array($parcel['lines'] ?? null) ? $parcel['lines'] : array() as $line) {
            if (is_array($line) && isset($titles[(int) ($line['line'] ?? 0)])) {
                $list .= '<li>' . osc_esc_html($titles[(int) $line['line']]) . ' &times; ' . (int) ($line['qty'] ?? 0) . '</li>';
            }
        }
        $carrier  = Receipts::plain($parcel['carrier'] ?? '', 100);
        $number   = Receipts::plain($parcel['tracking'] ?? '', 100);
        $url      = Receipts::httpsUrl((string) ($parcel['url'] ?? ''));
        $tracking = '';
        if ($carrier !== '' || $number !== '' || $url !== '') {
            $tracking = '<p>'
                . ($carrier !== '' ? osc_esc_html(sprintf(__('Carrier: %s'), $carrier)) . '<br>' : '')
                . ($number !== '' ? osc_esc_html(sprintf(__('Tracking number: %s'), $number)) . '<br>' : '')
                . ($url !== '' ? '<a href="' . osc_esc_html($url) . '">' . osc_esc_html(__('Track your parcel')) . '</a>' : '')
                . '</p>';
        }

        return array('{SHIPMENT_LINES}' => $list === '' ? '' : '<ul>' . $list . '</ul>', '{ORDER_TRACKING}' => $tracking);
    }

    /**
     * The subject and body templates of an order mail.
     *
     * @return array{0:string,1:string}
     */
    private static function orderTemplates(string $kind, ?Order $order = null): array
    {
        switch ($kind) {
            case 'order_placed':
                return array(
                    __('We received your order {ORDER_NUMBER}'),
                    __('<p>Hi {USER_NAME},</p><p>Thank you for your order from {WEB_TITLE}. We have it and will get it ready once your payment ({PAYMENT_METHOD}) is in.</p>{ORDER_LINES}{ORDER_ADDRESS}<p>{ORDER_LINK}</p>'),
                );
            case 'guest_account':
                return array(
                    __('Finish your account at {WEB_TITLE}'),
                    __('<p>Hi {USER_NAME},</p><p>You asked to keep order {ORDER_NUMBER} in an account. Open this link within 24 hours to finish: {ACCOUNT_LINK}</p><p>If you already have an account with this e-mail, the link adds your orders to it. If you did not ask for this, ignore this e-mail.</p>'),
                );
            case 'order_shipped':
                return array(
                    __('Your order {ORDER_NUMBER} has shipped'),
                    __('<p>Hi {USER_NAME},</p><p>Your order {ORDER_NUMBER} from {WEB_TITLE} is on its way.</p>{ORDER_TRACKING}{ORDER_ADDRESS}<p>{ORDER_LINK}</p>'),
                );
            case 'order_part_shipped':
                return array(
                    __('Part of your order {ORDER_NUMBER} has shipped'),
                    __('<p>Hi {USER_NAME},</p><p>Part of your order {ORDER_NUMBER} from {WEB_TITLE} is on its way. The rest follows in another parcel.</p>{SHIPMENT_LINES}{ORDER_TRACKING}<p>{ORDER_LINK}</p>'),
                );
            case 'order_delivered':
                return array(
                    __('Your order {ORDER_NUMBER} was delivered'),
                    __('<p>Hi {USER_NAME},</p><p>Your order {ORDER_NUMBER} from {WEB_TITLE} was delivered. We hope you enjoy it.</p>{ORDER_PRODUCTS}<p>{ORDER_LINK}</p>'),
                );
            case 'order_cancelled':
                if ($order !== null && $order->isListing()) {
                    return array(
                        __('Your order {ORDER_NUMBER} was cancelled'),
                        __('<p>Hi {USER_NAME},</p><p>Your order {ORDER_NUMBER} from {WEB_TITLE} was cancelled. Your listing stays on hold until the fee is paid.</p>{ORDER_LINES}<p>{ORDER_LINK}</p>'),
                    );
                }

                return array(
                    __('Your order {ORDER_NUMBER} was cancelled'),
                    __('<p>Hi {USER_NAME},</p><p>Your order {ORDER_NUMBER} from {WEB_TITLE} was cancelled. If you paid for it, you are not charged: any amount taken is returned to you.</p>{ORDER_LINES}<p>{ORDER_LINK}</p>'),
                );
            case 'order_refunded':
                if ($order !== null && $order->isFree()) {
                    return self::orderTemplates('order_cancelled', $order);
                }
                // Paid outside the site: there is no payment method to send the money back to.
                if ($order !== null && in_array($order->getGateway(), Billing::HOLDS_STOCK, true)) {
                    return array(
                        __('Your order {ORDER_NUMBER} was refunded'),
                        __('<p>Hi {USER_NAME},</p><p>We refunded {REFUND_AMOUNT} for order {ORDER_NUMBER}.</p>{ORDER_LINES}<p>{CREDIT_NOTE_LINK}</p><p>{ORDER_LINK}</p>'),
                    );
                }

                return array(
                    __('Your order {ORDER_NUMBER} was refunded'),
                    // The credit note link goes in outside the string, so its finished translations stay.
                    str_replace('<p>{ORDER_LINK}</p>', '<p>{CREDIT_NOTE_LINK}</p><p>{ORDER_LINK}</p>', __('<p>Hi {USER_NAME},</p><p>We refunded {REFUND_AMOUNT} for order {ORDER_NUMBER} to your original payment method ({PAYMENT_METHOD}). It can take 3-5 working days to show up.</p>{ORDER_LINES}<p>{ORDER_LINK}</p>')),
                );
            case 'order_part_refunded':
                if ($order !== null && in_array($order->getGateway(), Billing::HOLDS_STOCK, true)) {
                    return array(
                        __('Part of your order {ORDER_NUMBER} was refunded'),
                        __('<p>Hi {USER_NAME},</p><p>We refunded {REFUND_AMOUNT} for order {ORDER_NUMBER}.</p><p>{CREDIT_NOTE_LINK}</p><p>{ORDER_LINK}</p>'),
                    );
                }

                return array(
                    __('Part of your order {ORDER_NUMBER} was refunded'),
                    __('<p>Hi {USER_NAME},</p><p>We refunded {REFUND_AMOUNT} for order {ORDER_NUMBER} to your original payment method ({PAYMENT_METHOD}). It can take 3-5 working days to show up.</p><p>{CREDIT_NOTE_LINK}</p><p>{ORDER_LINK}</p>'),
                );
            case 'return_requested':
                return array(
                    __('Return asked on order {ORDER_NUMBER}'),
                    __('<p>{USER_NAME} ({USER_EMAIL}) asked to return items from order {ORDER_NUMBER}.</p>{RETURN_LINES}<p>Reason: {RETURN_REASON}</p><p>{RETURN_NOTE}</p><p>{ORDER_LINK}</p>'),
                );
            case 'return_accepted':
                return array(
                    __('Your return for order {ORDER_NUMBER} was accepted'),
                    __('<p>Hi {USER_NAME},</p><p>We accepted your return for order {ORDER_NUMBER} from {WEB_TITLE}.</p>{RETURN_LINES}<p>{RETURN_INSTRUCTIONS}</p><p>We refund you when the items arrive.</p><p>{ORDER_LINK}</p>'),
                );
            case 'return_refused':
                return array(
                    __('Your return for order {ORDER_NUMBER} was refused'),
                    __('<p>Hi {USER_NAME},</p><p>We could not accept your return for order {ORDER_NUMBER} from {WEB_TITLE}.</p><p>{RETURN_ANSWER}</p><p>{ORDER_LINK}</p>'),
                );
            default:
                return array(
                    __('New order {ORDER_NUMBER} on {WEB_TITLE}'),
                    __('<p>Order {ORDER_NUMBER} came in from {USER_NAME} ({USER_EMAIL}). Payment: {PAYMENT_METHOD}.</p>{ORDER_LINES}{ORDER_ADDRESS}<p>{ORDER_LINK}</p>'),
                );
        }
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return bool false when the mailer refused the mail; true when it was sent or had no recipient
     */
    public function mailItemApproved(array $item): bool
    {
        $to = (string) ($item['s_contact_email'] ?? '');
        if ($to === '') {
            return true;
        }
        $name    = (string) ($item['s_contact_name'] ?? '');
        $content = self::template('email_item_approved');
        if (null === $content) {
            return true;
        }
        $url = osc_item_url_from_item($item);

        [$words, $htmlWords] = self::words(
            array(
                '{USER_NAME}'  => $name !== '' ? $name : $to,
                '{ITEM_TITLE}' => (string) ($item['s_title'] ?? ''),
                '{ITEM_ID}'    => (string) (int) ($item['pk_i_id'] ?? 0),
                '{ITEM_URL}'   => osc_esc_html($url),
                '{ITEM_LINK}'  => '<a href="' . osc_esc_html($url) . '">' . osc_esc_html($url) . '</a>',
            ),
            array('{USER_NAME}', '{ITEM_TITLE}')
        );
        return $this->deliver(new MailComposing('item_approved', $to, $name, $content['s_title'], $content['s_text'], $words, $htmlWords, null, null, $item, array($item), $content['locale']));
    }

    /**
     * Tell a user an admin approved their role request.
     *
     * @param array<string,mixed> $user User row; s_name and s_email are read
     * @param string              $label The role's name
     * @param string              $url   Where a holder starts; '' for My account
     * @param string              $link  Text of that link; used with $url
     * @param string|null         $locale The language of the mail; the current one when null
     *
     * @return bool false when the mailer refused it
     */
    public static function roleApproved(array $user, string $label, string $url, string $link, ?string $locale = null): bool
    {
        $content = self::template('email_role_approved', $locale);

        return self::instance()->mailRole('role_approved', $content, $user, array(
            '{ROLE}'      => $label,
            '{ROLE_LINK}' => self::roleLink($url, $link, self::coreIn($content['locale'] ?? '')),
        ));
    }

    /**
     * Tell a user an admin refused their role request.
     *
     * @param array<string,mixed> $user   User row; s_name and s_email are read
     * @param string              $label  The role's name
     * @param string              $reason The admin's reason; '' when none was given
     * @param string              $again  The date they may ask again, already formatted
     * @param string|null         $locale The language of the mail; the current one when null
     *
     * @return bool false when the mailer refused it
     */
    public static function roleRefused(array $user, string $label, string $reason, string $again, ?string $locale = null): bool
    {
        $content = self::template('email_role_refused', $locale);
        $domain  = self::coreIn($content['locale'] ?? '');
        $answer  = '';
        if ($reason !== '') {
            $answer = '<p>' . osc_esc_html(__('The site\'s answer:', $domain)) . '</p>'
                . '<p style="margin:0 0 14px;padding:12px 14px;background:#f4f5f7;border-left:3px solid #c22826;border-radius:4px;">'
                . nl2br(osc_esc_html($reason)) . '</p>';
        }

        return self::instance()->mailRole('role_refused', $content, $user, array(
            '{ROLE}'           => $label,
            '{ROLE_ANSWER}'    => $answer,
            '{ASK_AGAIN_DATE}' => osc_esc_html($again),
            '{ACCOUNT_LINK}'   => self::roleLink('', '', $domain),
        ));
    }

    private static function roleLink(string $url, string $label, string $domain): string
    {
        if ($url === '') {
            $url   = osc_user_dashboard_url();
            $label = __('My account', $domain);
        }

        return '<a href="' . osc_esc_html($url) . '">' . osc_esc_html($label) . '</a>';
    }

    /**
     * The gettext domain with core's strings in the mail's language, for words a mail adds to its template.
     */
    private static function coreIn(string $locale): string
    {
        static $loaded = array();
        if (preg_match('/^[a-z]{2,3}_[A-Z]{2}$/', $locale) !== 1) {
            return 'core';
        }
        $domain = 'mail_' . $locale;
        $loaded[$domain] ??= \Translation::getInstance()->_load(osc_translations_path() . $locale . '/core.mo', $domain);

        return $domain;
    }

    /**
     * @param array{s_title:string,s_text:string,locale:string}|null $content
     * @param array<string,mixed>                                    $user
     * @param array<string,string>                                   $extra   Placeholders; {ROLE} is plain text, the rest is HTML already escaped
     */
    private function mailRole(string $kind, ?array $content, array $user, array $extra): bool
    {
        $to = (string) ($user['s_email'] ?? '');
        if ($to === '' || null === $content) {
            return true;
        }
        $name = (string) ($user['s_name'] ?? '');
        [$words, $htmlWords] = self::words(
            array('{USER_NAME}' => $name !== '' ? $name : $to) + $extra,
            array('{USER_NAME}', '{ROLE}')
        );

        return $this->deliver(new MailComposing($kind, $to, $name, $content['s_title'], $content['s_text'], $words, $htmlWords, null, null, null, array($user), $content['locale']));
    }

    /**
     * Tell the admins one thing waits for them. The note's text comes from a visitor and is escaped here.
     *
     * @param string                        $label What waits, such as "Reported listing"
     * @param array{text:string,path:string} $note  Short plain text and the admin URL part, such as `?page=items`
     * @param string                        $page  Admin page it is on; a moderator gets the mail only if they can open it
     *
     * @return bool false when a mail failed
     */
    public static function adminReview(string $label, array $note, string $page): bool
    {
        return self::instance()->mailAdminReview($label, $note, $page);
    }

    /**
     * @param array{text:string,path:string} $note
     */
    private function mailAdminReview(string $label, array $note, string $page): bool
    {
        $link = $note['path'] === '' ? '' : osc_admin_base_url(true) . $note['path'];
        [$words, $htmlWords] = self::words(
            array(
                '{REVIEW_KIND}' => $label,
                '{REVIEW_TEXT}' => (string) $note['text'],
                '{REVIEW_URL}'  => osc_esc_html($link),
                '{REVIEW_LINK}' => '<a href="' . osc_esc_html($link) . '">' . osc_esc_html($link) . '</a>',
            ),
            array('{REVIEW_KIND}', '{REVIEW_TEXT}')
        );

        return $this->toAdmins('admin_review_item', 'email_admin_review_item', $words, $htmlWords, ReviewRecipients::forPage($page));
    }

    /**
     * Send the summary of review items.
     *
     * @param string                                 $list       HTML list of items new since the last summary, already escaped
     * @param string                                 $counts     HTML list of what waits now, already escaped
     * @param int                                    $n          Items in $list
     * @param list<array{email:string,name:string}>  $recipients from ReviewRecipients
     *
     * @return bool false when a mail failed
     */
    public static function adminReviewSummary(string $list, string $counts, int $n, array $recipients): bool
    {
        [$words, $htmlWords] = self::words(
            array('{REVIEW_LIST}' => $list, '{REVIEW_COUNTS}' => $counts, '{REVIEW_COUNT}' => (string) $n),
            array()
        );

        return self::instance()->toAdmins('admin_review_summary', 'email_admin_review_summary', $words, $htmlWords, $recipients);
    }

    /**
     * One admin mail from $template to each recipient.
     *
     * @param list<array{email:string,name:string}> $recipients
     *
     * @return bool false when a mail failed or the template is missing
     */
    private function toAdmins(string $kind, string $template, array $words, array $htmlWords, array $recipients): bool
    {
        $content = self::template($template);
        if (null === $content) {
            return false;
        }
        $ok = true;
        foreach ($recipients as $admin) {
            $ok = $this->deliver(new MailComposing($kind, $admin['email'], $admin['name'], $content['s_title'], $content['s_text'], $words, $htmlWords, null, null, null, array(), $content['locale'])) && $ok;
        }

        return $ok;
    }

    /**
     * Let listeners shape the mail, send it unless one suppressed it, and announce the result. A
     * failed order mail is flagged for the caller.
     *
     * @return bool false when the mailer refused it
     */
    private function deliver(MailComposing $composing): bool
    {
        $composing = $this->events->dispatch($composing);
        if ($composing->isSuppressed()) {
            return true;
        }
        $mail = $composing->render();
        $sent = (bool) osc_sendMail(array(
            'from'    => self::fromAddress(),
            'to'      => $composing->recipient(),
            'to_name' => $composing->recipientName(),
            'subject' => $mail['subject'],
            'body'    => $mail['body'],
            'locale'  => $composing->locale(),
        ));
        if (!$sent && $composing->order() !== null) {
            self::$orderMailFailed = true;
        }
        $this->events->dispatch(new MailSent($composing->kind(), $composing->order(), $composing->recipient(), $mail['subject'], $mail['body'], $sent));

        return $sent;
    }

    /**
     * The recipient and the placeholder words of an order mail. Every value that came from a
     * visitor or a seller is escaped.
     *
     * @param Order $order
     * @param bool  $toAdmin Send to the shop's contact address instead of the buyer
     * @param array<string,string> $extra More placeholders, already escaped HTML
     * @param list<string> $visitor Keys of $extra that hold plain text a visitor typed, escaped here
     *
     * @return array<string,mixed>|null null when there is nobody to send to
     */
    private static function orderMail(Order $order, bool $toAdmin, array $extra = array(), array $visitor = array()): ?array
    {
        $email = $order->buyerEmail();
        $uname = $order->buyerName();
        $to    = $toAdmin ? self::adminAddress() : $email;
        if ($to === '') {
            return null;
        }

        $details  = Receipts::details($order);
        $url      = $toAdmin
            ? osc_admin_billing_order_url($order->getId())
            : OrderLink::mailPage($order);
        $tracking = '';
        if ($details['carrier'] !== '' || $details['tracking'] !== '' || $details['tracking_url'] !== '') {
            $tracking = '<p>'
                . ($details['carrier'] !== '' ? osc_esc_html(sprintf(__('Carrier: %s'), $details['carrier'])) . '<br>' : '')
                . ($details['tracking'] !== '' ? osc_esc_html(sprintf(__('Tracking number: %s'), $details['tracking'])) . '<br>' : '')
                . ($details['tracking_url'] !== ''
                    ? '<a href="' . osc_esc_html($details['tracking_url']) . '">' . osc_esc_html(__('Track your parcel')) . '</a>'
                    : '')
                . '</p>';
        }

        [$words, $htmlWords] = self::words(
            $extra + array(
                '{ORDER_NUMBER}'   => Receipts::number($order),
                '{USER_NAME}'      => $uname !== '' ? $uname : $email,
                '{USER_EMAIL}'     => $email,
                '{PAYMENT_METHOD}' => osc_billing_gateway_name($order->getGateway()),
                '{ORDER_TOTAL}'    => $details['total'],
                '{ORDER_LINES}'    => Receipts::linesHtml($details),
                '{ORDER_ADDRESS}'  => Receipts::addressHtml($details),
                '{ORDER_TRACKING}' => $tracking,
                '{ORDER_URL}'      => $url,
                '{ORDER_LINK}'     => '<a href="' . osc_esc_html($url) . '">' . osc_esc_html($url) . '</a>',
            ),
            array_merge(array('{USER_NAME}', '{USER_EMAIL}', '{PAYMENT_METHOD}'), $visitor)
        );

        return array('to' => $to, 'toName' => $toAdmin ? '' : $uname, 'words' => $words, 'htmlWords' => $htmlWords);
    }

    /**
     * Report the outcome of an automatic core upgrade to every administrator.
     *
     * @param array<string,mixed> $result Upgrade outcome: error code, message and version
     *
     * @return void
     * @deprecated since 7.1.0, removed in 8.0
     */
    public static function autoUpgrade($result)
    {

        $body = __('<p>Dear {WEB_TITLE} admin,</p>');
        if ($result['error'] == 0 || $result['error'] == 6) {
            $title = __('{WEB_TITLE} - Your site has upgraded to Shopclass {VERSION}');
            $body  .= __('<p>Your site at {WEB_LINK} has been updated automatically to Shopclass {VERSION}</p>');
            if ($result['error'] == 6) {
                $body .= __('<p>There were some minor errors removing temporary files. '
                    .'Please manually remove the "oc-content/downloads/oc-temp" folder</p>');
            }
        } else {
            $title = __('{WEB_TITLE} - We failed trying to upgrade your site to Shopclass {VERSION}');
            $body  .= '<p>We failed trying to upgrade your site to Shopclass {VERSION}. Heres is the error message: {MESSAGE}</p>';
        }
        $body .= '<p>If you experience any issues or need support, we will be happy to help you at the Shopclass support forums</p>';
        $body .= '<p><a href="' . ProjectLinks::FORUM . '">' . ProjectLinks::FORUM . '</a></p>';
        $body .= '<p>The Shopclass team</p>';

        $words   = array();
        $words[] = array(
            '{MESSAGE}',
            '{VERSION}'
        );
        $words[] = array(
            $result['message'],
            $result['version']
        );

        $title = osc_apply_filter('email_after_auto_upgrade_title_after', osc_mailBeauty(osc_apply_filter(
            'email_title',
            osc_apply_filter('email_after_auto_upgrade_title', $title, $result)
        ), $words), $result);
        $body  = osc_apply_filter(
            'email_after_auto_upgrade_description_after',
            osc_mailBeauty(
                osc_apply_filter(
                    'email_description',
                    osc_apply_filter('email_after_auto_upgrade_description', $body, $result)
                ),
                $words
            ),
            $result
        );

        foreach (ReviewRecipients::administrators() as $admin) {
            osc_sendMail(array(
                'from'     => self::fromAddress(),
                'to'       => $admin['email'],
                'to_name'  => osc_page_title(),
                'subject'  => $title,
                'body'     => $body,
            ));
        }
    }

    /**
     * Where mail for the site owner goes: the contact address, or the first administrator's when
     * that is empty, so an owner notice is never dropped for want of an address.
     *
     * @return string
     */
    public static function adminAddress(): string
    {
        $to = (string) osc_contact_email();
        if ($to !== '') {
            return $to;
        }
        foreach ((array) Admin::getInstance()->listAll() as $admin) {
            if (is_array($admin) && !empty($admin['s_email'])) {
                return (string) $admin['s_email'];
            }
        }

        return '';
    }

    /**
     * The address outgoing mail is sent from, falling back to the site contact address.
     *
     * @return string
     */
    public static function fromAddress()
    {
        $tmp = osc_mailserver_mail_from();

        return !empty($tmp) ? $tmp : osc_contact_email();
    }
}
