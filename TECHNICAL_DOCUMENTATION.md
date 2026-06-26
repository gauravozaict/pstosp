# ICTECH PrestaShop to Shopify Migrator — Technical Documentation

## 1. Overview

**ICTECHP2SMigrator** is a full-stack Shopify Embedded Admin App that migrates e-commerce data from PrestaShop to Shopify. It handles products (standard, virtual, pack), categories, manufacturers/brands, customers, orders, newsletter subscribers, discounts (cart rules), URL redirects, and sales channels (markets).

### Architecture

```
┌─────────────────────────────────────────────────────────┐
│                    Browser (Shopify Admin)               │
│  Embedded in Shopify Admin iframe via App Bridge         │
└──────────────────┬──────────────────────────────────────┘
                   │ HTTPS (session token auth)
                   ▼
┌─────────────────────────────────────────────────────────┐
│              Laravel Backend (PHP 8.2+)                  │
│  ┌──────────┐  ┌──────────────┐  ┌──────────────────┐  │
│  │  Web      │  │  API Routes  │  │  Queue Worker    │  │
│  │  Routes   │  │  (Sanctum)   │  │  (database)      │  │
│  └────┬─────┘  └──────┬───────┘  └────────┬─────────┘  │
│       │               │                    │             │
│       ▼               ▼                    ▼             │
│  ┌──────────────────────────────────────────────────┐   │
│  │              MySQL Database                       │   │
│  └──────────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────────┘
                   │ HTTP (Guzzle)
                   ▼
┌─────────────────────┐    ┌──────────────────────────────┐
│  PrestaShop API     │    │  Shopify REST + GraphQL API  │
│  (source of truth)  │    │  (destination)               │
└─────────────────────┘    └──────────────────────────────┘
```

### Tech Stack

| Layer | Technology | Version |
|---|---|---|
| Frontend | React + JSX | 18 |
| UI | Shopify Polaris | 13 |
| Build | Vite | 8 |
| State / Data Fetching | TanStack React Query | 5 |
| Backend | Laravel | 11 |
| PHP | PHP | 8.2+ |
| Auth | Shopify Session Tokens (JWT HS256) + Laravel Sanctum | — |
| Database | MySQL (primary), SQLite (dev) | — |
| Queue | Laravel Database Queue | — |
| HTTP Client | Guzzle | 7 |
| JWT | firebase/php-jwt | 6 |

---

## 2. Project Structure

```
/var/www/html/ICTECHP2SMigrator/
├── admin/                          # React SPA (Shopify Embedded App)
│   ├── index.html                  # Entry HTML
│   ├── package.json                # JS dependencies
│   ├── vite.config.js              # Vite config (builds to backend/public/admin/)
│   └── src/
│       ├── main.jsx                # Bootstrap (AppBridge, Polaris, React Query)
│       ├── App.jsx                 # Main UI (~2700+ lines, all migration screens)
│       ├── App.css / index.css / overrides.css
│       ├── api/
│       │   └── client.js           # useApiClient() hook (get/post/downloadBlob)
│       ├── hooks/
│       │   └── useAuthenticatedFetch.js  # Attaches Shopify session token
│       └── shopify/
│           ├── appBridgeContext.js  # App Bridge React context
│           ├── embeddedParams.js    # Preserves shop/host across OAuth
│           └── reauth.js           # OAuth re-auth redirect
│
├── backend/                        # Laravel PHP application
│   ├── artisan                     # Laravel CLI entry point
│   ├── composer.json               # PHP dependencies
│   ├── .env / .env.example         # Environment config
│   ├── routes/
│   │   ├── web.php                 # OAuth, app serving, webhooks
│   │   └── api.php                 # All migration API endpoints
│   ├── app/
│   │   ├── Http/
│   │   │   ├── Controllers/
│   │   │   │   ├── Auth/ShopifyAuthController.php
│   │   │   │   ├── Api/            # 16 API controllers
│   │   │   │   └── Webhooks/       # Compliance + uninstall handlers
│   │   │   ├── Middleware/
│   │   │   │   ├── VerifyShopifySessionToken.php  # JWT validation
│   │   │   │   └── ShopifySecurityHeaders.php      # CSP headers
│   │   │   └── Requests/           # Form request validation
│   │   ├── Jobs/                   # 31 queue job classes
│   │   ├── Models/                 # 11 Eloquent models
│   │   └── Services/
│   │       ├── Migration/          # Product migration services
│   │       ├── Prestashop/         # PrestaShop API client
│   │       ├── Shopify/            # Shopify API client
│   │       ├── DateFilterService.php
│   │       └── QueueHealthService.php
│   ├── database/
│   │   ├── migrations/             # Laravel migration files
│   │   ├── schema/mysql-schema.sql # Full MySQL schema dump
│   │   └── seeders/                # Database seeders
│   ├── config/                     # Laravel config files
│   └── resources/views/            # Blade templates
│
├── shopify.app.toml                # Shopify App CLI config
├── start.sh                        # Dev startup (backend + queue + admin)
├── dev-tunnel.sh                   # Cloudflare tunnel launcher
└── restart-workers.sh              # Queue worker restart script
```

---

## 3. Authentication & Authorization

### 3.1 OAuth Flow (Shopify Auth)

```
User clicks "Install" in Shopify Admin
        │
        ▼
GET /auth/shopify?shop=...&host=...
        │
        ▼
Redirect to Shopify OAuth consent page
        │
        ▼
User approves → POST /auth/shopify/callback
        │
        ▼
Exchange code for permanent access token
Create/update Shop record in DB
Redirect to /app?shop=...&host=...
```

**Controller:** `ShopifyAuthController`  
**Model:** `Shop` (`shops` table) — stores `shop_domain`, encrypted `access_token`, `scopes`, `location_gid`

### 3.2 Session Token Validation (API)

All API routes are protected by `shopify.session_token` middleware (`VerifyShopifySessionToken`):

1. Extract `Bearer` token from `Authorization` header
2. Decode as HS256 JWT with Shopify API secret
3. Validate `aud` (must match API key) and `dest` (must be a valid myshopify.com domain)
4. Load `Shop` model by domain from `dest`
5. Set `$request->attributes->set('shop', $shop)` for downstream controllers

### 3.3 Security Headers

Middleware `ShopifySecurityHeaders` applies CSP, X-Content-Type-Options, and Referrer-Policy headers. CSP allows the app to embed in Shopify Admin frames and load CDN scripts.

---

## 4. Frontend Architecture

### 4.1 Bootstrap (`main.jsx`)

```jsx
// 1. Initialize Shopify App Bridge
// 2. Wrap app in:
//    - Polaris AppProvider (with i18n translations)
//    - React Query QueryClientProvider
//    - AppBridgeContext.Provider
// 3. Render App component
```

The `__APP_CONFIG__` global is injected by the backend's `/app` endpoint and contains `apiKey`, `shop`, `host`.

### 4.2 Main UI (`App.jsx`)

A single-page application (~2700+ lines) containing all migration screens organized as Polaris tabs/cards:

#### Screens / Sections

| Section | Purpose |
|---|---|
| **Connection** | Enter PrestaShop API URL + key, test connection |
| **Language / Shop Selection** | Select source language and PrestaShop shop context |
| **State Mappings** | Map PrestaShop order states, salutations, payment methods, shipping methods → Shopify equivalents |
| **Order Status Mappings** | Map each PrestaShop order state ID to Shopify financial_status, fulfillment_status, order_status |
| **Customer Group Mappings** | Map PrestaShop customer groups → Shopify tags |
| **Location Selection** | Select Shopify inventory location for migration |
| **Migration Previews** | Per entity type: preview data before migration (with pagination) |
| **Filtered Migration** | Date-range filtering for products, customers, orders |
| **Re-migration** | Change detection — shows new/updated/unchanged products based on fingerprints |
| **Migration Execution** | Start/cancel migration per entity, real-time progress via polling status |
| **Reports** | Download CSV/PDF migration reports |

### 4.3 API Client (`api/client.js`)

The `useApiClient()` hook provides:
- `get(url)` — authenticated GET
- `post(url, data)` — authenticated POST
- `downloadBlob(url, filename)` — file download

All requests automatically get the Shopify session token via `useAuthenticatedFetch`.

### 4.4 Vite Build

- Dev server runs on `http://localhost:5173` under `/admin/` base path
- Production build outputs to `backend/public/admin/`
- Proxy configured in Vite to forward `/api/` to the Laravel backend

---

## 5. Backend Architecture

### 5.1 Database Schema — Application Tables

#### `shops`
| Column | Type | Description |
|---|---|---|
| `id` | BIGINT PK | Auto-increment |
| `shop_domain` | VARCHAR(255) UNIQUE | e.g., `mystore.myshopify.com` |
| `access_token` | TEXT (encrypted) | Shopify permanent access token |
| `scopes` | TEXT | Granted OAuth scopes |
| `location_gid` | VARCHAR(255) | Default Shopify location GID |
| `installed_at` / `uninstalled_at` | TIMESTAMP | Install/uninstall tracking |

#### `prestashop_connections`
| Column | Type | Description |
|---|---|---|
| `id` | BIGINT PK | — |
| `shop_id` | BIGINT FK → shops.id | One connection per shop |
| `api_url` | VARCHAR(255) | PrestaShop API base URL |
| `api_key` | TEXT (encrypted) | PrestaShop API key |
| `debug_mode` | BOOLEAN | Enable debug logging |
| `language_config` | JSON | Language/translation preferences |

#### `migration_runs`
| Column | Type | Description |
|---|---|---|
| `id` | BIGINT PK | — |
| `shop_id` | BIGINT FK → shops.id | — |
| `type` | VARCHAR(255) | Entity type: products, categories, customers, orders, etc. |
| `status` | VARCHAR(255) | pending, running, finished, failed, cancelled |
| `shopify_location_gid` | VARCHAR(255) | Target inventory location |
| `redirect_config` | JSON | URL redirect generation config |
| `report_path` | VARCHAR(255) | Path to generated report file |
| `processed` / `succeeded` / `failed` | INT UNSIGNED | Counters |
| `started_at` / `finished_at` | TIMESTAMP | Run timing |

#### `migration_items`
| Column | Type | Description |
|---|---|---|
| `id` | BIGINT PK | — |
| `migration_run_id` | BIGINT FK → migration_runs.id | Parent run |
| `entity_type` | VARCHAR(255) | e.g., product, category, customer |
| `source_id` | VARCHAR(255) | PrestaShop source entity ID |
| `shopify_gid` | VARCHAR(255) | Shopify GID of created entity |
| `status` | VARCHAR(255) | pending, processing, succeeded, failed, skipped |
| `fingerprint` | VARCHAR(64) | Content hash for change detection |
| `error_message` | TEXT | Error details on failure |
| `error_context` | JSON | Additional error metadata |

#### `shopify_id_mappings`
| Column | Type | Description |
|---|---|---|
| `shop_id` | BIGINT FK → shops.id | — |
| `entity_type` | VARCHAR(255) | Entity type |
| `source_id` | VARCHAR(255) | PrestaShop source ID |
| `shopify_gid` | VARCHAR(255) | Shopify destination GID |
| *(unique: shop_id + entity_type + source_id)* | | |

#### `shopify_media_mappings`
| Column | Type | Description |
|---|---|---|
| `shop_id` | BIGINT FK | — |
| `source_type` | VARCHAR(255) | Image type |
| `prestashop_product_id` / `prestashop_image_id` | VARCHAR(255) | Source identifiers |
| `shopify_product_id` / `shopify_media_id` | VARCHAR(255) | Destination identifiers |
| `status` | VARCHAR(255) | pending, completed, failed |
| `retry_count` | TINYINT | Retry attempt counter |

#### Mapping Tables
- `state_mappings` — Maps PrestaShop order_state / salutations / payment_methods / shipping_methods → Shopify equivalents
- `order_status_mappings` — Maps PrestaShop order state IDs → Shopify financial_status + fulfillment_status + order_status
- `customer_group_mappings` — Maps PrestaShop customer groups → Shopify tags
- `url_redirect_mappings` — Tracks 301 redirect creation for migrated URLs

### 5.2 Routes

#### Web Routes (`routes/web.php`)

| Method | Path | Handler | Purpose |
|---|---|---|---|
| GET | `/` | Redirect → `/app` | Root redirect |
| GET | `/auth/shopify` | `ShopifyAuthController@redirectToShopify` | Initiate OAuth |
| GET | `/auth/shopify/callback` | `ShopifyAuthController@handleCallback` | OAuth callback |
| GET | `/app` | `ShopifyAuthController@app` | Serve embedded SPA |
| GET | `/privacy`, `/terms` | Blade views | Legal pages |
| POST | `/webhooks/compliance` | `ComplianceWebhookController` | GDPR compliance |
| POST | `/webhooks/uninstalled` | `AppUninstalledWebhookController` | App cleanup |

#### API Routes (`routes/api.php`) — All require `shopify.session_token`

**Throttle groups:** `api` (120/min), `migration` (600/min)

| Prefix | Endpoints | Controller |
|---|---|---|
| `/me` | GET | `ShopifyController@me` |
| `/shopify/locations` | GET, POST | `ShopifyController` |
| `/queue/health` | GET | `QueueHealthController` |
| `/prestashop-connection` | GET, POST | `PrestashopConnectionController` |
| `/prestashop-languages` | GET | `PrestashopConnectionController` |
| `/prestashop-shops` | GET | `PrestashopConnectionController` |
| `/state-mappings` | GET, POST | `StateMappingController` |
| `/order-statuses` | GET | `OrderStatusMappingController@index` |
| `/order-statuses/mappings` | POST | `OrderStatusMappingController@store` |
| `/customer-groups` | GET | `CustomerGroupMappingController@index` |
| `/customer-groups/mappings` | POST | `CustomerGroupMappingController@store` |
| `/assignments/entities` | GET | `AssignmentController@entities` |
| `/assignments/mappings` | POST | `AssignmentController@saveMappings` |
| `/migration/products/*` | preview, preview-filtered, status, start, start-filtered, cancel | `MigrationController` |
| `/migration/categories/*` | preview, status, start, cancel | `CategoryMigrationController` |
| `/migration/manufacturers/*` | preview, status, start, cancel | `ManufacturerMigrationController` |
| `/migration/customers/*` | preview, preview-filtered, status, start, start-filtered, cancel | `CustomerMigrationController` |
| `/migration/orders/*` | preview, preview-filtered, status, start, start-filtered, cancel | `OrderMigrationController` |
| `/migration/newsletter/*` | preview, status, start, cancel | `NewsletterMigrationController` |
| `/migration/discounts/*` | preview, status, start, cancel | `DiscountMigrationController` |
| `/migration/url-redirects/*` | preview, status, start, cancel, download-csv, mappings CRUD | `UrlRedirectMigrationController` |
| `/migration/markets/*` | preview, status, start, cancel | `MarketMigrationController` |
| `/migration/runs/{run}/report` | GET | `MigrationRunReportController` |
| `/migration/runs/{run}/report-pdf` | GET | `MigrationRunReportController` |

### 5.3 Controllers

#### Auth
| Controller | Key Methods |
|---|---|
| `ShopifyAuthController` | `redirectToShopify()`, `handleCallback()`, `app()` |

#### API
| Controller | Key Methods | Purpose |
|---|---|---|
| `ShopifyController` | `me()`, `locations()`, `saveLocation()` | Shop info + location management |
| `PrestashopConnectionController` | `show()`, `store()`, `languages()`, `shops()` | PrestaShop API connection CRUD + discovery |
| `StateMappingController` | `show()`, `store()` | Get/set state mappings |
| `OrderStatusMappingController` | `index()`, `store()` | Get/set order status mappings |
| `CustomerGroupMappingController` | `index()`, `store()` | Get/set customer group mappings |
| `AssignmentController` | `entities()`, `saveMappings()` | Entity assignment mappings |
| `QueueHealthController` | `show()` | Check queue worker status |
| `MigrationController` | `preview()`, `previewFiltered()`, `status()`, `start()`, `startFiltered()`, `cancel()` | Product migration |
| `CategoryMigrationController` | `preview()`, `status()`, `start()`, `cancel()` | Category migration |
| `ManufacturerMigrationController` | `preview()`, `status()`, `start()`, `cancel()` | Manufacturer/brand migration |
| `CustomerMigrationController` | `preview()`, `previewFiltered()`, `status()`, `start()`, `startFiltered()`, `cancel()` | Customer migration |
| `OrderMigrationController` | `preview()`, `previewFiltered()`, `status()`, `start()`, `startFiltered()`, `cancel()` | Order migration |
| `NewsletterMigrationController` | `preview()`, `status()`, `start()`, `cancel()` | Newsletter subscriber migration |
| `DiscountMigrationController` | `preview()`, `status()`, `start()`, `cancel()` | Discount/cart rule migration |
| `UrlRedirectMigrationController` | `preview()`, `status()`, `start()`, `cancel()`, `downloadMappingsCsv()`, `listMappings()`, `exportMappings()`, `importMappings()`, `deleteMapping()` | URL redirect migration |
| `MarketMigrationController` | `preview()`, `status()`, `start()`, `cancel()` | Sales channel/market migration |
| `MigrationRunReportController` | `download()`, `downloadPdf()` | Report generation |

#### Webhooks
| Controller | Purpose |
|---|---|
| `ComplianceWebhookController` | Handles `customers/data_request`, `customers/redact`, `shop/redact` |
| `AppUninstalledWebhookController` | Cleans up shop data on uninstall |

### 5.4 Trait: `RespondsAndContinues`

Used by migration controllers to send an HTTP 202 response immediately and continue processing asynchronously via Laravel's `afterResponse` callback.

```php
return $this->respondAndContinue(
    response()->json(['run_id' => $run->id, 'status' => $run->status], 202),
    fn () => $this->service->dispatchRun($run),
);
```

---

## 6. Migration System — Job Queue Architecture

### 6.1 Pattern: Fan-Out via Database Queue

```
User clicks "Start Migration"
        │
        ▼
Controller validates + creates MigrationRun (status: pending)
        │
        ▼
respondAndContinue → Dispatches Run Job
        │
        ▼
┌─────────────────────────────┐
│   RunProductMigrationJob    │  (paginates through PrestaShop)
│   RunCategoryMigrationJob   │
│   RunCustomerMigrationJob   │
│   RunOrderMigrationJob      │
│   RunManufacturerMigrationJob │
│   RunNewsletterMigrationJob │
│   RunDiscountMigrationJob   │
│   RunMarketMigrationJob     │
│   RunUrlRedirectMigrationJob│
└──────────┬──────────────────┘
           │ foreach entity:
           ▼
┌──────────────────────────────────┐
│  ProcessProductMigrationItemJob  │  (individual entity migration)
│  ProcessCategoryMigrationItemJob │
│  ProcessCustomerMigrationItemJob │  (directly in run job)
│  ProcessOrderMigrationItemJob     │
│  ProcessManufacturerMigrationItemJob│
│  ProcessNewsletterRecipientJob   │
│  ProcessUrlRedirectItemJob       │
│  ProcessMarketMigrationItemJob   │
└──────────────────────────────────┘
           │
           ▼
┌──────────────────────────────────┐
│  FinalizeProductMigrationRunJob  │  (generates report, marks run finished)
│  FinalizeCategoryMigrationRunJob │
│  FinalizeOrderMigrationRunJob    │
│  FinalizeManufacturerMigrationRunJob │
│  FinalizeNewsletterMigrationRunJob │
│  FinalizeUrlRedirectMigrationRunJob│
│  FinalizeMarketMigrationRunJob   │
└──────────────────────────────────┘
```

### 6.2 Run Jobs

Each **Run Job** handles one entity type for one migration run:

| Job | Behavior |
|---|---|
| `RunProductMigrationJob` | Paginates PrestaShop products via API, dispatches `ProcessProductMigrationItemJob` per parent product. Supports re-migration (change detection via fingerprints). |
| `RunCustomerMigrationJob` | Paginates customers, processes each synchronously within the job. |
| `RunOrderMigrationJob` | Paginates orders with date filters, dispatches `ProcessOrderMigrationItemJob` per order. |
| `RunCategoryMigrationJob` | Builds category tree hierarchy from PrestaShop, dispatches items. |
| `RunManufacturerMigrationJob` | Paginates manufacturers, dispatches items. |
| `RunNewsletterMigrationJob` | Paginates newsletter subscribers, dispatches items. |
| `RunDiscountMigrationJob` | Paginates cart rules/discounts, dispatches items. |
| `RunMarketMigrationJob` | Reads sales channels, dispatches items. |
| `RunUrlRedirectMigrationJob` | Generates redirects from product/category URL changes. |

### 6.3 Process Jobs

Each **Process Job** handles a single entity migration:

| Job | Migration Logic |
|---|---|
| `ProcessProductMigrationItemJob` | Maps PrestaShop product → Shopify GraphQL mutation. Handles: variants (up to 100), images (via `ProcessProductImageJob`), features (as metafields), stock, translations, product type, SEO, categories, tags, virtual/pack products. |
| `ProcessCategoryMigrationItemJob` | Creates/updates Shopify collections (smart/custom) from PrestaShop categories. |
| `ProcessManufacturerMigrationItemJob` | Creates Shopify brands/manufacturers. |
| `ProcessOrderMigrationItemJob` | Creates Shopify orders with line items, payments, shipping, status mapping. |
| `ProcessNewsletterRecipientJob` | Adds subscribers to Shopify Marketing Events. |
| `ProcessUrlRedirectItemJob` | Creates Shopify 301 URL redirects. |
| `ProcessMarketMigrationItemJob` | Creates Shopify markets/sales channels. |
| `ProcessProductImageJob` | Downloads from PrestaShop, uploads to Shopify via `fileCreate` GraphQL mutation. Tracks retries in `shopify_media_mappings`. |

### 6.4 Finalize Jobs

Each **Finalize Job** runs after all items in a run are processed:
- Generates CSV report of migration results
- Generates PDF report (for finished/cancelled runs)
- Marks the `MigrationRun` as `finished`

### 6.5 Re-migration & Change Detection

Products support **re-migration** — the system can detect what changed since the last successful run:

1. A `fingerprint` (SHA-256 hash) is computed for each product's payload
2. On preview, the fingerprint is compared with the previous run's fingerprint
3. Products are classified as: `new` (no prior fingerprint), `unchanged` (same fingerprint), or `updated` (different fingerprint)
4. Field-level change details are computed by comparing stored snapshots with current values
5. Only changed/new products are shown in re-migration preview

### 6.6 Queue Configuration

| Config | Value |
|---|---|
| Queue driver | `database` |
| Retry after | 1200 seconds (20 min) |
| Max retries (worker) | 3 |
| Worker sleep | 1 second |
| Worker timeout | 1200 seconds |

The `QueueHealthService` probes the queue by dispatching a `QueueProbeJob` that writes to cache, confirming the worker is alive.

---

## 7. External API Integrations

### 7.1 PrestaShop API (Source)

**Client:** `app/Services/Prestashop/PrestashopClient.php`

- Uses PrestaShop's REST webservice API (XML + JSON)
- Authentication via API key passed in URL
- Supports multi-shop context via `shopContextId`
- Extracts language-aware values via `extractLanguageValue()`
- Key methods:
  - `searchProducts()` — Paginated product listing with associations
  - `fetchVariantChildren()` — Product combinations (variants)
  - `fetchCategoryById()` — Single category with name
  - `searchCategories()` / `searchCustomers()` / `searchOrders()` / etc.
  - `downloadImage()` — Fetch product image binary

### 7.2 Shopify API (Destination)

**Client:** `app/Services/Shopify/`

- Uses Shopify GraphQL Admin API (version 2026-04)
- REST API for order creation (legacy endpoint)
- Authentication via permanent access token stored in `shops.access_token`
- Rate limiting:
  - Configurable base delay, max delay, jitter
  - Shop-level throttle escalation support
  - GraphQL cost tracking via `Extensions` header
  - Configurable concurrency (orders: 1, others: parallel with throttles)
- Key GraphQL mutations:
  - `productCreate` / `productUpdate`
  - `productSet` (media management)
  - `collectionCreate` / `collectionUpdate`
  - `fileCreate` (image upload)
  - `urlRedirectCreate`
  - `marketCreate`
- Key REST endpoints:
  - `POST /admin/api/{version}/orders.json`
  - `POST /admin/api/{version}/customers.json`

### 7.3 Shopify App Configuration (`shopify.app.toml`)

| Setting | Value |
|---|---|
| Client ID | `5d25d11a8e98042d428c0027a8c39d64` |
| App name | `ICTECHP2SMigrator` |
| Embedded | `true` |
| API version | `2026-04` |
| Scopes | `read_products, write_products, read_inventory, write_inventory, read_locations, write_customers, write_orders, read_publications, write_publications, read_online_store_navigation, write_online_store_navigation, write_discounts, read_discounts, write_files, read_translations, write_translations, read_locales, write_locales, read_markets, write_markets` |

---

## 8. Deployment & Operations

### 8.1 Requirements

- PHP 8.2+ with extensions: `json`, `mbstring`, `mysql`, `xml`, `curl`, `gd`
- Composer
- Node.js 18+ (for admin build)
- MySQL 8+ (or SQLite for development)

### 8.2 Environment Variables (`.env`)

| Key | Description |
|---|---|
| `APP_URL` | Backend public URL |
| `SHOPIFY_API_KEY` | Shopify app API key |
| `SHOPIFY_API_SECRET` | Shopify app API secret |
| `SHOPIFY_SCOPES` | OAuth scopes |
| `SHOPIFY_API_VERSION` | Shopify API version |
| `DB_*` | Database connection config |
| `QUEUE_CONNECTION` | Must be `database` |
| `BYpass_ORDER_PREREQUISITES` | Skip order dependency checks |
| `SHOPIFY_ORDER_RATE_LIMIT_*` | Order migration rate limiting |
| `AWS_*` | S3 for file storage (optional) |

### 8.3 Setup

```bash
# Backend
cd backend
composer install
cp .env.example .env
# Edit .env with your settings
php artisan key:generate
php artisan migrate

# Frontend
cd admin
npm install

# Build frontend for production
cd admin
npm run build
# Output goes to backend/public/admin/

# Start everything (dev)
./start.sh
```

### 8.4 Running

**Development:**
- `./start.sh` — Starts Laravel dev server + queue worker + Vite dev server
- `./dev-tunnel.sh` — Creates Cloudflare tunnel for HTTPS
- `./restart-workers.sh` — Restarts queue workers

**Production:**
- Web server: Point to `backend/public/`
- Queue: `php artisan queue:work --queue=default --sleep=1 --tries=3 --timeout=1200`
- Scheduler: `* * * * * php artisan schedule:run`

### 8.5 Queue Workers

The system requires at least one running queue worker. The `start.sh` script starts a worker automatically. The `restart-workers.sh` script can be used to restart workers on demand.

Queue health is checked before migration starts via `QueueHealthService::probe()` — if the worker is offline, migration is blocked with a 409 error.

---

## 9. Entity Migration Details

### 9.1 Products

| PrestaShop → | Shopify |
|---|---|
| Product (parent) | Product with variants |
| Combinations (children) | Product variants (max 100) |
| Images | Media (via `fileCreate` GraphQL) |
| Features | Metafields |
| Categories | Collection membership |
| Manufacturers | Vendor field |
| Stock | Inventory quantities at location |
| Tags | Product tags |
| SEO fields | SEO title + description |
| Virtual products | Configured via mode: script/manual/skip |
| Pack products | Special handling |
| `cache_is_pack` = 1 | Pack product type |
| `is_virtual` = 1 | Virtual product type |

**Preview:** Shows paginated product list with variant/option counts, media count, categories, change status (for re-migration), and payload size.

### 9.2 Categories

PrestaShop categories → Shopify collections (smart or custom). Hierarchy is preserved.

### 9.3 Manufacturers

PrestaShop manufacturers → Shopify product vendors. Products are updated to reference the migrated vendor via `SyncProductVendorsFromManufacturersJob`.

### 9.4 Customers

PrestaShop customers → Shopify customers. Customer group is applied as a tag based on mappings.

### 9.5 Orders

PrestaShop orders → Shopify orders. Order status is mapped to Shopify's financial_status + fulfillment_status. Rate-limited with configurable delays and concurrency.

### 9.6 Newsletter Subscribers

PrestaShop newsletter subscribers → Shopify Marketing Event recipients.

### 9.7 Discounts

PrestaShop cart rules → Shopify discounts (via `discountCreate` GraphQL mutation).

### 9.8 URL Redirects

Generates 301 URL redirects in Shopify based on old/new URL mappings. Supports:
- Auto-generation from product/category migration
- CSV import/export of mappings
- Manual CRUD via API

### 9.9 Markets

PrestaShop multishop data → Shopify Markets/sales channels.

---

## 10. Error Handling & Reporting

### 10.1 Migration Run Statuses

| Status | Description |
|---|---|
| `pending` | Run created but not started |
| `running` | Items are being processed |
| `finished` | All items processed successfully |
| `failed` | Run encountered a fatal error |
| `cancelled` | User cancelled the run |

### 10.2 Migration Item Statuses

| Status | Description |
|---|---|
| `pending` | Waiting to be processed |
| `processing` | Currently being migrated |
| `succeeded` | Migrated successfully |
| `failed` | Migration failed (error in `error_message`) |
| `skipped` | Skipped (e.g., unchanged in re-migration) |

### 10.3 Failure Handling

- Individual item failures are captured in `migration_items.error_message` and `error_context`
- The top 10 recent failures are returned in the status endpoint
- Items are retried up to 3 times (configurable via queue worker `--tries`)
- Media uploads have their own retry tracking in `shopify_media_mappings.retry_count`

### 10.4 Reporting

After a run completes (or is cancelled), reports are generated:
- **CSV report:** Downloadable via `/api/migration/runs/{run}/report`
- **PDF report:** Downloadable via `/api/migration/runs/{run}/report-pdf`
- Reports include: entity ID, status, error messages, source IDs, and Shopify GIDs

---

## 11. Webhooks

### 11.1 Compliance Webhooks (GDPR)

| Topic | Handler | Action |
|---|---|---|
| `customers/data_request` | `ComplianceWebhookController` | Returns customer data from shop |
| `customers/redact` | `ComplianceWebhookController` | Removes customer PII |
| `shop/redact` | `ComplianceWebhookController` | Removes all shop data |

### 11.2 App Uninstalled

| Topic | Handler | Action |
|---|---|---|
| `app/uninstalled` | `AppUninstalledWebhookController` | Sets `uninstalled_at` on shop, marks for cleanup |

---

## 12. Key Environment Configurations

### Shopify Rate Limiting (Orders)

| Variable | Default | Description |
|---|---|---|
| `SHOPIFY_ORDER_RATE_LIMIT_BASE_DELAY` | 3 | Base delay in seconds between order writes |
| `SHOPIFY_ORDER_RATE_LIMIT_MAX_DELAY` | 15 | Max delay before escalation |
| `SHOPIFY_ORDER_RATE_LIMIT_JITTER_MAX` | 5 | Random jitter added to delays |
| `SHOPIFY_ORDER_WRITE_CONCURRENCY` | 1 | Concurrent order writes (1 = serial) |
| `SHOPIFY_ORDER_SHOP_LEVEL_THROTTLE_MAX` | 6 | Max shop-level throttle before cooldown |
| `SHOPIFY_ORDER_MIN_INTERVAL_SECONDS` | 0 | Minimum interval between writes (12 for trial stores) |

### Product Migration

| Config | Description |
|---|---|
| `virtual_products_mode` | `script` (auto-create), `manual` (skip + warn), `skip` (omit) |
| Fingerprinting | SHA-256 hash of product payload for change detection |
| Max variants | 100 (Shopify limit) |
| Max options | 3 (Shopify limit) |

---

## 13. File Locations Summary

| Purpose | Path |
|---|---|
| Frontend source | `admin/src/` |
| Frontend entry | `admin/src/main.jsx` |
| Frontend main UI | `admin/src/App.jsx` |
| API client | `admin/src/api/client.js` |
| Backend API routes | `backend/routes/api.php` |
| Backend web routes | `backend/routes/web.php` |
| Migration controllers | `backend/app/Http/Controllers/Api/` |
| Auth controller | `backend/app/Http/Controllers/Auth/ShopifyAuthController.php` |
| Webhook controllers | `backend/app/Http/Controllers/Webhooks/` |
| Session middleware | `backend/app/Http/Middleware/VerifyShopifySessionToken.php` |
| CSP middleware | `backend/app/Http/Middleware/ShopifySecurityHeaders.php` |
| Queue jobs | `backend/app/Jobs/` |
| Eloquent models | `backend/app/Models/` |
| PrestaShop client | `backend/app/Services/Prestashop/` |
| Shopify client | `backend/app/Services/Shopify/` |
| Migration services | `backend/app/Services/Migration/` |
| Database schema | `backend/database/schema/mysql-schema.sql` |
| Database migrations | `backend/database/migrations/` |
| Shopify app config | `shopify.app.toml` |
| Env template | `backend/.env.example` |
| Dev startup | `start.sh` |
| Tunnel script | `dev-tunnel.sh` |
| Worker restart | `restart-workers.sh` |

---

## 14. API Flow Diagrams

### 14.1 Connection Setup

```
User ──► GET /api/me ──► Backend returns shop info
  │
  ├─► POST /api/prestashop-connection {api_url, api_key}
  │     └─► Backend stores encrypted connection
  │
  ├─► GET /api/prestashop-languages
  │     └─► Backend fetches from PrestaShop API
  │
  ├─► GET /api/prestashop-shops
  │     └─► Backend fetches from PrestaShop API
  │
  ├─► GET /api/shopify/locations
  │     └─► Backend fetches from Shopify API
  │
  └─► POST /api/state-mappings / order-statuses / customer-groups
        └─► Backend stores mapping config
```

### 14.2 Product Migration Lifecycle

```
User clicks "Preview Products"
  │
  └─► POST /api/migration/products/preview {location_gid, page, limit}
        └─► Backend:
              1. Load PrestaShop connection
              2. Call PrestaShop API: searchProducts(page, limit)
              3. For each parent product:
                 a. Fetch variant children
                 b. Resolve default category name
                 c. Map payload via ProductPayloadMapper
                 d. Compute fingerprint
                 e. Compare with previous fingerprint (re-migration)
                 f. Build change details
              4. Return paginated preview items

User clicks "Start Migration"
  │
  └─► POST /api/migration/products/start {location_gid}
        └─► Backend:
              1. Check queue health (probe)
              2. Create MigrationRun (status: pending)
              3. Return 202 (Accepted)
              4. After response: dispatch RunProductMigrationJob

Queue Worker picks up RunProductMigrationJob
  │
  └─► 1. Set run status → 'running'
       2. Paginate PrestaShop products
       3. For each product:
          a. Create MigrationItem (status: pending)
          b. Dispatch ProcessProductMigrationItemJob
       4. When all items dispatched:
          Dispatch FinalizeProductMigrationRunJob

ProcessProductMigrationItemJob
  │
  ├─► Map product data to Shopify GraphQL payload
  ├─► Check for existing mapping (dedup)
  ├─► Call productCreate / productUpdate mutation
  ├─► Dispatch ProcessProductImageJob for each image
  ├─► Store Shopify GID in shopify_id_mappings
  ├─► Update MigrationItem → 'succeeded' (or 'failed')
  └─► Update MigrationRun counters

User polls for status:
  └─► GET /api/migration/products/status
        └─► Returns run progress (processed/succeeded/failed)
```
