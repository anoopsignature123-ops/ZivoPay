<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\P2pQrService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminUserQrTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_guest_cannot_access_admin_user_qr_endpoint(): void
    {
        Storage::fake('public');

        $member = User::factory()->create(['role_id' => 2]);

        $this->get(route('admin.users.qr', $member))
            ->assertRedirect(route('admin.login'));
    }

    public function test_admin_can_view_any_users_p2p_qr_from_user_management_in_one_click(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create([
            'role_id' => 1,
            'status' => 'active',
        ]);
        $member = User::factory()->create([
            'role_id' => 2,
            'name' => 'QR Test Member',
            'referral_code' => 'ZIVO-9900112',
        ]);

        $this->actingAs($admin);

        $qrRoute = route('admin.users.qr', $member);

        $this->get(route('admin.users'))
            ->assertOk()
            ->assertSee($qrRoute, false)
            ->assertSee('userQrModal', false);

        $this->get(route('admin.users.show', $member))
            ->assertOk()
            ->assertSee($qrRoute, false)
            ->assertSee('VIEW P2P QR', false);

        $this->getJson($qrRoute)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.id', $member->id)
            ->assertJsonPath('user.name', 'QR Test Member')
            ->assertJsonPath('user.referral_code', 'ZIVO-9900112')
            ->assertJsonPath('qr_url', asset('storage/p2p_qr/ZIVO-9900112.png'))
            ->assertJsonPath('qr_payload', app(P2pQrService::class)->payloadForUser($member));
    }
}
