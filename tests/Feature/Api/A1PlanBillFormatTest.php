<?php

namespace Tests\Feature\Api;

use App\Models\A1PlanCatalog;
use App\Models\Recharge;
use App\Models\Role;
use App\Models\User;
use App\Services\A1TopupService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class A1PlanBillFormatTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 2], ['name' => 'User', 'slug' => 'user']);
    }

    public function test_fastag_bill_fetch_flattens_billdetails_directly_inside_data(): void
    {
        $user = User::create([
            'role_id' => 2,
            'name' => 'A1Plan Tester',
            'email' => 'a1_'.uniqid().'@zivopay.net',
            'mobile' => '98'.rand(10000000, 99999999),
            'referral_code' => User::generateReferralCode(),
            'status' => 'active',
        ]);

        Sanctum::actingAs($user);

        A1PlanCatalog::firstOrCreate(
            ['catalog_type' => 'operator', 'category' => 'fastag', 'operator_code' => 'INDF'],
            ['operator_name' => 'IndusInd Bank FASTag', 'is_active' => true]
        );

        Http::fake([
            'a1planapi.com/*' => Http::response([
                'ERROR' => '0',
                'STATUS' => '1',
                'BILLDEATILS' => [
                    'Name' => 'Shanu Kesharwani',
                    'DueAmount' => '1',
                    'DueDate' => '',
                    'BillNumber' => 'UP70HR0069',
                    'BillDate' => '',
                    'Balance' => '₹171.01',
                    'BillPeriod' => '',
                ],
                'ORDERID' => null,
                'MESSAGE' => 'Successfully fetch!!!',
            ], 200),
        ]);

        $response = $this->postJson('/api/recharge/a1plan/bills/fastag', [
            'operatorcode' => 'INDF',
            'vehicleno' => 'UP70HR0069',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Live A1 Plan API response fetched successfully.',
                'data' => [
                    'Name' => 'Shanu Kesharwani',
                    'DueAmount' => '1',
                    'DueDate' => '',
                    'BillNumber' => 'UP70HR0069',
                    'BillDate' => '',
                    'Balance' => '₹171.01',
                    'BillPeriod' => '',
                    'ORDERID' => null,
                    'MESSAGE' => 'Successfully fetch!!!',
                ],
            ]);

        $this->assertArrayNotHasKey('BILLDEATILS', $response->json('data'));
        $this->assertArrayNotHasKey('ERROR', $response->json('data'));
        $this->assertArrayNotHasKey('STATUS', $response->json('data'));
    }

    public function test_a1topup_service_uses_api_token_instead_of_username_and_password_when_configured(): void
    {
        config()->set('a1topup.token', 'test_token_abc_7e00');
        config()->set('a1topup.username', 'old_user');
        config()->set('a1topup.password', 'old_pass');

        Http::fake([
            'business.a1topup.com/*' => Http::response([
                'status' => 'Success',
                'txid' => 'TX12345',
                'opid' => 'OP12345',
            ], 200),
        ]);

        $service = app(A1TopupService::class);
        $result = $service->doRecharge('RCG-TEST01', 'RC', '9876543210', 10.0, '54');

        $this->assertEquals('Success', $result['status']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'token=test_token_abc_7e00')
                && ! str_contains($request->url(), 'username=')
                && ! str_contains($request->url(), 'pwd=');
        });
    }

    public function test_admin_recharges_defaults_to_success_and_shows_status_tabs_with_counts(): void
    {
        $admin = User::create([
            'role_id' => 1,
            'name' => 'Super Admin',
            'email' => 'adm_rcg_'.uniqid().'@zivopay.net',
            'mobile' => '98'.rand(10000000, 99999999),
            'referral_code' => User::generateReferralCode(),
            'status' => 'active',
        ]);

        $member = User::create([
            'role_id' => 2,
            'name' => 'Recharge Member',
            'email' => 'mem_rcg_'.uniqid().'@zivopay.net',
            'mobile' => '98'.rand(10000000, 99999999),
            'referral_code' => User::generateReferralCode(),
            'status' => 'active',
        ]);

        Http::fake([
            'business.a1topup.com/*' => Http::response(['status' => 'Success', 'balance' => '500.00'], 200),
        ]);

        Recharge::create([
            'user_id' => $member->id,
            'order_id' => 'RCG-SUC-'.rand(1000, 9999),
            'service_type' => 'mobile',
            'operator_code' => 'RC',
            'operator_name' => 'RELIANCE - JIO',
            'number' => '9876543210',
            'amount' => 10,
            'status' => 'success',
        ]);

        Recharge::create([
            'user_id' => $member->id,
            'order_id' => 'RCG-PND-'.rand(1000, 9999),
            'service_type' => 'mobile',
            'operator_code' => 'RC',
            'operator_name' => 'RELIANCE - JIO',
            'number' => '9876543211',
            'amount' => 20,
            'status' => 'pending',
        ]);

        $res = $this->actingAs($admin)
            ->withSession(['admin_user_id' => $admin->id])
            ->get(route('admin.recharges.index'));

        $res->assertOk();
        $res->assertViewHas('activeStatus', 'success');
        $res->assertSee('Success');
        $res->assertSee('Pending');
        $res->assertSee('Refunded');
        $res->assertSee('Failed');
    }
}
