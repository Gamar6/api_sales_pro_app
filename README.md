# Fiva Sales App — Backend

> Backend API and Admin Dashboard for Fiva Food's sales operations.

Fiva Sales App is a sales operations backend built to support field sales activities, store visits, reporting, product information, and operational monitoring.

The system provides a **REST API consumed by the Fiva Sales mobile application** and a **web-based Admin Dashboard** for monitoring and managing sales activities.

---

## Overview

The platform centralizes sales operations between field sales representatives, administrators, the application database, and Odoo. Laravel stores application-side operational records and enforces business rules, while Odoo remains the external source for regular-store/customer information, product data, and sales-order information.

The backend handles the core business logic for:

- Sales authentication and authorization
- Regular-store claiming, active visit tracking, and visit history
- Field Store registration and reporting without Odoo partner creation
- GPS-based visit verification and 100-meter radius checks
- Visit reports, photos, and correction history
- Weekly Visit Planner import, validation, assignment, and publication
- Product catalog and stock information
- Customer retention data and snapshot processing
- Sales performance and Admin Dashboard reporting
- User and role management
- Excel exports for dashboard summaries and visit reports
- Odoo and Cloudinary integrations
- Python-based retention data processing

The mobile application consumes the REST API. Administrators use the Inertia.js and Vue.js web dashboard.

## Architecture

```text
                    ┌──────────────────────┐
                    │   Fiva Sales App     │
                    │   Flutter Mobile     │
                    └──────────┬───────────┘
                               │
                               │ Authenticated REST API
                               ▼
              ┌───────────────────────────────┐
              │        Laravel Backend        │
              │                               │
              │  Authentication               │
              │  Regular & Field Store Visits │
              │  Visit Reports & Corrections  │
              │  Weekly Visit Planner         │
              │  Product / Stock / Retention  │
              │  Admin & Reporting Logic      │
              └───────────────┬───────────────┘
                              │
                ┌─────────────┼─────────────┐
                │             │             │
                ▼             ▼             ▼
          ┌──────────┐  ┌──────────┐  ┌────────────┐
          │  MySQL   │  │   Odoo   │  │ Cloudinary │
          │ Database │  │   ERP    │  │   Storage  │
          └──────────┘  └──────────┘  └────────────┘
                              │
                              ▼
                    ┌──────────────────┐
                    │ Python Data      │
                    │ Processing       │
                    │ Pipeline         │
                    └──────────────────┘

              ┌───────────────────────────────┐
              │       Admin Dashboard        │
              │     Inertia.js + Vue 3       │
              └───────────────────────────────┘
```

The Flutter application and Admin Dashboard use the same Laravel application. Mobile endpoints are defined in `routes/api.php`; web dashboard routes are defined in `routes/web.php` and `routes/auth.php`.

## Key Features

### 🔐 Authentication & Authorization

The backend provides authentication for both the mobile API and Admin Dashboard.

Features include:

- User login using username and password
- Password reset and forgot-password flow
- Password change
- Username management
- Profile management
- Profile photo upload
- Active, inactive, and suspended account handling
- Role-based authorization
- Laravel Sanctum token authentication for the mobile API
- Laravel web-session authentication for the Admin Dashboard

Supported application roles include:

- `admin`
- `superadmin`
- `sales`

The mobile login endpoint returns a Sanctum bearer token. The current mobile API does not expose a dedicated logout endpoint; the Flutter app clears its locally stored token/session when the user logs out. The Admin Dashboard uses Laravel's web authentication routes for login and logout.

### 🏪 Store Visit Management

Regular-store visits are associated with an Odoo `res.partner` ID and are managed through the Store Visit workflow.

Sales representatives can:

1. Select a regular store.
2. Claim the store.
3. Start the visit (`IN_VISIT`).
4. Capture GPS location and submit a visit report with photo evidence.
5. Complete the visit (`COMPLETED`).
6. Cancel an active visit (`CANCELLED`).
7. View visit history and the current active visit.

The backend enforces the following rules when a regular store is claimed:

- A sales representative can have only one active `IN_VISIT` record at a time. The representative must complete or cancel that visit before claiming another store.
- A store that already has an active visit cannot be claimed by another representative.
- A store with a completed visit during the current Monday-to-Sunday calendar week cannot be claimed again during that same week, regardless of which sales representative completed the visit.
- A visit report can only be submitted by the sales representative who owns the active visit.
- Reports cannot be submitted again for a completed or cancelled visit.
- Cancelling an active visit clears the active-visit keys so the store is no longer blocked by that cancelled visit.

The weekly restriction is evaluated using the completed visit's `check_out_at` timestamp and the application's configured timezone. It is not a rolling seven-day window.

Claiming and report submission use database transactions and row-level locking. Unique active-visit keys provide an additional safeguard against simultaneous claims from different devices. A conflicting database write can return HTTP `409`; ordinary business-rule conflicts return HTTP `422`.

Regular-store report submission is handled by `POST /api/store-visits/{visit}/submit-report`. The request requires a PIC name, at least one activity, one to four photos, and GPS fields (`sales_latitude`, `sales_longitude`, and `sales_accuracy`). Each photo must be a supported image and no larger than 5 MB. Laravel checks coordinate ranges and non-negative GPS accuracy, retrieves the store coordinates from Odoo, calculates the distance, and records whether the sales representative is outside the configured 100-meter radius. The backend completes the visit and records `check_out_at` only after the report is saved.

### 🏪 Field Store Registration and Reporting

Field Stores are stores registered directly by sales representatives when the store is not available as a regular Odoo customer.

Key characteristics:

- Field Store records are stored in the Laravel application's database and linked to the sales user who registered them.
- Registration requires `store_name`, `address`, latitude, longitude, and a photo. Owner name and phone number are optional.
- The registration photo is uploaded to Cloudinary; the API returns the persisted Field Store ID and photo URL.
- Field Store registration does not create or synchronize an Odoo partner and does not use the regular-store claim endpoint.
- The mobile app submits the visit report separately through `POST /api/v1/visit-reports`, using the persisted Field Store ID.
- A Field Store report is linked to a completed `StoreVisit` record with `store_type = field`; the record uses the report's `visited_at` for its visit time and records the report submission time as check-out.
- The Field Store report's distance and radius result are calculated against the coordinates saved on the Field Store record.
- Field Store reports retain their visit timestamp through `visited_at`. The Admin Visit Reports page uses this timestamp for the report time and does not apply regular-store check-in/check-out duration calculations to Field Store reports.

The `/api/v1/field-stores` endpoint validates and saves the store record. The report endpoint is a separate operation, so a retry of the report request can reuse the saved Field Store ID instead of registering the store again. The versioned report endpoint supports an optional `Idempotency-Key`; callers that need duplicate-request protection must send that header. The mobile client should not assume server-side report deduplication when the header is omitted.

This workflow allows sales activities for newly discovered stores to appear in visit history and Admin Visit Reports without requiring an existing Odoo customer record.

### 📦 Product Name Normalization

The stock API normalizes product names retrieved from Odoo. The leading `[PRODUK JADI]` prefix is removed from product titles before they are returned in the API response.

This prevents internal ERP product categorization labels from appearing in the mobile application's stock interface. The Admin Product Catalog also uses the cleaned name for its display title while retaining the original title in its `fullName` field.

### ✏️ Visit Correction & Audit Trail

The backend provides a Visit Correction mechanism that allows sales representatives to correct submitted visit reports after a visit has been completed.

The correction workflow is handled by dedicated API endpoints:

```http
POST /api/store-visits/{visit}/corrections
GET  /api/store-visits/{visit}/corrections
```

#### Correction Rules

The backend enforces the following business rules:

- Only the sales representative who owns the visit can submit corrections.
- Corrections are only available for completed visits.
- A visit must have an existing report.
- Corrections are allowed within 12 hours after `check_out_at`.
- The correction reason is mandatory.
- At least one supported field must be changed.
- Every correction request must include an `Idempotency-Key`.

The correction deadline is validated using backend server time. A correction submitted after the allowed window is rejected.

#### Supported Fields

The following report fields can be corrected:

| Field              | Description              |
| ------------------ | ------------------------ |
| `pic_name`         | Store contact person     |
| `activities`       | Visit activities         |
| `stock_percentage` | Stock percentage         |
| `stock_pcs`        | Stock quantity in pieces |
| `notes`            | Additional visit notes   |

#### Audit Trail

Corrections are automatically approved and stored in the `visit_corrections` table.

The system preserves:

- Original report data.
- Previous effective values.
- Updated values.
- Correction reason.
- Correction history.

The original `visit_reports` record is not overwritten.

Each correction stores previous and effective data snapshots. Partial corrections retain the previously effective values for fields that were not modified.

The latest approved correction determines the effective report data.

#### Idempotency Protection

The backend uses `Idempotency-Key` to prevent duplicate correction submissions.

- Repeating the same key with the same payload is handled idempotently.
- Reusing the same key with a different payload returns HTTP 409.

#### Correction History Response

The correction history endpoint provides:

- `correction_window`
- `original_data`
- `effective_data`
- Correction history records

The visit history API also exposes original and effective report representations.

The Admin Visit Reports interface provides correction audit information and corrected-visit counts.

---

### 🗓️ Weekly Visit Planner

The Weekly Visit Planner lets administrators import a weekly visit plan, validate it against active sales users and Odoo customers, assign rows to the correct sales account, and publish the plan for mobile retrieval.

The Admin Dashboard page is:

```text
/admin/weekly-visit-planner
```

#### Spreadsheet Import

Administrators select a week that starts on Monday and upload an `.xlsx`, `.ods`, or `.csv` file (maximum 10 MB). The parser searches for a header row containing all required columns:

```text
Tanggal, Sales, ID Pelanggan, Nama, Prioritas, Tugas, Status, Hasil
```

Header matching is case-insensitive after trimming. The planner imports the scheduled date, sales name, customer identifier, customer name, priority, and task. `Status` and `Hasil` are required spreadsheet columns for format validation, but mobile planner status is calculated by Laravel from visit records rather than copied from those spreadsheet cells.

#### Validation and Assignment

- Every schedule date must be valid and fall inside the selected Monday-to-Sunday week. Invalid or out-of-week dates are blocking errors and must be corrected before publishing.
- Sales names are matched against active users whose role is `sales`. A unique name can be resolved automatically.
- Missing, unknown, or ambiguous sales names are warnings. The administrator can assign an active sales user from the dashboard before or during publication.
- Customer identifiers are matched against Odoo `res.partner` IDs. Unknown partner IDs are warnings and do not by themselves prevent publishing; the imported customer name is retained when no Odoo match exists.
- If Odoo cannot be reached for customer validation, the planner returns a validation error and does not replace the existing schedule.

The administrator can edit the scheduled date, sales name, Odoo customer identifier, sales recipient (`sales_user_id`), priority, and task. Replacing an uploaded schedule replaces the selected week's rows and resets its publication state.

#### Publishing and Availability

Publishing requires a non-empty schedule with no blocking date errors. Assigned rows receive a `sent_at` timestamp and become available to that sales user through the mobile API. Rows without an assigned sales recipient remain undelivered; the admin page identifies them so they can be assigned and published later. Editing a row clears its `sent_at` value, so the changed row must be published again before it is available to the mobile app.

The `published_at` field records that the weekly plan has been published. The `sent_at` value on each plan item tracks row availability for its assigned user. These fields are database delivery tracking; they do not represent a push notification being sent to the device.

#### Mobile API

```http
GET /api/v1/weekly-visit-plans?week_start=YYYY-MM-DD
```

The `week_start` query parameter is required and must be a Monday. The API returns only items belonging to a published plan, with a non-null `sent_at`, and assigned to the authenticated sales user. The response includes the scheduled date, customer ID/identifier/name, priority, task, and calculated status.

#### Calculated Visit Status

| API status | Meaning                                                                                  |
| ---------- | ---------------------------------------------------------------------------------------- |
| `Planned`  | No matching report is found and the scheduled date has not passed.                       |
| `Visited`  | A regular-store report matches the same sales user, Odoo partner ID, and scheduled date. |
| `Missed`   | The scheduled date is in the past and no matching visit report is found.                 |

The status calculation checks current and legacy regular-store report records. Field Store reports do not match Odoo planner partner IDs and therefore do not mark an Odoo customer schedule as `Visited`.

#### Delivery Method

The Flutter app fetches schedules when the Home or Planner screen loads and supports manual refresh/pull-to-refresh. **The current planner delivery mechanism is authenticated REST API retrieval. Publishing a schedule does not send an FCM push notification and does not require Laravel Reverb/WebSocket.**

The planner is implemented by `WeeklyVisitPlannerController`, `WeeklyVisitPlanController`, `WeeklyVisitPlannerService`, `WeeklyVisitPlan`, and `WeeklyVisitPlanItem`. Its tables are created by the migrations under `database/migrations/` whose names begin with `2026_12_01_`.

---

### 📍 GPS & Radius Verification

Visit reports store the sales representative's location evidence. The regular-store report workflow requires:

- Sales latitude and longitude
- GPS accuracy value
- Store latitude and longitude from Odoo
- Calculated distance between the sales representative and the store

Latitude and longitude are checked against their valid coordinate ranges. The GPS accuracy value must be present and non-negative; the regular-store submit endpoint does not apply a separate maximum-accuracy threshold.

The backend calculates the distance with the Haversine formula and uses a **100-meter radius** to set `is_outside_radius`. The report stores `sales_latitude`, `sales_longitude`, `sales_accuracy`, `distance_from_store`, `is_outside_radius`, and `location_captured_at`.

For a regular store, missing Odoo coordinates cause report submission to be rejected because the distance cannot be verified. For a Field Store, the coordinates saved during Field Store registration are used instead.

The Admin Dashboard's Visit Exceptions page lists completed visits marked outside the radius and supports filtering by date, sales representative, status, and search term. The exception data can include the sales identity, store information, captured coordinates, distance, and capture timestamp.

### 📊 Admin Dashboard

The Admin Dashboard provides operational visibility into sales activities and store coverage.

The dashboard includes metrics and visualizations for:

- Total check-ins
- Active sales representatives
- Daily check-in targets (five visits per active sales representative)
- Average visit duration
- Unique ordered stores
- Order events
- Store coverage against the retention snapshot
- Sales order performance
- Area/store performance
- Visit radius exceptions

Dashboard data can be filtered by date range and is combined from local visit/report records and Odoo/retention data. The sales-order chart includes active sales accounts only; inactive sales accounts are excluded from that chart.

The dashboard is built using:

- Laravel
- Inertia.js
- Vue 3
- Tailwind CSS
- Leaflet for map visualization where applicable

A dashboard summary export is also available and contains separate worksheets for the summary, sales performance, area performance, and radius exceptions.

### 👥 User Management

Administrators can manage sales accounts and internal users through the Admin User Management page.

The system supports:

- User creation and updates
- Role assignment
- Active/inactive account status
- Search by name, username, email, and phone number
- Role and status filtering
- User pagination
- Password reset by an authorized administrator
- Profile information and profile photo management

Access is role-aware. An `admin` account is restricted to managing users with the `sales` role, while `superadmin` has broader user-management access. The web routes are protected by authentication, verified-account, active-user, and role middleware.

### 📦 Product Catalog

The backend provides a web-based Product Catalog using product and stock information retrieved from Odoo. The controller currently requests up to 500 sold products for company ID `1` and maps the Odoo response into the catalog view model.

The catalog includes product name, SKU, price, unit, packaging, stock quantity, weight, product image (when provided by Odoo), and stock-status labels. Product names are normalized for display.

The current catalog status thresholds are:

| Stock quantity     | Display status |
| ------------------ | -------------- |
| `<= 0`             | Out of Stock   |
| `> 0` and `< 20`   | Low Stock      |
| `20` through `100` | In Stock       |
| `> 100`            | Healthy        |

The catalog is available through the `/product-catalog` web route. The mobile stock screen consumes the separate `GET /api/stocks` endpoint.

### 🔄 Customer Retention

The application includes a retention workflow for monitoring customer activity and identifying stores that require sales follow-up.

Retention data is processed through a dedicated Python pipeline before being consumed by Laravel. The pipeline extracts sales data and transforms it into a retention snapshot. The runner in `python_engine/run_pipeline.py` executes:

```text
Sales Data
    │
    ▼
extract_sales.py
    │
    ▼
transform_retensi.py
    │
    ▼
*_retensi_jabodetabek.xlsx
```

The Retention API reads the latest `*_retensi_jabodetabek.xlsx` snapshot from `storage/app/private/retensi/`. Laravel enriches the snapshot with relevant Odoo partner information such as address, coordinates, and email, and caches the prepared base data for 15 minutes using the snapshot file name and modification time as part of the cache key.

The response includes retention-related values such as customer name, area, assigned sales name, phone, last order date, days/weeks since last order, retention status, activity group, average retention interval, gap from average, sales total, and priority. Odoo enrichment supplies store details and coordinates where available.

The mobile application consumes this information through `GET /api/retensi`. See the API section for an important note about the duplicated route declaration in `routes/api.php`.

### 🔗 Odoo Integration

Odoo is used as an external business data source.

The backend contains a dedicated Odoo integration layer:

```text
app/Services/Odoo/
├── OdooClient.php
├── OdooProductService.php
├── OdooSchemaService.php
└── OdooStoreService.php
```

The integration is used for retrieving information such as:

- Store/customer information
- Partner information
- Store coordinates
- Product information
- Sales-related data

The Odoo integration is separated from the controllers through dedicated service classes.

---

### 📊 Odoo-Based Stock Percentage Calculation

The backend calculates the stock percentage for regular-store visit reports using the store's latest eligible sales order retrieved from Odoo. This calculation is performed when `stock_pcs` is supplied; in that case, the backend recalculates the percentage rather than trusting a client-supplied percentage.

#### Order Selection

The backend selects the latest sales order that meets the following conditions:

- Order state is `sale` or `done`.
- The order belongs to the corresponding Odoo partner/store.
- Orders are sorted by `date_order` in descending order.
- Order ID is used as a secondary descending sort criterion.
- Only the selected latest order is used; the backend does not fall back to an older order if its lines cannot be interpreted.

#### Stock Calculation

The calculation uses the total piece quantity from the selected sales order's order lines with a product reference.

Formula:

```text
stock_percentage =
    round(stock_pcs / latest_order_total_pcs * 100)
```

Where:

- `stock_pcs` is the stock quantity entered by the sales representative.
- `latest_order_total_pcs` is the total quantity of pieces in the latest eligible Odoo sales order.

Supported piece units are normalized to lowercase letters and include:

- `unit`
- `units`
- `pc`
- `pcs`
- `piece`
- `pieces`

#### Calculation Validation

The percentage is left `null` when:

- No eligible sales order exists.
- The latest order has no order lines with a product.
- The total order quantity is zero or less.
- An order line contains a negative or non-numeric quantity.
- Any order line uses an unsupported or non-piece unit.

The entered `stock_pcs` quantity is retained even when percentage calculation cannot be performed. A mixed set of piece and non-piece units causes the calculation to return `null`; quantities are not converted between units.

#### Field Store Compatibility

Field Store reports do not use Odoo-based stock percentage calculation because newly registered Field Stores do not have an established Odoo sales-order reference.

For these reports, `stock_pcs` is retained without calculating `stock_percentage`.

### ☁️ Cloudinary

Cloudinary is used for profile photo storage, Field Store registration photos, and visit-report photo evidence.

The application-specific integration is handled through:

```text
app/Services/CloudinaryService.php
```

The API stores returned secure image URLs in the application's records. Field Store photos use the `app_sales/field_stores/YYYY/MM` folder; visit-report photos use `app_sales/visit_reports/YYYY/MM`. Regular-store report uploads are also stored under the visit-report folder.

This keeps media storage operations separated from the application's main business logic.

### 📤 Excel Reporting

The Admin Dashboard provides Excel export functionality for operational reporting.

The dashboard summary export contains four worksheets:

- **Summary** — report period, total check-ins, active sales, target check-ins, average visit duration, ordered stores, order events, and store coverage.
- **Sales Performance** — sales representative, unique ordered stores, order events, and weekly order values.
- **Area Performance** — area, total stores, ordered stores, order events, coverage percentage, sales count, and Odoo-matched order values.
- **Radius Exceptions** — date, sales, username, store, distance, GPS coordinates, and capture time.

The Visit Reports export contains visit date, sales identity, store, status, check-in/check-out time, duration, activities, PIC, stock percentage and quantity, distance, geofence result, GPS coordinates, capture time, and notes. Field Store rows use `visited_at` as their report time; regular-store check-in/check-out duration is not calculated for Field Store reports.

The exports are generated using PhpSpreadsheet. Export routes are `GET /dashboard/export` and `GET /visit-reports/export`.

## Tech Stack

### Backend

| Technology                       | Purpose                                                         |
| -------------------------------- | --------------------------------------------------------------- |
| PHP `^8.3`                       | Backend language                                                |
| Laravel `^13.8`                  | Application framework                                           |
| Laravel Sanctum `^4.0`           | Mobile API token authentication                                 |
| Inertia Laravel `^2.0`           | Web application bridge                                          |
| Spatie Laravel Permission `^8.3` | Role and permission management                                  |
| Laravel Reverb `^1.0`            | Broadcasting server dependency                                  |
| PhpSpreadsheet `^5.9`            | Excel generation and spreadsheet processing                     |
| FastExcel `^5.15`                | Spreadsheet import/export, including Weekly Visit Planner input |
| PHP XML-RPC `^4.11`              | Odoo communication                                              |
| Cloudinary Laravel               | Image storage integration                                       |

### Admin Dashboard

| Technology   | Purpose                        |
| ------------ | ------------------------------ |
| Vue 3        | Frontend framework             |
| Inertia.js   | SPA-like application layer     |
| Vite         | Frontend build tool            |
| Tailwind CSS | UI styling                     |
| Leaflet      | Map visualization              |
| Laravel Echo | Broadcasting client dependency |
| Pusher JS    | WebSocket client dependency    |

### Data & External Services

| Technology            | Purpose                          |
| --------------------- | -------------------------------- |
| MySQL                 | Primary database                 |
| Odoo                  | ERP / business data source       |
| Cloudinary            | Image storage                    |
| Python                | Retention data processing        |
| pandas / NumPy        | Sales data transformation        |
| openpyxl / XlsxWriter | Excel data processing and output |

> Laravel Reverb, Laravel Echo, and Pusher JS are present in the dependency stack. However, the current Weekly Visit Planner does not use WebSocket or FCM to deliver schedule updates; the mobile app retrieves published schedules through the REST API. The committed `.env.example` also defaults `BROADCAST_CONNECTION=log`.

## Project Structure

```text
api_sales_pro_app/
│
├── app/
│   ├── Console/Commands/
│   ├── Exports/
│   │   ├── DashboardSummaryExport.php
│   │   └── VisitReportExport.php
│   ├── Helpers/
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Admin/
│   │   │   │   ├── DashboardController.php
│   │   │   │   ├── UserManagementController.php
│   │   │   │   ├── VisitExceptionController.php
│   │   │   │   ├── VisitReportController.php
│   │   │   │   └── WeeklyVisitPlannerController.php
│   │   │   ├── Api/V1/
│   │   │   │   ├── FieldStoreController.php
│   │   │   │   ├── VisitReportController.php
│   │   │   │   └── WeeklyVisitPlanController.php
│   │   │   ├── Auth/
│   │   │   ├── StoreVisitController.php
│   │   │   └── VisitCorrectionController.php
│   │   ├── Middleware/
│   │   └── Requests/
│   ├── Models/
│   │   ├── FieldStore.php
│   │   ├── StoreVisit.php
│   │   ├── VisitCorrection.php
│   │   ├── VisitReport.php
│   │   ├── WeeklyVisitPlan.php
│   │   └── WeeklyVisitPlanItem.php
│   └── Services/
│       ├── Odoo/
│       ├── CloudinaryService.php
│       ├── VisitCorrectionService.php
│       └── WeeklyVisitPlannerService.php
│
├── bootstrap/
├── config/
├── database/
│   ├── factories/
│   ├── migrations/
│   └── seeders/
├── python_engine/
│   ├── aplikasi/
│   ├── archive/
│   ├── requirements.txt
│   └── run_pipeline.py
├── resources/
│   ├── js/
│   │   ├── Components/
│   │   ├── Layouts/
│   │   └── Pages/
│   │       ├── Admin/WeeklyVisitPlanner/
│   │       ├── Dashboard/
│   │       ├── ProductCatalog/
│   │       ├── Visit_Exceptions/
│   │       └── Visit_Reports/
│   └── views/
├── routes/
│   ├── api.php
│   ├── auth.php
│   ├── channels.php
│   ├── console.php
│   └── web.php
├── storage/
├── tests/
│   ├── Feature/
│   └── Unit/
├── .env.example
├── composer.json
├── package.json
├── vite.config.js
└── artisan
```

The structure above highlights the main feature directories and current feature-specific classes. It is not an exhaustive listing of every model, migration, or component.

## API

The backend exposes a REST API consumed by the Fiva Sales mobile application. API routes are defined in:

```text
routes/api.php
```

### Authentication

```http
POST /api/login
POST /api/forgot-password
POST /api/reset-password
POST /api/change-password
```

`POST /api/login` authenticates with `username` and `password` and returns a Laravel Sanctum token. Password change requires the current password and a new password of at least eight characters.

There is no dedicated mobile `POST /api/logout` route in the current `routes/api.php`. The Flutter app's logout flow clears its locally stored session/token. The Admin Dashboard uses Laravel's web authentication routes.

### User & Profile

```http
GET  /api/user
PUT  /api/user/username
POST /api/profile/photo
```

### Regular Store Visits

```http
GET  /api/visits/active
POST /api/store-visits/claim
POST /api/store-visits/{visit}/submit-report
POST /api/store-visits/{visit}/cancel
GET  /api/store-visits/history
```

Regular-store report submission is a multipart request. It requires `pic_name`, at least one `activities[]` value, one to four `photos[]` images (maximum 5 MB each), and GPS fields `sales_latitude`, `sales_longitude`, and `sales_accuracy`.

### Visit Corrections

```http
POST /api/store-visits/{visit}/corrections
GET  /api/store-visits/{visit}/corrections
```

A correction submission requires a reason, at least one supported changed field, and an `Idempotency-Key` header.

### Field Stores and Versioned Visit Reports

```http
POST /api/v1/field-stores
POST /api/v1/visit-reports
```

`POST /api/v1/field-stores` uses `multipart/form-data` with `store_name`, `address`, `latitude`, `longitude`, the optional `owner_name` and `phone_number`, and a required `photo` (maximum 5 MB).

`POST /api/v1/visit-reports` accepts a `store_type` of `regular` or `field`, a `store_id`, GPS coordinates, `visited_at`, and optional report fields. It supports up to four `photos[]`, an optional `check_in_photo`, and an optional `Idempotency-Key` header. For `store_type=field`, the store must belong to the authenticated sales user; Laravel creates a completed Field Store visit record and calculates distance against the registered Field Store coordinates. The current Flutter Field Store flow uses this endpoint after creating the Field Store. The normal regular-store flow continues to use `/api/store-visits/{visit}/submit-report`.

The versioned visit-report endpoint can be made idempotent when a caller supplies an `Idempotency-Key`. Reusing a key with an identical payload returns the original response; using the same key for a different payload returns HTTP `409`. The key is optional on this endpoint, so deduplication is not guaranteed when a client omits it.

### Sales Data

```http
GET /api/stocks
GET /api/retensi
GET /api/contact-persons
```

`GET /api/contact-persons` is rate-limited to 60 requests per minute. `GET /api/stocks` and the protected declarations of `GET /api/retensi` are inside the Sanctum/active-user middleware group.

> **Route configuration note:** `GET /api/retensi` is currently declared twice in `routes/api.php`: once inside the authenticated middleware group and again after that group. Because duplicate method/URI registrations can make the effective middleware surprising, verify the registered route with `php artisan route:list --path=api/retensi` and remove the duplicate declaration before relying on a specific access policy.

### Weekly Visit Planner API

```http
GET /api/v1/weekly-visit-plans?week_start=YYYY-MM-DD
```

The endpoint requires an authenticated active sales user. `week_start` must be a Monday in `YYYY-MM-DD` format; another weekday returns HTTP `422`. The response contains only rows assigned and made available to the authenticated user, with schedule date, customer ID/identifier/name, priority, task, and calculated status (`Planned`, `Visited`, or `Missed`).

### Admin Web Routes

The weekly planner and user-management pages are restricted to authenticated, verified, active users with the `admin` or `superadmin` role.

```http
GET   /admin/users
POST  /admin/users
PUT   /admin/users/{user}
PATCH /admin/users/{user}/status
POST  /admin/users/{user}/reset-password

GET   /admin/weekly-visit-planner
POST  /admin/weekly-visit-planner/upload
PATCH /admin/weekly-visit-planner/items/{item}
POST  /admin/weekly-visit-planner/{plan}/publish
```

Other important web routes include `/dashboard`, `/dashboard/export`, `/visit-reports`, `/visit-reports/export`, `/product-catalog`, and `/visit_exception`. Their route middleware is defined in `routes/web.php` and `routes/auth.php`.

Authenticated API endpoints use Laravel Sanctum:

```http
Authorization: Bearer <token>
Accept: application/json
```

The complete endpoint definitions and middleware assignments are maintained in `routes/api.php`, `routes/web.php`, and `routes/auth.php`.

## Store Visit Flow

The regular-store field sales workflow looks like this:

```text
┌───────────────┐
│ Select Store  │
└───────┬───────┘
        │
        ▼
┌───────────────┐
│  Claim Store  │
└───────┬───────┘
        │
        ▼
┌───────────────┐
│    IN_VISIT   │
└───────┬───────┘
        │
        ▼
┌─────────────────────┐
│ Capture GPS Location│
└──────────┬──────────┘
           │
           ▼
┌─────────────────────┐
│ Submit Visit Report │
└──────────┬──────────┘
           │
           ▼
┌───────────────┐
│   COMPLETED   │
└───────────────┘
```

A regular-store visit can also be cancelled before completion. Claiming another store is blocked while the sales representative has an active visit, and a completed store visit blocks another claim for the same store until the next Monday-to-Sunday week.

Field Store reporting follows a separate flow and does not require a regular-store claim or Odoo partner:

```text
Register Field Store
        │
        ▼
Upload Store Photo and Save Store
        │
        ▼
Receive Persisted Field Store ID
        │
        ▼
Submit Field Store Visit Report
        │
        ▼
Completed Field Store Visit
```

## Dashboard Data Flow

The Admin Dashboard combines internal database information with information retrieved from Odoo and the latest retention snapshot.

```text
                  ┌──────────────┐
                  │    MySQL     │
                  │ Visit / User │
                  │ Planner Data │
                  └──────┬───────┘
                         │
                         ▼
                ┌─────────────────┐
                │ Laravel Backend │
                │ Business Logic  │
                └───────┬─────────┘
                        │
             ┌──────────┼──────────────┐
             │          │              │
             ▼          ▼              ▼
      ┌────────────┐ ┌──────────┐ ┌──────────────┐
      │ Admin      │ │ Excel    │ │ Mobile REST  │
      │ Dashboard  │ │ Exports  │ │ API          │
      └────────────┘ └──────────┘ └──────┬───────┘
                                        │
                                        ▼
                              ┌──────────────────┐
                              │ Flutter Sales App│
                              └──────────────────┘

                        ▲
                        │
                 ┌──────┴──────┐
                 │    Odoo     │
                 │ External ERP│
                 └─────────────┘
```

The Weekly Visit Planner stores imported plan rows in MySQL. After publication, the mobile API exposes rows assigned to each sales user; the current publication flow does not send push notifications.

## Installation

### Requirements

Make sure the development environment has:

- PHP `8.3+`
- Composer
- Node.js
- npm
- MySQL
- Python 3.x (for the retention pipeline)
- Git

The following integrations are needed when working with the corresponding features:

- Odoo access for regular-store, product, sales-order, and planner customer validation
- Cloudinary credentials for profile, Field Store, and visit-report photo uploads

The committed `.env.example` defaults to database-backed sessions, queue, and cache, and sets `BROADCAST_CONNECTION=log`. Redis and a running Reverb/WebSocket server are not required for the current Weekly Visit Planner REST retrieval flow. Configure them only if another deployed feature/environment explicitly uses them.

---

### 1. Clone the repository

```bash
git clone https://github.com/Gamar6/api_sales_pro_app.git
cd api_sales_pro_app
```

---

### 2. Install PHP dependencies

```bash
composer install
```

---

### 3. Configure environment

Create the environment file:

```bash
cp .env.example .env
```

Generate the Laravel application key:

```bash
php artisan key:generate
```

Update the application URL, database, mail, queue, cache, and any environment-specific integration configuration. Configure Odoo and Cloudinary credentials outside version control.

---

### 4. Configure database

Create a MySQL database and configure `.env`:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sales_app
DB_USERNAME=root
DB_PASSWORD=
```

---

### 5. Run migrations

```bash
php artisan migrate
```

To also run the seeders in a development environment:

```bash
php artisan migrate --seed
```

---

### 6. Install frontend dependencies

```bash
npm install
```

For development:

```bash
npm run dev
```

For production assets:

```bash
npm run build
```

---

### 7. Start Laravel

```bash
php artisan serve
```

The application will be available at:

```text
http://localhost:8000
```

For a production deployment, configure the web server, PHP-FPM, queue worker, scheduler if used, storage permissions, and HTTPS according to the deployment environment.

## Development

For local development, the project provides a Composer development command:

```bash
composer run dev
```

This starts the Laravel development server, queue listener, and Vite development server concurrently. The command is defined in `composer.json`.

---

## Python Data Pipeline

Retention data processing is located under:

```text
python_engine/
```

The default runner can be executed from the repository root:

```bash
python python_engine/run_pipeline.py
```

Or from the pipeline directory:

```bash
cd python_engine
python run_pipeline.py
```

The runner executes these two stages in order:

```text
extract_sales.py
        │
        ▼
transform_retensi.py
```

If `extract_sales.py` fails, the runner stops without executing the transform stage. If the transform stage fails, the runner reports the error and exits with a failure status. The Laravel Retention API reads the newest `*_retensi_jabodetabek.xlsx` snapshot from `storage/app/private/retensi/`; ensure the pipeline/deployment process places the generated snapshot in that directory.

The Python scripts import `RAW_PATH`, `PROCESSED_PATH`, and `MASTER_CUSTOMER_PATH` from `python_engine/aplikasi/config.py`. That local configuration file is not present in the tracked repository tree and must be supplied for the deployment environment. Configure its paths so the generated retention snapshot is copied or written into Laravel’s `storage/app/private/retensi/` directory.

Python dependencies are listed in `python_engine/requirements.txt` and can be installed with:

```bash
python -m venv .venv

# Activate the environment first, then:
pip install -r requirements.txt
```

## Testing

Run the Laravel test suite using:

```bash
php artisan test
```

or:

```bash
composer test
```

Tests are located under:

```text
tests/
├── Feature/
└── Unit/
```

The current feature suite includes tests for authentication, profile flows, Field Store visit reports, visit correction, store-visit weekly rules, and Weekly Visit Planner import/validation/publishing/API behavior. Unit coverage also includes stock-controller behavior.

## Environment Configuration

The committed `.env.example` provides defaults for the Laravel application, MySQL, session storage, broadcasting, queue, cache, and mail. Values that must be adapted for each environment include:

- Application name, URL, key, and debug mode
- Database connection
- Mail transport
- Queue and cache drivers
- Broadcasting configuration
- Odoo and Cloudinary integration credentials/configuration used by the application

Example of the database and application settings in `.env.example`:

```env
APP_NAME="Fiva Sales App"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sales_app
DB_USERNAME=root
DB_PASSWORD=

SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database
BROADCAST_CONNECTION=log
MAIL_MAILER=log
```

The example file defaults broadcasting to `log`; Reverb is installed as a dependency but does not need to be started for the Weekly Visit Planner schedule retrieval. Configure service-specific Odoo and Cloudinary settings according to the integration configuration used by the application; they are not populated with working credentials in `.env.example`.

> **Never commit production credentials, API keys, access tokens, or other secrets to the repository.**

## Security & Data Integrity

The backend applies several mechanisms to protect business operations and data integrity.

### Authentication

Protected mobile API routes use Laravel Sanctum bearer tokens. Login rejects suspended and inactive accounts. The API also applies the `active` middleware to protected endpoints.

### Authorization

Role-aware middleware restricts administrative functionality. The Weekly Visit Planner and user-management routes require an authenticated, verified, active `admin` or `superadmin` account. User-management logic further restricts an `admin` to managing sales accounts.

### Request Validation

Important API operations validate required fields, date ranges, image types, image sizes, coordinates, and report values. Regular-store reports require GPS fields and at least one photo. Field Store records require coordinates and a registration photo.

### Transaction Safety

Store claiming, report completion, Field Store report creation, visit correction, and planner writes use database transactions where required. Store claiming and visit submission use row-level locks to reduce race conditions.

### Visit Ownership

Sales representatives can only submit reports for visits they own. Field Store lookup is scoped to the authenticated user. Visit correction is also restricted to the owner of the completed visit.

### GPS Validation

The backend validates coordinate ranges and non-negative accuracy values. It calculates the distance from the store and flags visits more than 100 meters away. The GPS accuracy field is recorded as evidence; the regular-store report endpoint does not currently define an additional maximum-accuracy threshold.

### Correction and Idempotency

Visit corrections require an idempotency key and preserve original report data. Reusing a correction key with a different payload is rejected. The versioned visit-report endpoint supports optional idempotency; clients must send the header to use that protection.

## Project Status

Fiva Sales App is an internal sales operations platform developed for Fiva Food.

The backend currently provides:

- REST API for the mobile sales application
- Inertia.js and Vue 3 Admin Dashboard
- Sales authentication and role-based authorization
- User management and account status controls
- Regular-store visit claiming and lifecycle management
- Field Store registration and visit reporting
- GPS and 100-meter radius verification
- Visit reports, photo evidence, and visit history
- Visit Correction and audit trail
- Weekly Visit Planner spreadsheet import, validation, sales assignment, publishing, and delivery tracking
- Planner API with `Planned`, `Visited`, and `Missed` statuses
- Product Catalog and mobile stock API
- Odoo-based stock percentage calculation
- Product name normalization
- Customer retention snapshot processing and API
- Odoo integration
- Cloudinary integration
- Dashboard and Visit Reports Excel exports
- Visit exception monitoring
- Python data processing pipeline

## Author

Developed and maintained by **Gamar6**.

Repository:

**https://github.com/Gamar6/api_sales_pro_app**

---

## License

This project is currently maintained as an internal application.

Unless otherwise specified, the repository should not be considered an open-source project intended for redistribution or commercial reuse.
