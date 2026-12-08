<?php

namespace App\Services;

use App\Models\TransactionField;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Custom transaction fields (kolom transaksi custom) calculation.
 *
 * Server is authoritative: the cashier only sends
 *   fields = [{id, mode: nominal|percent, value}]
 * Unknown/hidden fields, duplicate ids and disallowed Rp/% modes are
 * rejected. Amounts are computed here in the approved order, inside
 * LoyaltyService::previewCheckout:
 *   subtotal -> voucher/loyalty/manual -> custom reducing fields
 *            -> tax -> custom additive fields -> grand total
 * Reducing percent fields apply sequentially to what remains; additive
 * percent fields apply to the amount left after every reduction.
 */
class TransactionFieldService
{
    /** Visible fields in admin order, for checkout UI / API consumers. */
    public function visibleFields(): Collection
    {
        return TransactionField::visible()->ordered()->get();
    }

    public function serializeVisibleFields(): array
    {
        return $this->visibleFields()
            ->map(fn (TransactionField $field) => [
                'id' => $field->id,
                'name' => $field->name,
                'type' => $field->type,
                'value_mode' => $field->value_mode,
                'default_mode' => $field->defaultMode(),
                'sort_order' => (int) $field->sort_order,
                'legacy_key' => $field->legacy_key,
                'masuk_pendapatan' => (bool) $field->masuk_pendapatan,
                'masuk_profit' => (bool) $field->masuk_profit,
            ])
            ->values()
            ->all();
    }

    /**
     * Validate raw cashier input against field definitions.
     *
     * @param  array<int, array{id:mixed, mode:mixed, value:mixed}>|null  $input
     * @return array<int, array{field:TransactionField, mode:string, value:float}>
     *                                                                             entries in admin sort order, zero-value entries dropped
     */
    public function validateInput(?array $input): array
    {
        if (! $input) {
            return [];
        }

        $fields = TransactionField::whereIn(
            'id',
            collect($input)->pluck('id')->filter(fn ($id) => is_numeric($id))->all()
        )->get()->keyBy('id');

        $entries = [];
        $seen = [];

        foreach (array_values($input) as $index => $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $mode = is_array($item) ? ($item['mode'] ?? null) : null;
            $value = is_array($item) ? ($item['value'] ?? null) : null;

            if (! is_numeric($id) || ! isset($fields[(int) $id])) {
                throw ValidationException::withMessages([
                    "fields.{$index}.id" => 'Kolom transaksi tidak tersedia.',
                ]);
            }

            $field = $fields[(int) $id];

            if (isset($seen[$field->id])) {
                throw ValidationException::withMessages([
                    "fields.{$index}.id" => 'Kolom transaksi tidak boleh dikirim dua kali.',
                ]);
            }
            $seen[$field->id] = true;

            if (! $field->is_visible) {
                throw ValidationException::withMessages([
                    "fields.{$index}.id" => "Kolom {$field->name} tidak tersedia.",
                ]);
            }

            if (! in_array($mode, [TransactionField::MODE_NOMINAL, TransactionField::MODE_PERCENT], true)
                || ! $field->allowsMode($mode)) {
                throw ValidationException::withMessages([
                    "fields.{$index}.mode" => "Kolom {$field->name} tidak mengizinkan mode tersebut.",
                ]);
            }

            if ($value === null || $value === '') {
                $value = 0;
            }

            if (! is_numeric($value) || (float) $value < 0) {
                throw ValidationException::withMessages([
                    "fields.{$index}.value" => "Nilai kolom {$field->name} tidak valid.",
                ]);
            }

            if ($mode === TransactionField::MODE_PERCENT && (float) $value > 100
                && $field->type === TransactionField::TYPE_SUBTRACT) {
                throw ValidationException::withMessages([
                    "fields.{$index}.value" => "Persentase kolom {$field->name} tidak boleh lebih dari 100%.",
                ]);
            }

            if ((float) $value <= 0) {
                continue;
            }

            $entries[] = [
                'field' => $field,
                'mode' => $mode,
                'value' => (float) $value,
            ];
        }

        usort(
            $entries,
            fn ($a, $b) => [$a['field']->sort_order, $a['field']->id]
                <=> [$b['field']->sort_order, $b['field']->id]
        );

        return $entries;
    }

    /**
     * Compute amounts for validated entries.
     *
     * @param  array<int, array{field:TransactionField, mode:string, value:float}>  $entries
     * @param  int  $afterExistingReductions  amount left after voucher/loyalty/manual
     * @return array{entries:array, reducing_total:int, additive_total:int, after_reducing:int}
     *                                                                                          entries gain an `amount` key; snapshot-ready
     */
    public function calculate(array $entries, int $afterExistingReductions): array
    {
        $remaining = max(0, $afterExistingReductions);
        $reducingTotal = 0;

        foreach ($entries as &$entry) {
            if ($entry['field']->type !== TransactionField::TYPE_SUBTRACT) {
                continue;
            }

            $amount = $entry['mode'] === TransactionField::MODE_PERCENT
                ? (int) floor($remaining * $entry['value'] / 100)
                : (int) floor($entry['value']);
            $amount = min($amount, $remaining);

            $entry['amount'] = $amount;
            $remaining -= $amount;
            $reducingTotal += $amount;
        }
        unset($entry);

        $additiveBase = $remaining;
        $additiveTotal = 0;

        foreach ($entries as &$entry) {
            if ($entry['field']->type !== TransactionField::TYPE_ADD) {
                continue;
            }

            $amount = $entry['mode'] === TransactionField::MODE_PERCENT
                ? (int) floor($additiveBase * $entry['value'] / 100)
                : (int) floor($entry['value']);

            $entry['amount'] = $amount;
            $additiveTotal += $amount;
        }
        unset($entry);

        return [
            'entries' => $entries,
            'reducing_total' => $reducingTotal,
            'additive_total' => $additiveTotal,
            'after_reducing' => $remaining,
        ];
    }

    /** Snapshot rows for transaction_adjustments. */
    public function snapshotRows(array $calculatedEntries): array
    {
        return collect($calculatedEntries)
            ->map(fn (array $entry) => [
                'transaction_field_id' => $entry['field']->id,
                'field_name' => $entry['field']->name,
                'field_type' => $entry['field']->type,
                'value_mode' => $entry['mode'],
                'input_value' => $entry['value'],
                'amount' => (int) ($entry['amount'] ?? 0),
                'sort_order' => (int) $entry['field']->sort_order,
                'legacy_key' => $entry['field']->legacy_key,
                // Snapshot flag aliran keuangan: mengubah flag kolom
                // nanti tidak mengubah laporan transaksi ini.
                'masuk_pendapatan' => (bool) $entry['field']->masuk_pendapatan,
                'masuk_profit' => (bool) $entry['field']->masuk_profit,
            ])
            ->values()
            ->all();
    }
}
