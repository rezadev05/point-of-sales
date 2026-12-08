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
     * Translate a failed service response into a message the user can act on.
     * The Node service answers {"status":false,"reason":...}; that reason
     * must never be swallowed into an opaque {"status":false}.
     */
    private function failureMessage(?Response $response, ?Outlet $outlet = null): string
    {
        $reason = $response?->json('reason');

        return match (true) {
            $response === null => 'Service WhatsApp tidak terjangkau di '.$this->serviceUrl($outlet)
                .'. Pastikan whatsapp-service berjalan (cd whatsapp-service && npm start).',
            $response->status() === 503 && $reason === 'service token not configured' => 'whatsapp-service berjalan, tetapi WA_SERVICE_TOKEN belum diatur di service tersebut. '
                .'Atur token yang sama di .env POS dan environment whatsapp-service, lalu restart keduanya.',
            $response->status() === 401 => 'Token whatsapp-service tidak cocok. Pastikan WA_SERVICE_TOKEN di .env POS sama dengan di whatsapp-service.',
            $reason === 'chrome not found' => filled($response->json('message'))
                ? (string) $response->json('message')
                : 'Chrome tidak ditemukan di komputer whatsapp-service. Pasang Google Chrome atau Microsoft Edge, '
                    .'atau jalankan "npx puppeteer browsers install chrome" di folder whatsapp-service, lalu coba lagi.',
            $reason === 'not connected' => 'WhatsApp belum terhubung. Klik "Hubungkan WhatsApp" lalu scan QR yang muncul.',
            filled($reason) => 'whatsapp-service menolak permintaan: '.$reason,
            default => 'whatsapp-service menjawab error (HTTP '.$response->status().').',
        };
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

    public function sendDetailed(string $target, string $message, ?Outlet $outlet = null): array
    {
        try {
            $res = $this->request($outlet)->post($this->serviceUrl($outlet).'/send', [
                'target' => $target,
                'message' => $message,
            ]);

            if ($res->successful() && ($res->json()['status'] ?? false)) {
                return ['status' => true, 'message' => 'Pesan terkirim.'];
            }

            return ['status' => false, 'message' => $this->failureMessage($res, $outlet)];
        } catch (ConnectionException) {
            return ['status' => false, 'message' => $this->failureMessage(null, $outlet)];
        } catch (\Exception $e) {
            return ['status' => false, 'message' => 'Gagal mengirim pesan WhatsApp: '.$e->getMessage()];
        }
    }

    public function send(string $target, string $message, ?Outlet $outlet = null): bool
    {
        return $this->sendDetailed($target, $message, $outlet)['status'];
    }

    /**
     * Kirim gambar (PNG base64) lewat endpoint media whatsapp-service.
     * Pola token/pesan gagal sama seperti sendDetailed.
     */
    public function sendMediaDetailed(
        string $target,
        string $base64,
        string $filename,
        ?string $caption = null,
        ?Outlet $outlet = null,
    ): array {
        try {
            $res = $this->request($outlet)->timeout(30)->post($this->serviceUrl($outlet).'/send-media', [
                'target' => $target,
                'media_base64' => $base64,
                'mimetype' => 'image/png',
                'filename' => $filename,
                'caption' => $caption,
            ]);

            if ($res->successful() && ($res->json()['status'] ?? false)) {
                return ['status' => true, 'message' => 'Gambar terkirim.'];
            }

            return ['status' => false, 'message' => $this->failureMessage($res, $outlet)];
        } catch (ConnectionException) {
            return ['status' => false, 'message' => $this->failureMessage(null, $outlet)];
        } catch (\Exception $e) {
            return ['status' => false, 'message' => 'Gagal mengirim gambar WhatsApp: '.$e->getMessage()];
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
