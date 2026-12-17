<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use App\Services\P2pQrService;
use chillerlan\QRCode\QRCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P2pApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_creation_and_profile_api_generate_scannable_qr_url(): void
    {
        Storage::fake('public');

        $user = $this->createMember([
            'referral_code' => 'ZIVO-1234567',
            'password' => Hash::make('secret123'),
        ]);

        $this->assertNotNull($user->qr_code_path);
        Storage::disk('public')->assertExists($user->qr_code_path);

        $pngBlob = Storage::disk('public')->get($user->qr_code_path);
        $decodedQr = (string) (new QRCode)->readFromBlob($pngBlob);
        $this->assertSame(app(P2pQrService::class)->payloadForUser($user), $decodedQr);

        Sanctum::actingAs($user);

        $this->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.referral_code', 'ZIVO-1234567')
            ->assertJsonPath('data.user.qr_url', asset('storage/'.$user->qr_code_path));

        $this->postJson('/api/login', [
            'login_id' => 'ZIVO-1234567',
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('data.user.qr_url', asset('storage/'.$user->qr_code_path));
    }

    public function test_backfill_command_generates_qr_codes_for_existing_users(): void
    {
        Storage::fake('public');

        $user = $this->createMember(['referral_code' => 'ZIVO-7654321']);
        $user->forceFill(['qr_code_path' => null])->saveQuietly();
        Storage::disk('public')->delete('p2p_qr/ZIVO-7654321.png');

        $this->artisan('p2p:generate-user-qrs')
            ->assertSuccessful();

        $user->refresh();
        $this->assertSame('p2p_qr/ZIVO-7654321.png', $user->qr_code_path);
        Storage::disk('public')->assertExists('p2p_qr/ZIVO-7654321.png');
    }

    public function test_verify_qr_validates_signed_payload_and_rejects_tampering_or_manual_codes(): void
    {
        Storage::fake('public');

        $sender = $this->createMember(['deposit_wallet' => 500]);
        $receiver = $this->createMember([
            'name' => 'Receiver Member',
            'referral_code' => 'ZIVO-2223334',
            'is_subscription_active' => true,
        ]);

        Sanctum::actingAs($sender);
        $qrService = app(P2pQrService::class);
        $validPayload = $qrService->payloadForUser($receiver);

        $this->postJson('/api/p2p/verify-qr', ['qr_data' => $validPayload])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.receiver.id', $receiver->id)
            ->assertJsonPath('data.receiver.name', 'Receiver Member')
            ->assertJsonPath('data.receiver.referral_code', 'ZIVO-2223334')
            ->assertJsonPath('data.from_wallet', 'fund_wallet')
            ->assertJsonPath('data.sender_fund_wallet', 500)
            ->assertJsonStructure(['data' => ['verification_token', 'expires_in_seconds']]);

        // Tampered payload
        $tamperedPayload = substr($validPayload, 0, -4).'ffff';
        $this->postJson('/api/p2p/verify-qr', ['qr_data' => $tamperedPayload])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('qr_data');

        // Plain referral code rejected (strictly QR-only)
        $this->postJson('/api/p2p/verify-qr', ['qr_data' => $receiver->referral_code])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('qr_data');

        $this->postJson('/api/p2p/verify-qr', [
            'qr_data' => $validPayload,
            'receiver_code' => $receiver->referral_code,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('receiver_code');

        // Self QR rejected
        $this->postJson('/api/p2p/verify-qr', ['qr_data' => $qrService->payloadForUser($sender)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('qr_data');

        // Deleted / missing recipient rejected
        $receiver->delete();
        $this->postJson('/api/p2p/verify-qr', ['qr_data' => $validPayload])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('qr_data');

        // Blocked user status rejected by service guard
        $blockedUser = new User(['status' => 'blocked']);
        $blockedUser->id = 999999;
        $this->expectException(ValidationException::class);
        $qrService->assertEligibleTransferPair($sender, $blockedUser, 'qr_data');
    }

    public function test_p2p_transfer_moves_funds_from_fund_wallet_and_records_transactions(): void
    {
        Storage::fake('public');

        $sender = $this->createMember([
            'deposit_wallet' => 1000,
            'earning_wallet' => 5000,
        ]);
        $receiver = $this->createMember([
            'deposit_wallet' => 50,
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($sender);
        $qrPayload = app(P2pQrService::class)->payloadForUser($receiver);

        $verifyResponse = $this->postJson('/api/p2p/verify-qr', ['qr_data' => $qrPayload])->assertOk();
        $token = (string) $verifyResponse->json('data.verification_token');

        $transferResponse = $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrPayload,
            'verification_token' => $token,
            'amount' => 250.50,
            'remarks' => 'Monthly topup',
        ]);

        $transferResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.transfer.amount', 250.5)
            ->assertJsonPath('data.transfer.from_wallet', 'fund_wallet')
            ->assertJsonPath('data.transfer.direction', 'sent')
            ->assertJsonPath('data.wallets.fund_wallet', 749.5)
            ->assertJsonPath('data.wallets.earning_wallet', 5000);

        $this->assertSame(749.5, (float) $sender->fresh()->deposit_wallet);
        $this->assertSame(5000.0, (float) $sender->fresh()->earning_wallet);
        $this->assertSame(300.5, (float) $receiver->fresh()->deposit_wallet);

        $this->assertDatabaseHas('p2p_transfers', [
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'amount' => 250.50,
            'from_wallet' => 'deposit_wallet',
            'remarks' => 'Monthly topup',
        ]);

        $this->assertDatabaseHas('transactions', [
            'user_id' => $sender->id,
            'from_user_id' => $receiver->id,
            'wallet_type' => 'fund',
            'type' => 'p2p_transfer',
            'trx_type' => '-',
            'amount' => 250.50,
            'post_balance' => 749.50,
        ]);

        $this->assertDatabaseHas('transactions', [
            'user_id' => $receiver->id,
            'from_user_id' => $sender->id,
            'wallet_type' => 'fund',
            'type' => 'p2p_transfer',
            'trx_type' => '+',
            'amount' => 250.50,
            'post_balance' => 300.50,
        ]);
    }

    public function test_p2p_transfer_rejects_insufficient_fund_wallet_minimum_amount_and_mismatched_token(): void
    {
        Storage::fake('public');

        $sender = $this->createMember([
            'deposit_wallet' => 100,
            'earning_wallet' => 9999,
        ]);
        $receiverA = $this->createMember();
        $receiverB = $this->createMember();

        Sanctum::actingAs($sender);
        $qrService = app(P2pQrService::class);
        $qrA = $qrService->payloadForUser($receiverA);
        $qrB = $qrService->payloadForUser($receiverB);

        $tokenA = (string) $this->postJson('/api/p2p/verify-qr', ['qr_data' => $qrA])
            ->assertOk()
            ->json('data.verification_token');

        // Below minimum amount
        $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrA,
            'amount' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        // Insufficient fund wallet (earning wallet balance cannot be used)
        $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrA,
            'amount' => 150,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        // Mismatched qr_data and verification_token
        $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrB,
            'verification_token' => $tokenA,
            'amount' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('qr_data');

        // Manual receiver_code prohibited
        $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrA,
            'receiver_code' => $receiverA->referral_code,
            'amount' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('receiver_code');

        $this->assertDatabaseMissing('p2p_transfers', ['sender_id' => $sender->id]);
        $this->assertDatabaseMissing('transactions', ['user_id' => $sender->id]);
        $this->assertSame(100.0, (float) $sender->fresh()->deposit_wallet);
    }

    public function test_p2p_history_returns_sent_and_received_transfers_with_filters(): void
    {
        Storage::fake('public');

        $user = $this->createMember(['deposit_wallet' => 500]);
        $peer = $this->createMember(['deposit_wallet' => 500, 'name' => 'Peer Alpha']);
        $qrService = app(P2pQrService::class);

        Sanctum::actingAs($user);
        $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrService->payloadForUser($peer),
            'amount' => 100,
            'remarks' => 'Sent note',
        ])->assertCreated();

        Sanctum::actingAs($peer);
        $this->postJson('/api/p2p/transfer', [
            'qr_data' => $qrService->payloadForUser($user),
            'amount' => 40,
            'remarks' => 'Returned back',
        ])->assertCreated();

        Sanctum::actingAs($user);
        $this->postJson('/api/p2p/history')
            ->assertOk()
            ->assertJsonPath('data.stats.total_sent', 100)
            ->assertJsonPath('data.stats.total_received', 40)
            ->assertJsonPath('data.stats.total_count', 2)
            ->assertJsonCount(2, 'data.items');

        $this->getJson('/api/p2p/history?type=received')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.direction', 'received')
            ->assertJsonPath('data.items.0.amount', 40);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMember(array $attributes = []): User
    {
        $role = Role::query()->firstOrCreate(['slug' => 'member'], ['name' => 'Member']);

        return User::factory()->create([
            'role_id' => $role->id,
            ...$attributes,
        ]);
    }
}
