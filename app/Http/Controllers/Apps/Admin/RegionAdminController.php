<?php

namespace App\Http\Controllers\Apps\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Laravolt\Indonesia\Models\City;
use Laravolt\Indonesia\Models\District;
use Laravolt\Indonesia\Models\Province;
use Laravolt\Indonesia\Models\Village;

/**
 * Admin data wilayah (provinsi → kabupaten/kota → kecamatan → kelurahan/desa).
 *
 * Kode wilayah TIDAK diisi admin: kode dibuat otomatis mengikuti pola induk
 * (provinsi 2 digit, kabupaten kode provinsi + 2 digit, kecamatan kode
 * kabupaten + 2 digit, kelurahan kode kecamatan + 4 digit) dan tidak bisa
 * diubah saat edit, karena relasi antarwilayah dan data pelanggan memakai
 * kode tersebut. Edit hanya mengubah nama; nama snapshot di pelanggan yang
 * memakai kode itu ikut diperbarui agar tetap konsisten.
 */
class RegionAdminController extends Controller
{
    /**
     * @var array<string, array{model: class-string, label: string, parent: ?string, parent_key: ?string, child: ?string, child_relation: ?string, suffix_length: int, customer_code: string, customer_name: string}>
     */
    private const LEVELS = [
        'province' => [
            'model' => Province::class,
            'label' => 'Provinsi',
            'parent' => null,
            'parent_key' => null,
            'child' => 'regency',
            'child_relation' => 'cities',
            'suffix_length' => 2,
            'customer_code' => 'province_id',
            'customer_name' => 'province_name',
        ],
        'regency' => [
            'model' => City::class,
            'label' => 'Kabupaten/Kota',
            'parent' => 'province',
            'parent_key' => 'province_code',
            'child' => 'district',
            'child_relation' => 'districts',
            'suffix_length' => 2,
            'customer_code' => 'regency_id',
            'customer_name' => 'regency_name',
        ],
        'district' => [
            'model' => District::class,
            'label' => 'Kecamatan',
            'parent' => 'regency',
            'parent_key' => 'city_code',
            'child' => 'village',
            'child_relation' => 'villages',
            'suffix_length' => 2,
            'customer_code' => 'district_id',
            'customer_name' => 'district_name',
        ],
        'village' => [
            'model' => Village::class,
            'label' => 'Kelurahan/Desa',
            'parent' => 'district',
            'parent_key' => 'district_code',
            'child' => null,
            'child_relation' => null,
            'suffix_length' => 4,
            'customer_code' => 'village_id',
            'customer_name' => 'village_name',
        ],
    ];

    public function index(Request $request)
    {
        $validated = $request->validate([
            'level' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::LEVELS))],
            'parent' => ['nullable', 'string', 'max:10'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'in:10,25,50,100'],
        ]);

        $level = $validated['level'] ?? 'province';
        $config = self::LEVELS[$level];
        $parent = null;
        $breadcrumb = [];

        if ($config['parent'] !== null) {
            $parentModel = self::LEVELS[$config['parent']]['model'];
            $parent = $parentModel::where('code', $validated['parent'] ?? '')->first();

            if (! $parent) {
                return redirect()->route('regions.index')
                    ->with('error', 'Induk wilayah tidak ditemukan. Kembali ke daftar provinsi.');
            }

            $breadcrumb = $this->breadcrumb($config['parent'], $parent);
        }

        $query = $config['model']::query()
            ->when($config['parent_key'], fn ($q) => $q->where($config['parent_key'], $parent->code))
            ->when($validated['search'] ?? null, fn ($q, $search) => $q->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name');

        if ($config['child_relation']) {
            $query->withCount($config['child_relation']);
        }

        $items = $query->paginate($validated['per_page'] ?? 10)->withQueryString();

        $customerCounts = Customer::query()
            ->whereIn($config['customer_code'], $items->pluck('code'))
            ->select($config['customer_code'].' as code')
            ->selectRaw('COUNT(*) as total')
            ->groupBy($config['customer_code'])
            ->pluck('total', 'code');

        $items->through(fn ($item) => [
            'code' => (string) $item->code,
            'name' => $item->name,
            'children_count' => $config['child_relation']
                ? (int) $item->{$config['child_relation'].'_count'}
                : 0,
            'customers_count' => (int) ($customerCounts[(string) $item->code] ?? 0),
        ]);

        return Inertia::render('Dashboard/Settings/Regions', [
            'level' => $level,
            'levelLabel' => $config['label'],
            'childLevel' => $config['child'],
            'childLabel' => $config['child'] ? self::LEVELS[$config['child']]['label'] : null,
            'parent' => $parent ? [
                'level' => $config['parent'],
                'code' => (string) $parent->code,
                'name' => $parent->name,
            ] : null,
            'breadcrumb' => $breadcrumb,
            'items' => $items,
            'filters' => [
                'search' => $validated['search'] ?? '',
                'parent' => $parent ? (string) $parent->code : null,
            ],
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'level' => ['required', 'string', 'in:'.implode(',', array_keys(self::LEVELS))],
            'parent_code' => ['nullable', 'string', 'max:10'],
            'name' => ['required', 'string', 'max:255'],
        ], [
            'name.required' => 'Nama wilayah wajib diisi.',
        ]);

        $level = $validated['level'];
        $config = self::LEVELS[$level];
        $parent = null;

        if ($config['parent'] !== null) {
            $parentModel = self::LEVELS[$config['parent']]['model'];
            $parent = $parentModel::where('code', $validated['parent_code'] ?? '')->first();

            if (! $parent) {
                return back()->with('error', 'Induk wilayah tidak ditemukan. Muat ulang halaman lalu coba lagi.');
            }
        }

        $code = $this->nextCode($level, $parent?->code);

        if ($code === null) {
            return back()->with('error', 'Kode '.$config['label'].' sudah habis, tidak dapat menambah data baru.');
        }

        $attributes = [
            'code' => $code,
            'name' => $this->normalizeName($validated['name']),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($config['parent_key']) {
            $attributes[$config['parent_key']] = $parent->code;
        }

        $config['model']::create($attributes);

        return back()->with('success', $config['label'].' berhasil ditambahkan.');
    }

    public function update(Request $request, string $level, string $code)
    {
        $config = self::LEVELS[$level];

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ], [
            'name.required' => 'Nama wilayah wajib diisi.',
        ]);

        $region = $config['model']::where('code', $code)->first();

        if (! $region) {
            return back()->with('error', $config['label'].' tidak ditemukan.');
        }

        $name = $this->normalizeName($validated['name']);

        DB::transaction(function () use ($config, $region, $name) {
            $region->forceFill(['name' => $name, 'updated_at' => now()])->save();

            // Nama wilayah di pelanggan adalah snapshot; samakan agar
            // tampilan pelanggan tidak memakai nama lama.
            Customer::where($config['customer_code'], $region->code)
                ->update([$config['customer_name'] => $name]);
        });

        return back()->with('success', $config['label'].' berhasil diperbarui.');
    }

    public function destroy(string $level, string $code)
    {
        $config = self::LEVELS[$level];

        $region = $config['model']::where('code', $code)->first();

        if (! $region) {
            return back()->with('error', $config['label'].' tidak ditemukan.');
        }

        if ($config['child_relation'] && $region->{$config['child_relation']}()->exists()) {
            $childLabel = self::LEVELS[$config['child']]['label'];

            return back()->with('error', $config['label'].' tidak dapat dihapus karena masih memiliki '.$childLabel.' di bawahnya. Hapus '.$childLabel.' terlebih dahulu.');
        }

        if (Customer::where($config['customer_code'], $region->code)->exists()) {
            return back()->with('error', $config['label'].' tidak dapat dihapus karena masih dipakai data pelanggan.');
        }

        try {
            $region->delete();
        } catch (QueryException) {
            return back()->with('error', $config['label'].' tidak dapat dihapus karena masih terhubung dengan data lain.');
        }

        return back()->with('success', $config['label'].' berhasil dihapus.');
    }

    /**
     * Rantai induk dari provinsi sampai induk langsung level saat ini.
     *
     * @return array<int, array{level: string, code: string, name: string, label: string}>
     */
    private function breadcrumb(string $level, $region): array
    {
        $chain = [];
        $currentLevel = $level;
        $current = $region;

        while ($current) {
            $config = self::LEVELS[$currentLevel];
            array_unshift($chain, [
                'level' => $currentLevel,
                'code' => (string) $current->code,
                'name' => $current->name,
                'label' => $config['label'],
            ]);

            if ($config['parent'] === null) {
                break;
            }

            $parentModel = self::LEVELS[$config['parent']]['model'];
            $current = $parentModel::where('code', $current->{$config['parent_key']})->first();
            $currentLevel = $config['parent'];
        }

        return $chain;
    }

    /**
     * Kode berikutnya: awalan kode induk + nomor urut terbesar + 1,
     * dilewati bila sudah dipakai. Null bila ruang kode habis.
     */
    private function nextCode(string $level, ?string $parentCode): ?string
    {
        $config = self::LEVELS[$level];
        $prefix = $parentCode ?? '';
        $suffixLength = $config['suffix_length'];
        $max = (10 ** $suffixLength) - 1;

        $query = $config['model']::query();
        if ($config['parent_key']) {
            $query->where($config['parent_key'], $parentCode);
        }

        $used = $query->pluck('code')
            ->map(fn ($code) => (int) substr((string) $code, strlen($prefix)))
            ->all();

        $next = $used === [] ? 1 : max($used) + 1;

        while ($next <= $max && in_array($next, $used, true)) {
            $next++;
        }

        if ($next > $max) {
            return null;
        }

        return $prefix.str_pad((string) $next, $suffixLength, '0', STR_PAD_LEFT);
    }

    private function normalizeName(string $name): string
    {
        return mb_strtoupper(trim($name));
    }
}
