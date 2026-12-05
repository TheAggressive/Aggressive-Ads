/**
 * Tests for the client-contract guard.
 *
 * The guard exists because a write half and a read half that never meet
 * will keep shipping as two complete, green pieces. So the cases that
 * matter here are the ways this lane could quietly stop working —
 * permitting a key with no reader, permitting a sequence nobody sends,
 * and passing over a tree whose files have been renamed.
 */

import { strict as assert } from 'node:assert';
import { spawnSync } from 'node:child_process';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test, { after } from 'node:test';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const CHECKER = path.join( HERE, 'check-client-contract.mjs' );

const FILES = {
	php: 'inc/Domain/class-slot-options.php',
	controller: 'inc/REST/class-fill-controller.php',
	view: 'src/blocks-interactivity/ad-slot/view.js',
	fill: 'src/blocks-interactivity/ad-slot/fill.js',
	staticHtml5: 'src/blocks-interactivity/ad-slot/static-html5.js',
	nativeVideo: 'src/blocks-interactivity/ad-slot/native-video.js',
	empty: 'src/blocks-interactivity/ad-slot/empty.js',
	rotation: 'src/blocks-interactivity/ad-slot/rotation.js',
	renderer: 'inc/Workflow/class-placement-slot.php',
	engine: 'inc/Workflow/class-decision-engine.php',
	service: 'inc/Workflow/class-fill-service.php',
	decisions: 'inc/REST/class-decisions-controller.php',
	batch: 'src/blocks-interactivity/ad-slot/batch.js',
	viewport: 'src/blocks-interactivity/ad-slot/viewport.js',
};

/*
 * A batch route and a client that satisfies it.
 *
 * The five tabs before each argument are load-bearing: the guard anchors on the
 * argument list's own indentation so the nested `items` shape inside `slots`
 * is not mistaken for a parameter of its own.
 */
const BASE_DECISIONS = `<?php
					'slots' => array(
						'type' => 'array',
						'items'             => array(
							'type' => 'string',
						),
					),
					'w'     => array(
						'type' => 'integer',
					),
	$slots = $request->get_param( 'slots' );
	$w = (int) $request->get_param( 'w' );
`;

const BASE_BATCH =
	'export const pageDecisions = async () => {\n\tconst endpoint = slots[ 0 ].dataset.aggrDecisions;\n\tconst body = { slots: slugs, w: viewportWidth() };\n};\n';

const BASE_FILL =
	"export const fillSlot = async ( root, sequence = 0 ) => {\n\tconst n = sequence;\n\tendpoint.searchParams.set( 'n', String( n ) );\n\tendpoint.searchParams.set( 'w', String( viewportWidth() ) );\n\timg.src = creative.image;\n\tif ( ! creative.sameTab ) { link.target = '_blank'; }\n\tlink.href = creative.click;\n\tsend( creative.token );\n\treturn creative.servable;\n};\n";

const roots = [];

after( async () => {
	await Promise.all(
		roots.map( ( dir ) => rm( dir, { recursive: true, force: true } ) )
	);
} );

/**
 * A passing tree: every key has a reader, the sequence is written, no E2E.
 *
 * @param {Partial<Record<keyof typeof FILES, string>>} overrides File contents.
 * @return {Promise<string>} Absolute scan root.
 */
async function root( overrides = {} ) {
	const dir = await mkdtemp( path.join( tmpdir(), 'aggr-client-' ) );
	roots.push( dir );

	const contents = {
		[ FILES.php ]: `<?php
	public function resolved_context( Refresh_Policy $policy ): array {
		return array(
			'rotate'            => true,
			'rotateSeconds'     => 30,
			'maxRefreshes'      => 6,
			'collapseWhenEmpty' => true,
		);
	}
`,
		/*
		 * Shaped like the real controller in the way the guard reads it.
		 *
		 * The parameter list used to be irrelevant here because the check
		 * hardcoded `n`. It derives them from the `args` declaration now, so a
		 * fixture without one exercises nothing — and said so, loudly, the
		 * first time this ran.
		 */
		[ FILES.controller ]:
			"<?php\n'args' => array(\n\t'slot' => array(\n\t\t'type' => 'string',\n\t),\n\t'n' => array(\n\t\t'type' => 'integer',\n\t),\n\t'w' => array(\n\t\t'type' => 'integer',\n\t),\n\t'p' => array(\n\t\t'type' => 'integer',\n\t),\n),\n$slot = (string) $request->get_param( 'slot' );\n$sequence = (int) $request->get_param( 'n' );\n$viewport = (int) $request->get_param( 'w' );\n$post_id = (int) $request->get_param( 'p' );\n",
		[ FILES.view ]:
			'const on = context.rotate;\nconst s = context.rotateSeconds;\nconst cap = rotationCap( context.maxRefreshes );\nawait pageDecisions();\nawait fillSlot( root, rotations );\n',
		[ FILES.fill ]: BASE_FILL,
		[ FILES.staticHtml5 ]: '',
		[ FILES.nativeVideo ]: '',
		[ FILES.empty ]:
			'export const collapses = ( context ) => false !== context?.collapseWhenEmpty;\n',
		[ FILES.rotation ]:
			'export const rotationCap = ( requested ) => Math.min( 100, requested );\n',
		[ FILES.renderer ]:
			"<?php\n$fill = add_query_arg( 'p', $page_id, $fill );\n'data-aggr-decisions' => rest_url( $path ),\n",
		[ FILES.decisions ]: BASE_DECISIONS,
		[ FILES.batch ]: BASE_BATCH,
		[ FILES.viewport ]:
			'export const viewportWidth = () => document.documentElement?.clientWidth ?? 0;\n',
		[ FILES.engine ]: `<?php
	public function payload_from_row( array $row, int $placement_id ): ?array {
		return array(
			'image'     => $image,
			'placement' => $placement_id,
			'sameTab'   => false,
		);
	}
`,
		[ FILES.service ]: `<?php
	private function house_creative( int $placement_id ): ?array {
		return array(
			'image'     => $image,
			'placement' => $placement_id,
		);
	}

	private function paid_creative( int $placement_id ): ?array {
		$payload['servable'] = (int) $decision['servable'];

		return $payload;
	}

	public function for_slots( array $slugs ): array {
		$paid['servable'] = (int) $decision['servable'];

		return $payloads;
	}

	private function with_tokens( array $payload ): array {
		$row['token'] = $minted['token'];
		$row['click'] = Click_Hop::url( $minted['token'] );

		unset( $row['placement'] );

		return $payload;
	}
`,
		...overrides,
	};

	for ( const [ relative, body ] of Object.entries( contents ) ) {
		const absolute = path.join( dir, relative );

		await mkdir( path.dirname( absolute ), { recursive: true } );
		await writeFile( absolute, body, 'utf8' );
	}

	return dir;
}

/**
 * Runs the guard against one scan root.
 *
 * @param {string} dir Scan root.
 * @return {{status: number, output: string}} Exit status and combined output.
 */
function run( dir ) {
	const result = spawnSync( process.execPath, [ CHECKER ], {
		env: { ...process.env, AGGR_CLIENT_CONTRACT_SCAN_DIR: dir },
		encoding: 'utf8',
	} );

	return {
		status: result.status ?? 1,
		output: `${ result.stdout ?? '' }${ result.stderr ?? '' }`,
	};
}

test( 'a creative key no client reads is refused', async () => {
	const dir = await root( {
		[ FILES.engine ]: `<?php
	public function payload_from_row( array $row, int $placement_id ): ?array {
		return array(
			'image'     => $image,
			'placement' => $placement_id,
			'sameTab'   => false,
			'brandNew'  => 1,
		);
	}
`,
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /"brandNew" on a creative/ );
} );

/*
 * The regression this lane was built for. `servable` is set after the return
 * array rather than inside it, and the first version of the parse read only
 * return arrays — so it reported a count and silently skipped the newest key.
 */
test( 'a key assigned after the return array is still checked', async () => {
	const dir = await root( {
		[ FILES.fill ]: BASE_FILL.replace(
			'\treturn creative.servable;\n',
			''
		),
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /"servable" on a creative/ );
} );

test( 'a key only one fill route adds is refused', async () => {
	const dir = await root( {
		[ FILES.service ]: `<?php
	private function house_creative( int $placement_id ): ?array {
		return array(
			'image'     => $image,
			'placement' => $placement_id,
		);
	}

	private function paid_creative( int $placement_id ): ?array {
		$payload['servable'] = (int) $decision['servable'];

		return $payload;
	}

	public function for_slots( array $slugs ): array {
		return $payloads;
	}

	private function with_tokens( array $payload ): array {
		$row['token'] = $minted['token'];
		$row['click'] = Click_Hop::url( $minted['token'] );

		unset( $row['placement'] );

		return $payload;
	}
`,
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /for_slots\(\) does not/ );
} );

test( 'a key with_tokens adds must still be read', async () => {
	const dir = await root( {
		[ FILES.fill ]: BASE_FILL.replace( '\tsend( creative.token );\n', '' ),
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /"token" on a creative/ );
} );

test( 'reading a key with_tokens strips is refused', async () => {
	const dir = await root( {
		[ FILES.fill ]: BASE_FILL.replace(
			'\timg.src = creative.image;\n',
			'\timg.src = creative.image;\n\tconst p = creative.placement;\n'
		),
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /with_tokens\(\) removes it/ );
} );

test( 'a docblock mentioning a creative key is not a reader', async () => {
	const dir = await root( {
		[ FILES.fill ]: BASE_FILL.replace(
			'\treturn creative.servable;\n',
			'\t/* creative.servable says how many could serve. */\n'
		),
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /"servable" on a creative/ );
} );

test( 'a payload the guard cannot parse fails rather than passing over nothing', async () => {
	const dir = await root( {
		[ FILES.engine ]:
			'<?php\n// The method moved and this lane never noticed.\n',
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /protecting nothing until the parse is fixed/ );
} );

test( 'a context key with no client reader is refused', async () => {
	const dir = await root( {
		[ FILES.view ]:
			'const on = context.rotate;\nconst s = context.rotateSeconds;\nawait pageDecisions();\nawait fillSlot( root, rotations );\n',
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /context\.maxRefreshes/ );
} );

test( 'a docblock quoting the key is not a reader', async () => {
	const dir = await root( {
		[ FILES.view ]:
			'/** context.maxRefreshes is the publisher cap. */\nconst on = context.rotate;\nconst s = context.rotateSeconds;\nawait pageDecisions();\nawait fillSlot( root, rotations );\n',
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1, output );
	assert.match( output, /context\.maxRefreshes/ );
} );

test( 'a client that never sends n is refused', async () => {
	const dir = await root( {
		[ FILES.fill ]:
			'export const fillSlot = async ( root ) => {\n\tawait fetch( url );\n};\n',
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /searchParams\.set/ );
} );

test( 'a dead maxRefreshes identifier without rotationCap is refused', async () => {
	const dir = await root( {
		[ FILES.view ]:
			'const on = context.rotate;\nconst s = context.rotateSeconds;\nconst unused = context.maxRefreshes;\nif ( rotations >= MAX_ROTATIONS ) {}\nawait pageDecisions();\nawait fillSlot( root, rotations );\n',
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1, output );
	assert.match( output, /rotationCap/ );
} );

test( 'fillSlot called without the incrementing counter is refused', async () => {
	const dir = await root( {
		[ FILES.view ]:
			'const on = context.rotate;\nconst s = context.rotateSeconds;\nconst cap = context.maxRefreshes;\nawait fillSlot( root );\n',
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /rotations/ );
} );

test( 'an e2e rotate request without a granted policy is refused', async () => {
	const dir = await root();

	await mkdir( path.join( dir, 'tests/e2e' ), { recursive: true } );
	await writeFile(
		path.join( dir, 'tests/e2e/seed-live-ad.php' ),
		'<?php\n$block = \'<!-- wp:aggr/ad-slot {"slot":"x","rotate":true} /-->\';\n',
		'utf8'
	);

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /set_refresh_policy/ );
} );

test( 'a grant in a different seed does not cover a rotate in this one', async () => {
	const dir = await root();

	await mkdir( path.join( dir, 'tests/e2e' ), { recursive: true } );
	await writeFile(
		path.join( dir, 'tests/e2e/seed-mappings.php' ),
		'<?php\n$placements->set_refresh_policy( $id, true, 1, 100 );\n',
		'utf8'
	);
	await writeFile(
		path.join( dir, 'tests/e2e/seed-live-ad.php' ),
		'<?php\n$block = \'<!-- wp:aggr/ad-slot {"slot":"x","rotate":true} /-->\';\n',
		'utf8'
	);

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match( output, /seed-live-ad\.php/ );
} );

test( 'the honest tree passes and says how much it read', async () => {
	const dir = await root();

	await mkdir( path.join( dir, 'tests/e2e' ), { recursive: true } );
	await writeFile(
		path.join( dir, 'tests/e2e/seed-live-ad.php' ),
		'<?php\n$placements->set_refresh_policy( $id, true, 1, 100 );\n$block = \'{"rotate":true}\';\n',
		'utf8'
	);

	const { status, output } = run( dir );

	assert.equal( status, 0, output );
	assert.match( output, /check-client-contract: ok \(4 context keys/ );
} );

test( 'a server-supplied parameter no renderer writes is refused', async () => {
	/*
	 * `p` is not sent by the browser — the server bakes it into the fill URL —
	 * so the client-side check does not apply to it and it would otherwise be
	 * exempt from every check. This is the assertion that replaces the
	 * exemption: something still has to supply it.
	 */
	const dir = await root( {
		[ FILES.renderer ]:
			"<?php\n$fill = rest_url( $path );\n'data-aggr-decisions' => rest_url( $path ),\n",
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1, output );
	assert.match( output, /does not add_query_arg\( 'p'/ );
} );

test( 'a server-supplied parameter the controller never reads is refused', async () => {
	const dir = await root( {
		[ FILES.controller ]:
			"<?php\n'args' => array(\n\t'slot' => array(\n\t\t'type' => 'string',\n\t),\n\t'n' => array(\n\t\t'type' => 'integer',\n\t),\n\t'w' => array(\n\t\t'type' => 'integer',\n\t),\n\t'p' => array(\n\t\t'type' => 'integer',\n\t),\n),\n$slot = (string) $request->get_param( 'slot' );\n$sequence = (int) $request->get_param( 'n' );\n$viewport = (int) $request->get_param( 'w' );\n",
	} );

	const { status, output } = run( dir );

	assert.equal( status, 1, output );
	assert.match( output, /never calls get_param\( 'p' \)/ );
} );

test( 'a renamed protected file fails rather than passing over nothing', async () => {
	const dir = await mkdtemp( path.join( tmpdir(), 'aggr-client-' ) );
	roots.push( dir );

	const { status, output } = run( dir );

	assert.equal( status, 1 );
	assert.match(
		output,
		/does not exist, so this lane is protecting nothing/
	);
} );
