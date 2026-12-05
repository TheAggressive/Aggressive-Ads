/**
 * @jest-environment jsdom
 */

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: ( _name: string, definition: unknown ) => definition,
		getContext: () => ( {} ),
	} ),
	{ virtual: true }
);

jest.mock( '@aggr/logic', () => jest.requireActual( '../logic' ), {
	virtual: true,
} );
jest.mock( '@aggr/helpers', () => jest.requireActual( '../helpers' ), {
	virtual: true,
} );

import { carryNotes } from '../shared/bulk-notes';

it( 'preserves carried upload notes until the module that draws notices is ready', async () => {
	jest.useFakeTimers();
	document.body.replaceChildren();
	window.sessionStorage.clear();
	Object.defineProperty( document, 'readyState', {
		configurable: true,
		value: 'complete',
	} );
	carryNotes( '', [ { message: 'Not used: extra.png.', level: 'info' } ] );
	try {
		await import( '../upload' );
		jest.runOnlyPendingTimers();
		await import( '../save' );
		jest.runOnlyPendingTimers();
		expect(
			document.querySelector( '.aggr-toast' )?.textContent
		).toContain( 'Not used: extra.png.' );
		expect( window.sessionStorage.length ).toBe( 0 );
	} finally {
		jest.useRealTimers();
	}
} );
