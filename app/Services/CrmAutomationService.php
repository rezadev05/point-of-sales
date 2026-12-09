<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\CustomerCampaign;
use App\Models\CustomerCampaignLog;
use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CrmAutomationService
{
    // WhatsAppService wajib (bukan nullable ber-default): container
    // Laravel mengisi null untuk parameter nullable ber-default,
    // sehingga kampanye selalu menganggap service tidak tersedia
    // padahal jalur struk (dependensi wajib) berhasil mengirim.
    public function __construct(
        private readonly CustomerSegmentationService $segmentationService,
        private readonly WhatsAppService $whatsAppService
    ) {}

    public function audienceOptions(): array
    {
        return [
            'customer_types' => [
                ['value' => 'all', 'label' => 'Semua Customer'],
                ['value' => 'member', 'label' => 'Loyalty Member'],
                ['value' => 'non_member', 'label' => 'Non Member'],
            ],
            'receivable_statuses' => [
                ['value' => 'all', 'label' => 'Semua Status Piutang'],
                ['value' => 'has_receivable', 'label' => 'Punya Piutang'],
                ['value' => 'overdue', 'label' => 'Piutang Overdue'],
                ['value' => 'due_soon', 'label' => 'Jatuh Tempo H-3'],
            ],
            'voucher_filters' => [
                ['value' => 'all', 'label' => 'Semua Customer'],
                ['value' => 'has_active_voucher', 'label' => 'Punya Voucher Aktif'],
                ['value' => 'no_active_voucher', 'label' => 'Tidak Punya Voucher Aktif'],
            ],
            'segment_options' => $this->segmentationService->segmentOptions(),
        ];
    }

    public function buildAudience(array $filters, ?CarbonInterface $at = null): Collection
    {
        $at = $at ?? now();

        $query = Customer::query()
            ->with(['segments', 'receivables', 'vouchers'])
            ->orderBy('name');

        $segmentIds = collect($filters['segment_ids'] ?? [])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($segmentIds !== []) {
            $query->whereHas('segments', fn ($builder) => $builder->whereIn('customer_segments.id', $segmentIds));
        }

        $customerType = $filters['customer_type'] ?? 'all';
        if ($customerType === 'member') {
            $query->where('is_loyalty_member', true);
        } elseif ($customerType === 'non_member') {
            $query->where('is_loyalty_member', false);
        }

        return $query->get()->filter(function (Customer $customer) use ($filters, $at) {
            $voucherFilter = $filters['voucher_filter'] ?? 'all';
            $hasActiveVoucher = $customer->vouchers
                ->filter(fn ($voucher) => $voucher->currentStatusLabel() === 'active')
                ->isNotEmpty();
            if ($voucherFilter === 'has_active_voucher' && ! $hasActiveVoucher) {
                return false;
            }
            if ($voucherFilter === 'no_active_voucher' && $hasActiveVoucher) {
                return false;
            }

            $receivableStatus = $filters['receivable_status'] ?? 'all';
            $hasOutstanding = $customer->receivables
                ->filter(fn ($receivable) => $receivable->status !== PaymentStatus::Paid && $receivable->remaining > 0)
                ->isNotEmpty();
            $hasOverdue = $customer->receivables
                ->filter(fn ($receivable) => $receivable->status !== PaymentStatus::Paid && $receivable->due_date && $at->gt($receivable->due_date))
                ->isNotEmpty();
            $hasDueSoon = $customer->receivables
                ->filter(function ($receivable) use ($at) {
                    if ($receivable->status === PaymentStatus::Paid || ! $receivable->due_date) {
                        return false;
                    }

                    return $receivable->due_date->between($at->copy()->startOfDay(), $at->copy()->addDays(3)->endOfDay());
                })
                ->isNotEmpty();

            return match ($receivableStatus) {
                'has_receivable' => $hasOutstanding,
                'overdue' => $hasOverdue,
                'due_soon' => $hasDueSoon,
                default => true,
            };
        })->values();
    }

    public function createCampaign(array $payload, int $userId): CustomerCampaign
    {
        return CustomerCampaign::query()->create([
            'name' => $payload['name'],
            'outlet_id' => $payload['outlet_id'] ?? null,
            'type' => $payload['type'],
            'status' => CustomerCampaign::STATUS_DRAFT,
            'channel' => $payload['channel'] ?? CustomerCampaign::CHANNEL_INTERNAL,
            'audience_filters' => $payload['audience_filters'] ?? [],
            'message_template' => $payload['message_template'] ?? null,
            'created_by' => $userId,
        ]);
    }

    public function updateCampaign(CustomerCampaign $campaign, array $payload): CustomerCampaign
    {
        $campaign->update([
            'name' => $payload['name'],
            'channel' => $payload['channel'] ?? CustomerCampaign::CHANNEL_INTERNAL,
            'audience_filters' => $payload['audience_filters'] ?? [],
            'message_template' => $payload['message_template'] ?? null,
        ]);

        return $campaign->fresh();
    }

    public function processCampaign(CustomerCampaign $campaign, ?CarbonInterface $at = null): CustomerCampaign
    {
        $at = $at ?? now();

        // Kampanye share invoice bukan broadcast audience: memprosesnya
        // dengan jalur broadcast menghapus log share, mengirim template
        // mentah "{{invoice}}: {{url}}" ke semua pelanggan, dan link
        // invoice yang benar hilang. Proses ulang harus membuat ulang
        // pesan share untuk transaksi/piutang kampanye ini saja.
        if ($campaign->type === CustomerCampaign::TYPE_INVOICE_SHARE) {
            return $this->processInvoiceShareCampaign($campaign, $at);
        }

        // Penerima yang sudah terkirim pada proses sebelumnya tidak
        // dikirim ulang saat kampanye diproses lagi (mis. setelah
        // gateway diperbaiki): log terkirimnya dipertahankan.
        $alreadySent = $campaign->logs()
            ->where('status', CustomerCampaignLog::STATUS_SENT)
            ->get()
            ->keyBy('customer_id');
        $campaign->logs()->delete();

        $audience = $this->buildAudience($campaign->audience_filters ?? [], $at);
        $snapshot = $audience->map(fn (Customer $customer) => [
            'customer_id' => $customer->id,
            'name' => $customer->name,
            'no_telp' => $customer->no_telp,
            'is_loyalty_member' => (bool) $customer->is_loyalty_member,
            'segments' => $customer->segments->pluck('name')->values()->all(),
        ])->values()->all();

        $outlet = $campaign->outlet_id ? Outlet::find($campaign->outlet_id) : null;
        $gatewayError = $this->gatewayError($outlet);

        foreach ($audience as $customer) {
            if ($sentLog = $alreadySent->get($customer->id)) {
                // Log terkirim tidak boleh membawa teks error lama
                // (mis. sempat gagal lalu ditandai terkirim manual):
                // Terkirim berarti terkirim, tanpa pesan gagal.
                $sentPayload = $sentLog->payload ?? [];
                unset($sentPayload['error'], $sentPayload['error_detail']);

                $campaign->logs()->create([
                    'customer_id' => $customer->id,
                    'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                    'status' => CustomerCampaignLog::STATUS_SENT,
                    'payload' => $sentPayload,
                    'sent_at' => $sentLog->sent_at,
                ]);

                continue;
            }

            $payload = $this->buildCustomerPayload($campaign, $customer);
            $normalized = WhatsAppService::normalizePhone($customer->no_telp);

            // Kegagalan yang sudah diketahui sebelum kirim (nomor
            // kosong/tidak valid, gateway mati) langsung tercatat
            // gagal beralasan, bukan menggantung "siap kirim".
            $knownError = match (true) {
                ! $customer->no_telp => 'Pelanggan tidak memiliki nomor WhatsApp.',
                $normalized === null => WhatsAppService::invalidPhoneMessage($customer->no_telp),
                default => $gatewayError,
            };

            $log = $campaign->logs()->create([
                'customer_id' => $customer->id,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => $knownError
                    ? CustomerCampaignLog::STATUS_FAILED
                    : CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => $knownError
                    ? [...$payload, 'error' => $knownError]
                    : $payload,
            ]);

            if (! $knownError) {
                // Sync + afterResponse: terkirim tanpa queue worker
                // (Reza hanya menjalankan artisan serve), respons
                // halaman proses tidak menunggu whatsapp-service.
                SendWhatsAppMessage::dispatch(
                    $normalized,
                    $payload['message'],
                    $outlet?->id,
                    $log->id,
                )->onConnection('sync')->afterResponse();
            }
        }

        $campaign->update([
            'status' => CustomerCampaign::STATUS_READY,
            'audience_snapshot' => $snapshot,
            'processed_at' => $at,
        ]);
        $this->refreshCampaignStatus($campaign);

        return $campaign->fresh(['logs.customer']);
    }

    /**
     * Alasan gateway WhatsApp tidak bisa dipakai kirim kampanye,
     * atau null bila siap. Alasan ini dicatat ke log penerima yang
     * gagal supaya terlihat di UI, bukan ditelan diam-diam.
     */
    private function gatewayError(?Outlet $outlet): ?string
    {
        if (! $this->whatsAppService->isAvailable($outlet)) {
            return 'WhatsApp gateway belum diaktifkan. Aktifkan di Pengaturan > WhatsApp, hubungkan nomornya, lalu proses ulang kampanye.';
        }

        $status = $this->whatsAppService->status($outlet);
        if (! ($status['connected'] ?? false)) {
            return filled($status['error'] ?? null)
                ? (string) $status['error']
                : 'WhatsApp belum terhubung. Klik "Hubungkan WhatsApp" di Pengaturan > WhatsApp lalu scan QR, kemudian proses ulang kampanye.';
        }

        return null;
    }

    public function cancelCampaign(CustomerCampaign $campaign): CustomerCampaign
    {
        $campaign->update(['status' => CustomerCampaign::STATUS_CANCELLED]);

        return $campaign->fresh();
    }

    public function markLog(CustomerCampaignLog $log, string $status): CustomerCampaignLog
    {
        $payload = $log->payload ?? [];

        // Status bukan gagal tidak boleh menampilkan alasan gagal
        // lama: Terkirim + teks error merah membingungkan kasir dan
        // terlihat seperti pesan tidak sampai padahal sudah ditandai.
        if ($status !== CustomerCampaignLog::STATUS_FAILED) {
            unset($payload['error'], $payload['error_detail']);
        }

        $log->update([
            'status' => $status,
            'payload' => $payload,
            'sent_at' => $status === CustomerCampaignLog::STATUS_SENT ? now() : null,
        ]);
        $this->refreshCampaignStatus($log->campaign);

        return $log->fresh();
    }

    /**
     * Catat kegagalan kirim per penerima: status gagal + alasan yang
     * bisa dibaca kasir di payload (ditampilkan di Delivery Logs),
     * detail asli service disimpan terpisah untuk diagnosis.
     */
    public function markLogFailed(CustomerCampaignLog $log, string $error, ?string $detail = null): CustomerCampaignLog
    {
        $payload = [...($log->payload ?? []), 'error' => $error];
        if (filled($detail)) {
            $payload['error_detail'] = $detail;
        }

        $log->update([
            'status' => CustomerCampaignLog::STATUS_FAILED,
            'payload' => $payload,
            'sent_at' => null,
        ]);
        $this->refreshCampaignStatus($log->campaign);

        return $log->fresh();
    }

    public function createInvoiceShareCampaignForTransaction(Transaction $transaction, int $userId): CustomerCampaign
    {
        $transaction->loadMissing(['customer', 'warehouse.outlet']);
        $outletId = $transaction->warehouse?->outlet?->id;

        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => 'invoice-share-transaction-'.$transaction->id],
            [
                'name' => 'Share Invoice '.$transaction->invoice,
                'outlet_id' => $outletId,
                'type' => CustomerCampaign::TYPE_INVOICE_SHARE,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'audience_filters' => ['transaction_id' => $transaction->id],
                'audience_snapshot' => [[
                    'customer_id' => $transaction->customer_id,
                    'transaction_id' => $transaction->id,
                    'invoice' => $transaction->invoice,
                ]],
                'message_template' => 'Invoice {{invoice}}: {{url}}',
                'processed_at' => now(),
                'created_by' => $userId,
            ]
        );

        if (! $campaign->outlet_id && $outletId) {
            $campaign->update(['outlet_id' => $outletId]);
        }

        return $this->sendInvoiceShareCampaign(
            $campaign,
            ['transaction_id' => $transaction->id, 'customer_id' => $transaction->customer_id],
            $this->invoiceSharePayload($transaction),
        );
    }

    /**
     * Buat kampanye share langsung mengirim pesannya, sama seperti
     * broadcast yang diproses saat dibuat. Sebelumnya pembuatan
     * kampanye share hanya meninggalkan log "siap kirim" tanpa
     * dispatch apa pun, sehingga pesan berisi link tidak pernah
     * terkirim sampai tombol proses ditekan manual. Log yang sudah
     * terkirim tidak dikirim ulang (klik share berulang anti dobel),
     * payload-nya saja diperbarui agar link yang tampil terbaru.
     */
    private function sendInvoiceShareCampaign(CustomerCampaign $campaign, array $logKeys, array $payload): CustomerCampaign
    {
        $existingLog = $campaign->logs()->where($logKeys)->first();

        if ($existingLog?->status === CustomerCampaignLog::STATUS_SENT) {
            $existingLog->update(['payload' => $payload]);

            return $campaign->fresh(['logs.customer', 'logs.transaction', 'logs.receivable']);
        }

        $campaign->logs()->updateOrCreate(
            $logKeys,
            [
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => $payload,
                'sent_at' => null,
            ]
        );

        return $this->processCampaign($campaign);
    }

    /**
     * Payload pesan share invoice: link publik selalu membawa token
     * akses transaksi yang berlaku saat ini. Transaksi lama yang
     * tokennya masih kosong dibuatkan token dulu, kalau tidak link
     * yang dibagikan pasti ditolak halaman publik.
     */
    private function invoiceSharePayload(Transaction $transaction): array
    {
        if (blank($transaction->access_token)) {
            $transaction->forceFill([
                'access_token' => (string) Str::uuid(),
            ])->save();
        }

        $shareUrl = route('transactions.public', [
            'invoice' => $transaction->invoice,
            'token' => $transaction->access_token,
        ], true);
        $message = 'Invoice '.$transaction->invoice.': '.$shareUrl;
        $normalized = WhatsAppService::normalizePhone($transaction->customer?->no_telp);

        return [
            'message' => $message,
            'share_url' => $shareUrl,
            // wa.me tanpa nomor membuka WhatsApp tanpa tujuan;
            // sertakan nomor pelanggan ternormalisasi seperti broadcast.
            'whatsapp_url' => 'https://wa.me/'.($normalized ?? '').'?text='.urlencode($message),
            'invoice' => $transaction->invoice,
        ];
    }

    private function receivableSharePayload(Receivable $receivable): array
    {
        $shareText = sprintf(
            'Pengingat piutang %s. Sisa tagihan Rp %s. Jatuh tempo: %s',
            $receivable->invoice,
            number_format($receivable->remaining, 0, ',', '.'),
            optional($receivable->due_date)?->format('d/m/Y') ?? '-'
        );
        $normalized = WhatsAppService::normalizePhone($receivable->customer?->no_telp);

        return [
            'message' => $shareText,
            'whatsapp_url' => 'https://wa.me/'.($normalized ?? '').'?text='.urlencode($shareText),
            'invoice' => $receivable->invoice,
        ];
    }

    /**
     * Proses ulang kampanye share invoice/piutang: buat ulang log
     * share dari transaksi/piutang asalnya (link + token terbaru),
     * lalu kirim lewat gateway yang sama seperti broadcast. Log yang
     * sudah terkirim dipertahankan (anti dobel) tetapi link-nya
     * diperbarui agar yang tampil di Delivery Logs selalu bisa dibuka.
     */
    private function processInvoiceShareCampaign(CustomerCampaign $campaign, CarbonInterface $at): CustomerCampaign
    {
        $filters = $campaign->audience_filters ?? [];
        $existingLog = $campaign->logs()->first();

        $transaction = isset($filters['transaction_id'])
            ? Transaction::with('customer')->find($filters['transaction_id'])
            : ($existingLog?->transaction_id
                ? Transaction::with('customer')->find($existingLog->transaction_id)
                : null);
        $receivable = ! $transaction && isset($filters['receivable_id'])
            ? Receivable::with('customer')->find($filters['receivable_id'])
            : (! $transaction && $existingLog?->receivable_id
                ? Receivable::with('customer')->find($existingLog->receivable_id)
                : null);

        $alreadySent = $campaign->logs()
            ->where('status', CustomerCampaignLog::STATUS_SENT)
            ->exists();

        // Log share yang ada dipakai ulang (bukan dihapus lalu dibuat
        // baru): id log tetap sama sehingga job kirim yang sudah
        // terjadwal mengenali status terkirimnya dan tidak mengirim
        // dobel. Log lain sisa proses lama dibersihkan.
        if ($existingLog) {
            $campaign->logs()->whereKeyNot($existingLog->id)->delete();
        }

        if (! $transaction && ! $receivable) {
            $campaign->logs()->updateOrCreate(
                ['id' => $existingLog?->id],
                [
                    'customer_id' => $existingLog?->customer_id,
                    'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                    'status' => CustomerCampaignLog::STATUS_FAILED,
                    'payload' => [
                        'message' => $campaign->message_template ?? '',
                        'error' => 'Transaksi asal kampanye share invoice tidak ditemukan, link tidak dapat dibuat ulang.',
                    ],
                    'sent_at' => null,
                ]
            );
            $campaign->update([
                'status' => CustomerCampaign::STATUS_PROCESSED,
                'processed_at' => $at,
            ]);

            return $campaign->fresh(['logs.customer', 'logs.transaction', 'logs.receivable']);
        }

        $customer = $transaction?->customer ?? $receivable?->customer;
        $payload = $transaction
            ? $this->invoiceSharePayload($transaction)
            : $this->receivableSharePayload($receivable);
        $outlet = $campaign->outlet_id
            ? Outlet::find($campaign->outlet_id)
            : ($transaction?->warehouse?->outlet ?? $receivable?->transaction?->warehouse?->outlet);
        $normalized = WhatsAppService::normalizePhone($customer?->no_telp);

        $knownError = $alreadySent ? null : match (true) {
            ! $customer?->no_telp => 'Pelanggan tidak memiliki nomor WhatsApp.',
            $normalized === null => WhatsAppService::invalidPhoneMessage($customer->no_telp),
            default => $this->gatewayError($outlet),
        };

        $log = $campaign->logs()->updateOrCreate(
            ['id' => $existingLog?->id],
            [
                'customer_id' => $customer?->id,
                'transaction_id' => $transaction?->id,
                'receivable_id' => $receivable?->id,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => match (true) {
                    $alreadySent => CustomerCampaignLog::STATUS_SENT,
                    $knownError !== null => CustomerCampaignLog::STATUS_FAILED,
                    default => CustomerCampaignLog::STATUS_READY_TO_SEND,
                },
                'payload' => $knownError ? [...$payload, 'error' => $knownError] : $payload,
                'sent_at' => $alreadySent ? $existingLog?->sent_at : null,
            ]
        );

        if (! $alreadySent && ! $knownError) {
            SendWhatsAppMessage::dispatch(
                $normalized,
                $payload['message'],
                $outlet?->id,
                $log->id,
            )->onConnection('sync')->afterResponse();
        }

        $campaign->update([
            'status' => CustomerCampaign::STATUS_READY,
            'processed_at' => $at,
        ]);
        $this->refreshCampaignStatus($campaign);

        return $campaign->fresh(['logs.customer', 'logs.transaction', 'logs.receivable']);
    }

    public function createInvoiceShareCampaignForReceivable(Receivable $receivable, int $userId): CustomerCampaign
    {
        $receivable->loadMissing(['customer', 'transaction.warehouse.outlet']);
        $outletId = $receivable->transaction?->warehouse?->outlet?->id;

        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => 'invoice-share-receivable-'.$receivable->id],
            [
                'name' => 'Share Piutang '.$receivable->invoice,
                'outlet_id' => $outletId,
                'type' => CustomerCampaign::TYPE_INVOICE_SHARE,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'audience_filters' => ['receivable_id' => $receivable->id],
                'audience_snapshot' => [[
                    'customer_id' => $receivable->customer_id,
                    'receivable_id' => $receivable->id,
                    'invoice' => $receivable->invoice,
                ]],
                'message_template' => 'Invoice {{invoice}} total {{remaining}} jatuh tempo {{due_date}}',
                'processed_at' => now(),
                'created_by' => $userId,
            ]
        );

        if (! $campaign->outlet_id && $outletId) {
            $campaign->update(['outlet_id' => $outletId]);
        }

        return $this->sendInvoiceShareCampaign(
            $campaign,
            ['receivable_id' => $receivable->id, 'customer_id' => $receivable->customer_id],
            $this->receivableSharePayload($receivable),
        );
    }

    public function generateScheduledReminders(?CarbonInterface $at = null): void
    {
        $at = $at ?? now();
        $this->segmentationService->syncAutoSegments($at);

        $this->generateDueSoonCampaign($at);
        $this->generateOverdueCampaign($at);
        $this->generateRepeatOrderCampaign($at);
    }

    public function reminderCampaignsQuery()
    {
        return CustomerCampaign::query()
            ->with(['creator:id,name', 'logs.customer:id,name,no_telp', 'logs.transaction:id,invoice', 'logs.receivable:id,invoice,due_date'])
            ->whereIn('type', [
                CustomerCampaign::TYPE_DUE_DATE_REMINDER,
                CustomerCampaign::TYPE_REPEAT_ORDER_REMINDER,
                CustomerCampaign::TYPE_PROMO_BROADCAST,
                CustomerCampaign::TYPE_INVOICE_SHARE,
            ])
            ->orderByDesc('processed_at')
            ->orderByDesc('created_at');
    }

    private function generateDueSoonCampaign(CarbonInterface $at): void
    {
        $contextKey = 'due-soon-'.$at->toDateString();
        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => $contextKey],
            [
                'name' => 'Reminder Jatuh Tempo H-3 '.$at->format('d M Y'),
                'type' => CustomerCampaign::TYPE_DUE_DATE_REMINDER,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_INTERNAL,
                'audience_filters' => ['receivable_status' => 'due_soon'],
                'message_template' => 'Pengingat: invoice {{invoice}} jatuh tempo {{due_date}}',
                'processed_at' => $at,
            ]
        );

        if ($campaign->wasRecentlyCreated) {
            $receivables = Receivable::query()
                ->with('customer:id,name,no_telp')
                ->where('status', '!=', 'paid')
                ->whereBetween('due_date', [$at->copy()->startOfDay(), $at->copy()->addDays(3)->endOfDay()])
                ->get();

            $this->fillReceivableReminderLogs($campaign, $receivables, 'jatuh tempo');
        }
    }

    private function generateOverdueCampaign(CarbonInterface $at): void
    {
        $contextKey = 'overdue-'.$at->toDateString();
        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => $contextKey],
            [
                'name' => 'Reminder Piutang Overdue '.$at->format('d M Y'),
                'type' => CustomerCampaign::TYPE_DUE_DATE_REMINDER,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_INTERNAL,
                'audience_filters' => ['receivable_status' => 'overdue'],
                'message_template' => 'Piutang {{invoice}} telah overdue sejak {{due_date}}',
                'processed_at' => $at,
            ]
        );

        if ($campaign->wasRecentlyCreated) {
            $receivables = Receivable::query()
                ->with('customer:id,name,no_telp')
                ->where('status', '!=', 'paid')
                ->whereDate('due_date', '<', $at->toDateString())
                ->get();

            $this->fillReceivableReminderLogs($campaign, $receivables, 'overdue');
        }
    }

    private function generateRepeatOrderCampaign(CarbonInterface $at): void
    {
        $contextKey = 'repeat-order-'.$at->toDateString();
        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => $contextKey],
            [
                'name' => 'Repeat Order Reminder '.$at->format('d M Y'),
                'type' => CustomerCampaign::TYPE_REPEAT_ORDER_REMINDER,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_INTERNAL,
                'audience_filters' => ['segment_slugs' => ['inactive_customer']],
                'message_template' => 'Sudah lama tidak belanja. Ajak customer kembali bertransaksi.',
                'processed_at' => $at,
            ]
        );

        if ($campaign->wasRecentlyCreated) {
            $customers = Customer::query()
                ->with('segments')
                ->where('loyalty_transaction_count', '>', 0)
                ->where(function ($query) use ($at) {
                    $query->whereNull('last_purchase_at')
                        ->orWhere('last_purchase_at', '<', $at->copy()->subDays(30));
                })
                ->get();

            foreach ($customers as $customer) {
                $message = 'Halo '.$customer->name.', kami merindukan kunjungan Anda. Yuk belanja lagi hari ini.';

                $campaign->logs()->create([
                    'customer_id' => $customer->id,
                    'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                    'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                    'payload' => [
                        'message' => $message,
                        'whatsapp_url' => 'https://wa.me/?text='.urlencode($message),
                        'reason' => 'inactive_customer',
                    ],
                ]);
            }

            $campaign->update([
                'audience_snapshot' => $customers->map(fn (Customer $customer) => [
                    'customer_id' => $customer->id,
                    'name' => $customer->name,
                    'reason' => 'inactive_customer',
                ])->values()->all(),
            ]);
        }
    }

    private function fillReceivableReminderLogs(CustomerCampaign $campaign, Collection $receivables, string $reason): void
    {
        foreach ($receivables as $receivable) {
            $message = sprintf(
                'Pengingat %s untuk invoice %s. Sisa tagihan Rp %s. Jatuh tempo %s.',
                $reason,
                $receivable->invoice,
                number_format($receivable->remaining, 0, ',', '.'),
                optional($receivable->due_date)?->format('d/m/Y') ?? '-'
            );

            $campaign->logs()->create([
                'customer_id' => $receivable->customer_id,
                'receivable_id' => $receivable->id,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => [
                    'message' => $message,
                    'whatsapp_url' => 'https://wa.me/?text='.urlencode($message),
                    'reason' => $reason,
                    'invoice' => $receivable->invoice,
                ],
            ]);
        }

        $campaign->update([
            'audience_snapshot' => $receivables->map(fn (Receivable $receivable) => [
                'customer_id' => $receivable->customer_id,
                'receivable_id' => $receivable->id,
                'invoice' => $receivable->invoice,
                'due_date' => optional($receivable->due_date)?->toDateString(),
                'remaining' => $receivable->remaining,
            ])->values()->all(),
        ]);
    }

    private function buildCustomerPayload(CustomerCampaign $campaign, Customer $customer): array
    {
        $template = $campaign->message_template ?: 'Halo {{name}}, ada promo spesial untuk Anda.';
        $message = str_replace(
            ['{{name}}', '{{phone}}'],
            [$customer->name, (string) $customer->no_telp],
            $template
        );

        // Link manual wa.me harus memuat nomor ternormalisasi;
        // wa.me/?text= saja membuka WhatsApp tanpa tujuan.
        $normalized = WhatsAppService::normalizePhone($customer->no_telp);

        return [
            'message' => $message,
            'whatsapp_url' => 'https://wa.me/'.($normalized ?? '').'?text='.urlencode($message),
            'segments' => $customer->segments->pluck('slug')->values()->all(),
        ];
    }

    private function refreshCampaignStatus(?CustomerCampaign $campaign): void
    {
        if (! $campaign) {
            return;
        }

        $hasPending = $campaign->logs()
            ->whereIn('status', [
                CustomerCampaignLog::STATUS_PENDING,
                CustomerCampaignLog::STATUS_READY_TO_SEND,
            ])
            ->exists();

        $campaign->update([
            'status' => $hasPending
                ? CustomerCampaign::STATUS_READY
                : CustomerCampaign::STATUS_PROCESSED,
        ]);
    }
}
