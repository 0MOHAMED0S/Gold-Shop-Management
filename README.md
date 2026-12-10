# Gold Shop Management System

A multi-tenant, concurrency-safe, financial-grade RESTful backend for retail gold shops — engineered on **Laravel 12** and **MySQL / MariaDB InnoDB** to support both **multi-branch shops (Type A)** and **branchless independent shops (Type B)** inside a single unified schema and codebase.

| Metric / Component | Verified Specification |
| --- | --- |
| **Framework & Runtime** | Laravel `^12.0` · PHP `8.2+` (verified on PHP `8.2.0`) |
| **Primary Database** | MySQL `8.0+` *(production target)* · MariaDB `10.4+` *(verified local CI)* · InnoDB strict mode |
| **Authentication & RBAC** | Laravel Sanctum `^4.5` · Spatie Permission `^6.25` (**7 roles**, **44 permissions**) |
| **API Surface & OpenAPI** | **90 paths** · **115 HTTP operations** · OpenAPI `3.0.0` JSON/YAML parity (`l5-swagger`) |
| **Schema & Models** | **45 migrations** · **53 InnoDB tables** · **39 Eloquent models** |
| **Postman Collections** | **Gold Shop Management API** (`115` requests, `9` domains / `28` subfolders) + phase suites |
| **Automated Test Suite** | **208 passed** (**7,575 assertions**) on `10.4.27-MariaDB` InnoDB · multi-process locking |
| **Phase 5 Acceptance** | **Accepted with Conditions** (`docs/audits/PHASE_5_FINAL_ACCEPTANCE_REAUDIT_AFTER_BATCH_3.md`) |

---

## Table of Contents

1. [Project Overview & Architecture](#1-project-overview--architecture)
2. [Core Financial & Multi-Tenant Invariants](#2-core-financial--multi-tenant-invariants)
3. [Technology Stack & System Requirements](#3-technology-stack--system-requirements)
4. [Quick Start & Local Installation](#4-quick-start--local-installation)
5. [Environment Configuration](#5-environment-configuration)
6. [Seeded Test Accounts & Development Fixtures](#6-seeded-test-accounts--development-fixtures)
7. [API Documentation, Swagger UI & Postman Suites](#7-api-documentation-swagger-ui--postman-suites)
8. [Background Workers & Scheduled Tasks](#8-background-workers--scheduled-tasks)
9. [Disaster Recovery & Operational Runbook](#9-disaster-recovery--operational-runbook)
10. [Testing, Multi-Process Concurrency & Code Style](#10-testing-multi-process-concurrency--code-style)
11. [Deployment Readiness & External Prerequisites](#11-deployment-readiness--external-prerequisites)
12. [Documentation Index](#12-documentation-index)

---

## 1. Project Overview & Architecture

The backend implements six cohesive engineering phases covering five authoritative business tickets:

| Module / Phase | Authoritative Scope | Key Capabilities Delivered |
| --- | --- | --- |
| **Phase 0 — Core Foundation** | `CORE` | Unified Type A (branched) & Type B (branchless) tenancy without synthetic branch rows, Sanctum authentication, Spatie RBAC, `OperatingContext` middleware, composite tenant FKs, immutable `audit_logs`, and `ExactIntegerMath`. |
| **Phase 1 — Inventory Lifecycle** | `Ticket 04` | Scrap gold lot intake, workshop dispatch/receipt, Owner approval gate for excess wastage, inter-branch transfers (`in_transit`, partial receipts, mutually exclusive accept/cancel), consigned gold separation, immutable `inventory_movements`, and weight conservation reconciliation. |
| **Phase 2 — Sales & Idempotency** | `Ticket 01` | Atomic multi-item gold sales, strict server-side `shop_id` / `branch_id` resolution, order-insensitive canonical `Idempotency-Key` (`[P1, P2]` === `[P2, P1]`), `409` conflict detection, operating-location treasuries & immutable `treasury_movements`, and HTTP concurrency verification. |
| **Phase 3 — Merchant Ledger & Daily Closing** | `Ticket 02` | Dual-unit integer double-entry ledger (piasters & milligrams balanced independently and per karat), 100% ledger-derived merchant statements (zero mutable balance columns), exact `HALF_UP` settlements, settlement-linked payments, historical-exact reversals, and immutable SHA-256 `daily_closings`. |
| **Phase 4 — Offline POS Sync & Receipt Outbox** | `Ticket 03` | Offline POS device provisioning & revocation, per-device monotonic sequence queues, `Africa/Cairo` business-date & 5-minute clock-skew guards, InnoDB lease fencing, separate `resolve-period` & `resolve-treasury` endpoints, transactional `receipt_deliveries` outbox, and fail-closed HTTP receipt driver. |
| **Phase 5 — Disaster Recovery & Reconciliation** | `Ticket 05` | Non-locking tenant snapshot backups (`ShopBackupService`), CLI-only PK-targeted selective single-shop restore (`ShopRestoreService`), independent SQLite WAL durable cashier/closing store (`DR-Q1`), checkpointed lease-fenced recovery (`DR-Q2`), safe PK remapping (`DR-Q3`), unique tenant `operation_number` (`DR-Q4`), Owner-only auditable discrepancy review (`DR-Q5`), and scheduled catch-up backfill (`recovery:backfill`). |

---

## 2. Core Financial & Multi-Tenant Invariants

- **Zero Floating-Point Arithmetic**: All monetary values are stored and calculated strictly as integer **piasters** (`1 EGP = 100 piasters`), and all gold weights as integer **milligrams** (`1 g = 1,000 mg`) via `ExactIntegerMath` with explicit `HALF_UP` integer rounding.
- **Strict Tenant & Branch Isolation**:
  - `platform.admin`: Restricts `super_admin` to `/api/v1/admin/*` routes (`403 TENANT_CONTEXT_REQUIRED` on tenant endpoints).
  - `tenant.context`: Resolves `OperatingContext` from the authenticated user's shop; cross-tenant IDs return `403` / `404`.
  - `branch.context`: Requires `X-Branch-Id` on Type A branched shops when no sole/default branch is active, and rejects `X-Branch-Id` with `422 BRANCH_NOT_SUPPORTED` on Type B branchless shops.
  - Branch-restricted viewers receive redacted balances (`null`, `is_balance_redacted: true`) on central treasuries and masked cross-branch descriptions on ledger statements.
- **Append-Only Financial Truth**: Posted `inventory_movements`, `treasury_movements`, `journal_entries`, `journal_lines`, `audit_logs`, and `daily_closings` are never updated or deleted to fix mistakes; corrections occur strictly via compensating counter-entry reversals inside an open business period.
- **Zero Synthetic Financial Fabrication**: During disaster recovery or discrepancy review, missing records are flagged (`missing`, `duplicated`, `conflicting`, `unverifiable`) and never invented.

---

## 3. Technology Stack & System Requirements

- **PHP**: `>= 8.2` (verified on `8.2.0`) with extensions `bcmath`, `curl`, `json`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `tokenizer`, `xml`
- **Composer**: `>= 2.5`
- **Relational Database**: **MySQL `8.0+`** *(production target)* or **MariaDB `10.4+`** *(local dev/CI)* using the **InnoDB** engine with `utf8mb4`
- **Durable Store Engine**: **SQLite 3** (`WAL` mode, `PRAGMA synchronous = FULL`, `BEGIN IMMEDIATE` write serialization, optional `HMAC-SHA256` per-row integrity keys)
- **Production Storage Isolation (`DR-Q1`)**: Separate physical storage volumes for:
  1. Primary MySQL/MariaDB data directory
  2. SQLite WAL durable operation store (`RECOVERY_DURABLE_SQLITE_PATH`)
  3. Tenant backup snapshots & SQLite store backups (`RECOVERY_BACKUPS_PATH`)
- **Queue / Cache**: `database` in local development; **Redis** (`phpredis`) recommended for staging and production

---

## 4. Quick Start & Local Installation

```bash
git clone <repository-url> GoldShopManagementSystem
cd GoldShopManagementSystem
composer install
cp .env.example .env
php artisan key:generate
```

Create both the local development database and the isolated PHPUnit database:

```sql
CREATE DATABASE IF NOT EXISTS `goldshopmanagementsystem`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE DATABASE IF NOT EXISTS `goldshopmanagementsystem_test`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run migrations, seed development fixtures, and boot the local API server:

```bash
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

> **Note**: In `.env.example`, verify `DB_DATABASE=goldshopmanagementsystem` matches your local MySQL/MariaDB database. Do **not** point `phpunit.xml` at the development database; tests run exclusively against `goldshopmanagementsystem_test`.

---

## 5. Environment Configuration

Key settings defined in [`.env.example`](.env.example) and [`config/recovery.php`](config/recovery.php):

```dotenv
APP_NAME="GoldShopManagementSystem"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=goldshopmanagementsystem
DB_USERNAME=root
DB_PASSWORD=

SANCTUM_TOKEN_EXPIRATION=480
L5_SWAGGER_GENERATE_YAML_COPY=true
QUEUE_CONNECTION=database
CACHE_STORE=database

# Phase 4 — Offline POS Sync & Transactional Receipt Outbox
SYNC_INLINE_DRAIN_ENABLED=true
SYNC_INLINE_DRAIN_MAX_OPERATIONS=25
SYNC_INLINE_DRAIN_MAX_DURATION_MS=2500
SYNC_DEVICE_LEASE_SECONDS=30
SYNC_MAX_FUTURE_CLOCK_SKEW_SECONDS=300

# Strictly case-sensitive: 'http' (required in production/staging) or 'fake' (local/testing only)
RECEIPT_DRIVER=fake
RECEIPT_MAX_ATTEMPTS=10
RECEIPT_LEASE_SECONDS=30
# RECEIPT_HTTP_BASE_URL=https://receipts.staging.example
# RECEIPT_HTTP_API_TOKEN=
RECEIPT_HTTP_TIMEOUT_SECONDS=10

# Phase 5 — Disaster Recovery (DR-Q1, DR-Q2)
# Production MUST mount these on independent volumes separated from the MySQL data volume.
# RECOVERY_DURABLE_SQLITE_PATH=/var/lib/goldshop-durable/durable_operations.sqlite
# RECOVERY_DURABLE_HMAC_KEY=
# RECOVERY_BACKUPS_PATH=/var/backups/goldshop-tenants
RECOVERY_LEASE_SECONDS=120
RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=false
```

---

## 6. Seeded Test Accounts & Development Fixtures

Running `php artisan migrate --seed` (or `php artisan db:seed`) executes:

- [`RoleAndPermissionSeeder`](database/seeders/RoleAndPermissionSeeder.php): Seeds all **7** canonical roles and **44** granular Sanctum permissions.
  - `owner` holds `recovery.execute`, `recovery.reconcile`, and `recovery.review-discrepancies`.
  - `accountant` holds **`recovery.reconcile` only** (read-only reconciliation inspection without execute, restore, or discrepancy-review writes).
- [`DevelopmentShopSeeder`](database/seeders/DevelopmentShopSeeder.php): Seeds non-production tenants `SHOP-A` and `SHOP-B`, inventory (`DevelopmentInventorySeeder`), and open business periods/merchants (`DevelopmentLedgerSeeder`), with **zero** synthetic `recovery_runs` or `recovery_discrepancies`.

> **Production Guard**: `DevelopmentShopSeeder` is skipped automatically when `APP_ENV=production` and throws a `RuntimeException` if invoked manually in production.

### Development Login Credentials

All **10** seeded non-production development accounts share the local password **`Password123!`**:

#### Platform Level

| Role | Email | Password | Scope |
| --- | --- | --- | --- |
| `super_admin` | `superadmin@goldshop.local` | `Password123!` | Platform Admin (`/api/v1/admin/*` only; blocked from tenant routes) |

#### `SHOP-A` — Branched Gold Shop (`Al-Noor Gold & Jewelry`: Branches `BR-01` Downtown, `BR-02` Zamalek)

| Role | Employee Code | Name | Email | Password | Branch Access |
| --- | --- | --- | --- | --- | --- |
| `owner` | `OWN-A01` | Ahmed Hassan | `owner.a@goldshop.local` | `Password123!` | `all_branches_access = true` |
| `manager` | `MGR-A01` | Mahmoud Adel | `manager.a@goldshop.local` | `Password123!` | `BR-01` (default), `BR-02` |
| `cashier` | `CSH-A01` | Sara Ali | `cashier.a@goldshop.local` | `Password123!` | `BR-01` (default) |
| `accountant` | `ACC-A01` | Khaled Youssef | `accountant.a@goldshop.local` | `Password123!` | `all_branches_access = true` |
| `workshop_manager` | `WKS-A01` | Tarek Mansour | `workshop.a@goldshop.local` | `Password123!` | `BR-01` (default) |
| `warehouse_keeper` | `WHS-A01` | Omar Nabil | `warehouse.a@goldshop.local` | `Password123!` | `BR-01` (default), `BR-02` |

#### `SHOP-B` — Branchless Independent Shop (`Al-Amal Independent Gold`: `has_branches = false`)

| Role | Employee Code | Name | Email | Password | Operating Scope |
| --- | --- | --- | --- | --- | --- |
| `owner` | `OWN-B01` | Mona Samir | `owner.b@goldshop.local` | `Password123!` | Shop-level (`omit X-Branch-Id`) |
| `cashier` | `CSH-B01` | Yasser Kamal | `cashier.b@goldshop.local` | `Password123!` | Shop-level (`omit X-Branch-Id`) |
| `accountant` | `ACC-B01` | Nadia Farouk | `accountant.b@goldshop.local` | `Password123!` | Shop-level (`omit X-Branch-Id`) |

### Seeded Development Fixtures

- **`SHOP-A`**: Branches `BR-01` & `BR-02`; Treasuries `TRS-BR-01` & `TRS-BR-02`; Merchant `MRC-SEED-01`; Scrap lot `SCRAP-SEED-A1`; Workshop order `WO-SEED-A1`; Sellable items `P1`, `P2`, and consigned `CON-ITEM-A1`; Open `BusinessPeriod`.
- **`SHOP-B`**: Branchless (`has_branches = false`); Merchant `MRC-SEED-01`; Scrap lot `SCRAP-SEED-B1`; Sellable items `P1`, `P2`; Open `BusinessPeriod` (sending `X-Branch-Id` returns `422 BRANCH_NOT_SUPPORTED`).

---

## 7. API Documentation, Swagger UI & Postman Suites

### Full PDF Reference Manual & OpenAPI 3.0 Spec

- **Complete 100-Page PDF Reference**: [`docs/GoldShop_Management_API_Documentation.pdf`](docs/GoldShop_Management_API_Documentation.pdf) — covers architecture, headers, error codes, RBAC matrix, all 10 seeded accounts, all **115** endpoints, and CLI operations.
- **OpenAPI 3.0 Specification**: [`storage/api-docs/api-docs.json`](storage/api-docs/api-docs.json) & [`storage/api-docs/api-docs.yaml`](storage/api-docs/api-docs.yaml) (**90** paths, **115** operations).

Regenerate OpenAPI docs and browse Swagger UI locally:

```bash
php artisan l5-swagger:generate
php artisan serve --host=127.0.0.1 --port=8000
# Open: http://127.0.0.1:8000/api/documentation
```

### Postman Collections (`docs/postman/`)

| Collection / Environment | Coverage | Guide / Purpose |
| --- | --- | --- |
| [`GoldShop_Complete_API.postman_collection.json`](docs/postman/GoldShop_Complete_API.postman_collection.json) | All **115** HTTP operations across **9** domains / **28** subfolders | Primary enterprise collection; pair with [`GoldShop_Complete_Local.postman_environment.json`](docs/postman/GoldShop_Complete_Local.postman_environment.json) (`113` vars) |
| [`POSTMAN_IMPORT_AND_TESTING_GUIDE.md`](docs/postman/POSTMAN_IMPORT_AND_TESTING_GUIDE.md) | Import, role-switching, safe execution order | Step-by-step Postman usage and financial safety checklist |
| [`POSTMAN_COLLECTION_ARCHITECTURE.md`](docs/postman/POSTMAN_COLLECTION_ARCHITECTURE.md) | Domain folder layout & `[Action] [Resource]` naming | Enterprise collection information architecture |
| [`GoldShop_Phase2_Sales_API.postman_collection.json`](docs/postman/GoldShop_Phase2_Sales_API.postman_collection.json) | Sales & treasury drill requests | Specialized Phase 2 suite + [`GoldShop_Phase2_Local.postman_environment.json`](docs/postman/GoldShop_Phase2_Local.postman_environment.json) |
| [`GoldShop_Phase4_Offline_Sync_API.postman_collection.json`](docs/postman/GoldShop_Phase4_Offline_Sync_API.postman_collection.json) | Offline POS sync & receipt outbox | Specialized Phase 4 suite + [`GoldShop_Phase4_Local.postman_environment.json`](docs/postman/GoldShop_Phase4_Local.postman_environment.json) |
| [`GoldShop_Phase5_Disaster_Recovery_API.postman_collection.json`](docs/postman/GoldShop_Phase5_Disaster_Recovery_API.postman_collection.json) | 49 RBAC & cross-tenant recovery requests | Specialized Phase 5 suite + [`GoldShop_Phase5_Local.postman_environment.json`](docs/postman/GoldShop_Phase5_Local.postman_environment.json) |

### Domain Endpoint Overview (`115` Operations)

| Domain | Scope / Guardrails | Ops | Subfolders & Endpoints |
| --- | --- | :---: | --- |
| **01 — Authentication & Access** | Public auth (`login`, `forgot-password`, `reset-password`) + Sanctum profile/context | **7** | `POST /api/auth/{login,forgot-password,reset-password,logout}`, `GET /api/auth/me`, `GET /api/v1/shops/{operating-context,branch-context}` |
| **02 — Platform Administration** | `platform.admin` (`super_admin` only) | **6** | `/api/v1/admin/shops*` (list, create, show, update, create employee, transfer ownership) |
| **03 — Shop & Organization** | `tenant.context` | **16** | Shop context (`/api/v1/shops/{current,{shop}}`), Branches (`/api/v1/shops/branches*`), Employees (`/api/v1/shops/users*`), `GET /api/v1/shops/audit-logs` |
| **04 — Inventory Management** | `tenant.context` + `Idempotency-Key` writes | **20** | `/api/v1/inventory/{items,movements,reconciliation,scrap-lots,workshop-orders,wastages/*/approve,transfers,consignments}` |
| **05 — Sales & Treasury** | `tenant.context` + `branch.context` + `DR-Q4` `operation_number` | **11** | `/api/v1/sales*`, `/api/v1/treasuries*`, `/api/v1/periods*` (open, statement, close current/by ID) |
| **06 — Merchant Ledger** | `tenant.context` + dual-unit journals | **22** | `/api/v1/merchants*`, `/api/v1/purchases*`, `/api/v1/settlements*`, `/api/v1/payments*`, `/api/v1/ledger/{accounts,journals}` |
| **07 — Offline POS & Synchronization** | `tenant.context` + device sequence fencing | **15** | `/api/v1/sync/{devices,operations,batches}`, `resolve-period`, `resolve-treasury`, `/api/v1/receipts/deliveries*` |
| **08 — Disaster Recovery** | Admin (`/v1/admin/*`) + Tenant (`/v1/recovery/*`); **no destructive HTTP restore** | **18** | Backups, durable-store verify, recovery runs & resume, 3-way reconciliation, and auditable discrepancy review (`DR-Q2`, `DR-Q5`) |

---

## 8. Background Workers & Scheduled Tasks

Defined in [`routes/console.php`](routes/console.php):

```bash
# Inspect registered scheduled tasks
php artisan schedule:list

# Run async workers manually (single bounded pass)
php artisan sync:work --once --max-jobs=100
php artisan receipts:work --once --max-jobs=50
```

| Schedule (`routes/console.php`) | Command | Overlap Protection & Role |
| --- | --- | --- |
| Every minute (`* * * * *`) | `sync:work --once --max-jobs=100` | `->withoutOverlapping(5)` — drains queued/retryable offline POS sync operations sequentially per device. |
| Every minute (`* * * * *`) | `receipts:work --once --max-jobs=100` | `->withoutOverlapping(5)` — executes transactional receipt outbox HTTP deliveries idempotently. |
| Every 5 minutes (`*/5 * * * *`) | `recovery:backfill --all` | `->withoutOverlapping(10)` + per-shop MySQL advisory lock — backfills missed committed invoices/closings into SQLite WAL across the non-XA crash window (`BLK-STG-06`). |

---

## 9. Disaster Recovery & Operational Runbook

### 9.1 SQLite WAL Durable Operation Store (`DR-Q1`)

Approved cashier sales (online & offline-synced, shop-owned & consigned) and daily period closings are appended inside Laravel `DB::afterCommit()` hooks to an independent SQLite WAL store managed by `SqliteDurableOperationStore` (`journal_mode = WAL`, `synchronous = FULL`, `busy_timeout = 5000`, `foreign_keys = ON`, `BEGIN IMMEDIATE` serialization, canonical `checksum_sha256` + optional `hmac_sha256`).

> **Physical Failure-Domain Warning**: In production, `RECOVERY_DURABLE_SQLITE_PATH` and `RECOVERY_BACKUPS_PATH` **must** live on physically independent block storage volumes separate from the MySQL/MariaDB `datadir` and be replicated off-host. Sharing one physical disk protects only against logical data loss, accidental tenant deletion, partial corruption, or DB rollbacks — **not** physical disk or host failure.

### 9.2 Recovery CLI Command Reference

All `--shop=` arguments accept a shop ID or shop code (e.g., `SHOP-A`):

```bash
# 1. Capture a non-locking consistent snapshot backup for one shop (zero locks on Shop B)
php artisan recovery:backup --shop=SHOP-A --snapshot=snap_shop_a_pre_sales

# 2. Verify SQLite WAL durable store health (PRAGMA integrity_check + per-row SHA-256/HMAC)
php artisan recovery:durable-store-verify
php artisan recovery:durable-store-verify --shop=SHOP-A

# 3. Create an online consistent snapshot of the SQLite WAL durable store (VACUUM INTO)
php artisan recovery:durable-store-backup --backup-id=durable_daily_20261210

# 4. Dry-run or execute crash-window backfill without mutating primary financial tables (BLK-STG-06)
php artisan recovery:backfill --shop=SHOP-A --dry-run
php artisan recovery:backfill --shop=SHOP-A --branch=BR-01
php artisan recovery:backfill --all

# 5. Execute or resume checkpointed lease-fenced cross-source recovery
php artisan recovery:run --shop=SHOP-A --snapshot=snap_shop_a_pre_sales --run-key=rec_incident_001
php artisan recovery:run --resume=42

# 6. Run 3-way cross-source reconciliation (human-readable or JSON)
php artisan recovery:reconcile --shop=SHOP-A
php artisan recovery:reconcile --shop=SHOP-A --run=42 --json
```

### 9.3 Selective Tenant Restore (`DR-Q2`, CLI-Only in Production)

`ShopRestoreService` is intentionally **never** exposed over HTTP. It restores strictly one tenant (`shop_id = target`) in topological FK order with `FOREIGN_KEY_CHECKS = 1` and PK-targeted chunked deletes (`DELETE WHERE id IN (...)`) so unrelated tenants continue operating without InnoDB secondary-index gap-lock blocking.

```bash
# Non-production / staging drill
php artisan recovery:restore \
  --shop=SHOP-A \
  --snapshot=snap_shop_a_pre_sales \
  --confirm-shop-code=SHOP-A \
  --restore-key=drill_restore_001

# Production emergency execution (requires BOTH env flag AND explicit CLI flags)
RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=true php artisan recovery:restore \
  --shop=SHOP-A \
  --snapshot=snap_shop_a_pre_sales \
  --confirm-shop-code=SHOP-A \
  --restore-key=prod_incident_001 \
  --allow-production-restore
```

### 9.4 Failure Scenarios & Operator Actions

| Scenario | Built-In System Behavior | Operator Response |
| --- | --- | --- |
| **Mid-run crash / worker kill (`F1`)** | Committed steps persist atomically in `recovery_run_steps`; active lease expires after `RECOVERY_LEASE_SECONDS`; uncommitted work rolls back cleanly. | Execute `php artisan recovery:run --resume=<run_id>` (or Owner `POST /api/v1/recovery/runs/{id}/resume`). |
| **Receipt ACK loss vs queued delivery (`F2`)** | `ReceiptReconciliationService` queries External Receipt Service outside DB transactions first, reconciles delivered receipts without resending, and sends pending ones once. | Inspect `recovery:reconcile --shop=SHOP-A --json` (`external_receipts_reconciled: true`). |
| **Orphaned external receipt (`F3`)** | System **never fabricates** invoices, journals, treasury movements, or inventory changes; holds mismatched closing open and marks `manual_review_required`. | Shop Owner investigates offline and transitions via `POST /api/v1/recovery/discrepancies/{id}/review` with mandatory `reason` & `notes`. |
| **External receipt outage (`5xx` / timeout, `F6`)** | `HttpExternalReceiptClient` fails closed; recovery finishes `status = failed`, `verdict = unverifiable` — never falsely `completed` / `matched`. | Restore provider health and run `recovery:run --resume=<run_id>`. |
| **SQLite WAL missing or corrupted (`F7`)** | Missing file or `PRAGMA integrity_check !== 'ok'` fails closed (`503 DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED`, `verdict = unverifiable`). Single-row checksum tamper isolates to `durable_log_checksum_invalid`. | Restore SQLite store from verified backup (`recovery:durable-store-backup`), verify (`recovery:durable-store-verify`), then resume recovery. |
| **Occupied primary key during replay (`F8`, `DR-Q3`)** | Never overwrites occupied PKs; allocates fresh IDs, records `old_id -> new_id` mappings, remaps dependent FKs/outbox/idempotency pointers, and verifies semantic parity. | Inspect `checkpoint.id_map` and `summary.semantic_checks` on the run. |
| **Concurrent recovery trigger (`CONC-REC-02`)** | `UNIQUE(shop_id, active_slot)` serializes same-shop triggers (`409 RECOVERY_ALREADY_IN_PROGRESS`) while other shops run unblocked. | Monitor the active run instead of starting a second parallel run. |

### 9.5 Non-XA Crash Window & RPO Boundaries

Because InnoDB and SQLite WAL do not share an XA two-phase commit coordinator, a hard crash strictly **after** MySQL `COMMIT` and **before** `DB::afterCommit()` finishes appending to SQLite leaves a narrow non-XA window:

- **Primary MySQL healthy**: Scheduled `recovery:backfill --all` (and manual `recovery:backfill --shop=...`) catches up missing operations idempotently without mutating financial tables.
- **Primary MySQL lost inside the window before backfill runs**: Any receipt already captured by the External Receipt Service surfaces as `orphaned_external_receipt` (`manual_review_required`); transactions captured by neither SQLite nor the external service require infrastructure-level **MySQL binary logging (PITR)** for zero-RPO recovery.

---

## 10. Testing, Multi-Process Concurrency & Code Style

[`phpunit.xml`](phpunit.xml) configures isolated execution strictly against `goldshopmanagementsystem_test` so the development database `goldshopmanagementsystem` is never modified.

```bash
# Run the complete Phase 0–5 suite sequentially (latest verified baseline: 208 passed, 7,575 assertions)
php artisan test

# Run multi-process InnoDB concurrency tests (OS child PHP processes with file barriers)
php artisan test --filter=Concurrency

# Run Phase 5 Disaster Recovery & Backfill tests
php artisan test tests/Unit/Recovery tests/Feature/Recovery tests/Feature/Concurrency/DisasterRecoveryConcurrencyTest.php

# Run Backfill CLI & concurrency suite specifically
php artisan test tests/Feature/Recovery/RecoveryBackfillCommandTest.php

# Check Laravel Pint code style (exit 0)
php vendor/bin/pint --test
```

Multi-process workers (`tests/Support/concurrent_*_worker.php`) spawn separate OS PHP child processes with distinct PIDs and independent InnoDB sessions — see [`docs/testing/concurrency-testing.md`](docs/testing/concurrency-testing.md) and [`docs/testing/testing-strategy.md`](docs/testing/testing-strategy.md).

---

## 11. Deployment Readiness & External Prerequisites

Current staging assessment in [`docs/deployment/STAGING_READINESS_REPORT.md`](docs/deployment/STAGING_READINESS_REPORT.md): **`HOLD` (Ready for Staging Verification; Not Ready for Production)** until all infrastructure prerequisites are verified on a dedicated staging environment:

1. **MySQL `8.0+` Runtime Verification**: Local tests ran on `10.4.27-MariaDB` InnoDB. Run migrations and the full regression + concurrency test suites on actual **MySQL `8.0+`** (especially binary `JSON` ordering & Linux case sensitivity).
2. **Live Staging External Receipt Provider (`RECEIPT_DRIVER=http`)**: Local tests use `FakeExternalReceiptClient` and mocked `HttpExternalReceiptClient` failure/retry suites. Verify live delivery, `X-Idempotency-Key` dedup, lookup, and list contracts against the staging provider.
3. **Independent Physical Block Storage (`DR-Q1`)**: Provision separate block storage volumes for `RECOVERY_DURABLE_SQLITE_PATH` and `RECOVERY_BACKUPS_PATH` plus managed secret `RECOVERY_DURABLE_HMAC_KEY`.
4. **Off-Host Encrypted Backups & MySQL `8.0+` Restore Drill**: Execute off-host backup encryption/replication and a selective `recovery:restore` drill on staging MySQL `8.0+`.
5. **MySQL Binlog / PITR & Cron Scheduler Monitoring**: Enable `ROW` binary logging + `sync_binlog=1` + GTID PITR and configure OS cron (`* * * * * php artisan schedule:run`) with alerting on non-zero `recovery:backfill` exits.

### Tracked Non-Phase-5 Carry-Forward Items (`DR-Q6`, `DR-Q7`)

- Minor Phase 4 follow-up notes `NEW-P4-01` and `NEW-P4-02` remain explicitly outside Phase 5 scope.
- Installment collection remains excluded from replay/reconciliation scope (`DR-Q6`).
- Concrete OTP SMS/email transport remains an extension point behind `OtpChannelContract`.

---

## 12. Documentation Index

| Document | Purpose |
| --- | --- |
| [`docs/GoldShop_Management_API_Documentation.pdf`](docs/GoldShop_Management_API_Documentation.pdf) | Complete 100-page API Reference Manual (architecture, RBAC, seeded accounts, 115 endpoints, CLI) |
| [`docs/architecture/system-overview.md`](docs/architecture/system-overview.md) | System overview, domain boundaries & dependency map |
| [`docs/architecture/database-design.md`](docs/architecture/database-design.md) | Database schema design, composite FKs, constraints & recovery tables |
| [`docs/architecture/erd.md`](docs/architecture/erd.md) | Entity-relationship diagrams |
| [`docs/architecture/architectural-decisions.md`](docs/architecture/architectural-decisions.md) | Architectural Decision Records (`ADR-001` – `ADR-013`) |
| [`docs/business-requirements/traceability-matrix.md`](docs/business-requirements/traceability-matrix.md) | Full requirement traceability matrix (`Ticket 01` – `Ticket 05`) |
| [`docs/architecture/phase-5-disaster-recovery-plan.md`](docs/architecture/phase-5-disaster-recovery-plan.md) | Locked V2 Phase 5 Disaster Recovery plan (`DR-Q1` – `DR-Q7`) |
| [`docs/audits/PHASE_5_FINAL_ACCEPTANCE_REAUDIT_AFTER_BATCH_3.md`](docs/audits/PHASE_5_FINAL_ACCEPTANCE_REAUDIT_AFTER_BATCH_3.md) | Final Independent Acceptance Re-Audit (`ACCEPTED WITH CONDITIONS`) |
| [`docs/deployment/STAGING_READINESS_REPORT.md`](docs/deployment/STAGING_READINESS_REPORT.md) | 5-workstream Staging Readiness Assessment (`HOLD`) |
| [`docs/audits/RECOVERY_BACKFILL_IMPLEMENTATION_REPORT.md`](docs/audits/RECOVERY_BACKFILL_IMPLEMENTATION_REPORT.md) | Operational `recovery:backfill` CLI & scheduler verification (`BLK-STG-06`) |
| [`docs/postman/POSTMAN_IMPORT_AND_TESTING_GUIDE.md`](docs/postman/POSTMAN_IMPORT_AND_TESTING_GUIDE.md) | Complete Postman import, auth & safe workflow guide |
| [`docs/postman/POSTMAN_COLLECTION_ARCHITECTURE.md`](docs/postman/POSTMAN_COLLECTION_ARCHITECTURE.md) | Enterprise Postman collection domain architecture (`POSTMAN_ARCHITECTURE_REFACTOR_AUDIT.md`) |
| [`docs/testing/testing-strategy.md`](docs/testing/testing-strategy.md) | Test architecture & multi-process concurrency guide ([`concurrency-testing.md`](docs/testing/concurrency-testing.md)) |
