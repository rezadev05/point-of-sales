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
        // no_telp bigInteger: nomor datang sebagai int tanpa 0 depan.
        $this->assertSame('6282317687359', WhatsappReceiptService::normalizePhone(82317687359));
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

    public function test_manual_send_accepts_numeric_and_local_phone_formats(): void
    {
        Setting::set('wa_enabled', '1');
        $transaction = $this->checkout();
        Http::fake(['*/send-media' => Http::response(['status' => true])]);

        // Angka JSON seperti dari modal (no_telp bigInteger tanpa 0),
        // format lokal 08..., dan format +62... semuanya diterima dan
        // ternormalisasi sama.
        foreach ([82317687359, '082317687359', '+6282317687359', '82317687359'] as $target) {
            $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [
                'target' => $target,
            ])
                ->assertOk()
                ->assertJsonPath('status', true);
        }

        $this->assertSame(
            ['6282317687359'],
            WhatsappReceiptLog::pluck('target_phone')->unique()->values()->all()
        );
        Http::assertSent(fn ($request) => $request['target'] === '6282317687359');
    }

    public function test_manual_send_invalid_or_empty_target_gets_indonesian_error(): void
    {
        Setting::set('wa_enabled', '1');
        Http::fake();
        $noPhone = Customer::create(['name' => 'Tanpa Nomor', 'no_telp' => '', 'address' => 'Jl. Test No. 3']);
        $transaction = $this->checkout($noPhone);

        $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [
            'target' => '123',
        ])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'tidak valid')
                && ! str_contains($message, 'must be a string'));

        $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [
            'target' => '',
        ])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'tidak memiliki nomor'));

        $this->assertSame(2, WhatsappReceiptLog::where('status', WhatsappReceiptLog::STATUS_FAILED)->count());
        Http::assertNothingSent();
    }

    public function test_unregistered_number_and_internal_error_are_translated_but_logged(): void
    {
        Setting::set('wa_enabled', '1');
        $transaction = $this->checkout();

        Http::fakeSequence('*/send-media')
            ->push([
                'status' => false,
                'reason' => 'number not registered',
                'message' => 'Nomor 6282317687359 tidak terdaftar di WhatsApp. Periksa nomor pelanggan lalu coba lagi.',
                'detail' => null,
            ], 400)
            ->push([
                'status' => false,
                'reason' => 'send failed',
                'message' => 'Gagal mengirim pesan WhatsApp. Coba lagi; bila tetap gagal, hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
                'detail' => 'Data passed to getter must include an id property but got undefined',
            ], 500);

        $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [
            'target' => '082317687359',
        ])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'tidak terdaftar di WhatsApp'));

        $this->postJson(route('transactions.send-whatsapp-receipt', $transaction->invoice), [
            'target' => '082317687359',
        ])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'Gagal mengirim pesan WhatsApp')
                && ! str_contains($message, 'Data passed to getter'));

        $logs = WhatsappReceiptLog::orderBy('id')->get();
        $this->assertStringContainsString('tidak terdaftar di WhatsApp', $logs[0]->response);
        // Detail asli tetap tercatat di log walau UI melihat pesan ramah.
        $this->assertStringContainsString('Data passed to getter', $logs[1]->response);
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

    public function test_receipt_image_header_centered_and_meta_two_columns(): void
    {
        Setting::set('store_name', "D'Celup Chicken Crispy");
        Setting::set('store_address', 'Jl. Raya Banjarsari Dusun Cisaar, Desa Kertahayu RT009/RW003, Kec. Pamarican, Kab. Ciamis, Jawa Barat 46382');
        Setting::set('store_phone', '082317687359');
        Setting::set('store_email', 'rezaheryana05@gmail.com');
        Setting::set('receipt_show_logo', '0');

        $transaction = $this->checkout();
        $transaction->update(['order_type' => 'takeaway']);

        $png = app(WhatsappReceiptService::class)->receiptImagePng($transaction->fresh());
        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);

        // Kelompokkan baris piksel gelap menjadi pita teks.
        $bands = [];
        $start = null;
        for ($y = 0; $y <= imagesy($image); $y++) {
            $dark = false;
            if ($y < imagesy($image)) {
                for ($x = 0; $x < imagesx($image); $x++) {
                    $rgb = imagecolorat($image, $x, $y);
                    if ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF) < 300) {
                        $dark = true;
                        break;
                    }
                }
            }
            if ($dark && $start === null) {
                $start = $y;
            }
            if (! $dark && $start !== null) {
                $xmin = imagesx($image);
                $xmax = 0;
                for ($yy = $start; $yy < $y; $yy++) {
                    for ($x = 0; $x < imagesx($image); $x++) {
                        $rgb = imagecolorat($image, $x, $yy);
                        if ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF) < 300) {
                            $xmin = min($xmin, $x);
                            $xmax = max($xmax, $x);
                        }
                    }
                }
                $bands[] = ['height' => $y - $start, 'xmin' => $xmin, 'xmax' => $xmax];
                $start = null;
            }
        }
        imagedestroy($image);

        // Nama toko (pita pertama) rata tengah, tidak melenceng ke kiri.
        $storeName = $bands[0];
        $this->assertGreaterThan(25, $storeName['xmin'], 'Nama toko masih menempel di kiri');
        $this->assertEqualsWithDelta(192, ($storeName['xmin'] + $storeName['xmax']) / 2, 8, 'Nama toko tidak rata tengah');

        // Meta No/Tgl/Kasir/Pelanggan/Tipe dua kolom: lima pita
        // setelah garis pemisah pertama, label mulai di margin kiri
        // yang sama dengan item (pita setelah pemisah kedua) dan isi
        // berakhir di margin kanan (384 - padding 12 = 372).
        $separatorIndexes = array_keys(array_filter(
            $bands,
            fn ($band) => $band['height'] <= 3 && ($band['xmax'] - $band['xmin']) > 300
        ));
        $this->assertGreaterThanOrEqual(2, count($separatorIndexes));
        $metaBands = array_slice($bands, $separatorIndexes[0] + 1, 5);
        $this->assertCount(5, $metaBands);
        foreach ($metaBands as $metaBand) {
            $this->assertGreaterThanOrEqual(10, $metaBand['xmin']);
            $this->assertLessThanOrEqual(18, $metaBand['xmin'], 'Label meta tidak di margin kiri');
            $this->assertGreaterThanOrEqual(355, $metaBand['xmax'], 'Isi meta tidak rata kanan');
            $this->assertLessThanOrEqual(372, $metaBand['xmax'], 'Isi meta melewati margin kanan');
        }
        $itemBand = $bands[$separatorIndexes[1] + 1];
        $this->assertEqualsWithDelta($itemBand['xmin'], $metaBands[0]['xmin'], 3);

        // Nilai panjang dibungkus rata kanan, tidak menimpa label:
        // gambar jadi lebih tinggi dan tetap PNG valid.
        $this->customer->update(['name' => 'Pelanggan Dengan Nama Sangat Panjang Sekali']);
        $longPng = app(WhatsappReceiptService::class)->receiptImagePng($transaction->fresh());
        $this->assertStringStartsWith("\x89PNG", $longPng);
        $this->assertGreaterThan(
            getimagesizefromstring($png)[1],
            getimagesizefromstring($longPng)[1],
            'Nama pelanggan panjang tidak dibungkus ke baris lanjutan'
        );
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
