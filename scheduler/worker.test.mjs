import assert from 'node:assert/strict';
import test from 'node:test';
import worker from './worker.mjs';

const env = { GITHUB_DISPATCH_TOKEN: 'fixture-token' };
const now = () => ({ scheduledTime: Date.now() });

test('dispatches the fixed workflow and defaults to offline preflight', async (t) => {
    const fetch = t.mock.method(globalThis, 'fetch', async () => new Response(null, { status: 204 }));
    await worker.scheduled(now(), env);
    const [url, options] = fetch.mock.calls[0].arguments;
    assert.equal(url, 'https://api.github.com/repos/RockyBhoi/kotak/actions/workflows/main.yml/dispatches');
    assert.equal(options.method, 'POST');
    assert.equal(options.redirect, 'manual');
    assert.equal(options.headers.Authorization, 'Bearer fixture-token');
    assert.deepEqual(JSON.parse(options.body), {
        ref: 'main',
        inputs: { mode: 'preflight', dispatch_source: 'cloudflare-workers' },
    });
});

test('sends auto only when explicitly configured', async (t) => {
    const fetch = t.mock.method(globalThis, 'fetch', async () => new Response('{}', { status: 200 }));
    await worker.scheduled(now(), { ...env, PAPER_DISPATCH_MODE: 'auto' });
    assert.equal(JSON.parse(fetch.mock.calls[0].arguments[1].body).inputs.mode, 'auto');
});

test('rejects missing credentials, unsupported modes and overdue events before calling GitHub', async (t) => {
    const fetch = t.mock.method(globalThis, 'fetch');
    await assert.rejects(worker.scheduled(now(), {}), /secret binding/);
    await assert.rejects(worker.scheduled(now(), { ...env, PAPER_DISPATCH_MODE: 'run' }), /dispatch mode/);
    await assert.rejects(worker.scheduled({ scheduledTime: Date.now() - 3600000 }, env), /too old/);
    assert.equal(fetch.mock.callCount(), 0);
});

test('reports GitHub errors without including the response body', async (t) => {
    t.mock.method(globalThis, 'fetch', async () => new Response('private response', { status: 403 }));
    await assert.rejects(worker.scheduled(now(), env), { message: 'GitHub dispatch failed (HTTP 403)' });
});

test('rejects redirects without making a second request with the token', async (t) => {
    const fetch = t.mock.method(globalThis, 'fetch', async () => new Response(null, {
        status: 302,
        headers: { Location: 'https://example.invalid/' },
    }));
    await assert.rejects(worker.scheduled(now(), env), { message: 'GitHub dispatch failed (HTTP 302)' });
    assert.equal(fetch.mock.callCount(), 1);
});
