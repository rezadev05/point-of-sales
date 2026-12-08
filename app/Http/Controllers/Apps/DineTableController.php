<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\DineTable\SaveDineTableRequest;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\DineArea;
use App\Models\DineSession;
use App\Models\DiningTable;
use App\Models\PaymentSetting;
use App\Queries\Dine\DineTableQuery;
use App\Services\DineSessionService;
use App\Services\TransactionFieldService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class DineTableController extends Controller
{
    public function __construct(
        protected readonly DineTableQuery $dineTableQuery,
        protected readonly DineSessionService $sessions,
    ) {}

    public function index(Request $request)
    {
        $outlet = $this->dineTableQuery->activeOutlet($request);
        $query = $this->dineTableQuery->visibleTablesQuery($outlet);

        $this->dineTableQuery->applyAreaFilter($query, $request);

        if ($request->input('is_active') === 'active') {
            $query->where('is_active', true);
        } elseif ($request->input('is_active') === 'inactive') {
            $query->where('is_active', false);
        }

        if ($request->input('occupancy') === 'available') {
            $query->whereDoesntHave('sessions', fn ($session) => $session->where('status', DineSession::STATUS_OPEN));
        } elseif ($request->input('occupancy') === 'occupied') {
            $query->whereHas('sessions', fn ($session) => $session->where('status', DineSession::STATUS_OPEN));
        }

        $tables = $query->orderBy('dine_area_id')->orderBy('sort_order')->get();
        $occupancy = $this->sessions->occupancyForTables($tables);

        $tables->each(function (DiningTable $table) use ($occupancy) {
            $table->setAttribute('occupancy', $occupancy[$table->id] ?? null);
        });

        $sessions = DineSession::with([
            'table:id,name',
            'bills.items.product:id,title',
            'bills.items.modifiers',
            'bills.items.voidedBy:id,name',
        ])
            ->whereIn('dine_table_id', $tables->pluck('id'))
            ->where('status', DineSession::STATUS_OPEN)
            ->get();

        $areas = DineArea::whereNull('outlet_id')
            ->when($outlet, fn ($query) => $query->orWhere('outlet_id', $outlet->id))
            ->orderBy('sort_order')
            ->get();

        $paymentSetting = PaymentSetting::forOutlet($outlet);

        $customers = Customer::with([
            'vouchers' => fn ($query) => $query->where('is_active', true)->where('is_used', false),
        ])->orderBy('name')->get();

        // Voucher any_member tidak punya customer_id, jadi tidak ikut
        // eager load relasi: tempelkan hanya ke customer member loyalty,
        // non-member tidak melihatnya di dropdown settlement.
        $anyMemberVouchers = CustomerVoucher::query()
            ->where('member_scope', CustomerVoucher::SCOPE_ANY_MEMBER)
            ->where('is_active', true)
            ->where('is_used', false)
            ->get();
        if ($anyMemberVouchers->isNotEmpty()) {
            $customers->each(function (Customer $customer) use ($anyMemberVouchers) {
                if ($customer->is_loyalty_member) {
                    $customer->setRelation(
                        'vouchers',
                        $customer->vouchers->concat($anyMemberVouchers)->values()
                    );
                }
            });
        }

        return Inertia::render('Dashboard/DineIn/Tables/Index', [
            'tables' => $tables,
            'areas' => $areas,
            'sessions' => $sessions,
            'customers' => $customers,
            'paymentGateways' => $paymentSetting?->enabledGateways($outlet) ?? [],
            'defaultPaymentGateway' => $paymentSetting?->default_gateway ?? 'cash',
            'bankAccounts' => BankAccount::active()->forOutlet($outlet)->ordered()->get(),
            'transactionFields' => app(TransactionFieldService::class)->serializeVisibleFields(),
            'filters' => [
                'area_id' => $request->area_id,
                'is_active' => $request->input('is_active', 'all'),
                'occupancy' => $request->input('occupancy', 'all'),
            ],
            // Flash harus sampai ke halaman: penolakan server (mis. hapus
            // meja yang sudah dibuka) berbentuk redirect back + flash error,
            // yang bagi Inertia adalah kunjungan sukses. Tanpa prop ini
            // pesan error tidak pernah tampil dan toast sukses hardcoded
            // di frontend menyesatkan.
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    public function store(SaveDineTableRequest $request)
    {
        $validated = $request->validated();

        $validated['token'] = (string) Str::uuid();
        $this->dineTableQuery->validateAreaAccess($validated['dine_area_id'] ?? null, $request);

        DiningTable::create($validated);

        return back()->with('success', 'Meja berhasil ditambahkan.');
    }

    public function update(SaveDineTableRequest $request, DiningTable $dineTable)
    {
        $validated = $request->validated();
        $this->dineTableQuery->validateAreaAccess($validated['dine_area_id'] ?? null, $request);

        $dineTable->update($validated);

        // Seret denah menampilkan toast-nya sendiri ("Posisi meja
        // diperbarui."); flash sukses di sini akan ikut tampil sebagai
        // toast kedua di halaman meja, jadi lewati untuk permintaan silent.
        if ($request->boolean('silent')) {
            return back();
        }

        return back()->with('success', 'Meja berhasil diperbarui.');
    }

    public function destroy(DiningTable $dineTable)
    {
        abort_unless($this->dineTableQuery->ownsTable(request()->user(), $dineTable), 404);

        if ($dineTable->sessions()->exists()) {
            return back()->with('error', 'Meja memiliki riwayat sesi dan tidak dapat dihapus.');
        }

        $dineTable->delete();

        return back()->with('success', 'Meja berhasil dihapus.');
    }

    public function qr(Request $request, DiningTable $dineTable)
    {
        abort_unless($this->dineTableQuery->ownsTable(request()->user(), $dineTable), 404);
        // URL memakai host dari request yang sedang dibuka admin, bukan
        // config('app.url') yang di instalasi lokal bernilai http://localhost
        // dan tidak bisa dibuka dari HP tamu yang memindai QR ini.
        $baseUrl = $request->getSchemeAndHttpHost() ?: config('app.url');
        $url = $baseUrl.'/dine/'.$dineTable->token;

        // SVG, bukan PNG: formatter PNG simple-qrcode memakai Imagick dan
        // melempar 500 bila ekstensi imagick tidak terpasang, sementara
        // backend SVG tidak butuh ekstensi gambar apa pun.
        $svg = QrCode::format('svg')
            ->size(300)
            ->margin(2)
            ->generate($url);

        // Halaman QR: background hitam, QR di tengah dalam card putih —
        // QR harus tetap di atas putih dengan quiet zone agar bisa di-scan.
        return view('dine.qr', [
            'table' => $dineTable,
            'svg' => $svg,
        ]);
    }
}
