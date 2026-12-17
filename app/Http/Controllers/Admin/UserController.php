<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserInvestment;
use App\Models\Withdrawal;
use App\Services\P2pQrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    /**
     * Display a listing of the users with search & filters.
     */
    public function index(Request $request): View
    {
        $query = User::with(['role', 'sponsor'])->withCount('directMembers')->where('role_id', 2);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('referral_code', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $users = $query->latest()->paginate(10)->withQueryString();

        return view('admin.users.index', compact('users'));
    }

    /**
     * Live AJAX Autocomplete Suggestions for Global Header Search.
     */
    public function globalSearchSuggestions(Request $request): JsonResponse
    {
        $query = trim($request->query('q', ''));

        if (strlen($query) < 2) {
            return response()->json([]);
        }

        $users = User::where('role_id', 2)
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                    ->orWhere('email', 'like', "%{$query}%")
                    ->orWhere('referral_code', 'like', "%{$query}%")
                    ->orWhere('mobile', 'like', "%{$query}%");
            })
            ->take(6)
            ->get();

        $results = [];

        foreach ($users as $user) {
            $results[] = [
                'id' => $user->id,
                'title' => $user->name,
                'subtitle' => $user->referral_code.' • '.$user->email,
                'status' => strtoupper($user->status),
                'url' => route('admin.users.show', $user->id),
                'initial' => strtoupper(substr($user->name, 0, 1)),
            ];
        }

        return response()->json($results);
    }

    /**
     * Show the form for creating a new user.
     */
    public function create(): View
    {
        $generatedCode = User::generateReferralCode();

        return view('admin.users.create', compact('generatedCode'));
    }

    /**
     * Store a newly created user in database.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'mobile' => ['required', 'string', 'regex:/^[6-9][0-9]{9}$/', 'unique:users,mobile'],
            'sponsor_code' => 'required|string',
            'password' => 'required|min:6|confirmed',
        ], [
            'email.unique' => 'This email address is already registered in the system.',
            'mobile.unique' => 'This mobile number is already registered in the system.',
            'mobile.regex' => 'Mobile number must be a valid 10-digit number without +91 or country code.',
        ]);

        $referralCode = User::generateReferralCode();

        User::create([
            'role_id' => 2,
            'name' => $request->name,
            'email' => $request->email,
            'mobile' => $request->mobile,
            'referral_code' => $referralCode,
            'sponsor_code' => $request->sponsor_code,
            'position' => 'direct',
            'status' => 'active',
            'password' => Hash::make($request->password),
        ]);

        return redirect()->route('admin.users')->with('success', "Member {$request->name} ({$referralCode}) created successfully.");
    }

    /**
     * Display the specified user details with full profile, financial & team statistics.
     */
    public function show(User $user): View
    {
        $user->load([
            'role',
            'sponsor',
            'directMembers',
            'investments' => function ($query) {
                $query->latest();
            },
        ]);

        $directCount = User::where('sponsor_code', $user->referral_code)->count();
        $totalTeamIds = $user->getBranchUserIds();
        $totalTeamCount = max(0, count($totalTeamIds) - 1);

        // Income breakdown sums
        $totalLevelIncome = Transaction::where('user_id', $user->id)
            ->whereIn('type', ['level_roi', 'roi_level_income', 'family_kit_level_income'])
            ->sum('amount');

        $totalRoiIncome = Transaction::where('user_id', $user->id)
            ->whereIn('type', ['roi_income', 'daily_roi', 'fixed_package_roi', 'investment_roi'])
            ->sum('amount');

        $totalRewardIncome = Transaction::where('user_id', $user->id)
            ->whereIn('type', ['reward_income', 'reward'])
            ->sum('amount');

        $totalWithdrawn = Withdrawal::where('user_id', $user->id)
            ->where('status', 'approved')
            ->sum('amount');

        $pendingWithdrawal = Withdrawal::where('user_id', $user->id)
            ->where('status', 'pending')
            ->sum('amount');

        $totalInvestmentAmount = UserInvestment::where('user_id', $user->id)
            ->where('status', 'active')
            ->sum('amount');

        $recentTransactions = Transaction::where('user_id', $user->id)
            ->latest()
            ->limit(10)
            ->get();

        $directsList = User::where('sponsor_code', $user->referral_code)
            ->latest()
            ->limit(10)
            ->get();

        return view('admin.users.show', compact(
            'user',
            'directCount',
            'totalTeamCount',
            'totalLevelIncome',
            'totalRoiIncome',
            'totalRewardIncome',
            'totalWithdrawn',
            'pendingWithdrawal',
            'totalInvestmentAmount',
            'recentTransactions',
            'directsList'
        ));
    }

    /**
     * Direct Add or Deduct Fund from User's Deposit Wallet or Earning Wallet by Admin.
     */
    public function addFund(Request $request, User $user): RedirectResponse
    {
        $request->validate([
            'wallet_type' => 'required|in:deposit_wallet,earning_wallet,shopping_wallet',
            'action' => 'nullable|in:add,deduct',
            'amount' => 'required|numeric|min:0.01',
            'remark' => 'nullable|string|max:255',
        ]);

        $walletType = $request->wallet_type;
        $action = $request->input('action', 'add');
        $amount = (float) $request->amount;
        $userRemark = $request->input('remark');
        $remark = $userRemark ? "{$userRemark} (Processed by Admin)" : 'Processed by Admin';

        DB::transaction(function () use ($user, $walletType, $action, $amount, $remark, $userRemark): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($action === 'deduct') {
                if ((float) $lockedUser->{$walletType} < $amount) {
                    throw ValidationException::withMessages(['amount' => 'Insufficient wallet balance. Available ₹'.number_format((float) $lockedUser->{$walletType}, 2).'.']);
                }
                $lockedUser->decrement($walletType, $amount);
                $trxType = 'admin_debit';
            } else {
                $lockedUser->increment($walletType, $amount);
                $trxType = 'admin_credit';
            }
            $lockedUser->refresh();

            $trxId = 'ADM-'.strtoupper(Str::random(10));

            Transaction::create([
                'user_id' => $lockedUser->id,
                'amount' => $amount,
                'wallet_type' => match ($walletType) {
                    'deposit_wallet' => 'fund',
                    default => $walletType,
                },
                'trx_type' => $action === 'deduct' ? '-' : '+',
                'post_balance' => $lockedUser->{$walletType},
                'type' => $trxType,
                'description' => "Admin {$action}: {$remark}",
                'trx_id' => $trxId,
            ]);

            // When funds are added directly to deposit_wallet by Admin, create an approved Deposit record
            // so it appears seamlessly in the User Panel Add Fund History & Fund Wallet History.
            if ($walletType === 'deposit_wallet' && $action === 'add') {
                Deposit::create([
                    'user_id' => $lockedUser->id,
                    'deposit_ref' => 'DEP-'.strtoupper(Str::random(10)),
                    'amount' => $amount,
                    'charge' => 0.00,
                    'final_amount' => $amount,
                    'payment_method' => 'ADMIN',
                    'trx_hash' => $trxId,
                    'proof_file' => null,
                    'gateway_reference' => 'ADMIN-DIRECT-CREDIT',
                    'status' => 'approved',
                    'admin_remark' => $userRemark ? "Admin Add: {$userRemark}" : 'Fund added directly by Admin',
                ]);
            }
        });

        $walletLabel = match ($walletType) {
            'deposit_wallet' => 'Fund Wallet',
            'shopping_wallet' => 'Shopping Wallet',
            default => 'Earning Wallet',
        };

        return redirect()->back()->with('success', "₹{$amount} successfully {$action}ed in {$user->name}'s {$walletLabel}. Remark: {$remark}");
    }

    /**
     * Show the form for creating or editing the specified user.
     */
    public function edit(User $user): View
    {
        return view('admin.users.edit', compact('user'));
    }

    /**
     * Update the specified user in database.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'mobile' => ['required', 'string', 'regex:/^[6-9][0-9]{9}$/', 'unique:users,mobile,'.$user->id],
            'sponsor_code' => 'required|string',

            'password' => 'nullable|min:6|confirmed',
        ], [
            'email.unique' => 'This email address is already in use by another user account.',
            'mobile.unique' => 'This mobile number is already in use by another user account.',
            'mobile.regex' => 'Mobile number must be a valid 10-digit number without +91 or country code.',
        ]);

        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'mobile' => $request->mobile,
            'sponsor_code' => $request->sponsor_code,
            // 'position' => strtolower($request->position),
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return redirect()->route('admin.users')->with('success', "Member {$user->referral_code} updated successfully.");
    }

    /**
     * Login as User / Impersonate User from Admin Panel.
     */
    public function impersonate(User $user): RedirectResponse
    {
        $adminId = Auth::id() ?? session('admin_user_id', 1);
        session()->put('admin_user_id', $adminId);
        session()->put('impersonated_user_id', $user->id);

        return redirect()->route('user.dashboard')->with('info', "Logged in as member {$user->name} ({$user->referral_code}).");
    }

    /**
     * Toggle user status (active vs inactive) or deactivate account.
     */
    public function toggleStatus(User $user): RedirectResponse
    {
        $newStatus = $user->status === 'active' ? 'inactive' : 'active';
        $user->update(['status' => $newStatus]);

        $statusLabel = strtoupper($newStatus);

        return redirect()->back()->with('success', "Member {$user->name} ({$user->referral_code}) status changed to {$statusLabel}.");
    }

    /**
     * Return the user's P2P QR image URL and signed QR payload for Admin inspection.
     */
    public function qr(User $user, P2pQrService $qrService): JsonResponse
    {
        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'referral_code' => $user->referral_code,
            ],
            'qr_url' => $qrService->qrUrlForUser($user),
            'qr_payload' => $qrService->payloadForUser($user),
        ]);
    }

    /**
     * Stop impersonating and return to Admin Panel.
     */
    public function stopImpersonating(): RedirectResponse
    {
        session()->forget('impersonated_user_id');

        if (session()->has('admin_user_id')) {
            $admin = User::find(session('admin_user_id'));
            if ($admin) {
                Auth::setUser($admin);

                return redirect()->route('admin.users')->with('success', 'Exited member view and returned to Admin Control Panel.');
            }
        }

        return redirect()->route('user.dashboard');
    }
}
