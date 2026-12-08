<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class WhatsAppService
{
    public const DEFAULT_URL = 'http://127.0.0.1:3001';

    /**
     * Effective whatsapp-service address: the per-outlet setting when saved,
     * otherwise WA_SERVICE_URL from .env, otherwise the local default.
     * A value saved without a scheme (e.g. "127.0.0.1:3001") is normalized
     * to http:// so the HTTP client can actually reach it.
     */
    public function serviceUrl(?Outlet $outlet = null): string
    {
        $url = trim((string) (Setting::getForOutlet('wa_service_url', $outlet)
            ?: config('services.whatsapp.service_url')
            ?: self::DEFAULT_URL));

        if (! preg_match('#^https?://#i', $url)) {
            $url = 'http://'.$url;
        }

        return rtrim($url, '/');
    }

    /**
     * Shared secret for the Node WhatsApp service (X-Service-Token header).
     */
    private function serviceToken(): ?string
    {
        $token = config('services.whatsapp.service_token') ?: env('WA_SERVICE_TOKEN');

        return filled($token) ? (string) $token : null;
    }

    private function request(?Outlet $outlet = null)
    {
        $request = Http::timeout(15)->acceptJson();

        if ($token = $this->serviceToken()) {
            $request = $request->withHeaders(['X-Service-Token' => $token]);
        }

        return $request;
    }

    public function isAvailable(?Outlet $outlet = null): bool
    {
        return Setting::getBoolForOutlet('wa_enabled', $outlet, false);
    }

    /**
     * Normalisasi nomor ke format internasional tanpa tanda +:
     * 0812-3456-7890 -> 6281234567890, +62 812... -> 62812...,
     * 812... -> 62812... Nomor pelanggan tersimpan di kolom bigInteger
     * (no_telp) sehingga bisa datang sebagai int/angka JSON tanpa 0
     * di depan; keduanya diterima. Mengembalikan null bila tidak
     * masuk akal sebagai nomor WhatsApp Indonesia.
     */
    public static function normalizePhone(string|int|null $phone): ?string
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

    public static function invalidPhoneMessage(string|int|null $phone): string
    {
        return 'Nomor WhatsApp tidak valid: '.trim((string) $phone)
            .'. Isi nomor yang benar, contoh 0812xxxxxxx.';
    }

    /**
     * Translate a failed service response into a message the user can act on.
     * The Node service answers {"status":false,"reason":...}; that reason
     * must never be swallowed into an opaque {"status":false}.
     */
    private function failureMessage(?Response $response, ?Outlet $outlet = null): string
    {
        return $this->failureResult($response, $outlet)['message'];
    }

    /**
     * Pesan gagal untuk kasir + detail asli dari service (bila ada)
     * untuk dicatat di log. Error internal WhatsApp Web (mis. "Data
     * passed to getter must include an id property...") tidak boleh
     * tampil mentah di UI; detailnya tetap disimpan di log pengiriman.
     *
     * @return array{message: string, detail: ?string}
     */
    private function failureResult(?Response $response, ?Outlet $outlet = null): array
    {
        $reason = $response?->json('reason');
        $serviceMessage = $response?->json('message');
        $detail = $response?->json('detail');

        $message = match (true) {
            $response === null => 'Service WhatsApp tidak terjangkau di '.$this->serviceUrl($outlet)
                .'. Pastikan whatsapp-service berjalan (cd whatsapp-service && npm start).',
            $response->status() === 503 && $reason === 'service token not configured' => 'whatsapp-service berjalan, tetapi WA_SERVICE_TOKEN belum diatur di service tersebut. '
                .'Atur token yang sama di .env POS dan environment whatsapp-service, lalu restart keduanya.',
            $response->status() === 401 => 'Token whatsapp-service tidak cocok. Pastikan WA_SERVICE_TOKEN di .env POS sama dengan di whatsapp-service.',
            $reason === 'chrome not found' => filled($serviceMessage)
                ? (string) $serviceMessage
                : 'Chrome tidak ditemukan di komputer whatsapp-service. Pasang Google Chrome atau Microsoft Edge, '
                    .'atau jalankan "npx puppeteer browsers install chrome" di folder whatsapp-service, lalu coba lagi.',
            $reason === 'not connected' => 'WhatsApp belum terhubung. Klik "Hubungkan WhatsApp" lalu scan QR yang muncul.',
            $reason === 'number not registered' => filled($serviceMessage)
                ? (string) $serviceMessage
                : 'Nomor tujuan tidak terdaftar di WhatsApp. Periksa nomor pelanggan lalu coba lagi.',
            $reason === 'invalid target' => filled($serviceMessage)
                ? (string) $serviceMessage
                : 'Nomor WhatsApp tidak valid. Isi nomor yang benar, contoh 0812xxxxxxx.',
            $reason === 'send failed' => filled($serviceMessage)
                ? (string) $serviceMessage
                : 'Gagal mengirim pesan WhatsApp. Coba lagi; bila tetap gagal, hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
            // Reason tak dikenal = error internal mentah dari service:
            // tampilkan pesan umum, simpan aslinya sebagai detail log.
            filled($reason) => 'Gagal mengirim pesan WhatsApp. Coba lagi; bila tetap gagal, hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
            default => 'whatsapp-service menjawab error (HTTP '.$response->status().').',
        };

        if (! filled($detail) && filled($reason) && ! in_array($reason, [
            'service token not configured', 'chrome not found', 'not connected',
            'number not registered', 'invalid target', 'send failed',
        ], true)) {
            $detail = (string) $reason;
        }

        return ['message' => $message, 'detail' => filled($detail) ? (string) $detail : null];
    }

    public function status(?Outlet $outlet = null): array
    {
        try {
            $res = $this->request($outlet)->timeout(5)->get($this->serviceUrl($outlet).'/status');

            if (! $res->successful()) {
                return [
                    'connected' => false,
                    'phone' => null,
                    'qr' => null,
                    'starting' => false,
                    'error' => $this->failureMessage($res, $outlet),
                ];
            }

            return array_merge(
                ['connected' => false, 'phone' => null, 'qr' => null, 'starting' => false, 'error' => null],
                $res->json() ?? []
            );
        } catch (ConnectionException) {
            return [
                'connected' => false,
                'phone' => null,
                'qr' => null,
                'starting' => false,
                'error' => $this->failureMessage(null, $outlet),
            ];
        } catch (\Exception $e) {
            return [
                'connected' => false,
                'phone' => null,
                'qr' => null,
                'starting' => false,
                'error' => 'Gagal memeriksa status WhatsApp: '.$e->getMessage(),
            ];
        }
    }

    public function start(?Outlet $outlet = null): array
    {
        try {
            $res = $this->request($outlet)->timeout(10)->post($this->serviceUrl($outlet).'/start');

            if (! $res->successful()) {
                return ['status' => false, 'message' => $this->failureMessage($res, $outlet)];
            }

            return [
                'status' => true,
                'message' => 'Service WhatsApp memulai koneksi. Scan QR yang muncul bila diminta.',
            ];
        } catch (ConnectionException) {
            return ['status' => false, 'message' => $this->failureMessage(null, $outlet)];
        } catch (\Exception $e) {
            return ['status' => false, 'message' => 'Gagal menghubungkan WhatsApp: '.$e->getMessage()];
        }
    }

    public function sendDetailed(string|int $target, string $message, ?Outlet $outlet = null): array
    {
        $normalized = self::normalizePhone($target);
        if ($normalized === null) {
            return ['status' => false, 'message' => self::invalidPhoneMessage($target), 'detail' => null];
        }

        try {
            $res = $this->request($outlet)->post($this->serviceUrl($outlet).'/send', [
                'target' => $normalized,
                'message' => $message,
            ]);

            if ($res->successful() && ($res->json()['status'] ?? false)) {
                return ['status' => true, 'message' => 'Pesan terkirim.', 'detail' => null];
            }

            return ['status' => false] + $this->failureResult($res, $outlet);
        } catch (ConnectionException) {
            return ['status' => false] + $this->failureResult(null, $outlet);
        } catch (\Exception $e) {
            return [
                'status' => false,
                'message' => 'Gagal mengirim pesan WhatsApp. Coba lagi; bila tetap gagal, hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
                'detail' => $e->getMessage(),
            ];
        }
    }

    public function send(string|int $target, string $message, ?Outlet $outlet = null): bool
    {
        return $this->sendDetailed($target, $message, $outlet)['status'];
    }

    /**
     * Kirim gambar (PNG base64) lewat endpoint media whatsapp-service.
     * Pola token/pesan gagal sama seperti sendDetailed.
     */
    public function sendMediaDetailed(
        string|int $target,
        string $base64,
        string $filename,
        ?string $caption = null,
        ?Outlet $outlet = null,
    ): array {
        $normalized = self::normalizePhone($target);
        if ($normalized === null) {
            return ['status' => false, 'message' => self::invalidPhoneMessage($target), 'detail' => null];
        }

        try {
            $res = $this->request($outlet)->timeout(30)->post($this->serviceUrl($outlet).'/send-media', [
                'target' => $normalized,
                'media_base64' => $base64,
                'mimetype' => 'image/png',
                'filename' => $filename,
                'caption' => $caption,
            ]);

            if ($res->successful() && ($res->json()['status'] ?? false)) {
                return ['status' => true, 'message' => 'Gambar terkirim.', 'detail' => null];
            }

            return ['status' => false] + $this->failureResult($res, $outlet);
        } catch (ConnectionException) {
            return ['status' => false] + $this->failureResult(null, $outlet);
        } catch (\Exception $e) {
            return [
                'status' => false,
                'message' => 'Gagal mengirim gambar WhatsApp. Coba lagi; bila tetap gagal, hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
                'detail' => $e->getMessage(),
            ];
        }
    }

    public function disconnectDetailed(?Outlet $outlet = null): array
    {
        try {
            $res = $this->request($outlet)->timeout(10)->post($this->serviceUrl($outlet).'/disconnect');

            if (! $res->successful()) {
                return ['status' => false, 'message' => $this->failureMessage($res, $outlet)];
            }

            return ['status' => true, 'message' => 'Koneksi WhatsApp diputuskan.'];
        } catch (ConnectionException) {
            return ['status' => false, 'message' => $this->failureMessage(null, $outlet)];
        } catch (\Exception $e) {
            return ['status' => false, 'message' => 'Gagal memutuskan koneksi WhatsApp: '.$e->getMessage()];
        }
    }

    public function disconnect(?Outlet $outlet = null): bool
    {
        return $this->disconnectDetailed($outlet)['status'];
    }
}
