<?php

namespace App\Data\SalesReturn;

final readonly class CreateSalesReturnItemData
{
    /**
     * @param  array<int, array{transaction_detail_modifier_id:int, qty_return:int}>  $modifiers
     */
    public function __construct(
        public int $transactionDetailId,
        public int $qtyReturn,
        public ?string $returnReason,
        public bool $restockToInventory = true,
        public array $modifiers = [],
    ) {}

    public static function fromArray(array $item): self
    {
        return new self(
            transactionDetailId: (int) $item['transaction_detail_id'],
            qtyReturn: (int) ($item['qty_return'] ?? 0),
            returnReason: $item['return_reason'] ?? null,
            restockToInventory: (bool) ($item['restock_to_inventory'] ?? true),
            modifiers: array_map(fn (array $modifier) => [
                'transaction_detail_modifier_id' => (int) $modifier['transaction_detail_modifier_id'],
                'qty_return' => (int) ($modifier['qty_return'] ?? 0),
            ], $item['modifiers'] ?? []),
        );
    }
}
