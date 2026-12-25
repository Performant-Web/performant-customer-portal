# Release read of v0.1

Commit read: `19419f2` (main). Issue: #122. Read against `SPEC.md` §6, §7, §12, §13 and §14.

This file records facts only. "Proof" is the test that covers a line (named in SPEC §12; the files exist under `tests/`) or what was seen by hand. A test name here means the file is present and `bin/check --gate` ran it; it does not mean the test body was re-read line by line.

## What was read

- `uninstall.php`, the main file, and every file in `src/` were searched for every request input (`$_POST`, `$_GET`, `$_REQUEST`), every capability and nonce check, every route/hook registration, and every SQL call.
- The handlers were read in full: `Account\SiteForms`, `Admin\Screen`, `Admin\OrderScreen`, `Checkout\SiteChoice`, `SiteRepository::remove`, `SiteRepository::owners`.
- Not read line by line: `Cli.php`, `Privacy.php` (SQL calls only), `Status.php`, `Jobs/`, `Core/`, `Checkout/BlockIntegration.php`, `Checkout/BlockScripts.php`, `Emails/EmailLine.php`, `OrderLinkUpkeep.php`, the JS and the templates other than the table markup.

## Security look

| Surface | Capability / nonce | Input | SQL | Result |
| --- | --- | --- | --- | --- |
| `Account\SiteForms` (save, archive, restore, remove) | logged-in user, enabled for user, own endpoint; nonce checked in `process()` before any action | action from an allow-list; id by `absint`; every lookup is `find_for_customer( id, customer )` | prepared | no finding |
| `Admin\Screen` (settings, repair, cancel) | `manage_woocommerce` and nonce; 403 otherwise; render checks the capability | settings through `Settings::sanitize`; slug checked against WooCommerce endpoints | none direct | no finding |
| `Admin\OrderScreen::save` | nonce and `edit_shop_orders`; the chosen id must belong to the order's customer | `absint` | via `OrderLinks` | no finding (see "Noted, not changed") |
| `Checkout\SiteChoice` (classic) | WooCommerce's checkout nonce | `absint`, checked for owner and active state, re-read at write time | prepared | no finding |
| `SiteRepository` and `OrderLinks` | n/a | ids are integers | every query with a variable goes through `$wpdb->prepare()`; the three without it (`owners`, counts) use only integers or no variable | no finding |
| REST routes, AJAX handlers | none registered by the plugin | | | none to review |
| WP-CLI (`performant-portal sites`, `status`, `repair`) | runs as the shell user | | | `Cli.php` not read in full |
| Multisite | `LifecycleMultisiteTest`, `MultisiteTest` | | | present; not re-read |

A search of `src/` and the main file finds no call to `wp_insert_user`, `wp_set_password`, `add_role`, `wp_signon`, `wp_remote_*`, `wp_mail` or `curl_*`.

## "Must never" (SPEC §6)

| # | Line | Proof |
| --- | --- | --- |
| 1 | One customer's data for another | `AccessMatrixTest`, `tests/e2e/access.spec.ts`; read: every lookup by id carries `customer_id` (`SiteRepository` lines for `find_for_customer`, `archive/restore`, `remove`) |
| 2 | Page cache keeps a portal page | `Http\NoCacheTest`, `cache.spec.ts` (not re-run by hand) |
| 3 | Replace or restyle My Account | `my-account.spec.ts`; seen by hand: Orders tab at 390 px shows one added "Job site" row per order and nothing else changed |
| 4 | Logins, passwords, accounts | `NoAccountHandlingTest`, `fresh-install.spec.ts`; the search above finds no such call |
| 5 | Change an order's addresses, items, totals | `SiteChoiceTest`; read: `SiteChoice::write` and `OrderScreen::apply` only write the link table and an order note |
| 6 | Off site or own email | `EmailLineTest`; the search above finds no outbound call. During fixture seeding WooCommerce itself tried to send its order emails (`sendmail: not found`, 18 times); none came from this plugin |
| 7 | Unbounded work | `LargeFixtureTest`; read: lists use `LIMIT`/`PER_PAGE`, `RepairJob` batches of 200 |

## Parity table (SPEC §12), v0.1 rows

| Row | Proof |
| --- | --- |
| P1, Must never 1 | `AccessMatrixTest`; `access.spec.ts` |
| P2, F3 | `SiteChoiceTest`, `ClassicFieldTest`, `BlockIntegrationTest`; `checkout-classic.spec.ts`, `checkout-block.spec.ts`. Checkout not used by hand in this read |
| P3, Must never 2 | `NoCacheTest`; `cache.spec.ts` |
| P4, Must never 3 | `my-account.spec.ts`; `OrderDisplayTest` |
| P5 | `fresh-install.spec.ts`; the org suite |
| P6, F6 | `StatusTest`, `ScreenTest`, `CliTest`; `screen.spec.ts`. Seen: the status line, the settings and the diagnostics block render (no customer data in the block's first lines) |
| Must never 4 | `NoAccountHandlingTest`; the search above |
| Must never 5 | `SiteChoiceTest` |
| Must never 1 (APIs) | `ApiTest` |
| Must never 6 | `EmailLineTest`; the search above |
| Must never 7 | `LargeFixtureTest` (nightly) |
| F1 | `SiteRepositoryTest`, `SiteValidatorTest`, `SiteFormsTest`; `job-sites.spec.ts`, `a11y.spec.ts`. Seen by hand: add with errors, add, the job site page |
| F2 | `OrderLinksTest`, `OrderLinksReadTest`, `SiteOrdersPageTest`; `job-site-orders.spec.ts`. Seen by hand: the Orders column and the job site page's orders |
| F4 | `OrderScreenTest`, `OrderListColumnTest`. Not seen by hand (see below) |
| F5 | `EmailLineTest`. Not seen by hand |
| F6 | `CliTest`, `RepairJobTest`; `screen.spec.ts`, `permissions.spec.ts` |
| F7 | `PrivacyTest`. Not seen by hand |
| §14 | `LifecycleTest`, `LifecycleMultisiteTest`. Seen by hand: uninstall (below) |

## Used by hand

Dev site, WooCommerce 11.4.1, WordPress 7.2, PHP 8.3, block theme Twenty Twenty-Five, HPOS orders. Data: the portal fixture (`tests/fixtures/portal/seed.php`): alice with three job sites and seven orders. Browser: chrome-devtools. No Playwright script was written; every step below was done by clicking and reading the page. Screenshots were taken and looked at, and were not kept. The one console error on each page was `ERR_NAME_NOT_RESOLVED` (the admin-bar avatar, as expected).

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate | the plugin was already active; the "Customer Portal" screen is under WooCommerce | not opened |
| Job sites list (alice) | table with name, reference, address, orders, open, last order, and View/Edit/Archive. "Add a job site" and "Archived job sites (1)" sit side by side with no space or button styling, so they read as one line | cards. **The job site name is missing from each card** (#123). The Orders tab at 390 px has the same gap for the order number, which is WooCommerce's own table in this theme |
| Add a job site, with errors | not done | name with quote, ampersand and emoji kept; "Choose a state or county." shown under State in red; fields kept. No error summary at the top of the form |
| Add a job site, saved | not done | name `Bob's "Yard" & Co` and the emoji shown correctly escaped on the job site page; "Job site saved." notice; address, Active, Edit/Archive/Remove, and "No orders for this job site yet" shown. The Archive and Remove buttons are small unstyled browser buttons |
| Job site page with orders | not done | "can't be removed" text for a site with orders; orders as cards without the order number (#123) |
| Orders tab column | not done | "Job site" row on each card; "—" for unlinked orders |
| Edit, archive, restore, remove | not done by hand | not done by hand |
| Checkout, classic and block | not done | not done |
| Order screen meta box | the order edit page was opened as an administrator; the job site control was not found in the first screen and was not looked for further | not done |
| Admin Orders list column | not done | not done |
| Customer Portal screen | settings, status line ("7 job sites saved by 3 customers. 6 orders are filed under a job site."), repair button and diagnostics shown; nothing cut off, nothing moving | not opened |
| Order emails, privacy export and erase | not done | not done |
| Deactivate | done through WP-CLI | |
| Uninstall | `wp plugin uninstall … --skip-delete` removed both tables and every option of ours. The only `perfportal_` option left was `perfportal_lab_fixture`, which the fixture seed script creates, not the plugin | |

## Found

- #123: job site name (and order number) missing in the tables at 390 px.
- Not filed, small: the two links above the list have no spacing at 1280 px and 390 px; the form has no error summary. Both are theme-dependent and were seen in one theme only.

## Noted, not changed

- `Admin\OrderScreen::apply` accepts any job site of the order's customer, archived ones included. SPEC F4 says "offers" active job sites; the code that draws the select was not compared with the accepted values.

## Not checked

- Checkout (classic and block) by hand, the admin order meta box, the admin Orders list, emails, privacy tools, edit/archive/restore/remove by hand, the 200-job-site and 2,000-order cases, multisite by hand, the other themes of §11, and the full read of the files listed under "Not read line by line".
- The Playwright specs were not re-run by this read; `bin/check --gate` is the run recorded in the pull request.
