<?php

namespace App\Support;

class CartLineSignature
{
    public static function make(array $modifierIds, ?string $note, array $quantities = []): string
    {
        $ids = collect($modifierIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->map(function (int $id) use ($quantities) {
                $qty = max(1, (int) ($quantities[$id] ?? $quantities[(string) $id] ?? 1));

                return $qty > 1 ? $id.'x'.$qty : (string) $id;
            })
            ->values()
            ->implode(',');

        $normalizedNote = trim(preg_replace('/\s+/', ' ', (string) $note) ?? '');

        return sha1($ids.'|'.$normalizedNote);
    }
}
