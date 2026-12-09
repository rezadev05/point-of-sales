<?php

namespace App\Jobs;

use App\Models\CustomerCampaignLog;
use App\Models\Outlet;
use App\Services\CrmAutomationService;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Kirim pesan kampanye CRM lewat whatsapp-service.
 *
 * Dijalankan afterResponse pada koneksi sync oleh
 * CrmAutomationService (pola yang sama dengan struk WhatsApp):
 * instalasi Reza hanya menjalankan `php artisan serve` tanpa queue
 * worker, jadi job antrean database tidak akan pernah terkirim.
 * Hasil per penerima selalu tercatat di log kampanye: terkirim,
 * atau gagal beserta alasannya — tidak diam.
 */
class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly string|int $target,
        public readonly string $message,
        public readonly ?int $outletId = null,
        public readonly ?int $campaignLogId = null,
    ) {}

    public function handle(WhatsAppService $whatsAppService, CrmAutomationService $crmAutomationService): void
    {
        $outlet = $this->outletId ? Outlet::find($this->outletId) : null;
        $log = $this->campaignLogId ? CustomerCampaignLog::find($this->campaignLogId) : null;

        // Idempoten: log yang sudah terkirim tidak dikirim ulang bila
        // job terpicu dua kali (mis. afterResponse + terminate).
        // Log yang sudah dihapus/diganti proses ulang juga tidak
        // boleh terkirim: job basi bukan alasan mengirim dobel.
        if ($this->campaignLogId && ! $log) {
            return;
        }

        if ($log?->status === CustomerCampaignLog::STATUS_SENT) {
            return;
        }

        try {
            $result = $whatsAppService->sendDetailed($this->target, $this->message, $outlet);
        } catch (\Throwable $e) {
            $result = [
                'status' => false,
                'message' => 'Gagal mengirim pesan WhatsApp. Coba lagi; bila tetap gagal, hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
                'detail' => $e->getMessage(),
            ];
        }

        if (! $log) {
            return;
        }

        if ($result['status']) {
            $crmAutomationService->markLog($log, CustomerCampaignLog::STATUS_SENT);

            return;
        }

        $crmAutomationService->markLogFailed(
            $log,
            $result['message'] ?? 'Gagal mengirim pesan WhatsApp.',
            $result['detail'] ?? null,
        );
    }
}
