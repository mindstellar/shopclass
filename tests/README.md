# Tests

Shopclass tests are plain PHP scripts. There is no PHPUnit. Each file runs on its own
and prints `PASS` or `FAIL` per check, then a `RESULT:` line.

## Run them

First run: `composer install && npm ci && npm run build`.

```bash
npm run test:db                  # once: a throwaway MySQL on 127.0.0.1:33061 (Docker)
composer test                    # every tests/*.php, 4 at a time (php tests/run-unit.php -j N)
composer test:models             # every tests/models/*.php in one shared database
php tests/<name>.php             # one test
php tests/models/<name>.php      # one database test, in a fresh database of its own
php tests/run-models.php <name>  # one database test, the way the suite runs it
```

Both suites need the server from `npm run test:db`, or another MySQL or MariaDB: the
model tests, and the unit tests that make a scratch database of their own.
Point them at it with `DRIFT_DB_HOST`, `DRIFT_DB_PORT`, `DRIFT_DB_USER` and
`DRIFT_DB_PASS` (default `127.0.0.1:33061`, `root`/`root`). Each test creates its own
database and drops it when it ends.

`OSC_TEST_SITE_MODE=shop` runs the database tests with the site in shop mode, as CI does in a
second run. A test whose checks hold in one mode only calls `scratchdb_pin_site_mode()`.

## Two kinds of test

| Kind | Where | Database | Use it for |
|---|---|---|---|
| Unit | `tests/*.php` | none, or its own scratch one | a class, a helper, a page's output, a source rule |
| Model | `tests/models/*.php` | the shared suite database | anything that reads or writes tables |

CI runs every file `run-unit.php` finds and every file in `tests/models/`. A new test
needs no workflow change.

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
 * DB-free.  Usage: php tests/<name>.php
 */

define('ABS_PATH', dirname(__DIR__) . '/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';

harness_section('What the next checks are about');
pin('normalize trims and upper-cases', 'EUR', CurrencyCode::normalize(' eur '));
check('lower case is not valid as stored', !CurrencyCode::valid('usd'));

exit(harness_result());
```

- `pin($label, $expected, $actual)` passes when the two are identical (`===`).
- `check($label, $ok, $detail)` passes when `$ok` is true.
- `harness_section($title)` groups the output.
- `harness_result()` prints the totals and returns the exit code.
- `harness_query_count($fn)` counts the queries `$fn` sends. Use it to pin a query budget.

The docblock at the top is required. `php tests/run-unit.php --check` fails a file
without one, and CI runs that check.

A model test starts like this and seeds its own rows:

```php
require_once __DIR__ . '/../lib/scratchdb.php';
require_once __DIR__ . '/../lib/harness.php';

$admin = scratchdb_session('osc_models_<name>');
$user  = seed_user($admin, 'sue', 'sue@example.test');
// ... checks ...

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
```

The `seed_*()` helpers in `tests/lib/scratchdb.php` write rows directly. `tests/lib/`
also holds stubs and test doubles (`stubs.php`, `api-doubles.php`, `test-clock.php`).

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
| `admin-form-labels.php` | form rows tie labels to controls; select-all boxes and the photo uploader are named |
| `admin-mode-wording.php` | "products" in shop mode; goods-only settings hidden in classifieds |
| `admin-orders-to-ship.php` | the to-ship count and its cache |
| `admin-package-form-keep.php`, `admin-user-create-refused.php`, `menu-items-errors.php` | a refused save keeps what was typed and names the field |
| `admin-login-page.php`, `admin-cleanup-page.php`, `admin-version-page.php`, `admin-email-labels.php`, `admin-captcha-help.php` | single admin screens: phone fit, headings, labels, help text |
| `billing-order-list.php`, `billing-shop-credits.php` | the shared order list; credits hidden in a shop |
| `item-form-sections.php` | the product form's sections and their show/hide script |
| `listing-admin-errors.php`, `models/listing-store-address.php` | listing save errors; the store address fallback |
| `public-form-errors.php`, `gui-markup-helpers.php`, `flash-dismiss.php` | inline field errors, markup helpers, flash dismiss |
| `models/public-form-flows.php` | public forms keep what was typed and always answer |
| `admin-ui-single-copy.php` | page heads and panels come from the one copy in hAdminUi.php |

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
| `hook-contract.php` | hook names and their arguments |
| `api-contract.php` | the REST API surface plugins use |
| `api-openapi-compat.php` | the published OpenAPI document |
| `search-exports-contract.php` | the search helpers themes call |
| `strict-types.php` | files still without `declare(strict_types=1)` (may only shrink) |
| `controller-method-size.php` | controller methods over 100 lines (may only shrink) |
| `db-errors-not-swallowed.php` | catches that hide a database error, per file (may only shrink) |
| `classes-folder-map.php` | every class folder has a line in the architecture page's folder map |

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
