'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const test = require('node:test');
const { resolveChrome } = require('./chrome');

function fakeFs(existingPaths, directories = {}) {
    const existing = new Set(existingPaths);
    return {
        existsSync: (candidate) => existing.has(candidate),
        readdirSync: (dir) => {
            if (Object.prototype.hasOwnProperty.call(directories, dir)) {
                return directories[dir];
            }
            throw new Error(`ENOENT: ${dir}`);
        },
    };
}

test('env override wins when the file exists', () => {
    const chrome = resolveChrome({
        env: { CHROME_PATH: 'D:\\Browser\\chrome.exe' },
        platform: 'win32',
        homedir: 'C:\\Users\\rezah',
        ...fakeFs(['D:\\Browser\\chrome.exe']),
    });

    assert.equal(chrome.executablePath, 'D:\\Browser\\chrome.exe');
    assert.match(chrome.source, /CHROME_PATH/);
});

test('missing env override warns and falls through to system Chrome on Windows', () => {
    const systemChrome = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
    const chrome = resolveChrome({
        env: { CHROME_PATH: 'C:\\tidak-ada\\chrome.exe' },
        platform: 'win32',
        homedir: 'C:\\Users\\rezah',
        ...fakeFs([systemChrome]),
    });

    assert.equal(chrome.executablePath, systemChrome);
    assert.equal(chrome.warnings.length, 1);
    assert.match(chrome.warnings[0], /tidak ditemukan/);
});

test('leftover Puppeteer folder without executable does not count; Edge is used', () => {
    const homedir = 'C:\\Users\\rezah';
    const cacheChrome = path.join(homedir, '.cache', 'puppeteer', 'chrome');
    const buildDir = path.join(cacheChrome, 'win64-146.0.7680.31');
    const edge = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';

    const chrome = resolveChrome({
        env: {},
        platform: 'win32',
        homedir,
        ...fakeFs([edge], {
            [cacheChrome]: ['win64-146.0.7680.31'],
            [buildDir]: ['chrome-win64'],
            [path.join(buildDir, 'chrome-win64')]: [],
        }),
    });

    assert.equal(chrome.executablePath, edge);
});

test('bundled Puppeteer Chrome is used when the executable really exists', () => {
    const homedir = '/home/rezah';
    const cacheChrome = path.join(homedir, '.cache', 'puppeteer', 'chrome');
    const buildDir = path.join(cacheChrome, 'linux-146.0.7680.31');
    const executable = path.join(buildDir, 'chrome-linux64', 'chrome');

    const chrome = resolveChrome({
        env: {},
        platform: 'linux',
        homedir,
        ...fakeFs([executable, '/usr/bin/google-chrome'], {
            [cacheChrome]: ['linux-146.0.7680.31'],
            [buildDir]: ['chrome-linux64'],
            [path.join(buildDir, 'chrome-linux64')]: ['chrome'],
        }),
    });

    assert.equal(chrome.executablePath, executable);
    assert.match(chrome.source, /Puppeteer/);
});

test('no Chrome anywhere resolves to null', () => {
    const chrome = resolveChrome({
        env: { CHROME_PATH: '/tidak/ada/chrome' },
        platform: 'linux',
        homedir: '/home/rezah',
        ...fakeFs([]),
    });

    assert.equal(chrome.executablePath, null);
    assert.equal(chrome.warnings.length, 1);
});
