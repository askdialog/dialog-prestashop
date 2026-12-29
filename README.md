# AskDialog PrestaShop Module

AskDialog integrates conversational AI into PrestaShop stores, enabling intelligent product recommendations and customer support through an AI-powered chat interface.

## Features

- Export product catalog and CMS pages to Dialog AI platform
- Real-time product data API for AI queries
- Frontend SDK, styled from the Dialog dashboard
- Export status monitoring
- Multi-language and multi-shop support

## Installation

1. Upload the module to `/modules/askdialog/`
2. Install via PrestaShop back office
3. Configure API keys in module settings

## Configuration

The module requires two API keys:

- **Private API Key**: Used for catalog exports and status monitoring
- **Public API Key**: Used for public data access by Dialog AI

These keys are provided by Dialog when setting up your organization.

## API Documentation

All endpoints require authentication via the `Authorization` header:

```
Authorization: Token YOUR_API_KEY
```

### Public API Endpoints

Base URL: `https://your-shop.com/module/askdialog/api`

#### Get Catalog Data

Returns the complete product catalog with categories, prices, and availability.

```bash
GET /module/askdialog/api?action=getCatalogData
Authorization: Token YOUR_PUBLIC_API_KEY
```

#### Get Language Data

Returns available languages configured in the shop.

```bash
GET /module/askdialog/api?action=getLanguageData
Authorization: Token YOUR_PUBLIC_API_KEY
```

#### Get Single Product

Returns detailed information for a specific product.

```bash
GET /module/askdialog/api?action=getProductData&id_product=123
Authorization: Token YOUR_PUBLIC_API_KEY
```

Parameters:
- `id_product` (required): Product ID
- `locale` (optional): Language locale
- `country_code` (optional): Country code for tax calculation

#### Get Category Data

Returns the category tree structure.

```bash
GET /module/askdialog/api?action=getCategoryData
Authorization: Token YOUR_PUBLIC_API_KEY
```

### Export API Endpoints

Base URL: `https://your-shop.com/module/askdialog/feed`

#### Trigger Catalog Export

Initiates export of catalog and CMS data to S3. Returns immediately with HTTP 202, processing continues in background.

```bash
POST /module/askdialog/feed?action=sendCatalogData
Authorization: Token YOUR_PRIVATE_API_KEY
```

Response:
```json
{
  "status": "accepted",
  "message": "Export started"
}
```

### Shops API Endpoint

#### Get Shop Configuration

Returns the shops of the install as PrestaShop configures them: every shop of a multistore install, inactive ones included, or the single shop it serves when multistore is off.

```bash
GET /module/askdialog/shops
Authorization: Token YOUR_PRIVATE_API_KEY
```

Response:
```json
{
  "defaultShopId": 1,
  "shops": [
    {
      "id_shop": 1,
      "name": "Shop France",
      "active": true,
      "defaultCountry": "FR",
      "countries": ["FR", "BE"],
      "currency": "EUR",
      "currencies": ["EUR"],
      "defaultLanguage": "fr-FR",
      "languages": ["fr-FR", "nl-NL"],
      "url": "https://shop.example/fr/"
    }
  ]
}
```

A default comes from the shop, else its shop group, else the global configuration, and is `null` when none sets it. A shop without countries, currencies or languages has an empty list. A country served by several shops is listed in each of them.

### Products API Endpoint

#### Get Product

Returns one product as PrestaShop stores it, the same as its line in the product bulk, or 404 when no shop carries it.

```bash
GET /module/askdialog/products?id=42&pricingContexts=1:FR,2:FR
Authorization: Token YOUR_PRIVATE_API_KEY
```

Parameters:
- `id` (required): Product ID
- `pricingContexts` (optional): The shops and countries to price the product in, as `shop:country` pairs separated by commas: a shop ID, then two upper-case letters. 100 pairs at most; anything else answers 400

`prices` is on each combination, or on the product when it has none:

```json
[
  {"shopId": 1, "country": "FR", "currency": "EUR", "price": "89.00", "regularPrice": "99.00"},
  {"shopId": 2, "country": "FR", "currency": "EUR", "price": "105.00", "regularPrice": null}
]
```

An amount is what the shop's product page shows a visitor from that country who is not logged in, in the shop's default currency: discounts, taxes and tax display included, at the product's minimal quantity. `regularPrice` is the same price without the reduction, and `null` when no reduction lowers it: a fixed specific price or a customer group's discount is already the price, so it gives none.

A pair has no entry when the shop does not sell the product or the combination, does not serve the country, when PrestaShop gives no price, or when a store's module fails while computing it (PrestaShop's log then says why). `"0.00"` is a real free price. Without `pricingContexts`, `prices` is empty.

### Product Bulk API Endpoints

Exports every product as PrestaShop stores it to one `products.jsonl.gz`, one product per line, and uploads it to Dialog.

#### Start or Resume the Export

```bash
POST /module/askdialog/productsexport
Authorization: Token YOUR_PRIVATE_API_KEY
Content-Type: application/json

{
  "runId": "0b6f1c1e-52a4-4a1c-9d0e-5f3c7d0f7f11",
  "attemptId": "5a0f6f5c-3a55-4d5b-8f0a-3a3a0f1d2b22",
  "pricingContexts": [{"shopId": 1, "country": "FR"}]
}
```

- `runId` and `attemptId` (required): UUIDs of Dialog's import run and of its attempt
- `pricingContexts` (required): The shops and countries to price the products in, 1 to 100 pairs. Anything else answers 400

Response:
```json
{
  "operationId": "3f0c5a9d1b7e42688c1f0a2b4d6e8f90",
  "status": "interrupted",
  "progress": 42,
  "message": "1301 of 3049 products written"
}
```

- `in_progress`: A call is working on the export; read its status
- `interrupted`: The export is unfinished and nothing works on it; send the same request again to resume it
- `success`: The file is uploaded
- `failed`: The export is over, `message` says why

The same request always names the same operation and never starts a second export. A request with another `attemptId` replaces the export of the shop.

#### Get the Export Status

```bash
GET /module/askdialog/productsexportstatus?operationId=3f0c5a9d1b7e42688c1f0a2b4d6e8f90
Authorization: Token YOUR_PRIVATE_API_KEY
```

Same response, without working on the export. An operation the shop does not have is `failed`.

### Export Status API Endpoints

Base URL: `https://your-shop.com/module/askdialog/exportstatus`

#### Get Latest Export Status

Returns the most recent export status for the shop.

```bash
GET /module/askdialog/exportstatus?action=getLatestStatus&export_type=catalog
Authorization: Token YOUR_PRIVATE_API_KEY
```

Parameters:
- `export_type` (optional): `catalog` or `cms` (default: `catalog`)

Response:
```json
{
  "id": 123,
  "id_shop": 1,
  "export_type": "catalog",
  "status": "success",
  "file_name": "catalog_20250109_143022.json",
  "s3_url": "https://s3.amazonaws.com/...",
  "started_at": "2025-01-09 14:30:22",
  "completed_at": "2025-01-09 14:30:45",
  "metadata": {
    "id_lang": 1,
    "country_code": "fr"
  }
}
```

Status values:
- `init`: Export log created
- `pending`: File generation in progress
- `success`: Upload completed successfully
- `error`: Export failed (see `error_message` field)

#### Get Export History

Returns recent export history with optional filtering.

```bash
GET /module/askdialog/exportstatus?action=getExportHistory&limit=20&export_type=catalog
Authorization: Token YOUR_PRIVATE_API_KEY
```

Parameters:
- `limit` (optional): Number of results (default: 10, max: 100)
- `export_type` (optional): Filter by type

Response:
```json
{
  "status": "success",
  "count": 20,
  "exports": [...]
}
```

#### Get Export By ID

Returns a specific export log by ID.

```bash
GET /module/askdialog/exportstatus?action=getExportById&id=123
Authorization: Token YOUR_PRIVATE_API_KEY
```

Parameters:
- `id` (required): Export log ID

#### Get Status Summary

Returns count of exports grouped by status.

```bash
GET /module/askdialog/exportstatus?action=getStatusSummary
Authorization: Token YOUR_PRIVATE_API_KEY
```

Response:
```json
{
  "status": "success",
  "id_shop": 1,
  "counts": {
    "init": 0,
    "pending": 1,
    "success": 145,
    "error": 3
  }
}
```

#### Cleanup Old Logs

Deletes export logs older than specified number of days. Intended for cron jobs.

```bash
GET /module/askdialog/exportstatus?action=cleanupOldLogs&days=90
Authorization: Token YOUR_PRIVATE_API_KEY
```

Parameters:
- `days` (optional): Days to keep (default: 90, min: 7, max: 365)

Response:
```json
{
  "status": "success",
  "message": "Export logs older than 90 days have been deleted",
  "days_kept": 90,
  "deleted_count": 15
}
```

### CMS Pages API Endpoint

Base URL: `https://your-shop.com/module/askdialog/cms`

Returns the CMS pages by increasing ID, disabled ones included. In a multistore install, the pages of every non-deleted shop are returned, whichever shop is called: `shopIds` lists a page's shops, and each translation names its own.

```bash
GET /module/askdialog/cms?afterId=2&limit=100
Authorization: Token YOUR_PRIVATE_API_KEY
```

Parameters:
- `afterId` (optional): Return the pages after this ID (default: 0)
- `limit` (optional): Number of pages (default: 100, max: 500)
- `id` (optional): Return this page only, or 404

Response:
```json
{
  "items": [
    {
      "id_cms": 3,
      "active": true,
      "shopIds": [1],
      "translations": [
        {
          "id_shop": 1,
          "locale": "fr-FR",
          "title": "Livraison",
          "slug": "livraison",
          "content": "<p>48 h</p>",
          "url": "https://shop.example/livraison"
        }
      ]
    }
  ],
  "nextCursor": null
}
```

`nextCursor` is the `afterId` of the next request, `null` on the last page. `url` is absent from the translations of a disabled shop, which has no address.

## Development

### Composer dependencies

```bash
cd askdialog 
composer install
```

### Build Frontend Assets

```bash
cd views/js/_dev
npm install
npm run build
```

### Code Standards

- PHP: PSR-12, PrestaShop coding standards
- Use FQCN with leading backslash for core PrestaShop classes

## Support

For issues and feature requests, contact Dialog support.
