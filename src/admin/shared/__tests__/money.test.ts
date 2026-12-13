import { exponentFor, toAmount, toMinor } from '../money';

describe( 'package prices in minor units', () => {
	it( 'stores dollars as cents and yen as yen', () => {
		expect( toMinor( '450.00', 2 ) ).toBe( 45000 );
		expect( toMinor( '12.34', 2 ) ).toBe( 1234 );
		expect( toMinor( '12.3', 2 ) ).toBe( 1230 );
		expect( toMinor( '50000', 0 ) ).toBe( 50000 );
	} );

	it( 'refuses more decimals than the currency has, rather than rounding', () => {
		expect( toMinor( '12.345', 2 ) ).toBeNaN();
		expect( toMinor( '500.5', 0 ) ).toBeNaN();
		expect( toMinor( 'twelve', 2 ) ).toBeNaN();
	} );

	it( 'shows a stored amount at the currency’s own precision', () => {
		expect( toAmount( 45000, 2 ) ).toBe( '450.00' );
		expect( toAmount( 50000, 0 ) ).toBe( '50000' );
	} );

	it( 'round-trips every amount it shows', () => {
		const cases: Array< [ number, number ] > = [
			[ 1, 2 ],
			[ 45000, 2 ],
			[ 999999, 2 ],
			[ 50000, 0 ],
		];

		for ( const [ minor, exponent ] of cases ) {
			expect( toMinor( toAmount( minor, exponent ), exponent ) ).toBe(
				minor
			);
		}
	} );

	it( 'uses the server’s exponent, and two decimals for a currency it did not describe', () => {
		expect( exponentFor( { JPY: 0, USD: 2 }, 'JPY' ) ).toBe( 0 );
		expect( exponentFor( { JPY: 0 }, 'XYZ' ) ).toBe( 2 );
	} );
} );
