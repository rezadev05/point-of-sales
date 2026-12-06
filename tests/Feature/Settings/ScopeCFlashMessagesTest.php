<?php

namespace Tests\Feature\Settings;

use App\Models\BankAccount;
use App\Models\Supplier;
use App\Models\TransactionField;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Poin 7, 8, 15: setiap aksi rekening bank, kolom transaksi, dan
 * supplier memberi info berhasil/gagal (flash sukses/error yang
 * sampai ke halaman sebagai prop `flash`, atau error validasi).
 */
class ScopeCFlashMessagesTest extends TestCase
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

    public function test_bank_account_actions_flash_success_and_validation_errors(): void
    {
        $payload = [
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko',
            'is_active' => true,
            'current_password' => 'password',
        ];

        $this->actingAs($this->admin)
            ->post(route('settings.bank-accounts.store'), $payload)
            ->assertRedirect(route('settings.bank-accounts.index'))
            ->assertSessionHas('success', 'Rekening bank berhasil ditambahkan.');

        $account = BankAccount::where('account_number', '1234567890')->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('settings.bank-accounts.update', $account), [
                ...$payload,
                'account_name' => 'Toko Baru',
            ])
            ->assertRedirect(route('settings.bank-accounts.index'))
            ->assertSessionHas('success', 'Rekening bank berhasil diupdate.');

        $this->actingAs($this->admin)
            ->patch(route('settings.bank-accounts.toggle', $account), [
                'current_password' => 'password',
            ])
            ->assertRedirect(route('settings.bank-accounts.index'))
            ->assertSessionHas('success', 'Rekening BCA berhasil dinonaktifkan.');

        // Validasi + password salah: error, bukan sukses diam-diam.
        $this->actingAs($this->admin)
            ->post(route('settings.bank-accounts.store'), [
                'current_password' => 'salah',
            ])
            ->assertSessionHasErrors(['bank_name', 'account_number', 'account_name', 'current_password']);

        $this->actingAs($this->admin)
            ->delete(route('settings.bank-accounts.destroy', $account), [
                'current_password' => 'password',
            ])
            ->assertRedirect(route('settings.bank-accounts.index'))
            ->assertSessionHas('success', 'Rekening bank berhasil dihapus.');

        // Flash sampai ke halaman index sebagai prop untuk toast.
        $this->actingAs($this->admin)
            ->withSession(['error' => 'Rekening bank tidak bisa dihapus karena sudah digunakan di transaksi.'])
            ->get(route('settings.bank-accounts.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Settings/BankAccounts')
                ->where('flash.error', 'Rekening bank tidak bisa dihapus karena sudah digunakan di transaksi.'));
    }

    public function test_transaction_field_actions_flash_success_error_and_validation(): void
    {
        $this->actingAs($this->admin)
            ->post(route('settings.transaction-fields.store'), [
                'name' => 'Biaya Layanan',
                'type' => 'add',
                'value_mode' => 'both',
                'is_visible' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Kolom transaksi berhasil ditambahkan.');

        $field = TransactionField::where('name', 'Biaya Layanan')->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('settings.transaction-fields.update', $field), [
                'name' => 'Service Charge',
                'type' => 'add',
                'value_mode' => 'nominal',
                'is_visible' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Kolom transaksi berhasil diperbarui.');

        $this->actingAs($this->admin)
            ->post(route('settings.transaction-fields.reorder', $field), [
                'direction' => 'up',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Kolom transaksi berhasil dipindahkan ke atas.');

        $this->actingAs($this->admin)
            ->post(route('settings.transaction-fields.reorder', $field), [
                'direction' => 'down',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Kolom transaksi berhasil dipindahkan ke bawah.');

        // Kolom pertama tidak bisa naik lagi: flash error, bukan sukses.
        $first = TransactionField::ordered()->firstOrFail();
        $this->actingAs($this->admin)
            ->post(route('settings.transaction-fields.reorder', $first), [
                'direction' => 'up',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Kolom transaksi tidak dapat dipindahkan ke atas.');

        $this->actingAs($this->admin)
            ->post(route('settings.transaction-fields.store'), [])
            ->assertSessionHasErrors(['name', 'type', 'value_mode']);

        $this->actingAs($this->admin)
            ->delete(route('settings.transaction-fields.destroy', $field))
            ->assertRedirect()
            ->assertSessionHas('success', 'Kolom transaksi berhasil dihapus.');

        $this->actingAs($this->admin)
            ->withSession(['success' => 'Kolom transaksi berhasil ditambahkan.'])
            ->get(route('settings.transaction-fields.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Settings/TransactionFields')
                ->where('flash.success', 'Kolom transaksi berhasil ditambahkan.'));
    }

    public function test_supplier_actions_flash_success_and_validation_errors(): void
    {
        $this->actingAs($this->admin)
            ->post(route('suppliers.store'), [
                'name' => 'PT Sumber Ayam',
                'phone' => '081234567890',
                'email' => 'sumber@example.com',
                'address' => 'Ciamis',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Supplier berhasil ditambahkan.');

        $supplier = Supplier::where('name', 'PT Sumber Ayam')->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('suppliers.update', $supplier), [
                'name' => 'PT Sumber Ayam Baru',
                'phone' => '081234567890',
                'email' => 'sumber@example.com',
                'address' => 'Ciamis',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Supplier berhasil diperbarui.');

        $this->actingAs($this->admin)
            ->post(route('suppliers.store'), ['email' => 'bukan-email'])
            ->assertSessionHasErrors(['name', 'email']);

        $this->actingAs($this->admin)
            ->delete(route('suppliers.destroy', $supplier))
            ->assertRedirect()
            ->assertSessionHas('success', 'Supplier berhasil dihapus.');

        $this->actingAs($this->admin)
            ->withSession(['error' => 'Supplier memiliki hutang, tidak dapat dihapus.'])
            ->get(route('suppliers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Suppliers/Index')
                ->where('flash.error', 'Supplier memiliki hutang, tidak dapat dihapus.'));
    }
}
