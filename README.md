# Trendy Windy store

Arabic storefront that resells the Mart catalogue with cash on delivery, with an Arabic/English admin panel at `/admin`. Design documents: `specs/001-reseller-storefront/`.

## Setup

Needs PHP 8.3 (with `redis` and `pcntl`), Composer, Node 24, MySQL 8 and Redis.

```bash
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate   # then set DB_* and MART_API_KEY
php artisan migrate && php artisan storage:link
php artisan make:filament-user                     # every user is an administrator
php artisan mart:sync-towns && php artisan mart:sync-catalog
php artisan test                                   # never calls Mart
```

## Running

Two things must always run, or orders and prices stop updating:

```bash
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1   # crontab
php artisan horizon                                                      # supervised
```

Locally, `php artisan schedule:work` replaces the cron line.

Queued jobs run on Redis through [Horizon](https://laravel.com/docs/horizon); its dashboard is at `/horizon` (open locally, admin sign-in required elsewhere).

## AI agents (MCP)

The store exposes an MCP server over Streamable HTTP at `POST /mcp`, and a local stdio server for AI clients running on the same machine.

Remote clients:

- Put a long random secret in `MCP_TOKEN` and restart the app (and run `php artisan config:cache` in production).
- Point the client at `https://your-store.test/mcp` and send `Authorization: Bearer <MCP_TOKEN>`.
- Requests without the configured token get `401 Unauthorized`; if `MCP_TOKEN` is empty the endpoint stays disabled.

Local clients can run `php artisan mcp:start store` and speak MCP over stdin/stdout.

The tools are `list_categories`, `list_products`, `get_product`, `create_product`, `update_product`, `upload_product_image`, `inspect_import_file`, `preview_product_import`, and `import_products`. Only own products can be created or changed; Mart products are read-only. Spreadsheet tools accept base64-encoded XLSX/CSV content (max 10 MB and 250 rows per call; every row needs a barcode so a retried import updates instead of duplicating; images in the sheet are HTTPS links or `own-products/...` paths from `upload_product_image`), and image uploads accept base64 PNG/JPEG/WebP bytes (max 2 MB). The spreadsheet workflow is inspect → resolve categories/brands/options → preview → import. A 10 MB spreadsheet becomes about 14 MB of JSON, so keep PHP's `post_max_size` and any proxy body limit at 16 MB or more.

Uploaded images that no product uses are deleted by the daily `images:prune` command (after a day's grace), so replaced or abandoned uploads do not pile up.

MCP tools act with administrator privileges, so keep `MCP_TOKEN` private.

## Brands

Brands come with the products: a brand is listed as soon as a product uses its name. `brands:sync` (daily, or "Fetch logos from Mart" on the admin's Brands page) lists new names and downloads missing logos from Mart's public brands page into `storage/app/public/brands`. A logo the admin uploaded is never replaced.

## Facebook shop

Chosen products are offered to Facebook as a feed that Meta reads on a schedule.

- In the admin, open Settings → Facebook shop, switch the sync on and copy the feed link.
- In the products table, switch "Facebook" on for each product to send (or select several and use the bulk action).
- In Meta Commerce Manager: Catalogue → Data sources → Data feed → Scheduled feed, paste the link and choose hourly.

Only chosen products that shoppers can buy now are sent: a sold-out product, or a sold-out option, leaves the feed until it is back in stock. A product with options goes as one item per option. Shoppers order on the website. "New link" in the settings replaces the secret in the address; the old link stops working.

## Going live

- `APP_ENV=production`, `APP_DEBUG=false`, HTTPS with `FORCE_HTTPS=true` (links and assets use https; let the web server redirect http requests), `SESSION_SECURE_COOKIE=true`.
- Set the `MAIL_*` values to a real mail server and `APP_URL` to the public address: every admin is emailed about each new order, at the address in their profile.
- "Forgot password?" on `/admin/login` needs the mail server and Horizon. If mail is broken, `php artisan make:filament-user` creates another admin.
- The app only answers on `APP_URL`'s host (and its subdomains).
- Keep Redis private and persistent (AOF), so queued jobs survive a restart.
- On a server that used the database queue, let it empty before switching.
- `MART_BASE_URL=https://mart.ps` with the `mk_live_` key. Keys never go in git.
- Behind a proxy or CDN, configure trusted proxies, or the per-IP order limit sees one address.
- Confirm with Mart that you may sell through your own website.
- In `/admin` settings: a product's price is Mart's public price when it is first pulled, saved as its special price, and stays until you change it (products pulled before this rule keep following Mart's public price unless you set one); set the store name, contacts and policy pages.
- Back up the database and `storage/app/public`.

## Updating

```bash
git pull && composer install --no-dev --optimize-autoloader && npm ci && npm run build
php artisan migrate --force && php artisan optimize
php artisan horizon:terminate   # the process manager restarts it on the new code
```

## Logs

Syncs, order sends and failed Mart calls are written to `storage/logs/mart-YYYY-MM-DD.log` (14 days kept). Follow it with `tail -f storage/logs/mart-*.log`; look for `ERROR` and `WARNING`.

## How an order moves

Customer confirms → **awaiting review** → you approve → sent to Mart (retried safely until Mart answers). Badges on an order mean: *Unverified*, Mart could not be reached at checkout; *Mart total differs*, call the customer or cancel; *Check in Mart*, Mart already has that reference.
