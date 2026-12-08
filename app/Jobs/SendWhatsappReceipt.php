<?php

namespace App\Jobs;

use App\Models\Transaction;
use App\Models\WhatsappReceiptLog;
use App\Services\WhatsappReceiptService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Kirim struk 58mm otomatis setelah transaksi berhasil. Dijalankan
 * afterResponse pada koneksi sync oleh WhatsappReceiptService, jadi
 * checkout kasir tidak menunggu whatsapp-service dan tidak memerlukan
 * queue worker terpisah. Hasilnya selalu tercatat di log pengiriman.
 */
class SendWhatsappReceipt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $transactionId,
    ) {}

    public function handle(WhatsappReceiptService $receiptService): void
    {
        $transaction = Transaction::find($this->transactionId);

        if (! $transaction) {
            return;
        }

        $receiptService->sendForTransaction(
            $transaction,
            WhatsappReceiptLog::TYPE_AUTOMATIC,
        );
    }
}
