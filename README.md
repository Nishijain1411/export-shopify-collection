<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).


---

## Shopify Bulk Export Integration

This application includes a bulk export integration with Shopify using the **Shopify Admin GraphQL Bulk Operations API (`bulkOperationRunQuery`)**.

### Required Environment Variables

Add the following to your `.env` file:

```env
SHOPIFY_STORE=noodoll.myshopify.com
SHOPIFY_ADMIN_TOKEN=shpat_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
# Or, for Dev Dashboard custom apps without a static Admin token:
SHOPIFY_CLIENT_ID=
SHOPIFY_CLIENT_SECRET=
SHOPIFY_API_VERSION=2024-10
SHOPIFY_WEBHOOK_SECRET=shpss_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

### Required Shopify App API Scopes

When creating or configuring your app in the Shopify Admin or Dev Dashboard, grant the following **Admin API scopes**:
- **For Export:**
  - `read_products`: Required for accessing collections and collection products.
  - `read_content`: Required for accessing blogs and blog articles.
  - Enable **Allow bulk queries** under *API access requests → Run bulk operations* (Partner/Dev Dashboard).
- **For Import:**
  - `write_products`: Required for creating collections and linking products.
  - `write_content`: Required for creating blogs and articles.
  - Enable **Allow bulk mutations** under *API access requests → Run bulk operations* (Partner/Dev Dashboard).

### Database Setup

Run the migrations to create the persistence tables (`shopify_collections`, `shopify_collection_products`, `shopify_blogs`, `shopify_articles`):

```bash
php artisan migrate
```

### Running the Bulk Export via Artisan

Exports can be run synchronously or dispatched to Laravel's queue:

```bash
# Export both collections and blogs (runs sequentially)
php artisan shopify:export all

# Export only collections
php artisan shopify:export collections

# Export only blogs
php artisan shopify:export blogs

# Dispatch export to the background queue
php artisan shopify:export all --queue

# Check current bulk operation status in Shopify
php artisan shopify:export --status

# Cancel any stuck or in-progress bulk operation in Shopify
php artisan shopify:export --cancel-active

# Export only to CSV (skip DB)
php artisan shopify:export all --no-db

# Persist only to DB (skip CSV)
php artisan shopify:export all --no-csv
```

### Running the Bulk Import via Artisan

Imports use Shopify's **Staged Uploads + GraphQL Bulk Mutation API (`stagedUploadsCreate` + `bulkOperationRunMutation`)** and automatically pick up the latest CSV files in `storage/app/shopify/` unless explicit paths are passed:

```bash
# Dry-run: generate JSONL mutation variable files locally without touching Shopify
php artisan shopify:import all --dry-run

# Import latest collections (+ products) and blogs (+ articles) CSVs into Shopify
php artisan shopify:import all

# Import only collections (auto-matches collection_products CSV)
php artisan shopify:import collections

# Import collections into a different store by resolving product handles to target Product GIDs
php artisan shopify:import collections --resolve-handles

# Import only blogs and articles
php artisan shopify:import blogs

# Specify explicit CSV paths
php artisan shopify:import collections --collections-csv=storage/app/shopify/collections_20261201_074211.csv --products-csv=storage/app/shopify/collection_products_20261201_074211.csv

# Import CSVs into local database tables only (without pushing to Shopify)
php artisan shopify:import all --to-db

# Dispatch import to background queue
php artisan shopify:import all --queue

# Check status of the current Shopify bulk MUTATION operation
php artisan shopify:import --status
```

### Background Queue Worker

When running via `--queue` or via incoming webhooks, start your Laravel queue worker:

```bash
php artisan queue:work --timeout=900
```

### Registering the Shopify Webhook

To process exports automatically when Shopify completes a bulk operation:

1. Webhook endpoint URL: `https://your-domain.com/api/webhooks/shopify/bulk-finish`
2. Topic: `bulk_operations/finish`
3. Format: `JSON`
4. Register either in Shopify Admin (*Settings > Notifications > Webhooks*) or via Shopify CLI / GraphQL mutation `webhookSubscriptionCreate`.
5. Incoming requests are verified with HMAC SHA256 (`VerifyShopifyWebhook` middleware) and automatically trigger `DownloadAndProcessShopifyBulkResultJob`.

### Troubleshooting

- **Operation already in progress**: Shopify only allows **one** bulk operation per shop at a time. Run `php artisan shopify:export --status` to inspect it, or `php artisan shopify:export --cancel-active` to cancel a stuck operation.
- **Empty result (url is null)**: Shopify returns a null URL if 0 records matched the query. The exporter gracefully logs this and completes without error.
- **Download URL Expired**: Shopify download URLs are signed Amazon S3 URLs with a limited lifespan. The job and command download immediately upon completion.
- **Memory consumption**: JSONL files are streamed line-by-line via PHP Generators (`fgets`), and parent-child hierarchies (`__parentId`) are processed without loading entire files into RAM.
- **Storage Location**: Raw JSONL files are stored in `storage/app/shopify/raw/`, and CSV exports are written to `storage/app/shopify/`.
