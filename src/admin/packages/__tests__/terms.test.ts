import { compileTerms, presetFor, PRESETS, readTerms } from '../terms';

describe( 'package delivery terms', () => {
	it( 'reads empty terms as no defaults, at the line-item starting values', () => {
		expect( readTerms( {} ) ).toEqual( {
			enabled: false,
			priority: '100',
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '0',
		} );
	} );

	it( 'reads stored terms into the form', () => {
		expect(
			readTerms( {
				priority: 1,
				pacing_mode: 'asap',
				lifetime_cap: 50000,
			} )
		).toEqual( {
			enabled: true,
			priority: '1',
			pacing: 'asap',
			dailyCap: '0',
			lifetimeCap: '50000',
		} );
	} );

	it( 'clears the terms when defaults are switched off', () => {
		expect(
			compileTerms(
				{ ...readTerms( { priority: 5 } ), enabled: false },
				{
					priority: 5,
				}
			)
		).toEqual( {} );
	} );

	it( 'keeps rules the form does not show', () => {
		const stored = {
			priority: 100,
			frequency_policy: '{"max":3,"window":"day"}',
			targeting_rules: '{"all":[]}',
		};

		expect(
			compileTerms( { ...readTerms( stored ), priority: '10' }, stored )
		).toEqual( {
			priority: 10,
			pacing_mode: 'even',
			daily_cap: 0,
			lifetime_cap: 0,
			frequency_policy: '{"max":3,"window":"day"}',
			targeting_rules: '{"all":[]}',
		} );
	} );

	it( 'sends a blank or malformed number as typed, for the server to refuse', () => {
		const sent = compileTerms(
			{ ...readTerms( {} ), enabled: true, lifetimeCap: '' },
			{}
		);

		expect( sent.lifetime_cap ).toBe( '' );
		expect(
			compileTerms(
				{ ...readTerms( {} ), enabled: true, dailyCap: '2.5' },
				{}
			).daily_cap
		).toBe( '2.5' );
	} );

	it( 'offers the six products the issue names, each with a distinct key', () => {
		const keys = PRESETS.map( ( preset ) => preset.key );

		expect( keys ).toHaveLength( 6 );
		expect( new Set( keys ).size ).toBe( 6 );
		expect( presetFor( 'presetTakeover' )?.draft.priority ).toBe( '1' );
		expect( presetFor( 'nope' ) ).toBeUndefined();
	} );

	it( 'leaves the impressions sold for the publisher to enter', () => {
		expect( presetFor( 'presetFixedImpressions' )?.draft.lifetimeCap ).toBe(
			''
		);
	} );
} );
