=== Performant Customer Portal for WooCommerce ===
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

Job sites in My Account: customers add, edit, archive, restore and remove their job sites from My Account > Job sites. Each action confirms with a WooCommerce notice, and a customer can only ever act on their own job sites.

== Changelog ==

= 0.1.0 =
* In development.
* Pages that show a customer's job sites send no-cache headers and define DONOTCACHEPAGE, so page caches do not keep them.
* My Account > Job sites lists the customer's job sites (20 per page, with order counts), their archived job sites, the add and edit forms in WooCommerce's address form markup, and each job site's page with Edit, Archive or Restore, and Remove. The templates can be overridden in the theme's performant-customer-portal/myaccount/ folder.
* WooCommerce > Customer Portal: a status line and the settings form.
* Job sites can be saved, archived, restored and removed from My Account, with a notice after each.
