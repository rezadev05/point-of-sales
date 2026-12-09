<?php

namespace Tests\Feature\Crm;

use App\Models\Customer;
use App\Models\CustomerCampaign;
use App\Models\CustomerCampaignLog;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CrmAutomationService;
use App\Services\WhatsAppService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceShareCampaignTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Customer $customer;

    protected Transaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);

        $warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $this->customer = Customer::create([
            'name' => 'Pelanggan Share',
            'no_telp' => 82317687359,
            'address' => 'Jl. Test',
            'is_loyalty_member' => true,
            'loyalty_total_spent' => 0,
            'loyalty_transaction_count' => 0,
        ]);

        $this->transaction = Transaction::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $warehouse->id,
            'customer_id' => $this->customer->id,
            'invoice' => 'TRX-SHARETEST1',
            'grand_total' => 9000,
            'discount' => 0,
            'tax_rate' => 0,
            'tax_total' => 0,
            'shipping_cost' => 0,
            'cash' => 9000,
            'change' => 0,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
    }

    private function mockGateway(array &$sent): void
    {
        $this->mock(WhatsAppService::class, function ($mock) use (&$sent) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('status')->andReturn(['connected' => true, 'error' => null]);
            $mock->shouldReceive('sendDetailed')
                ->andReturnUsing(function ($target, $message) use (&$sent) {
                    $sent[] = [$target, $message];

                    return ['status' => true, 'message' => 'Pesan terkirim.', 'detail' => null];
                });
        });
    }

    public function test_creating_invoice_share_campaign_sends_message_with_working_link(): void
    {
        $sent = [];
        $this->mockGateway($sent);

        // Jalur persis yang dipakai kasir: tombol share campaign di
        // riwayat transaksi. Pembuatan kampanye harus langsung
        // mengirim pesan berisi link seperti broadcast, bukan hanya
        // meninggalkan log "siap kirim" yang tidak pernah terkirim.
        $response = $this->post(route('transactions.share-campaign', $this->transaction));
        $this->app->terminate();

        $campaign = CustomerCampaign::where(
            'context_key',
            'invoice-share-transaction-'.$this->transaction->id
        )->firstOrFail();
        $response->assertRedirect(route('crm-campaigns.show', $campaign));

        $this->assertCount(1, $sent);
        [$target, $message] = $sent[0];
        $this->assertSame('6282317687359', $target);
        $this->assertStringNotContainsString('{{invoice}}', $message);
        $this->assertStringNotContainsString('{{url}}', $message);
        $this->assertStringContainsString(
            '/share/transactions/'.$this->transaction->invoice.'?token='.$this->transaction->access_token,
            $message
        );

        $log = CustomerCampaignLog::where('customer_campaign_id', $campaign->id)->firstOrFail();
        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $log->status);
        $this->assertStringContainsString('https://wa.me/6282317687359?text=', $log->payload['whatsapp_url']);

        // Link dari pesan kampanye benar-benar membuka invoice publik.
        $this->get($log->payload['share_url'])->assertOk();

        // Token salah tetap ditolak bersih, bukan 500.
        $this->get('/share/transactions/'.$this->transaction->invoice.'?token=salah')
            ->assertNotFound();

        // Klik share berulang dan proses ulang tidak mengirim dobel:
        // log yang sudah terkirim dipertahankan.
        $this->post(route('transactions.share-campaign', $this->transaction))
            ->assertRedirect(route('crm-campaigns.show', $campaign));
        $this->app->terminate();
        $this->post(route('crm-campaigns.process', $campaign))
            ->assertRedirect(route('crm-campaigns.show', $campaign));
        $this->app->terminate();

        $this->assertCount(1, $sent);
        $this->assertSame(
            CustomerCampaignLog::STATUS_SENT,
            CustomerCampaignLog::where('customer_campaign_id', $campaign->id)->firstOrFail()->status
        );
    }

    public function test_invoice_share_gateway_failure_is_recorded_failed_with_reason(): void
    {
        $this->mock(WhatsAppService::class, function ($mock) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('status')->andReturn(['connected' => true, 'error' => null]);
            $mock->shouldReceive('sendDetailed')->andReturn([
                'status' => false,
                'message' => 'Nomor 6282317687359 tidak terdaftar di WhatsApp.',
                'detail' => 'number not registered',
            ]);
        });

        $this->post(route('transactions.share-campaign', $this->transaction))
            ->assertRedirect();
        $this->app->terminate();

        $log = CustomerCampaignLog::where('transaction_id', $this->transaction->id)->firstOrFail();
        $this->assertSame(CustomerCampaignLog::STATUS_FAILED, $log->status);
        $this->assertStringContainsString('tidak terdaftar di WhatsApp', $log->payload['error']);
        $this->assertNull($log->sent_at);
    }

    public function test_legacy_transaction_without_token_gets_working_share_link(): void
    {
        DB::table('transactions')
            ->where('id', $this->transaction->id)
            ->update(['access_token' => null]);
        $this->transaction->refresh();
        $this->assertNull($this->transaction->access_token);

        $campaign = app(CrmAutomationService::class)
            ->createInvoiceShareCampaignForTransaction($this->transaction, $this->admin->id);

        $payload = $campaign->logs->first()->payload;
        $this->transaction->refresh();
        $this->assertNotNull($this->transaction->access_token);
        $this->assertStringContainsString('?token='.$this->transaction->access_token, $payload['share_url']);
        $this->get($payload['share_url'])->assertOk();
    }
}
