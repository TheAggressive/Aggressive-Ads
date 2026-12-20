import {
	blankForm,
	blankPrepaid,
	formLike,
	prepaidToWire,
	STANDING_LABELS,
	toneOf,
	suggestCode,
	toWire,
	usualOptions,
	type Code,
	type CodeForm,
	type PrepaidForm,
} from '../code';

const form = ( over: Partial< CodeForm > = {} ): CodeForm => ( {
	...blankForm( 'USD' ),
	code: ' spring20 ',
	percent: '20',
	endDate: '2027-03-31',
	...over,
} );

describe( 'toWire', () => {
	it( 'sends a percentage without an amount or currency', () => {
		expect( toWire( form( { amount: '25.00' } ), 2 ) ).toEqual( {
			code: 'spring20',
			percent: 20,
			amount_minor: 0,
			currency: '',
			start_date: '',
			end_date: '2027-03-31',
			max_uses: 0,
			max_per_org: 1,
			first_only: false,
			package_ids: [],
			note: '',
		} );
	} );

	it( 'sends an amount in the currency’s minor unit', () => {
		const amount = { kind: 'amount', amount: '25.50' } as const;

		expect( toWire( form( amount ), 2 ) ).toMatchObject( {
			percent: 0,
			amount_minor: 2550,
			currency: 'USD',
		} );
		// Yen has no smaller unit, so this is not an amount of it.
		expect( toWire( form( { ...amount, currency: 'JPY' } ), 0 ) ).toBe(
			null
		);
	} );

	it.each< [ string, Partial< CodeForm > ] >( [
		[ 'no code', { code: '  ' } ],
		[ 'no end', { endDate: '' } ],
		[ 'no discount', { percent: '' } ],
		[ 'a fraction of a percent', { percent: '12.5' } ],
		[ 'a negative amount', { kind: 'amount', amount: '-5' } ],
		[ 'no currency', { kind: 'amount', amount: '5', currency: '' } ],
		[ 'an empty limit', { maxUses: '' } ],
		[ 'an empty advertiser limit', { maxPerOrg: '' } ],
	] )( 'refuses %s', ( _name, over ) => {
		expect( toWire( form( over ), 2 ) ).toBeNull();
	} );
} );

describe( 'the standings', () => {
	it( 'emphasize only codes that work or will', () => {
		expect( Object.keys( STANDING_LABELS ).map( toneOf ) ).toEqual( [
			'live',
			'pending',
			'neutral',
			'neutral',
			'neutral',
		] );
	} );
} );

describe( 'prepaidToWire', () => {
	const payment = ( over: Partial< PrepaidForm > = {} ): PrepaidForm => ( {
		...blankPrepaid( '2026-12-19' ),
		packageId: 7,
		amount: '400.00',
		paymentRef: ' Check 1042 ',
		endDate: '2027-03-31',
		...over,
	} );

	it( 'sends what was paid, for anyone unless an organization is chosen', () => {
		expect( prepaidToWire( payment(), 2 ) ).toEqual( {
			package_id: 7,
			amount_minor: 40000,
			org_id: 0,
			payment_ref: 'Check 1042',
			paid_on: '2026-12-19',
			end_date: '2027-03-31',
			note: '',
		} );
	} );

	it.each< [ string, Partial< PrepaidForm > ] >( [
		[ 'no package', { packageId: 0 } ],
		[ 'no amount', { amount: '' } ],
		[ 'nothing paid', { amount: '0.00' } ],
		[ 'no reference', { paymentRef: '  ' } ],
		[ 'no day paid', { paidOn: '' } ],
		[ 'no last day', { endDate: '' } ],
	] )( 'refuses %s', ( _name, over ) => {
		expect( prepaidToWire( payment( over ), 2 ) ).toBeNull();
	} );
} );

describe( 'another code like one', () => {
	const row = {
		code: 'SPRING20',
		note: 'For the fair',
		terms: {
			percent: 0,
			amount: 2550,
			currency: 'EUR',
			maxUses: 10,
			maxPerOrg: 2,
			firstOnly: false,
			packages: [
				{ id: 4, name: 'Month' },
				{ id: 9, name: 'No longer sold' },
			],
		},
	} as unknown as Code;

	it( 'repeats everything but the code and its dates', () => {
		expect( formLike( row, blankForm( 'USD' ), 2 ) ).toEqual( {
			...blankForm( 'USD' ),
			kind: 'amount',
			amount: '25.50',
			currency: 'EUR',
			maxUses: '10',
			maxPerOrg: '2',
			packageIds: [ 4, 9 ],
			note: 'For the fair',
		} );
	} );

	it( 'repeats a percentage as one', () => {
		const terms = { ...row.terms, percent: 20, amount: 0, currency: '' };

		expect(
			formLike( { ...row, terms } as Code, blankForm( 'USD' ), 2 )
		).toMatchObject( { kind: 'percent', percent: '20', currency: 'USD' } );
	} );

	it( 'starts empty from a prepaid code, which has no terms', () => {
		const blank = blankForm( 'USD' );

		expect( formLike( { ...row, terms: null }, blank, 2 ) ).toBe( blank );
	} );
} );

describe( 'usualOptions', () => {
	it( 'ignores what every code has to say', () => {
		expect( usualOptions( form( { kind: 'amount' } ) ) ).toBe( true );
	} );

	it.each< Partial< CodeForm > >( [
		{ startDate: '2027-01-01' },
		{ maxUses: '5' },
		{ maxPerOrg: '0' },
		{ firstOnly: true },
		{ packageIds: [ 4 ] },
	] )( 'notices %j', ( over ) => {
		expect( usualOptions( form( over ) ) ).toBe( false );
	} );
} );

describe( 'suggestCode', () => {
	it( 'is one the server takes, with no letters to confuse', () => {
		expect(
			suggestCode( new Uint8Array( [ 0, 1, 31, 32, 255, 18, 20, 17 ] ) )
		).toBe( '01Z0-ZJMH' );
		expect(
			suggestCode(
				Uint8Array.from( { length: 8 }, ( _, at ) => at * 31 )
			)
		).toMatch( /^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/ );
	} );
} );
