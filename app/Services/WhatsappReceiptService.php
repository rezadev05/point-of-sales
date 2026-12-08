<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Jobs\SendWhatsappReceipt;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\WhatsappReceiptLog;

/**
 * Kirim struk 58mm (gambar PNG lebar 384px) ke WhatsApp pelanggan.
 *
 * Hanya format gambar 58mm yang dikirim — tidak ada pilihan
 * 80mm/PDF/teks. Setiap percobaan kirim (otomatis maupun manual)
 * dicatat di whatsapp_receipt_logs beserta respons/alasan gagal dari
 * service. Pengiriman tidak pernah melempar exception ke pemanggil:
 * transaksi yang sudah berhasil tidak boleh gagal karena WhatsApp
 * bermasalah.
 */
class WhatsappReceiptService
{
    public function __construct(
        private readonly WhatsAppService $whatsAppService,
        private readonly ThermalPrintService $thermalPrintService,
        private readonly ReceiptImageService $receiptImageService,
    ) {}

    /**
     * Normalisasi nomor ke format internasional tanpa tanda +:
     * 0812-3456-7890 -> 6281234567890, +62 812... -> 62812...,
     * 812... -> 62812... Mengembalikan null bila tidak masuk akal
     * sebagai nomor WhatsApp.
     */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        // Nomor Indonesia format internasional: 62 + 9..13 digit.
        if (! preg_match('/^62\d{9,13}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    /**
     * Teks struk 58mm (referensi isi gambar, disimpan di log).
     */
    public function receiptMessage(Transaction $transaction): string
    {
        return trim($this->thermalPrintService->generateReceiptText($transaction, '58mm'));
    }

    /**
     * Gambar PNG struk 58mm yang benar-benar dikirim ke WhatsApp,
     * lengkap dengan logo/QRIS/barcode sesuai pengaturan struk.
     */
    public function receiptImagePng(Transaction $transaction): string
    {
        return $this->receiptImageService->renderPng($transaction);
    }

    public function autoSendEnabled(?Outlet $outlet = null): bool
    {
        return Setting::getBoolForOutlet('wa_auto_receipt', $outlet, false);
    }

    /**
     * Picu kirim otomatis setelah transaksi berhasil. Hanya transaksi
     * lunas (paid) yang dikirim: piutang/pending/gagal tidak. Pengiriman
     * dijalankan setelah respons terkirim ke kasir (job sync
     * afterResponse) agar checkout tidak menunggu service WhatsApp dan
     * tidak butuh queue worker terpisah.
     */
    public function queueAutomaticIfEnabled(Transaction $transaction): void
    {
        try {
            $outlet = $this->outletFor($transaction);

            if (! $this->autoSendEnabled($outlet)) {
                return;
            }

            if ($transaction->payment_status !== PaymentStatus::Paid) {
                return;
            }

            SendWhatsappReceipt::dispatch($transaction->id)
                ->onConnection('sync')
                ->afterResponse();
        } catch (\Throwable) {
            // Pengiriman struk tidak boleh menggagalkan transaksi.
        }
    }

    /**
     * Kirim struk 58mm sekarang juga dan catat log-nya. $targetOverride
     * dipakai kirim manual bila nomor pelanggan kosong/ingin diganti.
     *
     * @return array{status: bool, message: string, log: WhatsappReceiptLog}
     */
    public function sendForTransaction(
        Transaction $transaction,
        string $type = WhatsappReceiptLog::TYPE_MANUAL,
        ?string $targetOverride = null,
    ): array {
        $transaction->loadMissing(['customer', 'warehouse.outlet']);
        $outlet = $this->outletFor($transaction);
        $rawTarget = filled($targetOverride)
            ? $targetOverride
            : $transaction->customer?->no_telp;
        $target = self::normalizePhone($rawTarget);
        $message = $this->receiptMessage($transaction);

        $log = new WhatsappReceiptLog([
            'transaction_id' => $transaction->id,
            'outlet_id' => $outlet?->id,
            'customer_id' => $transaction->customer_id,
            'target_phone' => $target,
            'type' => $type,
            'status' => WhatsappReceiptLog::STATUS_FAILED,
            'message' => $message,
        ]);

        try {
            if ($target === null) {
                $reason = filled($rawTarget)
                    ? 'Nomor WhatsApp pelanggan tidak valid: '.$rawTarget
                    : 'Pelanggan tidak memiliki nomor telepon/WhatsApp.';
                $log->response = $reason;
                $log->save();

                return ['status' => false, 'message' => $reason, 'log' => $log];
            }

            if (! $this->whatsAppService->isAvailable($outlet)) {
                $reason = 'WhatsApp Gateway nonaktif. Aktifkan di Pengaturan > WhatsApp terlebih dahulu.';
                $log->response = $reason;
                $log->save();

                return ['status' => false, 'message' => $reason, 'log' => $log];
            }

            $png = $this->receiptImagePng($transaction);
            $result = $this->whatsAppService->sendMediaDetailed(
                $target,
                base64_encode($png),
                'struk-'.$transaction->invoice.'.png',
                'Struk pembayaran '.$transaction->invoice,
                $outlet,
            );

            $log->status = $result['status']
                ? WhatsappReceiptLog::STATUS_SUCCESS
                : WhatsappReceiptLog::STATUS_FAILED;
            $log->response = $result['message'];
            $log->save();

            return [
                'status' => (bool) $result['status'],
                'message' => $result['status']
                    ? 'Struk 58mm terkirim ke WhatsApp '.$target.'.'
                    : $result['message'],
                'log' => $log,
            ];
        } catch (\Throwable $e) {
            $reason = 'Gagal mengirim struk WhatsApp: '.$e->getMessage();
            $log->response = $reason;
            $log->save();

            return ['status' => false, 'message' => $reason, 'log' => $log];
        }
    }

    private function outletFor(Transaction $transaction): ?Outlet
    {
        $transaction->loadMissing('warehouse.outlet');

        return $transaction->warehouse?->outlet;
    }
}
