/**
 * Generates the update signing key pair.
 *
 *   node bin/release/signing-key.mjs <private-key-file>
 *
 * Writes the PKCS#8 PEM private key to a new file (mode 0600, never
 * overwritten) and pins the public half in `inc/Update/class-update-signature.php`.
 * The private key is not printed. Store it as the `AGGR_UPDATE_SIGNING_KEY`
 * secret on the `production` environment, then delete the file:
 *
 *   gh secret set AGGR_UPDATE_SIGNING_KEY --env production < <private-key-file>
 *
 * Installed sites trust only the pinned key, so replacing it is a rotation:
 * see docs/runbook.md before running this when a key is already pinned.
 */

import { generateKeyPairSync } from 'node:crypto';
import { readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import { PHP_KEY_FILE, pinnedPublicKey, rawPublicKey, withPinnedKey } from './update-signature.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

async function main([output, flag]) {
	if (!output) {
		throw new Error('Usage: signing-key.mjs <private-key-file> [--rotate]');
	}

	if ('' !== (await pinnedPublicKey(ROOT)) && '--rotate' !== flag) {
		throw new Error(
			'A signing key is already pinned. Replacing it is a rotation (docs/runbook.md); pass --rotate to proceed.'
		);
	}

	const { privateKey } = generateKeyPairSync('ed25519');

	// `wx` refuses an existing file, so a key is never silently replaced.
	await writeFile(output, privateKey.export({ format: 'pem', type: 'pkcs8' }), {
		flag: 'wx',
		mode: 0o600,
	});

	const keyFile = path.join(ROOT, PHP_KEY_FILE);
	const publicKey = rawPublicKey(privateKey);

	await writeFile(keyFile, withPinnedKey(await readFile(keyFile, 'utf8'), publicKey));

	console.log(`Private key written to ${output} (mode 0600).`);
	console.log(`Public key pinned in ${PHP_KEY_FILE}: ${publicKey}`);
}

main(process.argv.slice(2)).catch((error) => {
	console.error(`signing-key: ${error.message}`);
	process.exit(1);
});
