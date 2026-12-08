'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { patchLoadUtilsSource, applyMediaPatch } = require('./media-patch');

const SAMPLE = [
    '() => {',
    '    window.WWebJS.sendMessage = async (chat, content, options = {}) => {',
    '        const message = {',
    '            id: newMsgKey,',
    '            ...mediaOptions,',
    '        };',
    '',
    "        // Bot's won't reply if canonicalUrl is set (linking)",
    '        if (botOptions) {',
    '            delete message.canonicalUrl;',
    '        }',
    '    };',
    '}',
].join('\n');

test('patch menyisipkan delete message.__x_id setelah objek pesan dibangun', () => {
    const { source, state } = patchLoadUtilsSource(SAMPLE);

    assert.equal(state, 'patched');
    const deleteAt = source.indexOf('delete message.__x_id;');
    assert.ok(deleteAt > source.indexOf('...mediaOptions'));
    assert.ok(deleteAt < source.indexOf("Bot's won't reply"));
    // Hasil patch tetap JavaScript valid.
    assert.doesNotThrow(() => new Function(`return (${source})`));
});

test('patch tidak dipakai bila upstream sudah memperbaiki', () => {
    const fixed = SAMPLE.replace(
        "        // Bot's won't reply",
        "        delete message.__x_id;\n\n        // Bot's won't reply"
    );
    const { source, state } = patchLoadUtilsSource(fixed);

    assert.equal(state, 'already');
    assert.equal(source, fixed);
});

test('bentuk kode berubah: tidak berani patch, sumber utuh', () => {
    const changed = '() => { /* sendMessage ditulis ulang upstream */ }';
    const { source, state } = patchLoadUtilsSource(changed);

    assert.equal(state, 'anchor-missing');
    assert.equal(source, changed);
});

test('applyMediaPatch memasang LoadUtils hasil patch ke library terpasang', () => {
    const state = applyMediaPatch();
    assert.ok(
        state === 'patched' || state === 'already',
        `state tidak terduga: ${state}`
    );

    const utils = require('whatsapp-web.js/src/util/Injected/Utils');
    assert.equal(typeof utils.LoadUtils, 'function');
    assert.match(utils.LoadUtils.toString(), /delete message\.__x_id;/);

    // Panggilan kedua tidak menumpuk patch.
    assert.equal(applyMediaPatch(), 'already');
});
