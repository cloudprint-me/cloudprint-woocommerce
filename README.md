<a href="https://cloudprint.me/"><img src="https://raw.githubusercontent.com/cloudprint-me/.github/main/assets/logo.svg" alt="CloudPrint" width="56" height="56"></a>

# CloudPrint for WooCommerce

[![CI](https://github.com/cloudprint-me/cloudprint-woocommerce/actions/workflows/ci.yml/badge.svg?branch=main&event=push)](https://github.com/cloudprint-me/cloudprint-woocommerce/actions/workflows/ci.yml?query=branch%3Amain) [![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/) [![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/LICENSE)
[![Coverage 87.62%](https://img.shields.io/badge/coverage-87.62%25-blue)](https://github.com/cloudprint-me/cloudprint-woocommerce/actions/workflows/ci.yml?query=branch%3Amain)

Preview an A4 packing slip on a WooCommerce order and send it to a warehouse printer. Use the store’s default printer or choose one for a single job. Works with classic order storage and HPOS.

[Store guide](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/docs/store-guide.md) · [Documentation](https://cloudprint.me/docs/) · [Account](https://my.cloudprint.me/) · [Troubleshooting](https://cloudprint.me/docs/troubleshooting/)

![WooCommerce sends a PDF to CloudPrint. CloudPrint Agent delivers the job to the selected printer.](https://raw.githubusercontent.com/cloudprint-me/.github/main/assets/print-flow.jpg)

## Install

You need WordPress over HTTPS, active WooCommerce and PHP 8.1+ with GD, mbstring and zlib. For printing, get the HTTPS connection service URL from your integration operator or [CloudPrint support](mailto:support@cloudprint.me).

Build the installer with Git, Docker and Docker Compose. If you already have the source, run the last two commands from its root.

```sh
git clone --depth 1 https://github.com/cloudprint-me/cloudprint-woocommerce.git
cd cloudprint-woocommerce
docker compose build tools
docker compose run --rm -T tools bash dev/build.sh
```

In WordPress, go to **Plugins → Add Plugin → Upload Plugin**. Upload **`build/cloudprint-woocommerce.zip`** and activate **CloudPrint**. The GitHub source ZIP lacks the bundled PDF libraries.

## Preview without printing

Open **WooCommerce → CloudPrint → Packing slip template**. Select **CloudPrint**, choose a test order and click **Preview PDF**. Check the items and quantities. This works before you connect a printer and sends no print job.

## Connect your store

1. [Connect CloudPrint Agent](https://cloudprint.me/docs/getting-started/) on a computer that can already print to the warehouse printer.
2. [Set `CPWOO_CONNECTOR_PUBLIC`](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/docs/store-guide.md#configure-wordpress) to the HTTPS address from your operator.
3. In **WooCommerce → CloudPrint**, choose your account region, click **Connect CloudPrint** and approve access for the same account. Select the printer by name and computer, then click **Save printer**.

![Install CloudPrint Agent, link the computer to your account and select a printer.](https://raw.githubusercontent.com/cloudprint-me/.github/main/assets/agent-setup.jpg)

## Print and verify

Check the saved printer. When ready, click **Test print** once. **This sends a real A4 page** without customer data. Collect it at the printer.

For an order, go to **WooCommerce → Orders**, open the order and click **Open PDF · A4**. Check the document and **Printer for this job**. Click **Print packing slip** only when ready to send it.

A job ID confirms that CloudPrint accepted the job. Check the [job status in your account](https://my.cloudprint.me/) and the physical output. After a timeout, [retry from the same order](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/docs/store-guide.md#recover-a-print-job) to reuse its original PDF, printer and idempotency key.

[Templates and WP Overnight](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/docs/store-guide.md#choose-a-template) · [Changelog](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/CHANGELOG.md) · [Issues](https://github.com/cloudprint-me/cloudprint-woocommerce/issues) · [Security](https://github.com/cloudprint-me/.github/blob/main/SECURITY.md)

## License

Copyright © 2026 CAR SOLUTIONS NETWORK SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ

The original code, build tools and tests use [GPL version 2 or later](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/LICENSE). The installer bundles [mPDF](https://github.com/mpdf/mpdf/blob/v8.3.2/LICENSE.txt) under GPL-2.0-only, so the combined plugin is distributed under GPL version 2. See [third-party notices](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/plugin/cloudprint-woocommerce/THIRD_PARTY_NOTICES.txt) and the SIL Open Font License for [Onest](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/plugin/cloudprint-woocommerce/assets/Onest-OFL.txt) and [Unbounded](https://github.com/cloudprint-me/cloudprint-woocommerce/blob/main/plugin/cloudprint-woocommerce/assets/Unbounded-OFL.txt).
