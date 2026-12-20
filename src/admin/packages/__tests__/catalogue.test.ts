import {
	body,
	CARD_CHANGES,
	copyOf,
	setExponents,
	type Package,
} from '../catalogue';
import { readTerms } from '../terms';

const row: Package = {
	id: 7,
	name: 'Leaderboard $& month',
	placement_ids: [ 3, 4 ],
	duration_days: 30,
	custom_duration: false,
	price_cents: 25000,
	currency: 'USD',
	is_active: true,
	is_default: true,
	line_item_terms: { pacing_mode: 'asap' },
};

describe( 'changing a package', () => {
	it( 'copies everything but its identity and its place on sale', () => {
		expect( copyOf( row, '%s (copy)' ) ).toEqual( {
			...row,
			id: 0,
			name: 'Leaderboard $& month (copy)',
			is_active: false,
			is_default: false,
		} );
	} );

	it( 'sends only the setting a card button changes', () => {
		expect( CARD_CHANGES ).toEqual( {
			activate: { is_active: true },
			deactivate: { is_active: false, is_default: false },
			makeDefault: { is_default: true },
		} );
	} );

	it( 'sends the whole form, priced in the currency’s own unit', () => {
		setExponents( { JPY: 0 } );

		const terms = readTerms( row.line_item_terms );

		expect( body( row, '250.00', terms ) ).toMatchObject( {
			name: row.name,
			placement_ids: [ 3, 4 ],
			price_cents: 25000,
			is_active: true,
			is_default: true,
		} );
		expect(
			body( { ...row, currency: 'JPY' }, '50000', terms ).price_cents
		).toBe( 50000 );
	} );
} );
