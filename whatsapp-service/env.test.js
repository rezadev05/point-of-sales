'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { loadServiceEnv } = require('./env');

function tempDirWithExample(exampleContent) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'wa-env-'));
    if (exampleContent !== null) {
        fs.writeFileSync(path.join(dir, '.env.example'), exampleContent);
    }
    return dir;
}

test('membuat .env dari .env.example bila belum ada dan memuat nilainya', () => {
    const dir = tempDirWithExample('PORT=3009\nWA_SERVICE_TOKEN=rahasia\n');
    const env = {};
    const logs = [];

    const result = loadServiceEnv({ dir, env, log: (line) => logs.push(line) });

    assert.equal(result.created, true);
    assert.equal(result.loaded, true);
    assert.equal(fs.readFileSync(path.join(dir, '.env'), 'utf8'), 'PORT=3009\nWA_SERVICE_TOKEN=rahasia\n');
    assert.equal(env.PORT, '3009');
    assert.equal(env.WA_SERVICE_TOKEN, 'rahasia');
    assert.match(logs.join('\n'), /\.env dibuat otomatis/);
});

test('tidak menimpa .env yang sudah ada', () => {
    const dir = tempDirWithExample('PORT=3009\n');
    fs.writeFileSync(path.join(dir, '.env'), 'PORT=3010\n');
    const env = {};

    const result = loadServiceEnv({ dir, env, log: () => {} });

    assert.equal(result.created, false);
    assert.equal(env.PORT, '3010');
});

test('variabel environment terminal menang atas .env', () => {
    const dir = tempDirWithExample('PORT=3009\nWA_SERVICE_TOKEN=dari-file\n');
    const env = { WA_SERVICE_TOKEN: 'dari-terminal' };

    loadServiceEnv({ dir, env, log: () => {} });

    assert.equal(env.WA_SERVICE_TOKEN, 'dari-terminal');
    assert.equal(env.PORT, '3009');
});

test('tanpa .env dan tanpa contoh: tidak error, tidak memuat apa pun', () => {
    const dir = tempDirWithExample(null);
    const env = {};

    const result = loadServiceEnv({ dir, env, log: () => {} });

    assert.equal(result.created, false);
    assert.equal(result.loaded, false);
    assert.deepEqual(env, {});
});
