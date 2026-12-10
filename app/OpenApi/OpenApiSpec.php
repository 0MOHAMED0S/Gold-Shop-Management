<?php

namespace App\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'Gold Shop Management System API',
    description: 'Gold Shop Management System Backend APIs: Phase 0 Core Foundation (Auth, Multi-Tenant Shop/Branch, RBAC, Operating Context, Audit Logging), Phase 1 Inventory Lifecycle (Scrap, Workshop, Wastage Approval, Transfers, Consignment, Reconciliation), Phase 2 Sales & Idempotency (Atomic Multi-Item Sales, Canonical Idempotency, Minimal Location Treasuries), Phase 3 Merchant Ledger & Daily Closing (Dual-Unit Integer Double-Entry Ledger, HALF_UP Gold-to-Money Settlements, Linked Payments, Reversal Guards, Consignment Sale Payables, and Immutable Business Period Closing), Phase 4 Offline POS Gold Sales Synchronization & Transactional Receipt Outbox, and Phase 5 Disaster Recovery & Cross-Source Reconciliation.'
)]
#[OA\Server(
    url: '/api',
    description: 'API Base URL'
)]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum Token',
    description: 'Paste your Sanctum Bearer token here (Authorization: Bearer <token>)'
)]
class OpenApiSpec {}
