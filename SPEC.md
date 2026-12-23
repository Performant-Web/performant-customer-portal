# SPEC: Performant Customer Portal for WooCommerce

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-customer-portal-for-woocommerce` (not yet checked; the shorter `performant-customer-portal` was free on WordPress.org when checked 2026-12-06; recheck before submission). The repository is `performant-customer-portal` |
| Status | draft |
| Category | store-operations |
| Last updated | 2026-12-19 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce: the current release and the one before it (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-customer-portal.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfportal_` (options, hooks, tables); REST namespace `performant-portal/v1` (reserved: v0.1 registers no route of its own); Store API extension namespace `performant-portal`; PHP namespace `Performant\CustomerPortal`; CLI `wp performant-portal` |

## 1. One-liner

Customers save their job sites, choose one at checkout, and see each job's orders together in My Account. Block and classic checkout.

(133 characters.)

## 2. The problem and who has it

A trade customer (a contractor, an installer, a property manager) buys from the same store for many jobs at once. WooCommerce gives each customer one shipping address and one list of orders ([The My account page](https://woocommerce.com/document/the-my-account-page/)), so every order goes to a retyped address and the order history is one long list: "which orders were for the Smith job?" means opening them one by one. The store sees the same mess on its side when the customer phones.

This plugin adds **job sites** to WooCommerce's own My Account area: a customer saves each job site once (a name, their own job reference, the delivery address), picks it at checkout, and finds each job's orders on one page. Nothing else about WooCommerce's accounts changes: no new login, no new kind of account.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Trade customer | Order for several jobs without retyping addresses, and find a job's orders later | Picks the job site at checkout and the delivery address fills in; My Account → Job sites shows each job's orders with their status |
| Store owner or shop manager | Know which job an order is for, and answer "where's my order for the Smith job?" | The job site shows on the order screen and in the Orders list; they can set or change it on an order |
| Store owner | Add it without risk to customers' privacy or the store's speed | No customer ever sees another's data; no page cache keeps a portal page; no extra work on other pages; nothing to set up |

## 3. Evidence: the pains we fix

From 53 one- and two-star reviews of the category's top plugins, keyword-tagged, 17% from the last 24 months (factory research, 2026-12-06), the plugin pages and public vulnerability records read on 2026-12-19 (§16).

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A customer portal showed or changed **another customer's addresses**. WP Customer Area before 8.2.1: "any user can retrieve other users' account addresses" (CVE-2023-6824) and edit them (CVE-2023-6741); both fixed in 8.2.1 | [CVE-2023-6824](https://www.rapid7.com/db/vulnerabilities/customer-area-plugin-cve-2023-6824/), [CVE-2023-6741](https://www.rapid7.com/db/vulnerabilities/customer-area-plugin-cve-2023-6741/) | Every read and write of a job site is scoped to the logged-in customer in the same database query; the access matrix in §12 tests every route as a logged-out visitor, another customer and a shop manager (Must never 1) |
| P2 | Saved-address plugins don't work with the **Checkout block**. Address Book for WooCommerce: "does not currently work with the WooCommerce Block Checkout" (FAQ: "Not yet"); Purchase Orders for WooCommerce: not yet compatible with checkout blocks | [Address Book for WooCommerce](https://wordpress.org/plugins/woo-address-book/), [Purchase Orders for WooCommerce](https://ro.wordpress.org/plugins/purchase-orders-for-woocommerce/) | Both the Checkout block and the classic checkout in v0.1 (F3) |
| P3 | Account pages served from a **page cache** show the wrong person's page; WooCommerce's own guidance says My Account pages "need to stay dynamic" and blames a password-reset loop on a cached My Account page | [How to configure caching plugins for WooCommerce](https://developer.woocommerce.com/docs/best-practices/performance/configuring-caching-plugins) | Every response that contains a job site is sent with WordPress's no-cache headers and marked `DONOTCACHEPAGE`; a deliberately naive page-cache stand-in in the lab proves it (Must never 2) |
| P4 | Crash, performance and "broken My Account" reports are 42% of the category's low-star reviews: "‘My Account’ page is broken", "Free Version no good" | [review](https://wordpress.org/support/topic/my-account-page-is-broken-2/), [review](https://wordpress.org/support/topic/free-version-no-good-2/) | We add one menu item, one endpoint, one column and one line to My Account and change nothing else (Must never 3); no script or style on My Account pages; +0 queries on other pages |
| P5 | Billing and licensing complaints are 43% of low-star reviews: "Pay or be trash", "Pure junk" | [review](https://wordpress.org/support/topic/pay-or-be-trash/), [review](https://wordpress.org/support/topic/pure-junk/) | No account, card or key of ours; the whole job is in this plugin (STANDARDS N6, N11) |
| P6 | Support complaints are 49% of low-star reviews: "Atención al cliente nefasta…", "Its ok but…" | [review](https://wordpress.org/support/topic/atencion-al-cliente-nefasta/), [review](https://wordpress.org/support/topic/its-ok-but-7/) | A status header that names each problem with its fix, and Copy diagnostics for the forum (F6) |

The review links come from the factory research of 2026-12-06 and were not re-read on 2026-12-19; they are cited by title only.

## 4. Competitors and our angle

Figures read on wordpress.org on the dates in §16. "Page copy" means the page as served on the date given.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [StoreCustomizer](https://wordpress.org/plugins/woocustomizer/) (version 2.6.6) | 20,000+ | 2026-10-14 (API, 12-06); "2 months ago" on the page copy of 2026-12-14 | 4.8/5 (127: 117, 5, 0, 0, 5) | Restyles every WooCommerce page; renames My Account tabs for free | Adding My Account tabs is in its Pro version; nothing about addresses or grouping orders |
| [WP Customer Area](https://wordpress.org/plugins/customer-area/) (8.4.8) | 10,000+ | 2026-12-03 (API, 12-06); "2 weeks ago" on 2026-12-19 | 4.0/5 (89: 59, 5, 7, 5, 13) | Private pages and files per user, in its own customer area | Its own area beside WooCommerce, not in My Account; "Projects" and "Advanced ownership" are paid extensions; the two address CVEs in P1 (fixed in 8.2.1) |
| [JS Help Desk](https://wordpress.org/plugins/js-support-ticket) (5.1.1) | 7,000+ | 2026-12-03 (API, 12-06); "1 week ago" on 2026-12-19 | 3.8/5 (the page says 74 reviews; its stars add to 73: 45, 3, 4, 4, 17) | A ticket portal with shortcodes and blocks; WordPress privacy export and erase | A help desk, not an order portal: WooCommerce orders in tickets are in its paid Commerce pack |
| [SysBasics Customize My Account for WooCommerce](https://wordpress.org/plugins/customize-my-account-for-woocommerce/) (4.5.0) | 7,000+ | 2026-07-14 (API, 12-06); "4 months ago" on the page copy of 2026-10-31 | 4.2/5 (33: 25, 0, 1, 2, 5) | The closest My Account plugin: custom endpoints, reordering, a spending dashboard, shipment tracking links, role-based visibility | Restyles My Account on activation; nothing about job sites or grouping orders; unlimited endpoints, AJAX navigation and order-column changes are Pro |
| [Address Book for WooCommerce](https://wordpress.org/plugins/woo-address-book/) (3.1.1) | 3,000+ | "7 months ago" on the page copy of 2026-12-09 | 4.9/5 (23: 21, 2, 0, 0, 0) | The closest to our job: several saved addresses with nicknames, chosen at checkout; HPOS declared | Classic checkout only; no grouping of orders; back-office management is Pro |
| [Address Book & Multiple Shipping for WooCommerce](https://wordpress.org/plugins/themehigh-multiple-addresses/) (2.3.2) | 1,000+ | "3 months ago" on the page copy of 2026-12-14 | 4.8/5 (20: 19, 0, 0, 0, 1) | Saved billing and shipping addresses; ship one order to two addresses | Adding addresses from My Account is Pro; block checkout not mentioned |

**Our angle in one sentence:** saved job sites that work in both checkouts and group the order history by job, inside WooCommerce's own My Account, with every route tested so that no customer ever sees another's data.

The catalog's three most-installed plugins (StoreCustomizer, WP Customer Area, JS Help Desk) sit near this job, not on it. The closest free plugin to the job is **Address Book for WooCommerce**; the closest My Account plugin is **SysBasics Customize My Account**. Both are in the parity table.

**Parity with the closest competitors' free versions** (Address Book for WooCommerce, page copy of 2026-12-09; SysBasics Customize My Account, page copy of 2026-10-31; descriptions only, neither plugin was installed).

| Their free version | Ours | Where |
| --- | --- | --- |
| *Address Book:* several saved shipping addresses, chosen at checkout | v0.1: job sites, chosen at checkout, filling the delivery address | F1, F3 |
| *Address Book:* several saved billing addresses | not doing: a job site is a delivery place; the customer's billing address stays their own | — |
| *Address Book:* add and edit addresses in My Account | v0.1 | F1 |
| *Address Book:* save a new address during checkout | later | §7 |
| *Address Book:* nicknames for addresses at checkout | v0.1: the job site's name and the customer's reference are what the checkout shows | F1, F3 |
| *Address Book:* "Add New Address" as the default selection | v0.1 in our form: "No job site" is the default, so nothing changes until the customer chooses | F3 |
| *Address Book:* limit the number of addresses per user | v0.1 as a fixed cap of 200 per customer, raised by a filter, not a setting | §9 |
| *Address Book:* switch the billing and shipping books on or off | v0.1: "Offer job sites at checkout" on our screen | F6 |
| *Address Book:* import and export of saved addresses | later | §7 |
| *Address Book:* HPOS declared | v0.1 | §11 |
| *Address Book:* classic checkout only | v0.1 supports the classic checkout **and** the Checkout block | F3 |
| *SysBasics:* custom endpoints with shortcode or HTML content, links, groups, separators, rename and reorder menu items, auto-detection of other plugins' endpoints | not doing: we add one endpoint and leave the rest of My Account to the theme and to My Account editors | Must never 3 |
| *SysBasics:* live customizer, navigation styles, dashboard widgets, a design upgrade on activation | not doing: My Account keeps the theme's look; we use WooCommerce's own markup | Must never 3 |
| *SysBasics:* spending dashboard (total spent, orders, average, 12-month chart) | later, as spending per job site | §7 |
| *SysBasics:* shipment tracking numbers and links | not doing: a tracking plugin's job; the job site page shows WooCommerce's order status, and the order's own page shows what tracking plugins add there | §7 |
| *SysBasics:* Google social login, avatar upload, header account widget | not doing: no login or profile features (Must never 4) | — |
| *SysBasics:* role-based visibility of menu items | v0.1 as a filter that decides which users get job sites; no setting | §9 |
| *SysBasics:* card layouts and status filters for the Orders and Downloads tabs | not doing: WooCommerce's own Orders tab stays; we add one column | F2 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Customer Portal |
| Tags (up to 5) | customer portal, job site, b2b, my account, woocommerce |
| Other phrases for the readme | job sites for contractors; orders by project; saved delivery addresses; address book for block checkout; trade account portal |

How these were chosen: the catalog row's name and the factory research's seed searches (`woocommerce b2b portal`, `contractor ordering portal`, `woocommerce customer portal`, `order status by project`); `woocommerce` names the product we work with (NAMING rule 4). Volumes were not measured (METHOD.md, known limits).

## 6. Must never

On top of STANDARDS §1. Checked against §4: none of these leaves the product below the category's free norm. Rule 5 means the delivery address is filled in the shopper's browser, as the address-book plugins do, and never written by the server.

1. **Show or change one customer's data for another, by any route.** A job site, its address, its orders and the job site of an order are shown only to the customer who owns them, and changed only by that customer or by shop staff on the order screen. Every route in §13's table checks ownership as that table says; the customer is always the logged-in user from the session, never an id taken from the request. A missing job site and another customer's job site get the same answer. Tested for a logged-out visitor, another customer and a shop manager on every route (§12, the access matrix).
2. **Let a page cache keep a portal page.** `Http\NoCache` runs on `template_redirect`, before any output and before we know what the page will contain, for every logged-in user the `perfportal_enabled_for_user` filter allows, on: our Job sites endpoint, WooCommerce's Orders and view-order endpoints, and the checkout page when "Offer job sites at checkout" is on. Each such response is sent with WordPress's no-cache headers (`nocache_headers()`: `Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private`) and defines `DONOTCACHEPAGE`. A logged-out visitor's page carries no job site data at all.
3. **Replace or restyle My Account.** We add one menu item and its endpoint, one column in the Orders tab and one line on an order's page. No other menu item, template, style or default changes; deactivating the plugin leaves My Account exactly as WooCommerce draws it.
4. **Handle logins, passwords or accounts.** No new user, role, login form, password field or account type. Job sites belong to WooCommerce's own logged-in customers.
5. **Change an order's addresses, items, prices, taxes or totals.** Choosing a job site fills the delivery address in the shopper's browser; the shopper can change any field before placing the order. The server stores only the link between the order and the job site.
6. **Send anything off the site, or send email of our own.** No outbound request at all; the only email change is the optional job site line in WooCommerce's own order emails (F5, off by default).
7. **Do unbounded work** (STANDARDS N8). Every list is paginated (20 per page); job sites have caps (§9); the only background work is the link repair (F6), in batches.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Job sites in My Account: add, edit, archive, restore, remove (when it has no orders) | yes, up to 200 per customer |
| Orders grouped by job site, with status, open-order count and last order date | yes |
| Choosing a job site at checkout, filling the delivery address; classic checkout and the Checkout block | yes |
| The job site on the admin order screen (set or change it) and in the admin Orders list | yes |
| The job site line in WooCommerce's order emails | yes, when the owner switches it on |
| Privacy exporter and eraser; suggested privacy-policy text | yes |
| Status header, settings, WP-CLI, Copy diagnostics, Site Health info | yes |

The plugin does the whole job-site job for one store, and all of it is free: no account, no card, no key of ours.

**Not doing (v1), and why:**
- **Documents per job** (invoices, delivery notes, spec sheets). Private files need storage and download links of their own, with their own access rules; v0.1 stores and serves no files. WooCommerce's downloadable products and invoice plugins already attach documents to orders, and the order's own page shows them.
- **Several users sharing one company's job sites.** WooCommerce has one customer per order and no company model; sharing needs a permission model of its own. In v0.1 each job site has exactly one owner.
- **Changing the job site of a past order from My Account.** Customers choose at checkout; shop staff can change it on the order screen (F4). Older orders show "—" in the Job site column and stay in the Orders tab.
- **Delivery dates, delivery slots and shipment tracking.** The job site page shows WooCommerce's order status; tracking numbers are a tracking plugin's job.
- **Spending totals per job site, saving a new job site during checkout, import and export of job sites, shop staff editing a customer's job sites, a filter by job site in the admin Orders list:** each is "later" in §4 or here; added from support requests.
- **Billing addresses per job site, and one order shipped to several job sites:** a job site is one delivery place per order.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\CustomerPortal`, under `src/`; scripts under `assets/`; templates under `templates/`), what starts it, its empty and error states, and what it leaves out. Capability for our admin screen and settings: `manage_woocommerce`; for the order screen: WooCommerce's own `edit_shop_orders`. v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle` (both tables), `SiteRepository`, `SiteValidator`, `Account\Endpoint`, `Account\SitesPage`, `Account\SiteForms`, `Http\NoCache`, the screen's shell with status lines 1 to 3 (F6), and the portal lab with the access matrix for F1 (§12). Milestone 2: `OrderLinks`, `Checkout\SiteChoice` and `Checkout\ClassicField` (F3, classic), `Account\SiteOrdersPage` and `Account\OrderDisplay` (F2), `Privacy` (F7). Milestone 3: `Checkout\BlockIntegration` and `assets/js/checkout-block.js` (F3, block); §15 questions 2 and 3 are settled here. Milestone 4: `Admin\OrderScreen` (F4) and `Emails\EmailLine` (F5); §15 question 4. Milestone 5: `Jobs\RepairJob` (F6), `Cli`, Copy diagnostics, Site Health, the multisite suite (F6). §15 question 1 (hook names) is checked in each milestone for the hooks it uses.

**Words used below.**
- *The customer* is the logged-in WordPress user making the request, from the session (`get_current_user_id()`). A guest (user id 0) is never a customer here.
- *A job site* is one row of the `perfportal_sites` table, owned by exactly one customer (`customer_id`). Its *status* is `active` or `archived`.
- *A linked order* is an order with a row in `perfportal_order_sites` that names its job site. An order has at most one job site.
- *A portal page* is any response that contains a job site or a linked order's job site (§6, Must never 2).
- *Open orders* are orders whose WooCommerce status is `pending`, `on-hold` or `processing`. *Listed orders* are all statuses except `trash` and `checkout-draft`.
- *Shop staff* are users with WooCommerce's `edit_shop_orders` capability.

**F1 Job sites in My Account.** Code: `Account\Endpoint` (registers the endpoint and the menu item, routes requests, calls `Http\NoCache`), `Account\SitesPage` (the list and the forms, through templates), `Account\SiteForms` (the POST handler), `SiteRepository`, `SiteValidator`; templates `templates/myaccount/job-sites.php`, `job-site-form.php`. Started by the customer opening My Account → Job sites.

The endpoint is registered through WooCommerce's `woocommerce_get_query_vars` filter with the slug from the settings (default `job-sites`), and its menu item is added right after Orders through `woocommerce_account_menu_items`, labelled with the setting (default "Job sites"). WooCommerce shows its own login form to a logged-out visitor on every My Account address ([The My account page](https://woocommerce.com/document/the-my-account-page/)); our code prints nothing for one. The endpoint's value selects the view:

| Address under My Account | View |
| --- | --- |
| `job-sites/` | active job sites; `?view=archived` shows archived ones; `?sites-page=<n>` pages them |
| `job-sites/new/` | the add form |
| `job-sites/<id>/` | the job site page (F2) |
| `job-sites/<id>/edit/` | the edit form (active job sites only; an archived one shows its page with "Restore it to edit it.") |
| anything else | 404, "Page not found." with a link to the list |

*The list:* 20 job sites per page, by name A–Z (case-insensitive), columns: Job site (name, and the reference under it when set), Address (city, postcode), Orders (listed orders), Open (open orders), Last order (the newest listed order's date, in the site's date format, or "—"), and View, Edit and Archive (or Restore) links. Above it: "Add a job site" and, when any exist, "Archived job sites (<n>)". Under it: "Orders without a job site are in Orders." linked to the Orders tab.

*Fields* of the add and edit forms, using WooCommerce's form-row markup and the country locale WooCommerce gives for the chosen country (labels, which fields are required, the state list). The address fields are named with WooCommerce's `shipping_` prefix (`shipping_country`, `shipping_state`, …) and wrapped in WooCommerce's address classes, so WooCommerce's own `wc-country-select` and `wc-address-i18n` scripts (enqueued by us only if WooCommerce has not already done so on that page) switch the state list and required marks when the country changes; the server applies the same locale rules on save. No script or style of ours:

| Field | Column | Rules |
| --- | --- | --- |
| Job site name | `name` | required; 100 characters at most; not the same (ignoring case) as another active job site of this customer |
| Your reference (job or PO number) | `reference` | optional; 50 characters at most |
| Company | `company` | optional; 100 |
| Country / region | `country` | required; one of the store's shipping countries (`WC()->countries->get_shipping_countries()`) |
| Street address, line 1 and line 2 | `address_1`, `address_2` | line 1 required; 200 each |
| Town / city | `city` | required; 100 |
| State / county | `state` | as the country's locale says: required or not, and from its list when it has one |
| Postcode / ZIP | `postcode` | as the country's locale says; valid by `WC_Validation::is_postcode()`; stored formatted by `wc_format_postcode()` |

*Actions*, each a POST to the endpoint's own address with a nonce (action `perfportal_site`) and `perfportal_action` = `save`, `archive`, `restore` or `remove`, handled by `Account\SiteForms` on `template_redirect` before any output, then a redirect (post/redirect/get) with a WooCommerce notice:

| Action | Allowed when | Result and notice |
| --- | --- | --- |
| save (new) | under both caps (§9) | a new `active` job site; "Job site saved." → its page |
| save (existing) | the job site is the customer's and `active` | the fields change; "Job site saved." → its page |
| archive | the customer's, `active` | `archived`; no longer offered at checkout; "Job site archived. It won't be offered at checkout." |
| restore | the customer's, `archived`, and no active job site of theirs has the same name | `active`; "Job site restored." |
| remove | the customer's, and it has no link row of any status (a trashed order or an abandoned checkout draft counts) | the row is deleted; "Job site removed." → the list. The Remove button is shown only then; otherwise its place says "This job site has orders in the store's records, so it can't be removed. Archive it instead." |

Every action first loads the job site with `SiteRepository::find_for_customer( $id, <the customer> )` (for a new job site: the customer's count, for the cap). No row: the notice "Job site not found." and nothing changes. An action whose state already holds (archiving an archived job site, a double-submitted save) answers with its normal notice. The write itself is `… WHERE id = %d AND customer_id = %d`, and its affected-row count is never used to decide anything (MySQL counts changed rows, not matched rows, §9), except for `remove`: its `DELETE … WHERE id = %d AND customer_id = %d AND NOT EXISTS (SELECT 1 FROM {links} WHERE site_id = %d)` reports rows deleted exactly, and 0 means a link appeared since the page was drawn, answered with the "can't be removed" text above. A failed nonce: "This page has expired. Please try again." and nothing changes. A field error re-shows the form with the entered values and the error beside its field:

| Error | Text |
| --- | --- |
| no name | "Enter a name for the job site." |
| name used by another active job site | "You already have a job site called “<name>”." |
| too long | "<Field> can be at most <n> characters." |
| country missing or not shipped to | "Choose a country the store delivers to." |
| line 1 or city missing | "Enter the <field>." |
| state required and missing, or not in the country's list | "Choose a state or county." |
| postcode required and missing, or not valid | "Enter a valid postcode." |
| restoring a name now in use | "You already have an active job site called “<name>”. Rename one first." |

*States of the list:*

| State | Shown |
| --- | --- |
| no job sites | "You haven't added any job sites yet. Add one, then choose it at checkout to keep each job's orders together." and "Add a job site" |
| no archived job sites (`?view=archived`) | "No archived job sites." |
| the customer has 200 job sites | the Add button is replaced by "You've reached 200 job sites. Only job sites with no orders in the store's records can be removed." |
| the store has 100,000 job sites | checked only when a new job site is saved (one count query then, none on the list): the form shows "Job sites can't be added right now. Please contact the store." and nothing is added |
| our tables are missing | "Job sites aren't available right now. Please try again later." and nothing else of ours |
| the user is not allowed job sites (the `perfportal_enabled_for_user` filter returned false) | no menu item; the address answers 404; and, for that user, nothing of ours anywhere on the front end: no checkout choice (a posted value is ignored, as for a guest), no Orders column, no view-order line. For an order, the filter is asked about the order's customer (not the user sending an email or viewing the admin); when it refuses, no email for that order has the line, the store's included. Their data is kept; shop staff screens are unchanged |
| a job site that doesn't exist or isn't the customer's | HTTP 404, "Job site not found." and "Back to job sites"; the response is the same for both, apart from the nonce |

- [ ] Given alice with no job sites, when she opens My Account → Job sites, then the empty-state text and "Add a job site" are shown, the menu item sits right after Orders, and the response has `Cache-Control` containing `no-store` and `private`.
- [ ] Given alice adds "Smith residence", reference "J-104", 12 Oak St, Toronto, ON, M4C 1A1, CA, then the list shows one row with "Smith residence", "J-104", "Toronto, M4C 1A1", Orders 0, Open 0, Last order "—".
- [ ] Given alice already has an active "Smith Residence", when she saves another called "smith residence", then the form shows "You already have a job site called “smith residence”." and no row is added.
- [ ] Given country CA and no province, when she saves, then "Choose a state or county." is shown; given country GB and no county, the save succeeds (the locale doesn't require it).
- [ ] Given alice's job site 7 and bob logged in, when bob opens `job-sites/7/`, `job-sites/7/edit/` or posts `archive` for 7, then each answers "Job site not found." (404 for the pages), the response is identical to that for a job site id that doesn't exist, and job site 7 is unchanged.
- [ ] Given a logged-out visitor, when they open `job-sites/7/` or post any action, then WooCommerce's login form is shown, no job site field or name appears in the response, and nothing changes.
- [ ] Given job site 7 with one linked order, then its page has no Remove button, and a forged `remove` post answers "This job site has orders in the store's records, so it can't be removed. Archive it instead." and deletes nothing; the same holds when its only linked order is trashed (the list shows Orders 0).
- [ ] Given alice saves her job site twice within one second with the same values, then both answer "Job site saved." and nothing else changes.
- [ ] Given alice archives job site 7, then it moves to "Archived job sites (1)", it is not offered at her checkout, and its page still lists its orders.
- [ ] Given alice has 200 job sites (any status), then the cap message replaces the Add button and a forged `save` for a new job site adds nothing.
- [ ] Given a 21st active job site, then the list has two pages of 20 and 1.

**F2 Orders by job site.** Code: `OrderLinks`, `Account\SiteOrdersPage` (template `templates/myaccount/job-site.php`), `Account\OrderDisplay`. Started by the customer opening a job site, the Orders tab, or an order.

*The job site page* (`job-sites/<id>/`, found only through `SiteRepository::find_for_customer( $id, <the customer> )`) shows the name, reference, address and status; Edit, Archive or Restore, and Remove when allowed (F1); then its listed orders, newest first, 20 per page (`?orders-page=<n>`), in WooCommerce's orders-table markup with the columns Order (the number, linking to WooCommerce's view-order page), Date, Status (WooCommerce's status name), Total (`get_formatted_order_total()`, in the order's own currency) and View. Order ids come from `OrderLinks` filtered by both `customer_id` and `site_id`; each order is then loaded with `wc_get_order()` and left out unless its customer is the customer. Empty: "No orders for this job site yet. Choose it at checkout on your next order."

*The Orders tab* gets one column, "Job site", after Date: the linked job site's name, or "—". *An order's page* (view-order) gets one line under the order details table: "Job site: <name> (<reference>)" (the brackets only when a reference is set), linking to the job site page. WooCommerce already shows these pages only to the order's own customer (`view_order`); we show a job site only when the link's customer, the job site's customer and the order's customer are all the customer. The line is printed only when the request is WooCommerce's view-order endpoint (`is_wc_endpoint_url( 'view-order' )`): the same details hook also runs on the order-received ("thank you") and order-pay pages, which can be opened with the order key alone, and they show nothing of ours.

*Links stay current:* `OrderLinks` keeps each link's `status` and `created_gmt` equal to the order's status and creation date (one `UPDATE` by primary key on `woocommerce_order_status_changed`, which also picks up a draft re-dated when it is placed; and on an admin or API save whose `get_changes()` includes `date_created`), marks it `trash` when the order is trashed and restores the status when it is untrashed, and deletes it when the order is deleted for good. The list's counts and the job site page's order come from the links. While the plugin is inactive, or through a route that skips WooCommerce's order hooks (a direct database write), links can drift; the link repair (F6) puts them right and runs by itself on activation whenever links exist. Until it has run, a count may be stale, but no order is shown whose customer isn't the customer (F2's per-order check).
- [ ] Given alice's job site "Smith residence" with orders #101 (processing), #102 (completed) and #103 (trashed), then the list row shows Orders 2, Open 1, and the job site page lists #102 and #101, newest first, with their totals and links.
- [ ] Given order #101 and bob logged in, when bob opens `view-order/101/`, then WooCommerce refuses as it does today and no job site name appears in the response.
- [ ] Given alice's Orders tab with #101 linked and #104 not, then #101 shows "Smith residence" and #104 shows "—" in the Job site column.
- [ ] Given order #101 is changed to completed in the admin, then the job site's Open count drops by one.
- [ ] Given a link row whose `customer_id` was altered by hand to bob's id, then neither alice nor bob sees order #101 under any job site, and the view-order line is not shown (the three-way check).
- [ ] Given 45 linked orders on one job site, then the job site page has three pages (20, 20, 5).

**F3 Choosing a job site at checkout.** Code: `Checkout\SiteChoice` (the list offered, the server-side check, writing the link), `Checkout\ClassicField` with `assets/js/checkout-classic.js`, `Checkout\BlockIntegration` (server side) and `Checkout\BlockScripts` (the inner block's scripts and data) with `assets/js/checkout-block.js`, `assets/js/checkout-block-editor.js` and `assets/blocks/job-site/block.json`. Shown only when "Offer job sites at checkout" is on (the default), the shopper is a customer, and they have at least one active job site; guests and customers without job sites see nothing of ours, and the page gets no script of ours. With the setting off, or for a user the `perfportal_enabled_for_user` filter refuses, the checkout behaves as for a guest: nothing is shown and a posted value is ignored (no link is written or removed).

*The choice:* a select labelled "Job site" with "No job site" (the default) and the customer's active job sites by name, each shown as "<name> — <reference>, <city>" (", <reference>" left out when empty), with the help text "Orders for the same job site are grouped in My account → Job sites." Choosing a job site fills the delivery (shipping) address with the job site's company, address lines, city, state, postcode and country, and leaves the names, phone and billing address as they were; the shopper can still edit any field. Choosing "No job site" changes no field.
- *Classic checkout* (`[woocommerce_checkout]`): the select is printed on `woocommerce_before_order_notes`. The script ticks "Ship to a different address?" when it is not ticked, sets the fields (country first, then state), and triggers WooCommerce's `update_checkout`. The choice is posted as `perfportal_site_id`, checked on `woocommerce_after_checkout_validation`, and the link is written on `woocommerce_checkout_order_processed`.
- *Checkout block:* an inner block of the Checkout block placed after the shipping address (§15 question 2), which sends the choice with `setExtensionData( 'performant-portal', 'site_id', <id> )` through the Store API checkout request ([Store API: adding custom fields](https://developer.woocommerce.com/docs/apis/store-api/extending-store-api/extend-store-api-add-custom-fields/)). The schema registered with `ExtendSchema::register_endpoint_data` for `CheckoutSchema::IDENTIFIER` has one optional integer, `site_id`. The check and the link are made on `woocommerce_store_api_checkout_update_order_from_request`. When "Use same address for billing" is ticked, the script unticks it before filling the delivery address, so the billing address the shopper had stays as it was (§15 question 2). When the shopper chooses local pickup, or the store's "Force shipping to the customer billing address" setting leaves no delivery fields, no address is filled and the billing address is never touched; the job site is still recorded.

*The check* (both checkouts, in `SiteChoice`): `0` or no value means no job site. Any other value must be the id of an `active` job site whose `customer_id` is the customer; otherwise the order is not placed and the shopper sees "That job site can't be used. Choose another, or No job site." (classic: a checkout error notice from `woocommerce_after_checkout_validation`, before the order exists; block: an error from the Store API, §15 question 2). For a guest, a posted value is ignored and no link is written.

*Writing the link* (classic: `woocommerce_checkout_order_processed`; block: `woocommerce_store_api_checkout_update_order_from_request`, once the order exists). It runs on **every** checkout submission for an order, the first and any retry (the classic checkout reuses the order awaiting payment after a failed payment; the Store API reuses its draft order), so the order always ends with the latest choice. An order has one row at most (`order_id` is the primary key). The write uses the value the check accepted, kept in memory for the request; it never re-reads the request. Nothing is decided from an affected-row count of an `INSERT … ON DUPLICATE KEY UPDATE` (MySQL reports 0 when a retry writes the same values):
1. When the check ignored the value (a guest at check time, including a shopper whose account is created during this checkout; the setting off; the filter refusing), nothing is written or deleted.
2. When the accepted choice is `0`, or the order's customer (`$order->get_customer_id()`) is not the customer, the order's link is deleted (`DELETE … WHERE order_id = %d`) and nothing is written.
3. Otherwise `SiteRepository::find_for_customer( $site_id, <the customer> )` is read again at the moment of writing. When it returns an `active` job site, the link is written with `INSERT … VALUES (…) ON DUPLICATE KEY UPDATE site_id = VALUES(site_id), customer_id = VALUES(customer_id), status = VALUES(status), created_gmt = VALUES(created_gmt)`, from the order's id, status and creation time (UTC) and that job site's id and customer; a retry with the same values leaves the row as it is, which is correct.
4. When step 3's read returns nothing active (the job site was archived or removed in another tab after the check), any earlier link for the order is deleted, the order is placed without a job site, and a private order note says "Job site not recorded: it was archived or removed during checkout." A job site removed between step 3's read and the write leaves a link to a missing job site, which counts as no link everywhere (§9).

WooCommerce saves the checkout's addresses to the customer's account as it always does; we neither add to nor prevent that. So after an order for a job site, the customer's saved delivery address in My Account → Addresses may be that job site's, and the next checkout opens with the select on "No job site" (the readme's FAQ says so).

The customer's job sites reach the page only inside a portal page: printed in the classic checkout's markup, or added for the block's script (§15 question 3); the checkout gets the no-cache headers for every allowed logged-in user while the setting is on (Must never 2).
- [ ] Given alice with job sites "Smith residence" (active) and "Old job" (archived) on the classic checkout, then the select offers "No job site" and "Smith residence — J-104, Toronto" only.
- [ ] Given alice chooses "Smith residence", then "Ship to a different address?" is ticked, the shipping fields hold 12 Oak St, Toronto, ON, M4C 1A1, CA, her billing fields are unchanged, and the order total is recalculated by WooCommerce.
- [ ] Given she places the order, then exactly one link row exists for it with her job site, her customer id and the order's status; the order's shipping address is what the form held, and its items, taxes and totals equal those of the same cart with "No job site".
- [ ] Given the same flow in the Checkout block with "Use same address for billing" ticked and a saved billing address in Ottawa, then the delivery address is the job site's and the billing address is still Ottawa.
- [ ] Given a classic checkout post or a Store API checkout request with bob's job site id, or with alice's archived job site, then the order is not placed and the error text is shown; given a guest's request with a job site id, the order is placed with no link.
- [ ] Given a customer with no active job site, or "Offer job sites at checkout" off, or the `perfportal_enabled_for_user` filter returning false, then the checkout has no markup, script or data of ours; and given that setting off or that filter, a forged post with alice's job site id places the order with no link.
- [ ] Given a classic checkout where payment fails with "Smith residence" chosen, when the shopper retries the same order with "Lake house", then the order has exactly one link, to "Lake house"; when they retry again with "No job site", the order has no link.
- [ ] Given a classic order awaiting payment linked to "Smith residence", when payment fails and the shopper retries with "Smith residence" again, and given the same for a Store API draft resubmitted with the same `site_id`, then the order still has exactly one link to "Smith residence" and no order note of ours is added.
- [ ] Given a shopper who creates their account during a classic checkout and posts a job site id, then the order is placed with no link and no note.
- [ ] Given a Store API checkout whose draft order was linked to "Smith residence", when the checkout is resubmitted for the same draft with "Lake house" and then with `site_id` 0, then the order has one link to "Lake house" and then none.
- [ ] Given the check passed and the job site is removed before the link is written (the lab removes it in the hook before ours), then the order is placed, it has no link, and the order note is added.
- [ ] Given an order placed for "Smith residence", then the next checkout opens with "No job site" selected.
- [ ] Given "Force shipping to the customer billing address" on, when "Smith residence" is chosen, then no field changes, and the order is linked.
- [ ] Given a cart with a simple product and a variable product, taxes on and prices entered including tax, then totals, taxes and rounding are the same with and without a job site chosen.

**F4 The store's side.** Code: `Admin\OrderScreen` (meta box and list column, for both order storages), `OrderLinks`.

*Order screen:* a side meta box "Job site", added on `add_meta_boxes` for the screen WooCommerce uses (HPOS or posts, [HPOS recipe book](https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/)). For an order with a customer it shows a select: "No job site", the order customer's active job sites by name, then their archived ones marked "(archived)"; the linked one is selected. The box also posts, in a hidden field, the job site id that was linked when the screen was drawn. Our save runs after WooCommerce has saved the order and its customer (on `woocommerce_process_shop_order_meta`, at a priority after WooCommerce's own), and acts only when the select's value differs from that hidden value: an unchanged select does nothing, even when the customer changed in the same save. Saving the order with another choice (nonce `perfportal_order_site`, `edit_shop_orders`) rewrites the link (the same `INSERT … ON DUPLICATE KEY UPDATE`, or a `DELETE` for "No job site"; no affected-row count is used) and adds a private order note that names job sites by id only, since a job site's name can be a person's: "Job site set to #<id>.", "Job site changed from #<old> to #<new>." or "Job site removed." The chosen id must belong to the order's customer as saved in the same request; otherwise nothing changes and WooCommerce's order-screen error shows "That job site belongs to another customer, so the order's job site wasn't changed." A guest order shows "Guest orders can't have a job site." A new order not yet saved with a customer shows "Save the order with its customer first, then choose a job site."

*Customer changed:* when an order is saved and its customer is no longer the owner of its linked job site (changed on the order screen, through the REST API or by another plugin), `OrderLinks` notes on `woocommerce_before_order_object_save` whether `$order->get_changes()` includes `customer_id`; only then, after the save (`woocommerce_update_order`), it runs one `DELETE … WHERE order_id = %d AND customer_id <> %d` with the new customer, and when a row was deleted (a `DELETE` reports rows deleted exactly) adds the private note "Job site removed: the order now belongs to another customer." A save that doesn't change the customer makes no query of ours.

*Orders list:* a "Job site" column on the HPOS and the posts orders lists: the linked job site's name, or "—". The column, the meta box's "linked" value and the email line (F5) all read the link through `perfportal_get_order_site()`, so a link that fails the three-way check (§9) counts as no link everywhere.
- [ ] Given shop manager sam opens alice's order #104, then the meta box offers only alice's job sites; choosing "Smith residence" (job site 7) and saving links it and adds the note "Job site set to #7."
- [ ] Given sam's form is altered to post bob's job site id, then the link is unchanged and the error text is shown.
- [ ] Given order #101 (linked to alice's job site) is reassigned to bob on the order screen and saved with the job site select untouched, then the link is deleted, only the note "Job site removed: the order now belongs to another customer." is added, no error is shown, and alice's job site shows one order fewer.
- [ ] Given HPOS on, and then HPOS off with the posts storage, then the meta box and the column work the same on both screens.

**F5 The job site in order emails.** Code: `Emails\EmailLine`. When "Show the job site in order emails" is on (off by default), every WooCommerce order email for an order whose `perfportal_get_order_site()` returns a job site (the three-way check) gets, to the customer and to the store, the line "Job site: <name> (<reference>)" through `woocommerce_email_order_meta`, in HTML and plain text. No email is sent by us.
- [ ] Given the setting off, then no WooCommerce email contains "Job site".
- [ ] Given the setting on and order #101 linked, then the "Processing order" email to alice and the "New order" email to the store contain "Job site: Smith residence (J-104)" once, in both formats.
- [ ] Given the setting on and a link row for order #101 whose `customer_id` is not the order's customer, then no email for #101 contains "Job site".

**F6 Screen, status, WP-CLI.** Code: `Admin\Screen` (CORE C3), `Status`, `Cli`. WooCommerce → Customer Portal, one screen rendered by the server, forms posted to `admin-post.php` (no route of our own):

*Status header,* the first matching line:

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | a table of ours is missing | "The plugin's tables could not be created: <database error>" | creation succeeds (tried on each visit to the screen) |
| red | WooCommerce has no My account page (`wc_get_page_id( 'myaccount' )` is not a published page) | "Customers can't see their job sites: WooCommerce has no My account page. Choose one in WooCommerce → Settings → Advanced." | a page is set |
| red | the endpoint slug equals another My Account endpoint or query var | "The address “<slug>” is already used by another My account page. Choose another address below." | the slug is unique |
| amber | a link repair is running | "Checking order links: <n> of <m>." with Cancel | the run ends |
| amber | the last link repair failed or was cancelled | "Order links were not fully checked: <error or Cancelled>." with "Repair order links" | a run finishes |
| amber | the store has 100,000 job sites | "Customers can't add job sites: the store has reached 100,000." with the fix (the `perfportal_max_sites` filter) | the count is under the cap |
| green | at least one job site exists | "<n> job sites saved by <m> customers. <k> orders are filed under a job site." | — |
| grey | otherwise | "No job sites yet. Customers add them in My account → Job sites and choose one at checkout." with a link to the My account page | — |

*Repair order links* (`Jobs\RepairJob` on CORE C5; a button on our screen, `wp performant-portal repair`, and started by itself on activation when the links table has rows): walks the links table by `order_id`, 200 rows or 20 seconds per batch; for each row it loads the order with `wc_get_order()` and deletes the row when the order no longer exists, when the order's customer differs from the row's, or when the job site is missing or belongs to someone else; otherwise it refreshes `status` and `created_gmt`. One run at a time; Cancel stops after the current batch and keeps what was done. It records one summary entry (rows checked, fixed, deleted) in the event log, with no customer details.

*Settings* (the only ones; design-guidance 13): "Menu label in My account" (default "Job sites", 40 characters); "Address in My account" (the endpoint slug, default `job-sites`, lower-case letters, digits and hyphens, 40 characters); "Offer job sites at checkout" (on); "Show the job site in order emails" (off). Saving a new slug refuses one already used (the red line's text) and schedules one rewrite-rules flush on the next admin request. If the slug becomes used later (WooCommerce's own endpoint settings or another plugin), then while the two collide we register neither our query var nor our menu item, so the other page keeps working; the red line says why. *Foot of the screen:* "Keep data when the plugin is deleted" (off) and Copy diagnostics (CORE C8), also in Site Health → Info: plugin and WooCommerce versions, HPOS on or off, whether the checkout page uses the Checkout block or the shortcode, whether a My account page is set, the slug and the four settings, table versions, counts of job sites (active, archived), customers with job sites and linked orders, and the last table error. No names, addresses, emails or ids of customers.

*WP-CLI* (a person at the shell counts as the owner):
- `wp performant-portal sites list --customer=<id or email> [--status=active|archived|all] [--format=table|json|csv]`: columns `id`, `name`, `reference`, `city`, `postcode`, `country`, `status`, `orders`, `open`; default status `active`.
- `wp performant-portal status`: the status header's line and the counts.
- `wp performant-portal repair`: the link repair, run to the end in the CLI process; prints rows checked, fixed and deleted.
- Exit codes: 0 when the command finished (an empty list included); 1 when it stopped on an error (a missing table, a database error, a repair batch that failed); 2 for a value we check and refuse (an unknown customer, an unknown `--status` or `--format`). WP-CLI's own argument errors exit 1 before our code runs.

- [ ] Given a subscriber or a customer, then the screen and each `admin-post.php` action of ours are refused (403, or WooCommerce's redirect away from wp-admin) and change nothing; given a shop manager (`manage_woocommerce`), the screen opens.
- [ ] Given each line of the status table, then that colour and text are shown, and the higher line wins when two apply.
- [ ] Given the slug is set to `orders`, then saving is refused with the red line's text.
- [ ] Given `wp performant-portal sites list --customer=nobody@example.com`, then it exits 2 with "No customer with that id or email."
- [ ] Given links for an order that was deleted and for an order reassigned to bob while the plugin was inactive, when it is activated, then the repair runs by itself and both rows are gone; alice's counts no longer include them.

**F7 Privacy.** Code: `Privacy`. Registers, through `wp_privacy_personal_data_exporters` and `wp_privacy_personal_data_erasers` ([exporter](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/), [eraser](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-eraser/)), one exporter and one eraser keyed `performant-customer-portal`, and suggested privacy-policy text (CORE C13). Both find the user by the request's email address; no user means `done` with nothing.
- *Exporter*, in pages of 100: first the user's job sites, then their link rows (so a job site with 2,000 orders never rides on one page): group `perfportal-job-sites`, label "Job sites", item `perfportal-site-<id>`, with Name, Reference, Company, Address line 1, Address line 2, City, State, Postcode, Country, Status and Created; and for each linked order, group `perfportal-order-job-sites`, label "Job sites on orders", item `perfportal-order-<order id>`, with Order and Job site.
- *Eraser*, 100 rows per page: deletes the user's job sites and their link rows. `items_removed` is true when anything was deleted, `items_retained` false, no messages. Orders themselves are WooCommerce's to erase.
- *A deleted user:* on a single site, `deleted_user` deletes the user's job sites and link rows. On multisite, `deleted_user` also fires when a user is only removed from one site; there it acts only when the user no longer exists, so removing a user from a site (`remove_user_from_blog`, or `wp_delete_user()` on one site) keeps their rows, and the eraser still finds them by email because the user still exists. Deleting a user from the network (`wpmu_delete_user`) walks **every** site of the network, 100 at a time as uninstall does, and on each site where our tables exist deletes that user's rows: not only the sites in `get_blogs_of_user()`, so sites they were removed from earlier, and sites where they saved job sites without being a member, are cleaned too.
- *Order notes* we add name job sites by id only (F4, F3's "not recorded" note has no name), so they hold no personal data of ours; they stay with the order and are WooCommerce's to keep or erase.
- [ ] Given alice with 3 job sites and 2 linked orders, when an export is run for her email, then it has 3 "Job sites" items with every field and 2 "Job sites on orders" items, and nothing of bob's.
- [ ] Given an erasure for alice, then her job sites and links are gone, bob's are untouched, and her orders still exist.
- [ ] Given alice's user is deleted, then her job sites and links are gone.
- [ ] Given a network with alice's job sites on two sites, when she is only removed from site A, then her rows on A stay; when she is then deleted from the network, her rows are gone from both A and B.
- [ ] Given alice with 3 job sites and 250 linked orders, then the export runs in 4 pages (3 job sites; then 100, 100, 50 link rows).

## 9. Design

- **Components** (22, one job each; CORE excluded): `Lifecycle` (activation, table creation and verification, migrations, deactivation, uninstall, privacy-policy text), `SiteRepository` (the only code that reads or writes job sites; every front-end method takes the customer id and puts it in the query), `SiteValidator` (fields, locale rules, caps), `OrderLinks` (the link table: write, delete, counts, the three-way check), `OrderLinkUpkeep` (the WooCommerce order hooks that keep each link's status and date current, on both order storages), `Account\Endpoint` (query var, menu item, routing by endpoint value), `Account\SitesPage` (the list and the forms), `Account\SiteForms` (the POST actions), `Account\SiteOrdersPage` (the job site page), `Account\OrderDisplay` (the Orders column and the view-order line), `Checkout\SiteChoice` (the job sites offered, the check, the link), `Checkout\ClassicField` (the classic select and its script), `Checkout\BlockIntegration` (the inner block, its script data and the Store API schema), `Admin\OrderScreen` (meta box, list column, customer-changed rule), `Emails\EmailLine`, `Privacy` (exporter, eraser, deleted users), `Http\NoCache` (headers and `DONOTCACHEPAGE` on portal pages), `Admin\Screen` (the one screen, its forms and the repair actions), `Admin\ScreenView` (prints the screen's parts), `Status` (header, Site Health, diagnostics content), `Jobs\RepairJob` (the link repair), `Cli`.
- **CORE:** C1 (with the HPOS and block-checkout declarations), C2, C3, C5 (the link repair only), C6, C8, C12, C13. No outside calls (C7 unused), no REST routes of our own (C4 unused).
- **Writes and affected rows.** MySQL reports changed rows, not matched rows, for `UPDATE` and for `INSERT … ON DUPLICATE KEY UPDATE`, and WordPress's database connection does not ask for matched rows. So no decision is taken from those counts: each write is preceded by the scoped read that decides it. A `DELETE` reports rows deleted exactly, and two places use that (F1 remove, F4 customer changed).
- **Templates** (STANDARDS N7: a public API): `templates/myaccount/job-sites.php`, `job-site-form.php`, `job-site.php`, loaded with `wc_get_template()` so a theme can override them in `<theme>/performant-customer-portal/myaccount/`. Templates receive data that is already scoped to the customer; they never query.
- **Data.**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Job sites | table `{prefix}perfportal_sites` | empty | yes, unless "Keep data" |
| Links between orders and job sites | table `{prefix}perfportal_order_sites` | empty | yes, unless "Keep data" |
| Link repair progress and last result | CORE C5 job state: option `perfportal_jobs` (autoload off) | none | yes, always |
| Settings: `label`, `slug`, `checkout`, `emails` | option `perfportal_settings` (autoload on; one array, under 300 bytes) | "Job sites", `job-sites`, on, off | yes, unless "Keep data" |
| Schema version | option `perfportal_db_version` (autoload on; CORE C12) | set on activation | yes, unless "Keep data" (the kept tables need it for migrations) |
| Run state: the last table error, a pending rewrite flush, the last repair's result | option `perfportal_state` (autoload off) | empty | yes |
| Keep data on uninstall | option `perfportal_keep_data` (autoload off) | off | yes, unless "Keep data" |
| Event log: table creation results, settings changes, link repairs; no customer details | CORE C6: option `perfportal_events` (autoload off), 30 days, cap 1,000 rows | empty | yes, unless "Keep data" |

Table `{prefix}perfportal_sites`: `id` BIGINT UNSIGNED auto-increment primary key; `customer_id` BIGINT UNSIGNED not null; `status` VARCHAR(10) (`active`, `archived`); `name` VARCHAR(100); `reference` VARCHAR(50) default ''; `company` VARCHAR(100) default ''; `address_1` VARCHAR(200); `address_2` VARCHAR(200) default ''; `city` VARCHAR(100); `state` VARCHAR(100) default ''; `postcode` VARCHAR(20) default ''; `country` CHAR(2); `created_gmt`, `updated_gmt` DATETIME. Index `customer_status_name` (`customer_id`, `status`, `name`). Caps: 200 per customer, any status (filter `perfportal_max_sites_per_customer`); 100,000 in all (filter `perfportal_max_sites`). At a cap, adding is refused as F1 says; nothing is dropped.

Table `{prefix}perfportal_order_sites`: `order_id` BIGINT UNSIGNED primary key; `site_id` BIGINT UNSIGNED; `customer_id` BIGINT UNSIGNED; `status` VARCHAR(20) (WooCommerce's status without `wc-`, or `trash`); `created_gmt` DATETIME (the order's creation time). Index `customer_site_created` (`customer_id`, `site_id`, `created_gmt`) for the job site page and the list's counts (one grouped query per list page); index `site_id` for the Remove check. One row per linked order, so its size is bounded by the store's orders; a row is deleted with its order.

- **Hooks and routes.** No REST route of our own. The routes that carry our data, and who may use them:

| Method and address | Who | Does | Refuses with |
| --- | --- | --- | --- |
| `GET` My Account `job-sites/…` (F1, F2) | the customer | the views of F1 and F2 | logged out: WooCommerce's login form; another's or missing job site: 404 "Job site not found." |
| `POST` My Account `job-sites/` (F1) | the customer | save, archive, restore, remove | bad nonce: the expired-page notice; not theirs or not allowed: "Job site not found."; nothing changes |
| `POST` classic checkout, `POST /wc/store/v1/checkout` with `extensions.performant-portal.site_id` (F3) | the customer placing the order | links the order | a job site not theirs or not active: the F3 error, order not placed; a guest's value: ignored |
| `POST` the order screen (F4) | shop staff (`edit_shop_orders`) | sets or changes the link | another customer's job site: the F4 error |
| `POST admin-post.php?action=perfportal_settings` (F6) | `manage_woocommerce` | saves the settings and "Keep data" | 403 without the capability or nonce; a used slug: the red line's text |
| `POST admin-post.php?action=perfportal_repair`, `…=perfportal_repair_cancel` (F6) | `manage_woocommerce` | starts or cancels the link repair | 403 without the capability or nonce; a second start while one runs: "A repair is already running." |

- **Hooks for developers** (public API). Filters: `perfportal_enabled_for_user( bool $enabled, WP_User $user )` (default true for every logged-in user); `perfportal_max_sites_per_customer` (200); `perfportal_max_sites` (100,000); `perfportal_site_label( string $label, array $site, string $context )`, where `$context` is `checkout` (default "<name> — <reference>, <city>"), `orders` (the Orders-tab column and the admin Orders-list column, default "<name>"), `view-order` and `email` (default "<name> (<reference>)"), or `admin` (the meta box options, default "<name>", with " (archived)" when archived). Function: `perfportal_get_order_site( int $order_id ): ?array` (the job site of an order, for invoices and exports; returns null unless the three-way check passes for the order's own customer; a link whose job site row is gone counts as no link). Filter `perfportal_repair_batch_secs` (20): the seconds a link-repair batch may run before it stops and leaves the rest for the next batch. Actions: `perfportal_site_saved( int $site_id, int $customer_id )`, `perfportal_order_linked( int $order_id, int $site_id )`.
- **Admin UI.** One submenu, WooCommerce → Customer Portal (STANDARDS N2), plus the order screen's meta box and the Orders list column. No dashboard widget, no admin-bar item, no notice outside our screen and the order screen.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/SiteRepository.php`, `src/SiteValidator.php` | F1, F2, F3, F4, F7 | customer, another customer, shop manager, logged-out visitor |
| `src/OrderLinks.php`, `src/OrderLinkUpkeep.php`, `src/functions.php` | F2, F3, F4, F7 | customer, shop manager |
| `src/Account/Endpoint.php`, `src/Http/NoCache.php` | F1, F2, F3 | customer, another customer, logged-out visitor, guest |
| `src/Account/SitesPage.php`, `src/Account/SiteForms.php`, `templates/myaccount/job-sites.php`, `job-site-form.php` | F1 | customer, another customer, logged-out visitor |
| `src/Account/SiteOrdersPage.php`, `templates/myaccount/job-site.php`, `src/Account/OrderDisplay.php` | F2 | customer, another customer, shop manager (as a customer) |
| `src/Checkout/SiteChoice.php`, `src/Checkout/ClassicField.php`, `assets/js/checkout-classic.js` | F3 (classic) | customer, guest |
| `src/Checkout/BlockIntegration.php`, `src/Checkout/BlockScripts.php`, `assets/js/checkout-block.js`, `assets/js/checkout-block-editor.js` | F3 (block) | customer, guest |
| `src/Admin/OrderScreen.php` | F4 | shop manager, administrator |
| `src/Emails/EmailLine.php` | F5 | customer (recipient), administrator |
| `src/Privacy.php` | F7 | administrator |
| `src/Admin/Screen.php`, `src/Admin/ScreenView.php`, `src/Status.php` | F6 | administrator, shop manager, subscriber (refused) |
| `src/Jobs/RepairJob.php` | F6, §14 (activation) | administrator, shop manager, shell user |
| `src/Cli.php` | F6 | shell user |
| `src/Lifecycle.php` | §14 | administrator, network administrator |

## 10. Performance budget

A query counts as "ours" when any frame of its stack is in `Performant\CustomerPortal`, except queries beneath `wc_get_order()` (WooCommerce loading an order), counted by the perf mu-plugin. Our options are read through WordPress's option cache; a non-autoloaded option read in a request counts.

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page that is not a My Account or checkout page (active vs inactive) | +0 queries, no script, style or markup of ours (PR gate); time judged nightly | QUALITY.md §5 and the org pain suite |
| My Account pages other than ours (dashboard, addresses, account details), logged in | +0 queries; no script or style of ours | a test on each page |
| My Account → Orders | +1 query per order on the page (one indexed lookup each, joining the link and the job site); no script or style | a test with 10 orders on the page |
| An order's page (view-order) | +1 query | a test |
| Job sites list | 3 queries of ours or fewer: the page of job sites; the customer's counts grouped by status (active for paging, archived for the link, the total for the 200 cap); the grouped order counts for the page's job sites. The store-wide cap is counted only when a new job site is saved. No script or style of ours | a test with the large product fixture's 200-job-site customer |
| A job site page | 3 queries of ours or fewer, plus WooCommerce loading at most 20 orders | a test with 2,000 linked orders on one job site |
| Checkout page | guests: +0 queries, no markup or data of ours (the block checkout may load our script if §15 question 2's fallback is needed; it then renders nothing); a logged-in customer: +1 query; with job sites, `checkout-classic.js` 2 KB or less, or `checkout-block.js` 6 KB or less, gzipped | a test; the build's size check |
| Placing an order (the request where the product does its job), per submission | a customer with a job site: the classic checkout +3 queries of ours (the check, the read before writing, the write), the Checkout block +2 (the check is the read before writing, then the write); a customer choosing "No job site": +1 (the delete); a guest: +0; plus, for every order, +1 per status transition WooCommerce makes in that request. The tests use the Cheque gateway and assert one query per transition they observe | a test on the classic post and the Store API request |
| An order's status change | +1 query (an `UPDATE` by primary key) | a test |
| An order saved in the admin or through an API | +0 queries, unless the save changes the order's customer (+1, the `DELETE` of F4) or its creation date (+1, the `UPDATE`) | a test |
| The link repair | 200 links or 20 seconds per batch; one run at a time | job runner test on the large product fixture |
| Admin order screen; admin Orders list | +2 queries; +1 per listed order | a test |
| Our screen | 6 queries of ours or fewer; under 300 ms on the large fixture (nightly) | a test |
| Autoloaded options | the two autoloaded values together under 500 bytes with every field at its maximum length | autoload test (STANDARDS §4.3) |

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix, with WooCommerce's current release and the one before it. When WooCommerce is missing or older, the plugin says so on the Plugins screen (CORE C1's requirement check) and does nothing else; it never causes a fatal error.
- **HPOS:** declared compatible (`custom_order_tables`) through `FeaturesUtil::declare_compatibility` on `before_woocommerce_init` ([HPOS recipe book](https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/)). The plugin never reads the posts table for orders: it keeps links in its own table keyed by order id, loads orders with `wc_get_order()`, and uses WooCommerce's order hooks. The order screen's meta box picks the screen as the recipe book says. Tested with HPOS on, HPOS off, and HPOS on with compatibility sync on.
- **Cart and checkout blocks:** declared compatible (`cart_checkout_blocks`). Tested with the Checkout block and the classic `[woocommerce_checkout]` shortcode, with "Use same address for billing" ticked and unticked, with local pickup, with "Force shipping to the customer billing address", and with a cart that needs no shipping (in those three the job site is recorded; no address is filled).
- **Products:** the plugin never reads or changes products or cart items; tested with simple products and variations in the cart.
- **Taxes and rounding:** the plugin changes no price, tax or total. Choosing a job site changes the delivery address, so WooCommerce recalculates shipping and tax for the new address exactly as if the shopper had typed it; tested with taxes off, prices entered excluding tax, and prices entered including tax.
- **Page caches:** every portal page is sent with no-cache headers and `DONOTCACHEPAGE`, in addition to WooCommerce's own advice to exclude My Account and checkout. Tested with the lab's naive page cache (§12), and with LiteSpeed Cache and WP Super Cache with page caching on in the nightly conflict run.
- **My Account:** works with the `[woocommerce_my_account]` page in a block theme and a classic theme (Storefront), and alongside a My Account editor (SysBasics Customize My Account, nightly conflict run): our menu item is an ordinary WooCommerce item those plugins can move or hide.
- Runs alongside the factory conflict set for WooCommerce products.
- **Multisite:** supported, each site with its own job sites and tables. Network activation creates the tables on `wp_initialize_site` for new sites; for a site that existed before, `Lifecycle` creates them on the first admin request of any kind on that site (an `admin_init` check of the autoloaded `perfportal_db_version`, +0 queries) or WP-CLI command of ours. `perfportal_db_version` is set only after the tables are created and verified. The front end treats a missing `perfportal_db_version` as "tables missing" without a query. Until then that site's front end shows the "not available" state and the checkout offers nothing; it never errors. Tables are dropped on `wp_uninitialize_site`; network uninstall walks the sites 100 at a time and follows each site's own "Keep data". Deleting a user from the network removes their rows on every site (F7). Network deactivation flushes rewrite rules on the current site only; on the other sites `job-sites/` keeps answering with WooCommerce's My Account dashboard (nothing of ours runs and no data is shown) until that site's rewrite rules are next flushed, for example by saving its Permalinks screen.
- Translations: every string translatable; RTL-safe (we add no CSS).

## 12. Tests that prove it

**The portal lab.** The sandbox has no network and needs none: the plugin makes no outbound request. A dev-only mu-plugin provides (1) a **naive page cache**: it stores every `GET` response by URL alone, ignoring cookies, unless `DONOTCACHEPAGE` is defined or `Cache-Control` contains `no-store` or `private`, so a portal page that forgets either is served to the next visitor; and (2) the factory's request log. The product fixture `tests/fixtures/portal` creates: customers **alice** (job sites "Smith residence" J-104 Toronto, "Lake house" no reference, Kingston, and "Old job", archived) and **bob** (two job sites); shop manager **sam** (one job site of his own); an administrator; a simple and a variable product; taxes on; orders for alice (four linked, two not, one trashed) and bob (two linked). The large product fixture adds one customer with 200 job sites and 2,000 linked orders, all on one of those job sites, and 1,000 job sites across 50 customers, on the factory's large fixture (20,000 orders, HPOS).

**The access matrix** (PHPUnit `AccessMatrixTest` for every server route; Playwright `access.spec` for the pages). Each row is run as each column; "refused" means the F1, F3 or F4 refusal text and no change in the database.

| Route | Logged-out visitor | bob (another customer) | sam (shop manager) | alice (owner) |
| --- | --- | --- | --- | --- |
| `job-sites/` list | login form, no data | his own only | his own only | hers |
| `job-sites/<alice's id>/`, `…/edit/` | login form, no data | 404, identical to a missing id | 404, identical to a missing id | shown |
| `POST job-sites/` save, archive, restore, remove on alice's job site | nothing changes | refused | refused | allowed as F1 says |
| Orders tab and view-order of alice's order | login form | WooCommerce refuses; no job site name | WooCommerce refuses on the front end; no job site name | shown with the job site |
| Classic checkout and Store API checkout with alice's job site id | value ignored, no link | refused | refused | linked |
| order-received and order-pay pages of alice's order, opened with its order key | no job site name | no job site name | no job site name | no job site name |
| Checkout page data | none | his own job sites only | his own only | hers |
| Order screen meta box for alice's order | — | — (no admin access) | offers alice's job sites only; bob's id refused | — |
| Our screen and settings | refused, nothing changes | refused (403 or WooCommerce's redirect away from wp-admin) | allowed | refused, as bob |
| Naive page cache: alice loads a portal page, then the column's user loads the same URL | gets the login form | gets his own page | gets his own page | — |

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, Must never 1 | the access matrix | every cell as written; the 404 for another's job site equals the 404 for a missing id once the nonce is removed |
| P2, F3 | Playwright `checkout-classic.spec`, `checkout-block.spec`; PHPUnit `SiteChoiceTest` | every F3 criterion in both checkouts |
| P3, Must never 2 | Playwright `cache.spec` with the naive cache, with WooCommerce's own no-cache handling unhooked in the lab so the test fails if ours is missing; PHPUnit `NoCacheTest` | no portal page is ever served from the cache; every response of Must never 2's list has `no-store`, `private` and `DONOTCACHEPAGE` |
| P4, Must never 3 | Playwright `my-account.spec`: My Account's menu, templates and markup before activation, after, and after deactivation | only our item, column and line differ while active; after deactivation the snapshots equal the ones before activation |
| P5 | the org pain suite; `fresh-install.spec` | nothing asks for an account, a key of ours or a card; no licence code in the build |
| P6, F6 | PHPUnit `StatusTest`; Playwright `screen.spec` | each status line with its fix; Copy diagnostics has no customer name, address, email or id |
| Must never 4 | `fresh-install.spec`; static check | no user, role or login form is created; the code has no call to `wp_insert_user`, `wp_set_password`, `add_role` or `wp_signon` |
| Must never 5 | PHPUnit `SiteChoiceTest` | the placed order's addresses equal the posted fields; items, taxes and totals equal the same cart without a job site |
| Must never 1 (APIs) | PHPUnit `ApiTest` | a `wc/v3` order response and a Store API checkout response for a linked order contain no job site name or id of ours |
| Must never 6 | the request log; PHPUnit `EmailLineTest` | no outbound request in any suite; no email sent by our code |
| Must never 7 | large product fixture, nightly | every list at 20 rows; every budget in §10 at 200 job sites and 2,000 orders on one; the caps hold |
| F1 | PHPUnit `SiteRepositoryTest`, `SiteValidatorTest`, `SiteFormsTest`; Playwright `job-sites.spec`, `a11y.spec` | every F1 criterion and state; axe-core has no serious or critical violation on the list, the forms and the job site page |
| F2 | PHPUnit `OrderLinksTest`; Playwright `job-site-orders.spec` | every F2 criterion; status changes, trash, untrash and deletion keep the links right |
| F4 | PHPUnit `OrderScreenTest` on both order storages | every F4 criterion |
| F5 | PHPUnit `EmailLineTest` | every F5 criterion |
| F6 | PHPUnit `CliTest`; Playwright `screen.spec`, `permissions.spec` | the status table; 403 answers; exit codes |
| F7 | PHPUnit `PrivacyTest` | every F7 criterion |
| §14 | the upgrade and uninstall suites (CORE C12, C14) | the leftover scan is empty after uninstall: no table, option or event-log row of ours |

Edge cases to test, each with its expected result: a job site name with quotes, an ampersand and an emoji (saved, escaped in every view and email); a customer who changes the store's shipping countries so a job site's country is no longer shipped to (the job site is listed and its orders shown; it is not offered at checkout, and editing it asks for a country again); two browser tabs where one archives the job site the other then chooses at checkout (the F3 error); a job site removed in one tab while its edit form is open in another ("Job site not found." on save); the endpoint slug changed while a customer has a job site page open (the old address answers 404 after the flush; the menu link is the new one); a refund on a linked order (it stays linked; refunds are not orders in the list); "Order again" on a linked order (the new order has no job site until chosen); a user switched with a user-switching plugin (they see the switched-to user's job sites only); WooCommerce deactivated while our plugin is active (the Plugins-screen notice; no fatal); a customer with 200 job sites at checkout (the select has 200 options plus "No job site"); a theme override of `job-sites.php` (used; still receives only the customer's data).

## 13. Privacy, security and outside connections

- **External requests:** none. The plugin makes no outbound request, loads nothing from another host, and its readme's "External services" section says so.
- Nothing is ever sent to us. No account with us, no card, no email address asked for.
- **Personal data stored:** job sites (a name, the customer's reference, a company and a delivery address, which may be a private person's home when the job is at someone's house), owned by a WordPress user; and the link between an order and a job site. Kept until the customer removes the job site, the user is deleted, an erasure request is processed, or the plugin is uninstalled without "Keep data". Exported and erased with WordPress's privacy tools (F7). The suggested privacy-policy text says: logged-in customers can save job sites (a name, a reference and a delivery address) and choose one for an order; the store keeps them until the customer removes them or the account is deleted; they are shown only to that customer and to the store's staff on that customer's orders. Order notes the plugin adds name job sites by number only.
- **How every route checks ownership** (Must never 1):

| Route | Check |
| --- | --- |
| Job sites list, add form | the customer from the session; a logged-out visitor gets WooCommerce's login form and nothing of ours |
| A job site's page and edit form | `SiteRepository::find_for_customer( $id, $customer )`: one query with `id = %d AND customer_id = %d`; no row gives the same 404 for "missing" and "not yours" |
| Save, archive, restore, remove | nonce, then one write `… WHERE id = %d AND customer_id = %d` (remove also requires no link row); 0 rows affected gives "Job site not found." |
| A job site's orders | `OrderLinks` filtered by `customer_id` and `site_id`; each order loaded and kept only when its customer is the customer |
| Orders tab column, view-order line, `perfportal_get_order_site()` | WooCommerce's own `view_order` check, plus the three-way check: the link's, the job site's and the order's customer are the same user (and, on My Account, the customer) |
| Checkout (classic markup, block data) | only the customer's active job sites, only for a logged-in customer, with no-cache headers |
| Placing an order (classic post, Store API checkout) | the job site must be active, the customer's, and the order's customer's; a guest's value is ignored |
| Order screen | WooCommerce's `edit_shop_orders` and our nonce; the choices and the accepted id are the order customer's job sites only |
| Admin Orders list column | shop staff only (WooCommerce's screen) |
| Order emails | WooCommerce sends each email to the order's own recipients; the line names only that order's linked job site |
| Our screen, settings, Copy diagnostics, WP-CLI | `manage_woocommerce` and a nonce (the shell user for WP-CLI); the screen and diagnostics show counts only |
| Privacy export and erase | WordPress's own tools and their capabilities, by the request's email address |
| WooCommerce's REST API (`wc/v3`) and Store API responses | our data is not order meta, so neither includes it; the Store API checkout accepts our `site_id` and returns nothing of ours |
| Download links | none: v0.1 stores and serves no files |
| Page caches | Must never 2 (`Http\NoCache`) |

- **Security beyond STANDARDS §3:** ids from the request are integers (`absint`) and never used without the customer condition; every output is escaped late, the email line included; the slug setting is checked against WooCommerce's endpoints before it is saved; job site text never reaches a query except through `$wpdb->prepare()`.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies the two tables (CORE C12), sets `perfportal_db_version` only once they verify, starts the link repair when the links table has rows (a reinstall after "Keep data", or a reactivation), and asks for one rewrite-rules flush on the next admin request (so `job-sites/` works). Makes no request and shows no notice.
- **Upgrade:** versioned, idempotent migrations keyed on `perfportal_db_version`; v0.1 is the first version.
- **Deactivate:** removes our query var and flushes rewrite rules once; keeps every table and option. My Account, the checkout and the order screens are exactly as WooCommerce draws them; links to `job-sites/` answer 404 until it is active again.
- **Uninstall:** drops both tables and deletes every option and event-log row of ours. With "Keep data" ticked, the two tables, the event log, `perfportal_db_version`, `perfportal_settings` and `perfportal_keep_data` stay, so a later install migrates the kept tables from their own version. Order notes we added stay: they are part of each order's history.
- **Multisite:** as §11.

## 15. Open questions

1. **Hook and argument names to confirm in the WooCommerce source the plugin is tested against:** `woocommerce_account_orders_columns` and `woocommerce_my_account_my_orders_column_{column}`; `woocommerce_order_details_after_order_table`; `woocommerce_before_order_notes`, `woocommerce_after_checkout_validation`, `woocommerce_checkout_order_processed`; `woocommerce_order_status_changed`, `woocommerce_update_order`, `woocommerce_trash_order`, `woocommerce_untrash_order`, `woocommerce_delete_order` (and their posts-storage equivalents when HPOS is off); `woocommerce_email_order_meta`; `woocommerce_before_order_object_save` and `get_changes()`; `woocommerce_process_shop_order_meta` and the priority of WooCommerce's own order save on it; the HPOS orders-list column hooks. The names in §8 are the ones used by WooCommerce's documentation and code reference as far as they were read; any that differ are replaced by the current name in the first issue that uses them. *The developer, in each milestone.* **Confirmed for `OrderLinkUpkeep` (WooCommerce 11, read in its source):** HPOS fires `woocommerce_order_status_changed( $id, $from, $to, $order )`, `woocommerce_before_order_object_save( $order )`, `woocommerce_update_order( $id, $order )`, `woocommerce_trash_order( $id )`, `woocommerce_untrash_order( $id, $previous )` and `woocommerce_delete_order( $id )`. The posts storage fires `woocommerce_trash_order` and `woocommerce_delete_order` only through `WC_Order::delete()`, not when the orders list calls `wp_trash_post()` or `wp_delete_post()`, so for `shop_order` posts we also hook `wp_trash_post`, `untrashed_post` (status read from the post) and `before_delete_post`. **Confirmed for `Checkout\SiteChoice` (WooCommerce 11.4, `class-wc-checkout.php`):** `woocommerce_after_checkout_validation( $data, $errors )` and `woocommerce_checkout_order_processed( $order_id, $posted_data, $order )`. **Confirmed for `Admin\OrderScreen` (WooCommerce 11.4, `src/Internal/Admin/Orders/Edit.php`):** `woocommerce_process_shop_order_meta( $order_id, $order )` runs WooCommerce's own saves at 10 (items), 30 (downloads), 40 (order data and customer) and 50 (actions); its tracking is at 51; ours runs at 60. **Confirmed for `Account\OrderDisplay` (WooCommerce 11.4.1, `templates/myaccount/orders.php` and `templates/order/order-details.php`):** `woocommerce_account_orders_columns` (filter, columns by id); `woocommerce_my_account_my_orders_column_{column_id}( $order )` runs for a column id with a handler; `woocommerce_order_details_after_order_table( $order )`.
2. **The Checkout block details:** which block our inner block declares as its parent so it sits after the shipping address, and whether WooCommerce adds a locked inner block to an existing Checkout page by itself; how the script sets the delivery address and unticks "Use same address for billing" through WooCommerce's checkout data stores; and how `woocommerce_store_api_checkout_update_order_from_request` refuses an order with our error text (a `RouteException` or WooCommerce's current way). Also: whether the Checkout block renders cleanly (no placeholder, error or console warning) when our inner block is saved in the page but its script is not loaded for a guest or a customer without job sites. If not, the fallback is to load the script for everyone on the block checkout and have it render nothing without data, within §10's size. The Store API tutorial in §16 shows the extension-data path but not these. *The developer, in milestone 3, recorded in this section.*
   *Recorded (client side, WooCommerce 11.4.1 source):* the block is `performant-portal/job-site` with parent `woocommerce/checkout-shipping-address-block` (so it sits inside the shipping address), registered by `Checkout\BlockScripts` on `woocommerce_blocks_checkout_block_registration` and in JS with `registerCheckoutBlock`. WooCommerce inserts a registered inner block into the editor's layout only when the page is opened in the editor; it does not add it to a saved Checkout page by itself, so a shop owner opens the Checkout page in the editor once (adding it by a database write is out of scope). The script unticks "Use same address for billing" with `dispatch( 'wc/store/checkout' ).__internalSetUseShippingAsBilling( false )` and sets the address with `dispatch( 'wc/store/cart' ).setShippingAddress()`; it leaves everything alone when `select( 'wc/store/cart' ).getNeedsShipping()` is false, `select( 'wc/store/checkout' ).prefersCollection()` is true or the `forcedBillingAddress` setting is on. The choice is sent with `dispatch( 'wc/store/checkout' ).setExtensionData()`. The guest fallback (script not loaded, block saved in the page) is checked by `checkout-block.spec.ts`.
   *Recorded (the shipping-address block with local pickup or forced billing, WooCommerce 11.4.1, `assets/client/blocks/checkout-frontend.js` and `wc-cart-checkout-base-frontend.js`, issue #74):* the shipping-address block's step is drawn only when `showShippingFields` is true, which is `!forcedBillingAddress && needsShipping && !hasSelectedLocalPickup`; with pickup chosen or delivery forced to billing it draws no delivery fields. Its inner blocks are still drawn: `checkout-block.spec.ts` shows our "Job site" select, under "Pickup locations", with pickup chosen, and the order is linked with no address field changed. Forced billing goes through the same `showShippingFields` flag, so it is read from the source, not run in a browser; the server side of both is covered by `BlockIntegrationTest`.
   *Recorded (server side):* `woocommerce_store_api_checkout_update_order_from_request` runs inside the checkout route's `update_order_from_request()`, which the route catches, so a `RouteException( 'perfportal_site', <text>, 400 )` thrown from the hook refuses the order with a 400 and our text, and nothing is placed.
3. **How the job sites reach the block script:** WooCommerce Blocks' script-data registry or an inline object printed with the integration's script, either way only for a logged-in customer and only on a response with no-cache headers. *The developer, in milestone 3.* *Recorded:* the integration's `get_script_data()` (the registry, read in JS with `getSetting( 'performant-portal_data' )`): `sites`, each with `id`, `label` and the seven address fields; empty for a guest, with the setting off or a customer without job sites, and then the script is not loaded.
4. **Emails built with WooCommerce's block email editor:** whether output on `woocommerce_email_order_meta` appears in them. If not, the F5 line uses the editor's documented extension point. *Answered in milestone 4: yes. WooCommerce 11.4.1's block email template, `templates/emails/block/general-block-email.php` (line 148), calls `do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email )`, so the F5 line appears in block-editor emails with no second extension point.*

## 16. Sources

- StoreCustomizer: https://wordpress.org/plugins/woocustomizer/ (version 2.6.6, installs, ratings by star, free My Account features and Pro "new Account tabs"; page copy of 2026-12-14). Last-updated 2026-10-14 from factory `research/performant-customer-portal.md` (API, 2026-12-06).
- WP Customer Area: https://wordpress.org/plugins/customer-area/ (version 8.4.8, installs, ratings by star, free features, paid extensions; read 2026-12-19).
- JS Help Desk: https://wordpress.org/plugins/js-support-ticket (version 5.1.1, installs, ratings by star, free features, paid packs and plan prices; read 2026-12-19). The page says 74 reviews; its star counts add to 73.
- SysBasics Customize My Account for WooCommerce: https://wordpress.org/plugins/customize-my-account-for-woocommerce/ (version 4.5.0, installs, ratings by star, free and Pro features; read through a localised copy, it.wordpress.org, page copy of 2026-10-31).
- Address Book for WooCommerce: https://wordpress.org/plugins/woo-address-book/ (version 3.1.1, installs, ratings by star, features, the block-checkout FAQ, Pro; page copy of 2026-12-09).
- Address Book & Multiple Shipping for WooCommerce: https://wordpress.org/plugins/themehigh-multiple-addresses/ (version 2.3.2, installs, ratings by star, free and Pro features; page copy of 2026-12-14).
- Purchase Orders for WooCommerce: https://ro.wordpress.org/plugins/purchase-orders-for-woocommerce/ (not yet compatible with checkout blocks; read 2026-12-19).
- CVE-2023-6824 and CVE-2023-6741 (WP Customer Area before 8.2.1: retrieve, and edit, other users' account addresses): https://www.rapid7.com/db/vulnerabilities/customer-area-plugin-cve-2023-6824/ and https://www.rapid7.com/db/vulnerabilities/customer-area-plugin-cve-2023-6741/ (read 2026-12-19).
- Low-star review themes and the linked reviews: factory `research/performant-customer-portal.md` (53 reviews, 2026-12-06).
- WooCommerce, The My account page (logged-out visitors see a login form; one billing and one shipping address in Addresses): https://woocommerce.com/document/the-my-account-page/ (page copy of 2026-12-17).
- WooCommerce endpoints (the default My Account endpoints; slugs set in WooCommerce → Settings → Advanced): https://developer.woocommerce.com/docs/best-practices/urls-and-routing/woocommerce-endpoints/ (read 2026-12-19).
- `woocommerce_account_menu_items` and the `woocommerce_get_query_vars` filter: https://wp-kama.com/plugin/woocommerce/hook/woocommerce_account_menu_items (a third-party code reference; read 2026-12-19; §15 question 1).
- Customer capabilities on their own orders (`wc_customer_has_capability`: `view_order` when the order's user id equals the user's): https://woocommerce.github.io/code-reference/files/woocommerce-includes-wc-user-functions.html (read 2026-12-19).
- Store API, adding custom fields to the Checkout block (`setExtensionData`, `ExtendSchema::register_endpoint_data`, `CheckoutSchema::IDENTIFIER`, `woocommerce_store_api_checkout_update_order_from_request`): https://developer.woocommerce.com/docs/apis/store-api/extending-store-api/extend-store-api-add-custom-fields/ (read 2026-12-19).
- Additional checkout fields (select options are a fixed list; no per-user options), the reason the job site choice is an inner block instead: https://developer.woocommerce.com/docs/block-development/extensible-blocks/cart-and-checkout-blocks/additional-checkout-fields (page copy of 2026-12-19).
- HPOS recipe book (declaring compatibility, order meta boxes on both screens): https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/ (read 2026-12-19).
- How to configure caching plugins for WooCommerce (Cart, Checkout and My Account must stay dynamic; the password-reset loop): https://developer.woocommerce.com/docs/best-practices/performance/configuring-caching-plugins (page copy of 2026-12-19).
- `wp_get_nocache_headers()` (`Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private`, for every visitor since WordPress 6.8): https://developer.wordpress.org/reference/functions/wp_get_nocache_headers/ (read 2026-12-19).
- WordPress privacy exporter and eraser: https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/ (page copy of 2026-12-16) and https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-eraser/ (read 2026-12-19).
