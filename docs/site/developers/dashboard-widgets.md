---
title: Dashboard widgets and statistics
description: "Add your own panel to the admin dashboard with the admin_dashboard_widgets event, and your own daily number to its chart with admin_stat_series. Covers access, async bodies, theme parts and the saved layout."
sidebar:
  order: 38
since: "7.3"
---

The admin dashboard is a list of **widgets**. Core ships six; a plugin adds its own. The chart on the
dashboard draws one **series**, a number per day, and a plugin can add series too. Core checks who may
see each one, saves each admin's layout and chart choice, and hands the admin theme a ready list.

## Add a widget

Listen on `admin_dashboard_widgets`. The callback gets a `DashboardWidgetsCollecting` event and calls
`add()` once per widget. It returns nothing; a typed listener works the same way.

```php
use mindstellar\admin\dashboard\DashboardWidget;
use mindstellar\admin\dashboard\event\DashboardWidgetsCollecting;

osc_add_hook('admin_dashboard_widgets', function (DashboardWidgetsCollecting $event) {
    $event->add(new DashboardWidget(
        id: 'stripe.today',
        title: __('Payments today', 'stripe'),
        render: static function () {
            echo '<p>' . osc_esc_html(stripe_today_total()) . '</p>';
        },
        sign: 'bi-credit-card',
        size: 'small',
        async: true,
    ));
});
```

Pass the arguments by name; their order may change.

| Argument | Meaning |
|---|---|
| `id` | `plugin.thing`: lowercase letters, digits or underscores either side of one dot, at most 64 characters. Not one of core's ids. |
| `title` | Plain text, already translated. The theme prints it in the frame. |
| `render` | Closure that prints the body only: no frame, no title. It is your own HTML, so you escape it. |
| `sign` | An icon class such as `bi-grid` (the default). Must match `bi-` and letters, digits or dashes. Themes map it to their own icons. |
| `size` | `small`, `medium` (default) or `wide`. The admin's saved size wins. |
| `capability` | `administrator` (default) or `moderator`. |
| `page` | With `moderator`: the admin page the moderator must also be allowed to open. |
| `async` | `true`: the page prints the frame and the body loads after the page, with the same `render` closure. |

A widget with a bad id, a core id, an id used twice, or an unknown size, capability or icon is left out
and logged. A `render` that throws shows an error state with a Try again button, and a log line; the other
widgets are not affected.

### Who sees it

Only full admins, unless you set `capability: 'moderator'`. A moderator then needs the `page` as well, so
`page: 'items'` shows the widget only while moderators may open Listings. The list of pages comes from the
`moderator_access` filter. The check runs when the dashboard loads, when a widget body is fetched and when a
layout is saved, so a moderator cannot fetch a widget they may not see.

### Async and hidden widgets

A widget with `async: true`, or one the admin has hidden, is not rendered with the page. Its body comes from
a later request to the same `render` closure. So **scripts and styles queued inside `render` never reach the
page** for it. Queue them on the `init_admin_main` hook instead. It runs when the dashboard page starts, before the
header and footer print the queued files:

```php
osc_add_hook('init_admin_main', function () {
    osc_register_script('stripe-today', osc_base_url() . 'oc-content/plugins/stripe/js/today.js');
    osc_enqueue_script('stripe-today');
    osc_enqueue_style('stripe-today', osc_base_url() . 'oc-content/plugins/stripe/css/today.css');
});
```

See [Scripts and styles](/docs/developers/scripts-and-styles/). The script then finds the widget body after it
loads, so it should wait for the widget's frame before it acts.

## Add a series

Listen on `admin_stat_series` and call `add()` on the `StatSeriesCollecting` event.

```php
use mindstellar\admin\stats\StatSeries;
use mindstellar\admin\stats\event\StatSeriesCollecting;

osc_add_hook('admin_stat_series', function (StatSeriesCollecting $event) {
    $event->add(new StatSeries(
        id: 'stripe.revenue',
        label: __('Stripe revenue', 'stripe'),
        daily: static fn (string $from, string $to): ?array => stripe_revenue_by_day($from, $to),
        unit: 'money',
        currency: 'USD',
        modes: ['shop'],
    ));
});
```

| Argument | Meaning |
|---|---|
| `id`, `label` | The id is `plugin.thing`. The label is plain text. |
| `daily` | Closure that gets two dates, `Y-m-d`, both included, and returns the numbers. See below. |
| `unit` | `count` (default) or `money`. Money is in micros, like all billing amounts. |
| `currency` | ISO code such as `USD`. Required for `money`. |
| `capability`, `page` | As for widgets. |
| `modes` | `classifieds`, `shop` or both (default). |

`daily` returns `['2026-12-20' => 4, '2026-12-21' => 7]`. The dates are the site's local days. The answer
must be whole numbers of 0 or more.

- A day you leave out counts as 0.
- A day set to `null` has no data.
- Returning `null`, or throwing, means no data for the whole range. A throw is logged.
- Keys outside the range are ignored. Anything that is not a whole number of 0 or more counts as no data.

One call covers the chosen range and the period before it, so a 7-day chart with compare calls `daily` once
with 14 days. Answers are kept for five minutes, unless they are `null`. Core's own series are `listings` and
`users`, and in a shop with billing on, `orders` and `sales`.

## What the theme gets

An admin theme prints the dashboard from `__get('dashboard')`:

- `widgets`: a list of `id`, `title`, `sign`, `size`, `hidden`, `pinned`, `state`, `html`. Each is already
  checked for access, in this admin's saved order, with `attention` first. `title` is raw text; `html` is ready markup.
- `state`: `ready` (the `html` is there), `later` (hidden or async: fetch it when shown) or `error` (offer Try again).
- `sizes`, `save_url` and `widget_url`; add `&id=` to the last one.

Core widgets draw from six theme parts, `dashboard/attention.php`, `totals.php`, `to-ship.php`, `activity.php`,
`categories.php` and `system.php`. Each part gets one variable, `$widget`, with `id`, `title`, `sign`, `size` and
`data`. The values are raw: escape them. A part prints the body only. A theme that lacks a file falls back to
Modern's, file by file.

The activity chart's data holds a `StatReport` with `days`, `total`, `complete`, `previous` and `format()`. A day
that is `null` has no data; `0` means none happened. Show a change against `previous` only when both reports are `complete`.

## The saved layout

Each admin's layout and chart choice is one row in the [key-value store](/docs/developers/kv-store/), group
`admin_dashboard`, keyed by admin id. It holds the order, size and hidden flag of each widget, and the chart's
series, range, dates and compare switch.

- A widget that is gone, or that the admin may no longer see, is skipped but its row is kept. Turn the plugin
  back on and the widget returns with its old size and visibility.
- A widget not in the row follows in its default order, visible.
- `attention` is always first, wide and visible.
- Deleting an admin deletes their row.

The theme saves with a POST to `save_url`, with a CSRF token and one of `layout` (a JSON list of `id`, `size`,
`hidden`), `reset=1` or `chart` (a JSON object).

Modern prints plugin widgets after the core ones in their default order. It does not yet have a screen to move,
resize or hide them; other admin themes can.
