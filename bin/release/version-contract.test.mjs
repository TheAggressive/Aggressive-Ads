import assert from 'node:assert/strict';
import { mkdtemp, mkdir, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import {
	assertSourceVersions,
	assertVersion,
	DEVELOPMENT_VERSION,
	writeSourceVersions,
} from './version-contract.mjs';

// Written as literal text, not via JSON.stringify: the fixture has to carry the
// Prettier-formatted shape of the real files — inline arrays included — or it
// cannot catch a writer that reformats them out from under `format:check`.
function manifestJson(version) {
	return `{\n\t"name": "fixture",\n\t"version": "${version}",\n\t"private": true,\n\t"browserslist": [ "defaults" ]\n}\n`;
}

function blockJson(version) {
	return `{\n\t"apiVersion": 3,\n\t"name": "aggr/placement",\n\t"version": "${version}",\n\t"keywords": [ "ad", "advertising" ]\n}\n`;
}

async function fixture(version = '1.2.3', manifest = DEVELOPMENT_VERSION) {
	const root = await mkdtemp(path.join(os.tmpdir(), 'aggr-version-'));
	await mkdir(path.join(root, 'tests/php'), { recursive: true });
	await mkdir(path.join(root, 'src/blocks-interactivity/ad-slot'), { recursive: true });
	await Promise.all([
		writeFile(path.join(root, 'package.json'), manifestJson(manifest)),
		writeFile(
			path.join(root, 'aggressive-ads.php'),
			`/**\n * Version:           ${version}\n */\ndefine( 'AGGR_VERSION', '${version}' );\n`
		),
		writeFile(
			path.join(root, 'src/blocks-interactivity/ad-slot/block.json'),
			blockJson(version)
		),
		writeFile(
			path.join(root, 'README.md'),
			`| Plugin | Aggressive Ads \`${version}\` |\n`
		),
		writeFile(
			path.join(root, 'tests/php/bootstrap-unit.php'),
			`<?php\ndefine( 'AGGR_VERSION', '${version}' );\n`
		),
		writeFile(
			path.join(root, 'tests/php/phpstan-bootstrap.php'),
			`<?php\ndefine( 'AGGR_VERSION', '${version}' );\n`
		),
	]);

	return root;
}

test('accepts a placeholder manifest beside one real version elsewhere', async (context) => {
	const root = await fixture();
	context.after(() => rm(root, { recursive: true, force: true }));
	assert.equal(await assertSourceVersions(root), '1.2.3');
});

test('rejects a manifest that names a real version', async (context) => {
	const root = await fixture('1.2.3', '1.2.3');
	context.after(() => rm(root, { recursive: true, force: true }));
	await assert.rejects(
		assertSourceVersions(root),
		/package\.json version must be 0\.0\.0-development/u
	);
});

// The failure that actually happens: one WordPress-facing file bumped and the
// rest left behind, so a development install disagrees with itself.
test('rejects drift between the WordPress-facing declarations', async (context) => {
	const root = await fixture();
	context.after(() => rm(root, { recursive: true, force: true }));
	await writeFile(
		path.join(root, 'README.md'),
		'| Plugin | Aggressive Ads `9.9.9` |\n'
	);
	await assert.rejects( assertSourceVersions(root), /disagree/u );
});

test('rejects a WordPress-facing version that is not strict semver', async (context) => {
	const root = await fixture(DEVELOPMENT_VERSION);
	context.after(() => rm(root, { recursive: true, force: true }));
	await assert.rejects( assertSourceVersions(root), /strict x\.y\.z semver/u );
});

test('rejects a planned release version that is not strict semver', () => {
	assert.throws(
		() => assertVersion('v2.0.0', 'Planned release version'),
		/strict x\.y\.z semver/u
	);
});

test('accepts a strict planned release version', () => {
	assert.doesNotThrow(() => assertVersion('2.0.0', 'Planned release version'));
});

test('writing updates every declaration WordPress reads', async (context) => {
	const root = await fixture('1.0.0');
	context.after(() => rm(root, { recursive: true, force: true }));

	assert.equal(await writeSourceVersions('2.5.1', root), '2.5.1');
});

// The manifest is the one file that must not move. Writing a release version
// into it would put the repository back in the state the version-PR machinery
// existed to maintain.
test('writing leaves the manifest on the development placeholder', async (context) => {
	const root = await fixture('1.0.0');
	context.after(() => rm(root, { recursive: true, force: true }));

	await writeSourceVersions('2.5.1', root);

	const manifest = JSON.parse(
		await readFile(path.join(root, 'package.json'), 'utf8')
	);

	assert.equal(manifest.version, DEVELOPMENT_VERSION);
});

test('writing rewrites JSON without reformatting anything else', async (context) => {
	const root = await fixture('1.0.0');
	context.after(() => rm(root, { recursive: true, force: true }));

	await writeSourceVersions('2.5.1', root);

	assert.equal(
		await readFile(path.join(root, 'src/blocks-interactivity/ad-slot/block.json'), 'utf8'),
		blockJson('2.5.1')
	);
});

test('writing refuses a version that is not strict semver', async (context) => {
	const root = await fixture('1.0.0');
	context.after(() => rm(root, { recursive: true, force: true }));

	await assert.rejects(
		writeSourceVersions('v2.5.1', root),
		/strict x\.y\.z semver/u
	);
});

// The release job commits only the paths it lists, so a declaration the writer
// moves to a new file is written and then left out of the sync pull request,
// which then fails this very contract and never merges. It happened once: the
// placement block moved and the list kept naming the old file.
test('the version-sync job commits every file the writer changes', async (context) => {
	const root = await fixture('1.2.3');
	context.after(() => rm(root, { recursive: true, force: true }));

	const snapshot = async () => {
		const files = (await readdir(root, { recursive: true, withFileTypes: true }))
			.filter((entry) => entry.isFile())
			.map((entry) => path.relative(root, path.join(entry.parentPath, entry.name)));

		return Object.fromEntries(
			await Promise.all(files.map(async (file) => [file, await readFile(path.join(root, file), 'utf8')]))
		);
	};

	const before = await snapshot();
	await writeSourceVersions('1.2.4', root);
	const after = await snapshot();
	const changed = Object.keys(after).filter((file) => after[file] !== before[file]);

	const workflow = await readFile(
		path.resolve(import.meta.dirname, '../../.github/workflows/ci.yml'),
		'utf8'
	);
	const block = /^\s+version-sync:\n[\s\S]*?^\s+add-paths: \|\n((?:^\s+\S.*\n)+)/mu.exec(workflow);
	assert.ok(block, 'version-sync must list its add-paths');
	const listed = block[1].split('\n').map((line) => line.trim()).filter(Boolean);

	assert.ok(changed.length > 0, 'the writer changed nothing, so this test proves nothing');
	assert.deepEqual(changed.filter((file) => !listed.includes(file)), []);
});
