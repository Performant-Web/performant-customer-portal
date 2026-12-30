=== Performant Customer Portal for WooCommerce ===
Contributors: performantweb
Tags: customer portal, job site, b2b, my account, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Customers save their job sites, choose one at checkout, and see each job's orders together in My Account. Block and classic checkout.

== Description ==

Performant Customer Portal for WooCommerce is in development and not yet released.

Customers save their job sites, choose one at checkout, and see each job site's orders together in My Account. It works with the classic checkout and the Checkout block. What it does:

* Job sites in My Account: customers add, edit, archive, restore and remove their job sites from My Account > Job sites, up to 200 per customer. A job site with orders can be archived but not removed. Each action confirms with a WooCommerce notice, and a customer can only ever act on their own job sites.
* Orders grouped by job site, with each order's status, the number of open orders and the date of the last order.
* Choosing a job site at checkout fills in the delivery address, in the classic checkout and the Checkout block. A delivery address can be saved as a new job site at checkout.
* CSV export and import of a customer's own job sites.
* The job site on the admin order screen, in the Orders list, and as an Orders list filter. Shop staff can edit a customer's job sites from the order screen.
* Job site in order emails: with "Show the job site in order emails" on, WooCommerce's order emails to the customer and to the store carry the line "Job site: name (reference)".
* WordPress's personal data export and erase tools cover job sites.
* A status line, settings, WP-CLI commands (wp performant-portal sites list, status and repair) and Copy diagnostics.

It never adds a new login or account type, never changes an order's addresses, items, prices, taxes or totals, never restyles My Account, and sends no email of its own. It is free: no account, card or API key.

== Installation ==

1. Install and activate WooCommerce first, then install and activate Performant Customer Portal for WooCommerce.
2. Customers find Job sites in My Account. The label and address the portal uses are set in WooCommerce > Customer Portal.
3. For the Checkout block, open the Checkout page in the block editor once so the Job site block is inside the shipping address. WooCommerce adds the block when the page is opened in the editor, not to a saved page by itself.
4. Permalinks need no change.

== Frequently Asked Questions ==

= Why does the checkout open with "No job site" after I ordered for a job site? =

After an order for a job site, WooCommerce may save that job site's address as the customer's delivery address in My account > Addresses. The next checkout opens with "No job site" selected; choose the job site again to fill the delivery address.

= Can shop staff change a customer's job sites? =

Yes. On an order with a customer, the Job site box has an "Edit this customer's job sites" link. It opens a screen where shop staff can add, edit, archive, restore and remove that customer's job sites, under the same rules as My Account. The customer sees the change on their next visit. No order changes.

= How do I get help? =

Open WooCommerce > Customer Portal (or Tools > Site Health > Info), copy the Diagnostics block and paste it into the support forum. It holds settings, versions and counts, and no customer names, addresses or emails.

= Does it work with the Checkout block? =

Yes, and with the classic [woocommerce_checkout] page. For the Checkout block, see step 3 under Installation.

= Does it work with page caching? =

Yes. Pages that show a customer's job sites send no-cache headers and define DONOTCACHEPAGE, so a page cache does not keep them.

= Why can't I remove a job site? =

"This job site has orders in the store's records, so it can't be removed. Archive it instead." Archive it instead: an archived job site is not offered at checkout, and its orders still show.

= Is there a limit? =

Yes: 200 job sites per customer, of any status, and 100,000 per store. A developer can change them with the perfportal_max_sites_per_customer and perfportal_max_sites filters. When the store is full, customers see "Job sites can't be added right now. Please contact the store."

= Why did checkout say "That job site can't be used. Choose another, or No job site."? =

The job site was archived or removed in another tab during checkout, or it is not the customer's. Choose another job site, or "No job site".

= Why does a CSV cell start with an apostrophe? =

A spreadsheet runs a cell that starts with =, +, -, @, a tab or a carriage return as a formula. So the export puts an apostrophe before such a cell, and the import takes it off again. If a file can't be imported, the page says: "This file can't be imported. Use a CSV exported from this page, up to 100 KB, with the columns name, address_1, city and country."

= Can I hide job sites from some users? =

Yes, with the perfportal_enabled_for_user filter, which a developer adds to the site. There is no setting for it.

= The status line says "Customers can't see their job sites: WooCommerce has no My account page." What do I do? =

"Choose one in WooCommerce → Settings → Advanced." Pick a published My account page there.

= What happens when I deactivate or delete it? =

Deactivating keeps every table and setting; the job-sites links show "not found" until the plugin is active again. Deleting removes its tables and every setting, unless "Keep data when the plugin is deleted" is ticked. Order notes stay with their orders.

== Privacy ==

Logged-in customers can save job sites (a name, a reference, a company and a delivery address, which can be a private home) and link an order to one. The store keeps them until the customer removes the job site, the account is deleted, an erasure request is processed, or the plugin is deleted without "Keep data" ticked. Only that customer and the store's staff can see them. They are included in WordPress's personal data export and erase tools. Customers can export their job sites as a file and import such a file; an imported file is never stored. Order notes name job sites by number only. Nothing is sent to us or to anyone else.

== External services ==

This plugin makes no outside request and loads nothing from another host.

== Changelog ==

= 0.1.0 =
* In development.
* Shop staff can add, edit, archive, restore and remove a customer's job sites, from the order screen.
* Filter WooCommerce → Orders by job site (high-performance and posts order storage): type the start of a job site's name or reference, or `#<id>`; the order screen's Job site box links to that job site's orders.
* The Store API checkout accepts a `new_site` (name and reference) and saves the order's delivery address as a job site, with the same checks as the classic checkout; a refusal stops the order with a message. The Checkout block's control comes next.
* Import job sites: customers add job sites from a CSV file in My Account. The whole file is checked first and nothing is added unless every row passes.
* The link repair: a background job that deletes or corrects order links that drifted (an order deleted or moved to another customer, a job site removed), and starts by itself on activation when links exist.
* The link repair checks every row when a batch stops early for time; a run no longer ends with rows unchecked.
* A job site in a country the store no longer ships to is not offered at checkout, and its edit form asks for the country again; its orders still show.
* The job site edit form's country select switches the state list when a country is chosen, as WooCommerce's own country field does.
* An order that moves to another customer, or becomes a guest order, loses its job site, with a private order note.
* The Orders list has a Job site column, on both the high-performance and the posts order storage: the order's job site, or a dash.
* Order emails can show the job site, when "Show the job site in order emails" is on: one line in HTML and plain text, for the customer and the store.
* Privacy: personal data export and erasure for job sites and their order links, and suggested privacy-policy text.
* Privacy: a deleted user's job sites and order links are removed, on one site, or on every site when the user is deleted from a network.
* On phones, the Job sites list shows each job site's name, and a job site's orders table each order number, in themes whose table styles hid a row's first cell.
* Pages that show a customer's job sites send no-cache headers and define DONOTCACHEPAGE, so page caches do not keep them.
* My Account > Job sites lists the customer's job sites (20 per page, with order counts), their archived job sites, the add and edit forms in WooCommerce's address form markup, and each job site's page with Edit, Archive or Restore, and Remove. The templates can be overridden in the theme's performant-customer-portal/myaccount/ folder.
* Copy diagnostics at the foot of WooCommerce > Customer Portal, and the same fields in Site Health > Info.
* WooCommerce > Customer Portal: a status line and the settings form.
* Job sites can be saved, archived, restored and removed from My Account, with a notice after each.
* The classic checkout offers a Job site select that fills the delivery address; the choice is recorded with the order.
* The Checkout block has a Job site inner block that fills the delivery address and records the choice with the order.
