<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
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

$board   = __get('dashboard');
$widgets = array();
foreach (is_array($board) && is_array($board['widgets'] ?? null) ? $board['widgets'] : array() as $w) {
    $widgets[$w['id']] = $w;
}
$widgetUrl = is_array($board) ? (string) ($board['widget_url'] ?? '') : '';
osc_add_filter('render-wrapper', 'render_offset');
if (!function_exists('render_offset')) {
    /**
     * Filter callback for `render-wrapper`: the CSS class the page wrapper renders with.
     *
     * @return string
     */
    function render_offset()
    {
        return 'row-offset';
    }
}

osc_add_filter('admin_body_class', 'addBodyClass');
if (!function_exists('addBodyClass')) {
    /**
     * Filter callback for `admin_body_class`: mark the dashboard on <body>.
     *
     * @param array<int,string> $array
     *
     * @return array<int,string>
     */
    function addBodyClass($array)
    {
        $array[] = 'dashboard';

        return $array;
    }
}

osc_admin_page(array(
    'section' => __('Dashboard'),
    'heading' => __('Dashboard'),
    'title'   => __('Dashboard'),
    'help'    => osc_mode_text(
        __('See your listings, your users and what needs your attention. Follow a link to act on it.'),
        __('See your products, your users and what needs your attention. Follow a link to act on it.')
    ),
));

if (!function_exists('chartJs')) {
    /**
     * Emit the dashboard's listings/users chart and the Google Charts loader it needs.
     *
     * @return void
     */
    function chartJs()
    {
        $items = __get('item_stats');
        $users = __get('user_stats');
        ?>
        <script type="text/javascript" src="https://www.gstatic.com/charts/loader.js"></script>
        <script type="text/javascript">
            if (window.google && google.charts) {
                google.charts.load('1', {
                    'packages': ['corechart']
                });
                google.charts.setOnLoadCallback(drawChartListing);
            }

            var oscListingChart, oscListingData;

            // Pull the live value of a theme token so the chart paints with the same
            // palette as the rest of the admin — and, redrawn on toggle, follows it.
            function oscCssVar(name, fallback) {
                var v = getComputedStyle(document.documentElement).getPropertyValue(name);
                return (v && v.trim()) || fallback;
            }

            function oscChartOptions() {
                var muted  = oscCssVar('--osc-ink-muted', '#67635d');
                var rule   = oscCssVar('--osc-rule', '#e0dcd4');
                var bronze = oscCssVar('--osc-bronze', '#a9703f');
                var info   = oscCssVar('--osc-info', '#3a8fbf');
                return {
                    title: '<?php echo osc_esc_js(osc_mode_text(__('New listings/users'), __('New products/users'))); ?>',
                    titleTextStyle: { color: muted, fontSize: 14, bold: false },
                    // Transparent so the chart sits on the widget's surface in either
                    // theme instead of baking in a white fill.
                    backgroundColor: { fill: 'transparent' },
                    hAxis: {
                        textStyle: { color: muted },
                        gridlines: { color: rule },
                        baselineColor: rule,
                        slantedText: false
                    },
                    vAxis: {
                        minValue: 0,
                        textStyle: { color: muted },
                        gridlines: { color: rule },
                        baselineColor: rule
                    },
                    legend: {
                        position: 'bottom',
                        alignment: 'center',
                        textStyle: { color: muted }
                    },
                    colors: [bronze, info],
                    areaOpacity: 0.16,
                    lineWidth: 2,
                    chartArea: { top: 24, left: 32, width: '88%', height: '70%' },
                    animation: { startup: true, duration: 250, easing: 'out' }
                };
            }

            function drawChartListing() {
                var box = document.getElementById('placeholder-listing');
                if (!box) {
                    return;
                }
                oscListingData = google.visualization.arrayToDataTable([
                    ['<?php echo osc_esc_js(__('Date')); ?>', '<?php echo osc_esc_js(osc_mode_text(__('Listings'), __('Products'))); ?>', '<?php echo osc_esc_js(__('Users')); ?>'],
                    <?php foreach ($items as $k => $v) {
                        echo "['" . osc_esc_js($k) . "', " . (int)$v . ', ' . (int)$users[$k] . '],';
                    } ?>
                ]);
                oscListingChart = new google.visualization.AreaChart(box);
                oscListingChart.draw(oscListingData, oscChartOptions());
            }

            function oscRedrawListingChart() {
                if (oscListingChart && oscListingData) {
                    oscListingChart.draw(oscListingData, oscChartOptions());
                }
            }

            var oscChartResizeTimer;
            window.addEventListener('resize', function () {
                clearTimeout(oscChartResizeTimer);
                oscChartResizeTimer = setTimeout(oscRedrawListingChart, 300);
            });

            // Redraw on theme flip so the text/grid/series colours re-resolve from the
            // tokens instead of freezing at their load-time (light) values.
            new MutationObserver(function (muts) {
                for (var i = 0; i < muts.length; i++) {
                    if (muts[i].attributeName === 'data-bs-theme') {
                        oscRedrawListingChart();
                        break;
                    }
                }
            }).observe(document.documentElement, { attributes: true });
        </script>
        <?php
    }
}

if (isset($widgets['activity'])) {
    osc_add_hook('admin_footer', 'chartJs', 10);
}

if (!function_exists('modernDashboardBody')) {
    /**
     * Print one widget's body: the ready markup, or a placeholder the dashboard script fills in
     * (`later`) or offers a retry on (`error`).
     *
     * @param array<string,mixed> $w
     */
    function modernDashboardBody(array $w, string $widgetUrl): void
    {
        $state = (string) ($w['state'] ?? 'ready');
        if ($state === 'ready') {
            echo $w['html'];

            return;
        }
        $url = $widgetUrl . '&id=' . rawurlencode((string) $w['id']);
        ?>
        <div class="dash-widget-body" data-dash-widget="<?php echo osc_esc_html((string) $w['id']); ?>" data-dash-state="<?php echo osc_esc_html($state); ?>" data-dash-url="<?php echo osc_esc_html($url); ?>">
            <p class="dash-widget-loading"<?php echo $state === 'error' ? ' hidden' : ''; ?>><?php _e('Loading…'); ?></p>
            <div class="dash-widget-error"<?php echo $state === 'error' ? '' : ' hidden'; ?>>
                <span><?php _e('This widget could not load.'); ?></span>
                <button type="button" class="btn btn-sm btn-dim" data-dash-retry><?php _e('Try again'); ?></button>
            </div>
        </div>
        <?php
    }
}

if (!function_exists('modernDashboardWidget')) {
    /**
     * Print one widget in its frame. Core widgets keep the frames they always had.
     *
     * @param array<string,mixed> $w
     */
    function modernDashboardWidget(array $w, string $widgetUrl): void
    {
        $id = (string) $w['id'];
        if ($id === 'attention' || $id === 'totals') {
            modernDashboardBody($w, $widgetUrl);

            return;
        }
        $opts = array(
            'to_ship'    => array('id' => 'dash-to-ship', 'stack' => true),
            'categories' => array('class' => 'dash-category-card'),
            'activity'   => array('class' => 'dash-stats-card'),
            'system'     => array('class' => 'dash-system-card'),
        )[$id] ?? array(
            'class' => 'dash-widget',
            'id'    => 'dash-widget-' . str_replace('.', '-', $id),
            'attrs' => array('data-dash-id' => $id),
        );
        $toShip = $id === 'to_ship' ? (int) (__get('toShip')['count'] ?? 0) : 0;
        if ($toShip > 0) {
            $opts['count'] = $toShip;
        }
        osc_admin_panel_open((string) $w['title'], $opts);
        modernDashboardBody($w, $widgetUrl);
        osc_admin_panel_close();
    }
}

osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(array('id' => 'dashboard')); ?>
    <?php if (($offer = AdminThemes::offer()) !== null) { ?>
        <?php osc_admin_panel_open(sprintf(__('Try the admin theme %s'), $offer['name']), array('id' => 'dash-admin-theme')); ?>
        <form method="post" action="<?php echo osc_esc_html(osc_admin_base_url(true) . '?action=admin_layout'); ?>">
            <input type="hidden" name="admin_layout" value="<?php echo osc_esc_html($offer['theme']); ?>">
            <p><strong><?php echo osc_esc_html($offer['version']); ?></strong> · <?php _e('Only your account changes. To go back, open your account menu and choose My admin layout.'); ?></p>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?php _e('Try it'); ?></button>
                <button type="submit" class="btn btn-dim" formaction="<?php echo osc_esc_html(osc_admin_base_url(true) . '?action=admin_layout_later'); ?>"><?php _e('Not now'); ?></button>
            </div>
        </form>
        <?php osc_admin_panel_close(); ?>
    <?php } ?>
    <?php
    foreach (array('attention', 'totals', 'to_ship') as $id) {
        if (isset($widgets[$id])) {
            modernDashboardWidget($widgets[$id], $widgetUrl);
        }
    }
    $grid = array_filter(
        $widgets,
        static fn (string $id): bool => !in_array($id, array('attention', 'totals', 'to_ship'), true),
        ARRAY_FILTER_USE_KEY
    );
    $order = array('categories', 'activity', 'system');
    uksort($grid, static function (string $a, string $b) use ($order): int {
        $pa = array_search($a, $order, true);
        $pb = array_search($b, $order, true);

        return ($pa === false ? 3 : $pa) <=> ($pb === false ? 3 : $pb);
    });
    ?>
    <?php osc_admin_body_open(array('layout' => 'grid', 'class' => 'dash-cards')); ?>
        <?php foreach ($grid as $w) {
            modernDashboardWidget($w, $widgetUrl);
        } ?>
    <?php osc_admin_body_close(); ?>
<?php osc_admin_body_close(); ?>
<?php if (array_filter($widgets, static fn (array $w): bool => ($w['state'] ?? 'ready') !== 'ready') !== array()) { ?>
<script src="<?php echo osc_esc_html(osc_asset_url_versioned(osc_current_admin_theme_js_url('dashboard.js'))); ?>" defer></script>
<?php } ?>

<?php osc_current_admin_theme_path('parts/footer.php'); ?>
