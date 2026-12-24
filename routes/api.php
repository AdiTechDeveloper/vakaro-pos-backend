<?php

use App\Http\Controllers\AIController;
use App\Http\Controllers\Api\ApprovalOtpController;
use App\Http\Controllers\Api\AiConversationController;
use App\Http\Controllers\Api\AiInsightController;
use App\Http\Controllers\Api\AiReportDownloadController;
use App\Http\Controllers\Api\AiSalesReportDownloadController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardInsightsController;
use App\Http\Controllers\Api\FeatureController;
use App\Http\Controllers\Api\FinancialReportController;
use App\Http\Controllers\Api\GSTOutputReportController;
use App\Http\Controllers\Api\GstRateController;
use App\Http\Controllers\Api\ManagerBranchController;
use App\Http\Controllers\Api\Pharmacy\PrescriptionRegisterController;
use App\Http\Controllers\Api\Pharmacy\StockWriteOffController;
use App\Http\Controllers\Api\PosTerminalController;
use App\Http\Controllers\Api\PriceOverrideController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PurchaseBillController;
use App\Http\Controllers\Api\PurchaseBillImportController;
use App\Http\Controllers\Api\PurchaseLineController;
use App\Http\Controllers\Api\PurchaseReportController;
use App\Http\Controllers\Api\PurchaseReturnController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalesBillController;
use App\Http\Controllers\Api\SalesReportController;
use App\Http\Controllers\Api\SalesReturnController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\StockAlertController;
use App\Http\Controllers\Api\StockExpiryController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\DailyReportController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use Illuminate\Support\Facades\Route;

// register / shift routes (auth + sliding token expiry)
Route::middleware(['auth:sanctum', 'extend.token'])->group(function () {
    Route::get('/staff/register-status', [App\Http\Controllers\Api\StaffController::class, 'getRegisterStatus']);
    Route::get('/staff/shift-summary', [StaffController::class, 'getShiftSummary']);
    Route::post('/staff/close-register', [StaffController::class, 'closeRegister']);
    Route::post('/open-register', [StaffController::class, 'openRegister']);
});

Route::middleware(['auth:sanctum', 'extend.token', 'feature:reports_shift'])->group(function () {
    Route::get('/staff/shift-history', [StaffController::class, 'shiftHistory']);
});

// public route for master recovery
Route::post('/auth/emergency-system-override', [AuthController::class, 'emergencyAdminReset']);

// login route (public - no extend.token here)
Route::post('/login', [AuthController::class, 'login']);

// store registration route (public)
Route::post('/pos-terminals/resolve', [PosTerminalController::class, 'resolve'])
    ->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
});

// stores routes for superadmin users
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'check.superadmin'])->group(function () {
    Route::post('/stores', [StoreController::class, 'store']);
    Route::get('/stores', [StoreController::class, 'index']);
    Route::put('/stores/{id}', [StoreController::class, 'update']);
    Route::post('/stores/{id}', [StoreController::class, 'update']);
    Route::delete('/stores/{id}', [StoreController::class, 'destroy']);
    Route::patch('/stores/{id}/status', [StoreController::class, 'updateStatus']);
    Route::get('/stores/{id}/features', [FeatureController::class, 'getStoreFeatures']);
    Route::put('/stores/{id}/features', [FeatureController::class, 'setStoreFeatures']);
});

// specific store routes for admin users
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token'])->group(function () {
    Route::get('/stores/{id}', [StoreController::class, 'show']);
    Route::put('/stores/{id}', [StoreController::class, 'update']);
});

// branches routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'check.admin', 'feature:branch_management'])->group(function () {
    Route::post('/branches', [BranchController::class, 'store']);
    Route::get('/branches', [BranchController::class, 'index']);
    Route::get('/branches/{id}', [BranchController::class, 'show']);
    Route::put('/branches/{id}', [BranchController::class, 'update']);
    Route::delete('/branches/{id}', [BranchController::class, 'destroy']);
});

// staff routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'check.admin', 'feature:staff_management'])->group(function () {
    Route::post('/staff', [StaffController::class, 'store']);
    // Route::get('/staff', [StaffController::class, 'index']);
    Route::get('/staff/{id}', [StaffController::class, 'show']);
    Route::put('/staff/{id}', [StaffController::class, 'update']);
    Route::delete('/staff/{id}', [StaffController::class, 'destroy']);
    Route::patch('/staff/{id}/toggle-status', [StaffController::class, 'toggleActive']);
});

// --- core / always-allowed (cashier's own register + password change) ---
Route::middleware(['auth:sanctum', 'extend.token'])->group(function () {
    Route::get('/staff/register-status', [StaffController::class, 'getRegisterStatus']);
    Route::post('/staff/open-register', [StaffController::class, 'openRegister']);
    Route::post('/user/change-password', [AuthController::class, 'changePassword']);
});

// staff listing + POS terminal management — back-office only, gated
Route::middleware(['auth:sanctum', 'extend.token', 'feature:staff_management'])->group(function () {
    Route::get('/staff', [StaffController::class, 'index']);
});
Route::middleware(['auth:sanctum', 'extend.token', 'feature:pos_terminals'])->group(function () {
    Route::post('/pos-terminals', [PosTerminalController::class, 'register']);
    Route::get('/pos-terminals', [PosTerminalController::class, 'index']);
    Route::delete('/pos-terminals/{id}', [PosTerminalController::class, 'destroy']);
});

// manager routes — myBranches stays ungated (needed for terminal setup & POS)
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response'])->group(function () {
    Route::get('/manager/branches', [ManagerBranchController::class, 'myBranches']);

    // feature catalog + effective features for the logged-in user — everyone needs this
    Route::get('/features', [FeatureController::class, 'index']);
    Route::get('/my-features', [FeatureController::class, 'myFeatures']);
});

// staff-management-gated manager/admin routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:staff_management'])->group(function () {
    Route::get('/manager/branches/{branchId}/staff', [ManagerBranchController::class, 'branchStaff']);
    Route::get('/manager/staff/{staffId}', [ManagerBranchController::class, 'staffDetail']);
    Route::get('/staff/{userId}/features', [FeatureController::class, 'getManagerFeatures']);
    Route::put('/staff/{userId}/features', [FeatureController::class, 'setManagerFeatures']);
});

// category routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response'])->group(function () {
    Route::get('/categories/parents', [CategoryController::class, 'parentCategories']);
    Route::get('/categories/{id}/subcategories', [CategoryController::class, 'subCategories']);
    Route::get('/categories/tree', [CategoryController::class, 'categoryTree']);

    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{id}', [CategoryController::class, 'show']);
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::put('/categories/{id}', [CategoryController::class, 'update']);
    Route::post('/categories/{id}/image', [CategoryController::class, 'uploadImage']);
    Route::delete('/categories/{id}/image', [CategoryController::class, 'deleteImage']);
    Route::delete('/categories/{id}', [CategoryController::class, 'destroy']);
});

// brand routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response'])->group(function () {
    Route::get('/brands', [BrandController::class, 'index']);
    Route::get('/brands/{id}', [BrandController::class, 'show']);
    Route::post('/brands', [BrandController::class, 'store']);
    Route::put('/brands/{id}', [BrandController::class, 'update']);
    Route::delete('/brands/{id}', [BrandController::class, 'destroy']);
});

// supplier routes
// Daily WhatsApp sales report settings (store admin only)
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'check.admin', 'feature:daily_report'])
    ->prefix('daily-report')
    ->group(function () {
        Route::get('/', [DailyReportController::class, 'show']);
        Route::put('/settings', [DailyReportController::class, 'update']);
        Route::post('/recipients', [DailyReportController::class, 'storeRecipient']);
        Route::put('/recipients/{id}', [DailyReportController::class, 'updateRecipient']);
        Route::delete('/recipients/{id}', [DailyReportController::class, 'destroyRecipient']);
        Route::get('/preview', [DailyReportController::class, 'preview']);
        Route::post('/send-now', [DailyReportController::class, 'sendNow']);
        Route::get('/logs', [DailyReportController::class, 'logs']);
        Route::post('/logs/{id}/retry', [DailyReportController::class, 'retry']);
    });

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:suppliers'])->group(function () {
    Route::get('/suppliers/import-template', [SupplierController::class, 'downloadImportTemplate']);
    Route::post('/suppliers/import', [SupplierController::class, 'importExcel']);
    // NOTE: fixed-path routes must stay ABOVE '/suppliers/{id}', otherwise {id} swallows them.
    Route::get('/suppliers/rate-comparison', [SupplierController::class, 'rateComparison']);
    Route::get('/suppliers/comparison-summary', [SupplierController::class, 'comparisonSummary']);
    Route::get('/suppliers', [SupplierController::class, 'index']);
    Route::get('/suppliers/{id}', [SupplierController::class, 'show']);
    Route::get('/suppliers/{id}/profile', [SupplierController::class, 'profile']);
    Route::get('/suppliers/{id}/purchase-history', [SupplierController::class, 'purchaseHistory']);
    Route::post('/suppliers/{id}/payments', [SupplierController::class, 'pay']);
    Route::post('/suppliers', [SupplierController::class, 'store']);
    Route::put('/suppliers/{id}', [SupplierController::class, 'update']);
    Route::delete('/suppliers/{id}', [SupplierController::class, 'destroy']);
});

// GST Rate routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:gst_rates'])->group(function () {
    Route::get('/gst-rates', [GstRateController::class, 'index']);
    Route::get('/gst-rates/{id}', [GstRateController::class, 'show']);
    Route::post('/gst-rates', [GstRateController::class, 'store']);
    Route::put('/gst-rates/{id}', [GstRateController::class, 'update']);
    Route::delete('/gst-rates/{id}', [GstRateController::class, 'destroy']);
    Route::patch('/gst-rates/{id}/toggle-status', [GstRateController::class, 'toggleActive']);
});

// Product routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:products'])->group(function () {
    Route::post('/products/import', [ProductController::class, 'importExcel']);
    Route::get('/products/import-template', [ProductController::class, 'downloadImportTemplate']);
    Route::get('/products/bulk-details-template', [ProductController::class, 'downloadDetailsTemplate']);
    Route::post('/products/bulk-details', [ProductController::class, 'bulkUpdateDetails']);
    Route::get('/all-products', [ProductController::class, 'getAllProducts']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::post(
        '/products/bulk-images',
        [ProductController::class, 'bulkUploadImages']
    );
    Route::get('/products/{id}', [ProductController::class, 'show']);
    Route::post('/products', [ProductController::class, 'store']);
    Route::put('/products/{id}', [ProductController::class, 'update']);
    Route::post('/products/{id}/image', [ProductController::class, 'uploadImage']);
    Route::delete('/products/{id}/image', [ProductController::class, 'deleteImage']);
    Route::post('/products/{id}/images', [ProductController::class, 'uploadImages']);
    Route::patch('/products/{id}/details', [ProductController::class, 'updateDetails']);
    Route::delete('/products/{id}/images/{imageId}', [ProductController::class, 'deleteImageById']);
    Route::delete('/products/{id}', [ProductController::class, 'destroy']);
    Route::get('/products/{id}/barcode', [ProductController::class, 'barcodeImage']);
    Route::put('/inventory/{inventoryId}/selling-price', [ProductController::class, 'updateSellingPrice']);
    Route::post(
    '/products/match-for-purchase',
    [ProductController::class, 'matchProductsForPurchase']
);
});
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response'])->group(function () {
    Route::post('/approval-otp/resend', [ApprovalOtpController::class, 'resend']);
    Route::get('/approval-otp/admin-phone', [ApprovalOtpController::class, 'adminPhone']);
    Route::post('/approval-otp/admin-phone', [ApprovalOtpController::class, 'setAdminPhone']);
});

// Purchasebill routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:purchase_bills'])->group(function () {
    Route::get('/purchase-bill', [PurchaseBillController::class, 'index']);
    // Excel import: {id} wale route se pehle rehna zaroori hai
    Route::get('/purchase-bill/import-template', [PurchaseBillImportController::class, 'template']);
    Route::post('/purchase-bill/import', [PurchaseBillImportController::class, 'import']);
    Route::get('/purchase-bill/{id}', [PurchaseBillController::class, 'show']);
    Route::post('/purchase-bill', [PurchaseBillController::class, 'store']);
    Route::put('/purchase-bill/{id}', [PurchaseBillController::class, 'update']);
    Route::get('/purchase-line', [PurchaseLineController::class, 'index']);
    Route::delete('purchase-bill/{id}', [PurchaseBillController::class, 'destroy']);
    Route::post('/purchase-bill/scan', [
        AIController::class,
        'scanPurchaseBill',
    ])->middleware('throttle:10,1');
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:reports_suplier'])->group(function () {

    // suplier tracking
    Route::get('/supplier-tracking', [PurchaseBillController::class, 'supplierRanking']);
    Route::get('/supplier-tracking/{supplier}', [PurchaseBillController::class, 'supplierDetail']);
});

// Purchasebill return routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:purchase_returns'])->group(function () {
    Route::get('/purchase-return', [PurchaseReturnController::class, 'index']);
    Route::get('/purchase-return/bill/{id}/lines', [PurchaseReturnController::class, 'returnableLines']);
    Route::get('/purchase-return/{id}', [PurchaseReturnController::class, 'show']);

    // purchase replacement
    Route::post('/purchase-replacement', [PurchaseReturnController::class, 'purchaseReplacement']);
    Route::post('/purchase-return', [PurchaseReturnController::class, 'purchaseReturn']);
});

// Salesbill routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response'])->group(function () {
    Route::get('/sales-bills', [SalesBillController::class, 'index']);
    Route::get('/sales-bill/{id}', [SalesBillController::class, 'show']);
    // Product scan (used by POS)
    Route::post('/sales/scan', [SalesBillController::class, 'scanBarcode']);
    Route::post('/sales-bills', [SalesBillController::class, 'store']);

    // Sales return
    Route::get('/sales-bills/lookup', [SalesReturnController::class, 'lookupBill']);
    Route::get('/sales-return', [SalesReturnController::class, 'index']);
    Route::post('/sales-bill/return', [SalesReturnController::class, 'processReturn']);

    // gst report
    Route::get('/sales-bills/gst-report', [SalesBillController::class, 'gstReport']);
    // Payment method
    Route::post('/sales-bills/pay', [SalesBillController::class, 'pay']);
    Route::post('/sales-bills/collect-payment', [SalesBillController::class, 'collectPayment']);
    Route::get('/customer/due', [SalesBillController::class, 'customerWithDue']);
    Route::get('/customer-due/{customerMobile}', [SalesBillController::class, 'customerDue']);
    Route::post('/sales-bill/print-data', [SalesBillController::class, 'getPrintData']);

    Route::post('/sales-bills/customer-pay-due', [SalesBillController::class, 'customerPayDue']);

    // Advance wallet
    Route::get('/customers', [CustomerController::class, 'index']);
    Route::get('/customer/{id}', [CustomerController::class, 'show']);
    Route::post('/customers/advance', [CustomerController::class, 'addAdvance']);
    Route::get('/customers/wallet-balance/{mobile}', [CustomerController::class, 'walletBalance']);
    Route::get('/customers/{id}/wallet-history', [CustomerController::class, 'walletHistory']);
    Route::put('/customer/{id}', [CustomerController::class, 'update']);
    Route::get('/customers/loyalty-balance/{mobile}', [CustomerController::class, 'loyaltyBalance']);

    // Payment method change
    Route::post('/sales-bills/{id}/change-payment', [SalesBillController::class, 'changePayment']);
});

// Report routes
Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:reports_financial'])->group(function () {
    Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss']);
    Route::get('/reports/financial-report', [FinancialReportController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:reports_sales'])->group(function () {
    Route::get('/reports/top-selling-products', [ReportController::class, 'topSellingProducts']);
    Route::post('/reports/sales-summary', [ReportController::class, 'salesSummary']);
    Route::post('/reports/sales-analytics', [ReportController::class, 'salesAnalytics']);
    Route::get('/reports/sales-report', [SalesReportController::class, 'index']);
    Route::get('/reports/monthly-sales', [SalesReportController::class, 'monthlySales']);
    Route::post('/reports/ai-sales-download', [AiSalesReportDownloadController::class, 'download']);
    Route::post('/reports/ai-report-download', [AiReportDownloadController::class, 'download']);

    // NEW
    Route::get('/dashboard/sales-report', [DashboardInsightsController::class, 'salesReport']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:reports_purchase'])->group(function () {
    Route::post('/reports/purchase', [ReportController::class, 'purchaseSummary']);
    Route::get('/reports/purchase-report', [PurchaseReportController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:price_override'])->group(function () {
    Route::get('price-override-report', [PriceOverrideController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:pharmacy'])->group(function () {
    Route::get('/reports/prescription-register', [PrescriptionRegisterController::class, 'index']);

    Route::get('/prescriptions/suggestions', [PrescriptionRegisterController::class, 'suggestions']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:reports_gst'])->group(function () {
    Route::post('/reports/gst/sales-GST', [GSTOutputReportController::class, 'gstOutputReport']);
    Route::post('/reports/gst/gstr3b-Summary', [GSTOutputReportController::class, 'gstr3bSummary']);
    Route::post('/reports/gst/gstr1-Summary', [GSTOutputReportController::class, 'gstr1Summary']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:stock_alerts'])->group(function () {
    Route::get('/expired-products', [ProductController::class, 'getExpiredStock']);
    Route::get('/reports/expiry-details', [ReportController::class, 'getExpiryReport']);
    Route::get('/stock-expiry-alerts', [StockExpiryController::class, 'stockExpiryAlerts']);
    Route::get('/stock-alerts', [StockAlertController::class, 'index']);

    Route::post('/expired-stock/write-off', [StockWriteOffController::class, 'store']);
    Route::get('/expired-stock/write-offs', [StockWriteOffController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:reports_stock'])->group(function () {
    Route::get('/reports/stock-summary', [ReportController::class, 'stockSummary']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:advance_payments'])->group(function () {
    Route::get('/reports/advance-payments', [CustomerController::class, 'advanceReport']);
});

Route::middleware(['auth:sanctum', 'token.expiry', 'extend.token', 'api.auth.response', 'feature:ai_insights'])->group(function () {
    Route::get('/ai-insights/branches', [AiInsightController::class, 'branches']);
    Route::get('/ai-insights', [AiInsightController::class, 'latest']);
    Route::post('/ai-insights/refresh', [AiInsightController::class, 'refresh']);
});

Route::middleware(['auth:sanctum', 'extend.token'])->group(function () {
    Route::get('/ai/conversations', [
        AiConversationController::class,
        'index',
    ]);

    Route::post('/ai/conversations', [
        AiConversationController::class,
        'store',
    ]);

    Route::get('/ai/conversations/{id}', [
        AiConversationController::class,
        'show',
    ])->whereNumber('id');

    Route::delete('/ai/conversations/{id}', [
        AiConversationController::class,
        'destroy',
    ])->whereNumber('id');
});

// customer portal (public - own OTP flow, no sanctum token)
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('expenses/summary', [ExpenseController::class, 'summary']);
    Route::apiResource('expenses', ExpenseController::class);
    Route::apiResource('expense-categories', ExpenseCategoryController::class)->except(['show']);
});

Route::prefix('customer-portal')->group(function () {
    Route::post('/send-otp', [CustomerPortalController::class, 'sendOtp']);
    Route::post('/verify-otp', [CustomerPortalController::class, 'verifyOtp']);
    Route::get('/dashboard', [CustomerPortalController::class, 'dashboard']);
    Route::post('/switch-store', [CustomerPortalController::class, 'switchStore']);
});

// ai api
Route::middleware(['auth:sanctum'])->group(function () {

    Route::get(
        '/dashboard/insights',
        [DashboardInsightsController::class, 'show']
    );
});

Route::middleware(['auth:sanctum', 'extend.token'])->group(function () {

    Route::post('/ai/chat', [AIController::class, 'chat']);

    Route::get(
        '/dashboard/money-summary',
        [\App\Http\Controllers\Api\DashboardMoneyController::class, 'summary']
    );
});

require __DIR__.'/public_api.php';