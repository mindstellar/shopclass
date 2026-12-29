# Tests

Shopclass tests are plain PHP scripts. There is no PHPUnit. Each file runs on its own
and prints `PASS` or `FAIL` per check, then a `RESULT:` line.

## Run them

First run: `composer install && npm ci && npm run build`.

```bash
npm run test:db                  # once: a throwaway MySQL on 127.0.0.1:33061 (Docker)
composer test                    # every unit test, 4 at a time (php tests/run-unit.php -j N)
composer test:models             # every model test in one shared database
php tests/run-unit.php <name>    # one unit test; <folder>/ runs a whole folder
php tests/run-models.php <name>  # one database test, the way the suite runs it
php tests/unit/<folder>/<name>.php    # one unit test, straight
php tests/models/<folder>/<name>.php  # one database test, in a fresh database of its own
```

Both suites need the server from `npm run test:db`, or another MySQL or MariaDB: the
model tests, and the unit tests that make a scratch database of their own.
Point them at it with `DRIFT_DB_HOST`, `DRIFT_DB_PORT`, `DRIFT_DB_USER` and
`DRIFT_DB_PASS` (default `127.0.0.1:33061`, `root`/`root`). Each test creates its own
database and drops it when it ends.

A name works without its folder. Five model tests share a name with a folder (admin, billing,
category, search, user): `billing` runs the test, `billing/` the whole folder.

`OSC_TEST_SITE_MODE=shop` runs the database tests with the site in shop mode. A test whose checks
hold in one mode only calls `scratchdb_pin_site_mode()`.

`--both-modes`, on either runner, runs the tests as classifieds and then repeats in shop mode only
those that asked for the site mode. A test that starts its own `php -S` calls `test_note_mode()`, so
it is repeated too; `test_site_server()` and `test_builtin_get()` do that already.

`php tests/run-unit.php --database` runs only the unit tests that use the database server: those
that name `lib/scratchdb.php` or a `DRIFT_DB_*` setting, or a `tests/lib` file that does.

## Two kinds of test

| Kind | Where | Database | Use it for |
|---|---|---|---|
| Unit | `tests/unit/<folder>/*.php` | none, or its own scratch one | a class, a helper, a page's output, a source rule |
| Model | `tests/models/<folder>/*.php` | the shared suite database | anything that reads or writes tables |

A folder is named after its folder in `oc-includes/classes` (`listing`, `billing`, `api`,
`database`...), or `core` for the rest. `rules` holds the tests that read the code base to hold a
rule. Script tests are flat in `tests/js/*.test.mjs`. A new test goes in the folder of the code it
covers; `ls tests/unit` shows the folders. Its name must be unique among the unit (or model) tests.

Both runners exit 2 and name any file that sits in the wrong place; `tests/lib/test-files.php` lists
what may be where. Names that start with a dot or end in `~` are ignored, so such a test does not run.

CI runs every test the runners find on the newest MariaDB, with `--both-modes`. The other database
servers get the model tests and the unit tests that use the database. A new test needs no workflow
change.

## Write a test

A unit test:

```php
<?php
/*
 * (licence header, as in every file)
 */

/**
 * What this test checks, in one or two lines.
 *
 * DB-free.  Usage: php tests/unit/<folder>/<name>.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\currency\CurrencyCode;

harness_section('What the next checks are about');
pin('normalize trims and upper-cases', 'EUR', CurrencyCode::normalize(' eur '));
check('lower case is not valid as stored', !CurrencyCode::valid('usd'));

exit(harness_result());
```

New core classes have a namespace, so a test needs a `use` line for each.

- `pin($label, $expected, $actual)` passes when the two are identical (`===`).
- `check($label, $ok, $detail)` passes when `$ok` is true.
- `harness_section($title)` groups the output.
- `harness_result()` prints the totals and returns the exit code. A test that stops before it fails.
- `harness_query_count($fn)` counts the queries `$fn` sends. Use it to pin a query budget.

`lib/boot.php` loads core's real helpers, services and request values with no database, in a
temporary site folder. A test runs the real code and sets state with the product's own calls:

| To set | Use |
|---|---|
| a setting, a hook, a filter | `osc_set_preference()`, `osc_add_hook()`, `osc_add_filter()` |
| request values | `$_GET = [...]; Params::init();` |
| the page the visitor is on | `test_visit(['page' => 'search'])` |
| installed languages | `test_locales(['en_US', 'fr_FR'])` |
| signed-in user or admin | `test_sign_in_user($row)`, `test_sign_in_admin($id)` |
| one request to an admin screen | `test_admin_request()` in `lib/stops-at-redirect.php`; its last argument leaves the CSRF token out |
| one answer from a model | `test_instance(Currency::class, new class extends Currency { ... })` |
| e-mails | read `TestMailer::$sent`, empty it with `test_record_mail()`, make sending fail with `TestMailer::$down = true` |
| a scratch folder | `test_temp_dir($name)`, removed when the test ends |

"Undefined constant DB_HOST" means the test read a table without a database: add
`lib/scratchdb.php` and a `scratchdb_session()`.

A test drops its own scratch database when it ends. Set `OSC_TEST_KEEP_DB=1` to keep it for
debugging. A test that creates a database itself calls `scratchdb_drop_on_exit()`; race children never do.

Scratch database names carry a tag of the checkout (`osc_x_1a2b3c`, from the repo path), so suites
run from two worktrees at once never share a database. Build a name with `scratchdb_name('osc_x')`;
`scratchdb_session()` and `api_admin_boot()` do it for you. A child process uses the exact name
its parent gives it. Set `OSC_TEST_DB_TAG` to choose the tag (empty means no tag).

Define a constant such as `OC_ADMIN` above the require to change a default. A test that must run
without the boot (the installer, an old site) may fake a core function in one form only: a
comment starting `Local fake:` that says why, the real parameters, no `function_exists`, no `eval()`.

The docblock at the top is required. `php tests/run-unit.php --check` fails a file
without one, and CI runs that check.

A model test starts like this and seeds its own rows:

```php
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_<name>');
$user  = seed_user($admin, 'sue', 'sue@example.test');
// ... checks ...

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
```

The `seed_*()` helpers in `tests/lib/scratchdb.php` and `tests/lib/seeds.php` write rows directly
(`seed_order()` goes through the real stores). `tests/lib/` also holds test doubles
(`api-doubles.php`, `test-clock.php`). `stubs.php` is for theme and plugin repos.

## Make sure a test can fail

A test that never fails proves nothing. After you write one, break the code it covers
for a moment and run the test again. It must fail. Then put the code back.

## Tests that read source code

Some tests read a PHP file as text, to hold a rule about the code itself: core never
imports the API, table SQL stays in models and stores, services never read the request.
The table below is the full list. Use `harness_code_only()` so comments do not count. To test what
code does, run it. When you must read source, check one line or one method, not the
text between two `case` labels: a harmless move then breaks the test.

A test may read source in two cases. It holds a rule from the table below, or it reads a file
to run it: mark that read with `// Runs:` and say where it runs (the file in node, a page in Chrome).
The rule test cannot see that the file really runs; a reviewer checks the note.
`unit/rules/source-reads.php` fails on any other read, also a `grep` or `cat` over core. Its list is
`tests/fixtures/source-reads.txt`: `rule`, `runs`, or `todo N` for a file not converted yet.
When it fails with "not on the list", run what the test reads, or add a `// Runs:` note, or a row
here with the rule in one phrase a reviewer can reject. Then run
`php tests/unit/rules/source-reads.php --write`; it only lowers or drops `todo` lines.
The rule test reads only test files, so it is not in the table.

| Test | Holds |
|---|---|
| `models/api/api-admin-users.php` | the profile screen counts keys without the API layer |
| `models/core/languageservice.php` | the Languages screen writes languages only through LanguageService |
| `models/core/mail-template-fallback.php` | every template name in CoreEmails is in mail.json |
| `models/core/service-request-state.php` | three services never read the request, the view or the session |
| `models/core/update-check.php` | no update-check state is kept in preferences |
| `models/listing/keywordblockstore.php` | the blocked-words screen writes only through its store |
| `models/listing/listing-save-writes.php` | ListingService never calls osc_file_get_contents() |
| `models/user/adminaccount.php` | the sign-in screen writes t_admin only through the auth module |
| `unit/admin/admin-cleanup-page.php` | no tools template spaces a heading with the old `spaced` class |
| `unit/admin/admin-datatable-bulk.php` | every data table uses the shared select-all header and row box |
| `unit/admin/admin-datatable-status-column.php` | in every data table the status column follows the select box, and row keys match the columns |
| `unit/admin/admin-editor-components.php` | built main.css editor rules, and helpers defined only in parts/ui.php |
| `unit/admin/admin-editor-save.php` | CAdminPages reads no editor field itself and does not sift the request |
| `unit/admin/admin-form-builder.php` | oc-load.php loads the helpers before the plugins, and the admin helpers only for the admin |
| `unit/admin/admin-form-labels.php` | labelled rows carry `for`, select-all and row boxes carry aria-label |
| `unit/admin/admin-form-store.php` | nothing that draws a settings form reads the store spec |
| `unit/admin/admin-login-page.php` | the admin .btn-submit keeps a visible focus ring |
| `unit/admin/admin-settings-routes.php` | every action a settings form posts has a case in the settings router |
| `unit/admin/settings-screen-forms.php` | settings screens read no request and draw no field by hand; refusals go through CoreSettings |
| `unit/api/api-openapi.php` | the API docs, the warning codes table and the warnings sent agree |
| `unit/api/api-tokens.php` | secrets are made and compared in one place only |
| `unit/backup/admin-backup-page.php` | the production nginx serves nothing from the downloads folder, where backups lie |
| `unit/content/item-comments-view.php` | the comments block has no HTML comment, every .oe-* class is styled, every rule is :where() |
| `unit/core/cache-cookie-contract.php` | every cookie core writes is in the cache allow list, and the proxy configs list the same |
| `unit/core/container.php` | oc-load.php starts the helpers, then the services, then the plugins |
| `unit/core/core-routing.php` | every listing route's action is answered by the controller |
| `unit/core/format-helpers.php` | no caller writes the 'TH:i:s' time format itself |
| `unit/core/hook-bridge-lazy.php` | every event class with old hook names is in the bridge map |
| `unit/core/page-dispatch.php` | both index.php files use the front controller or the admin table, with no switch on page |
| `unit/core/request-array-params.php` | scalar readers in 8 files never call Params::getParam() for those keys |
| `unit/core/sanitize-drift.php` | the deprecated osc_sanitize_username() has no callers |
| `unit/core/shared-helpers.php` | every model extends Model without its own table(), every settings screen extends SettingsScreen |
| `unit/core/tinymce-config.php` | no file writes its own tinyMCE.init() config |
| `unit/core/validate-email.php` | no file has its own e-mail pattern; each osc_validate_* only forwards |
| `unit/database/admin-database-page.php` | the Tools controller runs no SQL script itself |
| `unit/install/install-button-ink.php` | the installer buttons keep readable text on their colours |
| `unit/install/install-category-data.php` | every category name in the install data goes through __() |
| `unit/install/install-database-step.php` | the database step uses the field, check and panel helpers |
| `unit/install/install-js-text.php` | every text key install.js uses is in the installer's text list |
| `unit/install/install-requirements-view.php` | no fix tells the owner to run chmod or mkdir |
| `unit/install/install-shell-layout.php` | installer CSS, every id install.js looks up is drawn, field markup only in fields.php |
| `unit/install/install-site-type-step.php` | core.pot has the offline note; no gui file writes the check row by hand |
| `unit/install/install-target-stage.php` | install.js has no overlay, interval, localStorage, Math.random or second error helper |
| `unit/language/locale-cache-invalidation.php` | every Languages action that writes a locale drops the remembered locale list |
| `unit/listing/listing-status.php` | no other class spells the held rule |
| `unit/location/location-admin-view.php` | a location import passes the catalog's code, never the posted value |
| `unit/mail/mail-templates-copy.php` | the two shipped copies of mail.json are the same |
| `unit/market/market-compat-badge.php` | the plugin screens use verdictLabel(), never rangeLabel() |
| `unit/market/plugin-install-repair.php` | no admin GET form or confirm dialog sends an action that checks the token |
| `unit/media/avatar-upload.php` | controllers hand avatar uploads to AvatarUpload and keep no upload code |
| `unit/messaging/admin-messages-view.php` | no HTML comment, escaped echoes, no raw getParam |
| `unit/messaging/live-publisher.php` | the nginx channel pattern matches LiveChannel |
| `unit/messaging/messages-controller.php` | no raw getParam, InboxQuery only reads, no getInstance |
| `unit/messaging/messages-views.php` | no HTML comment, no bare echo, no jQuery, no English fallback |
| `unit/rules/admin-component-rules.php` | admin templates use the shared tabs, dialogs, pills, tables and callouts |
| `unit/rules/admin-form-primitives-guard.php` | the admin theme does not redefine the form helpers or bring back Bootstrap tabs |
| `unit/rules/admin-template-rules.php` | every admin screen has its body and heading, and no widget-box or old margins |
| `unit/rules/api-contract.php` | the REST API surface plugins use, against tests/fixtures |
| `unit/rules/class-layout.php` | every namespace has a PSR-4 line, and each class loads from its path |
| `unit/rules/classes-folder-map.php` | every class folder has a line in the architecture page's folder map |
| `unit/rules/classmap-current.php` | every class is in Composer's class map |
| `unit/rules/controller-method-size.php` | controller methods over 100 lines (may only shrink) |
| `unit/rules/core-no-api-import.php` | core never names mindstellar\api |
| `unit/rules/db-errors-not-swallowed.php` | catches that hide a database error (may only shrink) |
| `unit/rules/demo-guard-reachable.php` | every controller that calls refuseOnDemo() has it |
| `unit/rules/escaping-central.php` | htmlspecialchars() and strip_tags() only in Escape and Sanitize |
| `unit/rules/admin-help-docs.php` | every docs link on an admin screen goes to a docs/site page and a real heading |
| `unit/rules/finder-help-links.php` | every finder help topic points at a docs/site page and a real heading |
| `unit/rules/front-forms-keep-language.php` | core forms to index.php print the lang field; no home link uses `osc_base_url()` |
| `unit/rules/hook-contract.php` | hook names and their arguments; no name is both an action and a filter |
| `unit/rules/image-no-shim-callers.php` | the old ImageProcessing and ImageResizer have no callers |
| `unit/rules/no-core-fakes.php` | tests that fake a core function or class (may only shrink) |
| `unit/rules/no-locale-cookie-writes.php` | core never names the `oc_userLocale` cookie |
| `unit/rules/no-raw-table-access.php` | table SQL only in models, stores and queries |
| `unit/rules/project-links.php` | project web addresses only in ProjectLinks |
| `unit/rules/query-store-layering.php` | queries only read, and stores do not use queries |
| `unit/rules/search-exports-contract.php` | the order of the search helpers and hooks themes use |
| `unit/rules/services-no-request-state.php` | services, policies, stores and queries never read the request, the session or who is signed in |
| `unit/rules/strict-types.php` | files still without declare(strict_types=1) (may only shrink) |
| `unit/search/facet-migration.php` | the facet migration queues its job through JobQueue::ensure() |
| `unit/upgrade/upgrade-update-from.php` | the release build writes the "Update from" line the updater reads |
| `unit/upgrade/upgrade-db-own-request.php` | the update that replaces the files leaves the database step to a new request or process |
| `unit/upgrade/upgrade-payload-contract.php` | the upgrade screen reads only keys upgradeDB() returns; routes are rebuilt after the migrations |
| `unit/user/account-views.php` | no HTML comment in a partial; every .oe-* class styled and documented; "You are writing as" in one file |
| `unit/user/address-format.php` | the address data keeps its Google credit and CC BY 4.0 line |
| `unit/user/admin-account-form.php` | declared account views have no hand-written form or token, and the controller reads no declared field |
| `unit/user/admin-ban-rule-form.php` | the same for the ban rule form |
| `unit/user/personal-data-map.php` | every table that names a person is in the erase map, and every mapped table exists |

## Admin and form screens

Tests for the admin and public form screens added in the UI polish work:

| Test | Checks |
|---|---|
| `unit/admin/admin-form-labels.php` | form rows tie labels to controls; select-all boxes and the photo uploader are named |
| `unit/admin/admin-mode-wording.php` | "products" in shop mode; goods-only settings hidden in classifieds |
| `unit/billing/admin-orders-to-ship.php` | the to-ship count and its cache |
| `unit/billing/admin-package-form-keep.php`, `unit/user/admin-user-create-refused.php`, `unit/content/menu-items-errors.php` | a refused save keeps what was typed and names the field |
| `unit/admin/admin-login-page.php`, `unit/admin/admin-cleanup-page.php`, `unit/admin/admin-version-page.php`, `unit/mail/admin-email-labels.php`, `unit/admin/admin-captcha-help.php` | single admin screens: phone fit, headings, labels, help text |
| `unit/billing/billing-order-list.php`, `unit/billing/billing-shop-credits.php` | the shared order list; credits hidden in a shop |
| `unit/form/item-form-sections.php` | the product form's sections and their show/hide script |
| `unit/listing/listing-admin-errors.php`, `models/listing/listing-store-address.php` | listing save errors; the store address fallback |
| `unit/core/public-form-errors.php`, `unit/core/gui-markup-helpers.php`, `unit/core/flash-dismiss.php` | inline field errors, markup helpers, flash dismiss |
| `models/user/public-form-flows.php` | public forms keep what was typed and always answer |
| `unit/rules/admin-ui-single-copy.php` | page heads and panels come from the one copy in hAdminUi.php |

## Browser tests

The `*-ui.php` tests drive a real browser.

- They need Chrome or Chromium (`CHROME` picks one), and `npm ci` for `puppeteer-core`.
  `test_browser()` and `test_puppeteer()` in `lib/harness.php` find them; a `*.test.mjs` uses
  `launchChrome()` in `lib/chrome.mjs`.
- A PHP test keeps one Chrome open for all its page runs: `chrome_session_run()` and
  `chrome_session_dump()` in `lib/chrome-session.php`. Each run gets a fresh browser context.
- Locally a missing browser skips the test. With `CI` set, it fails instead.
- A test that checks nothing fails, unless a unit test prints `SKIP  <why>`. A local server that does not start fails too.
- Timing tests are listed in `RUN_ALONE` in `run-unit.php`. They run last, one at a time.
- The Forms screen tests share one page: `lib/forms-browser.php` renders it, and
  `lib/forms-page-file.php` writes it to a file for the `forms-*.test.mjs` tests.

## Pinned lists

These tests compare the code with a list kept in `tests/fixtures/`. When you change a
hook, an API route or a public method on purpose, run the test with `--write`, read the
diff and commit the new list with your change:

| Test | Pins |
|---|---|
| `unit/rules/hook-contract.php` | hook names and their arguments |
| `unit/rules/api-contract.php` | the REST API surface plugins use |
| `unit/api/api-openapi-compat.php` | the published OpenAPI document |
| `unit/rules/search-exports-contract.php` | the search helpers themes call |
| `unit/rules/strict-types.php` | files still without `declare(strict_types=1)` (may only shrink) |
| `unit/rules/controller-method-size.php` | controller methods over 100 lines (may only shrink) |
| `unit/rules/db-errors-not-swallowed.php` | catches that hide a database error, per file (may only shrink) |
| `unit/rules/no-core-fakes.php` | tests that fake a core function or class, per file (may only shrink) |
| `unit/rules/classes-folder-map.php` | every class folder has a line in the architecture page's folder map |

`unit/rules/dao-surface.php` keeps its list in the test: the public methods of the DAO base
class, which plugin models inherit. Change it there by hand.

## What else CI checks

Run these before you push. Each one fails CI when it is out of date.

| Command | When |
|---|---|
| `composer cs:install` once, then `composer lint` | any PHP change (format, PHP 8.2 floor, PHPStan) |
| `composer lint:install` once | before the first `composer lint` |
| `npm run i18n` | a new or changed translatable string |
| `php tools/gen-hooks-doc.php` | a new or changed hook |
| `php tools/gen-helpers-doc.php` | a new, changed or deprecated `osc_*` helper |
| `php tools/gen-openapi.php` and `php tools/gen-api-doc.php` | a REST API route change |
| `npm run build` | a change to SCSS or admin JS (built files are not committed) |
| `composer dump-autoload` | a new class without a namespace (local only; not committed) |

Another CI job compares the upgrade migrations with `struct.sql`. They fail with a message that names the fix.
