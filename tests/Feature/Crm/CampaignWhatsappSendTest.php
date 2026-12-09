<?php

namespace Tests\Feature\Crm;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\CustomerCampaign;
use App\Models\CustomerCampaignLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\CrmAutomationService;
use App\Services\WhatsAppService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignWhatsappSendTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);
    }

    private function customer(string $name, mixed $phone): Customer
    {
        return Customer::create([
            'name' => $name,
            'no_telp' => $phone,
            'address' => 'Jl. Test',
            'is_loyalty_member' => true,
            'loyalty_total_spent' => 0,
            'loyalty_transaction_count' => 0,
        ]);
    }

    private function campaign(): CustomerCampaign
    {
        return app(CrmAutomationService::class)->createCampaign([
            'name' => 'Campaign Kirim WA',
            'type' => CustomerCampaign::TYPE_PROMO_BROADCAST,
            'channel' => CustomerCampaign::CHANNEL_INTERNAL,
            'audience_filters' => ['customer_type' => 'member'],
            'message_template' => 'Halo {{name}}',
        ], $this->admin->id);
    }

    public function test_campaign_sends_via_whatsapp_without_queue_worker_and_records_failures(): void
    {
        $local = $this->customer('Nomor Lokal', '081234567890');
        $bare = $this->customer('Nomor Tanpa Nol', 82317687359);
        $noPhone = $this->customer('Tanpa Nomor', 0); // no_telp NOT NULL; kosong tersimpan 0
        $invalid = $this->customer('Nomor Ngawur', '123');
        $unregistered = $this->customer('Tidak Terdaftar', '089999999999');

        $sentTargets = [];
        $this->mock(WhatsAppService::class, function ($mock) use (&$sentTargets) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('status')->andReturn(['connected' => true, 'error' => null]);
            $mock->shouldReceive('sendDetailed')
                ->andReturnUsing(function ($target, $message) use (&$sentTargets) {
                    $sentTargets[] = $target;
                    if ($target === '6289999999999') {
                        return [
                            'status' => false,
                            'message' => 'Nomor 6289999999999 tidak terdaftar di WhatsApp. Periksa nomor pelanggan lalu coba lagi.',
                            'detail' => '[tahap: resolve nomor] number not registered',
                        ];
                    }

                    return ['status' => true, 'message' => 'Pesan terkirim.', 'detail' => null];
                });
        });

        $campaign = $this->campaign();

        // Lewat HTTP seperti Reza menekan "Proses Audience"; tidak ada
        // queue worker yang berjalan di tes ini.
        $this->post(route('crm-campaigns.process', $campaign))
            ->assertRedirect(route('crm-campaigns.show', $campaign));
        // Job sync afterResponse jalan saat aplikasi terminate,
        // sama seperti setelah respons terkirim ke browser Reza.
        $this->app->terminate();

        // Nomor 08... dan angka tanpa 0 ternormalisasi ke 62...
        $this->assertContains('6281234567890', $sentTargets);
        $this->assertContains('6282317687359', $sentTargets);

        $logs = CustomerCampaignLog::query()
            ->where('customer_campaign_id', $campaign->id)
            ->get()
            ->keyBy('customer_id');

        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $logs[$local->id]->status);
        $this->assertNotNull($logs[$local->id]->sent_at);
        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $logs[$bare->id]->status);

        $this->assertSame(CustomerCampaignLog::STATUS_FAILED, $logs[$noPhone->id]->status);
        $this->assertStringContainsString('tidak memiliki nomor', $logs[$noPhone->id]->payload['error']);

        $this->assertSame(CustomerCampaignLog::STATUS_FAILED, $logs[$invalid->id]->status);
        $this->assertStringContainsString('tidak valid', $logs[$invalid->id]->payload['error']);

        $this->assertSame(CustomerCampaignLog::STATUS_FAILED, $logs[$unregistered->id]->status);
        $this->assertStringContainsString('tidak terdaftar di WhatsApp', $logs[$unregistered->id]->payload['error']);
        $this->assertStringContainsString('resolve nomor', $logs[$unregistered->id]->payload['error_detail']);

        // Link manual wa.me memuat nomor tujuan ternormalisasi.
        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', $logs[$local->id]->payload['whatsapp_url']);
    }

    public function test_campaign_gateway_off_records_clear_failure_without_sending(): void
    {
        $customer = $this->customer('Gateway Mati', '081234567890');

        $this->mock(WhatsAppService::class, function ($mock) {
            $mock->shouldReceive('isAvailable')->andReturn(false);
            $mock->shouldReceive('sendDetailed')->never();
        });

        $campaign = $this->campaign();
        app(CrmAutomationService::class)->processCampaign($campaign);

        $log = CustomerCampaignLog::query()
            ->where('customer_campaign_id', $campaign->id)
            ->where('customer_id', $customer->id)
            ->firstOrFail();

        $this->assertSame(CustomerCampaignLog::STATUS_FAILED, $log->status);
        $this->assertStringContainsString('belum diaktifkan', $log->payload['error']);
        $this->assertSame(CustomerCampaign::STATUS_PROCESSED, $campaign->fresh()->status);
    }

    public function test_reprocessing_retries_failed_but_never_resends_sent(): void
    {
        $sent = $this->customer('Sudah Terkirim', '081234567890');
        $flaky = $this->customer('Gagal Dulu', '081298765432');

        $attempts = [];
        $this->mock(WhatsAppService::class, function ($mock) use (&$attempts) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('status')->andReturn(['connected' => true, 'error' => null]);
            $mock->shouldReceive('sendDetailed')
                ->andReturnUsing(function ($target) use (&$attempts) {
                    $attempts[$target] = ($attempts[$target] ?? 0) + 1;
                    // Penerima kedua gagal pada proses pertama saja.
                    if ($target === '6281298765432' && $attempts[$target] === 1) {
                        return ['status' => false, 'message' => 'WhatsApp belum terhubung.', 'detail' => null];
                    }

                    return ['status' => true, 'message' => 'Pesan terkirim.', 'detail' => null];
                });
        });

        // Queue::fake + job dijalankan manual: callback terminate
        // afterResponse menumpuk dalam satu proses tes, sedangkan di
        // produksi satu request hanya terminate sekali.
        Queue::fake();
        $service = app(CrmAutomationService::class);
        $campaign = $this->campaign();

        $service->processCampaign($campaign);
        $this->app->terminate();
        foreach (Queue::pushed(SendWhatsAppMessage::class) as $job) {
            $job->handle(app(WhatsAppService::class), $service);
        }

        // Request berikutnya di produksi adalah proses baru; callback
        // terminate request pertama tidak jalan lagi.
        $callbacks = new \ReflectionProperty($this->app, 'terminatingCallbacks');
        $callbacks->setAccessible(true);
        $callbacks->setValue($this->app, []);

        $service->processCampaign($campaign->fresh());
        $this->app->terminate();
        $pushed = Queue::pushed(SendWhatsAppMessage::class);
        foreach ($pushed->skip(2) as $job) {
            $job->handle(app(WhatsAppService::class), $service);
        }

        // Yang sudah terkirim tidak dikirim dobel; yang gagal dicoba lagi.
        $this->assertSame(1, $attempts['6281234567890']);
        $this->assertSame(2, $attempts['6281298765432']);

        $logs = CustomerCampaignLog::query()
            ->where('customer_campaign_id', $campaign->id)
            ->get()
            ->keyBy('customer_id');
        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $logs[$sent->id]->status);
        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $logs[$flaky->id]->status);
    }

    /**
     * Regresi screenshot Reza: kirim struk berhasil tetapi kampanye
     * mencatat "Service WhatsApp tidak tersedia." Penyebabnya
     * WhatsAppService di CrmAutomationService nullable ber-default
     * sehingga container mengisi null; tes lain tidak menangkapnya
     * karena me-mock WhatsAppService (binding eksplisit). Tes ini
     * memakai service asli + Http fake, persis jalur produksi.
     */
    public function test_campaign_sends_with_real_whatsapp_service_when_gateway_connected(): void
    {
        $customer = $this->customer('Umum', 82317687359);
        Setting::set('wa_enabled', '1');
        Http::fake([
            '*/status' => Http::response(['connected' => true, 'phone' => '6282317687359']),
            '*/send' => Http::response(['status' => true]),
        ]);

        $campaign = $this->campaign();
        $this->post(route('crm-campaigns.process', $campaign))
            ->assertRedirect(route('crm-campaigns.show', $campaign));
        $this->app->terminate();

        $log = CustomerCampaignLog::query()
            ->where('customer_campaign_id', $campaign->id)
            ->where('customer_id', $customer->id)
            ->firstOrFail();

        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $log->status);
        $this->assertArrayNotHasKey('error', $log->payload ?? []);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/send')
            && $request['target'] === '6282317687359');
    }

    public function test_campaign_service_unreachable_records_failed_not_sent(): void
    {
        $customer = $this->customer('Service Mati', '081234567890');
        Setting::set('wa_enabled', '1');
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $campaign = $this->campaign();
        app(CrmAutomationService::class)->processCampaign($campaign);

        $log = CustomerCampaignLog::query()
            ->where('customer_campaign_id', $campaign->id)
            ->where('customer_id', $customer->id)
            ->firstOrFail();

        $this->assertSame(CustomerCampaignLog::STATUS_FAILED, $log->status);
        $this->assertNull($log->sent_at);
        $this->assertStringContainsString('tidak terjangkau', $log->payload['error']);
    }

    /**
     * Status Terkirim tidak boleh berdampingan dengan teks error:
     * log gagal yang ditandai terkirim manual (tombol centang di
     * Delivery Logs) harus kehilangan alasan gagalnya, dan proses
     * ulang mempertahankannya bersih tanpa mengirim ulang.
     */
    public function test_marking_failed_log_sent_clears_error_and_reprocess_keeps_it_clean(): void
    {
        $customer = $this->customer('Tandai Manual', 82317687359);
        $campaign = $this->campaign();
        $log = $campaign->logs()->create([
            'customer_id' => $customer->id,
            'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
            'status' => CustomerCampaignLog::STATUS_FAILED,
            'payload' => [
                'message' => 'Halo Tandai Manual',
                'error' => 'Service WhatsApp tidak tersedia.',
                'error_detail' => 'detail lama',
            ],
        ]);

        $this->post(route('crm-campaign-logs.mark-sent', $log))
            ->assertRedirect();

        $log->refresh();
        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $log->status);
        $this->assertNotNull($log->sent_at);
        $this->assertArrayNotHasKey('error', $log->payload ?? []);
        $this->assertArrayNotHasKey('error_detail', $log->payload ?? []);

        // Proses ulang: log terkirim dipertahankan bersih dan
        // penerima tidak dikirim ulang (gateway bahkan mati).
        Setting::set('wa_enabled', '0');
        Http::fake();
        app(CrmAutomationService::class)->processCampaign($campaign->fresh());

        $reprocessed = CustomerCampaignLog::query()
            ->where('customer_campaign_id', $campaign->id)
            ->where('customer_id', $customer->id)
            ->firstOrFail();
        $this->assertSame(CustomerCampaignLog::STATUS_SENT, $reprocessed->status);
        $this->assertArrayNotHasKey('error', $reprocessed->payload ?? []);
        Http::assertNothingSent();
    }
}
