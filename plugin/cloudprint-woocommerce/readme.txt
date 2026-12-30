=== CloudPrint ===
Tags: woocommerce, packing slips, printing, pdf, hpos
Tested up to: 7.1
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Print A4 packing slips from WooCommerce orders with CloudPrint. Preview the PDF and choose a warehouse printer for each order.

== Description ==

Choose a default printer, change it for a single order and preview each packing slip as a PDF. The plugin works with both classic order storage and High-Performance Order Storage (HPOS).

== Installation ==

1. Use an HTTPS WordPress store with WooCommerce active and PHP 8.1 or later with GD, mbstring and zlib.
2. [Build the installer](https://github.com/cloudprint-me/cloudprint-woocommerce#install) if you have the source code. Upload cloudprint-woocommerce.zip under Plugins > Add Plugin > Upload Plugin and activate CloudPrint.
3. In WooCommerce > CloudPrint > Packing slip template, select a test order and click Preview PDF. No print job is sent.
4. [Connect CloudPrint Agent](https://cloudprint.me/docs/getting-started/) on the computer that can print to your printer.
5. Direct sign-in is not yet available on CloudPrint. To print, [set CPWOO_CONNECTOR_PUBLIC](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/docs/store-guide.md#configure-wordpress) to the HTTPS address supplied by your integration operator.
6. In WooCommerce > CloudPrint, click Connect CloudPrint and approve access. Select the printer by name and computer, then click Save printer.

== Printing ==

Test print sends a real A4 page to the saved printer. Check the destination first. To print an order, open it under WooCommerce > Orders, click Open PDF · A4 and check the document and printer. Click Print packing slip when ready to send it.

A job ID confirms that CloudPrint accepted the job. Check [your account](https://my.cloudprint.me/) and the physical printer for the result. After a timeout, retry from the same order to reuse the original PDF, printer and idempotency key. See the [store guide](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/docs/store-guide.md#recover-a-print-job) for errors and retries.

== External services ==

Printing requires a CloudPrint account and a connected printer. When you connect your store, the configured connection service receives the return URL, interface language and a hash of the configured CloudPrint addresses. It handles sign-in and issues temporary access tokens. The plugin contacts CloudPrint to list printers and submit print jobs.

When you print, the plugin sends CloudPrint the PDF and the selected printer identifier. A PDF may include customer contact details, delivery addresses and order items. Review the document before printing.

* [CloudPrint terms](https://cloudprint.me/docs/legal/terms/)
* [CloudPrint privacy policy](https://cloudprint.me/docs/legal/privacy/)

== License ==

Copyright (c) 2026 CAR SOLUTIONS NETWORK SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ

The original plugin code is licensed under the GNU General Public License, version 2 or later. See the [license](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/LICENSE). The installer includes mPDF under GPL-2.0-only. The combined plugin is distributed under GPL version 2. Other dependencies and fonts retain their own licenses. See the [third-party notices](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/plugin/cloudprint-woocommerce/THIRD_PARTY_NOTICES.txt), the licenses in vendor/ and the [Onest](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/plugin/cloudprint-woocommerce/assets/Onest-OFL.txt) and [Unbounded](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/plugin/cloudprint-woocommerce/assets/Unbounded-OFL.txt) font licenses.
