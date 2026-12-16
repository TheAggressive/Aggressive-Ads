import {
	blankLine,
	isDirty,
	isRevisable,
	isSendable,
	isWithdrawable,
	toForm,
	toneOf,
	toWire,
	type FormLine,
	type Package,
	type ServerLine,
} from '../proposal';

const fixed: Package = {
	id: 7,
	name: 'Leaderboard month',
	priceMinor: 50000,
	currency: 'USD',
	days: 30,
};

const custom: Package = { ...fixed, id: 8, days: 0 };

const line = ( overrides: Partial< FormLine > = {} ): FormLine => ( {
	packageId: 7,
	startDate: '2027-01-04',
	endDate: '',
	price: '450.00',
	goalType: '',
	goalAmount: '',
	...overrides,
} );

describe( 'proposal states', () => {
	it( 'offers each action only where the server allows it', () => {
		expect( isSendable( 'draft' ) ).toBe( true );
		expect( isSendable( 'requested' ) ).toBe( true );
		expect( isSendable( 'changes_requested' ) ).toBe( false );
		expect( isSendable( 'sent' ) ).toBe( false );

		expect( isRevisable( 'sent' ) ).toBe( true );
		expect( isRevisable( 'expired' ) ).toBe( true );
		expect( isRevisable( 'accepted' ) ).toBe( false );
		expect( isRevisable( 'withdrawn' ) ).toBe( false );

		expect( isWithdrawable( 'sent' ) ).toBe( true );
		expect( isWithdrawable( 'accepted' ) ).toBe( false );
		expect( isWithdrawable( 'expired' ) ).toBe( false );
	} );

	it( 'gives what needs staff attention its own tone', () => {
		expect( toneOf( 'requested' ) ).toBe( 'attention' );
		expect( toneOf( 'changes_requested' ) ).toBe( 'attention' );
		expect( toneOf( 'accepted' ) ).toBe( 'live' );
		expect( toneOf( 'declined' ) ).toBe( 'danger' );
		expect( toneOf( 'withdrawn' ) ).toBe( 'neutral' );
	} );
} );

describe( 'lines', () => {
	it( 'starts a new line at the package’s list price', () => {
		expect( blankLine( fixed, 2 ).price ).toBe( '500.00' );
		expect( blankLine( undefined, 2 ).packageId ).toBe( 0 );
	} );

	it( 'round-trips a server line through the form', () => {
		const server: ServerLine = {
			line_no: 1,
			package_id: 7,
			list_price_minor: 50000,
			price_minor: 45000,
			start_date: '2027-01-04',
			end_date: '2027-02-02',
			goal_type: 'impressions',
			goal_amount: 120000,
			campaign_id: 0,
			campaign_url: '',
			converted_at_ts: 0,
			conversion_error: '',
		};
		const form = toForm( server, 2 );

		expect( form.price ).toBe( '450.00' );
		expect( form.goalAmount ).toBe( '120000' );
		expect( toWire( form, fixed, 2 ) ).toEqual( {
			package_id: 7,
			start_date: '2027-01-04',
			end_date: '',
			price_minor: 45000,
			goal_type: 'impressions',
			goal_amount: 120000,
		} );
	} );

	it( 'sends an end only for a package the buyer sets the length of', () => {
		expect( toWire( line(), custom, 2 ) ).toBeNull();
		expect(
			toWire( line( { endDate: '2027-01-20' } ), custom, 2 )?.end_date
		).toBe( '2027-01-20' );
		expect(
			toWire( line( { endDate: '2027-01-20' } ), fixed, 2 )?.end_date
		).toBe( '' );
	} );

	it( 'refuses an incomplete line rather than guessing', () => {
		expect( toWire( line(), undefined, 2 ) ).toBeNull();
		expect( toWire( line( { startDate: '' } ), fixed, 2 ) ).toBeNull();
		expect( toWire( line( { price: '450.005' } ), fixed, 2 ) ).toBeNull();
		expect( toWire( line( { price: '-1' } ), fixed, 2 ) ).toBeNull();
		expect( toWire( line( { price: 'abc' } ), fixed, 2 ) ).toBeNull();
		expect(
			toWire( line( { goalType: 'clicks', goalAmount: '' } ), fixed, 2 )
		).toBeNull();
		expect(
			toWire(
				line( { goalType: 'clicks', goalAmount: '2.5' } ),
				fixed,
				2
			)
		).toBeNull();
		expect( toWire( line( { price: '0' } ), fixed, 2 )?.price_minor ).toBe(
			0
		);
	} );

	it( 'knows when the form has unsaved changes', () => {
		const saved = { lines: [ line() ], note: 'Spring' };

		expect( isDirty( { lines: [ line() ], note: 'Spring' }, saved ) ).toBe(
			false
		);
		expect(
			isDirty(
				{ lines: [ line( { price: '400.00' } ) ], note: 'Spring' },
				saved
			)
		).toBe( true );
		expect( isDirty( { lines: [ line() ], note: 'Summer' }, saved ) ).toBe(
			true
		);
	} );
} );
