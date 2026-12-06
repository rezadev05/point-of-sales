<?php

namespace Tests\Feature\Auth;

use App\Models\BankAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_password_screen_can_be_rendered(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/confirm-password');

        $response->assertStatus(200);
    }

    public function test_password_can_be_confirmed(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/confirm-password', [
            'password' => 'password',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
    }

    public function test_password_is_not_confirmed_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/confirm-password', [
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors();
    }

    public function test_sensitive_action_uses_popup_current_password_instead_of_confirm_page_redirect(): void
    {
        $user = User::factory()->create();
        Permission::firstOrCreate(['name' => 'transactions-confirm-payment', 'guard_name' => 'web']);
        $user->givePermissionTo('transactions-confirm-payment');

        $bankAccount = BankAccount::create([
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $transaction = Transaction::create([
            'cashier_id' => $user->id,
            'invoice' => 'TRX-CONFIRM',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 10000,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'pending',
            'bank_account_id' => $bankAccount->id,
        ]);

        $this->actingAs($user)
            ->from(route('transactions.history'))
            ->patch(route('transactions.confirm-payment', $transaction))
            ->assertRedirect(route('transactions.history'))
            ->assertSessionHasErrors('current_password');

        $this->assertSame('pending', $transaction->fresh()->payment_status->value ?? $transaction->fresh()->payment_status);

        $this->actingAs($user)
            ->from(route('transactions.history'))
            ->patch(route('transactions.confirm-payment', $transaction), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertSame('paid', $transaction->fresh()->payment_status->value ?? $transaction->fresh()->payment_status);
    }
}
