'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');

const CHROME_NOT_FOUND_MESSAGE =
    'Chrome tidak ditemukan, jadi WhatsApp belum bisa dihubungkan. ' +
    'Pasang Google Chrome atau Microsoft Edge di komputer ini, lalu klik Hubungkan WhatsApp lagi. ' +
    'Alternatifnya jalankan "npx puppeteer browsers install chrome" di folder whatsapp-service, ' +
    'atau atur environment CHROME_PATH ke lokasi chrome.exe/msedge.exe sebelum menjalankan "npm start".';

/**
 * Chrome/Edge installations that ship with the operating system or are
 * commonly installed by the user. whatsapp-web.js only needs a Chromium
 * executable; Edge works just as well as Chrome.
 */
function systemChromeCandidates(platform, env) {
    if (platform === 'win32') {
        const programFiles = env.ProgramFiles || 'C:\\Program Files';
        const programFilesX86 = env['ProgramFiles(x86)'] || 'C:\\Program Files (x86)';
        const localAppData = env.LOCALAPPDATA || '';

        return [
            path.win32.join(programFiles, 'Google', 'Chrome', 'Application', 'chrome.exe'),
            path.win32.join(programFilesX86, 'Google', 'Chrome', 'Application', 'chrome.exe'),
            ...(localAppData
                ? [path.win32.join(localAppData, 'Google', 'Chrome', 'Application', 'chrome.exe')]
                : []),
            path.win32.join(programFilesX86, 'Microsoft', 'Edge', 'Application', 'msedge.exe'),
            path.win32.join(programFiles, 'Microsoft', 'Edge', 'Application', 'msedge.exe'),
            ...(localAppData
                ? [path.win32.join(localAppData, 'Microsoft', 'Edge', 'Application', 'msedge.exe')]
                : []),
        ];
    }

    if (platform === 'darwin') {
        return [
            '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
            '/Applications/Chromium.app/Contents/MacOS/Chromium',
            '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
        ];
    }

    return [
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/snap/bin/chromium',
        '/usr/bin/microsoft-edge',
        '/usr/bin/microsoft-edge-stable',
    ];
}

const BUNDLED_EXECUTABLE_NAMES = new Set([
    'chrome',
    'chrome.exe',
    'headless_shell',
    'headless_shell.exe',
    'Google Chrome for Testing',
]);

/**
 * Executables inside the Puppeteer download cache, newest folder first.
 * A leftover folder from a failed download (directory exists, executable
 * missing) must not count, so every candidate is verified with existsSync
 * by the caller.
 */
function bundledChromeCandidates(env, homedir, readdirSync) {
    const cacheDir = env.PUPPETEER_CACHE_DIR || path.join(homedir, '.cache', 'puppeteer');
    const candidates = [];

    for (const browser of ['chrome', 'chrome-headless-shell']) {
        const browserDir = path.join(cacheDir, browser);
        let builds;
        try {
            builds = readdirSync(browserDir).sort().reverse();
        } catch (e) {
            continue;
        }

        for (const build of builds) {
            const buildDir = path.join(browserDir, build);
            let entries;
            try {
                entries = readdirSync(buildDir);
            } catch (e) {
                continue;
            }

            for (const entry of entries) {
                const entryPath = path.join(buildDir, entry);
                if (BUNDLED_EXECUTABLE_NAMES.has(entry)) {
                    candidates.push(entryPath);
                    continue;
                }
                // e.g. chrome-win64/chrome.exe, chrome-linux64/chrome,
                // chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/...
                let inner;
                try {
                    inner = readdirSync(entryPath);
                } catch (e) {
                    continue;
                }
                for (const name of inner) {
                    if (BUNDLED_EXECUTABLE_NAMES.has(name)) {
                        candidates.push(path.join(entryPath, name));
                    } else if (name.endsWith('.app')) {
                        candidates.push(
                            path.join(entryPath, name, 'Contents', 'MacOS', 'Google Chrome for Testing'),
                        );
                    }
                }
            }
        }
    }

    return candidates;
}

/**
 * Resolve a Chromium executable for whatsapp-web.js, in order:
 *   1. PUPPETEER_EXECUTABLE_PATH / CHROME_PATH environment override
 *   2. Chrome downloaded by Puppeteer (only when the file really exists)
 *   3. Chrome/Edge already installed on the system
 *
 * Returns { executablePath, source, warnings }; executablePath is null when
 * nothing usable was found. Dependencies are injectable for tests.
 */
function resolveChrome(options = {}) {
    const env = options.env || process.env;
    const platform = options.platform || process.platform;
    const homedir = options.homedir || os.homedir();
    const existsSync = options.existsSync || fs.existsSync;
    const readdirSync = options.readdirSync || ((dir) => fs.readdirSync(dir));
    const warnings = [];

    for (const name of ['PUPPETEER_EXECUTABLE_PATH', 'CHROME_PATH']) {
        const configured = (env[name] || '').trim();
        if (!configured) continue;
        if (existsSync(configured)) {
            return { executablePath: configured, source: `environment ${name}`, warnings };
        }
        warnings.push(`${name} diatur ke "${configured}" tetapi file tersebut tidak ditemukan, diabaikan.`);
    }

    for (const candidate of bundledChromeCandidates(env, homedir, readdirSync)) {
        if (existsSync(candidate)) {
            return { executablePath: candidate, source: 'Chrome bawaan Puppeteer', warnings };
        }
    }

    for (const candidate of systemChromeCandidates(platform, env)) {
        if (existsSync(candidate)) {
            return { executablePath: candidate, source: 'Chrome/Edge terpasang di sistem', warnings };
        }
    }

    return { executablePath: null, source: null, warnings };
}

module.exports = { resolveChrome, systemChromeCandidates, CHROME_NOT_FOUND_MESSAGE };
