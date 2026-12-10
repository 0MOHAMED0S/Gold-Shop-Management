<div align="center">

# Gold Shop Management System

**Multi-Tenant, Concurrency-Safe, Financial-Grade REST API for Gold Jewelry Retail, Inventory, Ledger Accounting & Disaster Recovery**

![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=flat-square&logo=php&logoColor=white)
![MySQL 8.0 / MariaDB](https://img.shields.io/badge/MySQL%208.0%2B%20%7C%20MariaDB-InnoDB-4479A1?style=flat-square&logo=mysql&logoColor=white)
![SQLite WAL](https://img.shields.io/badge/Durable%20Store-SQLite%20WAL-003B57?style=flat-square&logo=sqlite&logoColor=white)
![OpenAPI 3.0](https://img.shields.io/badge/OpenAPI-3.0.0%20%C2%B7%20115%20Ops-6BA539?style=flat-square&logo=openapiinitiative&logoColor=white)
![Tests](https://img.shields.io/badge/PHPUnit-208%20Passed%20%C2%B7%207%2C575%20Assertions-2EA44F?style=flat-square)

Supporting both **multi-branch shops (Type A)** and **branchless independent shops (Type B)** inside a single unified Laravel 12 schema — with zero floating-point math, idempotent financial writes, dual-unit ledgers, offline POS synchronization, and tenant-isolated disaster recovery.

</div>

---

## Table of Contents

- [Architecture Overview](#architecture-overview)
- [Core Capabilities & Financial Invariants](#core-capabilities--financial-invariants)
- [Tech Stack & Requirements](#tech-stack--requirements)
- [Quick Start](#quick-start)
- [Configuration](#configuration)
- [API Usage Example](#api-usage-example)
- [API Endpoints Summary (OpenAPI 3.0)](#api-endpoints-summary-openapi-30)
- [Seeded Development Accounts & Fixtures](#seeded-development-accounts--fixtures)
- [Background Workers & Scheduled Jobs](#background-workers--scheduled-jobs)
- [Disaster Recovery & Operational CLI](#disaster-recovery--operational-cli)
- [Testing & Multi-Process Concurrency](#testing--multi-process-concurrency)
- [Project Structure & Production Checklist](#project-structure--production-checklist)

---

## Architecture Overview

```mermaid
flowchart LR
    C["POS / Web / Mobile Clients"] -->|"Bearer Token + X-Branch-Id + Idempotency-Key"| API["Laravel 12 REST API<br/>Sanctum · Spatie RBAC · OperatingContext"]
    API --> DOM["Domain Services<br/>Inventory · Sales · Dual Ledger · Sync · Recovery"]
    DOM -->|"Row Locks & Composite Tenant FKs"| DB[("MySQL 8.0+ / MariaDB<br/>InnoDB Primary Store")]
    DOM -->|"DB::afterCommit() + SHA-256/HMAC"| WAL[("SQLite WAL<br/>Independent Durable Store")]
    DOM -->|"Transactional Outbox"| EXT["External Receipt Service<br/>(HTTP Client / Fail-Closed)"]
    SCH["Scheduler & CLI Workers<br/>sync:work · receipts:work · recovery:backfill"] --> DOM
```

### Design Highlights

| Pillar | Guarantee |
| --- | --- |
| **Unified Multi-Tenancy** | Single database schema for both **Type A (branched)** and **Type B (branchless)** shops without synthetic branch rows; enforced via [`OperatingContext`](app/Support/Tenancy/OperatingContext.php) and composite foreign keys. |
| **Exact Integer Arithmetic** | Zero floating-point math. All currency totals use integer **piasters** (`1 EGP = 100 piasters`); all gold weights use integer **milligrams** (`1 g = 1,000 mg`) via [`ExactIntegerMath`](app/Support/Math/ExactIntegerMath.php). |
| **Strict Idempotency** | Order-insensitive payload hashing across financial mutations (`Idempotency-Key`): identical retries replay the original response; modified payloads fail closed with `409 Conflict`. |
| **Append-Only Auditability** | Posted `inventory_movements`, `treasury_movements`, `journal_entries`, `daily_closings`, and `audit_logs` are immutable. Corrections occur exclusively through compensating counter-entries in an open period. |
| **Tenant-Safe Recovery** | Non-locking per-shop snapshots, CLI-only selective single-shop restore keeping `FOREIGN_KEY_CHECKS = 1`, three-way reconciliation, and zero synthetic financial record fabrication. |

---

## Core Capabilities & Financial Invariants

1. **Identity, Governance & Access Control (`7 Roles`, `44 Permissions`)**
   - Sanctum Bearer authentication, configurable token expiration, per-user/IP rate limiters (`auth-login`, `auth-password`, `api`), and strict split between Platform Admin (`/api/v1/admin/*`) and Tenant scopes.
   - Branch-restricted staff automatically receive masked cross-branch ledger details and redacted (`null`) central treasury balances.

2. **Gold Inventory Lifecycle**
   - Scrap gold lot intake, workshop fabrication dispatch and receipt, Owner approval gate for excess melting wastage, inter-branch transfers (`in_transit`, partial receipts, mutually exclusive accept/cancel), merchant consignment separation, and movement-anchored weight conservation reconciliation.

3. **Atomic POS Sales & Operating Treasuries**
   - Single-transaction multi-item sales enforcing open business periods, active treasuries, row-level item locking, dual-unit journal posting, unique tenant `operation_number` tracking, and transactional receipt outbox queueing.

4. **Dual-Unit Merchant Ledger & Daily Closing**
   - Double-entry general ledger balancing **cash (`piasters`)** and **gold weight (`milligrams`) per karat** independently.
   - 100% ledger-derived merchant balances (no mutable cached balance columns), exact `HALF_UP` gold-to-money settlements, settlement-linked payments with reversal guards (`409 SETTLEMENT_HAS_ACTIVE_PAYMENTS`), and immutable SHA-256 `daily_closings`.

5. **Offline POS Synchronization & Transactional Receipt Outbox**
   - POS device registration/revocation, per-device monotonic sequence queues with InnoDB lease fencing, `client_created_at` business-date & 5-minute clock-skew validation, dedicated `resolve-period` and `resolve-treasury` conflict endpoints, and fail-closed HTTP external receipt delivery workers.

6. **Shop-Scoped Disaster Recovery & 3-Way Reconciliation**
   - Independent SQLite WAL durable operation store for committed sales and daily closings, non-locking tenant JSON snapshot backups, checkpointed lease-fenced recovery with safe `old_id -> new_id` primary-key remapping, Owner-only auditable discrepancy review, and scheduled crash-window backfill.

---

## Tech Stack & Requirements

- **PHP**: `8.2+` (verified on `8.2.0`) with extensions `bcmath`, `curl`, `json`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `tokenizer`, `xml`
- **Framework**: Laravel `^12.0`
- **Packages**: Laravel Sanctum `^4.5`, Spatie Laravel Permission `^6.25`, L5-Swagger `^11.4` (`OpenAPI 3.0.0`), PHPUnit `^11.5.50`, Laravel Pint `^1.24`
- **Database**: **MySQL `8.0+`** *(production target)* or **MariaDB `10.4+`** *(local dev/CI)* — InnoDB engine, `utf8mb4`
- **Durable Store**: SQLite 3 (`WAL` mode, `synchronous = FULL`, `BEGIN IMMEDIATE` serialization)
- **Production Storage**: Separate physical volumes recommended for primary DB data, SQLite WAL store, and tenant backup archives

---

## Quick Start

### 1. Clone & Install Dependencies

```bash
git clone https://github.com/0MOHAMED0S/Gold-Shop-Management.git
cd Gold-Shop-Management
composer install
cp .env.example .env
php artisan key:generate
```

### 2. Create Databases

Create both the local development database and the isolated PHPUnit test database:

```sql
CREATE DATABASE IF NOT EXISTS `goldshopmanagementsystem`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE DATABASE IF NOT EXISTS `goldshopmanagementsystem_test`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### 3. Migrate, Seed & Start Server

```bash
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Interactive OpenAPI / Swagger UI is served locally at:

- `http://127.0.0.1:8000/api/documentation`

---

## Configuration

Full defaults are documented in [`.env.example`](.env.example), [`config/recovery.php`](config/recovery.php), [`config/sync.php`](config/sync.php), and [`config/receipts.php`](config/receipts.php).

| Environment Variable | Local Default | Production / Staging Guidance |
| --- | --- | --- |
| `DB_DATABASE` | `goldshopmanagementsystem` | Dedicated MySQL `8.0+` InnoDB schema |
| `SANCTUM_TOKEN_EXPIRATION` | `480` | Token TTL in minutes |
| `RECEIPT_DRIVER` | `fake` | Must be `http` with a valid `RECEIPT_HTTP_BASE_URL` and `RECEIPT_HTTP_API_TOKEN` |
| `RECOVERY_DURABLE_SQLITE_PATH` | `storage/app/recovery-durable/...` | Mount on a **separate physical block volume** from MySQL `datadir` |
| `RECOVERY_DURABLE_HMAC_KEY` | *(empty)* | 32+ random bytes for tamper-evident HMAC-SHA256 row checksums |
| `RECOVERY_BACKUPS_PATH` | `storage/app/recovery-backups` | Separate backup storage volume replicated off-host |
| `RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE` | `false` | Keep `false`; enable only during an approved CLI restore |
| `QUEUE_CONNECTION` / `CACHE_STORE` | `database` | Switch to `redis` (`phpredis`) in staging and production |

<details>
<summary><strong>Offline Sync &amp; Receipt Outbox Tuning Variables</strong></summary>

```dotenv
SYNC_INLINE_DRAIN_ENABLED=true
SYNC_INLINE_DRAIN_MAX_OPERATIONS=25
SYNC_INLINE_DRAIN_MAX_DURATION_MS=2500
SYNC_DEVICE_LEASE_SECONDS=30
SYNC_RETRY_BASE_BACKOFF_SECONDS=5
SYNC_RETRY_MAX_BACKOFF_SECONDS=300
SYNC_MAX_FUTURE_CLOCK_SKEW_SECONDS=300
SYNC_MAX_BATCH_SIZE=100

RECEIPT_MAX_ATTEMPTS=10
RECEIPT_LEASE_SECONDS=30
RECEIPT_RETRY_BASE_BACKOFF_SECONDS=5
RECEIPT_RETRY_MAX_BACKOFF_SECONDS=300
RECEIPT_MANUAL_RETRY_EXTRA_ATTEMPTS=5
RECEIPT_HTTP_TIMEOUT_SECONDS=10
```

</details>

---

## API Usage Example

All protected endpoints require `Accept: application/json` and `Authorization: Bearer <token>`. On branched shops (`has_branches = true`), pass `X-Branch-Id` when operating across branches (omitted for branchless shops).

### 1. Authenticate

```bash
curl -X POST http://127.0.0.1:8000/api/auth/login \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "email": "owner.a@goldshop.local",
    "password": "Password123!",
    "device_name": "pos-workstation-01"
  }'
```

### 2. Create an Idempotent Multi-Item Gold Sale

```bash
curl -X POST http://127.0.0.1:8000/api/v1/sales \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "X-Branch-Id: 1" \
  -H "Idempotency-Key: sale-op-001" \
  -d '{
    "item_codes": ["P1", "P2"],
    "payment_method": "cash",
    "operation_number": "OP-2026-0001",
    "customer_name": "Hassan Mohamed"
  }'
```

### Standard Response Envelope

```json
{
  "success": true,
  "message": "OK",
  "data": { "...": "..." },
  "meta": {
    "current_page": 1,
    "per_page": 20,
    "total": 42,
    "last_page": 3
  }
}
```

---

## API Endpoints Summary (OpenAPI 3.0)

The complete **90-path / 115-operation** contract is defined in [`routes/api.php`](routes/api.php) and generated in [`storage/api-docs/api-docs.json`](storage/api-docs/api-docs.json) & [`storage/api-docs/api-docs.yaml`](storage/api-docs/api-docs.yaml).

| Domain | Scope | Ops | Key Endpoints |
| --- | --- | :---: | --- |
| **Authentication & Access** | Public / Sanctum | **7** | `POST /api/auth/{login,forgot-password,reset-password,logout}`, `GET /api/auth/me`, `GET /api/v1/shops/{operating-context,branch-context}` |
| **Platform Administration** | `platform.admin` | **6** | `GET\|POST /api/v1/admin/shops`, `GET\|PATCH /api/v1/admin/shops/{shop}`, `employees`, `transfer-ownership` |
| **Shop & Organization** | `tenant.context` | **16** | `/api/v1/shops/{current,{shop}}`, `/api/v1/shops/branches*`, `/api/v1/shops/users*`, `GET /api/v1/shops/audit-logs` |
| **Inventory Lifecycle** | `tenant.context` + Idempotency | **20** | `/api/v1/inventory/{items,movements,reconciliation,scrap-lots,workshop-orders,wastages/*/approve,transfers,consignments}` |
| **Sales & Treasuries** | `tenant.context` + `branch.context` | **11** | `/api/v1/sales*`, `/api/v1/treasuries*`, `/api/v1/periods*` (open, statement, close current/by ID) |
| **Merchant & General Ledger** | `tenant.context` + Dual-Unit | **22** | `/api/v1/merchants*`, `/api/v1/purchases*`, `/api/v1/settlements*`, `/api/v1/payments*`, `/api/v1/ledger/{accounts,journals}` |
| **Offline POS Sync & Receipts** | `tenant.context` + Lease Fencing | **15** | `/api/v1/sync/{devices,operations,batches}`, `resolve-period`, `resolve-treasury`, `/api/v1/receipts/deliveries*` |
| **Disaster Recovery** | Admin / Owner / Accountant (RO) | **18** | `/api/v1/admin/shops/{shop}/recovery/*`, `/api/v1/admin/recovery/durable-store/verify`, `/api/v1/recovery/{runs,reconcile,discrepancies}` |

> **Security Note**: Destructive tenant database restoration is intentionally **never exposed over HTTP** and runs exclusively via `php artisan recovery:restore`.

---

## Seeded Development Accounts & Fixtures

[`DatabaseSeeder`](database/seeders/DatabaseSeeder.php) runs [`RoleAndPermissionSeeder`](database/seeders/RoleAndPermissionSeeder.php) (7 canonical roles, 44 Sanctum permissions) and [`DevelopmentShopSeeder`](database/seeders/DevelopmentShopSeeder.php) (automatically skipped and blocked in production).

All **10** local development logins share the password **`Password123!`**:

| Tenant / Context | Role | Employee Code | Email | Scope |
| --- | --- | :---: | --- | --- |
| **Platform** | `super_admin` | — | `superadmin@goldshop.local` | `/api/v1/admin/*` only |
| **`SHOP-A`** *(Branched)* | `owner` | `OWN-A01` | `owner.a@goldshop.local` | `all_branches_access = true` |
| **`SHOP-A`** *(Branched)* | `manager` | `MGR-A01` | `manager.a@goldshop.local` | `BR-01` (default), `BR-02` |
| **`SHOP-A`** *(Branched)* | `cashier` | `CSH-A01` | `cashier.a@goldshop.local` | `BR-01` (default) |
| **`SHOP-A`** *(Branched)* | `accountant` | `ACC-A01` | `accountant.a@goldshop.local` | `all_branches_access = true` (`recovery.reconcile` read-only) |
| **`SHOP-A`** *(Branched)* | `workshop_manager` | `WKS-A01` | `workshop.a@goldshop.local` | `BR-01` (default) |
| **`SHOP-A`** *(Branched)* | `warehouse_keeper` | `WHS-A01` | `warehouse.a@goldshop.local` | `BR-01` (default), `BR-02` |
| **`SHOP-B`** *(Branchless)* | `owner` | `OWN-B01` | `owner.b@goldshop.local` | Shop-level (omit `X-Branch-Id`) |
| **`SHOP-B`** *(Branchless)* | `cashier` | `CSH-B01` | `cashier.b@goldshop.local` | Shop-level (omit `X-Branch-Id`) |
| **`SHOP-B`** *(Branchless)* | `accountant` | `ACC-B01` | `accountant.b@goldshop.local` | Shop-level (`recovery.reconcile` read-only) |

<details>
<summary><strong>Seeded Development Fixtures (SHOP-A &amp; SHOP-B)</strong></summary>

- **`SHOP-A` (`Al-Noor Gold & Jewelry`)**: Branches `BR-01` (Downtown, main) & `BR-02` (Zamalek); Treasuries `TRS-BR-01` & `TRS-BR-02`; Merchant `MRC-SEED-01`; Scrap lot `SCRAP-SEED-A1`; Workshop order `WO-SEED-A1`; Sellable items `P1`, `P2`, and consigned `CON-ITEM-A1`; Open initial `BusinessPeriod`.
- **`SHOP-B` (`Al-Amal Independent Gold`)**: Branchless (`has_branches = false`); Merchant `MRC-SEED-01`; Scrap lot `SCRAP-SEED-B1`; Sellable items `P1`, `P2`; Open initial `BusinessPeriod` (sending `X-Branch-Id` returns `422 BRANCH_NOT_SUPPORTED`).

</details>

---

## Background Workers & Scheduled Jobs

Scheduled tasks are registered in [`routes/console.php`](routes/console.php):

```bash
# View configured schedules
php artisan schedule:list

# Run bounded worker passes manually
php artisan sync:work --once --max-jobs=100
php artisan receipts:work --once --max-jobs=50
```

| Schedule | Command | Overlap Protection | Purpose |
| --- | --- | --- | --- |
| `* * * * *` | `sync:work --once --max-jobs=100` | `withoutOverlapping(5)` | Sequential per-device offline POS sync drain |
| `* * * * *` | `receipts:work --once --max-jobs=100` | `withoutOverlapping(5)` | Idempotent external receipt outbox delivery |
| `*/5 * * * *` | `recovery:backfill --all` | `withoutOverlapping(10)` + DB advisory lock | Crash-window catch-up backfill into SQLite WAL without mutating financial tables |

---

## Disaster Recovery & Operational CLI

All Artisan recovery commands live under [`app/Console/Commands`](app/Console/Commands) and accept either a numeric shop ID or shop code (`--shop=SHOP-A`).

```bash
# Non-locking tenant snapshot backup
php artisan recovery:backup --shop=SHOP-A --snapshot=snap_shop_a

# SQLite WAL integrity audit (PRAGMA integrity_check + SHA-256/HMAC) & online snapshot
php artisan recovery:durable-store-verify --shop=SHOP-A
php artisan recovery:durable-store-backup --backup-id=durable_daily_01

# Non-destructive crash-window backfill (supports --dry-run, --shop, --branch, --all)
php artisan recovery:backfill --shop=SHOP-A --dry-run
php artisan recovery:backfill --all

# Checkpointed cross-source recovery run & 3-way reconciliation
php artisan recovery:run --shop=SHOP-A --snapshot=snap_shop_a --run-key=rec_001
php artisan recovery:run --resume=42
php artisan recovery:reconcile --shop=SHOP-A --json

# Selective single-tenant restore (CLI-only in production)
php artisan recovery:restore --shop=SHOP-A --snapshot=snap_shop_a --confirm-shop-code=SHOP-A --restore-key=restore_001
```

<details>
<summary><strong>Recovery Guarantees, Non-XA Window &amp; Operational Failure Handling</strong></summary>

- **Non-XA Crash Window Disclosure**: Because InnoDB and SQLite WAL do not share an XA two-phase commit coordinator, a crash strictly between MySQL `COMMIT` and `DB::afterCommit()` leaves a narrow window:
  - When primary MySQL remains healthy, `recovery:backfill` catches up missed records idempotently.
  - When primary MySQL is lost inside that window, receipts already captured externally are surfaced as `orphaned_external_receipt` (`manual_review_required`) without fabricating DB records; pairing with MySQL binary logging (PITR) closes the remaining RPO gap.
- **Physical Failure Domains**: Sharing one physical disk between `DB_DATABASE`, `RECOVERY_DURABLE_SQLITE_PATH`, and `RECOVERY_BACKUPS_PATH` protects against logical DB loss/rollbacks only, not hardware disk loss. Mount them on independent storage volumes and replicate backups off-host.
- **Fail-Closed Verification**: Outages (`5xx` / timeout) on the external receipt provider or structural SQLite corruption mark recovery runs `failed` / `verdict = unverifiable` rather than returning a false success.
- **PK Collision Safety**: Selective restore never overwrites an existing tenant or unrelated row on an occupied ID; it allocates fresh PKs, maintains explicit `old_id -> new_id` remaps across FKs and JSON references, and validates semantic financial parity.

</details>

---

## Testing & Multi-Process Concurrency

[`phpunit.xml`](phpunit.xml) isolates all test runs strictly to `goldshopmanagementsystem_test` without touching `goldshopmanagementsystem`.

```bash
# Run complete Phase 0–5 automated suite (208 passed, 7,575 assertions on 10.4.27-MariaDB)
php artisan test

# Run real OS multi-process InnoDB concurrency suites
php artisan test --filter=Concurrency

# Run Disaster Recovery & Backfill suites
php artisan test tests/Unit/Recovery tests/Feature/Recovery tests/Feature/Concurrency/DisasterRecoveryConcurrencyTest.php

# Verify code style with Laravel Pint
php vendor/bin/pint --test

# Regenerate OpenAPI JSON & YAML specifications
php artisan l5-swagger:generate
```

---

## Project Structure & Production Checklist

```text
GoldShopManagementSystem/
├── app/
│   ├── Console/Commands/       # Async workers & recovery:* Artisan commands
│   ├── Enums/                  # Canonical roles, 44 permissions, statuses & error codes
│   ├── Http/
│   │   ├── Controllers/Api/    # Auth, Platform Admin & v1 domain controllers
│   │   ├── Middleware/         # platform.admin, tenant.context, branch.context, user.active
│   │   └── Requests/           # Strictly validated domain FormRequests
│   ├── Models/                 # 39 Eloquent models across all modules
│   ├── Policies/               # Granular shop, branch, ledger, sync & recovery policies
│   └── Services/               # Inventory, Sales, Ledger, Sync, Receipts & Recovery engines
├── config/                     # recovery.php, sync.php, receipts.php, l5-swagger.php
├── database/
│   ├── migrations/             # 45 schema migrations (53 InnoDB tables)
│   └── seeders/                # RoleAndPermissionSeeder & non-prod DevelopmentShopSeeder
├── routes/
│   ├── api.php                 # 115 versioned API operations
│   └── console.php             # Scheduled sync, receipt & backfill jobs
├── storage/api-docs/           # Generated OpenAPI 3.0.0 JSON & YAML specs
└── tests/                      # Unit, Feature, Support & multi-process Concurrency suites
```

### Pre-Production Infrastructure Checklist

Before deploying to production, verify the following infrastructure prerequisites in your staging environment:

1. **MySQL `8.0+` Staging Verification**: Run all 45 migrations and full PHPUnit + concurrency suites against a live **MySQL `8.0+`** instance (local verification ran on `10.4.27-MariaDB` InnoDB).
2. **Live External Receipt Provider**: Configure `RECEIPT_DRIVER=http` with a reachable `RECEIPT_HTTP_BASE_URL` and `RECEIPT_HTTP_API_TOKEN` and validate end-to-end delivery, retry, and reconciliation.
3. **Independent Storage & Encryption**: Mount `RECOVERY_DURABLE_SQLITE_PATH` and `RECOVERY_BACKUPS_PATH` on physically separate block volumes with `RECOVERY_DURABLE_HMAC_KEY` configured and off-host encrypted backup replication.
4. **MySQL Binlog / PITR & Cron Scheduler**: Enable MySQL `ROW` binary logging + GTID PITR and register `* * * * * php artisan schedule:run` for `sync:work`, `receipts:work`, and `recovery:backfill --all`.
