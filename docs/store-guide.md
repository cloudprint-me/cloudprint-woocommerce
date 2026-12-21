# Set up CloudPrint for WooCommerce

[Build and install the plugin](https://github.com/cloudprint-me/cloudprint-woocommerce#install) · [CloudPrint account](https://my.cloudprint.me/) · [Printer setup](https://cloudprint.me/docs/getting-started/)

## Configure WordPress

Ask your integration operator for the HTTPS address of the connection service. Both your browser and your store must be able to reach it. If you need the address, [contact CloudPrint support](mailto:support@cloudprint.me).

Set `CPWOO_CONNECTOR_PUBLIC` in the PHP environment and reload the PHP workers, or add this line to `wp-config.php` before WordPress loads `wp-settings.php`. Replace the example URL with the address your operator supplied.

```php
define('CPWOO_CONNECTOR_PUBLIC', 'https://connect.example.com');
```

The service handles sign-in. You do not need an API client secret in WordPress. Allow outbound HTTPS from the store to the connection service and the CloudPrint API. The default API is `https://public-api.cloudprint.me` and sign-in opens at `https://my.cloudprint.me`.

Only override `CPWOO_API_URL` and `CPWOO_ACCOUNT_URL` if your operator has configured matching addresses on the connection service. Use the PHP environment or `wp-config.php`. Each value must be an HTTPS origin such as `https://api.example.com:8443`, without credentials, a path, a query or a fragment.

Before changing addresses, resolve pending jobs and disconnect the store. If an address changes while connected, restore the original settings to resume printing. A pending job can only be retried on the original connection service and CloudPrint endpoints.

Store settings require `manage_woocommerce`. To preview or print an order, staff need `edit_shop_order` for that order. Both classic order storage and High-Performance Order Storage (HPOS) work without changing how orders are stored.

## Choose a template

In **WooCommerce → CloudPrint → Packing slip template**, pick a PDF source.

- **CloudPrint** includes the order number, products and quantities. Choose whether to include SKUs, order item details, photos, customer notes and additional product fields. For example, select a test order with two pairs of size L gloves and one box. Click **Preview PDF** and check the size and both quantities. Click **Save template** to apply your changes.
- **WP Overnight** uses **PDF Invoices & Packing Slips for WooCommerce**. Enable packing slips in that plugin and select A4 portrait for every page. Manage the template, language and document permissions there. CloudPrint sends the PDF as generated.

If the order list is empty, create a test order with dummy data in a staging store where you can edit orders. If the browser cannot display the PDF inline, open it in a PDF viewer. Previewing a document does not submit a print job.

**Print language** controls headings on the built-in slip and test page. It defaults to the store language. Changing the interface language leaves the document language and product names unchanged.

## Connect and check a printer

1. Choose a computer that can already print to the device. Install and [connect CloudPrint Agent](https://cloudprint.me/docs/getting-started/) there.
2. In **WooCommerce → CloudPrint**, click **Connect CloudPrint** and approve access to list printers, upload documents and submit print jobs.
3. Match the printer name and computer. Click **Save printer** and verify the name next to **Test printer**. Changing the selection alone leaves the saved printer in use.
4. **Click Test print only if you want to send a real test page.** It contains no order data. Check the job ID and collect the A4 page before printing a customer order.

If the printer is missing, check that the computer is online and connected to the same account. Click **Refresh**. Under **Manage account**, you can disconnect the store or switch accounts. Signing in to the same account keeps the saved printer. Choose a new default after switching accounts.

If the store has no saved addresses for a connection, click **Disconnect store**, then **Connect CloudPrint**. In this case the plugin clears the local credentials without contacting the service to revoke access. Pending jobs stay in the store and cannot be sent through the new connection.

## Print an order

Open **WooCommerce → Orders**, select the order and click **Open PDF · A4** in the CloudPrint panel. Check the order number, contents and destination. Use **Printer for this job** to override the default for this order.

**Print packing slip** submits the document immediately. The job ID confirms acceptance by CloudPrint. Check [your account](https://my.cloudprint.me/) and the printer for the result. Once the order shows an accepted job, submitting the form again does not create another copy.

## Recover a print job

| What happened | What to do |
| --- | --- |
| The preview expired or the account changed | Reopen the order and click **Open PDF · A4**. For a pending job, sign back in to the original account. |
| The request timed out, the service failed or the job ID is missing | Check your account first. Retry from the same order. The plugin reuses the saved PDF, printer and idempotency key, even if the order has changed. If the first request was interrupted, allow up to two minutes before retrying. |
| HTTP 401 or 403 | Reconnect the original account in **WooCommerce → CloudPrint → Manage account** and review the requested permissions. |
| HTTP 409 | Check the original job in your account before taking further action. Keep the pending order record intact. |
| CloudPrint explicitly rejected the document or print options on the first submission (HTTP 400, 413, 415 or 422) | Correct the PDF or choose another printer. Reopen the order and preview it again. A failure to obtain an access token or a rejection after an uncertain result keeps the original job for retry. |
| A job ID appears but no page comes out | Check the job status, the computer, the local print queue and the paper supply. Follow the [troubleshooting guide](https://cloudprint.me/docs/troubleshooting/). |

## Order data

Printing sends CloudPrint the PDF and the selected printer ID. Review documents for customer details before sending them. WordPress keeps a preview for up to 30 minutes, scoped to the order, user, session and account. A pending job stores a separate PDF until a valid receipt replaces it or the first submission is explicitly rejected. Restrict access to the store database, caches and backups.

[Privacy policy](https://cloudprint.me/docs/legal/privacy/) · [Terms](https://cloudprint.me/docs/legal/terms/)

## Verify the installer and update the plugin

From the source directory, run the checks with Docker Compose. These commands create disposable stores, exercise both storage modes and verify a clean installation and replacement of the plugin. They use simulated responses and require no printer or CloudPrint account.

```sh
docker compose build tools
docker compose run --rm -T tools bash dev/check.sh
docker compose run --rm -T tools bash dev/build.sh
docker compose run --rm -T tools sha256sum -c build/SHA256SUMS
```

If the archive exceeds the WordPress upload limit, ask your host to raise the PHP upload and POST size limits.

To update an existing store, upload the new `build/cloudprint-woocommerce.zip` under **Plugins → Add Plugin → Upload Plugin** and confirm the replacement. WordPress keeps the connection, saved printer, template, language and job records in the store database.
