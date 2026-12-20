import assert from 'node:assert/strict';
import test from 'node:test';
import { embeddedIPv4, isMetadataIp, isPrivateOrLoopbackIp } from './addresses.mjs';

// Every way a page can write an internal address, as the URL parser hands it over.
const host = (url) => new URL(url).hostname.replace(/^\[|\]$/g, '');

test('an internal address is refused in every written form', () => {
    for (const url of [
        'http://127.0.0.1/', 'http://2130706433/', 'http://0x7f.1/', 'http://10.0.0.5/', 'http://172.18.0.4/',
        'http://192.168.1.1/', 'http://[::1]/', 'http://[fd12::1]/',
        'http://[::ffff:127.0.0.1]/', 'http://[::ffff:7f00:1]/', 'http://[::ffff:172.16.0.1]/',
        'http://[0:0:0:0:0:ffff:a00:1]/', 'http://[::127.0.0.1]/', 'http://[64:ff9b::c0a8:101]/',
    ]) {
        assert.equal(isPrivateOrLoopbackIp(host(url)), true, url);
    }
});

test('the metadata service is refused, even mapped or translated', () => {
    for (const url of ['http://169.254.169.254/', 'http://[::ffff:169.254.169.254]/', 'http://[::ffff:a9fe:a9fe]/', 'http://[64:ff9b::a9fe:a9fe]/', 'http://100.100.100.200/', 'http://[fe80::1]/']) {
        assert.equal(isMetadataIp(host(url)), true, url);
    }
});

test('a public address stays allowed', () => {
    for (const url of ['http://93.184.216.34/', 'http://[2606:2800:220:1:248:1893:25c8:1946]/', 'http://[::ffff:5db8:d822]/']) {
        assert.equal(isPrivateOrLoopbackIp(host(url)), false, url);
    }
    assert.equal(embeddedIPv4('::ffff:5db8:d822'), '93.184.216.34');
    assert.equal(embeddedIPv4('2606:2800:220:1:248:1893:25c8:1946'), null);
});
