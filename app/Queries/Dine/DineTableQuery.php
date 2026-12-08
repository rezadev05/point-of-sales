<?php

namespace App\Queries\Dine;

use App\Models\DineArea;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\User;
use App\Services\OutletAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DineTableQuery
{
    public function __construct(
        private readonly OutletAccessService $outletAccessService,
    ) {}

    /**
     * Query meja yang boleh tampil untuk outlet aktif.
     *
     * Meja tanpa area (dine_area_id null — pilihan "Tanpa Area" di form
     * meja) harus tetap tampil agar bisa dilihat/diedit/dihapus/dipindah
     * ke area. whereHas('area', ...) saja membuangnya karena relasi area
     * kosong, sehingga meja seperti itu hilang dari halaman. Meja berarea
     * tetap dibatasi scope outlet area-nya (area tanpa outlet = global).
     */
    public function visibleTablesQuery(?Outlet $outlet): Builder
    {
        return DiningTable::with('area')->where(function ($query) use ($outlet) {
            $query->whereNull('dine_area_id')
                ->orWhereHas('area', function ($query) use ($outlet) {
                    $query->whereNull('outlet_id');
                    if ($outlet) {
                        $query->orWhere('outlet_id', $outlet->id);
                    }
                });
        });
    }

    /**
     * Filter area dari request: area_id=<id> untuk area tertentu,
     * area_id=none khusus meja tanpa area.
     */
    public function applyAreaFilter(Builder $query, Request $request): void
    {
        if ($request->input('area_id') === 'none') {
            $query->whereNull('dine_area_id');
        } elseif ($request->filled('area_id')) {
            $query->where('dine_area_id', $request->area_id);
        }
    }

    public function listForRequest(Request $request): array
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $query = $this->visibleTablesQuery($outlet);

        $this->applyAreaFilter($query, $request);

        if ($request->input('is_active') === 'active') {
            $query->where('is_active', true);
        } elseif ($request->input('is_active') === 'inactive') {
            $query->where('is_active', false);
        }

        $tables = $query->orderBy('dine_area_id')->orderBy('sort_order')->get();
        $areas = DineArea::whereNull('outlet_id')
            ->when($outlet, fn ($query) => $query->orWhere('outlet_id', $outlet->id))
            ->orderBy('sort_order')
            ->get();

        return [
            'tables' => $tables,
            'areas' => $areas,
            'filters' => [
                'area_id' => $request->area_id,
                'is_active' => $request->input('is_active', 'all'),
            ],
        ];
    }

    public function activeOutlet(Request $request): ?Outlet
    {
        return $this->outletAccessService->activeOutlet($request);
    }

    public function ownsTable(User $user, DiningTable $table): bool
    {
        return Gate::forUser($user)->allows('view', $table);
    }

    public function validateAreaAccess(?int $areaId, Request $request): void
    {
        if (! $areaId) {
            return;
        }

        $area = DineArea::findOrFail($areaId);
        abort_unless($this->ownsArea($request->user(), $area), 404);
    }

    public function ownsArea(User $user, DineArea $area): bool
    {
        return Gate::forUser($user)->allows('view', $area);
    }
}
