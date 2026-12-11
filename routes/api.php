<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BottleLedgerController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CompanySettingController;
use App\Http\Controllers\Api\CompanyUserController;
use App\Http\Controllers\Api\DailyCollectionController;
use App\Http\Controllers\Api\DamagedProductController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DealerController;
use App\Http\Controllers\Api\DealerLedgerReportController;
use App\Http\Controllers\Api\DealerPriceController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\SuperAdminController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\TaxRateController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Middleware\SuperAdminMiddleware;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - DockRent Unified Operations Cloud | Dharvicloud
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ==========================================
    // Super Admin Routes (AQUA_USER Main Admin)
    // ==========================================
    Route::prefix('super-admin')->group(function () {
        Route::post('/login', [SuperAdminController::class, 'login'])->middleware('throttle:120,1');
        Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:60,1');
        Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:60,1');

        Route::middleware(['auth:sanctum', SuperAdminMiddleware::class])->group(function () {
            Route::get('/dashboard', [SuperAdminController::class, 'dashboard']);

            // Super Admin Profile
            Route::get('/profile', [ProfileController::class, 'show']);
            Route::put('/profile', [ProfileController::class, 'update']);
            Route::post('/change-password', [ProfileController::class, 'changePassword']);
            Route::post('/profile/change-password', [ProfileController::class, 'changePassword']);
            Route::post('/profile/image', [ProfileController::class, 'uploadImage']);
            Route::delete('/profile/image', [ProfileController::class, 'deleteImage']);

            // Companies CRUD
            Route::get('/companies', [SuperAdminController::class, 'companiesIndex']);
            Route::post('/companies', [SuperAdminController::class, 'companiesStore']);
            Route::get('/companies/{id}', [SuperAdminController::class, 'companiesShow']);
            Route::put('/companies/{id}', [SuperAdminController::class, 'companiesUpdate']);
            Route::patch('/companies/{id}/toggle-status', [SuperAdminController::class, 'companiesToggleStatus']);
            Route::delete('/companies/{id}', [SuperAdminController::class, 'companiesDestroy']);

            // Company Users Management (Plan Limit Enforced)
            Route::get('/companies/{id}/users', [SuperAdminController::class, 'companyUsersIndex']);
            Route::post('/companies/{id}/users', [SuperAdminController::class, 'companyUsersStore']);
            Route::put('/companies/{id}/users/{userId}', [SuperAdminController::class, 'companyUsersUpdate']);
            Route::patch('/companies/{id}/users/{userId}/toggle-status', [SuperAdminController::class, 'companyUsersToggleStatus']);
            Route::delete('/companies/{id}/users/{userId}', [SuperAdminController::class, 'companyUsersDestroy']);

            // Plans CRUD
            Route::get('/plans', [SuperAdminController::class, 'plansIndex']);
            Route::post('/plans', [SuperAdminController::class, 'plansStore']);
            Route::put('/plans/{id}', [SuperAdminController::class, 'plansUpdate']);
            Route::patch('/plans/{id}/toggle-status', [SuperAdminController::class, 'plansToggleStatus']);
            Route::delete('/plans/{id}', [SuperAdminController::class, 'plansDestroy']);
        });
    });

    // ==========================================
    // Public Authentication & Assets
    // ==========================================
    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:120,1')->name('login');
        Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:60,1');
        Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:60,1');
    });

    // Profile Management (Authenticated User - aqua_user & tenant users)
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile', [ProfileController::class, 'update']);
        Route::post('/profile/change-password', [ProfileController::class, 'changePassword']);
        Route::post('/profile/image', [ProfileController::class, 'uploadImage']);
        Route::delete('/profile/image', [ProfileController::class, 'deleteImage']);
    });

    // Public Company Logo Endpoints (CORS-enabled for Web Image rendering)
    Route::get('/public/company-logo/{companyId}', [CompanySettingController::class, 'streamPublicLogo']);
    Route::get('/public/logo-file/{filename}', [CompanySettingController::class, 'streamLogoFile']);
    Route::get('/public/invoices/{id}/html', [InvoiceController::class, 'showHtml'])
        ->middleware('signed');
    Route::get('/public/invoices/{id}/pdf', [InvoiceController::class, 'downloadPdf'])
        ->middleware('signed');

    // Signed Invoice View / Download / A4 Print URLs (HMAC-signed + expiring)
    Route::get('/invoices/signed/{id}/view', [InvoiceController::class, 'showHtml'])
        ->name('invoices.signed.view')
        ->middleware('signed');
    Route::get('/invoices/signed/{id}/download', [InvoiceController::class, 'downloadPdf'])
        ->name('invoices.signed.download')
        ->middleware('signed');
    Route::get('/invoices/signed/{id}/print', [InvoiceController::class, 'showHtml'])
        ->name('invoices.signed.print')
        ->middleware('signed');
    Route::get('/invoices/signed-bulk/download', [InvoiceController::class, 'downloadBulkPdf'])
        ->name('invoices.signed.bulk-download')
        ->middleware('signed');
    Route::get('/invoices/signed-bulk/print', [InvoiceController::class, 'showBulkHtml'])
        ->name('invoices.signed.bulk-print')
        ->middleware('signed');

    // Signed HTML print routes for Public Sales statements (HMAC-signed + expiring)
    Route::get('/public-sales/parties/{partyId}/statement/html', [\App\Http\Controllers\Api\PublicSalesController::class, 'showMonthlyStatementHtml'])
        ->name('public-sales.statement.html')
        ->middleware('signed');
    Route::get('/public-sales/parties/{partyId}/daily-statement/html', [\App\Http\Controllers\Api\PublicSalesController::class, 'showDailyStatementHtml'])
        ->name('public-sales.daily-statement.html')
        ->middleware('signed');

    Route::get('/ping', function () {
        return response()->json([
            'status' => 'success',
            'message' => 'DockRent API is operational.',
            'timestamp' => now()->toIso8601String(),
        ]);
    });



    // ==========================================
    // Authenticated Tenant Business Routes
    // ==========================================
    Route::middleware(['auth:sanctum', \App\Http\Middleware\EnsureCompanyPlanActiveMiddleware::class])->group(function () {
        Route::prefix('auth')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::post('/change-password', [AuthController::class, 'updatePassword']);
        });

        // Company Staff User Management Module (Requirement 4)
        Route::prefix('company')->group(function () {
            Route::get('/users', [CompanyUserController::class, 'index']);
            Route::post('/users', [CompanyUserController::class, 'store']);
            Route::get('/users/{id}', [CompanyUserController::class, 'show']);
            Route::put('/users/{id}', [CompanyUserController::class, 'update']);
            Route::patch('/users/{id}/toggle-status', [CompanyUserController::class, 'toggleStatus']);
            Route::delete('/users/{id}', [CompanyUserController::class, 'destroy']);
        });

        // Dashboard Module
        Route::prefix('dashboard')->group(function () {
            Route::get('/summary', [DashboardController::class, 'summary']);
            Route::get('/charts', [DashboardController::class, 'charts']);
        });

        // Company Settings & Tax Management Module
        Route::get('company-settings', [CompanySettingController::class, 'show']);
        Route::put('company-settings', [CompanySettingController::class, 'update']);
        Route::post('company-settings/logo', [CompanySettingController::class, 'uploadLogo']);
        Route::delete('company-settings/logo', [CompanySettingController::class, 'deleteLogo']);
        Route::get('company-settings/logo-stream', [CompanySettingController::class, 'streamLogo']);

        Route::patch('tax-rates/{id}/toggle-status', [TaxRateController::class, 'toggleStatus']);
        Route::apiResource('tax-rates', TaxRateController::class);

        // Billing & Invoices
        Route::prefix('invoices')->group(function () {
            Route::get('/next-number', [InvoiceController::class, 'nextNumber']);
            Route::post('/validate-number', [InvoiceController::class, 'validateNumber']);
            Route::post('/bulk-delete', [InvoiceController::class, 'bulkDelete']);
            Route::post('/bulk-download', [InvoiceController::class, 'bulkDownload']);
            Route::post('/bulk-print', [InvoiceController::class, 'bulkPrint']);
            Route::patch('/{id}/number', [InvoiceController::class, 'updateNumber']);
            Route::post('/{id}/finalize', [InvoiceController::class, 'finalize']);
            Route::post('/{id}/cancel', [InvoiceController::class, 'cancel']);
            Route::post('/{id}/credit-note', [InvoiceController::class, 'creditNote']);
            Route::post('/{id}/payments', [InvoiceController::class, 'recordPayment']);
            Route::get('/{id}/urls', [InvoiceController::class, 'urls']);
            Route::get('/{id}/pdf', [InvoiceController::class, 'downloadPdf']);
            Route::get('/{id}/download', [InvoiceController::class, 'requestDownloadUrl']);
            Route::get('/{id}/print', [InvoiceController::class, 'printPdf']);
            Route::get('/{id}/html', [InvoiceController::class, 'showHtml']);
            Route::get('/{id}/view', [InvoiceController::class, 'showHtml']);
        });
        Route::apiResource('invoices', InvoiceController::class);

        // Purchase & Inventory Management Module
        Route::apiResource('suppliers', SupplierController::class);
        Route::post('purchases/{id}/reverse', [PurchaseController::class, 'reverse']);
        Route::apiResource('purchases', PurchaseController::class);

        Route::prefix('inventory')->group(function () {
            Route::get('/summary', [InventoryController::class, 'summary']);
            Route::get('/movements', [InventoryController::class, 'movements']);
            Route::get('/adjustments', [InventoryController::class, 'adjustmentsIndex']);
            Route::post('/adjustments', [InventoryController::class, 'adjustmentsStore']);
        });

        // Damaged Products Module
        Route::prefix('damaged-products')->group(function () {
            Route::get('/next-damage-no', [DamagedProductController::class, 'nextDamageNo']);
            Route::get('/summary', [DamagedProductController::class, 'summary']);
            Route::get('/export-pdf', [DamagedProductController::class, 'exportPdf']);
        });
        Route::apiResource('damaged-products', DamagedProductController::class);

        // Product Master Module
        Route::apiResource('categories', CategoryController::class);
        Route::apiResource('units', UnitController::class);
        Route::patch('products/{id}/toggle-status', [ProductController::class, 'toggleStatus']);
        Route::apiResource('products', ProductController::class);

        // Dealer Module & Dealer-Specific Pricing
        Route::patch('dealers/{id}/toggle-status', [DealerController::class, 'toggleStatus']);
        Route::get('dealers/{id}/ledger', [DealerController::class, 'ledger']);
        Route::get('dealers/{id}/statement', [DealerController::class, 'statement']);
        Route::get('dealers/{id}/statement/pdf', [DealerController::class, 'statementPdf']);
        Route::get('dealers/{id}/prices', [DealerPriceController::class, 'index']);
        Route::post('dealers/{id}/prices', [DealerPriceController::class, 'store']);
        Route::delete('dealers/{id}/prices/{priceId}', [DealerPriceController::class, 'destroy']);
        Route::get('dealers/{id}/prices/resolve', [DealerPriceController::class, 'resolvePrice']);
        Route::apiResource('dealers', DealerController::class);

        // Client Companies Onboarding & Management Module
        Route::apiResource('companies', CompanyController::class)->only(['index', 'store', 'show', 'update']);

        // Daily Collection & Supply Module
        Route::prefix('collections')->group(function () {
            Route::get('/daily-summary', [DailyCollectionController::class, 'summary']);
            Route::get('/dealers', [DailyCollectionController::class, 'dealers']);
        });

        Route::prefix('supplies')->group(function () {
            Route::get('/', [DailyCollectionController::class, 'suppliesIndex']);
            Route::post('/', [DailyCollectionController::class, 'suppliesStore']);
            Route::get('/{id}', [DailyCollectionController::class, 'suppliesShow']);
            Route::put('/{id}', [DailyCollectionController::class, 'suppliesUpdate']);
            Route::delete('/{id}', [DailyCollectionController::class, 'suppliesDestroy']);
        });

        Route::prefix('payments')->group(function () {
            Route::get('/', [DailyCollectionController::class, 'paymentsIndex']);
            Route::post('/', [DailyCollectionController::class, 'paymentsStore']);
            Route::post('/{id}/confirm-extra-adjustment', [DailyCollectionController::class, 'confirmExtraAdjustment']);
            Route::get('/{id}', [DailyCollectionController::class, 'paymentsShow']);
            Route::put('/{id}', [DailyCollectionController::class, 'paymentsUpdate']);
            Route::delete('/{id}', [DailyCollectionController::class, 'paymentsDestroy']);
        });

        // Reports: Monthly Dealer Ledger Module
        Route::prefix('reports/dealer-ledger')->group(function () {
            Route::get('/', [DealerLedgerReportController::class, 'index']);
            Route::get('/cell-transactions', [DealerLedgerReportController::class, 'cellTransactions']);
            Route::get('/others', [DealerLedgerReportController::class, 'getOthers']);
            Route::post('/others', [DealerLedgerReportController::class, 'storeOthers']);
            Route::put('/others/{id}', [DealerLedgerReportController::class, 'updateOthers']);
            Route::delete('/others/{id}', [DealerLedgerReportController::class, 'destroyOthers']);
            Route::get('/export-pdf', [DealerLedgerReportController::class, 'exportPdf']);
            Route::get('/export-excel', [DealerLedgerReportController::class, 'exportExcel']);
            Route::get('/export-csv', [DealerLedgerReportController::class, 'exportCsv']);
        });

        // Reports: Bottle Ledger Module (Monthly Bottle Purchase & Stock Register)
        Route::prefix('bottle-ledger')->group(function () {
            Route::get('/', [BottleLedgerController::class, 'index']);
            Route::get('/drilldown', [BottleLedgerController::class, 'drilldown']);
            Route::get('/pdf', [BottleLedgerController::class, 'exportPdf']);

            // Others Bottle Entry & Others Statement
            Route::get('/products', [BottleLedgerController::class, 'getProducts']);
            Route::get('/others', [BottleLedgerController::class, 'getOthersStatement']);
            Route::get('/others/pdf', [BottleLedgerController::class, 'exportOthersPdf']);
            Route::post('/others', [BottleLedgerController::class, 'storeOtherEntry']);
            Route::get('/others/{id}', [BottleLedgerController::class, 'showOtherEntry'])->where('id', '[0-9]+');
            Route::put('/others/{id}', [BottleLedgerController::class, 'updateOtherEntry'])->where('id', '[0-9]+');
            Route::delete('/others/{id}', [BottleLedgerController::class, 'destroyOtherEntry'])->where('id', '[0-9]+');

            // Delete bottle purchase entry & synchronize Daily Collection / Other Statement
            Route::get('/transaction/{type}/{id}/delete-breakdown', [BottleLedgerController::class, 'deleteBreakdown']);
            Route::delete('/transaction/{type}/{id}', [BottleLedgerController::class, 'destroyTransaction']);
        });

        // Public Sales Module (Direct Parties / Customers)
        Route::prefix('public-sales')->group(function () {
            // Party Management
            Route::get('/parties', [\App\Http\Controllers\Api\PublicSalesController::class, 'partiesIndex']);
            Route::post('/parties', [\App\Http\Controllers\Api\PublicSalesController::class, 'partiesStore']);
            Route::put('/parties/{id}', [\App\Http\Controllers\Api\PublicSalesController::class, 'partiesUpdate']);
            Route::delete('/parties/{id}', [\App\Http\Controllers\Api\PublicSalesController::class, 'partiesDestroy']);

            // Product Catalog Integration (Without for Invoice + Refills)
            Route::get('/products', [\App\Http\Controllers\Api\PublicSalesController::class, 'productsIndex']);

            // Sales Entries CRUD
            Route::get('/', [\App\Http\Controllers\Api\PublicSalesController::class, 'salesIndex']);
            Route::post('/', [\App\Http\Controllers\Api\PublicSalesController::class, 'salesStore']);
            Route::get('/{id}', [\App\Http\Controllers\Api\PublicSalesController::class, 'salesShow'])->where('id', '[0-9]+');
            Route::put('/{id}', [\App\Http\Controllers\Api\PublicSalesController::class, 'salesUpdate'])->where('id', '[0-9]+');
            Route::delete('/{id}', [\App\Http\Controllers\Api\PublicSalesController::class, 'salesDestroy'])->where('id', '[0-9]+');

            // Statements & Details
            Route::get('/parties/{partyId}/statement', [\App\Http\Controllers\Api\PublicSalesController::class, 'monthlyStatement']);
            Route::get('/parties/{partyId}/daily-details', [\App\Http\Controllers\Api\PublicSalesController::class, 'dailyDetails']);
            Route::get('/parties/{partyId}/statement/print-url', [\App\Http\Controllers\Api\PublicSalesController::class, 'monthlyStatementPrintUrl']);
            Route::get('/parties/{partyId}/daily-statement/print-url', [\App\Http\Controllers\Api\PublicSalesController::class, 'dailyStatementPrintUrl']);
            Route::get('/parties/{partyId}/statement/pdf', [\App\Http\Controllers\Api\PublicSalesController::class, 'exportMonthlyStatementPdf']);
            Route::get('/parties/{partyId}/daily-statement/pdf', [\App\Http\Controllers\Api\PublicSalesController::class, 'exportDailyStatementPdf']);
        });

        // Expense Management Module
        Route::prefix('expense-categories')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\ExpenseController::class, 'categoriesIndex']);
            Route::post('/', [\App\Http\Controllers\Api\ExpenseController::class, 'categoriesStore']);
            Route::put('/{id}', [\App\Http\Controllers\Api\ExpenseController::class, 'categoriesUpdate'])->where('id', '[0-9]+');
            Route::delete('/{id}', [\App\Http\Controllers\Api\ExpenseController::class, 'categoriesDestroy'])->where('id', '[0-9]+');
        });

        Route::prefix('expenses')->group(function () {
            Route::get('/summary', [\App\Http\Controllers\Api\ExpenseController::class, 'summary']);
            Route::get('/report', [\App\Http\Controllers\Api\ExpenseController::class, 'report']);
            Route::post('/bulk-delete', [\App\Http\Controllers\Api\ExpenseController::class, 'bulkDestroy']);
            Route::get('/', [\App\Http\Controllers\Api\ExpenseController::class, 'index']);
            Route::post('/', [\App\Http\Controllers\Api\ExpenseController::class, 'store']);
            Route::get('/{id}', [\App\Http\Controllers\Api\ExpenseController::class, 'show'])->where('id', '[0-9]+');
            Route::put('/{id}', [\App\Http\Controllers\Api\ExpenseController::class, 'update'])->where('id', '[0-9]+');
            Route::post('/{id}', [\App\Http\Controllers\Api\ExpenseController::class, 'update'])->where('id', '[0-9]+');
            Route::delete('/{id}', [\App\Http\Controllers\Api\ExpenseController::class, 'destroy'])->where('id', '[0-9]+');
            Route::get('/{id}/attachment', [\App\Http\Controllers\Api\ExpenseController::class, 'downloadAttachment'])->where('id', '[0-9]+');
        });
        // use Illuminate\Support\Facades\Route;

Route::get('/backup-check', function () {
    $output = [];
    $exitCode = 0;

    exec('command -v mysqldump 2>/dev/null', $output, $exitCode);

    return response()->json([
        'php_version' => PHP_VERSION,
        'pdo_mysql' => extension_loaded('pdo_mysql'),
        'mysqldump_available' => $exitCode === 0,
        'mysqldump_path' => $output[0] ?? null,
        'database_connection' => true,
    ]);
});
    });
});

// Root fallback for /api/profile (without v1 prefix)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
});
