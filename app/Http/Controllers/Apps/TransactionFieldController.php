<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\TransactionField;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Admin management of custom transaction fields (kolom transaksi custom).
 * Permissions: transaction-fields-access/create/update/delete/reorder
 * (route middleware + UI gating). Columns move up/down; sort_order
 * drives checkout input order and receipt snapshot lines.
 */
class TransactionFieldController extends Controller
{
    public function index(Request $request)
    {
        return Inertia::render('Dashboard/Settings/TransactionFields', [
            'fields' => TransactionField::ordered()->get(),
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
            'can' => [
                'create' => $request->user()->can('transaction-fields-create'),
                'update' => $request->user()->can('transaction-fields-update'),
                'delete' => $request->user()->can('transaction-fields-delete'),
                'reorder' => $request->user()->can('transaction-fields-reorder'),
                'financialFlow' => $request->user()->can('settings-financial-flow-update'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateField($request);

        DB::transaction(function () use ($validated) {
            TransactionField::create([
                ...$validated,
                'sort_order' => (int) TransactionField::max('sort_order') + 1,
            ]);
        });

        return redirect()->back()->with('success', 'Kolom transaksi berhasil ditambahkan.');
    }

    public function update(Request $request, TransactionField $transactionField)
    {
        $transactionField->update($this->validateField($request, $transactionField));

        return redirect()->back()->with('success', 'Kolom transaksi berhasil diperbarui.');
    }

    public function destroy(TransactionField $transactionField)
    {
        // Old transactions keep snapshot rows (adjustments.field_id is
        // nullOnDelete); only the definition disappears.
        $transactionField->delete();

        return redirect()->back()->with('success', 'Kolom transaksi berhasil dihapus.');
    }

    public function reorder(Request $request, TransactionField $transactionField)
    {
        $validated = $request->validate([
            'direction' => 'required|in:up,down',
        ]);

        $moved = false;

        DB::transaction(function () use ($transactionField, $validated, &$moved) {
            $fields = TransactionField::ordered()->lockForUpdate()->get();

            foreach ($fields as $index => $field) {
                if ((int) $field->sort_order !== $index + 1) {
                    $field->forceFill(['sort_order' => $index + 1])->save();
                }
            }

            $position = $fields->search(fn ($field) => $field->id === $transactionField->id);
            $neighbourPosition = $validated['direction'] === 'up'
                ? $position - 1
                : $position + 1;

            if ($position === false || ! isset($fields[$neighbourPosition])) {
                return;
            }

            $current = $fields[$position];
            $neighbour = $fields[$neighbourPosition];
            $currentOrder = $current->sort_order;
            $current->forceFill(['sort_order' => $neighbour->sort_order])->save();
            $neighbour->forceFill(['sort_order' => $currentOrder])->save();
            $moved = true;
        });

        $directionLabel = $validated['direction'] === 'up' ? 'atas' : 'bawah';

        if (! $moved) {
            return redirect()->back()->with(
                'error',
                "Kolom transaksi tidak dapat dipindahkan ke {$directionLabel}."
            );
        }

        return redirect()->back()->with(
            'success',
            "Kolom transaksi berhasil dipindahkan ke {$directionLabel}."
        );
    }

    private function validateField(Request $request, ?TransactionField $existing = null): array
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'type' => 'required|in:add,subtract',
            'value_mode' => 'required|in:nominal,percent,both',
            'is_visible' => 'nullable|boolean',
            'masuk_pendapatan' => 'nullable|boolean',
            'masuk_profit' => 'nullable|boolean',
        ]);

        $validated['is_visible'] = $request->boolean('is_visible', true);

        // Flag aliran keuangan hanya boleh diubah pemegang permission
        // khusus; selain itu pakai nilai lama/default per tipe kolom.
        if ($request->user()->can('settings-financial-flow-update')) {
            $validated['masuk_pendapatan'] = $request->boolean(
                'masuk_pendapatan',
                $existing?->masuk_pendapatan ?? true
            );
            $validated['masuk_profit'] = $request->boolean(
                'masuk_profit',
                $existing?->masuk_profit ?? ($validated['type'] === TransactionField::TYPE_SUBTRACT)
            );
        } else {
            $validated['masuk_pendapatan'] = $existing?->masuk_pendapatan ?? true;
            $validated['masuk_profit'] = $existing?->masuk_profit
                ?? ($validated['type'] === TransactionField::TYPE_SUBTRACT);
        }

        return $validated;
    }
}
