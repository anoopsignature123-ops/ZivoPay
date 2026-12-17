<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DepositAdminController;
use App\Http\Controllers\Admin\Insurance\InsuranceApplicationController;
use App\Http\Controllers\Admin\Insurance\InsuranceCategoryController;
use App\Http\Controllers\Admin\Insurance\InsuranceCompanyController;
use App\Http\Controllers\Admin\Insurance\InsuranceDashboardController;
use App\Http\Controllers\Admin\Insurance\InsuranceProductController;
use App\Http\Controllers\Admin\Insurance\InsuranceReportController;
use App\Http\Controllers\Admin\Insurance\ProductTypeController;
use App\Http\Controllers\Admin\InvestmentAdminController;
use App\Http\Controllers\Admin\KycAdminController;
use App\Http\Controllers\Admin\Loan\LoanApplicationController;
use App\Http\Controllers\Admin\Loan\LoanCategoryController;
use App\Http\Controllers\Admin\Loan\LoanDashboardController;
use App\Http\Controllers\Admin\Loan\LoanReportController;
use App\Http\Controllers\Admin\LoginAuditController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\NetworkController;
use App\Http\Controllers\Admin\P2pAdminController;
use App\Http\Controllers\Admin\PackageAdminController;
use App\Http\Controllers\Admin\PageAdminController;
use App\Http\Controllers\Admin\ProfileController;
use App\Http\Controllers\Admin\RechargeAdminController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ServiceAdminController;
use App\Http\Controllers\Admin\Shop\BannerController as ShopBannerController;
use App\Http\Controllers\Admin\Shop\CategoryController as ShopCategoryController;
use App\Http\Controllers\Admin\Shop\OrderController as ShopOrderController;
use App\Http\Controllers\Admin\Shop\ProductController as ShopProductController;
use App\Http\Controllers\Admin\Shop\PromoCodeController as ShopPromoCodeController;
use App\Http\Controllers\Admin\Shop\RatingController as ShopRatingController;
use App\Http\Controllers\Admin\SupportAdminController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Middleware\AdminAuth;
use App\Http\Middleware\AdminGuest;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Routes & Security Middlewares - ZIVO PAY
|--------------------------------------------------------------------------
*/

Route::prefix('admin')->name('admin.')->group(function () {

    // Guest Admin Routes (Redirects to Dashboard if already logged in)
    Route::middleware(AdminGuest::class)->group(function () {
        Route::get('login', [LoginController::class, 'showLoginForm'])->name('login');
        Route::post('login', [LoginController::class, 'login']);
    });

    // Authenticated Admin Routes
    Route::middleware(AdminAuth::class)->group(function () {
        Route::get('/', [DashboardController::class, '__invoke']);
        Route::get('dashboard', [DashboardController::class, '__invoke'])->name('dashboard');

        // Global Live Search Suggestions API
        Route::get('global-search-suggestions', [UserController::class, 'globalSearchSuggestions'])->name('global-search-suggestions');

        // User Management Routes
        Route::get('users', [UserController::class, 'index'])->name('users');
        Route::get('users/directory', [UserController::class, 'index'])->name('users.index');
        Route::get('users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::get('users/{user}/qr', [UserController::class, 'qr'])->name('users.qr');
        Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('users.toggle-status');
        Route::post('users/{user}/add-fund', [UserController::class, 'addFund'])->name('users.add-fund');

        // Insurance catalog management, separate from customer and MLM panels
        Route::prefix('insurance')->name('insurance.')->group(function (): void {
            Route::get('/', InsuranceDashboardController::class)->name('dashboard');
            Route::get('applications', [InsuranceApplicationController::class, 'index'])->name('applications.index');
            Route::get('applications/{application}', [InsuranceApplicationController::class, 'show'])->name('applications.show');
            Route::post('applications/{application}/status', [InsuranceApplicationController::class, 'updateStatus'])->name('applications.status');
            Route::get('applications/{application}/documents/{document}/preview', [InsuranceApplicationController::class, 'previewDocument'])->name('applications.documents.preview');
            Route::get('applications/{application}/documents/{document}', [InsuranceApplicationController::class, 'document'])->name('applications.documents.show');
            Route::get('reports', [InsuranceReportController::class, 'index'])->name('reports.index');
            Route::get('reports/export', [InsuranceReportController::class, 'export'])->name('reports.export');
            Route::resource('categories', InsuranceCategoryController::class)->except('show');
            Route::resource('companies', InsuranceCompanyController::class)->except('show');
            Route::resource('products', InsuranceProductController::class)->except('show');
            Route::resource('product-types', ProductTypeController::class)->except('show');
        });

        Route::prefix('loans')->name('loan.')->group(function (): void {
            Route::get('/', LoanDashboardController::class)->name('dashboard');
            Route::resource('categories', LoanCategoryController::class)->except('show');
            Route::get('applications', [LoanApplicationController::class, 'index'])->name('applications.index');
            Route::get('applications/{application}', [LoanApplicationController::class, 'show'])->name('applications.show');
            Route::post('applications/{application}/status', [LoanApplicationController::class, 'updateStatus'])->name('applications.status');
            Route::get('applications/{application}/documents/{document}/preview', [LoanApplicationController::class, 'previewDocument'])->name('applications.documents.preview');
            Route::get('applications/{application}/documents/{document}', [LoanApplicationController::class, 'document'])->name('applications.documents.download');
            Route::get('reports', [LoanReportController::class, 'index'])->name('reports.index');
            Route::get('reports/export', [LoanReportController::class, 'export'])->name('reports.export');
        });

        // User Add Fund Management Routes
        Route::get('deposits/manage', [DepositAdminController::class, 'index'])->name('deposits.index');
        Route::post('deposits/{deposit}/approve', [DepositAdminController::class, 'approve'])->name('deposits.approve');
        Route::post('deposits/{deposit}/reject', [DepositAdminController::class, 'reject'])->name('deposits.reject');

        // Impersonate / Login as User Route
        Route::get('users/{user}/impersonate', [UserController::class, 'impersonate'])->name('users.impersonate');

        // App Services Management Routes
        Route::prefix('shop')->name('shop.')->group(function (): void {
            Route::resource('categories', ShopCategoryController::class)->except('show');
            Route::resource('products', ShopProductController::class)->except('show');
            Route::get('ratings', [ShopRatingController::class, 'index'])->name('ratings.index');
            Route::get('ratings/{rating}/edit', [ShopRatingController::class, 'edit'])->name('ratings.edit');
            Route::put('ratings/{rating}', [ShopRatingController::class, 'update'])->name('ratings.update');
            Route::delete('ratings/{rating}', [ShopRatingController::class, 'destroy'])->name('ratings.destroy');
            Route::get('orders', [ShopOrderController::class, 'index'])->name('orders.index');
            Route::get('orders/{order}', [ShopOrderController::class, 'show'])->name('orders.show');
            Route::patch('orders/{order}', [ShopOrderController::class, 'update'])->name('orders.update');
            Route::resource('promos', ShopPromoCodeController::class)->except('show');
            Route::resource('banners', ShopBannerController::class)->except('show');
        });
        Route::get('services', [ServiceAdminController::class, 'index'])->name('services.index');
        Route::post('services/{service}/toggle-status', [ServiceAdminController::class, 'toggleStatus'])->name('services.toggle-status');

        // Network & Binary Team Tree Routes
        Route::get('network/tree', [NetworkController::class, 'treeView'])->name('network.tree');

        // Investment & Daily ROI Admin Control Routes
        Route::get('investments', [InvestmentAdminController::class, 'investments'])->name('investments');
        Route::post('trigger-daily-roi', [InvestmentAdminController::class, 'triggerDailyRoi'])->name('trigger-daily-roi');

        // Capital Packages Admin Management Routes
        Route::get('packages', [PackageAdminController::class, 'index'])->name('packages.index');
        Route::get('packages/create', [PackageAdminController::class, 'create'])->name('packages.create');
        Route::post('packages', [PackageAdminController::class, 'store'])->name('packages.store');
        Route::get('packages/{package}/edit', [PackageAdminController::class, 'edit'])->name('packages.edit');
        Route::put('packages/{package}', [PackageAdminController::class, 'update'])->name('packages.update');
        Route::post('packages/{package}/toggle-status', [PackageAdminController::class, 'toggleStatus'])->name('packages.toggle-status');
        Route::delete('packages/{package}', [PackageAdminController::class, 'destroy'])->name('packages.destroy');

        // Admin Withdrawal Approvals Routes
        Route::get('withdrawals/inr', [InvestmentAdminController::class, 'inrWithdrawals'])->name('withdrawals.inr');
        Route::get('withdrawals/usd', [InvestmentAdminController::class, 'usdWithdrawals'])->name('withdrawals.usd');
        Route::get('withdrawals/pending-counts', [InvestmentAdminController::class, 'pendingWithdrawalCounts'])->name('withdrawals.pending-counts');
        Route::get('withdrawals', [InvestmentAdminController::class, 'withdrawals'])->name('withdrawals');
        Route::post('withdrawals/{withdrawal}/status', [InvestmentAdminController::class, 'updateWithdrawalStatus'])->name('withdrawals.update');
        Route::post('withdrawals/{withdrawal}/complete-manual', [InvestmentAdminController::class, 'completeManualWithdrawal'])->name('withdrawals.complete-manual');
        Route::post('withdrawals/bulk-approve', [InvestmentAdminController::class, 'bulkApproveWithdrawals'])->name('withdrawals.bulk-approve');
        Route::post('withdrawals/bulk-complete', [InvestmentAdminController::class, 'bulkCompleteWithdrawals'])->name('withdrawals.bulk-complete');

        // Admin KYC Management Routes
        Route::get('kyc', [KycAdminController::class, 'index'])->name('kyc.index');
        Route::get('kyc/{kyc}', [KycAdminController::class, 'show'])->name('kyc.show');
        Route::post('kyc/{kyc}/approve', [KycAdminController::class, 'approve'])->name('kyc.approve');
        Route::post('kyc/{kyc}/reject', [KycAdminController::class, 'reject'])->name('kyc.reject');

        // Reports & Financial History Routes
        Route::get('reports/deposits', [ReportController::class, 'depositHistory'])->name('reports.deposits');
        Route::get('reports/deposit-p2p', [ReportController::class, 'depositP2pHistory'])->name('reports.deposit-p2p');
        Route::get('reports/transactions', [ReportController::class, 'transactionHistory'])->name('reports.transactions');
        Route::get('reports/p2p', [P2pAdminController::class, 'index'])->name('reports.p2p');
        Route::get('reports/subscriptions', [ReportController::class, 'subscriptionHistory'])->name('reports.subscriptions');
        Route::get('reports/activation-commissions', [ReportController::class, 'activationCommissionHistory'])->name('reports.activation-commissions');
        Route::get('reports/roi', [ReportController::class, 'roiHistory'])->name('reports.roi');
        Route::get('reports/daily-roi', [ReportController::class, 'dailyRoiHistory'])->name('reports.daily-roi');
        Route::get('reports/level-roi', [ReportController::class, 'levelRoiHistory'])->name('reports.level-roi');
        Route::get('reports/rewards', [ReportController::class, 'rewardHistory'])->name('reports.rewards');
        Route::get('reports/login-audit', [LoginAuditController::class, 'index'])->name('reports.login-audit');

        // Recharge Admin Control & Report Routes
        Route::get('recharges', [RechargeAdminController::class, 'index'])->name('recharges.index');
        Route::post('recharges/{recharge}/sync', [RechargeAdminController::class, 'sync'])->name('recharges.sync');
        Route::post('recharges/{recharge}/refund', [RechargeAdminController::class, 'refund'])->name('recharges.refund');

        // Help & Support Admin Control Routes
        Route::get('support', [SupportAdminController::class, 'index'])->name('support.index');
        Route::get('support/{ticket}', [SupportAdminController::class, 'show'])->name('support.show');
        Route::post('support/{ticket}/reply', [SupportAdminController::class, 'reply'])->name('support.reply');

        // Static Content Pages Admin Management
        Route::get('pages', [PageAdminController::class, 'index'])->name('pages.index');
        Route::get('pages/{page}/edit', [PageAdminController::class, 'edit'])->name('pages.edit');
        Route::match(['put', 'post'], 'pages/{page}', [PageAdminController::class, 'update'])->name('pages.update');

        // Profile & Password Management
        Route::get('profile', [ProfileController::class, 'index'])->name('profile');
        Route::put('profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
        Route::put('password', [ProfileController::class, 'updatePassword'])->name('password.update');

        // Logout Route
        Route::post('logout', [LoginController::class, 'logout'])->name('logout');
    });
});
