<?php

namespace App\Services\Payments;

use App\Exceptions\QrisException;
use App\Models\PaymentSetting;
use App\Models\Transaction;

class QrisGateway
{
    /** Validasi string QRIS statis dari admin panel (kayak kode lama). */
    public static function validateStaticString(?string $qris): ?string
    {
        if (blank($qris) || strlen(trim($qris)) < 20) {
            return 'Format QRIS statis tidak valid.';
        }

        if (! str_contains($qris, '010211')) {
            return 'QRIS bukan QRIS statis (010211 tidak ditemukan).';
        }

        if (! str_contains($qris, '5802ID')) {
            return 'QRIS tidak mengandung country code Indonesia.';
        }

        return null;
    }

    public function createPayment(Transaction $transaction, PaymentSetting $setting, ?int $amount = null, ?string $orderId = null): array
    {
        if (empty($setting->qris_string)) {
            throw new QrisException('QRIS statis belum dikonfigurasi');
        }

        if (($amount ?? $transaction->grand_total) <= 0) {
            throw new QrisException('Nominal QRIS tidak valid');
        }

        $staticQris = $setting->qris_string;
        $amount = (string) intval($amount ?? $transaction->grand_total);

        $dynamicQris = $this->makeDynamicQris($staticQris, $amount);

        return [
            'reference' => $orderId ?? $transaction->invoice,
            'payment_url' => null,
            'qr_string' => $dynamicQris, // STRING QRIS DINAMIS
        ];
    }

    protected function makeDynamicQris(string $qris, string $amount): string
    {
        if (strlen($qris) < 20) {
            throw new QrisException('Format QRIS statis tidak valid');
        }

        if (! str_contains($qris, '010211')) {
            throw new QrisException('QRIS bukan QRIS statis (010211 tidak ditemukan)');
        }

        if (! str_contains($qris, '5802ID')) {
            throw new QrisException('QRIS tidak mengandung country code 5802ID');
        }

        // buang CRC lama
        $qris = substr($qris, 0, -4);

        // ubah static -> dynamic
        $qris = str_replace('010211', '010212', $qris);

        // split sebelum country code
        $parts = explode('5802ID', $qris);

        $nominal = '54'
            .sprintf('%02d', strlen($amount))
            .$amount;

        $payload = trim($parts[0])
            .$nominal
            .'5802ID'
            .trim($parts[1]);

        return $payload.$this->crc16($payload);
    }

    protected function crc16(string $str): string
    {
        $crc = 0xFFFF;

        for ($c = 0; $c < strlen($str); $c++) {
            $crc ^= ord($str[$c]) << 8;
            for ($i = 0; $i < 8; $i++) {
                $crc = ($crc & 0x8000)
                    ? ($crc << 1) ^ 0x1021
                    : $crc << 1;
            }
        }

        return strtoupper(str_pad(dechex($crc & 0xFFFF), 4, '0', STR_PAD_LEFT));
    }
}
