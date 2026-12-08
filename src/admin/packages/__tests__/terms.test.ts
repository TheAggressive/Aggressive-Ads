import {
	compileTerms,
	goalOptions,
	presetFor,
	PRESETS,
	readTerms,
	targetingProblem,
	withLifetimeCap,
} from '../terms';

describe( 'package delivery terms', () => {
	it( 'reads empty terms as no defaults, at the line-item starting values', () => {
		expect( readTerms( {} ) ).toEqual( {
			enabled: false,
			priority: '100',
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '0',
			goalType: 'none',
			goalAmount: '0',
			targeting: { mode: 'form', value: [] },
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
			goalType: 'none',
			goalAmount: '0',
			targeting: { mode: 'form', value: [] },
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
			delivery_settings: '{"timezone":"UTC"}',
		};

		expect(
			compileTerms( { ...readTerms( stored ), priority: '10' }, stored )
		).toEqual( {
			priority: 10,
			pacing_mode: 'even',
			daily_cap: 0,
			lifetime_cap: 0,
			goal_type: 'none',
			goal_amount: 0,
			targeting_rules: {},
			frequency_policy: '{"max":3,"window":"day"}',
			delivery_settings: '{"timezone":"UTC"}',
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

	it( 'sells the fixed-impression package against an impressions goal', () => {
		const preset = presetFor( 'presetFixedImpressions' );

		expect( preset?.draft.goalType ).toBe( 'impressions' );
		expect( preset?.draft.goalAmount ).toBe( '' );
	} );

	it( 'fills the goal from the lifetime limit while it is following it', () => {
		const start = {
			...readTerms( {} ),
			enabled: true,
			goalType: 'impressions',
			goalAmount: '',
			lifetimeCap: '',
		};

		const typed = withLifetimeCap( withLifetimeCap( start, '1' ), '10000' );

		expect( typed.goalAmount ).toBe( '10000' );
		expect( compileTerms( typed, {} ) ).toMatchObject( {
			lifetime_cap: 10000,
			goal_type: 'impressions',
			goal_amount: 10000,
		} );
	} );

	it( 'leaves a goal changed on purpose, and any goal that is not impressions', () => {
		const own = {
			...readTerms( {} ),
			enabled: true,
			goalType: 'impressions',
			goalAmount: '8000',
			lifetimeCap: '10000',
		};

		expect( withLifetimeCap( own, '12000' ).goalAmount ).toBe( '8000' );
		expect(
			withLifetimeCap(
				{ ...own, goalType: 'clicks', goalAmount: '10000' },
				'12000'
			).goalAmount
		).toBe( '10000' );
	} );

	it( 'sends no amount for no goal', () => {
		expect(
			compileTerms(
				{
					...readTerms( {} ),
					enabled: true,
					goalType: 'none',
					goalAmount: '500',
				},
				{}
			).goal_amount
		).toBe( 0 );
	} );

	it( 'offers the goals a report can measure, and keeps a stored other one', () => {
		const labels = {
			none: 'No delivery goal',
			impressions: 'Impressions',
			clicks: 'Clicks',
			conversions: 'Conversions',
			spend: 'Spend',
		};

		expect(
			goalOptions( labels, 'none' ).map( ( option ) => option.value )
		).toEqual( [ 'none', 'impressions', 'clicks', 'conversions' ] );
		expect(
			goalOptions( labels, 'spend' ).map( ( option ) => option.value )
		).toContain( 'spend' );
	} );

	it( 'reads stored targeting, which the rules keep as JSON text, into conditions', () => {
		const stored = {
			targeting_rules:
				'{"operator":"AND","rules":[{"dimension":"categories","operator":"contains","value":"local"},{"dimension":"size","operator":"eq","value":"300x250"}]}',
		};

		const draft = readTerms( stored );

		expect( draft.targeting ).toEqual( {
			mode: 'form',
			value: [
				{
					dimension: 'categories',
					operator: 'contains',
					value: 'local',
				},
				{ dimension: 'size', operator: 'eq', value: '300x250' },
			],
		} );
		expect( compileTerms( draft, stored ).targeting_rules ).toEqual( {
			operator: 'AND',
			rules: [
				{
					dimension: 'categories',
					operator: 'contains',
					value: 'local',
				},
				{ dimension: 'size', operator: 'eq', value: '300x250' },
			],
		} );
	} );

	it( 'keeps a rule the conditions cannot show as its JSON, and sends it back unchanged', () => {
		const tree = {
			operator: 'OR',
			rules: [
				{ dimension: 'post_type', operator: 'eq', value: 'post' },
			],
		};
		const draft = readTerms( { targeting_rules: JSON.stringify( tree ) } );

		expect( draft.targeting.mode ).toBe( 'raw' );
		expect( compileTerms( draft, {} ).targeting_rules ).toEqual( tree );
	} );

	it( 'sends unreadable JSON as typed, for the server to refuse by name', () => {
		const draft = {
			...readTerms( {} ),
			enabled: true,
			targeting: { mode: 'raw' as const, text: '{ not json' },
		};

		expect( compileTerms( draft, {} ).targeting_rules ).toBe(
			'{ not json'
		);
		expect( targetingProblem( draft ) ).toBe( '' );
	} );

	it( 'refuses a condition with no value before anything is sent', () => {
		const draft = {
			...readTerms( {} ),
			enabled: true,
			targeting: {
				mode: 'form' as const,
				value: [
					{
						dimension: 'post_type' as const,
						operator: 'eq' as const,
						value: ' ',
					},
				],
			},
		};

		expect( targetingProblem( draft ) ).toBe( 'targetingValueMissing' );
		expect( targetingProblem( { ...draft, enabled: false } ) ).toBe( '' );
	} );
} );
