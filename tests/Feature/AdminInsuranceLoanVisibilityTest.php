<?php

namespace Tests\Feature;

use App\Models\InsuranceCategory;
use App\Models\InsuranceCompany;
use App\Models\InsuranceProduct;
use App\Models\LoanCategory;
use App\Models\ProductType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminInsuranceLoanVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin', 'slug' => 'admin']);
        Role::firstOrCreate(['id' => 2], ['name' => 'User', 'slug' => 'user']);
    }

    public function test_api_submitted_insurance_and_loan_appear_in_admin_panels(): void
    {
        Storage::fake('local');

        $admin = User::create([
            'role_id' => 1,
            'name' => 'Super Admin',
            'email' => 'adm_vis_'.uniqid().'@zivopay.net',
            'mobile' => '98'.rand(10000000, 99999999),
            'referral_code' => User::generateReferralCode(),
            'status' => 'active',
            'password' => Hash::make('password123'),
        ]);

        $member = User::create([
            'role_id' => 2,
            'name' => 'API Applicant',
            'email' => 'mem_vis_'.uniqid().'@zivopay.net',
            'mobile' => '98'.rand(10000000, 99999999),
            'referral_code' => User::generateReferralCode(),
            'status' => 'active',
            'password' => Hash::make('password123'),
        ]);

        Sanctum::actingAs($member);

        // 1. Submit General Insurance via API
        $insCat = InsuranceCategory::firstOrCreate(
            ['slug' => 'general-insurance-test'],
            ['name' => 'General Insurance Test', 'is_active' => true]
        );
        $insComp = InsuranceCompany::firstOrCreate(
            ['slug' => 'icici-lombard-test'],
            ['insurance_category_id' => $insCat->id, 'name' => 'ICICI Lombard Test', 'is_active' => 'yes']
        );
        $insProd = InsuranceProduct::firstOrCreate(
            ['slug' => 'motor-insurance-test'],
            ['insurance_category_id' => $insCat->id, 'insurance_company_id' => $insComp->id, 'name' => 'Motor Insurance Test', 'is_active' => 'yes']
        );
        $prodType = ProductType::firstOrCreate(
            ['slug' => 'private-car-test'],
            [
                'insurance_category_id' => $insCat->id,
                'insurance_company_id' => $insComp->id,
                'insurance_product_id' => $insProd->id,
                'name' => 'Private Car Test',
                'is_active' => 'yes',
            ]
        );

        $insRes = $this->postJson('/api/insurance/application-submission', [
            'category_id' => $insCat->id,
            'company_id' => $insComp->id,
            'product_id' => $insProd->id,
            'product_type_id' => $prodType->id,
            'full_name' => 'Rakesh Insurance Test',
            'guardian_name' => 'Mahesh Test',
            'date_of_birth' => '1990-05-15',
            'gender' => 'male',
            'mobile' => '9876543210',
            'email' => 'rakesh@test.com',
            'address' => '101 MG Road',
            'district' => 'Lucknow',
            'state' => 'UP',
            'pin_code' => '226001',
            'declaration_accepted' => true,
            'requirements' => [
                'coverage_amount' => 500000,
                'policy_tenure_years' => 1,
            ],
            'preferences' => [
                'has_existing_policy' => false,
            ],
            'specifics' => [
                'product_type_id' => $prodType->id,
                'registration_number' => 'UP32AB1234',
                'registration_year' => '2022',
                'brand' => 'Maruti',
                'model' => 'Swift',
            ],
            'documents' => [
                'aadhaar' => UploadedFile::fake()->image('aadhaar.jpg'),
                'pan' => UploadedFile::fake()->image('pan.jpg'),
                'photo' => UploadedFile::fake()->image('photo.jpg'),
            ],
        ]);

        $insRes->assertStatus(201);
        $insAppNo = $insRes->json('data.application_number');
        $insAppId = $insRes->json('data.id');
        $this->assertNotEmpty($insAppNo);

        // Verify User can fetch their own Insurance applications & detail via API
        $this->postJson('/api/insurance/my-applications')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['application_number' => $insAppNo]);

        $this->postJson('/api/insurance/application-detail', ['application_id' => $insAppId])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.application_number', $insAppNo);

        // 2. Submit Loan via API
        $loanCat = LoanCategory::firstOrCreate(
            ['slug' => 'personal-loan-test'],
            ['name' => 'Personal Loan Test', 'is_active' => true, 'minimum_amount' => 10000, 'maximum_amount' => 500000, 'maximum_tenure_years' => 5]
        );

        $loanRes = $this->postJson('/api/loans/application-submission', [
            'category_id' => $loanCat->id,
            'applicant_name' => 'Vikram Loan Test',
            'date_of_birth' => '1991-06-20',
            'mobile' => '9876543211',
            'email' => 'vikram@test.com',
            'address' => '202 Gomti Nagar',
            'city' => 'Lucknow',
            'state' => 'UP',
            'pin_code' => '226010',
            'pan_number' => 'ABCDE1234F',
            'aadhaar_number' => '123456789012',
            'employment_type' => 'salaried',
            'monthly_income' => 60000,
            'employer_name' => 'Tech Pvt Ltd',
            'preferred_lender' => 'SBI',
            'loan_amount' => 150000,
            'tenure_years' => 3,
            'declaration_accepted' => true,
            'documents' => [
                'pan' => UploadedFile::fake()->image('pan.jpg'),
                'aadhaar' => UploadedFile::fake()->image('aadhaar.jpg'),
                'income_proof' => UploadedFile::fake()->image('income.jpg'),
                'photo' => UploadedFile::fake()->image('photo.jpg'),
            ],
        ]);

        $loanRes->assertStatus(201);
        $loanAppNo = $loanRes->json('data.application_number');
        $this->assertNotEmpty($loanAppNo);

        // 3. Verify Admin can see both in Insurance & Loan Admin panels
        $this->actingAs($admin)
            ->withSession(['admin_user_id' => $admin->id])
            ->get(route('admin.insurance.applications.index'))
            ->assertOk()
            ->assertSee($insAppNo)
            ->assertSee('Rakesh Insurance Test');

        $this->actingAs($admin)
            ->withSession(['admin_user_id' => $admin->id])
            ->get(route('admin.loan.applications.index'))
            ->assertOk()
            ->assertSee($loanAppNo)
            ->assertSee('Vikram Loan Test');

        $this->actingAs($admin)
            ->withSession(['admin_user_id' => $admin->id])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('INSURANCE APPLICATIONS')
            ->assertSee('LOAN APPLICATIONS');
    }
}
