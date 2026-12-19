import {
	blankForm,
	STANDING_LABELS,
	toneOf,
	toWire,
	type CodeForm,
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
