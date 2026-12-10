=== Credit Shop ===
Requires at least: 6.5
Requires PHP: 7.4
License: GPL-2.0-or-later

Sell products with limited stock directly to customers using store credits.

== Description ==

Credit Shop is a standalone WordPress plugin. It manages its own catalog,
stock, customer balances, and transaction history. Customers buy directly
from the shop and earn 10 reward points for every $100 of cumulative spending.

== Installation ==

1. Start a WordPress 6.5+ test site with PHP 7.4+ and a MySQL or MariaDB
   database that supports InnoDB. For XAMPP, start Apache and MySQL.
2. Copy the credit-shop folder into wp-content/plugins/. If an older copy
   under prepaid-wallet is active, deactivate it first. In the WordPress
   admin, go to Plugins > Installed Plugins and activate Credit Shop.
3. Go to Pages > Add New Page. Create a page named Credit Dashboard, add a
   Shortcode block containing `[cs_dashboard]`, and publish the page.
4. Go to Users > All Users, edit demo_customer, and set a test password.
   Sign in as demo_customer in a separate browser session and open the
   published dashboard. A fresh installation starts with $500.00 and 0 points.

Activation creates five site-prefixed InnoDB tables (cs_balances,
cs_products, cs_transactions, cs_purchases, and cs_requests) and adds 10
demo products. The schema version is stored in the cs_db_version option.
Reactivation preserves existing customer balances and product stock.

== Administration ==

* Credit Shop > Products lets administrators manage prices and stock, change
  product visibility, and import products from a CSV file.
* Tools > Credit Shop Adjustments lets administrators credit or debit a
  customer by WordPress user ID. Enter a signed dollar amount and a reason.
  The history records the adjustment and the administrator who made it.
* The `[cs_add_credits]` form adds demo credits to the signed-in
  administrator's own wallet. It is restricted to users with the
  `manage_options` capability. Use Adjustments to credit another user.

== Verification ==

Run the automated checks on a test site with the plugin active. Keep the
seeded Wireless Mouse (SHOP-001) active, priced at $25.00, and stocked at
10 units for the concurrency check. From the plugin directory, run:

    php tests/concurrency-test.php
    php tests/rewards-test.php

The concurrency check starts parallel PHP workers and requires `proc_open`.
It verifies that two buyers requesting seven units get one successful
purchase with three units left, and that two requests with the same token
produce a single $50.00 debit. The rewards check verifies the cumulative
$100 spending thresholds. Each script accepts a path to wp-load.php as an
optional argument. On XAMPP, use `C:\xampp\php\php.exe` if PHP is outside
your PATH. See concurrency-note.txt for the checkout safeguards.

For a browser check on a fresh test site, sign in as demo_customer and use
the dashboard to buy one Wireless Mouse. Confirm the success message, a
$475.00 balance, nine units in stock, and one $25.00 debit in the transaction
history. Confirm that the customer session has no Add Credits form and
that opening the admin Adjustments page is denied.

== Uninstallation ==

Uninstalling preserves the plugin's data by default. To remove the plugin
tables and schema option during uninstall, set `CS_DELETE_DATA_ON_UNINSTALL`
to `true` in wp-config.php before deleting the plugin.
