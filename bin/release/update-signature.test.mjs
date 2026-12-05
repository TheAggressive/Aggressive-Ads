import assert from 'node:assert/strict';
import { createPrivateKey, generateKeyPairSync } from 'node:crypto';
import test from 'node:test';

import {
	signStatement,
	statement,
	verifyStatement,
	withPinnedKey,
} from './update-signature.mjs';

// Shared with tests/php/Unit/Update/UpdateSignatureTest.php. Ed25519 is
// deterministic, so a fixed seed gives a fixed signature, and both languages
// asserting the same bytes is what keeps the signer and the verifier agreed.
const SEED = Buffer.from([...Array(32).keys()]);
const VECTOR = {
	publicKey: 'A6EHv/POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg=',
	version: '1.4.0',
	checksum: 'a'.repeat(64),
	signature:
		't/bGJ9oSCrXjvvB1DP/zQTxqeiebvEn++bBkHeiRVhRrxeEgL1KUMH7HW+zfTs5qcl1/YSaC3e4MQ9fsNiUjAA==',
};

const seededPem = () =>
	createPrivateKey({
		key: Buffer.concat([Buffer.from('302e020100300506032b657004220420', 'hex'), SEED]),
		format: 'der',
		type: 'pkcs8',
	}).export({ format: 'pem', type: 'pkcs8' });

test('the statement binds the package name, version and checksum', () => {
	assert.equal(
		statement('1.4.0', 'A'.repeat(64)),
		`aggressive-ads-update-v1\naggressive-ads\n1.4.0\n${'a'.repeat(64)}\n`
	);
	assert.throws(() => statement('v1.4.0', 'a'.repeat(64)));
	assert.throws(() => statement('1.4.0', 'not-a-digest'));
});

test('signing reproduces the shared vector that PHP verifies', () => {
	assert.equal(signStatement(seededPem(), VECTOR.version, VECTOR.checksum), VECTOR.signature);
	assert.ok(
		verifyStatement(VECTOR.publicKey, `${VECTOR.signature}\n`, VECTOR.version, VECTOR.checksum)
	);
});

test('a signature does not carry over to another version, checksum or key', () => {
	const other = generateKeyPairSync('ed25519').privateKey.export({ format: 'pem', type: 'pkcs8' });

	assert.equal(verifyStatement(VECTOR.publicKey, VECTOR.signature, '1.4.1', VECTOR.checksum), false);
	assert.equal(
		verifyStatement(VECTOR.publicKey, VECTOR.signature, VECTOR.version, 'b'.repeat(64)),
		false
	);
	assert.equal(
		verifyStatement(
			VECTOR.publicKey,
			signStatement(other, VECTOR.version, VECTOR.checksum),
			VECTOR.version,
			VECTOR.checksum
		),
		false
	);
	assert.equal(verifyStatement(VECTOR.publicKey, 'short', VECTOR.version, VECTOR.checksum), false);
});

test('a key that is not Ed25519 is refused rather than used', () => {
	const rsa = generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey.export({
		format: 'pem',
		type: 'pkcs8',
	});

	assert.throws(() => signStatement(rsa, VECTOR.version, VECTOR.checksum), /not an Ed25519/);
});

test('pinning rewrites only the declared key', () => {
	const source = "<?php\nfinal class X {\n\tpublic const PUBLIC_KEY = '';\n}\n";

	assert.equal(
		withPinnedKey(source, VECTOR.publicKey),
		`<?php\nfinal class X {\n\tpublic const PUBLIC_KEY = '${VECTOR.publicKey}';\n}\n`
	);
	assert.throws(() => withPinnedKey('<?php // nothing here', VECTOR.publicKey));
});
