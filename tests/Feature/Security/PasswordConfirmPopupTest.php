<?php

namespace Tests\Feature\Security;

use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Semua aksi web sensitif memakai popup konfirmasi password di halaman
 * yang sama (current_password dikirim bersama aksi), bukan redirect ke
 * halaman confirm password. Password benar membuka sesi konfirmasi
 * 30 menit.
 */
class PasswordConfirmPopupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
    }

    /** Sesi konfirmasi kedaluwarsa: popup harus muncul lagi. */
    private function expired(): static
    {
        return $this->withSession([
            'auth.password_confirmed_at' => now()->subMinutes(31)->getTimestamp(),
        ]);
    }

    public function test_roles_store_update_destroy_require_popup_password(): void
    {
        $payload = ['name' => 'kasir-baru', 'selectedPermission' => []];

        $this->expired()->actingAs($this->admin)
            ->post(route('roles.store'), [...$payload, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('roles', ['name' => 'kasir-baru']);

        $this->expired()->actingAs($this->admin)
            ->post(route('roles.store'), [...$payload, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $role = Role::where('name', 'kasir-baru')->firstOrFail();

        $this->expired()->actingAs($this->admin)
            ->put(route('roles.update', $role), ['name' => 'kasir-ubah', 'selectedPermission' => [], 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('kasir-baru', $role->fresh()->name);

        $this->expired()->actingAs($this->admin)
            ->put(route('roles.update', $role), ['name' => 'kasir-ubah', 'selectedPermission' => [], 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('kasir-ubah', $role->fresh()->name);

        $this->expired()->actingAs($this->admin)
            ->delete(route('roles.destroy', $role), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('roles', ['id' => $role->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('roles.destroy', $role), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('roles.store'), [...$payload, 'current_password' => 'password'])
            ->assertForbidden();
    }

    public function test_users_store_update_destroy_require_popup_password(): void
    {
        $payload = [
            'name' => 'Pengguna Baru',
            'email' => 'baru@example.test',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'selectedRoles' => ['cashier'],
        ];

        $this->expired()->actingAs($this->admin)
            ->post(route('users.store'), [...$payload, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.test']);

        $this->expired()->actingAs($this->admin)
            ->post(route('users.store'), [...$payload, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $user = User::where('email', 'baru@example.test')->firstOrFail();

        $update = [
            'name' => 'Pengguna Ubah',
            'email' => 'baru@example.test',
            'selectedRoles' => ['cashier'],
        ];

        $this->expired()->actingAs($this->admin)
            ->put(route('users.update', $user), [...$update, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('Pengguna Baru', $user->fresh()->name);

        $this->expired()->actingAs($this->admin)
            ->put(route('users.update', $user), [...$update, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Pengguna Ubah', $user->fresh()->name);

        $this->expired()->actingAs($this->admin)
            ->delete(route('users.destroy', $user->id), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('users.destroy', $user->id), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('users.store'), [...$payload, 'current_password' => 'password'])
            ->assertForbidden();
    }

    public function test_bank_accounts_store_update_toggle_destroy_require_popup_password(): void
    {
        $payload = [
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko',
            'is_active' => true,
        ];

        $this->expired()->actingAs($this->admin)
            ->post(route('settings.bank-accounts.store'), [...$payload, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('bank_accounts', ['account_number' => '1234567890']);

        $this->expired()->actingAs($this->admin)
            ->post(route('settings.bank-accounts.store'), [...$payload, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $account = BankAccount::where('account_number', '1234567890')->firstOrFail();

        $this->expired()->actingAs($this->admin)
            ->put(route('settings.bank-accounts.update', $account), [...$payload, 'account_name' => 'Toko Ubah', 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('Toko', $account->fresh()->account_name);

        $this->expired()->actingAs($this->admin)
            ->put(route('settings.bank-accounts.update', $account), [...$payload, 'account_name' => 'Toko Ubah', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Toko Ubah', $account->fresh()->account_name);

        $this->expired()->actingAs($this->admin)
            ->patch(route('settings.bank-accounts.toggle', $account), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertTrue((bool) $account->fresh()->is_active);

        $this->expired()->actingAs($this->admin)
            ->patch(route('settings.bank-accounts.toggle', $account), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertFalse((bool) $account->fresh()->is_active);

        $this->expired()->actingAs($this->admin)
            ->delete(route('settings.bank-accounts.destroy', $account), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('bank_accounts', ['id' => $account->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('settings.bank-accounts.destroy', $account), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('bank_accounts', ['id' => $account->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('settings.bank-accounts.store'), [...$payload, 'current_password' => 'password'])
            ->assertForbidden();
    }

    public function test_price_lists_and_items_require_popup_password(): void
    {
        $payload = ['name' => 'Harga Member', 'slug' => 'harga-member', 'customer_scope' => 'member'];

        $this->expired()->actingAs($this->admin)
            ->post(route('price-lists.store'), [...$payload, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('price_lists', ['slug' => 'harga-member']);

        $this->expired()->actingAs($this->admin)
            ->post(route('price-lists.store'), [...$payload, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $priceList = PriceList::where('slug', 'harga-member')->firstOrFail();

        $this->expired()->actingAs($this->admin)
            ->put(route('price-lists.update', $priceList), [...$payload, 'name' => 'Harga Member Ubah', 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('Harga Member', $priceList->fresh()->name);

        $this->expired()->actingAs($this->admin)
            ->put(route('price-lists.update', $priceList), [...$payload, 'name' => 'Harga Member Ubah', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Harga Member Ubah', $priceList->fresh()->name);

        $category = Category::create([
            'name' => 'Kategori Uji',
            'image' => 'category.png',
            'description' => 'Kategori',
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'image' => 'product.png',
            'barcode' => 'BC-POPUP',
            'sku' => 'SKU-POPUP',
            'title' => 'Produk Uji',
            'description' => 'Produk',
            'buy_price' => 1000,
            'sell_price' => 2000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);

        $this->expired()->actingAs($this->admin)
            ->post(route('price-lists.items.update', $priceList), ['product_id' => $product->id, 'price' => 1500, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('price_list_items', ['price_list_id' => $priceList->id, 'product_id' => $product->id]);

        $this->expired()->actingAs($this->admin)
            ->post(route('price-lists.items.update', $priceList), ['product_id' => $product->id, 'price' => 1500, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('price_list_items', ['price_list_id' => $priceList->id, 'product_id' => $product->id, 'price' => 1500]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('price-lists.items.destroy', [$priceList, $product->id]), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('price_list_items', ['price_list_id' => $priceList->id, 'product_id' => $product->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('price-lists.items.destroy', [$priceList, $product->id]), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('price_list_items', ['price_list_id' => $priceList->id, 'product_id' => $product->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('price-lists.destroy', $priceList), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('price_lists', ['id' => $priceList->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('price-lists.destroy', $priceList), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('price_lists', ['id' => $priceList->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('price-lists.store'), [...$payload, 'current_password' => 'password'])
            ->assertForbidden();
    }

    public function test_outlets_store_update_destroy_require_popup_password(): void
    {
        $payload = [
            'name' => 'Malabar',
            'code' => 'MAL',
            'warehouse_name' => 'Gudang Malabar',
            'warehouse_code' => 'WH-MAL',
            'is_sales_enabled' => true,
        ];

        $this->expired()->actingAs($this->admin)
            ->post(route('settings.outlets.store'), [...$payload, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('outlets', ['code' => 'MAL']);

        $this->expired()->actingAs($this->admin)
            ->post(route('settings.outlets.store'), [...$payload, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $outlet = Outlet::where('code', 'MAL')->firstOrFail();

        $update = ['name' => 'Malabar Ubah', 'code' => 'MAL', 'is_active' => true, 'is_sales_enabled' => true];

        $this->expired()->actingAs($this->admin)
            ->put(route('settings.outlets.update', $outlet), [...$update, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('Malabar', $outlet->fresh()->name);

        $this->expired()->actingAs($this->admin)
            ->put(route('settings.outlets.update', $outlet), [...$update, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Malabar Ubah', $outlet->fresh()->name);

        // Outlet baru tanpa riwayat operasional bisa dihapus.
        $this->expired()->actingAs($this->admin)
            ->delete(route('settings.outlets.destroy', $outlet), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('outlets', ['id' => $outlet->id]);

        $this->expired()->actingAs($this->admin)
            ->delete(route('settings.outlets.destroy', $outlet), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('outlets', ['id' => $outlet->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('settings.outlets.store'), [...$payload, 'current_password' => 'password'])
            ->assertForbidden();
    }

    public function test_confirm_payment_and_force_close_require_popup_password(): void
    {
        $account = BankAccount::create([
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko',
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $transaction = Transaction::create([
            'cashier_id' => $this->admin->id,
            'invoice' => 'TRX-POPUP-1',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 50000,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'pending',
            'bank_account_id' => $account->id,
        ]);

        $this->expired()->actingAs($this->admin)
            ->from(route('transactions.history'))
            ->patch(route('transactions.confirm-payment', $transaction), ['current_password' => 'salah'])
            ->assertRedirect(route('transactions.history'))
            ->assertSessionHasErrors('current_password');
        $this->assertSame('pending', $transaction->fresh()->payment_status->value);

        $this->expired()->actingAs($this->admin)
            ->from(route('transactions.history'))
            ->patch(route('transactions.confirm-payment', $transaction), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('paid', $transaction->fresh()->payment_status->value);

        $cashier = User::factory()->create();
        $shift = CashierShift::create([
            'user_id' => $cashier->id,
            'opened_by' => $cashier->id,
            'opened_at' => now(),
            'opening_cash' => 80000,
            'expected_cash' => 80000,
            'status' => CashierShift::STATUS_OPEN,
        ]);

        $this->expired()->actingAs($this->admin)
            ->from(route('cashier-shifts.show', $shift))
            ->post(route('cashier-shifts.close', $shift), ['actual_cash' => 80000, 'current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame(CashierShift::STATUS_OPEN, $shift->fresh()->status->value);

        $this->expired()->actingAs($this->admin)
            ->post(route('cashier-shifts.close', $shift), ['actual_cash' => 80000, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame(CashierShift::STATUS_FORCE_CLOSED, $shift->fresh()->status->value);

        // Shift sendiri tetap bisa ditutup tanpa password.
        $ownShift = CashierShift::create([
            'user_id' => $this->admin->id,
            'opened_by' => $this->admin->id,
            'opened_at' => now(),
            'opening_cash' => 50000,
            'expected_cash' => 50000,
            'status' => CashierShift::STATUS_OPEN,
        ]);

        $this->expired()->actingAs($this->admin)
            ->post(route('cashier-shifts.close', $ownShift), ['actual_cash' => 50000])
            ->assertSessionHasNoErrors();
        $this->assertSame(CashierShift::STATUS_CLOSED, $ownShift->fresh()->status->value);
    }

    public function test_password_confirmation_session_lasts_thirty_minutes(): void
    {
        $accounts = collect(['BCA', 'Mandiri'])->map(fn ($name, $index) => BankAccount::create([
            'bank_name' => $name,
            'account_number' => '200'.$index,
            'account_name' => 'Toko',
            'is_active' => true,
            'sort_order' => $index,
        ]));
        $reversed = $accounts->pluck('id')->reverse()->values()->all();

        // Aksi pertama dengan password benar membuka sesi 30 menit.
        $this->expired()->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'cash',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $confirmedAt = (int) session('auth.password_confirmed_at');
        $this->assertGreaterThan(now()->subMinute()->getTimestamp(), $confirmedAt);

        // Aksi kedua (urutan rekening) tanpa password dalam 30 menit
        // langsung berhasil.
        $this->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->actingAs($this->admin)
            ->postJson(route('settings.bank-accounts.order'), ['order' => $reversed])
            ->assertOk()
            ->assertJson(['success' => true]);
        $this->assertSame(
            $reversed,
            BankAccount::ordered()->whereIn('id', $reversed)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        // Setelah lewat 30 menit aksi tanpa password ditolak lagi.
        $this->travel(31)->minutes();

        $account = $accounts->first();
        $this->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->actingAs($this->admin)
            ->patch(route('settings.bank-accounts.toggle', $account))
            ->assertSessionHasErrors('current_password');
        $this->assertTrue((bool) $account->fresh()->is_active);

        // Password salah tidak memperpanjang sesi.
        $this->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->actingAs($this->admin)
            ->patch(route('settings.bank-accounts.toggle', $account), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame($confirmedAt, (int) session('auth.password_confirmed_at'));
        $this->assertTrue((bool) $account->fresh()->is_active);

        // Password benar lagi: aksi jalan dan sesi diperbarui.
        $this->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->actingAs($this->admin)
            ->patch(route('settings.bank-accounts.toggle', $account), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertFalse((bool) $account->fresh()->is_active);
        $this->assertGreaterThan($confirmedAt, (int) session('auth.password_confirmed_at'));
    }
}
