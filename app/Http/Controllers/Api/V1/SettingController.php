<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SendWhatsappTestRequest;
use App\Http\Requests\Settings\UpdateLoyaltySettingsRequest;
use App\Http\Requests\Settings\UpdatePrinterSettingsRequest;
use App\Http\Requests\Settings\UpdateSalesTargetRequest;
use App\Http\Requests\Settings\UpdateStoreProfileRequest;
use App\Http\Requests\Settings\UpdateWhatsappSettingsRequest;
use App\Http\Traits\ApiResponder;
use App\Models\QuickCashNominal;
use App\Models\Setting;
use App\Services\AuditLogService;
use App\Services\LoyaltyService;
use App\Services\OutletAccessService;
use App\Services\ReceiptDisplayService;
use App\Services\WhatsAppService;
use App\Support\Timezone;
use App\Support\TransactionId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SettingController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly LoyaltyService $loyaltyService,
        private readonly WhatsAppService $whatsAppService,
        private readonly OutletAccessService $outletAccessService,
        private readonly ReceiptDisplayService $receiptDisplayService,
    ) {}

    /**
     * GET /api/v1/settings/general
     *
     * Pengaturan umum global (sama dengan shared props web):
     * title website, logo web, favicon, zona waktu, prefix ID
     * transaksi, dan nominal cepat aktif. Metadata hanya dari
     * Pengaturan Umum; kosong = bawaan aplikasi, bukan data toko.
     */
    public function general(): JsonResponse
    {
        $webLogo = Setting::get('web_logo');
        $favicon = Setting::get('favicon');

        $url = fn ($path) => $path
            ? (str_starts_with($path, 'http') || str_starts_with($path, '/storage')
                ? $path
                : asset('storage/'.ltrim($path, '/')))
            : null;

        return $this->ok([
            'appSettings' => [
                'websiteTitle' => trim((string) (Setting::get('website_title') ?? '')) ?: 'Dikasir',
                'webLogo' => $url($webLogo),
                'favicon' => $url($favicon),
                'timezone' => Timezone::current(),
                'transactionIdPrefix' => TransactionId::prefix(),
            ],
            'quickCashNominals' => QuickCashNominal::activeAmounts(),
        ]);
    }

    /**
     * GET /api/v1/settings/target
     */
    public function showTarget(): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet(request());

        return $this->ok([
            'settings' => [
                'monthly_sales_target' => Setting::getForOutlet('monthly_sales_target', $outlet, 0),
            ],
        ]);
    }

    /**
     * POST /api/v1/settings/target
     */
    public function updateTarget(UpdateSalesTargetRequest $request): JsonResponse
    {
        $validated = $request->validated();

        Setting::setForOutlet(
            'monthly_sales_target',
            $validated['monthly_sales_target'],
            $this->outletAccessService->activeOutlet($request),
            'Target penjualan bulanan'
        );

        return $this->ok(['settings' => [
            'monthly_sales_target' => $validated['monthly_sales_target'],
        ]]);
    }

    /**
     * GET /api/v1/settings/store
     */
    public function storeProfile(): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet(request());

        return $this->ok([
            'settings' => [
                'store_name' => Setting::getForOutlet('store_name', $outlet, ''),
                'store_logo' => Setting::getForOutlet('store_logo', $outlet, ''),
                'store_address' => Setting::getForOutlet('store_address', $outlet, ''),
                'store_phone' => Setting::getForOutlet('store_phone', $outlet, ''),
                'store_email' => Setting::getForOutlet('store_email', $outlet, ''),
                'store_website' => Setting::getForOutlet('store_website', $outlet, ''),
                'store_city' => Setting::getForOutlet('store_city', $outlet, ''),
                'store_npwp' => Setting::get('store_npwp', ''),
                'store_nib' => Setting::get('store_nib', ''),
                'tax_default_rate' => Setting::get('tax_default_rate', '11.00'),
            ],
        ]);
    }

    /**
     * POST /api/v1/settings/store
     */
    public function updateStoreProfile(UpdateStoreProfileRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        $before = [
            'store_name' => Setting::getForOutlet('store_name', $outlet, ''),
            'store_address' => Setting::getForOutlet('store_address', $outlet, ''),
            'store_phone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'store_email' => Setting::getForOutlet('store_email', $outlet, ''),
            'store_website' => Setting::getForOutlet('store_website', $outlet, ''),
            'store_city' => Setting::getForOutlet('store_city', $outlet, ''),
            'store_logo_changed' => false,
        ];

        $logoPath = Setting::getForOutlet('store_logo', $outlet);
        $logoChanged = false;

        if ($request->file('store_logo')) {
            if ($logoPath) {
                Storage::disk('public')->delete($logoPath);
            }
            $logoPath = $request->file('store_logo')->store('store', 'public');
            $logoChanged = true;
        }

        Setting::setForOutlet('store_name', $validated['store_name'], $outlet, 'Nama toko');
        Setting::setForOutlet('store_address', $validated['store_address'], $outlet, 'Alamat toko');
        Setting::setForOutlet('store_phone', $validated['store_phone'] ?? null, $outlet, 'Telepon toko');
        Setting::setForOutlet('store_email', $validated['store_email'] ?? null, $outlet, 'Email toko');
        Setting::setForOutlet('store_website', $validated['store_website'] ?? null, $outlet, 'Website toko');
        Setting::setForOutlet('store_city', $validated['store_city'] ?? null, $outlet, 'Kota/Kabupaten toko');
        Setting::setForOutlet('store_logo', $logoPath, $outlet, 'Logo toko');
        Setting::set('store_npwp', $validated['store_npwp'] ?? null, 'NPWP Toko');
        Setting::set('store_nib', $validated['store_nib'] ?? null, 'NIB Toko');
        Setting::set('tax_default_rate', $validated['tax_default_rate'] ?? null, 'Default tarif PPN (%)');

        $this->auditLogService->log(
            event: 'store.setting.updated',
            module: 'store_settings',
            auditable: ['target_label' => 'Store Profile'],
            description: 'Profil toko diperbarui.',
            before: $before,
            after: [
                'store_name' => $validated['store_name'],
                'store_address' => $validated['store_address'],
                'store_phone' => $validated['store_phone'] ?? null,
                'store_email' => $validated['store_email'] ?? null,
                'store_website' => $validated['store_website'] ?? null,
                'store_city' => $validated['store_city'] ?? null,
                'store_logo_changed' => $logoChanged,
                'store_npwp' => ($validated['store_npwp'] ?? null) ? '***' : null,
                'tax_default_rate' => $validated['tax_default_rate'] ?? null,
            ],
        );

        return $this->ok(['message' => 'Profil toko berhasil diperbarui']);
    }

    /**
     * GET /api/v1/settings/printer
     */
    public function showPrinter(): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet(request());

        return $this->ok([
            'settings' => [
                'printer_auto_print' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
                'printer_paper_size' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
                ...$this->receiptDisplayService->settingsForOutlet($outlet),
            ],
        ]);
    }

    /**
     * POST /api/v1/settings/printer
     */
    public function updatePrinter(UpdatePrinterSettingsRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        // Tampilan struk (sama untuk 58mm/80mm) hanya diubah pemegang receipt-update.
        $hasReceiptFields = ReceiptDisplayService::hasReceiptFields($validated);
        if ($hasReceiptFields) {
            abort_unless($request->user()->can('receipt-update'), 403, 'Perubahan tampilan struk memerlukan permission receipt-update.');
        }

        Setting::setForOutlet('printer_auto_print', ($validated['printer_auto_print'] ?? false) ? '1' : '0', $outlet, 'Auto-print receipt setelah transaksi');
        Setting::setForOutlet('printer_paper_size', $validated['printer_paper_size'], $outlet, 'Ukuran kertas printer thermal');

        if ($hasReceiptFields) {
            $this->receiptDisplayService->saveSettings($validated, $outlet);
        }

        return $this->ok(['settings' => [
            'printer_auto_print' => (bool) ($validated['printer_auto_print'] ?? false),
            'printer_paper_size' => $validated['printer_paper_size'],
            ...$this->receiptDisplayService->settingsForOutlet($outlet),
        ]]);
    }

    /**
     * GET /api/v1/settings/loyalty
     */
    public function showLoyalty(): JsonResponse
    {
        return $this->ok([
            'settings' => $this->loyaltyService->settingsPayload(),
        ]);
    }

    /**
     * POST /api/v1/settings/loyalty
     */
    public function updateLoyalty(UpdateLoyaltySettingsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $orderedThresholds = [
            'regular' => (int) $validated['tiers']['regular'],
            'silver' => (int) $validated['tiers']['silver'],
            'gold' => (int) $validated['tiers']['gold'],
            'platinum' => (int) $validated['tiers']['platinum'],
        ];

        $before = $this->loyaltyService->settingsPayload();
        $this->loyaltyService->updateSettings([
            ...$validated,
            'tiers' => $orderedThresholds,
        ]);
        $this->loyaltyService->syncAllMemberTiers();

        $this->auditLogService->log(
            event: 'loyalty.setting.updated',
            module: 'loyalty_settings',
            auditable: ['target_label' => 'Loyalty Settings'],
            description: 'Pengaturan loyalty diperbarui.',
            before: $before,
            after: $this->loyaltyService->settingsPayload()
        );

        return $this->ok(['settings' => $this->loyaltyService->settingsPayload()]);
    }

    /**
     * GET /api/v1/settings/whatsapp
     */
    public function showWhatsapp(): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $waStatus = $this->whatsAppService->status($outlet);

        return $this->ok([
            'settings' => [
                'wa_service_url' => $this->whatsAppService->serviceUrl($outlet),
                'wa_enabled' => Setting::getBoolForOutlet('wa_enabled', $outlet, false),
                'wa_auto_reminder' => Setting::getBoolForOutlet('wa_auto_reminder', $outlet, false),
                'wa_auto_invoice' => Setting::getBoolForOutlet('wa_auto_invoice', $outlet, false),
                'wa_auto_receipt' => Setting::getBoolForOutlet('wa_auto_receipt', $outlet, false),
            ],
            'wa_status' => $waStatus,
        ]);
    }

    /**
     * POST /api/v1/settings/whatsapp
     */
    public function updateWhatsapp(UpdateWhatsappSettingsRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        Setting::setForOutlet('wa_service_url', $validated['wa_service_url'] ?? '', $outlet, 'URL service WhatsApp');
        Setting::setForOutlet('wa_enabled', ($validated['wa_enabled'] ?? false) ? '1' : '0', $outlet, 'WhatsApp gateway aktif');
        Setting::setForOutlet('wa_auto_reminder', ($validated['wa_auto_reminder'] ?? false) ? '1' : '0', $outlet, 'Auto-kirim reminder via WA');
        if (array_key_exists('wa_auto_invoice', $validated)) {
            Setting::setForOutlet('wa_auto_invoice', $validated['wa_auto_invoice'] ? '1' : '0', $outlet, 'Auto-kirim invoice via WA');
        }
        Setting::setForOutlet('wa_auto_receipt', ($validated['wa_auto_receipt'] ?? false) ? '1' : '0', $outlet, 'Kirim struk 58mm otomatis ke WhatsApp setelah transaksi berhasil');

        return $this->ok(['message' => 'Pengaturan WhatsApp disimpan.']);
    }

    /**
     * POST /api/v1/settings/whatsapp/test
     */
    public function testWhatsapp(SendWhatsappTestRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);

        $result = $this->whatsAppService->sendDetailed(
            $request->validated('target'),
            'Test pesan dari Point of Sales — '.config('app.url'),
            $outlet
        );

        return $this->ok($result);
    }

    /**
     * POST /api/v1/settings/whatsapp/start
     */
    public function startWhatsapp(Request $request): JsonResponse
    {
        $result = $this->whatsAppService->start($this->outletAccessService->activeOutlet($request));

        return $this->ok($result);
    }

    /**
     * GET /api/v1/settings/whatsapp/status
     */
    public function whatsappStatus(Request $request): JsonResponse
    {
        $status = $this->whatsAppService->status($this->outletAccessService->activeOutlet($request));

        return $this->ok($status);
    }

    /**
     * POST /api/v1/settings/whatsapp/disconnect
     */
    public function disconnectWhatsapp(Request $request): JsonResponse
    {
        $result = $this->whatsAppService->disconnectDetailed($this->outletAccessService->activeOutlet($request));

        return $this->ok($result);
    }
}
