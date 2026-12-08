<?php

namespace Tests\Feature\Settings;

use App\Jobs\SendWhatsappReceipt;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WhatsappReceiptLog;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\WhatsappReceiptService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsappReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashier;

    protected Warehouse $warehouse;

    protected Product $product;

    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        config([
            'services.whatsapp.service_url' => 'http://127.0.0.1:3001',
            'services.whatsapp.service_token' => null,
        ]);

        $this->cashier = User::where('email', 'cashier@gmail.com')->first();
        $this->cashier->markEmailAsVerified();

        $category = Category::create([
            'name' => 'Kategori Test',
            'image' => 'categories/test.jpg',
            'description' => 'Kategori untuk test',
        ]);

        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $this->product = Product::create([
            'title' => 'Ayam Crispy BBQ',
            'sku' => 'SKU-WA-'.uniqid(),
            'buy_price' => 8000,
            'sell_price' => 13000,
            'stock' => 100,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-WA-'.uniqid(),
            'description' => 'Produk test struk WhatsApp',
            'tax_rate' => 0,
            'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 100]);

        $this->customer = Customer::create([
            'name' => 'Pelanggan WA',
            'no_telp' => '0812-3456-7890',
            'address' => 'Jl. Test No. 1',
        ]);

        app(CashierShiftService::class)->openShift(
            $this->cashier,
            $this->cashier,
            0,
            null,
            $this->warehouse->id,
        );

        $this->actingAs($this->cashier);
    }

    private function checkout(?Customer $customer = null): Transaction
    {
        $this->post(route('transactions.addToCart'), [
            'product_id' => $this->product->id,
            'sell_price' => 13000,
            'qty' => 2,
        ]);

        $result = app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->cashier->id,
            customer: $customer ?? $this->customer,
            voucher: null,
            manualDiscount: 0,
            shippingCost: 0,
            requestedRedeemPoints: 0,
            isPayLater: false,
            dueDate: null,
            orderType: null,
            note: null,
            customerNpwp: null,
            isCashPayment: true,
            cashAmount: 30000,
            paymentGateway: null,
            useTenders: false,
            tenderInput: [],
            outlet: null,
            bankAccountId: null,
        ));

        return $result->transaction;
    }

    public function test_normalize_phone_to_international_format(): void
    {
        $this->assertSame('6281234567890', WhatsappReceiptService::normalizePhone('0812-3456-7890'));
        $this->assertSame('6281234567890', WhatsappReceiptService::normalizePhone('+62 812 3456 7890'));
        $this->assertSame('6281234567890', WhatsappReceiptService::normalizePhone('81234567890'));
        $this->assertNull(WhatsappReceiptService::normalizePhone(null));
        $this->assertNull(WhatsappReceiptService::normalizePhone('123'));
    }

    public function test_automatic_receipt_queued_and_sent_when_toggle_active(): void
    {
        Setting::set('wa_enabled', '1');
        Setting::set('wa_auto_receipt', '1');
        Http::fake(['*/send-media' => Http::response(['status' => true])]);
        Queue::fake();

        $transaction = $this->checkout();
        // Job afterResponse baru di-dispatch saat aplikasi terminate,
        // sama seperti setelah respons terkirim ke kasir.
        $this->app->terminate();

        Queue::assertPushed(SendWhatsappReceipt::class, function ($job) use ($transaction) {
            return $job->transactionId === $transaction->id;
        });

        // Jalankan job-nya seperti setelah respons terkirim ke kasir.
        (new SendWhatsappReceipt($transaction->id))->handle(app(WhatsappReceiptService::class));

        $log = WhatsappReceiptLog::sole();
        $this->assertSame(WhatsappReceiptLog::TYPE_AUTOMATIC, $log->type);
        $this->assertSame(WhatsappReceiptLog::STATUS_SUCCESS, $log->status);
        $this->assertSame('6281234567890', $log->target_phone);
        $this->assertSame($transaction->id, $log->transaction_id);
        $this->assertNotEmpty($log->response);

        Http::assertSent(function ($request) {
            $png = base64_decode((string) $request['media_base64'], true);
            $size = $png ? getimagesizefromstring($png) : false;

            return str_ends_with($request->url(), '/send-media')
                && $request['target'] === '6281234567890'
                && $request['mimetype'] === 'image/png'
                && $png !== false
                && str_starts_with($png, "\x89PNG")
                && $size !== false
                && $size[0] === 384;
        });
    }

    public function test_no_automatic_receipt_when_toggle_inactive(): void
    {
        Setting::set('wa_enabled', '1');
        Setting::set('wa_auto_receipt', '0');
        Http::fake();
        Queue::fake();

        $this->checkout();

        Queue::assertNothingPushed();
        $this->assertSame(0, WhatsappReceiptLog::count());
        Http::assertNothingSent();
    }

    public function test_service_failure_logs_failed_and_transaction_still_succeeds(): void
    {
        Setting::set('wa_enabled', '1');
        Setting::set('wa_auto_receipt', '1');
        Http::fake(['*/send-media' => Http::response(
            ['status' => false, 'reason' => 'not connected'],
            400
        )]);
        Queue::fake();

        $transaction = $this->checkout();
        $this->assertSame('paid', $transaction->payment_status->value);

        (new SendWhatsappReceipt($transaction->id))->handle(app(WhatsappReceiptService::class));

        $log = WhatsappReceiptLog::sole();
        $this->assertSame(WhatsappReceiptLog::STATUS_FAILED, $log->status);
        $this->assertStringContainsString('belum terhubung', $log->response);
    }

    public function test_customer_without_phone_logs_failed_with_clear_reason(): void
    {
        Setting::set('wa_enabled', '1');
        Setting::set('wa_auto_receipt', '1');
        Http::fake();
        Queue::fake();

        $noPhone = Customer::create(['name' => 'Tanpa Nomor', 'no_telp' => '', 'address' => 'Jl. Test No. 2']);
        $transaction = $this->checkout($noPhone);

        (new SendWhatsappReceipt($transaction->id))->handle(app(WhatsappReceiptService::class));

        $log = WhatsappReceiptLog::sole();
        $this->assertSame(WhatsappReceiptLog::STATUS_FAILED, $log->status);
        $this->assertNull($log->target_phone);
        $this->assertStringContainsString('tidak memiliki nomor', $log->response);
        Http::assertNothingSent();
    }

    public function test_manual_send_from_print_page_success_and_failure_are_logged(): void
    {
        Setting::set('wa_enabled', '1');
        $transaction = $this->checkout();

        Http::fakeSequence('*/send-media')
            ->push(['status' => true])
            ->push(['status' => false, 'reason' => 'not connected'], 400);

        $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [
            'target' => '0857-1111-2222',
        ])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'belum terhubung'));

        $logs = WhatsappReceiptLog::orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(WhatsappReceiptLog::TYPE_MANUAL, $logs[0]->type);
        $this->assertSame(WhatsappReceiptLog::STATUS_SUCCESS, $logs[0]->status);
        $this->assertSame('6281234567890', $logs[0]->target_phone);
        $this->assertSame(WhatsappReceiptLog::STATUS_FAILED, $logs[1]->status);
        $this->assertSame('6285711112222', $logs[1]->target_phone);
    }

    public function test_receipt_message_is_58mm_width_with_modifier(): void
    {
        $transaction = $this->checkout();
        $detail = $transaction->details()->first();
        $detail->modifiers()->create([
            'group_name' => 'Ekstra',
            'name' => 'Ekstra Saus BBQ',
            'price_delta' => 4000,
            'qty' => 2,
        ]);

        $message = app(WhatsappReceiptService::class)->receiptMessage($transaction->fresh());

        foreach (explode("\n", trim($message, "`\n")) as $line) {
            $this->assertLessThanOrEqual(32, mb_strlen($line), "Baris melebihi 32 karakter: {$line}");
        }
        $this->assertStringContainsString('Ekstra Saus BBQ x2', $message);
        $this->assertStringContainsString('TOTAL', $message);
    }

    public function test_receipt_image_logo_qris_barcode_follow_settings(): void
    {
        $transaction = $this->checkout();
        $service = app(WhatsappReceiptService::class);
        $height = fn (string $png) => getimagesizefromstring($png)[1];

        // Tanpa QRIS, barcode aktif (default): PNG valid lebar 384.
        $cashPng = $service->receiptImagePng($transaction->fresh());
        $this->assertStringStartsWith("\x89PNG", $cashPng);
        $this->assertSame(384, getimagesizefromstring($cashPng)[0]);
        $cashHeight = $height($cashPng);

        // Barcode dimatikan: gambar lebih pendek.
        Setting::set('receipt_show_barcode', '0');
        $noBarcodeHeight = $height($service->receiptImagePng($transaction->fresh()));
        $this->assertLessThan($cashHeight, $noBarcodeHeight);
        Setting::set('receipt_show_barcode', '1');

        // Pembayaran QRIS: QR asli digambar, gambar jauh lebih tinggi.
        $transaction->update([
            'payment_method' => 'qris',
            'qr_string' => '00020101021226670018ID.CO.QRIS.WWW01189360091530212345670215012345678901230303UMI51440014ID.CO.QRIS.WWW0215ID12345678901230303UMI5204541453033605406260005802ID5912D CELUP TEST6007CIAMIS61054638262070703A016304ABCD',
        ]);
        $qrisHeight = $height($service->receiptImagePng($transaction->fresh()));
        $this->assertGreaterThan($cashHeight + 150, $qrisHeight);
        $transaction->update(['payment_method' => 'cash', 'qr_string' => null]);

        // Logo aktif + file ada: header logo menambah tinggi.
        $logoPath = storage_path('app/public/store-test-logo.png');
        @mkdir(dirname($logoPath), 0755, true);
        $logo = imagecreatetruecolor(200, 100);
        imagefill($logo, 0, 0, imagecolorallocate($logo, 200, 0, 0));
        imagepng($logo, $logoPath);
        imagedestroy($logo);
        try {
            Setting::set('store_logo', 'store-test-logo.png');
            Setting::set('receipt_show_logo', '1');
            $withLogoHeight = $height($service->receiptImagePng($transaction->fresh()));
            $this->assertGreaterThan($cashHeight, $withLogoHeight);

            Setting::set('receipt_show_logo', '0');
            $logoOffHeight = $height($service->receiptImagePng($transaction->fresh()));
            $this->assertSame($cashHeight, $logoOffHeight);
        } finally {
            @unlink($logoPath);
        }
    }

    public function test_log_filters_search_status_type_and_date(): void
    {
        $manager = User::where('email', 'manager@gmail.com')->first();
        $manager->markEmailAsVerified();
        $transaction = $this->checkout();

        $make = fn (array $attrs) => WhatsappReceiptLog::create(array_merge([
            'transaction_id' => $transaction->id,
            'customer_id' => $this->customer->id,
            'target_phone' => '6281234567890',
            'type' => WhatsappReceiptLog::TYPE_AUTOMATIC,
            'status' => WhatsappReceiptLog::STATUS_SUCCESS,
            'message' => 'struk',
            'response' => 'ok',
        ], $attrs));
        $make([]);
        $failedManual = $make([
            'type' => WhatsappReceiptLog::TYPE_MANUAL,
            'status' => WhatsappReceiptLog::STATUS_FAILED,
            'target_phone' => '6285711112222',
            'response' => 'belum terhubung',
        ]);
        $failedManual->forceFill(['created_at' => now()->subDays(10)])->save();

        $this->actingAs($manager)
            ->get(route('settings.whatsapp.logs', ['status' => 'failed', 'type' => 'manual']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Settings/WhatsappLogs')
                ->where('logs.total', 1)
                ->where('logs.data.0.id', $failedManual->id)
                ->where('filters.status', 'failed')
                ->where('filters.type', 'manual'));

        $this->actingAs($manager)
            ->get(route('settings.whatsapp.logs', ['search' => '0857']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('logs.total', 0));

        $this->actingAs($manager)
            ->get(route('settings.whatsapp.logs', ['search' => '6285711112222']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('logs.total', 1));

        $this->actingAs($manager)
            ->get(route('settings.whatsapp.logs', [
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->toDateString(),
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('logs.total', 1));
    }

    public function test_log_page_permission_manager_yes_cashier_no(): void
    {
        $manager = User::where('email', 'manager@gmail.com')->first();
        $manager->markEmailAsVerified();

        $this->actingAs($manager)
            ->get(route('settings.whatsapp.logs'))
            ->assertOk();

        $this->actingAs($this->cashier)
            ->get(route('settings.whatsapp.logs'))
            ->assertForbidden();
    }

    public function test_toggle_setting_is_saved_from_settings_page(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $admin->assignRole('super-admin');

        $this->actingAs($admin)
            ->post(route('settings.whatsapp.update'), [
                'wa_service_url' => 'http://127.0.0.1:3001',
                'wa_enabled' => true,
                'wa_auto_reminder' => false,
                'wa_auto_receipt' => true,
            ])
            ->assertRedirect();

        $this->assertTrue(Setting::getBool('wa_auto_receipt'));
    }
}
