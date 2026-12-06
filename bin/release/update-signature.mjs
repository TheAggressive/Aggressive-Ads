/**
 * The release side of `Aggressive\Ads\Update\Update_Signature`.
 *
 * Installed sites accept an update only when its `.zip.sig` verifies against
 * the public key pinned in `inc/Update/class-update-signature.php`. This module
 * writes the same statement PHP verifies, and reads the pinned key from that
 * file rather than keeping a second copy, so the release job can refuse to
 * publish a signature that installed sites would reject.
 */

import { createHash, createPrivateKey, createPublicKey, sign, verify } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import path from 'node:path';

export const CONTEXT = 'aggressive-ads-update-v1';
export const SIGNATURE_SUFFIX = '.sig';
export const PHP_KEY_FILE = 'inc/Update/class-update-signature.php';

// RFC 8410 SubjectPublicKeyInfo prefix for a raw 32-byte Ed25519 key.
const SPKI_PREFIX = Buffer.from('302a300506032b6570032100', 'hex');
const KEY_PATTERN = /public const PUBLIC_KEY = '([A-Za-z0-9+/=]*)';/;

/**
 * The exact bytes that are signed. Mirrors `Update_Signature::statement()`.
 *
 * @param {string} version  Strict semantic version, without the `v`.
 * @param {string} checksum Hex SHA-256 of the ZIP.
 * @return {string} Statement.
 */
export function statement(version, checksum) {
	if (!/^\d+\.\d+\.\d+$/.test(version)) {
		throw new Error(`Not a release version: ${version}`);
	}
	if (!/^[a-f0-9]{64}$/i.test(checksum)) {
		throw new Error('Not a SHA-256 checksum.');
	}

	return `${CONTEXT}\naggressive-ads\n${version}\n${checksum.toLowerCase()}\n`;
}

/**
 * Hex SHA-256 of a file's bytes.
 *
 * @param {string} file Path.
 * @return {Promise<string>} Digest.
 */
export async function sha256File(file) {
	return createHash('sha256')
		.update(await readFile(file))
		.digest('hex');
}

/**
 * Base64 signature over the statement.
 *
 * @param {string} privateKeyPem PKCS#8 PEM Ed25519 private key.
 * @param {string} version       Release version.
 * @param {string} checksum      ZIP SHA-256.
 * @return {string} Base64 signature, the `.zip.sig` body.
 */
export function signStatement(privateKeyPem, version, checksum) {
	const key = createPrivateKey(privateKeyPem);

	if (key.asymmetricKeyType !== 'ed25519') {
		throw new Error('The signing key is not an Ed25519 private key.');
	}

	return sign(null, Buffer.from(statement(version, checksum)), key).toString('base64');
}

/**
 * Whether a signature verifies, exactly as an installed site would check it.
 *
 * @param {string} publicKeyBase64 Raw 32-byte key, base64.
 * @param {string} signature       Base64 signature.
 * @param {string} version         Release version.
 * @param {string} checksum        ZIP SHA-256.
 * @return {boolean} Whether it verifies.
 */
export function verifyStatement(publicKeyBase64, signature, version, checksum) {
	const raw = Buffer.from(publicKeyBase64, 'base64');
	const sig = Buffer.from(signature.trim(), 'base64');

	if (raw.length !== 32 || sig.length !== 64) {
		return false;
	}

	const key = createPublicKey({
		key: Buffer.concat([SPKI_PREFIX, raw]),
		format: 'der',
		type: 'spki',
	});

	return verify(null, Buffer.from(statement(version, checksum)), key, sig);
}

/**
 * Raw base64 public key for a private key.
 *
 * @param {import('node:crypto').KeyObject} privateKey Ed25519 private key.
 * @return {string} Base64 of the 32-byte public key.
 */
export function rawPublicKey(privateKey) {
	const der = createPublicKey(privateKey).export({ format: 'der', type: 'spki' });

	return der.subarray(SPKI_PREFIX.length).toString('base64');
}

/**
 * The public key installed sites verify against.
 *
 * @param {string} root Repository root.
 * @return {Promise<string>} Base64 key; empty when none is pinned.
 */
export async function pinnedPublicKey(root) {
	const source = await readFile(path.join(root, PHP_KEY_FILE), 'utf8');
	const match = KEY_PATTERN.exec(source);

	if (!match) {
		throw new Error(`${PHP_KEY_FILE} no longer declares PUBLIC_KEY in the expected form.`);
	}

	return match[1];
}

/**
 * The PHP source with a new pinned key.
 *
 * @param {string} source          Current file contents.
 * @param {string} publicKeyBase64 New key.
 * @return {string} Updated contents.
 */
export function withPinnedKey(source, publicKeyBase64) {
	if (!KEY_PATTERN.test(source)) {
		throw new Error(`${PHP_KEY_FILE} no longer declares PUBLIC_KEY in the expected form.`);
	}

	return source.replace(KEY_PATTERN, `public const PUBLIC_KEY = '${publicKeyBase64}';`);
}
