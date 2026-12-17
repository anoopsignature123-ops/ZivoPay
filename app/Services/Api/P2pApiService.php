<?php

namespace App\Services\Api;

use App\Models\P2pTransfer;
use App\Models\Transaction;
use App\Models\User;
use App\Services\P2pQrService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class P2pApiService
{
    public const MIN_AMOUNT = 10.0;

    public function __construct(private readonly P2pQrService $qrService) {}

    /**
     * Validate scanned QR data and return receiver details with a short-lived token.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function verifyQr(User $sender, string $qrData): array
    {
        $receiver = $this->qrService->verifyQrPayload($qrData, $sender);

        return [
            'receiver' => [
                'id' => $receiver->id,
                'name' => $receiver->name,
                'referral_code' => $receiver->referral_code,
                'image_url' => $receiver->image ? asset('storage/'.$receiver->image) : null,
                'is_subscription_active' => (bool) $receiver->is_subscription_active,
            ],
            'verification_token' => $this->qrService->createVerificationToken($sender, $receiver),
            'expires_in_seconds' => $this->qrService->tokenTtlSeconds(),
            'sender_fund_wallet' => (float) $sender->deposit_wallet,
            'min_amount' => self::MIN_AMOUNT,
            'from_wallet' => 'fund_wallet',
        ];
    }

    /**
     * Execute an atomic Fund Wallet P2P transfer strictly via verified QR.
     *
     * @return array{transfer: P2pTransfer, sender: User}
     *
     * @throws ValidationException
     */
    public function transfer(
        User $sender,
        ?string $qrData,
        ?string $verificationToken,
        float $amount,
        ?string $remarks = null
    ): array {
        $receiver = $this->qrService->resolveReceiverForTransfer($sender, $qrData, $verificationToken);
        $amount = round($amount, 2);

        if ($amount < self::MIN_AMOUNT) {
            throw ValidationException::withMessages([
                'amount' => ['Minimum P2P transfer amount is ₹'.number_format(self::MIN_AMOUNT, 2).'.'],
            ]);
        }

        $errorField = ! empty($qrData) ? 'qr_data' : 'verification_token';
        $cleanRemarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null;

        return DB::transaction(function () use ($sender, $receiver, $amount, $cleanRemarks, $errorField): array {
            $firstId = min((int) $sender->id, (int) $receiver->id);
            $secondId = max((int) $sender->id, (int) $receiver->id);

            $lockedUsers = User::query()
                ->whereIn('id', [$firstId, $secondId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var User $lockedSender */
            $lockedSender = $lockedUsers->get($sender->id) ?? User::query()->lockForUpdate()->findOrFail($sender->id);
            /** @var User $lockedReceiver */
            $lockedReceiver = $lockedUsers->get($receiver->id) ?? User::query()->lockForUpdate()->findOrFail($receiver->id);

            $this->qrService->assertEligibleTransferPair($lockedSender, $lockedReceiver, $errorField);

            $availableBalance = (float) $lockedSender->deposit_wallet;
            if ($availableBalance < $amount) {
                throw ValidationException::withMessages([
                    'amount' => ['Insufficient Fund Wallet balance. Available: ₹'.number_format($availableBalance, 2).'.'],
                ]);
            }

            $senderPostBalance = round($availableBalance - $amount, 2);
            $receiverPostBalance = round((float) $lockedReceiver->deposit_wallet + $amount, 2);

            $lockedSender->forceFill(['deposit_wallet' => $senderPostBalance])->save();
            $lockedReceiver->forceFill(['deposit_wallet' => $receiverPostBalance])->save();

            $trxId = $this->generateUniqueTrxId();

            $transfer = P2pTransfer::query()->create([
                'sender_id' => $lockedSender->id,
                'receiver_id' => $lockedReceiver->id,
                'amount' => $amount,
                'from_wallet' => 'deposit_wallet',
                'trx_id' => $trxId,
                'remarks' => $cleanRemarks,
            ]);

            Transaction::query()->create([
                'user_id' => $lockedSender->id,
                'from_user_id' => $lockedReceiver->id,
                'amount' => $amount,
                'wallet_type' => 'fund',
                'type' => 'p2p_transfer',
                'trx_type' => '-',
                'charge' => 0,
                'post_balance' => $senderPostBalance,
                'description' => "P2P Fund Transfer Sent to {$lockedReceiver->name} ({$lockedReceiver->referral_code}) from Fund Wallet",
                'trx_id' => $trxId,
            ]);

            Transaction::query()->create([
                'user_id' => $lockedReceiver->id,
                'from_user_id' => $lockedSender->id,
                'amount' => $amount,
                'wallet_type' => 'fund',
                'type' => 'p2p_transfer',
                'trx_type' => '+',
                'charge' => 0,
                'post_balance' => $receiverPostBalance,
                'description' => "P2P Fund Transfer Received from {$lockedSender->name} ({$lockedSender->referral_code}) into Fund Wallet",
                'trx_id' => $trxId.'-RCV',
            ]);

            return [
                'transfer' => $transfer->load(['sender', 'receiver']),
                'sender' => $lockedSender,
            ];
        }, 3);
    }

    /**
     * Get paginated P2P transfer history and summary statistics for the user.
     *
     * @return array{transfers: LengthAwarePaginator, stats: array<string, float|int>}
     */
    public function history(User $user, ?string $type = null, ?string $search = null, int $perPage = 15): array
    {
        $perPage = max(1, min(50, $perPage));

        $query = P2pTransfer::query()
            ->with(['sender', 'receiver'])
            ->where(function ($q) use ($user): void {
                $q->where('sender_id', $user->id)
                    ->orWhere('receiver_id', $user->id);
            });

        if ($type === 'sent') {
            $query->where('sender_id', $user->id);
        } elseif ($type === 'received') {
            $query->where('receiver_id', $user->id);
        }

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(function ($q) use ($term): void {
                $q->where('trx_id', 'like', "%{$term}%")
                    ->orWhere('remarks', 'like', "%{$term}%")
                    ->orWhereHas('sender', function ($sq) use ($term): void {
                        $sq->where('name', 'like', "%{$term}%")
                            ->orWhere('referral_code', 'like', "%{$term}%");
                    })
                    ->orWhereHas('receiver', function ($rq) use ($term): void {
                        $rq->where('name', 'like', "%{$term}%")
                            ->orWhere('referral_code', 'like', "%{$term}%");
                    });
            });
        }

        $transfers = $query->orderByDesc('id')->paginate($perPage)->withQueryString();

        return [
            'transfers' => $transfers,
            'stats' => [
                'total_sent' => (float) P2pTransfer::query()->where('sender_id', $user->id)->sum('amount'),
                'total_received' => (float) P2pTransfer::query()->where('receiver_id', $user->id)->sum('amount'),
                'total_count' => P2pTransfer::query()
                    ->where('sender_id', $user->id)
                    ->orWhere('receiver_id', $user->id)
                    ->count(),
            ],
        ];
    }

    protected function generateUniqueTrxId(): string
    {
        do {
            $trxId = 'P2P-'.Str::upper(Str::random(10));
        } while (P2pTransfer::query()->where('trx_id', $trxId)->exists());

        return $trxId;
    }
}
