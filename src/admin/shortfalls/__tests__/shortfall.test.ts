import { deliveredPercent, isOpen, toneOf, type Shortfall } from '../shortfall';

function row( overrides: Partial< Shortfall > ): Shortfall {
	return {
		id: 1,
		campaignId: 10,
		campaign: 'Spring',
		campaignUrl: '',
		organization: 'Acme',
		metric: 'impressions',
		goal: 1000,
		delivered: 700,
		owed: 300,
		thresholdPct: 90,
		state: 'underdelivered',
		detectedAt: 0,
		resolvedAt: 0,
		reason: '',
		makeGoodId: 0,
		makeGoodUrl: '',
		...overrides,
	};
}

describe( 'under-delivery helpers', () => {
	it( 'offers a resolution only for a finished flight still owed something', () => {
		expect( isOpen( row( {} ) ) ).toBe( true );
		expect( isOpen( row( { state: 'at_risk' } ) ) ).toBe( false );
		expect( isOpen( row( { state: 'made_good' } ) ) ).toBe( false );
		expect( isOpen( row( { state: 'waived' } ) ) ).toBe( false );
		expect( isOpen( row( { owed: 0 } ) ) ).toBe( false );
	} );

	it( 'rounds the delivered share down', () => {
		expect( deliveredPercent( 700, 1000 ) ).toBe( 70 );
		expect( deliveredPercent( 999, 1000 ) ).toBe( 99 );
		expect( deliveredPercent( 1000, 1000 ) ).toBe( 100 );
		expect( deliveredPercent( -5, 1000 ) ).toBe( 0 );
		expect( deliveredPercent( 5, 0 ) ).toBe( 0 );
	} );

	it( 'draws what is owed as danger and what may recover as attention', () => {
		expect( toneOf( 'underdelivered' ) ).toBe( 'danger' );
		expect( toneOf( 'at_risk' ) ).toBe( 'attention' );
		expect( toneOf( 'made_good' ) ).toBe( 'live' );
		expect( toneOf( 'waived' ) ).toBe( 'neutral' );
	} );
} );
