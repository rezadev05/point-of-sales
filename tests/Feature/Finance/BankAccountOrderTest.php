<?php

namespace Tests\Feature\Finance;

use App\Models\BankAccount;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankAccountOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var BankAccount[] */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();

        foreach (['BCA', 'Mandiri', 'BRI'] as $index => $bankName) {
            $this->accounts[] = BankAccount::create([
                'bank_name' => $bankName,
                'account_number' => '100'.$index,
                'account_name' => 'Toko',
                'is_active' => true,
                'sort_order' => $index,
            ]);
        }
    }

    private function ids(): array
    {
        return array_map(fn (BankAccount $account) => $account->id, $this->accounts);
    }

    private function storedOrder(): array
    {
        return BankAccount::ordered()->whereIn('id', $this->ids())
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_web_reorder_saves_in_one_request_with_password_confirmation(): void
    {
        $reversed = array_reverse($this->ids());

        // Tanpa sesi confirm password sebelumnya: urutan + password dikirim
        // sekali dari dialog, tidak ada redirect yang membuang payload.
        $this->actingAs($this->admin)
            ->postJson(route('settings.bank-accounts.order'), [
                'order' => $reversed,
                'current_password' => 'password',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame($reversed, $this->storedOrder());
        foreach ($reversed as $index => $id) {
            $this->assertSame($index, (int) BankAccount::findOrFail($id)->sort_order);
        }
    }

    public function test_web_reorder_rejects_wrong_or_missing_password(): void
    {
        $reversed = array_reverse($this->ids());

        $this->actingAs($this->admin)
            ->postJson(route('settings.bank-accounts.order'), [
                'order' => $reversed,
                'current_password' => 'password-salah',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->actingAs($this->admin)
            ->postJson(route('settings.bank-accounts.order'), [
                'order' => $reversed,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertSame($this->ids(), $this->storedOrder());
    }

    public function test_web_reorder_rejects_incomplete_duplicate_and_foreign_ids(): void
    {
        // Outlet aktif super-admin adalah outlet aktif pertama menurut kode,
        // jadi pin outlet aktif di AAA dan rekening asing di outlet LAIN.
        Outlet::create([
            'code' => 'AAA',
            'name' => 'Outlet Aktif',
            'is_active' => true,
        ]);
        $outlet = Outlet::create([
            'code' => 'LAIN',
            'name' => 'Outlet Lain',
            'is_active' => true,
        ]);
        $foreign = BankAccount::create([
            'bank_name' => 'Bank Outlet Lain',
            'account_number' => '999',
            'account_name' => 'Lain',
            'is_active' => true,
            'outlet_id' => $outlet->id,
            'sort_order' => 0,
        ]);

        $payloads = [
            // Tidak lengkap.
            [$this->accounts[1]->id, $this->accounts[0]->id],
            // Duplikat.
            [$this->accounts[0]->id, $this->accounts[0]->id, $this->accounts[1]->id],
            // Id rekening outlet lain.
            [$foreign->id, $this->accounts[0]->id, $this->accounts[1]->id, $this->accounts[2]->id],
        ];

        foreach ($payloads as $order) {
            $response = $this->actingAs($this->admin)
                ->postJson(route('settings.bank-accounts.order'), [
                    'order' => $order,
                    'current_password' => 'password',
                ])
                ->assertStatus(422);

            $errorKeys = array_keys($response->json('errors') ?? []);
            $this->assertNotEmpty(array_filter(
                $errorKeys,
                fn (string $key) => str_starts_with($key, 'order'),
            ));
        }

        $this->assertSame($this->ids(), $this->storedOrder());
    }

    public function test_web_reorder_requires_payment_settings_update_permission(): void
    {
        $cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $cashier->markEmailAsVerified();

        $this->actingAs($cashier)
            ->postJson(route('settings.bank-accounts.order'), [
                'order' => array_reverse($this->ids()),
                'current_password' => 'password',
            ])
            ->assertForbidden();

        $this->assertSame($this->ids(), $this->storedOrder());
    }
}
