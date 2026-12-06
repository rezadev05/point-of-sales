<?php

namespace Tests\Feature\Loyalty;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\LoyaltyPointHistory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LoyaltyService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerVoucherMemberScopeTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
    }

    private function admin(): User
    {
        $admin = User::query()->where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();

        return $admin;
    }

    private function createCustomer(bool $isMember): Customer
    {
        self::$seq++;

        return Customer::create([
            'name' => ($isMember ? 'Member ' : 'Non Member ').self::$seq,
            'no_telp' => '628777001'.str_pad((string) self::$seq, 3, '0', STR_PAD_LEFT),
            'address' => 'Jl. Voucher',
            'is_loyalty_member' => $isMember,
            'member_code' => $isMember ? 'MEM-SCOPE-'.self::$seq : null,
            'loyalty_points' => 0,
        ]);
    }

    private function voucherPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Voucher Scope',
            'discount_type' => CustomerVoucher::TYPE_FIXED_AMOUNT,
            'discount_value' => 10000,
            'minimum_order' => 0,
            'is_active' => true,
        ], $overrides);
    }

    private function createVoucher(array $overrides = []): CustomerVoucher
    {
        self::$seq++;

        return CustomerVoucher::create(array_merge([
            'code' => 'VCR-SCOPE-'.self::$seq,
            'name' => 'Voucher Scope '.self::$seq,
            'discount_type' => CustomerVoucher::TYPE_FIXED_AMOUNT,
            'discount_value' => 10000,
            'minimum_order' => 0,
            'is_active' => true,
        ], $overrides));
    }

    private function makeTransaction(Customer $customer, string $voucherCode): Transaction
    {
        return Transaction::create([
            'cashier_id' => User::factory()->create()->id,
            'invoice' => 'INV-'.Str::upper(Str::random(8)),
            'customer_id' => $customer->id,
            'customer_voucher_code' => $voucherCode,
            'customer_voucher_discount' => 10000,
            'discount' => 0,
            'grand_total' => 50000,
            'cash' => 50000,
            'change' => 0,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'tax_rate' => 0,
            'tax_total' => 0,
        ]);
    }

    public function test_admin_can_create_specific_and_any_member_vouchers(): void
    {
        $member = $this->createCustomer(true);

        $this->actingAs($this->admin())
            ->post(route('customer-vouchers.store'), $this->voucherPayload([
                'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
                'customer_id' => $member->id,
                'code' => 'VCR-LOCKED',
            ]))
            ->assertRedirect(route('customer-vouchers.index'));

        $this->assertDatabaseHas('customer_vouchers', [
            'code' => 'VCR-LOCKED',
            'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
            'customer_id' => $member->id,
        ]);

        $this->actingAs($this->admin())
            ->post(route('customer-vouchers.store'), $this->voucherPayload([
                'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
                'customer_id' => '',
                'code' => 'VCR-ANY',
            ]))
            ->assertRedirect(route('customer-vouchers.index'));

        $this->assertDatabaseHas('customer_vouchers', [
            'code' => 'VCR-ANY',
            'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
            'customer_id' => null,
        ]);
    }

    public function test_api_create_defaults_to_specific_and_supports_any_member(): void
    {
        $member = $this->createCustomer(true);
        Sanctum::actingAs($this->admin(), ['*']);

        // API lama tanpa member_scope: default terkunci satu member.
        $this->postJson('/api/v1/customer-vouchers', $this->voucherPayload([
            'customer_id' => $member->id,
            'code' => 'VCR-API-OLD',
        ]))->assertCreated()
            ->assertJsonPath('data.member_scope', CustomerVoucher::SCOPE_SPECIFIC_MEMBER)
            ->assertJsonPath('data.customer_id', $member->id);

        $this->postJson('/api/v1/customer-vouchers', $this->voucherPayload([
            'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
            'code' => 'VCR-API-ANY',
        ]))->assertCreated()
            ->assertJsonPath('data.member_scope', CustomerVoucher::SCOPE_ANY_MEMBER)
            ->assertJsonPath('data.customer_id', null);

        $this->getJson('/api/v1/customer-vouchers/create')
            ->assertOk()
            ->assertJsonPath('data.member_scopes.0.value', CustomerVoucher::SCOPE_SPECIFIC_MEMBER)
            ->assertJsonPath('data.member_scopes.1.value', CustomerVoucher::SCOPE_ANY_MEMBER);
    }

    public function test_conditional_validation_for_member_scope(): void
    {
        $member = $this->createCustomer(true);
        Sanctum::actingAs($this->admin(), ['*']);

        // Terkunci tanpa pelanggan gagal.
        $this->postJson('/api/v1/customer-vouchers', $this->voucherPayload([
            'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
            'code' => 'VCR-NO-CUSTOMER',
        ]))->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        // Default (tanpa member_scope) juga wajib pelanggan.
        $this->postJson('/api/v1/customer-vouchers', $this->voucherPayload([
            'code' => 'VCR-DEFAULT-NO-CUSTOMER',
        ]))->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        // Semua member dengan pelanggan terisi gagal (ambigu).
        $this->postJson('/api/v1/customer-vouchers', $this->voucherPayload([
            'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
            'customer_id' => $member->id,
            'code' => 'VCR-ANY-WITH-CUSTOMER',
        ]))->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        // Cakupan tidak valid gagal.
        $this->postJson('/api/v1/customer-vouchers', $this->voucherPayload([
            'member_scope' => 'semua_orang',
            'customer_id' => $member->id,
            'code' => 'VCR-BAD-SCOPE',
        ]))->assertUnprocessable()->assertJsonValidationErrors('member_scope');

        $this->assertDatabaseCount('customer_vouchers', 0);
    }

    public function test_eligible_vouchers_respect_member_scope(): void
    {
        $memberA = $this->createCustomer(true);
        $memberB = $this->createCustomer(true);
        $nonMember = $this->createCustomer(false);

        $lockedA = $this->createVoucher([
            'customer_id' => $memberA->id,
            'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
        ]);
        $lockedNonMember = $this->createVoucher([
            'customer_id' => $nonMember->id,
            'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
        ]);
        $any = $this->createVoucher([
            'customer_id' => null,
            'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
        ]);

        $service = app(LoyaltyService::class);
        $codes = fn (Customer $customer) => $service
            ->eligibleVouchersForCustomer($customer, 100000)
            ->pluck('code')
            ->all();

        $this->assertEqualsCanonicalizing([$lockedA->code, $any->code], $codes($memberA));
        $this->assertSame([$any->code], $codes($memberB));
        // Non-member: voucher terkunci miliknya tetap (perilaku lama),
        // voucher any_member tidak pernah tampil.
        $this->assertSame([$lockedNonMember->code], $codes($nonMember));

        $serialized = $service->serializeVoucher($any);
        $this->assertSame(CustomerVoucher::SCOPE_ANY_MEMBER, $serialized['member_scope']);
        $this->assertNull($serialized['customer_id']);
    }

    public function test_validate_voucher_respect_member_scope(): void
    {
        $memberA = $this->createCustomer(true);
        $memberB = $this->createCustomer(true);
        $nonMember = $this->createCustomer(false);

        $locked = $this->createVoucher([
            'customer_id' => $memberA->id,
            'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
        ]);
        $any = $this->createVoucher([
            'customer_id' => null,
            'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
        ]);

        $service = app(LoyaltyService::class);

        $this->assertNotNull($service->validateVoucher($memberA, $locked, 100000));
        $this->assertNull($service->validateVoucher($memberB, $locked, 100000));
        $this->assertNull($service->validateVoucher($nonMember, $locked, 100000));

        $this->assertNotNull($service->validateVoucher($memberA, $any, 100000));
        $this->assertNotNull($service->validateVoucher($memberB, $any, 100000));
        $this->assertNull($service->validateVoucher($nonMember, $any, 100000));
    }

    public function test_any_member_voucher_is_single_use_globally(): void
    {
        $memberA = $this->createCustomer(true);
        $memberB = $this->createCustomer(true);
        $any = $this->createVoucher([
            'customer_id' => null,
            'member_scope' => CustomerVoucher::SCOPE_ANY_MEMBER,
            'code' => 'VCR-ANY-ONCE',
        ]);

        $service = app(LoyaltyService::class);
        $transactionA = $this->makeTransaction($memberA, 'VCR-ANY-ONCE');
        $service->finalizeTransaction($transactionA, $memberA, ['voucher' => $any]);

        $any->refresh();
        $this->assertTrue($any->is_used);
        $this->assertSame($transactionA->id, $any->used_transaction_id);
        $this->assertDatabaseHas('loyalty_point_histories', [
            'customer_id' => $memberA->id,
            'transaction_id' => $transactionA->id,
            'type' => LoyaltyPointHistory::TYPE_VOUCHER,
        ]);

        // Member lain sudah tidak eligible/valid, dan finalize gagal
        // karena voucher sudah terpakai (klaim atomik sekali pakai).
        $this->assertNull($service->validateVoucher($memberB, $any->fresh(), 100000));
        $this->assertNotContains(
            'VCR-ANY-ONCE',
            $service->eligibleVouchersForCustomer($memberB, 100000)->pluck('code')->all()
        );

        $transactionB = $this->makeTransaction($memberB, 'VCR-ANY-ONCE');
        try {
            $service->finalizeTransaction($transactionB, $memberB, ['voucher' => $any]);
            $this->fail('Expected ValidationException for already used any_member voucher.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('voucher_code', $e->errors());
        }

        $this->assertSame($transactionA->id, $any->fresh()->used_transaction_id);
    }

    public function test_specific_voucher_finalize_only_for_owner(): void
    {
        $memberA = $this->createCustomer(true);
        $memberB = $this->createCustomer(true);
        $locked = $this->createVoucher([
            'customer_id' => $memberA->id,
            'member_scope' => CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
            'code' => 'VCR-LOCKED-ONCE',
        ]);

        $service = app(LoyaltyService::class);

        // Member lain tidak bisa mengklaim voucher terkunci milik A.
        $transactionB = $this->makeTransaction($memberB, 'VCR-LOCKED-ONCE');
        $service->finalizeTransaction($transactionB, $memberB, ['voucher' => $locked]);
        $this->assertFalse($locked->fresh()->is_used);

        $transactionA = $this->makeTransaction($memberA, 'VCR-LOCKED-ONCE');
        $service->finalizeTransaction($transactionA, $memberA, ['voucher' => $locked]);
        $locked->refresh();
        $this->assertTrue($locked->is_used);
        $this->assertSame($transactionA->id, $locked->used_transaction_id);
    }

    public function test_legacy_voucher_defaults_to_specific_member(): void
    {
        $member = $this->createCustomer(true);

        // Dibuat tanpa member_scope (seperti data/seeder lama).
        $voucher = $this->createVoucher(['customer_id' => $member->id]);

        $this->assertSame(
            CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
            $voucher->fresh()->member_scope
        );
        $this->assertTrue($voucher->isSpecificMember());
        $this->assertFalse($voucher->isAnyMember());
    }
}
