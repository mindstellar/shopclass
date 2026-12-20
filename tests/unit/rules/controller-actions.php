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
 * Controllers that answer each action from its own method: every action they have always
 * answered still goes to the same method, and any other action goes to the default one. Themes,
 * plugins and admin screens link to these action names.
 *
 * DB-free.  Usage: php tests/unit/rules/controller-actions.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

/** A controller made without its constructor, which signs in or redirects first; a view stops the request. */
trait ControllerProbe
{
    use StopsAtRedirect;

    public function __construct(mixed $action = 'no_such_action')
    {
        $this->action = $action;
    }

    public function doView($file = '', ...$rest)
    {
        throw new TestRedirect('view:' . $file);
    }
}

/**
 * The method doModel() handed the request to: the call under doModel() where the request stopped.
 * A notice stops it too. '' when it did not stop.
 */
function dispatched(object $page): string
{
    set_error_handler(static function (int $level, string $message): bool {
        throw new ErrorException($message, 0, $level);
    });
    ob_start();
    try {
        $page->doModel();

        return '';
    } catch (Throwable $e) {
        $trace = $e->getTrace();
        $at    = array_search('doModel', array_column($trace, 'function'), true);

        return $at === false || $at === 0 ? '' : (string) $trace[$at - 1]['function'];
    } finally {
        ob_end_clean();
        restore_error_handler();
    }
}

/**
 * What one request to a controller came to: where it was sent (or the error that stopped it), what
 * it printed and its status.
 *
 * @return array{redirect:string, html:string, status:int}
 */
function answer(object $page, string $printedBefore = ''): array
{
    http_response_code(200);
    $request = test_request(static function () use ($page, $printedBefore): void {
        echo $printedBefore;
        try {
            $page->doModel();
        } catch (Error $e) {
            throw new TestRedirect('error: ' . $e->getMessage());
        }
    }, 'pubMessages');

    return array('redirect' => $request['redirect'], 'html' => $request['html'], 'status' => (int) http_response_code());
}

// A status or a 404 can only be sent before the first line of output, so these run first.
$account = static fn (mixed $action): object => new class ($action) extends CWebUser {
    use ControllerProbe;
};
$beacon = static fn (): object => new class ('view_beacon') extends CWebItem {
    use ControllerProbe;
};
$early                  = array();
$early['unknown']       = answer($account('no_such_page'));
$early['plugin']        = answer($account('plugin_page'), 'the plugin page');
$early['empty']         = answer($account(''));
$_SERVER['REQUEST_METHOD'] = 'GET';
$early['beacon get']    = answer($beacon());
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = $_REQUEST = array('id' => '0');
Params::init();
$early['beacon no id']  = answer($beacon());

/** Controller => [its file, its action map, the method for any other action, or null for none]. Change it on purpose only. */
$controllers = array(
    'CWebItem' => array('CWebItem.php', array(
        'activate'         => 'activateItem',
        'add_comment'      => 'addComment',
        'contact'          => 'contactForm',
        'contact_post'     => 'contactPost',
        'deleteResources'  => 'deleteResources',
        'delete_comment'   => 'deleteComment',
        'item_add'         => 'itemAdd',
        'item_add_post'    => 'itemAddPost',
        'item_delete'      => 'deleteItem',
        'item_edit'        => 'itemEdit',
        'item_edit_post'   => 'itemEditPost',
        'mark'             => 'markItem',
        'send_friend'      => 'sendFriend',
        'send_friend_post' => 'sendFriendPost',
    ), 'showItem'),
    'CAdminItems' => array('admin/CAdminItems.php', array(
        'bulk_actions'   => 'bulkActions',
        'clear_reports'  => 'clearReports',
        'clear_stat'     => 'clearStat',
        'delete'         => 'deleteListings',
        'deleteResource' => 'deleteResource',
        'item_edit'      => 'itemEdit',
        'item_edit_post' => 'itemEditPost',
        'items_reported' => 'reported',
        'post'           => 'newItem',
        'post_item'      => 'newItemPost',
        'publish_free'   => 'publishFree',
        'remove_sample'  => 'removeSample',
        'settings'       => 'settings',
        'settings_post'  => 'settingsPost',
        'status'         => 'setStatus',
        'status_premium' => 'setFlag',
        'status_spam'    => 'setFlag',
    ), 'listings'),
    'CAdminUsers' => array('admin/CAdminUsers.php', array(
        'activate'             => 'activateUser',
        'alerts'               => 'alerts',
        'ban'                  => 'banRules',
        'create'               => 'createForm',
        'create_ban_rule'      => 'createBanRule',
        'create_ban_rule_post' => 'createBanRulePost',
        'create_post'          => 'createPost',
        'deactivate'           => 'deactivateUser',
        'delete'               => 'deleteUsers',
        'delete_alerts'        => 'deleteAlerts',
        'delete_ban_rule'      => 'deleteBanRules',
        'disable'              => 'disableUser',
        'edit'                 => 'editForm',
        'edit_ban_rule'        => 'editBanRule',
        'edit_ban_rule_post'   => 'editBanRulePost',
        'edit_post'            => 'editPost',
        'enable'               => 'enableUser',
        'resend_activation'    => 'resendActivation',
        'role_approve'         => 'roleApprove',
        'role_approve_bulk'    => 'roleApproveBulk',
        'role_refuse'          => 'roleRefuse',
        'settings'             => 'settings',
        'settings_post'        => 'settingsPost',
        'sign_out_all'         => 'signOutAll',
        'status_alerts'        => 'statusAlerts',
        'user_login'           => 'signInAsUser',
    ), 'users'),
    'CAdminLanguages' => array('admin/CAdminLanguages.php', array(
        'add'                 => 'addForm',
        'add_post'            => 'addPost',
        'delete'              => 'deleteSelected',
        'disable_bo_selected' => 'disableAdminSelected',
        'disable_selected'    => 'disableSelected',
        'edit'                => 'editForm',
        'edit_post'           => 'editPost',
        'enable_bo_selected'  => 'enableAdminSelected',
        'enable_selected'     => 'enableSelected',
        'import_locations'    => 'importLocations',
        'make_admin_default'  => 'makeAdminDefault',
        'make_default'        => 'makeDefault',
        'published'           => 'publishedList',
    ), 'languages'),
    'CAdminPlugins' => array('admin/CAdminPlugins.php', array(
        'add'            => 'addForm',
        'add_post'       => 'addPost',
        'admin'          => 'pluginAdmin',
        'admin_post'     => 'pluginAdminPost',
        'bulk_disable'   => 'bulkDisable',
        'bulk_enable'    => 'bulkEnable',
        'bulk_uninstall' => 'bulkUninstall',
        'configure'      => 'configure',
        'configure_post' => 'configurePost',
        'delete'         => 'deletePlugin',
        'disable'        => 'disable',
        'enable'         => 'enable',
        'error_plugin'   => 'errorPlugin',
        'install'        => 'install',
        'renderplugin'   => 'renderPlugin',
        'uninstall'      => 'uninstall',
    ), 'plugins'),
    'CAdminAppearance' => array('admin/CAdminAppearance.php', array(
        'activate'             => 'activateTheme',
        'add'                  => 'addForm',
        'add_post'             => 'addPost',
        'add_widget_post'      => 'addWidgetPost',
        'customise'              => 'customiseScreen',
        'customise_discard_post' => 'customiseDiscardPost',
        'customise_draft_post'   => 'customiseDraftPost',
        'customise_publish_post' => 'customisePublishPost',
        'delete'               => 'deleteTheme',
        'delete_widget'        => 'deleteWidget',
        'dependencies'         => 'dependencies',
        'edit_widget'          => 'editWidgetForm',
        'edit_widget_post'     => 'editWidgetPost',
        'menu_delete_post'     => 'menuDeletePost',
        'menu_save_post'       => 'menuSavePost',
        'menus'                => 'menusScreen',
        'render'               => 'render',
        'reorder_widgets_post' => 'reorderWidgetsPost',
        'widget_create_post'   => 'createWidgetPost',
        'widget_move_post'     => 'moveWidgetPost',
        'widget_toggle_post'   => 'toggleWidgetPost',
        'widgets'              => 'widgets',
    ), 'themes'),
    'CWebUser' => array('CWebUser.php', array(
        'addresses'            => 'addresses',
        'addresses_post'       => 'addressesPost',
        'alerts'               => 'alerts',
        'api_access'           => 'apiAccessPage',
        'api_access_post'      => 'apiAccessPagePost',
        'change_email'         => 'changeEmailForm',
        'change_email_post'    => 'changeEmailPost',
        'change_password'      => 'changePasswordForm',
        'change_password_post' => 'changePasswordPost',
        'change_username'      => 'changeUsernameForm',
        'change_username_post' => 'changeUsernamePost',
        'dashboard'            => 'dashboard',
        'delete'               => 'deleteForm',
        'delete_post'          => 'deletePost',
        'export'               => 'export',
        'items'                => 'items',
        'profile'              => 'profile',
        'profile_post'         => 'profilePost',
        'role_ask_post'        => 'roleAskPost',
        'role_cancel_post'     => 'roleCancelPost',
        'role_take_post'       => 'roleTakePost',
        'sign_out_all_post'    => 'signOutAllPost',
        'unsub_alert'          => 'unsubscribeAlert',
    ), null),
    'CWebMessages' => array('CWebMessages.php', array(
        ''             => 'index',
        'block_post'   => 'blockPost',
        'report_post'  => 'reportPost',
        'send_post'    => 'sendPost',
        'unblock_post' => 'unblockPost',
    ), 'index'),
    'CWebAjax' => array('CWebAjax.php', array(
        'ajax_upload'                 => 'ajaxUpload',
        'alerts'                      => 'alerts',
        'bulk_actions'                => 'bulkActions',
        'check_username_availability' => 'checkUsername',
        'cities'                      => 'cities',
        'custom'                      => 'custom',
        'custom_field_autocomplete'   => 'fieldSuggestions',
        'delete_image'                => 'deleteImage',
        'location'                    => 'location',
        'location_cities'             => 'locationCities',
        'location_countries'          => 'locationCountries',
        'location_regions'            => 'locationRegions',
        'messages_check'              => 'messagesCheck',
        'messages_live_auth'          => 'messagesLiveAuth',
        'messages_send'               => 'messagesSend',
        'messages_since'              => 'messagesSince',
        'messages_typing'             => 'messagesTyping',
        'push_status'                 => 'pushStatus',
        'push_subscribe'              => 'pushSubscribe',
        'push_unsubscribe'            => 'pushUnsubscribe',
        'push_worker'                 => 'pushWorker',
        'regions'                     => 'regions',
        'runhook'                     => 'runHook',
    ), 'noAction'),
    'CWebLogin' => array('CWebLogin.php', array(
        'forgot'       => 'forgotForm',
        'forgot_post'  => 'forgotPost',
        'login_post'   => 'loginPost',
        'recover'      => 'recoverForm',
        'recover_post' => 'recoverPost',
        'resend'       => 'resendActivation',
    ), 'loginForm'),
    'CAdminLogin' => array('admin/CAdminLogin.php', array(
        '2fa'          => 'twoFactorForm',
        '2fa_post'     => 'twoFactorPost',
        'forgot'       => 'forgotForm',
        'forgot_post'  => 'forgotPost',
        'login_post'   => 'loginPost',
        'recover'      => 'recoverForm',
        'recover_post' => 'recoverPost',
    ), 'loginForm'),
    'CWebUserNonSecure' => array('CWebUserNonSecure.php', array(
        'activate_alert'       => 'activateAlert',
        'change_email_confirm' => 'confirmEmailChange',
        'contact_post'         => 'contactPost',
        'pub_profile'          => 'publicProfile',
        'unsub_alert'          => 'unsubscribeAlert',
    ), 'toSignIn'),
    'CAdminItemComments' => array('admin/CAdminItemComments.php', array(
        'bulk_actions'      => 'bulkActions',
        'comment_edit'      => 'editForm',
        'comment_edit_post' => 'editPost',
        'delete'            => 'deleteComment',
        'status'            => 'setStatus',
    ), 'comments'),
    'CAdminMessages' => array('admin/CAdminMessages.php', array(
        ''              => 'held',
        'clear_post'    => 'clearPost',
        'close_post'    => 'closePost',
        'messages_post' => 'settingsPost',
        'release_post'  => 'releasePost',
        'remove_post'   => 'removePost',
        'reported'      => 'reported',
        'settings'      => 'settings',
        'settings_post' => 'settingsPost',
        'thread'        => 'thread',
    ), 'held'),
    'CAdminAdmins' => array('admin/CAdminAdmins.php', array(
        '2fa_codes'    => 'twoFactorPost',
        '2fa_enable'   => 'twoFactorPost',
        '2fa_off'      => 'twoFactorPost',
        '2fa_setup'    => 'twoFactorPost',
        'add'          => 'addForm',
        'add_post'     => 'addPost',
        'delete'       => 'deleteAdmins',
        'edit'         => 'editForm',
        'edit_post'    => 'editPost',
        'sign_out_all' => 'signOutAll',
    ), 'admins'),
    'CAdminPages' => array('admin/CAdminPages.php', array(
        'add'                 => 'addForm',
        'add_post'            => 'addPost',
        'blocks'              => 'blocksScreen',
        'blocks_discard_post' => 'blocksDiscardPost',
        'blocks_draft_post'   => 'blocksDraftPost',
        'blocks_publish_post' => 'blocksPublishPost',
        'delete'              => 'deletePages',
        'edit'                => 'editForm',
        'edit_post'           => 'editPost',
    ), 'pages'),
    'CWebContact' => array('CWebContact.php', array(
        'confirm'      => 'messageLink',
        'confirm_post' => 'confirmPost',
        'contact_post' => 'contactPost',
        'report'       => 'messageLink',
        'report_post'  => 'reportPost',
    ), 'contactForm'),
    'CAdminTools' => array('admin/CAdminTools.php', array(
        'backup'             => 'backupScreen',
        'backup_cancel'      => 'cancelBackup',
        'backup_delete'      => 'deleteBackup',
        'backup_dismiss'     => 'dismissBackup',
        'backup_download'    => 'downloadBackup',
        'backup_reopen'      => 'reopenBackup',
        'backup_restore'     => 'restoreBackup',
        'backup_start'       => 'startBackup',
        'backup_upload'      => 'uploadBackup',
        'cache'              => 'movedToSystemInfo',
        'cache_clear'        => 'clearCache',
        'category'           => 'categoryMoved',
        'category_post'      => 'recountCategories',
        'cleanup'            => 'cleanupPage',
        'cleanup_post'       => 'cleanupSave',
        'cleanup_run'        => 'runCleanup',
        'database'           => 'databaseMoved',
        'import'             => 'importMoved',
        'jobs'               => 'movedToSystemInfo',
        'jobs_forget'        => 'forgetJob',
        'jobs_retry'         => 'retryJob',
        'jobs_run'           => 'runJobs',
        'locations'          => 'locationsPage',
        'locations_post'     => 'recountLocations',
        'logs'               => 'logsPage',
        'logs_clear'         => 'clearLogs',
        'logs_settings_post' => 'logSettingsSave',
        'maintenance'        => 'maintenance',
        'system-info'        => 'systemInfo',
        'upgrade'            => 'upgradePage',
        'version'            => 'versionPage',
    ), 'systemInfo'),
);

/** Each controller, made to run its doModel() with an action of its choice. */
$probes = array(
    'CWebItem'           => static fn () => new class () extends CWebItem {
    use ControllerProbe;
    },
    'CAdminItems'        => static fn () => new class () extends CAdminItems {
    use ControllerProbe;
    },
    'CAdminUsers'        => static fn () => new class () extends CAdminUsers {
    use ControllerProbe;
    },
    'CAdminLanguages'    => static fn () => new class () extends CAdminLanguages {
    use ControllerProbe;
    },
    'CAdminPlugins'      => static fn () => new class () extends CAdminPlugins {
    use ControllerProbe;
    },
    'CAdminAppearance'   => static fn () => new class () extends CAdminAppearance {
    use ControllerProbe;
    },
    'CWebUser'           => static fn () => $account('no_such_page'),
    'CWebMessages'       => static fn () => new class () extends CWebMessages {
    use ControllerProbe;
    },
    'CWebAjax'           => static fn () => new class () extends CWebAjax {
    use ControllerProbe;
    },
    'CWebLogin'          => static fn () => new class () extends CWebLogin {
    use ControllerProbe;
    },
    'CAdminLogin'        => static fn () => new class () extends CAdminLogin {
    use ControllerProbe;
    },
    'CWebUserNonSecure'  => static fn () => new class () extends CWebUserNonSecure {
    use ControllerProbe;
    },
    'CAdminItemComments' => static fn () => new class () extends CAdminItemComments {
    use ControllerProbe;
    },
    'CAdminMessages'     => static fn () => new class () extends CAdminMessages {
    use ControllerProbe;
    },
    'CAdminAdmins'       => static fn () => new class () extends CAdminAdmins {
    use ControllerProbe;
    },
    'CAdminPages'        => static fn () => new class () extends CAdminPages {
    use ControllerProbe;
    },
    'CWebContact'        => static fn () => new class () extends CWebContact {
    use ControllerProbe;
    },
    'CAdminTools'        => static fn () => new class () extends CAdminTools {
    use ControllerProbe;
    },
);
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);
test_sign_in_user(array());

foreach ($controllers as $class => [$file, $expected, $fallback]) {
    $actions = (new ReflectionClassConstant($class, 'ACTIONS'))->getValue();
    ksort($actions);

    harness_section($class);
    pin('every action it has always answered goes to the same method', $expected, $actions);
    foreach ($actions as $action => $method) {
        check("$action has its method $method", method_exists($class, $method));
    }
    if ($fallback === null) {
        pin('any other action does nothing', array('redirect' => '', 'html' => '', 'status' => 200), $early['empty']);
    } else {
        pin("any other action goes to $fallback", $fallback, dispatched($probes[$class]()));
    }
    if ($class === 'CWebUser') {
        pin('an unknown account page is a 404, not a blank page', '404', $early['unknown']['redirect']);
        pin('a plugin that already printed its own account page keeps it', array('redirect' => '', 'html' => 'the plugin page', 'status' => 200), $early['plugin']);
        pin('...also once the page has started', '', answer($account('plugin_page'))['redirect']);
    }
}
/** A controller with a two-action map, to drive ActionMap directly. */
final class ActionMapProbe
{
    use \mindstellar\base\ActionMap;

    private const ACTIONS = array('item_add' => 'itemAdd', 'delete' => 'remove');

    public $action;

    public function pick(?string $default): ?string
    {
        return $this->actionMethod($default);
    }
}

harness_section('ActionMap');
$probe = new ActionMapProbe();
$pick  = static function ($action, ?string $default) use ($probe): ?string {
    $probe->action = $action;

    return $probe->pick($default);
};
pin('a mapped action gives its method', array('itemAdd', 'remove'), array($pick('item_add', 'show'), $pick('delete', 'show')));
pin('an unknown, empty or missing action gives the default', array('show', 'show', 'show'), array($pick('nope', 'show'), $pick('', 'show'), $pick(null, 'show')));
pin('an action sent as a list gives the default, not an error', 'show', $pick(array('item_add'), 'show'));
pin('a map with no default gives null', null, $pick('nope', null));

harness_section('The view beacon');
pin('it is answered before the map: a GET is refused, not a listing page', array('redirect' => '', 'html' => '', 'status' => 405), $early['beacon get']);
pin('a POST without a listing answers 204', array('redirect' => '', 'html' => '', 'status' => 204), $early['beacon no id']);
osc_add_filter('count_view_on_beacon', static fn (): bool => true);
$_GET = $_REQUEST = array('id' => '7');
Params::init();
pin('a counted view reads the status row first, not the extended listing', 'statusRow', (static function () use ($beacon): string {
    try {
        $beacon()->doModel();
    } catch (Error $e) {
        $frames = array_column($e->getTrace(), 'function');

        return (string) $frames[array_search('countItemViewBeacon', $frames, true) - 1];
    }

    return '';
})());

exit(harness_result());
