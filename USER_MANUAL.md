# ICTECH PrestaShop to Shopify Migrator - User Manual

## 1. Overview

This app migrates your store data from **PrestaShop** to **Shopify**. It handles products, categories, brands, customers, orders, discounts, URL redirects, newsletter subscribers, and markets.

---

## 2. Installation

1. Install the app from the Shopify App Store (or via your custom install link).
2. Authorize the app with the requested permissions.
3. The app opens inside your Shopify Admin.

---

## 3. Getting Started

### Step 1: Connect PrestaShop

1. On the **Dashboard** page, enter your **PrestaShop store URL** (e.g. `https://yourstore.com`).
2. Enter your **PrestaShop Webservice API Key**.
3. Click **Test Connection** to verify.
4. If successful, click **Save**.

### Step 2: Configure Settings

The app guides you through these configuration steps:

| Setting | What to do |
|---|---|
| **Language** | Select which PrestaShop languages to migrate |
| **Shop** | Choose which PrestaShop multishop to migrate from |
| **Order States** | Map PrestaShop order statuses to Shopify equivalents |
| **Customer Groups** | Map PrestaShop customer groups to Shopify tags |
| **Location** | Select the target Shopify inventory location |

> All settings can be saved and changed later before running a migration.

---

## 4. Running a Migration

### Preview First

1. Go to the **Migration** page.
2. For each entity (Products, Customers, Orders, etc.), click **Preview**.
3. Review the data that will be migrated.

### Start Migration

1. Click **Start** for the entity you want to migrate.
2. Progress is shown in real-time.
3. You can **Cancel** at any time.

### Filtered Migration

For Products, Customers, and Orders, you can set a date range to migrate only recent data:
- Click **Filtered Preview**, set your date range, then click **Start Filtered**.

---

## 5. Re-migration (Products Only)

If you've already migrated products and need to update them:

1. Click **Preview** on Products again.
2. The app compares your PrestaShop data against the last migration.
3. Items are labelled as:
   - **New** - not migrated before
   - **Updated** - content has changed since last migration
   - **Unchanged** - skipped automatically
4. Click **Re-migrate** to process only new and updated items.

---

## 6. Reports

After each migration run completes or is cancelled:

1. Go to the **Migration** page.
2. Click **Download CSV** or **Download PDF** to get a detailed report.
3. Reports show which items succeeded, failed, and any error messages.

---

## 7. Managing URL Redirects

After migrating products and categories, set up 301 redirects from old PrestaShop URLs to new Shopify URLs:

1. The app can auto-generate redirect mappings.
2. You can also **import/export CSV files** of redirects.
3. Manually add, edit, or delete individual redirects.

---

## 8. Important Notes

- **Orders** are created in Shopify with the same order date, not the current date.
- **Order migration is rate-limited** to avoid Shopify API throttling.
- **Virtual/downloadable products** require placing `ict-bridge.php` in your PrestaShop root directory.
- Migrations run in the background — you can leave the page and come back.
- Items that fail are retried up to 3 times automatically.

---

## 9. Troubleshooting

| Issue | Solution |
|---|---|
| Connection fails | Verify your PrestaShop URL and API key. Ensure the webservice is enabled in PrestaShop back office. |
| "Queue worker offline" | Contact your administrator to restart the queue workers (`./restart-workers.sh`). |
| Migration stuck | Check if the entity has a large number of items. Large migrations take time. |
| Some items failed | Download the report to see specific error messages. Retry the migration. |

---

## 10. Support

For technical issues, contact your system administrator or development team.
