# Backend - Lesly's RTW & Ukay Boutique Stock and Profit System

## Overview

This directory is intended to contain the PHP/MySQL backend for the Web-Based Stock and Profit Monitoring System with Barcode Scanning and Reports for Lesly's RTW and Ukay Boutique. sana libre nyo ko kape

The backend provides the server-side data storage and API endpoints used by the React frontend. The documented target environment is XAMPP, Apache, PHP, MySQL, and phpMyAdmin on a local network or localhost.

> **Current status:** The MySQL database `leslys_ukay_db` already exists locally and contains sample data. Its current tables are listed in the Database section. `connection.php` connects to this database using the local `.env` file. `index.php` is a database health check with development/production error handling. Login, logout, user-list, product-list, category-list, bale-list, and supplier-list endpoints are implemented.

## Related Projects

- **Frontend:** `C:\Users\user\Documents\capstone2`
- **Backend:** `C:\xampp\htdocs\Capstone_Backend`
- **Frontend route:** normally `http://localhost:3000`
- **PHP API route:** `http://localhost/Capstone_Backend`
- **Optional JSON fixture API:** `http://localhost:5001/api`

## System Responsibilities

The backend should manage:

- Owner and staff authentication.
- Forgot-password OTP verification.
- Users and role permissions.
- Product categories and category types.
- Products and stock quantities.
- Bale purchases and received quantities.
- Suppliers.
- Sales and income records.
- Expenses and profit calculations.
- Dashboard summaries.
- Backup and recovery of MySQL records.

## Intended Technology Stack

- PHP
- MySQL
- phpMyAdmin
- Apache through XAMPP
- JSON API responses
- CORS configuration for local frontend access

## Current Frontend API Contract

The React frontend uses `REACT_APP_API_URL` as the API base URL and appends `.php` to endpoint names.

Example `.env` configuration for this XAMPP folder:

```env
REACT_APP_API_URL=http://localhost/Capstone_Backend
```

Expected endpoint construction:

| Frontend operation | HTTP method | Example endpoint |
| --- | --- | --- |
| Check current session | GET | `http://localhost/Capstone_Backend/API/session.php` |
| Load products | GET | `http://localhost/Capstone_Backend/products.php` |
| Update a product batch price / sold quantity | PUT | `http://localhost/Capstone_Backend/products.php` |
| Load categories | GET | `http://localhost/Capstone_Backend/categories.php` |
| Create category | POST | Not implemented |
| Load bales | GET | `http://localhost/Capstone_Backend/bales.php` |
| Save/receive bales | PUT | `http://localhost/Capstone_Backend/bales.php` |
| Load suppliers | GET | `http://localhost/Capstone_Backend/suppliers.php` |
| Save suppliers | PUT | Not implemented |

The frontend sends and expects JSON. API methods should:

- Set `Content-Type: application/json`.
- Set `Accept: application/json`.
- Accept JSON request bodies.
- Return JSON arrays for product, category, bale, and supplier collection endpoints.
- Return an object containing `error` when a request fails.
- Use appropriate HTTP status codes for success, validation, and server errors.

### Login Endpoint

`POST http://localhost/Capstone_Backend/API/login.php`

Request body:

```json
{
  "login": "username or email",
  "password": "account password"
}
```

The endpoint verifies the stored password hash, accepts active accounts only, updates the last-login timestamp, and locks an account for 15 minutes after five failed attempts. Successful responses contain the user's ID, name, username, email, and role; password hashes are never returned.

Successful login also creates an HttpOnly PHP session cookie. The configured frontend origin is allowed to send credentialed requests.
For LAN access, `FRONTEND_ORIGIN=http://localhost:3000` also permits the same frontend port when the request uses the backend server's hostname or IP. The frontend rewrites loopback API URLs (`localhost` and `127.0.0.1`) to the host used to open the app. Set `FRONTEND_ORIGINS` to a comma-separated list of exact origins if the frontend uses a different host or port.

### Current Session Endpoint

`GET http://localhost/Capstone_Backend/API/session.php`

Returns the sanitized user profile for an active session. Returns `401` when the session is missing, expired, or belongs to an inactive account.

### User List Endpoint

`GET http://localhost/Capstone_Backend/API/users.php`

Requires an active Admin session. Returns a JSON array with each user's ID, username, name, email, role, and account status. Password hashes and other authentication data are not included. The endpoint checks the user's current database status and role on each request.

`POST http://localhost/Capstone_Backend/API/users.php`

Requires an active Admin session and a JSON body containing `name`, `username`, `email`, `password`, and `role` (`Staff` or `Admin`). Creates an Active account, stores a password hash, and returns the sanitized created user with status `201`. Duplicate usernames or email addresses return `409`; invalid input returns `400`.

### Product and Category List Endpoints

- `GET http://localhost/Capstone_Backend/products.php` returns one record per inventory batch, with product identity, category/type, Bale ID, supplier, received stock, sold quantity, and remaining stock. It never aggregates batches by product name. Acquisition cost is included only for an active Admin session.
- `PUT http://localhost/Capstone_Backend/products.php` accepts one JSON object with `productId`, `inventoryBatchId`, `price`, and (for bale-linked batches) `sold`. It updates the shared product selling price and records the sold-quantity delta as a bale-linked `Sale` or `Return` stock movement in a database transaction. Stock cannot be sold beyond the quantity received in that batch; the product and bale stock totals/status are updated together.
- The frontend renders these records as individual cards and supports name/code search and filters for category, category type, Bale ID, supplier, and stock status.
- `GET http://localhost/Capstone_Backend/categories.php` returns category IDs and names. Requires an active user session.
- Category creation is not implemented yet.

### Bale orders and receipts

- `PUT http://localhost/Capstone_Backend/bales.php` saves bale order records to MySQL in a transaction. A new order inserts its bale row and one `bale_items` row per product, linked to the selected supplier and product identities.
- `GET http://localhost/Capstone_Backend/bales.php` reads the saved bale and product lines back from MySQL. Pending orders are therefore restored after a page refresh.
- Receiving a saved order updates the bale receipt totals, product stock, and `stock_movements` atomically. An order is only shown as saved by the frontend after the PUT request succeeds; API errors remain visible in the order dialog.

### Logout Endpoint

`POST http://localhost/Capstone_Backend/API/logout.php`

Destroys the current PHP session.

## Suggested Directory Structure

```text
C:\xampp\htdocs\Capstone_Backend\
|-- README.md
|-- connection.php       # PDO connection to leslys_ukay_db
|-- API/
|   |-- login.php
|   |-- logout.php
|   `-- users.php
|-- products.php
|-- categories.php
|-- bales.php
|-- suppliers.php
|-- auth.php
|-- reports.php
|-- database/
|   `-- schema.sql       # Not present; export/create when needed
`-- utils/
    `-- response.php
```

This structure is a documentation target. Files that do not exist should not be assumed to be implemented.

## Database: `leslys_ukay_db`

The local MySQL database has been created and populated with dummy/test records. Its current tables are:

| Table | Purpose |
| --- | --- |
| `activity_logs` | User actions and activity history |
| `bale_items` | Product and quantity details associated with bales |
| `bales` | Bale purchase, supplier, cost, and stock status |
| `categories` | Main product categories |
| `category_types` | Types linked to categories |
| `expenses` | Business expense records |
| `password_reset_otps` | OTP verification and expiry state for password resets |
| `products` | Product codes, barcode, category, stock, and pricing |
| `roles` | Account roles |
| `sale_items` | Products and quantities within a sale |
| `sales` | Sale totals, payment, date, and status |
| `stock_movements` | Stock-in, stock-out, sale, return, and adjustment history |
| `suppliers` | Supplier contact and status information |
| `system_settings` | Application settings |
| `users` | User accounts, role links, and login status |

The database was inspected locally and these tables currently contain sample records. The row counts below are a snapshot and will change as the database is edited. Do not treat sample accounts or records as production data.

Sample row counts at the time this README was updated:

| Table | Rows |
| --- | ---: |
| `activity_logs` | 5 |
| `bale_items` | 3 |
| `bales` | 3 |
| `categories` | 5 |
| `category_types` | 10 |
| `expenses` | 3 |
| `password_reset_otps` | 2 |
| `products` | 8 |
| `roles` | 2 |
| `sale_items` | 5 |
| `sales` | 3 |
| `stock_movements` | 13 |
| `suppliers` | 3 |
| `system_settings` | 6 |
| `users` | 3 |

The database is available in local phpMyAdmin at:

```text
http://localhost/phpmyadmin/index.php?route=/database/structure&db=leslys_ukay_db
```

Use the table definitions in phpMyAdmin as the source of truth. No SQL schema export currently exists in this backend folder.

### Product inventory batches

`products` stores the reusable product identity. Each `bale_items` row links
that product to one bale and is the inventory batch record; a product present
in multiple bales therefore has multiple separate batch rows/cards. The
supplier is traced through `bale_items.bale_id` to `bales.supplier_id` and
`suppliers`. The per-batch acquisition cost is stored in
`bale_items.unit_cost`.

`stock_movements.bale_id` identifies the source batch for each receipt, sale,
or return. The product endpoint calculates batch stock from these movements;
it does not combine quantities from other bale/supplier batches. Product price
is shared by the product identity, while received, sold, and remaining
quantities and acquisition cost stay batch-specific. Existing stock without a
bale link is returned as a separate legacy/unassigned card; its source cannot
be inferred or edited as a bale batch.

## Authentication and Authorization

### Roles

- **Admin / Owner:** Full access to users, inventory, suppliers, bales, reports, and settings.
- **Staff:** Limited access to inventory and permitted sales operations.

The server must enforce role permissions for every protected endpoint. Frontend route hiding alone is not authorization.

### Login

Login endpoints should compare the submitted password with a securely hashed password. Plain-text passwords must not be stored or returned.

### Forgot Password

The password recovery flow should:

1. Accept the registered email address.
2. Generate a temporary, expiring OTP.
3. Send or deliver the OTP through the configured Gmail or email service.
4. Verify the OTP and its expiration.
5. Accept the new password and confirmation.
6. Store the replacement password as a secure hash.
7. Invalidate the OTP after use.

## Required Data Behavior

The backend should protect against inconsistent inventory updates:

- Record stock increases when bales are received.
- Record stock decreases for sales.
- Never allow remaining stock to become negative.
- Update bale and product status consistently.
- Preserve a transaction history for stock changes.
- Calculate reports from database records rather than frontend fixtures.
- Return clear validation and database errors.

## Recommended API Responses

Product, category, bale, and supplier collection responses should be JSON arrays:

```json
[
  {
    "id": 1,
    "name": "Example"
  }
]
```

Success responses for write operations may return:

```json
{
  "ok": true
}
```

Error responses should return:

```json
{
  "error": "A human-readable error message"
}
```

## Setup for XAMPP

1. Keep the backend folder under `C:\xampp\htdocs\Capstone_Backend`.
2. Start Apache and MySQL from the XAMPP Control Panel.
3. Open phpMyAdmin and select the existing `leslys_ukay_db` database.
4. Back up the database before changing tables or importing records.
5. Confirm `APP_ENV` and database settings in the backend `.env` file. Use `APP_ENV=development` locally and `APP_ENV=production` when deployed. The default local XAMPP configuration uses `root` with an empty password; update `DB_PASS` if your MySQL account uses a password.
6. Open `http://localhost/Capstone_Backend/` to verify the database connection. A successful response is `{"status":"ok"}`.
7. Start the React frontend at `http://localhost:3000`.
8. Set `REACT_APP_API_URL` to the backend directory.

Example frontend configuration:

```env
REACT_APP_API_URL=http://localhost/Capstone_Backend
```

The frontend appends `.php`, so this configuration will request endpoints such as:

```text
http://localhost/Capstone_Backend/products.php
http://localhost/Capstone_Backend/categories.php
http://localhost/Capstone_Backend/bales.php
http://localhost/Capstone_Backend/suppliers.php
```

## Optional Express Fixture Server

The frontend repository includes an optional Node.js/Express JSON server for development.

```powershell
cd C:\Users\user\Documents\capstone2
npm run server
```

It provides `/api/products`, `/api/bales`, and `/api/suppliers` on port `5001`. It stores data in `server/*.json` files and is not a substitute for MySQL or phpMyAdmin.

The frontend PHP helper and the Express server use different URL conventions:

- PHP frontend contract: `REACT_APP_API_URL + /endpoint.php`
- Express server contract: `/api/endpoint`

Before direct integration, align the frontend base URL and API convention or add PHP endpoints that match the frontend contract.

## Backup and Recovery

Recommended MySQL backup operations:

- Export the database through phpMyAdmin every two weeks on Saturday after closing.
- Save the database export on an external flash drive or disk.
- Optionally copy the backup to Google Drive or email it to the developers.
- Retain the active backup set for one month according to the documented recovery policy.
- Verify database and application compatibility before restoring.
- Restore only after confirming the backup file and target database.

The backup should include users, inventory, bales, suppliers, categories, transactions, income, expenses, and system settings.

## Scope and Limitations

The backend should support a single boutique branch. It should not be designed around real-time multi-branch synchronization unless future requirements are added.

The system does not include:

- Public e-commerce checkout or customer accounts.
- Automatic BIR tax calculation or filing.
- Cross-branch database sharing.
- Public internet hosting.
- A cloud database as a required deployment mode.

## Implementation Status

- The React frontend and optional Express JSON fixture server exist in the frontend repository.
- The local MySQL database `leslys_ukay_db` exists and contains dummy/test data in the tables listed above.
- `connection.php` reads the backend `.env` file and opens a PDO connection to `leslys_ukay_db`.
- `index.php` checks the database connection, shows detailed errors in development, and returns a generic error in production.
- `API/login.php` verifies credentials, establishes a PHP session, and returns a sanitized user profile.
- `API/session.php` restores the sanitized user profile for an active PHP session.
- `API/logout.php` clears the current session.
- `API/users.php` returns the user list to active Admin sessions only.
- `products.php` returns batch-separated product inventory and updates prices / batch sold quantities transactionally for active sessions; acquisition costs are Admin-only.
- `categories.php` returns database data to active user sessions.
- `bales.php` returns bale purchases, suppliers, and associated product items to active user sessions.
- `bales.php` also saves bale orders and processes receipts transactionally, updating product stock and stock-movement history.
- `suppliers.php` returns supplier information and bale totals to active user sessions.
- Supplier writes, category creation, and OTP processing have not yet been implemented.

Recommended next steps:

1. Export a database-only SQL backup from phpMyAdmin and keep it outside the web root.
2. Keep local database credentials private and do not commit a populated `.env` file.
3. Implement supplier writes and category creation.
4. Add OTP recovery and server-side authorization to the remaining endpoints.
5. Implement sales, expense, dashboard, and profit endpoints.
6. Test the PHP API against the existing database and sample records.
