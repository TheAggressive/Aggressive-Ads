import { day } from '../date';

describe( 'a Unix time as a day', () => {
	it( 'spells the month, so no reader swaps it with the day', () => {
		// Noon, so the day is the same in every time zone a test may run in.
		const shown = day( Date.UTC( 2027, 0, 3, 12 ) / 1000 );

		expect( shown ).toMatch( /[a-z]{3}/i );
		expect( shown ).toContain( '2027' );
		expect( shown ).toContain( '3' );
	} );

	it( 'shows a dash when there is no time', () => {
		expect( day( 0 ) ).toBe( '—' );
	} );
} );
