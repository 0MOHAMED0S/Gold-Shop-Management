# Gold Shop Management System

A multi-tenant, concurrency-safe, financial-grade RESTful backend for independent gold shops—supporting both **multi-branch shops (Type A)** and **branchless independent shops (Type B)** within a single unified schema and codebase.

---

## 1. Project Overview

The Gold Shop Management System is engineered for correctness, financial integrity, and tenant isolation across all five backend modules:

- **Phase 0 — Core Foundation (`CORE`)**: Multi-tenancy (Type A branched & Type B branchless without fake branch rows), Sanctum auth, Spatie RBAC with granular permissions & multi-role users, unified `OperatingContext`, composite cross-tenant FKs, immutable `audit_logs`, and exact integer math (`ExactIntegerMath`).
- **Phase 1 — Inventory Lifecycle (`INVENTORY`, Ticket 04)**: Scrap gold intake, workshop dispatch/receipt, excess wastage owner approval gate, inter-branch transfers (`in_transit`, partial receipt, cancel mutual exclusion), merchant consignment separation, immutable `inventory_movements`, DB-backed idempotency, and movement-anchored weight reconciliation.
- **Phase 2 — Sales & Idempotency (`SALES`, Ticket 01)**: Single-transaction multi-item sales (`P1 + P2`), strict server-side `shop_id`/`branch_id` resolution, order-insensitive canonical idempotency (`[P1, P2]` === `[P2, P1]`), `409` payload mismatch detection, minimal operating-location treasuries & immutable `treasury_movements`, restart replay durability, and 60-request multi-instance HTTP concurrency verification.
- **Phase 3 — Merchant Ledger & Daily Closing (`LEDGER`, Ticket 02)**: Dual-unit integer double-entry ledger (piasters & milligrams balanced independently and per karat), ledger-derived merchant statements (zero mutable balance columns), exact `HALF_UP` gold-to-money settlements (`37,125 * 420,004 / 1,000 = 155,926.49 EGP`), settlement-linked payments & treasury outflow integration, settlement reversal dependency guard (`409 SETTLEMENT_HAS_ACTIVE_PAYMENTS`), exact historical reversals immune to market rate shifts, immutable `daily_closings` with SHA-256 checksum, and consigned gold sale payables.
- **Phase 4 — Offline POS Sync & Transactional Receipt Outbox (`SYNC`, Ticket 03)**: POS device lifecycle & revocation, per-device monotonic sequence processing (`WAITING`, `PROCESSING`, `SUCCEEDED`, `REJECTED`, `RETRY_WAIT`, `AWAITING_RESOLUTION`), mandatory `client_created_at` with shop-timezone business date derivation and 5-minute future skew rejection, InnoDB lease fencing, separate closed-period & retired-treasury manual resolution endpoints, transactional `receipt_deliveries` outbox, fail-closed driver configuration (`http` required in production/staging), and idempotent receipt delivery workers.
- **Phase 5 — Shop-Scoped Disaster Recovery & Cross-Source Reconciliation (`RECOVERY`, Ticket 05)**: Non-locking consistent tenant snapshot backups (`ShopBackupService`), CLI/service-only PK-targeted selective tenant restore preserving `FOREIGN_KEY_CHECKS=1` without impacting other shops (`ShopRestoreService`), separate SQLite WAL durable cashier/closing store (`DurableOperationStore`), checkpointed lease-fenced resumable cross-source recovery (`ShopRecoveryService`, `DurableOperationReplayService`, `ReceiptReconciliationService`), 4-category 3-way reconciliation (`missing`, `duplicated`, `conflicting`, `unverifiable`), safe `old_id -> new_id` PK remapping (`DR-Q3`), nullable tenant-unique `invoices.operation_number` (`DR-Q4`), and Owner-only auditable discrepancy review with zero financial fabrication (`DR-Q5`).

> **Implementation Status**: Phases 0–3 are implemented and audited; Phase 4 is **Approved with Conditions** (`docs/audits/PHASE_4_SECOND_INDEPENDENT_ACCEPTANCE_AUDIT.md`); Phase 5 Steps 1–4 are implemented and tested locally on `10.4.27-MariaDB` InnoDB and **await final review and independent acceptance audit** (not yet declared production-ready; see Section 16 for external prerequisites).

---

## 2. Technology Stack

- **Framework**: Laravel 12 (`^12.0`)
- **Language**: PHP 8.2+ (verified on PHP `8.2.0`)
- **Primary Database**: MySQL 8.0+ (production target) / MariaDB 10.4+ (local dev/CI) InnoDB (strict SQL mode, `utf8mb4`)
- **Separate Durable Operation Store (Phase 5, `DR-Q1`)**: SQLite (`pdo_sqlite`) in `WAL` mode with `PRAGMA synchronous = FULL`, `BEGIN IMMEDIATE` serialization, and per-row SHA-256 (optional HMAC-SHA256) integrity verification
- **Authentication**: Laravel Sanctum (`^4.5`)
- **Authorization**: Spatie Laravel Permission (`^6.25`, `sanctum` guard) + Laravel Policies
- **API Docs**: OpenAPI 3.0 / Swagger UI (`darkaonline/l5-swagger` `^11.4`, JSON + YAML parity)
- **Testing**: PHPUnit 11 (`^11.5.50`) + real multi-process InnoDB concurrency runner
- **Code Style**: Laravel Pint (`^1.24`)

---

## 3. Requirements

- PHP >= 8.2 with extensions: `bcmath`, `curl`, `json`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `tokenizer`, `xml`
- Composer >= 2.5
- MySQL 8.0+ (production target) or MariaDB 10.4+ (InnoDB engine)
- Independent storage volumes in production for:
  1. Primary MySQL/MariaDB data directory
  2. Separate SQLite WAL durable operation store (`RECOVERY_DURABLE_SQLITE_PATH`)
  3. Tenant backup snapshots & SQLite store backups (`RECOVERY_BACKUPS_PATH`)
- Redis (optional in local dev; recommended for staging/production queues and rate limiting)

---

## 4. Installation

```bash
git clone <repository-url> GoldShopManagementSystem
cd GoldShopManagementSystem
composer install
cp .env.example .env
php artisan key:generate
```

---

## 5. Environment Configuration

Configure `.env` with your database, sync, receipt delivery, and disaster recovery settings (see `.env.example` for all keys):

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

QUEUE_CONNECTION=database
CACHE_STORE=database
SANCTUM_TOKEN_EXPIRATION=480
L5_SWAGGER_GENERATE_YAML_COPY=true

# Phase 4: Offline Sync & Receipt Outbox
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

# Phase 5: Disaster Recovery (DR-Q1, DR-Q2)
# Production MUST mount these on independent volumes separated from the MySQL data volume!
RECOVERY_DURABLE_SQLITE_PATH=/var/lib/goldshop-durable/durable_operations.sqlite
# Optional HMAC-SHA256 secret for tamper-evident durable rows:
# RECOVERY_DURABLE_HMAC_KEY=
RECOVERY_DURABLE_BUSY_TIMEOUT_MS=5000
RECOVERY_BACKUPS_PATH=/var/backups/goldshop-tenants
RECOVERY_LEASE_SECONDS=120
# Keep false unless performing an approved, CLI-executed emergency production restore:
RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=false
```

---

## 6. Database Setup & Migrations

Create both the application database and isolated test database:

```sql
CREATE DATABASE IF NOT EXISTS `goldshopmanagementsystem` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS `goldshopmanagementsystem_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run migrations (45 migrations across 53 InnoDB tables):

```bash
php artisan migrate
```

To verify clean down/up reversibility on a non-production database:

```bash
php artisan migrate:fresh
```

---

## 7. Seeder Commands & Development Accounts

Run the idempotent core & development seeders:

```bash
php artisan db:seed
```

- `RoleAndPermissionSeeder` seeds all 7 canonical roles and all Phase 0–5 permissions (`recovery.execute`, `recovery.reconcile`, `recovery.review-discrepancies`).
  - `owner` receives `recovery.execute`, `recovery.reconcile`, and `recovery.review-discrepancies`.
  - `accountant` receives **`recovery.reconcile` ONLY** (zero execute, restore, or discrepancy-review permissions).
  - `manager`, `cashier`, `workshop_manager`, `warehouse_keeper`, and `super_admin` receive zero tenant recovery permissions (Super Admin manages platform recovery via `/api/v1/admin/*`).
- `DevelopmentShopSeeder` seeds Shop A (branched) and Shop B (branchless) with realistic inventory, treasuries, open business periods, and merchants, while seeding **zero** synthetic `recovery_runs` or `recovery_discrepancies`.

> **Security Warning**: `DevelopmentShopSeeder` is automatically skipped when `APP_ENV=production` and throws a `RuntimeException` if invoked directly in production. Never use development passwords in production.

All seeded local development accounts share local password **`Password123!`**:

### Platform Level
| Role | Email | Scope |
|---|---|---|
| Super Admin | `superadmin@goldshop.local` | Platform-wide (`/api/v1/admin/*` only; blocked from tenant operational endpoints) |

### Shop A — Branched Shop (`SHOP-A`: `BR-01` Downtown, `BR-02` Zamalek)
| Role | Employee Code | Email | Branch Assignment |
|---|---|---|---|
| Owner | `OWN-A01` | `owner.a@goldshop.local` | `all_branches_access = true` |
| Manager | `MGR-A01` | `manager.a@goldshop.local` | `BR-01` (default), `BR-02` |
| Cashier | `CSH-A01` | `cashier.a@goldshop.local` | `BR-01` (default) |
| Accountant | `ACC-A01` | `accountant.a@goldshop.local` | `all_branches_access = true` (`recovery.reconcile` read-only) |
| Workshop Manager | `WKS-A01` | `workshop.a@goldshop.local` | `BR-01` (default) |
| Warehouse Keeper | `WHS-A01` | `warehouse.a@goldshop.local` | `BR-01` (default), `BR-02` |

### Shop B — Branchless Independent Shop (`SHOP-B`: 0 Branches)
| Role | Employee Code | Email | Operating Scope |
|---|---|---|---|
| Owner | `OWN-B01` | `owner.b@goldshop.local` | Shop-level (`branch_id = null`) |
| Cashier | `CSH-B01` | `cashier.b@goldshop.local` | Shop-level (`branch_id = null`) |
| Accountant | `ACC-B01` | `accountant.b@goldshop.local` | Shop-level (`branch_id = null`, `recovery.reconcile` read-only) |

---

## 8. Authentication & Postman Collections

1. Authenticate via `POST /api/auth/login` with `email` and `password`.
2. Pass the returned Sanctum token (`Authorization: Bearer <token>`, `Accept: application/json`) on protected routes.
3. For branched-shop multi-branch employees, pass `X-Branch-Id: <branch_id>` when targeting a specific branch (`403 BRANCH_ACCESS_DENIED` on unauthorized/foreign branches; `422 BRANCH_NOT_SUPPORTED` on branchless shops).

### Importable Postman Collections & Environments (`docs/postman/`)
- **Phase 2 (Sales)**: [GoldShop_Phase2_Sales_API.postman_collection.json](docs/postman/GoldShop_Phase2_Sales_API.postman_collection.json) + [GoldShop_Phase2_Local.postman_environment.json](docs/postman/GoldShop_Phase2_Local.postman_environment.json)
- **Phase 4 (Offline Sync & Receipt Outbox)**: [GoldShop_Phase4_Offline_Sync_API.postman_collection.json](docs/postman/GoldShop_Phase4_Offline_Sync_API.postman_collection.json) + [GoldShop_Phase4_Local.postman_environment.json](docs/postman/GoldShop_Phase4_Local.postman_environment.json)
- **Phase 5 (Disaster Recovery & Reconciliation)**: [GoldShop_Phase5_Disaster_Recovery_API.postman_collection.json](docs/postman/GoldShop_Phase5_Disaster_Recovery_API.postman_collection.json) + [GoldShop_Phase5_Local.postman_environment.json](docs/postman/GoldShop_Phase5_Local.postman_environment.json)

> **Phase 5 Postman Setup**: Import both Phase 5 JSON files, select the Phase 5 Local environment, and fill in the secret `account_password` variable locally before running `01. Authentication`. No passwords, bearer tokens, or production URLs are stored in the repository.

---

## 9. API Endpoint Documentation (OpenAPI 3.0)

Regenerate `storage/api-docs/api-docs.json` and `storage/api-docs/api-docs.yaml` (90 documented paths) and inspect Swagger UI:

```bash
php artisan l5-swagger:generate
php artisan serve
# Visit: http://127.0.0.1:8000/api/documentation
```

### Endpoints Summary
- **Authentication**: `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/auth/me`, `POST /api/auth/forgot-password`, `POST /api/auth/reset-password`
- **Platform Admin — Shops (`/api/v1/admin/shops*`, `platform.admin`)**: `GET|POST /api/v1/admin/shops`, `GET|PATCH /api/v1/admin/shops/{shop}`, `POST /api/v1/admin/shops/{shop}/transfer-ownership`, `POST /api/v1/admin/shops/{shop}/employees`
- **Platform Admin — Disaster Recovery (`/api/v1/admin/*`, `platform.admin`, Phase 5 — `DR-Q2`)**:
  - `GET /api/v1/admin/recovery/durable-store/verify` (SQLite WAL `PRAGMA integrity_check` + row SHA-256/HMAC audit)
  - `GET|POST /api/v1/admin/shops/{shop}/recovery/backups` (list & create non-locking consistent snapshots)
  - `GET|POST /api/v1/admin/shops/{shop}/recovery/runs` (list & execute cross-source recovery)
  - `GET /api/v1/admin/shops/{shop}/recovery/runs/{recoveryRun}` (inspect checkpoints, steps & discrepancies)
  - `POST /api/v1/admin/shops/{shop}/recovery/runs/{recoveryRun}/resume` (resume failed/interrupted/expired-lease run)
  - `POST /api/v1/admin/shops/{shop}/recovery/reconcile` (3-way reconciliation report)
  - `GET /api/v1/admin/shops/{shop}/recovery/discrepancies`, `GET /api/v1/admin/shops/{shop}/recovery/discrepancies/{recoveryDiscrepancy}`
  - **Destructive restore is intentionally NOT exposed on HTTP** (`ShopRestoreService` is CLI/service-only in production).
- **Tenant — Shop, Branches, Users & Audit Logs (`/api/v1/shops/*`)**: current shop, branches CRUD, users CRUD/branch/role assignment, audit logs.
- **Tenant — Inventory Lifecycle (`/api/v1/inventory/*`, Phase 1)**: items, movements, reconciliation, scrap lots, workshop orders/receipts/wastage approval, branch transfers/accept/cancel, consignments.
- **Tenant — Sales & Treasury (`/api/v1/sales*`, `/api/v1/treasuries*`, Phase 2 + `DR-Q4`)**: `GET /api/v1/sales` (supports tenant-scoped `?operation_number=`), `POST /api/v1/sales` (optional `operation_number`, defaults to `invoice_number`, `UNIQUE(shop_id, operation_number)`), `GET /api/v1/sales/{invoice}`, `GET /api/v1/treasuries`, `GET /api/v1/treasuries/movements`.
- **Tenant — Merchant Ledger & Business Periods (`/api/v1/merchants*`, `/api/v1/purchases*`, `/api/v1/settlements*`, `/api/v1/payments*`, `/api/v1/ledger*`, `/api/v1/periods*`, Phase 3)**: merchants & derived statements, purchases/settlements/payments & dedicated reversals, dual-unit journals, period open/close/statement.
- **Tenant — Offline Sync & Receipt Outbox (`/api/v1/sync/*`, `/api/v1/receipts/*`, Phase 4)**: POS devices CRUD/revoke/activate, single & batch sequenced offline sync ingestion, separate `resolve-period` & `resolve-treasury` endpoints, receipt delivery monitoring & manual retry.
- **Tenant — Disaster Recovery (`/api/v1/recovery/*`, `tenant.context`, Phase 5 — `DR-Q2`, `DR-Q5`)**:
  - `GET /api/v1/recovery/runs`, `GET /api/v1/recovery/runs/{recoveryRun}` (Owner & Accountant)
  - `POST /api/v1/recovery/runs`, `POST /api/v1/recovery/runs/{recoveryRun}/resume` (Owner with `recovery.execute` + shop-wide access; `403` for Accountant/Cashier/Manager/Super Admin)
  - `POST /api/v1/recovery/reconcile` (Owner & Accountant with `recovery.reconcile`; branch-filtered for branch-restricted viewers)
  - `GET /api/v1/recovery/discrepancies`, `GET /api/v1/recovery/discrepancies/{recoveryDiscrepancy}` (Owner & Accountant, branch-scoped)
  - `POST /api/v1/recovery/discrepancies/{recoveryDiscrepancy}/review` (Owner with `recovery.review-discrepancies` + branch scope; transitions `manual_review_required -> reviewed_acknowledged -> resolved` with mandatory `reason`, optional `notes`, immutable review & audit history, and **zero** financial/inventory writes)

---

## 10. Phase 4 Background Workers

```bash
# Drain queued/retryable offline POS sync operations sequentially per device
php artisan sync:work --once --max-jobs=100

# Deliver transactional receipt outbox jobs idempotently outside DB transactions
php artisan receipts:work --once --max-jobs=50
```

---

## 11. Phase 5 Disaster Recovery Operational Runbook (Ticket 05)

### 11.1 SQLite WAL Durable Operation Store Setup (`DR-Q1`)

Committed approved cashier sales (online & offline-synced, shop-owned & consigned) and daily period closings are appended strictly inside Laravel `DB::afterCommit()` hooks to an append-only SQLite WAL database managed by `SqliteDurableOperationStore`:

- Connection pragmas enforced on every open: `PRAGMA journal_mode = WAL;`, `PRAGMA synchronous = FULL;`, `PRAGMA busy_timeout = 5000;`, `PRAGMA foreign_keys = ON;`.
- Every write runs inside an explicit `BEGIN IMMEDIATE` transaction and records a canonical `checksum_sha256` (plus `hmac_sha256` whenever `RECOVERY_DURABLE_HMAC_KEY` is configured).
- Durable capture is **always enabled** outside the `testing` environment (`DurableOperationRecorder::isCaptureEnabled()`).

#### Mandatory Production Storage & Failure-Domain Requirement (`DR-Q1`)

> **Physical Failure-Domain Warning**: In production, `RECOVERY_DURABLE_SQLITE_PATH` and `RECOVERY_BACKUPS_PATH` **MUST** be mounted on independent block storage volumes / devices separated from the primary MySQL/MariaDB data volume, and both SQLite store backups and tenant snapshots must be replicated off-host. **Sharing one physical disk (as in local single-machine development/testing) protects ONLY against logical database loss, accidental tenant deletion, partial table corruption, or point-in-time DB rollbacks — it does NOT protect against physical disk or host failure.**

### 11.2 Backup & Durable Store Maintenance CLI Procedures

All backup and verification commands accept either a numeric shop ID or shop code (`--shop=SHOP-A` or `--shop=1`):

```bash
# 1. Capture a non-locking consistent snapshot backup of Shop A ONLY (zero locks on Shop B)
php artisan recovery:backup --shop=SHOP-A --snapshot=snap_shop_a_pre_sales

# 2. Verify SQLite WAL durable store health (PRAGMA integrity_check + SHA-256/HMAC on every row)
php artisan recovery:durable-store-verify
php artisan recovery:durable-store-verify --shop=SHOP-A

# 3. Create an independent online backup of the SQLite WAL durable store (VACUUM INTO + SHA-256 manifest)
php artisan recovery:durable-store-backup --backup-id=durable_daily_20261208
```

### 11.3 Destructive Selective Tenant Restore CLI Procedure (`DR-Q2`)

`ShopRestoreService` is strictly **CLI/service-only in production** (never exposed over HTTP). It restores **strictly one shop** (`shop_id = target`) in topological FK order across all 34 tenant tables while keeping `FOREIGN_KEY_CHECKS = 1` and using PK-targeted chunked deletes (`DELETE WHERE id IN (...)`) so InnoDB never places secondary-index supremum gap locks blocking concurrent Shop B transactions.

```bash
# Non-production / staging drill:
php artisan recovery:restore \
  --shop=SHOP-A \
  --snapshot=snap_shop_a_pre_sales \
  --confirm-shop-code=SHOP-A \
  --restore-key=drill_restore_001

# Production emergency execution requires BOTH env RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=true
# AND explicit --allow-production-restore + exact --confirm-shop-code match:
RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=true php artisan recovery:restore \
  --shop=SHOP-A \
  --snapshot=snap_shop_a_pre_sales \
  --confirm-shop-code=SHOP-A \
  --restore-key=prod_incident_001 \
  --allow-production-restore
```

### 11.4 Cross-Source Recovery Execution, Resume & 3-Way Reconciliation CLI Procedures

```bash
# 1. Execute checkpointed cross-source recovery for Shop A (exits 0 only on status=completed & verdict=matched)
php artisan recovery:run --shop=SHOP-A --snapshot=snap_shop_a_pre_sales --run-key=rec_incident_001

# 2. Resume an interrupted, failed, or expired-lease recovery run from its last committed checkpoint
php artisan recovery:run --resume=42

# 3. Run 3-way cross-source reconciliation (human-readable diff report or full structured JSON)
php artisan recovery:reconcile --shop=SHOP-A
php artisan recovery:reconcile --shop=SHOP-A --run=42 --json
```

### 11.5 Failure Scenarios & Operational Recovery Guidance

| Scenario | System Behavior | Operator Procedure |
|---|---|---|
| **Mid-run crash or process kill (`F1`)** | Every replayed operation commits atomically with its `recovery_run_steps` checkpoint. Uncommitted work rolls back cleanly; active lease expires after `RECOVERY_LEASE_SECONDS`. | Run `php artisan recovery:run --resume=<run_id>` (or `POST /api/v1/recovery/runs/{id}/resume`). Completed steps skip cleanly with zero duplicates. |
| **Sale #1 lost receipt ACK vs Sale #2 queued (`F2`)** | `ReceiptReconciliationService` queries External Receipt Service outside DB transactions first, reconciles Sale #1 to `delivered` without resending (`received_count = 1`), then delivers Sale #2 once (`received_count = 1`). | Inspect `recovery:reconcile --shop=SHOP-A --json` to confirm `external_receipts_reconciled: true`. |
| **Missing durable cashier log + orphaned external receipt (`F3`, `RECOVERY-003`)** | System **never fabricates** invoices, journals, treasury movements, or inventory changes. Replays only verified durable operations, holds mismatched daily closing open, and flags `orphaned_external_receipt` (`missing`) & `closing_statement_mismatch` (`conflicting`) as `manual_review_required`. | Shop Owner investigates offline, then records auditable review transitions (`reviewed_acknowledged -> resolved`) via `POST /api/v1/recovery/discrepancies/{id}/review` with mandatory `reason` and `notes`. |
| **External receipt service outage (`5xx` / timeout, `F6`)** | `HttpExternalReceiptClient` fails closed; recovery terminates with `status = failed`, `verdict = unverifiable`, discrepancy `external_receipt_service_unverifiable` — **never** marked `completed` or `matched`. | Restore external receipt service connectivity, then execute `recovery:run --resume=<run_id>`. |
| **SQLite WAL durable store missing or corrupted (`F7`, `DR-Q1`)** | Missing file or `PRAGMA integrity_check !== 'ok'` fails closed immediately (`DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED`, `verdict = unverifiable`). Single tampered row fails checksum and is skipped (`durable_log_checksum_invalid`). | Restore SQLite file from its verified independent backup (`recovery:durable-store-backup`), verify via `recovery:durable-store-verify`, then resume recovery. |
| **Occupied original primary key during replay (`F8`, `DR-Q3`)** | Replay **never overwrites** an existing row occupying an original `invoices.id` or `journal_entries.id`. Allocates a fresh PK, records `old_id -> new_id` in `recovery_runs.checkpoint_json.id_map`, remaps all dependent FKs/polymorphic/idempotency/outbox pointers, and proves holistic semantic parity + `daily_closings.integrity_verified === true`. | Inspect `checkpoint.id_map` and `summary.semantic_checks` on the completed run. |
| **Concurrent recovery trigger (`CONC-REC-02`)** | `UNIQUE(shop_id, active_slot)` serializes concurrent triggers for the same shop: 1 runs, the 2nd receives `409 RECOVERY_ALREADY_IN_PROGRESS`. Shop B continues selling uninterrupted. | Monitor the active run (`GET /api/v1/recovery/runs/{id}`) instead of launching parallel runs. |

### 11.6 Non-XA Crash Window & RPO Limitations (Honest Operational Disclosure)

Because primary InnoDB (MySQL/MariaDB) and the separate SQLite WAL durable store do **not** share an XA two-phase commit coordinator, a hard process crash or SQLite I/O fault occurring strictly **after** InnoDB `COMMIT` and **before** the `DB::afterCommit()` SQLite write finishes creates a narrow non-XA crash window where a sale or closing is committed in MySQL without a durable log row:

- **When primary MySQL is still healthy**: `DurableOperationRecorder::backfillMissingForShop($shopId)` idempotently backfills any committed invoices or daily closings missing from SQLite, and `CrossSourceReconciler` surfaces any unbackfilled DB invoice as `missing_durable_operation_log` (`category = missing`).
- **When primary MySQL is lost inside that crash window before backfill runs**:
  - If the external receipt service received the sale's receipt, recovery flags `orphaned_external_receipt` (`MANUAL_REVIEW_REQUIRED`) with zero synthetic fabrication.
  - If neither SQLite nor the external receipt service captured the operation before primary DB loss, that single in-flight transaction is outside the recoverable RPO boundary without primary binlog/PITR recovery.
- **Production RPO recommendation**: Pair Phase 5 application-level cross-source recovery with standard infrastructure-level MySQL binary-log (PITR) archival and scheduled `recovery:durable-store-backup` snapshots replicated off-host.

---

## 12. Architecture Documentation

- [System Overview & Dependency Map](docs/architecture/system-overview.md)
- [Database Design & Multi-Tenant Integrity](docs/architecture/database-design.md)
- [Entity Relationship Diagrams (ERD)](docs/architecture/erd.md)
- [Architectural Decisions (ADR-001 through ADR-013)](docs/architecture/architectural-decisions.md)
- [Requirements Traceability Matrix](docs/business-requirements/traceability-matrix.md)
- [Phase 5 Disaster Recovery Implementation Plan (v2)](docs/architecture/phase-5-disaster-recovery-plan.md)

---

## 13. Testing & Concurrency Verification

`phpunit.xml` runs directly against real MySQL/MariaDB InnoDB (`goldshopmanagementsystem_test`) and never touches the development database `goldshopmanagementsystem`.

```bash
# Run full Phase 0–5 automated suite (sequentially against goldshopmanagementsystem_test)
php artisan test

# Run all multi-process InnoDB concurrency suites (Phases 0–5)
php artisan test --filter=Concurrency

# Run Phase 5 Disaster Recovery tests only
php artisan test tests/Unit/Recovery tests/Feature/Recovery tests/Feature/Concurrency/DisasterRecoveryConcurrencyTest.php

# Verify Laravel Pint formatting
php vendor/bin/pint --test
```

Multi-process InnoDB concurrency workers (`tests/Support/concurrent_*_worker.php`) spawn independent OS PHP child processes with distinct PIDs and independent DB connections coordinated via file barriers—including `DisasterRecoveryConcurrencyTest` (`CONC-REC-01a/b`, `CONC-REC-02`, and `DR-Q4` same-shop/cross-shop `operation_number` races). See [docs/testing/testing-strategy.md](docs/testing/testing-strategy.md) and [docs/testing/concurrency-testing.md](docs/testing/concurrency-testing.md).

---

## 14. Queue & Redis Configuration

Local development defaults to `QUEUE_CONNECTION=database` (`jobs`, `job_batches`, `failed_jobs`). For staging/production:

```dotenv
QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

```bash
php artisan queue:work --tries=3
```

---

## 15. Current Implementation Status

- **Phase 0 (Core Foundation)**: Implemented, hardened & verified (`35` tests).
- **Phase 1 (Ticket 04 — Inventory Lifecycle)**: Implemented, audited & accepted with conditions.
- **Phase 2 (Ticket 01 — Sales & Idempotency)**: Implemented, audited & handed over.
- **Phase 3 (Ticket 02 — Merchant Ledger & Daily Closing)**: Implemented, audited & accepted.
- **Phase 4 (Ticket 03 — Offline Sync & Transactional Receipt Outbox)**: Implemented, remediated & **Approved with Conditions** ([PHASE_4_SECOND_INDEPENDENT_ACCEPTANCE_AUDIT.md](docs/audits/PHASE_4_SECOND_INDEPENDENT_ACCEPTANCE_AUDIT.md)).
- **Phase 5 (Ticket 05 — Disaster Recovery & Cross-Source Reconciliation)**: Steps 1–4 implemented and locally verified against `10.4.27-MariaDB` InnoDB (`187` total tests across Phases 0–5) — **awaiting final Step 4 review and independent acceptance audit**.

---

## 16. Known Limitations & Pre-Production Deployment Prerequisites

1. **MySQL `8.0+` Runtime Verification (Mandatory External Prerequisite)**: All local verification ran on `10.4.27-MariaDB` InnoDB. Although all migrations, generated columns, and locking statements avoid engine-specific syntax (zero `SKIP LOCKED`), full test execution on an actual **MySQL `8.0+`** server is mandatory before production deployment.
2. **Live Staging External Receipt Provider Verification (Mandatory External Prerequisite)**: Local E2E tests ran against `FakeExternalReceiptClient` (isolated SQLite WAL) and unit-tested `HttpExternalReceiptClient` fail-closed error handling. Production/staging deployments must configure `RECEIPT_DRIVER=http` with a verified `RECEIPT_HTTP_BASE_URL` and validate live lookup, list, idempotent delivery, and outage handling against the staging provider.
3. **Independent Storage Volumes & Off-Host Replication**: `RECOVERY_DURABLE_SQLITE_PATH`, `RECOVERY_BACKUPS_PATH`, and the primary MySQL volume must reside on separate physical failure domains in production.
4. **Tracked Out-of-Scope Carry-Forward Notes (`DR-Q7`)**: Phase 4 minor audit notes `NEW-P4-01` and `NEW-P4-02` remain explicitly outside Phase 5 scope; installment collection remains out of scope (`DR-Q6`); OTP concrete SMS/email delivery remains an extension point (`OtpChannelContract`).
#   G o l d - S h o p - M a n a g e m e n t  
 