/**
 * Signs, or verifies the signature of, one release package.
 *
 *   node bin/release/sign-package.mjs sign <version> [dir]
 *   node bin/release/sign-package.mjs verify <version> [dir]
 *
 * `sign` reads the PKCS#8 PEM key from `AGGR_UPDATE_SIGNING_KEY`, checks the ZIP
 * against its `.sha256` sidecar, and writes `aggressive-ads-<version>.zip.sig`.
 * Both modes then verify against the key pinned in the plugin, so a release
 * signed with any other key fails here instead of on every installed site.
 * `dir` defaults to `release/`.
 */

import { readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import {
	pinnedPublicKey,
	sha256File,
	SIGNATURE_SUFFIX,
	signStatement,
	verifyStatement,
} from './update-signature.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

async function main([mode, version, dir = 'release']) {
	if (!['sign', 'verify'].includes(mode) || !/^\d+\.\d+\.\d+$/.test(version ?? '')) {
		throw new Error('Usage: sign-package.mjs sign|verify <version> [dir]');
	}

	const zip = path.resolve(dir, `aggressive-ads-${version}.zip`);
	const signatureFile = `${zip}${SIGNATURE_SUFFIX}`;
	const checksum = await sha256File(zip);
	const sidecar = (await readFile(`${zip}.sha256`, 'utf8')).trim().split(/\s+/)[0];

	if (sidecar.toLowerCase() !== checksum) {
		throw new Error(`${path.basename(zip)} does not match its .sha256 sidecar.`);
	}

	const publicKey = await pinnedPublicKey(ROOT);

	if ('' === publicKey) {
		throw new Error('No update signing key is pinned. Run bin/release/signing-key.mjs.');
	}

	let signature;

	if ('sign' === mode) {
		const pem = process.env.AGGR_UPDATE_SIGNING_KEY ?? '';

		if ('' === pem.trim()) {
			throw new Error('AGGR_UPDATE_SIGNING_KEY is not set; refusing to publish an unsigned release.');
		}

		signature = signStatement(pem, version, checksum);
	} else {
		signature = await readFile(signatureFile, 'utf8');
	}

	// Checked before anything is written, so a failed run leaves no signature
	// behind for a later step to upload.
	if (!verifyStatement(publicKey, signature, version, checksum)) {
		throw new Error(
			`${path.basename(signatureFile)} does not verify against the pinned key. Installed sites would refuse this update.`
		);
	}

	if ('sign' === mode) {
		await writeFile(signatureFile, `${signature.trim()}\n`);
	}

	console.log(`${path.basename(zip)} ${version} signature verifies against the pinned key.`);
}

main(process.argv.slice(2)).catch((error) => {
	console.error(`sign-package: ${error.message}`);
	process.exit(1);
});
