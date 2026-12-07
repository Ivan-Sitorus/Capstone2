<?php

declare(strict_types=1);

/**
 * Ratchet baseline for tests/Feature/Architecture/LayerBoundaryTest.php.
 *
 * The architecture guards are exact-count ratchets:
 *
 * - A file/count pair listed here is a known, reviewed exception.
 * - Fixing or moving a violation requires tightening/removing the entry in
 *   the same change; an exact mismatch fails the guard.
 * - A new violation in an unlisted file, or an extra occurrence in a listed
 *   file, fails immediately.
 * - Every entry must carry a stable issue/evidence ID and a reason. Do not add
 *   an entry without an owner-visible issue.
 *
 * Issue ID families used below:
 *
 * - A1-P0-2   A1 audit P0-2 (batch lifecycle writes in Filament closures).
 * - A1-P1-2   A1 audit P1-2 (Actions coupled to HTTP request/response).
 * - A1-P1-5   A1 audit P1-5 (Filament menu table holds business writes).
 * - A1-P1-8   A1 audit P1-8 (services reach into HTTP session/request).
 * - A1-P2-APP A1 audit P2 (app() service locator).
 * - A1-P2-ENV A1 audit P2 (env() reads outside config/).
 * - A3-CALC-01 Receipt projection still calculates money in the controller
 *              (found while writing the A3 guards; plan §9.1 Controller row).
 * - A3-ENV-01  Seeder-only environment overrides documented as intentional.
 *
 * The baseline is empty for rules whose current tree is clean. Keep those
 * arrays present so the rule set is explicit and a removed guard is visible.
 */

return [
    'controllers.no_db_facade' => [],

    'controllers.no_direct_model_writes' => [],

    'controllers.no_business_calculations' => [
        [
            'path' => 'app/Http/Controllers/ReceiptController.php',
            'count' => 2,
            'issue' => 'A3-CALC-01',
            'reason' => 'Receipt payload computes subtotal (unit_price * quantity) and discount (subtotal - total_amount). Move it to a read-only receipt projection/query; plan §9.1 forbids money calculations in controllers.',
        ],
    ],

    'env.outside_config' => [
        [
            'path' => 'app/Console/Commands/ProfileCheck.php',
            'count' => 1,
            'issue' => 'A1-P2-ENV',
            'reason' => 'APP_PROFILE diagnostic read in the profile:check command. Diagnostic command, not request path; documented in A1 architecture audit §5.',
        ],
        [
            'path' => 'app/Http/Middleware/VerifyCronSecret.php',
            'count' => 1,
            'issue' => 'A1-P2-ENV',
            'reason' => 'CRON_SECRET is read at request time on purpose so config:cache cannot bake a secret into the repository. Documented in A1 architecture audit §5; candidate for a sealed config value.',
        ],
        [
            'path' => 'database/seeders/Concerns/ReadsSeederEnvironment.php',
            'count' => 1,
            'issue' => 'A3-ENV-01',
            'reason' => 'Seeder-only helper: process env (phpunit.xml / deployment wrapper) intentionally overrides .env for one seed run.',
        ],
        [
            'path' => 'database/seeders/DemoCafeSeeder.php',
            'count' => 4,
            'issue' => 'A3-ENV-01',
            'reason' => 'SEED_START_DATE, SEED_END_DATE, SEED_ORDERS_PER_DAY, SEED_DISCOUNT_RATE are demo-data knobs, not runtime configuration. CLI seeder only.',
        ],
        [
            'path' => 'routes/api.php',
            'count' => 1,
            'issue' => 'A1-P2-ENV',
            'reason' => 'VERCEL_ENV selects preview vs production cron registration before the container is fully configured. Documented in A1 architecture audit §5.',
        ],
    ],

    'app_locator.controllers_services' => [
        [
            'path' => 'app/Http/Controllers/Auth/FilamentLogoutController.php',
            'count' => 1,
            'issue' => 'A1-P2-APP',
            'reason' => 'app(LogoutResponse::class) resolves a Filament response contract. Constructor injection is blocked by the Filament response binding; remove when Filament exposes an injectable response.',
        ],
        [
            'path' => 'app/Http/Controllers/Customer/CustomerOrderController.php',
            'count' => 1,
            'issue' => 'A1-P1-2',
            'reason' => 'app(PlaceCustomerOrderAction::class) is part of the HTTP-coupled order action hotspot (A1 P1-2). Replace with constructor injection when the action is decoupled.',
        ],
        [
            'path' => 'app/Http/Controllers/Customer/CustomerPaymentController.php',
            'count' => 3,
            'issue' => 'A1-P1-2',
            'reason' => 'app(ChooseCashAction|ChooseQrisAction|UploadQrisProofAction::class) resolves HTTP-coupled actions (A1 P1-2). Replace with constructor injection after the action split.',
        ],
        [
            'path' => 'app/Http/Controllers/ReceiptController.php',
            'count' => 1,
            'issue' => 'A1-P2-APP',
            'reason' => 'app(CafeProfileService::class) service locator. Replace with constructor injection when the receipt projection is extracted.',
        ],
        [
            'path' => 'app/Services/Auth/AuthAuditLogger.php',
            'count' => 1,
            'issue' => 'A1-P1-8',
            'reason' => 'app()->bound("request") probes the container for an HTTP request. Part of the A1 P1-8 HTTP coupling review; replace with an explicit request-context port.',
        ],
    ],

    'http_globals.services_actions' => [
        [
            'path' => 'app/Actions/ChooseCashAction.php',
            'count' => 2,
            'issue' => 'A1-P1-2',
            'reason' => 'Known HTTP adapter action: returns JsonResponse directly. A1 P1-2 hotspot; move HTTP mapping to the controller and return a DTO.',
        ],
        [
            'path' => 'app/Actions/ChooseQrisAction.php',
            'count' => 2,
            'issue' => 'A1-P1-2',
            'reason' => 'Known HTTP adapter action: returns JsonResponse directly. A1 P1-2 hotspot; move HTTP mapping to the controller and return a DTO.',
        ],
        [
            'path' => 'app/Actions/PlaceCustomerOrderAction.php',
            'count' => 1,
            'issue' => 'A1-P1-2',
            'reason' => 'Known HTTP adapter action: builds the post-checkout JsonResponse. A1 P1-2 hotspot; move response shaping to the controller.',
        ],
        [
            'path' => 'app/Actions/UploadQrisProofAction.php',
            'count' => 4,
            'issue' => 'A1-P1-2',
            'reason' => 'Known HTTP adapter action: takes Request and builds JsonResponse. A1 P1-2 hotspot; split upload/validation from HTTP mapping.',
        ],
        [
            'path' => 'app/Services/Auth/AuthAuditLogger.php',
            'count' => 2,
            'issue' => 'A1-P1-8',
            'reason' => 'Two request() probes inside a service for actor/IP resolution. A1 P1-8 says services must not reach into HTTP; use an explicit context port.',
        ],
        [
            'path' => 'app/Services/CashierHistoryService.php',
            'count' => 3,
            'issue' => 'A1-P1-8',
            'reason' => 'session() calls for the cashier terminal identity. A1 P1-8; pass the session id/value from a controller adapter instead.',
        ],
    ],

    'filament.direct_db_or_model_writes' => [
        [
            'path' => 'app/Filament/Resources/MenuResource/Tables/MenuTable.php',
            'count' => 1,
            'issue' => 'A1-P1-5',
            'reason' => '$record->update([status]) in a table action closure. A1 P1-5: menu status toggle still holds a business write; route it through a menu action/service.',
        ],
        [
            'path' => 'app/Filament/Resources/StockResource/Pages/RiwayatBayarBatch.php',
            'count' => 1,
            'issue' => 'A1-P0-2',
            'reason' => 'batchPayments()->create() plus recalculatePaymentStatus() in a Filament page closure. A1 P0-2 / A2b intentionally left RiwayatBayarBatch out of scope; move to BatchLifecycleService::recordSupplierPayment().',
        ],
    ],

    'transactions.http_filament_models' => [],
];
