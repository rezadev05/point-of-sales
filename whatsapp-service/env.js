'use strict';

const fs = require('fs');
const path = require('path');

/**
 * Muat konfigurasi dari file `.env` di folder whatsapp-service ini.
 *
 * - Bila `.env` belum ada tetapi `.env.example` ada, `.env` dibuat
 *   otomatis dari contohnya (tidak pernah menimpa `.env` yang sudah ada),
 *   supaya pengguna langsung punya file untuk diedit setelah pull.
 * - Variabel yang sudah diatur di environment terminal MENANG atas
 *   nilai di `.env` (perilaku standar process.loadEnvFile), jadi
 *   `set WA_SERVICE_TOKEN=...` sebelum `npm start` tetap berlaku.
 * - Tanpa dependensi baru: memakai process.loadEnvFile bawaan Node
 *   bila tersedia, dengan parser sederhana sebagai fallback.
 */
function loadServiceEnv(options = {}) {
    const dir = options.dir || __dirname;
    const env = options.env || process.env;
    const log = options.log || console.log;
    const envPath = path.join(dir, '.env');
    const examplePath = path.join(dir, '.env.example');
    let created = false;

    if (!fs.existsSync(envPath) && fs.existsSync(examplePath)) {
        fs.copyFileSync(examplePath, envPath);
        created = true;
        log(`File .env dibuat otomatis dari .env.example di ${envPath}. Edit file itu untuk mengatur token/port/Chrome.`);
    }

    if (!fs.existsSync(envPath)) {
        return { envPath, created, loaded: false };
    }

    if (typeof process.loadEnvFile === 'function' && env === process.env) {
        // loadEnvFile tidak menimpa variabel yang sudah ada di environment.
        process.loadEnvFile(envPath);
    } else {
        for (const line of fs.readFileSync(envPath, 'utf8').split(/\r?\n/)) {
            const match = line.match(/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\s*$/);
            if (!match) continue;
            const [, key, rawValue] = match;
            if (Object.prototype.hasOwnProperty.call(env, key)) continue;
            env[key] = rawValue.replace(/^(['"])(.*)\1$/, '$2');
        }
    }

    return { envPath, created, loaded: true };
}

module.exports = { loadServiceEnv };
