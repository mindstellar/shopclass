<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
// This admin's saved light/dark choice, emitted on <html> so Bootstrap 5.3 has it before
// first paint — no flash. Stored per admin id in t_preference (Shopclass has no admin-meta
// table); '' when never set, so the default is light. Whitelisted on the way out too, not
// only on the way in, since a hand-edited preference row is still untrusted input.
$oscAdminTheme = osc_get_preference((string) osc_logged_admin_id(), 'admin_theme');
if ($oscAdminTheme !== 'dark' && $oscAdminTheme !== 'light') {
    $oscAdminTheme = 'light';
}
// Same store, same reasoning as the theme above: this admin's collapsed/expanded
// sidebar choice, emitted on <html> before first paint so the rail never flashes
// open on load. Default expanded; whitelisted on the way out, not only in.
$oscSidebar = osc_get_preference((string) osc_logged_admin_id(), 'admin_sidebar');
if ($oscSidebar !== 'collapsed') {
    $oscSidebar = 'expanded';
}
$slotFile = AdminThemes::partPath('parts/header-slots.php');
$slots = $slotFile === null ? [] : require $slotFile;
// Core prints these itself; a second copy in the tag would win over it.
$htmlAttrs = array_diff_key($slots['html'] ?? [], ['lang' => 0, 'dir' => 0, 'data-bs-theme' => 0, 'data-osc-sidebar' => 0]);
$bodyAttrs = $slots['body'] ?? [];
$bodyClass = osc_esc_html((string) ($bodyAttrs['class'] ?? ''));
unset($bodyAttrs['class']);
?>
<!DOCTYPE html>
<html lang="<?php echo osc_esc_html(substr(osc_current_admin_locale(), 0, 2)); ?>"<?php echo osc_admin_locale_text_direction() === 'rtl' ? ' dir="rtl"' : ''; ?><?php echo \mindstellar\admin\ui\Field::attrsString($htmlAttrs); ?> data-bs-theme="<?php echo $oscAdminTheme; ?>" data-osc-sidebar="<?php echo $oscSidebar; ?>">
<head>
    <meta charset="utf-8">
    <title><?php echo osc_apply_filter('admin_title', osc_page_title() . ' - ShopClass'); ?></title>
    <meta name="title" content="<?php echo osc_apply_filter('admin_title', osc_page_title() . ' - ShopClass'); ?>"/>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="content-language" content="<?php echo osc_current_admin_locale(); ?>"/>
    <meta name="apple-mobile-web-app-capable" content="yes"/>
    <?php echo osc_api_admin_session_meta(); ?>
    <?php osc_run_hook('admin_header'); ?>
</head>
<body<?php echo \mindstellar\admin\ui\Field::attrsString($bodyAttrs); ?> class="<?php echo implode(' ', osc_apply_filter('admin_body_class', $bodyClass === '' ? array() : array($bodyClass))); ?>">
<div id="content" class="container-fluid">
    <div class="row flex-nowrap">
        <nav id="sidebar-wrapper" class="col-auto dashboard-sidebar"
             aria-label="<?php echo osc_esc_html(__('Admin sections')); ?>">
            <a id="osc_toolbar_home" class="sidebar-brand" target="_blank" rel="noopener"
               href="<?php echo osc_base_url(); ?>"
               title="<?php echo osc_esc_html(__('View your site')); ?>">
                <?php if (isset($slots['brand'])) {
                    $slots['brand']();
                } ?><i class="bi bi-house-door" aria-hidden="true"></i>
                <span class="sidebar-brand-label"><?php echo osc_esc_html(osc_page_title()); ?></span>
            </a>
            <?php if (isset($slots['sidebar_head'])) {
                $slots['sidebar_head']();
            } ?><div class="sidebar-scroll-frame">
                <div class="sidebar-scroll">
                    <?php osc_draw_admin_menu(); ?>
                </div>
            </div>
            <div class="sidebar-footer">
                <button type="button" id="oscSidebarToggle" class="sidebar-collapse-toggle"
                        data-osc-save-url="<?php echo osc_esc_html(osc_admin_base_url(true) . '?page=ajax&action=save_sidebar_state&' . osc_csrf_token_url()); ?>"
                        aria-controls="sidebar-wrapper"
                        aria-expanded="<?php echo $oscSidebar === 'collapsed' ? 'false' : 'true'; ?>"
                        aria-label="<?php echo osc_esc_html(__('Collapse or expand the menu')); ?>">
                    <i class="bi bi-chevron-double-left" aria-hidden="true"></i>
                    <span class="sidebar-collapse-toggle-label"><?php _e('Collapse'); ?></span>
                </button>
            </div>
        </nav>
        <main id="content-render" class="col">
            <header id="header" class="admin-topbar navbar navbar-expand-md">
                <button class="navbar-toggler admin-topbar-btn admin-topbar-menu" type="button" data-osc-offcanvas="#sidebar-wrapper" aria-controls="sidebar-wrapper"
                        aria-expanded="false" aria-label="<?php echo osc_esc_html(__('Open menu')); ?>"
                        data-label-open="<?php echo osc_esc_html(__('Open menu')); ?>" data-label-close="<?php echo osc_esc_html(__('Close menu')); ?>">
                    <i class="bi bi-list admin-topbar-menu-open" aria-hidden="true"></i>
                </button>
                <?php if (isset($slots['topbar_start'])) {
                    $slots['topbar_start']();
                } else {
                    osc_admin_breadcrumb();
                } ?>
                <ul class="navbar-nav admin-topbar-tools ms-auto">
                    <?php if (!osc_is_moderator()) {
                        $findLabel = osc_esc_html(__('Find a setting')); ?>
                    <li class="nav-item admin-topbar-find" data-osc-find
                        data-src="<?php echo osc_esc_html(osc_admin_base_url(true) . '?page=ajax&action=settings_index&v=' . \mindstellar\admin\SettingsSearch::version()); ?>"
                        data-none="<?php echo osc_esc_html(__('No setting matches.')); ?>"
                        data-count="<?php echo osc_esc_html(__('%d results')); ?>">
                        <button type="button" class="admin-topbar-btn osc-find-open" aria-expanded="false"
                                title="<?php echo $findLabel; ?>" aria-label="<?php echo $findLabel; ?>">
                            <i class="bi bi-search" aria-hidden="true"></i>
                        </button>
                        <div class="osc-find-panel" role="search">
                            <label class="visually-hidden" for="osc-find-input"><?php echo $findLabel; ?></label>
                            <i class="bi bi-search osc-find-icon" aria-hidden="true"></i>
                            <input type="search" id="osc-find-input" class="form-control form-control-sm" autocomplete="off"
                                   placeholder="<?php echo $findLabel; ?>" role="combobox" aria-expanded="false"
                                   aria-controls="osc-find-list" aria-autocomplete="list">
                            <kbd class="osc-find-key" aria-hidden="true">/</kbd>
                            <button type="button" class="osc-find-close" aria-label="<?php echo osc_esc_html(__('Close')); ?>">
                                <i class="bi bi-x-lg" aria-hidden="true"></i>
                            </button>
                            <ul id="osc-find-list" class="osc-find-list" role="listbox" hidden></ul>
                            <span class="visually-hidden osc-find-status" role="status" aria-live="polite"></span>
                        </div>
                        <script src="<?php echo osc_esc_html(osc_asset_url_versioned(osc_current_admin_theme_js_url('settings-find.js'))); ?>" defer></script>
                    </li>
                    <?php } ?>
                    <?php AdminToolbar::getInstance()->render(); ?>
                    <?php require __DIR__ . '/notices-bell.php'; ?>
                    <li class="nav-item admin-topbar-divider" aria-hidden="true"></li>
                    <li class="nav-item">
                        <button type="button" id="oscThemeToggle" class="admin-topbar-btn"
                                title="<?php echo osc_esc_html(__('Toggle dark mode')); ?>"
                                aria-label="<?php echo osc_esc_html(__('Toggle dark mode')); ?>">
                            <i class="bi <?php echo $oscAdminTheme === 'dark' ? 'bi-sun' : 'bi-moon'; ?>" aria-hidden="true"></i>
                        </button>
                    </li>
                    <li class="nav-item dropdown admin-topbar-account">
                        <button type="button" id="userDropdown" class="admin-topbar-btn admin-topbar-account-btn"
                                data-osc-dropdown aria-haspopup="true" aria-expanded="false"
                                title="<?php echo osc_esc_html(__('User Menu')); ?>">
                            <i class="bi bi-person-circle admin-topbar-avatar" aria-hidden="true"></i>
                            <span class="admin-topbar-account-name"><?php echo osc_esc_html(osc_logged_admin_username()); ?></span>
                            <i class="bi bi-chevron-down admin-topbar-account-caret" aria-hidden="true"></i>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end" aria-labelledby="userDropdown">
                            <div class="admin-topbar-account-head">
                                <i class="bi bi-person-circle" aria-hidden="true"></i>
                                <div class="admin-topbar-account-head-text">
                                    <span class="admin-topbar-account-head-name"><?php echo osc_esc_html(osc_logged_admin_name() ?: osc_logged_admin_username()); ?></span>
                                    <span class="admin-topbar-account-head-mail"><?php echo osc_esc_html(osc_logged_admin_email()); ?></span>
                                </div>
                            </div>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item"
                               href="<?php echo osc_admin_base_url(true) . '?page=admins&action=edit&id=' . osc_logged_admin_id(); ?>">
                                <i class="bi bi-person"></i> <?php _e('Edit profile'); ?></a>
                            <?php if (AdminThemes::choices() !== array()) { ?>
                                <a class="dropdown-item" href="<?php echo osc_esc_html(osc_admin_base_url(true) . '?action=admin_layout'); ?>">
                                    <i class="bi bi-layout-sidebar" aria-hidden="true"></i> <?php _e('My admin layout'); ?>
                                    <?php if (($themeInfo = AdminThemes::themeInfo()) !== null) { ?>
                                        <span class="admin-topbar-version"><?php echo osc_esc_html($themeInfo['version']); ?></span>
                                    <?php } ?>
                                </a>
                            <?php } ?>
                            <a class="dropdown-item" href="<?php echo osc_admin_base_url(true).'?page=settings'?>">
                                <i class="bi bi-gear"></i> <?php _e('Settings'); ?></a>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item" href="<?php echo osc_admin_base_url(true) . '?action=logout'; ?>">
                                <i class="bi bi-box-arrow-right"></i> <?php _e('Sign out') ?></a>
                        </div>
                    </li>
                </ul>
            </header>
            <div id="oscNoticeBand" class="osc-notice-band"><?php echo \mindstellar\admin\NoticeParts::render(\mindstellar\admin\NoticeParts::BAND); ?></div>
            <div id="content-head" class="row">
                <div class="col">
                    <?php osc_run_hook('admin_page_header'); ?>
                </div>
                <div id="help-box" class="collapse">
                    <div id="help-wrapper">
                        <div class="help-callout" role="note">
                            <i class="bi bi-info-circle help-callout-icon" aria-hidden="true"></i>
                            <div class="help-callout-body">
                                <?php osc_run_hook('help_box'); ?>
                            </div>
                            <button type="button" class="help-callout-close" data-osc-collapse="#help-box" aria-controls="help-box"
                                    aria-label="<?php echo osc_esc_html(__('Close')); ?>">
                                <i class="bi bi-x-lg" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <div id="osc-live" class="visually-hidden">
                <div data-osc-live="polite" role="status" aria-live="polite"></div>
                <div data-osc-live="assertive" role="alert" aria-live="assertive"></div>
            </div>
            <div id="message-wrapper" class="row" data-osc-more="<?php echo osc_esc_html((string) json_encode(\mindstellar\admin\AdminText::pluralForms(static fn (int $n): string => _n('and %d more', 'and %d more', $n)))); ?>">
                <div class="col">
                    <?php osc_show_flash_message('admin'); ?>
                    <div id="jsMessage" class="jsMessage flashmessage flashmessage-info hide">
                        <a class="btn ico btn-mini ico-close" data-oc-close-label="<?php echo osc_esc_html(__('Dismiss')); ?>">×</a>
                        <p></p>
                    </div>
                </div>
            </div>
            <div id="content-page" class="row">
                <div class="col">
                    <div class="row-wrapper <?php echo osc_apply_filter('render-wrapper', ''); ?>">
