/*
 * Project: Dabing
 * Repository: klusik/dabing
 * File: scripts/audit-mp3-worker.js
 * Module Type: Node regression audit
 * Purpose: Verify the production worker can encode a maximum-length export.
 * Responsibilities: Run the worker with its bundled encoder and inspect MP3 frames.
 * Author: Rudolf Klusal
 * License: All rights reserved
 */
'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { pathToFileURL } = require('node:url');
const { createContext, runInContext } = require('node:vm');

/**
 * Expected MP3 format and supported duration.
 * Type: number per value
 * Units: Hz, bits per second, and seconds respectively
 * Scope: one maximum-length worker request
 * Consumers: PCM fixture and MP3 frame assertions
 * Rationale: enforce the published mono 44.1 kHz, 320 kb/s format even on
 * a three-minute take plus its four-second effect tail.
 * Values: 44100 Hz, 320000 bits per second, and 184 seconds
 */
const SAMPLE_RATE_HZ = 44100;
const BITRATE_BITS_PER_SECOND = 320000;
const MAX_RENDER_SECONDS = 184;

const workerPath = join(__dirname, '..', 'public', 'assets', 'mp3-worker.js');
const workerUrl = pathToFileURL(workerPath);
let response;
const self = {
    postMessage: (message) => { response = message; }
};
const context = createContext({
    self,
    Int16Array,
    importScripts: (specifier) => {
        const url = new URL(specifier, workerUrl);
        runInContext(readFileSync(url, 'utf8'), context, { filename: url.pathname });
    }
});
runInContext(readFileSync(workerPath, 'utf8'), context, { filename: workerPath });

// Silence exercises the full CBR byte budget. The first sample is a
// full-scale positive PCM impulse to exercise a transient too.
const samples = new Int16Array(SAMPLE_RATE_HZ * MAX_RENDER_SECONDS);
samples[0] = 32767;
self.onmessage({ data: { samples, sampleRate: SAMPLE_RATE_HZ } });
assert.equal(response?.ok, true, 'Worker rejected the maximum-length export');

const encoded = Buffer.from(response.buffer);
// There are eight bits per byte and 1152 samples per MPEG-1 Layer III frame.
const bytesPerSecond = BITRATE_BITS_PER_SECOND / 8;
const unpaddedFrameBytes = Math.floor(bytesPerSecond * 1152 / SAMPLE_RATE_HZ);
assert.ok(encoded.length >= bytesPerSecond * MAX_RENDER_SECONDS,
    'Encoded audio is shorter than the requested 320 kb/s stream');

let offset = 0;
while (offset < encoded.length) {
    // A 4-byte header starts with frame sync, MPEG-1, and Layer III.
    assert.ok(offset + 4 <= encoded.length, 'Truncated MP3 header');
    const header = encoded.readUInt32BE(offset);
    assert.equal(header >>> 17, 0x7ffd, 'Expected an MPEG-1 Layer III frame');
    // Indices 14 and 0 represent 320 kb/s and 44.1 kHz, and mode 3 is mono.
    assert.equal((header >>> 12) & 0xf, 14, 'Expected constant 320 kb/s');
    assert.equal((header >>> 10) & 0x3, 0, 'Expected a 44.1 kHz sample rate');
    assert.equal((header >>> 6) & 0x3, 3, 'Expected a mono channel');
    offset += unpaddedFrameBytes + ((header >>> 9) & 1);
}
assert.equal(offset, encoded.length, 'Truncated final MP3 frame');
console.log('PASS MP3 worker: 184 seconds, mono 44.1 kHz, constant 320 kb/s.');
