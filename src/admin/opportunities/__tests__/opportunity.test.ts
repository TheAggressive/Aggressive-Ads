import { KIND_LABELS, KINDS, kindFilter, toneOf } from '../opportunity';

describe( 'the kinds', () => {
	it( 'all have a name', () => {
		expect( Object.keys( KIND_LABELS ) ).toEqual( [ ...KINDS ] );
	} );

	it( 'emphasize what is owed, then what has a deadline', () => {
		expect( KINDS.map( toneOf ) ).toEqual( [
			'danger',
			'attention',
			'attention',
			'neutral',
			'neutral',
			'neutral',
		] );
		expect( toneOf( 'something new' ) ).toBe( 'neutral' );
	} );
} );

describe( 'kindFilter', () => {
	it( 'passes a known kind through', () => {
		expect( kindFilter( 'lapsed', 'is' ) ).toBe( 'lapsed' );
		expect( kindFilter( 'lapsed' ) ).toBe( 'lapsed' );
	} );

	it( 'lists everything for anything the server would refuse', () => {
		expect( kindFilter( 'made_up', 'is' ) ).toBe( '' );
		expect( kindFilter( undefined, 'is' ) ).toBe( '' );
		expect( kindFilter( 'lapsed', 'isNot' ) ).toBe( '' );
	} );
} );
