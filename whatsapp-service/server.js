// Muat .env di folder ini sebelum membaca variabel apa pun di bawah.
// .env dibuat otomatis dari .env.example bila belum ada.
require('./env').loadServiceEnv();

const express = require('express');
const crypto = require('crypto');
// Patch bug kirim gambar whatsapp-web.js 1.34.7 WAJIB diterapkan
// sebelum library dimuat (lihat media-patch.js); tanpa ini kirim
// media gagal error internal WhatsApp Web, teks tetap berhasil.
const { applyMediaPatch, describePatchState } = require('./media-patch');
const mediaPatchState = applyMediaPatch();
const { Client, LocalAuth, MessageMedia } = require('whatsapp-web.js');
const QRCode = require('qrcode');
const { resolveChrome, CHROME_NOT_FOUND_MESSAGE } = require('./chrome');
const { sendToTarget } = require('./send');
const app = express();
// Gambar struk PNG base64 bisa >100kb (default express.json).
app.use(express.json({ limit: '5mb' }));

const SERVICE_TOKEN = process.env.WA_SERVICE_TOKEN || '';
const HOST = process.env.HOST || '127.0.0.1';
const IS_LOOPBACK = ['127.0.0.1', 'localhost', '::1'].includes(HOST);

function timingSafeEqual(a, b) {
    const bufA = Buffer.from(String(a));
    const bufB = Buffer.from(String(b));
    if (bufA.length !== bufB.length) return false;
    return crypto.timingSafeEqual(bufA, bufB);
}

function requireServiceToken(req, res, next) {
    if (!SERVICE_TOKEN) {
        // Local-only use (default bind 127.0.0.1) works without a token so a
        // fresh `npm start` can connect; anything exposed beyond loopback
        // must set WA_SERVICE_TOKEN (matching the POS .env).
        if (IS_LOOPBACK) return next();
        return res.status(503).json({ status: false, reason: 'service token not configured' });
    }

    const provided = req.header('X-Service-Token') || '';
    if (!timingSafeEqual(provided, SERVICE_TOKEN)) {
        return res.status(401).json({ status: false, reason: 'unauthorized' });
    }

    return next();
}

app.use(requireServiceToken);

let client = null;
let qrCodeData = null;
let isConnected = false;
let phoneNumber = null;
let isStarting = false;
let lastError = null;

function logChromeResolution(chrome) {
    for (const warning of chrome.warnings) {
        console.log(`Peringatan Chrome: ${warning}`);
    }
    if (chrome.executablePath) {
        console.log(`Chrome yang dipakai: ${chrome.executablePath} (${chrome.source})`);
    } else {
        console.log(`Peringatan Chrome: ${CHROME_NOT_FOUND_MESSAGE}`);
    }
}

/**
 * A failed WhatsApp startup (missing Chrome, launch failure, ...) must
 * never take the HTTP service down with a stack trace: the POS polls
 * /status and shows lastError to the user instead.
 */
function handleStartFailure(error) {
    const message = error && error.message ? error.message : String(error);
    lastError = /could not find chrome|executable.*(not found|doesn't exist)/i.test(message)
        ? CHROME_NOT_FOUND_MESSAGE
        : `Gagal memulai WhatsApp: ${message}`;
    console.error(`Gagal memulai WhatsApp: ${message}`);
    isConnected = false;
    phoneNumber = null;
    qrCodeData = null;
    isStarting = false;
    if (client) {
        try { client.destroy(); } catch (e) {}
        client = null;
    }
}

process.on('unhandledRejection', (error) => {
    handleStartFailure(error instanceof Error ? error : new Error(String(error)));
});

function createClient(chrome) {
    if (client) {
        try { client.destroy(); } catch (e) {}
    }

    client = new Client({
        authStrategy: new LocalAuth({ dataPath: './session' }),
        puppeteer: {
            headless: true,
            args: ['--no-sandbox'],
            executablePath: chrome.executablePath,
        },
    });

    client.on('qr', async (qr) => {
        try { qrCodeData = await QRCode.toDataURL(qr); } catch (e) { qrCodeData = null; }
        isConnected = false;
        phoneNumber = null;
        lastError = null;
    });

    client.on('ready', () => {
        isConnected = true;
        qrCodeData = null;
        isStarting = false;
        lastError = null;
        const info = client.info || {};
        phoneNumber = info.wid?.user || info.me?.user || null;
    });

    client.on('auth_failure', (message) => {
        handleStartFailure(new Error(`Autentikasi WhatsApp gagal: ${message}`));
    });

    client.on('disconnected', () => {
        isConnected = false;
        phoneNumber = null;
        qrCodeData = null;
        isStarting = false;
    });

    client.initialize().catch(handleStartFailure);
}

app.post('/start', (req, res) => {
    if (isConnected) return res.json({ status: true, message: 'already connected' });
    if (isStarting) return res.json({ status: true, message: 'already starting' });

    // Resolve on every start so installing Chrome or fixing CHROME_PATH
    // works without restarting this service.
    const chrome = resolveChrome();
    logChromeResolution(chrome);
    if (!chrome.executablePath) {
        lastError = CHROME_NOT_FOUND_MESSAGE;
        return res.status(503).json({
            status: false,
            reason: 'chrome not found',
            message: CHROME_NOT_FOUND_MESSAGE,
        });
    }

    isStarting = true;
    lastError = null;
    createClient(chrome);
    res.json({ status: true, message: 'starting' });
});

app.get('/status', (req, res) => {
    res.json({
        connected: isConnected,
        phone: phoneNumber,
        qr: qrCodeData,
        starting: isStarting,
        error: lastError,
    });
});

// Balas hasil kirim: pesan untuk kasir selalu berbahasa Indonesia;
// error internal WhatsApp Web hanya masuk field detail (dicatat di
// log POS), tidak tampil mentah di UI.
function respondSend(res, result) {
    if (result.ok) return res.json({ status: true });
    if (result.detail) console.error(`Gagal mengirim WhatsApp: ${result.detail}`);
    return res.status(result.statusCode).json({
        status: false,
        reason: result.reason,
        message: result.message,
        detail: result.detail,
    });
}

app.post('/send', async (req, res) => {
    if (!isConnected) return res.status(400).json({ status: false, reason: 'not connected' });

    const { target, message } = req.body || {};
    if (!target || !message) return res.status(400).json({ status: false, reason: 'target and message required' });

    // Nomor di-resolve dulu via getNumberId (lihat send.js) agar
    // nomor belum pernah dichat / tidak terdaftar tidak memicu
    // error internal WhatsApp Web.
    respondSend(res, await sendToTarget(client, target, message, undefined, 'teks'));
});

// Kirim gambar (struk PNG) sebagai media WhatsApp. Payload dari POS:
// { target, media_base64, mimetype, filename, caption }.
app.post('/send-media', async (req, res) => {
    if (!isConnected) return res.status(400).json({ status: false, reason: 'not connected' });

    const { target, media_base64, mimetype, filename, caption } = req.body || {};
    if (!target || !media_base64) {
        return res.status(400).json({ status: false, reason: 'target and media_base64 required' });
    }

    const media = new MessageMedia(
        mimetype || 'image/png',
        media_base64,
        filename || 'struk.png'
    );
    respondSend(res, await sendToTarget(client, target, media, {
        caption: caption || undefined,
    }, 'media'));
});

app.post('/disconnect', async (req, res) => {
    try {
        if (client) { await client.destroy(); client = null; }
        const fs = require('fs');
        const path = require('path');
        const sessionDir = path.join(__dirname, 'session');
        if (fs.existsSync(sessionDir)) {
            fs.rmSync(sessionDir, { recursive: true, force: true });
        }
    } catch (e) {}
    isConnected = false;
    phoneNumber = null;
    qrCodeData = null;
    isStarting = false;
    lastError = null;
    res.json({ status: true });
});

const PORT = process.env.PORT || 3001;
app.listen(PORT, HOST, () => {
    console.log(`WA service running on ${HOST}:${PORT}`);
    console.log(describePatchState(mediaPatchState));
    logChromeResolution(resolveChrome());
    if (!SERVICE_TOKEN && IS_LOOPBACK) {
        console.log('WA_SERVICE_TOKEN not set: accepting local (loopback) requests only. Set WA_SERVICE_TOKEN here and in the POS .env to require a token.');
    }
});
