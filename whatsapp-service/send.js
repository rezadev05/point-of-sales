'use strict';

/**
 * Normalisasi + resolve nomor tujuan sebelum kirim WhatsApp.
 *
 * Mengirim langsung ke "<nomor>@c.us" tanpa resolve membuat WhatsApp
 * Web melempar error internal ("Data passed to getter must include
 * an id property... got undefined") untuk nomor yang belum pernah
 * dichat / tidak terdaftar. Karena itu nomor selalu dicek dulu
 * memakai client.getNumberId() dan pesan dikirim ke id hasil
 * resolve (wid._serialized).
 */

/**
 * 0823... / 823... / +62823... / 62823... / angka JSON 823... ->
 * 62823... Mengembalikan null bila tidak masuk akal sebagai nomor
 * WhatsApp Indonesia. Konsisten dengan normalisasi di POS
 * (WhatsAppService::normalizePhone).
 */
function normalizePhone(target) {
    const digits = String(target ?? '').replace(/\D+/g, '');
    if (!digits) return null;

    let normalized = digits;
    if (normalized.startsWith('0')) {
        normalized = '62' + normalized.slice(1);
    } else if (normalized.startsWith('8')) {
        normalized = '62' + normalized;
    }

    return /^62\d{9,13}$/.test(normalized) ? normalized : null;
}

class SendTargetError extends Error {
    constructor(reason, message, statusCode = 400) {
        super(message);
        this.reason = reason;
        this.statusCode = statusCode;
    }
}

/**
 * Resolve nomor ke chat id WhatsApp yang terdaftar.
 * Melempar SendTargetError berbahasa Indonesia bila nomor tidak
 * valid / tidak terdaftar di WhatsApp.
 */
async function resolveChatId(client, target) {
    const normalized = normalizePhone(target);
    if (!normalized) {
        throw new SendTargetError(
            'invalid target',
            `Nomor WhatsApp tidak valid: ${String(target ?? '').trim()}. Isi nomor yang benar, contoh 0812xxxxxxx.`
        );
    }

    const wid = await client.getNumberId(normalized);
    if (!wid) {
        throw new SendTargetError(
            'number not registered',
            `Nomor ${normalized} tidak terdaftar di WhatsApp. Periksa nomor pelanggan lalu coba lagi.`
        );
    }

    return wid._serialized || `${normalized}@c.us`;
}

/**
 * Kirim pesan/media ke nomor tujuan setelah di-resolve.
 * Mengembalikan { ok: true } atau { ok: false, statusCode, reason,
 * message, detail } — message aman ditampilkan ke kasir, detail
 * adalah error asli untuk dicatat di log POS, diawali tahap yang
 * gagal (resolve nomor / kirim teks / kirim media) supaya
 * diagnosis berikutnya tidak menebak.
 *
 * Tidak ada retry otomatis: bila kirim sebenarnya berhasil di sisi
 * WhatsApp tapi responsnya error, retry akan mengirim dobel.
 */
async function sendToTarget(client, target, content, options, kind = 'teks') {
    let stage = 'resolve nomor';
    try {
        const chatId = await resolveChatId(client, target);
        stage = kind === 'media' ? 'kirim media' : 'kirim teks';
        await client.sendMessage(chatId, content, options);
        return { ok: true };
    } catch (error) {
        if (error instanceof SendTargetError) {
            return {
                ok: false,
                statusCode: error.statusCode,
                reason: error.reason,
                message: error.message,
                detail: null,
            };
        }

        const original =
            error && error.message ? error.message : String(error);
        return {
            ok: false,
            statusCode: 500,
            reason: 'send failed',
            message:
                'Gagal mengirim pesan WhatsApp. Coba lagi; bila tetap gagal, ' +
                'hubungkan ulang WhatsApp di Pengaturan > WhatsApp.',
            detail: `[tahap: ${stage}] ${original}`,
        };
    }
}

module.exports = { normalizePhone, resolveChatId, sendToTarget, SendTargetError };
