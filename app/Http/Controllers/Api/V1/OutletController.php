<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Outlets\CreateOutletAction;
use App\Data\Outlets\CreateOutletData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Outlet\StoreOutletRequest;
use App\Http\Requests\Outlet\UpdateOutletRequest;
use App\Http\Traits\ApiResponder;
use App\Models\Outlet;
use App\Queries\Outlets\OutletQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OutletController extends Controller
{
    use ApiResponder;

    public function __construct(
        protected readonly OutletQuery $outletQuery,
        protected readonly CreateOutletAction $createOutletAction,
    ) {}

    /**
     * GET /api/v1/outlets
     */
    public function listOutlets(Request $request): JsonResponse
    {
        $outlets = $this->outletQuery->accessibleOutlets($request->user());

        return $this->ok($outlets);
    }

    /**
     * POST /api/v1/outlets
     */
    public function storeOutlet(StoreOutletRequest $request): JsonResponse
    {
        $outlet = $this->createOutletAction->execute(
            CreateOutletData::fromArray([...$request->validated(), 'logo' => $request->file('logo')?->store('outlets', 'public')]),
            $request->user(),
        );

        return $this->created($outlet->load(['warehouses' => fn ($query) => $query->orderBy('sort_order')->orderBy('code')]));
    }

    /**
     * PUT /api/v1/outlets/{outlet}
     */
    public function updateOutlet(UpdateOutletRequest $request, Outlet $outlet): JsonResponse
    {
        $this->outletQuery->ensureAccess($request->user(), $outlet);
        $data = $request->validated();

        $isActive = (bool) ($data['is_active'] ?? $outlet->is_active);
        $isSalesEnabled = strtoupper($data['code']) === 'PUSAT'
            ? false
            : (bool) ($data['is_sales_enabled'] ?? $outlet->is_sales_enabled);

        if ((! $isActive || ! $isSalesEnabled) && $this->outletQuery->hasOpenShift($outlet)) {
            throw ValidationException::withMessages([
                'outlet' => 'Tutup semua shift aktif sebelum menonaktifkan outlet atau penjualan.',
            ]);
        }

        $outlet->update([
            'code' => strtoupper($data['code']),
            'name' => $data['name'],
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'website' => $data['website'] ?? null,
            'logo' => $this->storeLogo($request, $outlet),
            'is_active' => $isActive,
            'is_sales_enabled' => $isSalesEnabled,
        ]);

        return $this->ok($outlet->fresh()->load(['warehouses' => fn ($query) => $query->orderBy('sort_order')->orderBy('code')]));
    }

    /**
     * DELETE /api/v1/outlets/{outlet}
     */
    public function destroyOutlet(Request $request, Outlet $outlet): JsonResponse
    {
        $this->outletQuery->ensureAccess($request->user(), $outlet);

        if ($outlet->code === 'PUSAT' || $this->outletQuery->hasOperationalHistory($outlet)) {
            throw ValidationException::withMessages([
                'outlet' => 'Outlet yang sudah digunakan tidak dapat dihapus. Nonaktifkan outlet sebagai gantinya.',
            ]);
        }

        $outlet->delete();

        return $this->noContent();
    }

    private function storeLogo($request, Outlet $outlet): ?string
    {
        if (! $request->file('logo')) {
            return $outlet->logo;
        }

        if ($outlet->logo && ! str_starts_with($outlet->logo, 'http')) {
            Storage::disk('public')->delete($outlet->logo);
        }

        return $request->file('logo')->store('outlets', 'public');
    }
}
