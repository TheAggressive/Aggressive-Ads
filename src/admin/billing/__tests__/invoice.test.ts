import { money } from '../../shared/money';
import { amountToGive, toneOf } from '../invoice';

describe( 'billing invoice helpers', () => {
	it( 'writes an amount at its currency’s own precision', () => {
		expect( money( 45000, 'USD', 2 ) ).toBe( '450.00 USD' );
		expect( money( 50000, 'JPY', 0 ) ).toBe( '50000 JPY' );
	} );

	it( 'reads a typed amount into minor units within the ceiling', () => {
		expect( amountToGive( '100', 2, 45000 ) ).toBe( 10000 );
		expect( amountToGive( '99,5', 2, 45000 ) ).toBe( 9950 );
		expect( amountToGive( '450.00', 2, 45000 ) ).toBe( 45000 );
		expect( amountToGive( '5000', 0, 50000 ) ).toBe( 5000 );
	} );

	it( 'refuses an amount that cannot be given back', () => {
		expect( amountToGive( '', 2, 45000 ) ).toBeNull();
		expect( amountToGive( '0', 2, 45000 ) ).toBeNull();
		expect( amountToGive( '-5', 2, 45000 ) ).toBeNull();
		expect( amountToGive( '450.01', 2, 45000 ) ).toBeNull();
		// More decimals than the currency has is refused, not rounded.
		expect( amountToGive( '1.005', 2, 45000 ) ).toBeNull();
		expect( amountToGive( '1.5', 0, 50000 ) ).toBeNull();
		expect( amountToGive( 'ten', 2, 45000 ) ).toBeNull();
	} );

	it( 'draws each state in the domain’s tone', () => {
		expect( toneOf( 'paid' ) ).toBe( 'live' );
		expect( toneOf( 'open' ) ).toBe( 'pending' );
		expect( toneOf( 'uncollectible' ) ).toBe( 'danger' );
		expect( toneOf( 'void' ) ).toBe( 'neutral' );
		expect( toneOf( 'pending' ) ).toBe( 'neutral' );
	} );
} );
