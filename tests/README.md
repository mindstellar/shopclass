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

`OSC_TEST_SITE_MODE=shop` runs the database tests with the site in shop mode, as CI does in a
second run. A test whose checks hold in one mode only calls `scratchdb_pin_site_mode()`.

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

CI runs every test the runners find. A new test needs no workflow change.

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
The architecture page lists them. Use `harness_code_only()` so comments do not count. To test what
code does, run it. When you must read source, check one line or one method, not the
text between two `case` labels: a harmless move then breaks the test.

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
- Locally a missing browser skips the test. With `CI` set, it fails instead.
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
