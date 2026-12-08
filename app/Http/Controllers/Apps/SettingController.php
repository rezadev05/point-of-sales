<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SaveQuickCashNominalRequest;
use App\Http\Requests\Settings\SendWhatsappTestRequest;
use App\Http\Requests\Settings\UpdateBrandingSettingsRequest;
use App\Http\Requests\Settings\UpdateLoyaltySettingsRequest;
use App\Http\Requests\Settings\UpdatePrinterSettingsRequest;
use App\Http\Requests\Settings\UpdateSalesTargetRequest;
use App\Http\Requests\Settings\UpdateStoreProfileRequest;
use App\Http\Requests\Settings\UpdateTimezoneSettingsRequest;
use App\Http\Requests\Settings\UpdateTransactionIdSettingsRequest;
use App\Http\Requests\Settings\UpdateWhatsappSettingsRequest;
use App\Models\QuickCashNominal;
use App\Models\Setting;
use App\Models\WhatsappReceiptLog;
use App\Services\AuditLogService;
use App\Services\FinancialFlowService;
use App\Services\LoyaltyService;
use App\Services\OutletAccessService;
use App\Services\ReceiptDisplayService;
use App\Services\WhatsAppService;
use App\Support\Timezone;
use App\Support\TransactionId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingController extends Controller
{
    public function __construct(
        protected readonly AuditLogService $auditLogService,
        protected readonly LoyaltyService $loyaltyService,
        protected readonly WhatsAppService $whatsAppService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly ReceiptDisplayService $receiptDisplayService
    ) {}

    /**
     * Show the target settings page
     */
    public function target()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $settings = [
            'monthly_sales_target' => Setting::getForOutlet('monthly_sales_target', $outlet, 0),
        ];

        return Inertia::render('Dashboard/Settings/Target', [
            'settings' => $settings,
        ]);
    }

    /**
     * Update target settings
     */
    public function updateTarget(UpdateSalesTargetRequest $request)
    {
        $validated = $request->validated();

        Setting::setForOutlet(
            'monthly_sales_target',
            $validated['monthly_sales_target'],
            $this->outletAccessService->activeOutlet($request),
            'Target penjualan bulanan'
        );

        return back()->with('success', 'Target berhasil disimpan');
    }

    /**
     * Store profile settings page
     */
    public function storeProfile()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $settings = [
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
        ];

        return Inertia::render('Dashboard/Settings/Store', [
            'settings' => $settings,
        ]);
    }

    /**
     * Update store profile settings
     */
    public function updateStoreProfile(UpdateStoreProfileRequest $request)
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

        return back()->with('success', 'Profil toko berhasil diperbarui');
    }

    /**
     * Halaman Pengaturan Umum: title website, logo web, favicon,
     * nominal cepat, prefix ID transaksi, dan zona waktu. Tiap bagian
     * digating permission access/update-nya sendiri di route + UI.
     * Title website adalah identitas branding yang sama dengan
     * logo/favicon, jadi memakai permission settings-branding-* yang
     * sudah ada, bukan permission baru.
     */
    public function general(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Dashboard/Settings/General', [
            'settings' => [
                'website_title' => Setting::get('website_title') ?: '',
                'web_logo' => $this->brandingUrl(Setting::get('web_logo')),
                'favicon' => $this->brandingUrl(Setting::get('favicon')),
                'transaction_id_prefix' => Setting::get('transaction_id_prefix') ?: '',
                'timezone' => Timezone::current(),
                'shipping_in_revenue' => app(FinancialFlowService::class)->shippingFlags()['in_revenue'],
                'shipping_in_profit' => app(FinancialFlowService::class)->shippingFlags()['in_profit'],
            ],
            'quickCashNominals' => QuickCashNominal::ordered()->get()
                ->map(fn (QuickCashNominal $nominal) => [
                    'id' => $nominal->id,
                    'amount' => (int) $nominal->amount,
                    'sort_order' => (int) $nominal->sort_order,
                    'is_active' => (bool) $nominal->is_active,
                ])
                ->values(),
            'timezoneOptions' => Timezone::choices(),
            'can' => [
                'brandingAccess' => $user->can('settings-branding-access'),
                'brandingUpdate' => $user->can('settings-branding-update'),
                'quickNominalsAccess' => $user->can('settings-quick-nominals-access'),
                'quickNominalsCreate' => $user->can('settings-quick-nominals-create'),
                'quickNominalsUpdate' => $user->can('settings-quick-nominals-update'),
                'quickNominalsDelete' => $user->can('settings-quick-nominals-delete'),
                'quickNominalsReorder' => $user->can('settings-quick-nominals-reorder'),
                'transactionIdAccess' => $user->can('settings-transaction-id-access'),
                'transactionIdUpdate' => $user->can('settings-transaction-id-update'),
                'timezoneAccess' => $user->can('settings-timezone-access'),
                'timezoneUpdate' => $user->can('settings-timezone-update'),
                'financialFlowAccess' => $user->can('settings-financial-flow-access'),
                'financialFlowUpdate' => $user->can('settings-financial-flow-update'),
            ],
        ]);
    }

    public function updateBranding(UpdateBrandingSettingsRequest $request)
    {
        // Hanya ubah title bila field-nya dikirim: submit logo/favicon
        // saja (tanpa website_title) tidak boleh mengosongkan title.
        // Field terkirim kosong = reset ke fallback "Dikasir".
        if ($request->has('website_title')) {
            Setting::set('website_title', $request->validated('website_title'), 'Title website (tab browser)');
        }

        $this->replaceBrandingFile($request, 'web_logo', 'remove_web_logo', 'Logo web');
        $this->replaceBrandingFile($request, 'favicon', 'remove_favicon', 'Favicon');

        $this->auditLogService->log(
            event: 'branding.setting.updated',
            module: 'general_settings',
            auditable: ['target_label' => 'Branding'],
            description: 'Title website / logo web / favicon diperbarui.',
            before: [],
            after: [
                'website_title' => $request->has('website_title') ? $request->validated('website_title') : Setting::get('website_title'),
                'web_logo_changed' => $request->hasFile('web_logo') || $request->boolean('remove_web_logo'),
                'favicon_changed' => $request->hasFile('favicon') || $request->boolean('remove_favicon'),
            ],
        );

        return back()->with('success', 'Branding berhasil diperbarui');
    }

    public function updateFinancialFlow(Request $request, FinancialFlowService $financialFlowService)
    {
        $request->validate([
            'shipping_in_revenue' => 'nullable|boolean',
            'shipping_in_profit' => 'nullable|boolean',
        ]);

        $financialFlowService->updateShippingFlags(
            $request->boolean('shipping_in_revenue', true),
            $request->boolean('shipping_in_profit', false)
        );

        return back()->with('success', 'Aliran keuangan ongkir disimpan. Berlaku untuk transaksi baru.');
    }

    public function updateTransactionId(UpdateTransactionIdSettingsRequest $request)
    {
        $prefix = $request->validated('transaction_id_prefix');

        Setting::set('transaction_id_prefix', $prefix, 'Prefix ID transaksi');

        return back()->with('success', 'Prefix ID transaksi disimpan. Berlaku untuk transaksi baru: '.TransactionId::prefix().'-XXXXXXXXXX');
    }

    public function updateTimezone(UpdateTimezoneSettingsRequest $request)
    {
        Setting::set('timezone', $request->validated('timezone'), 'Zona waktu tampilan');

        return back()->with('success', 'Zona waktu disimpan: '.Timezone::current());
    }

    public function storeQuickCashNominal(SaveQuickCashNominalRequest $request)
    {
        $validated = $request->validated();

        QuickCashNominal::create([
            'amount' => (int) $validated['amount'],
            'is_active' => $request->boolean('is_active', true),
            'sort_order' => (int) QuickCashNominal::max('sort_order') + 1,
        ]);

        return back()->with('success', 'Nominal cepat ditambahkan');
    }

    public function updateQuickCashNominal(SaveQuickCashNominalRequest $request, QuickCashNominal $quickCashNominal)
    {
        $validated = $request->validated();

        $quickCashNominal->update([
            'amount' => (int) $validated['amount'],
            'is_active' => $request->boolean('is_active', (bool) $quickCashNominal->is_active),
        ]);

        return back()->with('success', 'Nominal cepat diperbarui');
    }

    public function destroyQuickCashNominal(QuickCashNominal $quickCashNominal)
    {
        $quickCashNominal->delete();

        return back()->with('success', 'Nominal cepat dihapus');
    }

    public function reorderQuickCashNominal(Request $request, QuickCashNominal $quickCashNominal)
    {
        $validated = $request->validate([
            'direction' => 'required|in:up,down',
        ]);

        DB::transaction(function () use ($quickCashNominal, $validated) {
            $nominals = QuickCashNominal::ordered()->lockForUpdate()->get();

            foreach ($nominals as $index => $nominal) {
                if ((int) $nominal->sort_order !== $index + 1) {
                    $nominal->forceFill(['sort_order' => $index + 1])->save();
                }
            }

            $position = $nominals->search(fn ($nominal) => $nominal->id === $quickCashNominal->id);
            $neighbourPosition = $validated['direction'] === 'up' ? $position - 1 : $position + 1;

            if ($position === false || ! isset($nominals[$neighbourPosition])) {
                return;
            }

            $current = $nominals[$position];
            $neighbour = $nominals[$neighbourPosition];
            $currentOrder = $current->sort_order;
            $current->forceFill(['sort_order' => $neighbour->sort_order])->save();
            $neighbour->forceFill(['sort_order' => $currentOrder])->save();
        });

        return back()->with('success', 'Urutan nominal cepat diubah');
    }

    private function replaceBrandingFile(Request $request, string $key, string $removeKey, string $description): void
    {
        $current = Setting::get($key);

        if ($request->hasFile($key)) {
            $path = $request->file($key)->store('branding', 'public');
            Setting::set($key, $path, $description);
            $this->deleteBrandingFile(is_string($current) ? $current : null);

            return;
        }

        if ($request->boolean($removeKey)) {
            Setting::set($key, null, $description);
            $this->deleteBrandingFile(is_string($current) ? $current : null);
        }
    }

    private function deleteBrandingFile(?string $path): void
    {
        if ($path && ! str_starts_with($path, 'http')) {
            Storage::disk('public')->delete(ltrim($path, '/'));
        }
    }

    private function brandingUrl(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        return str_starts_with($path, 'http') || str_starts_with($path, '/storage')
            ? $path
            : asset('storage/'.ltrim($path, '/'));
    }

    public function printer()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());

        return Inertia::render('Dashboard/Settings/Printer', [
            'settings' => [
                'printer_auto_print' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
                'printer_paper_size' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
                ...$this->receiptDisplayService->settingsForOutlet($outlet),
            ],
        ]);
    }

    public function updatePrinter(UpdatePrinterSettingsRequest $request)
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

        return back()->with('success', 'Pengaturan printer disimpan.');
    }

    public function loyalty()
    {
        return Inertia::render('Dashboard/Settings/Loyalty', [
            'settings' => $this->loyaltyService->settingsPayload(),
        ]);
    }

    public function updateLoyalty(UpdateLoyaltySettingsRequest $request)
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

        return back()->with('success', 'Pengaturan loyalty berhasil disimpan');
    }

    public function whatsapp()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $waStatus = $this->whatsAppService->status($outlet);

        return Inertia::render('Dashboard/Settings/Whatsapp', [
            'settings' => [
                'wa_service_url' => $this->whatsAppService->serviceUrl($outlet),
                'wa_enabled' => Setting::getBoolForOutlet('wa_enabled', $outlet, false),
                'wa_auto_reminder' => Setting::getBoolForOutlet('wa_auto_reminder', $outlet, false),
                'wa_auto_invoice' => Setting::getBoolForOutlet('wa_auto_invoice', $outlet, false),
                'wa_auto_receipt' => Setting::getBoolForOutlet('wa_auto_receipt', $outlet, false),
            ],
            'waStatus' => $waStatus,
            'canViewReceiptLogs' => request()->user()?->can('whatsapp-receipt-logs-access') ?? false,
        ]);
    }

    public function updateWhatsapp(UpdateWhatsappSettingsRequest $request)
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

        return back()->with('success', 'Pengaturan WhatsApp disimpan.');
    }

    /**
     * Log aktivitas pengiriman struk WhatsApp (otomatis/manual,
     * sukses/gagal beserta respons service), terbaru dulu.
     */
    public function whatsappReceiptLogs(Request $request)
    {
        $outlet = $this->outletAccessService->activeOutlet($request);

        // Sistem filter sama seperti riwayat transaksi: pencarian,
        // status, jenis, dan rentang tanggal diterapkan sekaligus
        // lewat panel Filter (draft -> Cari, X untuk reset).
        $filters = [
            'search' => trim($request->string('search')->toString()),
            'status' => in_array($request->string('status')->toString(), ['success', 'failed'], true)
                ? $request->string('status')->toString() : '',
            'type' => in_array($request->string('type')->toString(), ['automatic', 'manual'], true)
                ? $request->string('type')->toString() : '',
            'start_date' => $request->string('start_date')->toString(),
            'end_date' => $request->string('end_date')->toString(),
        ];

        $logs = WhatsappReceiptLog::query()
            ->with(['transaction:id,invoice,grand_total', 'customer:id,name'])
            ->when($outlet, fn ($query) => $query->where(
                fn ($q) => $q->where('outlet_id', $outlet->id)->orWhereNull('outlet_id')
            ))
            ->when($filters['search'] !== '', fn ($query) => $query->where(
                fn ($q) => $q
                    ->where('target_phone', 'like', '%'.$filters['search'].'%')
                    ->orWhereHas('transaction', fn ($t) => $t->where('invoice', 'like', '%'.$filters['search'].'%'))
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%'.$filters['search'].'%'))
            ))
            ->when($filters['status'] !== '', fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['type'] !== '', fn ($query) => $query->where('type', $filters['type']))
            ->when($filters['start_date'] !== '', fn ($query) => $query->whereDate('created_at', '>=', $filters['start_date']))
            ->when($filters['end_date'] !== '', fn ($query) => $query->whereDate('created_at', '<=', $filters['end_date']))
            ->latest()
            ->paginate($request->integer('per_page', 25))
            ->withQueryString();

        return Inertia::render('Dashboard/Settings/WhatsappLogs', [
            'logs' => $logs,
            'filters' => $filters,
        ]);
    }

    public function testWhatsapp(SendWhatsappTestRequest $request)
    {
        $outlet = $this->outletAccessService->activeOutlet($request);

        $result = $this->whatsAppService->sendDetailed(
            $request->validated('target'),
            'Test pesan dari Point of Sales — '.config('app.url'),
            $outlet
        );

        return $this->whatsappActionResponse($request, $result);
    }

    public function startWhatsapp(Request $request)
    {
        $result = $this->whatsAppService->start($this->outletAccessService->activeOutlet($request));

        return $this->whatsappActionResponse($request, $result);
    }

    public function whatsappStatus(Request $request)
    {
        $status = $this->whatsAppService->status($this->outletAccessService->activeOutlet($request));

        return response()->json($status);
    }

    public function disconnectWhatsapp(Request $request)
    {
        $result = $this->whatsAppService->disconnectDetailed($this->outletAccessService->activeOutlet($request));

        return $this->whatsappActionResponse($request, $result);
    }

    /**
     * WhatsApp actions are JSON endpoints called via axios from the settings
     * page. If an Inertia visit ever reaches them (e.g. a stale cached
     * bundle), redirect back with a flash message instead of returning plain
     * JSON, which Inertia rejects with an error modal.
     */
    private function whatsappActionResponse(Request $request, array $result)
    {
        if ($request->header('X-Inertia')) {
            return back()->with(
                ($result['status'] ?? false) ? 'success' : 'error',
                $result['message'] ?? 'Permintaan WhatsApp selesai.'
            );
        }

        return response()->json($result);
    }
}
