'use strict';

/**
 * Patch runtime untuk bug kirim media whatsapp-web.js 1.34.7
 * (versi stabil terbaru; belum ada rilis sesudahnya).
 *
 * Di WhatsApp Web build sekarang, model media (MediaData) membawa
 * properti internal enumerable `__x_id`. Fungsi sendMessage di
 * Injected/Utils.js membangun pesan keluar dengan
 * `{ id: newMsgKey, ..., ...mediaOptions, ...mediaOptions.toJSON() }`,
 * sehingga `__x_id` ikut tersalin ke objek pesan dan inisialisasi
 * model Msg melempar:
 *   "Data passed to getter must include an id property
 *    (it's how we memoize) but got undefined"
 * Akibatnya SEMUA kirim gambar/video/dokumen gagal, sedangkan teks
 * tetap berhasil. Perbaikan upstream-nya satu baris
 * (`delete message.__x_id;` setelah objek pesan dibangun,
 * whatsapp-web.js PR #201923, belum ter-merge/dirilis).
 *
 * Patch ini menerapkan baris yang sama di memori: sumber fungsi
 * LoadUtils diambil, disisipi baris delete, lalu fungsi hasil
 * patch dipasang ke modul Injected/Utils SEBELUM whatsapp-web.js
 * dimuat (Client.js mengambil LoadUtils saat require). File di
 * node_modules tidak diubah, jadi tidak perlu npm install ulang;
 * cukup restart service. Bila versi library berikutnya sudah
 * memuat perbaikan upstream, patch ini otomatis tidak dipakai.
 */

const ANCHOR = "        };\n\n        // Bot's won't reply if canonicalUrl is set (linking)";
const PATCHED =
    '        };\n' +
    '        // Patch POS: buang __x_id model media agar tidak menimpa id pesan\n' +
    '        // (bug kirim media whatsapp-web.js 1.34.7, lihat media-patch.js).\n' +
    '        delete message.__x_id;\n' +
    "\n        // Bot's won't reply if canonicalUrl is set (linking)";

/**
 * Sisipkan `delete message.__x_id;` ke sumber LoadUtils.
 * Mengembalikan { source, state } dengan state:
 * 'patched' | 'already' (upstream sudah memperbaiki) |
 * 'anchor-missing' (bentuk kode berubah, tidak berani patch).
 */
function patchLoadUtilsSource(source) {
    if (source.includes('delete message.__x_id')) {
        return { source, state: 'already' };
    }
    if (!source.includes(ANCHOR)) {
        return { source, state: 'anchor-missing' };
    }
    return { source: source.replace(ANCHOR, PATCHED), state: 'patched' };
}

/**
 * Terapkan patch ke modul Injected/Utils whatsapp-web.js yang
 * terpasang. WAJIB dipanggil sebelum require('whatsapp-web.js').
 * Tidak pernah melempar: kegagalan patch hanya berarti kirim media
 * mungkin gagal seperti sebelumnya, teks tetap jalan.
 * Mengembalikan state patch untuk di-log saat service start.
 */
function applyMediaPatch() {
    try {
        const utils = require('whatsapp-web.js/src/util/Injected/Utils');
        const original = utils.LoadUtils;
        if (typeof original !== 'function') return 'anchor-missing';

        const { source, state } = patchLoadUtilsSource(original.toString());
        if (state !== 'patched') return state;

        // Sumber LoadUtils adalah arrow function tanpa dependensi
        // closure (dijalankan di halaman WhatsApp Web via evaluate),
        // jadi aman dibangun ulang dari sumber hasil patch.
        // eslint-disable-next-line no-eval
        utils.LoadUtils = eval(`(${source})`);
        return 'patched';
    } catch (error) {
        return `error: ${error && error.message ? error.message : String(error)}`;
    }
}

const PATCH_STATE_MESSAGES = {
    patched:
        'Patch kirim gambar WhatsApp aktif (delete message.__x_id, bug media whatsapp-web.js 1.34.7).',
    already:
        'Library whatsapp-web.js sudah memuat perbaikan kirim gambar; patch lokal tidak dipakai.',
    'anchor-missing':
        'Peringatan: patch kirim gambar tidak bisa diterapkan (bentuk kode whatsapp-web.js berubah); kirim gambar mungkin gagal, teks tetap bisa.',
};

function describePatchState(state) {
    return (
        PATCH_STATE_MESSAGES[state] ||
        `Peringatan: patch kirim gambar gagal diterapkan (${state}); kirim gambar mungkin gagal, teks tetap bisa.`
    );
}

module.exports = { patchLoadUtilsSource, applyMediaPatch, describePatchState };
