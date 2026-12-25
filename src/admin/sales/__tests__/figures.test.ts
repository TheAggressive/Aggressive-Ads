import { amountLines, monthName, thisMonth } from '../figures';
import type { Month } from '../types';

const row = ( key: string, currency: string, sold: number ): Month => ( {
	key,
	currency,
	sold,
	paid_directly: 0,
	invoiced: 0,
	collected: sold / 2,
	refunded: 0,
	credited: 0,
	written_off: 0,
} );

describe( 'the sales dashboard’s figures', () => {
	it( 'names the site’s month whatever the reader’s timezone', () => {
		expect( monthName( '2026-12' ) ).toMatch( /2026/ );
		expect( monthName( '2026-12' ) ).toBe(
			new Date( Date.UTC( 2026, 11, 15 ) ).toLocaleDateString(
				undefined,
				{
					month: 'long',
					year: 'numeric',
					timeZone: 'UTC',
				}
			)
		);
		expect( monthName( '2027-01' ) ).toMatch( /2027/ );
	} );

	it( 'leaves a key it cannot read as it is', () => {
		expect( monthName( 'soon' ) ).toBe( 'soon' );
	} );

	it( 'lists each currency apart, at its own precision', () => {
		expect(
			amountLines( { JPY: 50000, USD: 45000 }, { JPY: 0, USD: 2 } )
		).toEqual( [ '50000 JPY', '450.00 USD' ] );
		expect( amountLines( {}, {} ) ).toEqual( [] );
	} );

	it( 'takes this month’s figure in every currency and no other month’s', () => {
		const months = [
			row( '2026-12', 'EUR', 100 ),
			row( '2026-12', 'USD', 4500 ),
			row( '2026-11', 'USD', 9900 ),
		];

		expect( thisMonth( months, '2026-12', 'sold' ) ).toEqual( {
			EUR: 100,
			USD: 4500,
		} );
		expect( thisMonth( months, '2026-12', 'collected' ) ).toEqual( {
			EUR: 50,
			USD: 2250,
		} );
		expect( thisMonth( months, '2027-01', 'sold' ) ).toEqual( {} );
	} );
} );
