<?php

namespace App\Models;

use App\Models\Shop\Rating;
use App\Services\P2pQrService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'name',
        'email',
        'mobile',
        'wallet_address',
        'usdt_address',
        'referral_code',
        'qr_code_path',
        'sponsor_code',
        'position',
        'status',
        'kyc_status',
        'is_subscription_active',
        'subscription_activated_at',
        'is_bot_active',
        'bot_activated_at',
        'deposit_wallet',
        'earning_wallet',
        'password',
        'image',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'activated_at' => 'datetime',
            'is_subscription_active' => 'boolean',
            'subscription_activated_at' => 'datetime',
            'is_bot_active' => 'boolean',
            'bot_activated_at' => 'datetime',
            'password' => 'hashed',
            'deposit_wallet' => 'decimal:2',
            'earning_wallet' => 'decimal:2',
            'shopping_wallet' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (User $user): void {
            if (! empty($user->referral_code)) {
                app(P2pQrService::class)->ensureUserQr($user);
            }
        });
    }

    /**
     * Relationship with Role model.
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Relationship with Sponsor User by referral_code.
     */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sponsor_code', 'referral_code');
    }

    /**
     * Relationship for all direct referrals sponsored by this user.
     */
    public function directMembers(): HasMany
    {
        return $this->hasMany(User::class, 'sponsor_code', 'referral_code');
    }

    /**
     * Relationship for user investments.
     */
    public function investments(): HasMany
    {
        return $this->hasMany(UserInvestment::class);
    }

    /**
     * Relationship for user transactions.
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function loginAudits(): HasMany
    {
        return $this->hasMany(LoginAudit::class);
    }

    public function shopRatings(): HasMany
    {
        return $this->hasMany(Rating::class);
    }

    public function insuranceApplications(): HasMany
    {
        return $this->hasMany(Application::class, 'user_id');
    }

    /**
     * Relationship for user rewards.
     */
    public function rewards(): HasMany
    {
        return $this->hasMany(UserReward::class);
    }

    /**
     * Relationship for user withdrawals.
     */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class);
    }

    /**
     * Relationship for user recharges.
     */
    public function recharges(): HasMany
    {
        return $this->hasMany(Recharge::class);
    }

    /**
     * Relationship for user KYC document record.
     */
    public function kyc(): HasOne
    {
        return $this->hasOne(Kyc::class);
    }

    /**
     * Check if user KYC is verified and approved.
     */
    public function isKycApproved(): bool
    {
        return $this->kyc_status === 'approved';
    }

    /**
     * Direct Sponsored Team Members.
     */
    public function directs(): HasMany
    {
        return $this->hasMany(User::class, 'sponsor_code', 'referral_code');
    }

    /**
     * Get all downline user IDs recursively for unilevel tree (Fast BFS).
     */
    public function getBranchUserIds(): array
    {
        $allUsers = static::select('id', 'referral_code', 'sponsor_code')->get();

        $ids = [$this->id];
        $currentCodes = [$this->referral_code];

        while (! empty($currentCodes)) {
            $nextCodes = [];
            foreach ($allUsers as $u) {
                if ($u->sponsor_code && in_array($u->sponsor_code, $currentCodes, true) && ! in_array($u->id, $ids, true)) {
                    $ids[] = $u->id;
                    $nextCodes[] = $u->referral_code;
                }
            }
            $currentCodes = $nextCodes;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Helper to check if user is Admin.
     */
    public function isAdmin(): bool
    {
        return $this->role_id === 1 || ($this->role && $this->role->slug === 'admin');
    }

    /**
     * Check if user/sponsor account is active and eligible for team commissions & level income.
     * Requires mandatory ₹3,000 package subscription activation.
     */
    public function isActiveForIncome(): bool
    {
        return (bool) $this->is_subscription_active;
    }

    /**
     * Generate unique random referral code (e.g., ZIVO-0967542).
     */
    public static function generateReferralCode(): string
    {
        do {
            $code = 'ZIVO-'.str_pad((string) rand(100000, 9999999), 7, '0', STR_PAD_LEFT);
        } while (static::where('referral_code', $code)->exists());

        return $code;
    }

    /**
     * Get root user referral code or system fallback.
     */
    public static function getRootSponsorCode(): string
    {
        $rootUser = static::where('referral_code', 'ZIVO-0000001')
            ->orWhere('email', 'root@zivopay.net')
            ->first();

        if ($rootUser) {
            return $rootUser->referral_code;
        }

        $fallbackUser = static::where('role_id', 2)->whereNull('sponsor_code')->orderBy('id', 'asc')->first()
            ?? static::where('role_id', 2)->orderBy('id', 'asc')->first()
            ?? static::orderBy('id', 'asc')->first();

        return $fallbackUser?->referral_code ?? 'ZIVO-0000001';
    }
}
