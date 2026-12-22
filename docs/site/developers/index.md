---
title: Developer documentation
description: "Build plugins and themes for ShopClass: the extension API carried over from Osclass, the package contract, and the registry that publishes your work."
sidebar:
  order: 1
---

ShopClass is extended the way Osclass was: **hooks** to run your code at the
right moment, **helpers** to read and write the application's data, and
**routes** to add pages of your own. That API was kept deliberately through the
modernisation: the `osc_*` helper functions, hook names, admin CSS class names
and `oc-includes/assets/` paths are treated as a public API and were not
renamed.

If you wrote for Osclass, you already know most of this.

## What changed in the 6.x line

Worth knowing before you port something:

- **PHP 8 throughout.** The floor is 8.2. Code that relied on PHP 7 leniency
  (implicit type juggling, dynamic properties, `create_function`) will fatal.
- **jQuery is not loaded for you.** The admin panel is Bootstrap 5 and registers
  `bootstrap5`, `popper` and `sortablejs`; the front end loads nothing by
  default. A plugin that assumed `$` was present must now register and enqueue
  its own copy.
- **A real CLI.** `oc-cli.php` covers cron, migrations, packages and health
  checks: see the [CLI reference](/docs/cli/).
- **A package registry.** Plugins and themes are published through
  [the market](/docs/developers/market/) instead of ad-hoc update URLs.
- **`oc-includes/assets/chart-js/` is gone** as of 6.2.0. It was added in 2021
  and never used by anything in core. A plugin loading that path directly must
  bundle its own copy.
- **Delete cascades run in transactions**, and every record type now fires a
  hook before the transaction opens and `after_delete_*` only once it has
  committed, so your own database work is never rolled back with a failed
  delete. Most types name the first hook `before_delete_*`; category and user
  deletes name it `delete_category` and `delete_user` instead.

## Where to start

| If you want to… | Read |
|---|---|
| Publish a plugin or theme | [Package specification](/docs/developers/package-spec/) |
| Sell or license your plugin or theme | [Licensing policy](/docs/developers/licensing/) |
| Get it listed for every install | [The market](/docs/developers/market/) |
| Run your code inside core | [Hooks and filters](/docs/developers/hooks/) |
| Find the `osc_*` helper for a job | [Helper functions](/docs/developers/helpers/) |
| Know which core class to call, and where hooks fire | [Architecture](/docs/developers/architecture/) |
| Report tax per line and ask for a tax number at checkout | [Tax per line and checkout fields](/docs/developers/shop-tax/) |
| Add a page of your own | [Routes](/docs/developers/routes/) |
| Add admin screens | [Administrator menus](/docs/developers/admin-menus/) |
| Add an admin settings page | [Settings pages](/docs/developers/settings-pages/) |
| Lay out an admin screen | [Admin screens](/docs/developers/admin-screens/) |
| Build an admin add/edit screen | [Admin editors](/docs/developers/admin-editors/) |
| Take payments | [Payment gateways](/docs/developers/payment-gateways/) |
| Call another service over HTTPS | [HTTP client](/docs/developers/http-client/) |
| Add toolbar shortcuts | [Admin toolbar](/docs/developers/admin-toolbar/) |
| Show a warning in the admin bell | [Admin notices](/docs/developers/admin-notices/) |
| Load CSS and JavaScript | [Scripts and styles](/docs/developers/scripts-and-styles/) |
| Host core's own pages in your theme | [Theme chrome](/docs/developers/theme-chrome/) |
| Let owners customise a theme with a live preview | [Customiser](/docs/developers/customiser/) |
| Style the account and sign-in pages | [Account pages](/docs/developers/account-pages/) |
| Extend a theme without forking it | [Child themes](/docs/developers/child-themes/) |
| Show distance search in a theme | [Distance search in themes](/docs/developers/distance-search/) |
| Know which view file core picks | [Template hierarchy](/docs/developers/template-hierarchy/) |
| Let core write the document head | [Theme head](/docs/developers/theme-head/) |
| Print the post form | [Theme head: the post form](/docs/developers/theme-head/#the-post-form) |
| Style the e-mails the site sends, or e-mail the site owner | [E-mail layout](/docs/developers/email-layout/) |
| Run slow work out of the request | [Background jobs](/docs/developers/jobs/) |
| Keep a small value, flag or lock without a table | [Key-value store](/docs/developers/kv-store/) |
| Give users a role such as teacher | [User roles](/docs/developers/user-roles/) |
| Add your own item to Needs your review | [Needs your review](/docs/developers/review-kinds/) |
| Add a panel or a daily number to the admin dashboard | [Dashboard widgets and statistics](/docs/developers/dashboard-widgets/) |
| Price a cart, add shipping, tax or discounts, hear order events | [Cart hooks in Billing](https://github.com/mindstellar/shopclass/blob/develop/docs/BILLING.md#cart-hooks) |
| Keep a search filter working in saved alerts | [Saved-search alerts](/docs/developers/alerts/) |
| Bring listings in from elsewhere | [Importing listings](/docs/developers/importing-listings/) |
| Call the site from another program | [REST API](/docs/developers/api/) |
| Post listings and comments through the API | [Writes](/docs/developers/api/writes/) |
| Moderate and manage a site with an admin key | [Admin endpoints](/docs/developers/api/admin/) |
| Get a signed POST when a listing or user changes | [Webhooks](/docs/developers/api/webhooks/) |
| Add your own REST API endpoints | [Plugin endpoints](/docs/developers/api/plugin-endpoints/) |
| Understand the schema | [Database model](/docs/developers/database/) |
| Debug something | [PHP errors](/docs/developers/debug-php-errors/) · [SQL queries](/docs/developers/debug-sql-queries/) |
| Contribute to core | [Contributing](/docs/developers/contributing/) |

## A local development stack

Working on core needs Composer for the PHP packages and Node for the admin theme's CSS
and JavaScript, which are built from source. Generated files are not in git.

```bash
git clone git@github.com:mindstellar/shopclass.git
cd shopclass
composer install
npm ci
npm run build        # vendor assets + SCSS → CSS + JS
npm run watch        # rebuild on change
```

A full stack (PHP-FPM, MariaDB, Nginx, Valkey, Mailhog and phpMyAdmin)
ships in `docker-compose.dev.yml`:

```bash
npm run setup         # first run: installs and builds the generated files
npm run dev:build     # first run: builds the PHP-FPM image
npm run dev           # start
npm run dev:logs      # follow the logs
```

The site comes up on `http://localhost:8000`, with Mailhog on `:8025` and
phpMyAdmin on `:8081`. Public themes live in their own repositories, so install
one into the running stack:

```bash
docker compose exec php-fpm php oc-cli.php market:install storefront --type=theme
```

The [repository README](https://github.com/mindstellar/shopclass) has the full
local-development section, including how to mount a theme or plugin you have
checked out locally.

## Reading the code

These pages are task-shaped: how to add a route, how to register a menu, what a
package must declare. For tracing the code itself (what a class does, where a
call ends up), [**Ask DeepWiki**](https://deepwiki.com/mindstellar/shopclass)
indexes the repository and answers questions about it conversationally.

It is generated from the source, so it knows the codebase and nothing about your
hosting. Use it to find your way around; use these pages for how things are
meant to be done.
