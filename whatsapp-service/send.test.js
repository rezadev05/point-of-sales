'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { normalizePhone, resolveChatId, sendToTarget } = require('./send');

function stubClient({ registered = true, sendError = null } = {}) {
    const calls = { getNumberId: [], sendMessage: [] };
    return {
        calls,
        async getNumberId(number) {
            calls.getNumberId.push(number);
            return registered ? { _serialized: `${number}@c.us` } : null;
        },
        async sendMessage(chatId, content, options) {
            calls.sendMessage.push({ chatId, content, options });
            if (sendError) throw sendError;
            return { id: { _serialized: 'msg-1' } };
        },
    };
}

test('normalizePhone menerima 08/8/+62/62 dan angka JSON', () => {
    assert.equal(normalizePhone('082317687359'), '6282317687359');
    assert.equal(normalizePhone('82317687359'), '6282317687359');
    assert.equal(normalizePhone(82317687359), '6282317687359');
    assert.equal(normalizePhone('+62 823-1768-7359'), '6282317687359');
    assert.equal(normalizePhone('6282317687359'), '6282317687359');
    assert.equal(normalizePhone('123'), null);
    assert.equal(normalizePhone(''), null);
    assert.equal(normalizePhone(null), null);
});

test('nomor terdaftar: kirim ke id hasil getNumberId', async () => {
    const client = stubClient();
    const result = await sendToTarget(client, '082317687359', 'halo');

    assert.equal(result.ok, true);
    assert.deepEqual(client.calls.getNumberId, ['6282317687359']);
    assert.equal(client.calls.sendMessage.length, 1);
    assert.equal(client.calls.sendMessage[0].chatId, '6282317687359@c.us');
    assert.equal(client.calls.sendMessage[0].content, 'halo');
});

test('nomor tidak terdaftar: error Indonesia jelas, tidak kirim', async () => {
    const client = stubClient({ registered: false });
    const result = await sendToTarget(client, '082317687359', 'halo');

    assert.equal(result.ok, false);
    assert.equal(result.reason, 'number not registered');
    assert.match(result.message, /tidak terdaftar di WhatsApp/);
    assert.equal(client.calls.sendMessage.length, 0);
});

test('nomor tidak valid: error Indonesia jelas tanpa cek WhatsApp', async () => {
    const client = stubClient();
    const result = await sendToTarget(client, '123', 'halo');

    assert.equal(result.ok, false);
    assert.equal(result.reason, 'invalid target');
    assert.match(result.message, /tidak valid/);
    assert.equal(client.calls.getNumberId.length, 0);
});

test('error internal WhatsApp Web tidak bocor mentah, detail tersimpan', async () => {
    const internal = new Error(
        'Data passed to getter must include an id property (it\'s how we memoize) but got undefined'
    );
    const client = stubClient({ sendError: internal });
    const result = await sendToTarget(client, '6282317687359', { media: true }, { caption: 'Struk' }, 'media');

    assert.equal(result.ok, false);
    assert.equal(result.reason, 'send failed');
    assert.doesNotMatch(result.message, /Data passed to getter/);
    assert.match(result.message, /Gagal mengirim pesan WhatsApp/);
    assert.match(result.detail, /^\[tahap: kirim media\] Data passed to getter/);
});

test('gagal saat resolve nomor: detail menyebut tahap resolve, tidak kirim', async () => {
    const client = {
        calls: { sendMessage: [] },
        async getNumberId() {
            throw new Error('Evaluation failed: r');
        },
        async sendMessage(chatId, content, options) {
            this.calls.sendMessage.push({ chatId, content, options });
        },
    };
    const result = await sendToTarget(client, '082317687359', { media: true }, { caption: 'Struk' }, 'media');

    assert.equal(result.ok, false);
    assert.equal(result.reason, 'send failed');
    assert.match(result.detail, /^\[tahap: resolve nomor\] Evaluation failed/);
    assert.equal(client.calls.sendMessage.length, 0);
});

test('resolveChatId memakai wid._serialized dari getNumberId', async () => {
    const client = {
        async getNumberId() {
            return { _serialized: '6282317687359@c.us', user: '6282317687359' };
        },
    };
    assert.equal(await resolveChatId(client, 82317687359), '6282317687359@c.us');
});
