import { blankPlacement, body, copyOf, type Placement } from '../types';

const row: Placement = {
	...blankPlacement(
		{ enabled: true, seconds: 20, max_per_view: 3 },
		{ default: 153600, floor: 10240, ceiling: 2097152 }
	),
	id: 7,
	name: 'Header $& wide',
	slug: 'header',
	size_preset: '728x90',
	breakpoints: { 0: '320x50', 768: '728x90' },
	groups: [ 'sidebar' ],
	house_attachment_id: 12,
};

describe( 'duplicating a placement', () => {
	it( 'copies everything but its identity, its slug and its place on sale', () => {
		expect( copyOf( row, '%s (copy)' ) ).toEqual( {
			...row,
			id: 0,
			name: 'Header $& wide (copy)',
			slug: '',
			active: false,
		} );
	} );

	it( 'carries the settings the form keeps folded into what is sent', () => {
		expect( body( copyOf( row, '%s (copy)' ) ) ).toMatchObject( {
			slug: '',
			is_active: false,
			breakpoints: row.breakpoints,
			groups: row.groups,
			house_attachment_id: 12,
			refresh_seconds: 20,
			max_bytes: 153600,
		} );
	} );
} );
