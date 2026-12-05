<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\LoanApplication;
use App\Models\Recharge;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserInvestment;
use App\Models\Withdrawal;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        // Member Management Statistics (Exclude Admin, role_id != 1)
        $totalMembers = User::where('role_id', '!=', 1)->count();
        $activeMembers = User::where('role_id', '!=', 1)->where('status', 'active')->count();
        $inactiveMembers = User::where('role_id', '!=', 1)->where('status', 'inactive')->count();
        $subscribedMembers = User::where('role_id', '!=', 1)->where('is_subscription_active', 1)->count();
        $subscriptionRevenue = $subscribedMembers * 3000.00;

        // Daily Activity Metrics
        $todayNewMembers = User::where('role_id', '!=', 1)->whereDate('created_at', now())->count();
        $todayActivations = User::where('role_id', '!=', 1)->whereDate('activated_at', now())->count();

        // Wallet & Balance Summaries (Member Wallets)
        $totalDepositWalletSum = User::where('role_id', '!=', 1)->sum('deposit_wallet');
        $totalEarningWalletSum = User::where('role_id', '!=', 1)->sum('earning_wallet');

        // Capital Investments & Earnings Metrics
        $totalInvestmentsSum = UserInvestment::where('status', 'active')->sum('amount');
        $totalRoiDistributed = Transaction::whereIn('type', ['daily_roi', 'fixed_package_roi'])->sum('amount');
        $totalCommissionsPaid = Transaction::whereIn('type', ['level_roi', 'roi_level_income', 'family_kit_level_income'])->sum('amount');

        // Withdrawals & Recharges Summary
        $pendingWithdrawalsSum = Withdrawal::where('status', 'pending')->sum('amount');
        $pendingWithdrawalsCount = Withdrawal::where('status', 'pending')->count();
        $approvedWithdrawalsSum = Withdrawal::where('status', 'approved')->sum('amount');
        $totalRechargesVolume = Recharge::where('status', 'success')->sum('amount');
        $totalRechargesCount = Recharge::where('status', 'success')->count();

        // Insurance & Loan Applications Summary
        $totalInsuranceApps = Application::count();
        $pendingInsuranceApps = Application::whereIn('status', ['submitted', 'under_review'])->count();
        $totalLoanApps = LoanApplication::count();
        $pendingLoanApps = LoanApplication::whereIn('status', ['submitted', 'under_review'])->count();

        // Recent Collections for Live Dashboard Feed (No withdrawal cards on dashboard)
        $recentUsers = User::where('role_id', '!=', 1)->latest()->take(6)->get();
        $recentTransactions = Transaction::with('user')->latest()->take(6)->get();
        $recentSubscriptions = User::where('role_id', '!=', 1)
            ->where('is_subscription_active', 1)->latest('activated_at')->take(5)->get();

        return view('admin.dashboard', compact(
            'totalMembers',
            'activeMembers',
            'inactiveMembers',
            'subscribedMembers',
            'subscriptionRevenue',
            'todayNewMembers',
            'todayActivations',
            'totalDepositWalletSum',
            'totalEarningWalletSum',
            'totalInvestmentsSum',
            'totalRoiDistributed',
            'totalCommissionsPaid',
            'pendingWithdrawalsSum',
            'pendingWithdrawalsCount',
            'approvedWithdrawalsSum',
            'totalRechargesVolume',
            'totalRechargesCount',
            'totalInsuranceApps',
            'pendingInsuranceApps',
            'totalLoanApps',
            'pendingLoanApps',
            'recentUsers',
            'recentTransactions',
            'recentSubscriptions'
        ));
    }
}
