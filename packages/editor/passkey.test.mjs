// node --test packages/editor/passkey.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { assertionBody, attestationBody, browserProblem, creationOptions, fromB64, isIpHost, markSeen, passkeysHere, requestOptions, signInWithPasskey, toB64, unseenPasskeys } from './passkey.mjs';

// What Chromium's virtual authenticator sent (the server's tests read the same file).
const fx = JSON.parse(readFileSync(new URL('../server/fixtures/passkeys-chromium.json', import.meta.url), 'utf8'));

test('base64url without padding, both ways', () => {
  assert.deepEqual([...fromB64('-_8')], [0xfb, 0xff]);
  assert.equal(toB64(new Uint8Array([0xfb, 0xff])), '-_8');
  assert.equal(toB64(new Uint8Array([1, 2, 3]).buffer), 'AQID');
  // A view into a larger buffer: only its own bytes.
  assert.equal(toB64(new Uint8Array([9, 1, 2, 3, 9]).subarray(1, 4)), 'AQID');
  for (const s of [fx['-7'].register.attestationObject, fx['-257'].signIn.signature, fx.userHandle]) assert.equal(toB64(fromB64(s)), s);
});

test('an IP address is no passkey\'s site; a name is', () => {
  for (const host of ['127.0.0.1', '192.168.0.10', '[::1]', '::1']) assert.equal(isIpHost(host), true, host);
  for (const host of ['localhost', 'cms.example.com', 'example.com']) assert.equal(isIpHost(host), false, host);
  const credential = function PublicKeyCredential() {};
  assert.equal(passkeysHere({ PublicKeyCredential: credential, location: { hostname: 'localhost' } }), true);
  assert.equal(passkeysHere({ PublicKeyCredential: credential, location: { hostname: '127.0.0.1' } }), false);
  assert.equal(passkeysHere({ location: { hostname: 'localhost' } }), false, 'a browser without passkeys');
});

test('the server\'s options become what navigator.credentials takes', () => {
  const get = requestOptions({ challenge: fx.signInChallenge, rpId: 'localhost', timeout: 300000, userVerification: 'required', allowCredentials: [] });
  assert.ok(get.challenge instanceof Uint8Array);
  assert.equal(toB64(get.challenge), fx.signInChallenge);
  assert.equal(get.rpId, 'localhost');
  assert.deepEqual(get.allowCredentials, []);
  const create = creationOptions({
    challenge: fx.registerChallenge,
    rp: { id: 'localhost', name: 'WebGenEngine' },
    user: { id: fx.userHandle, name: 'chief', displayName: 'chief' },
    pubKeyCredParams: [-50, -49, -48, -35, -257, -7].map((alg) => ({ type: 'public-key', alg })),
    excludeCredentials: [{ type: 'public-key', id: fx['-7'].register.id, transports: ['internal'] }],
  });
  assert.equal(toB64(create.challenge), fx.registerChallenge);
  assert.equal(toB64(create.user.id), fx.userHandle);
  assert.equal(create.user.name, 'chief');
  assert.equal(toB64(create.excludeCredentials[0].id), fx['-7'].register.id);
  assert.deepEqual(create.excludeCredentials[0].transports, ['internal']);
  assert.deepEqual(create.pubKeyCredParams.map((p) => p.alg), [-50, -49, -48, -35, -257, -7]);
});

test('the browser\'s answers become what the server reads, byte for byte', () => {
  const s = fx['-7'].signIn;
  const signed = { rawId: fromB64(s.id).buffer, response: { clientDataJSON: fromB64(s.clientDataJSON).buffer, authenticatorData: fromB64(s.authenticatorData).buffer, signature: fromB64(s.signature).buffer, userHandle: fromB64(s.userHandle).buffer } };
  assert.deepEqual(assertionBody(signed), { id: s.id, clientDataJSON: s.clientDataJSON, authenticatorData: s.authenticatorData, signature: s.signature, userHandle: s.userHandle });
  assert.equal(assertionBody({ ...signed, response: { ...signed.response, userHandle: null } }).userHandle, null);
  const r = fx['-257'].register;
  const made = { rawId: fromB64(r.id).buffer, response: { clientDataJSON: fromB64(r.clientDataJSON).buffer, attestationObject: fromB64(r.attestationObject).buffer, getTransports: () => ['internal'] } };
  assert.deepEqual(attestationBody(made, '仕事のパソコン'), { name: '仕事のパソコン', id: r.id, clientDataJSON: r.clientDataJSON, attestationObject: r.attestationObject, transports: ['internal'] });
  assert.deepEqual(attestationBody({ ...made, response: { ...made.response, getTransports: undefined } }, 'x').transports, []);
});

test('what went wrong in the browser, in words', () => {
  assert.match(browserProblem({ name: 'NotAllowedError' }, 'sign-in'), /キャンセル.*ユーザー名とパスワード/);
  assert.match(browserProblem({ name: 'NotAllowedError' }, 'add'), /追加がキャンセル/);
  assert.match(browserProblem({ name: 'InvalidStateError' }, 'add'), /すでに登録/);
  assert.match(browserProblem({ name: 'SecurityError' }, 'sign-in'), /アドレス/);
  assert.match(browserProblem({ name: 'NotSupportedError' }, 'add'), /対応していません/);
  assert.match(browserProblem(new Error('x'), 'add'), /追加できませんでした/);
  assert.match(browserProblem(undefined, 'sign-in'), /ログインできませんでした/);
  // One not listed: its name at the end of the sentence, labelled (wording.md); nothing else of it.
  assert.equal(browserProblem({ name: 'UnknownError' }, 'sign-in'), 'パスキーでログインできませんでした（エラーコード: UnknownError）。もう一度試してください。');
  assert.equal(browserProblem({ name: '<b>x</b>' }, 'add'), 'パスキーを追加できませんでした。もう一度試してください。');
  assert.equal(browserProblem(undefined, 'add'), 'パスキーを追加できませんでした。もう一度試してください。');
});

test('passkeys added lately: told of in a browser until seen there (passkey.md §2.8)', () => {
  const store = new Map();
  const storage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) };
  const told = [{ id: 7, name: 'Windows の Chrome', createdAt: 1 }, { id: 9, name: 'スマートフォン', createdAt: 2 }];
  assert.deepEqual(unseenPasskeys(told, storage).map((p) => p.id), [7, 9]);
  markSeen([told[0]], storage);
  assert.deepEqual(unseenPasskeys(told, storage).map((p) => p.id), [9]);
  markSeen([told[1], told[1], { id: 'x', createdAt: 3 }, 5], storage);
  assert.deepEqual(unseenPasskeys(told, storage), []);
  assert.deepEqual(JSON.parse(store.get('wge-passkeys-seen')), ['7:1', '9:2']);
  // The re-review's N1: a passkey seen here is named by its number and when it was added. Another with
  // the same number (one deleted, then another added; or another person's on a shared browser) is told of.
  assert.deepEqual(unseenPasskeys([{ id: 7, name: 'Windows の Chrome', createdAt: 5 }], storage).map((p) => p.createdAt), [5]);
  // Marks of the earlier shape (numbers alone) hide nothing.
  assert.equal(unseenPasskeys(told, { getItem: () => '[7,9]', setItem() {} }).length, 2);
  // Another browser (another storage) has seen none of them.
  assert.equal(unseenPasskeys(told, { getItem: () => null, setItem() {} }).length, 2);
  // What is not a list, and a broken store, tell nothing or everything, never throw.
  assert.deepEqual(unseenPasskeys(undefined, storage), []);
  assert.deepEqual(unseenPasskeys([{ id: 1, name: 'n' }], storage), []);
  assert.equal(unseenPasskeys(told, { getItem: () => '{broken', setItem() {} }).length, 2);
  assert.equal(unseenPasskeys(told, { getItem() { throw new Error('no storage'); } }).length, 2);
  assert.doesNotThrow(() => markSeen([told[0]], { getItem: () => null, setItem() { throw new Error('full'); } }));
  assert.doesNotThrow(() => markSeen(undefined, storage));
  for (let i = 0; i < 60; i++) markSeen([{ id: 100 + i, createdAt: 10 + i }], storage);
  assert.equal(JSON.parse(store.get('wge-passkeys-seen')).length, 50);
});

test('signing in: the server\'s challenge, the device, the server\'s check', async () => {
  const calls = [];
  const s = fx['-7'].signIn;
  const call = async (path, body) => {
    calls.push([path, body]);
    if (path === '/login/passkey/begin') return { wge: 1, ok: true, publicKey: { challenge: fx.signInChallenge, rpId: 'localhost', userVerification: 'required', allowCredentials: [] } };
    return { wge: 1, ok: true, account: { name: 'chief' } };
  };
  let asked = null;
  const credentials = { get: async (options) => { asked = options; return { rawId: fromB64(s.id).buffer, response: { clientDataJSON: fromB64(s.clientDataJSON).buffer, authenticatorData: fromB64(s.authenticatorData).buffer, signature: fromB64(s.signature).buffer, userHandle: fromB64(s.userHandle).buffer } }; } };
  const res = await signInWithPasskey(call, credentials);
  assert.equal(res.ok, true);
  assert.equal(toB64(asked.publicKey.challenge), fx.signInChallenge);
  assert.deepEqual(calls.map(([p]) => p), ['/login/passkey/begin', '/login/passkey']);
  assert.equal(calls[1][1].signature, s.signature);
  // The device said no: nothing more is sent, and the words say so.
  calls.length = 0;
  const no = await signInWithPasskey(call, { get: async () => { throw Object.assign(new Error('no'), { name: 'NotAllowedError' }); } });
  assert.equal(no.ok, false);
  assert.equal(no.reason, 'browser');
  assert.match(no.message, /キャンセル/);
  assert.deepEqual(calls.map(([p]) => p), ['/login/passkey/begin']);
  // The server said no at the start: its answer as it is.
  const refused = await signInWithPasskey(async () => ({ wge: 1, ok: false, reason: 'passkey-address', message: 'ここでは使えません' }), credentials);
  assert.equal(refused.reason, 'passkey-address');
});
