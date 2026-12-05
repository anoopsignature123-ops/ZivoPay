<?php

namespace Tests\Feature\Api;

use App\Models\A1PlanCatalog;
use App\Models\Role;
use App\Models\User;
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
}
