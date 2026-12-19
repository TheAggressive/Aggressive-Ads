/**
 * @jest-environment jsdom
 */

import {
	reportPendingSaves,
	savesSettled,
	SAVE_WAIT_MS,
} from '../shared/pending-saves';

let save: Promise< unknown > | null = null;

reportPendingSaves( () => save );

/** Whether the wait has ended, after everything already resolved has run. */
async function ended( wait: Promise< void > ): Promise< boolean > {
	let done = false;

	void wait.then( () => {
		done = true;
	} );

	for ( let i = 0; i < 10; i++ ) {
		await Promise.resolve();
	}

	return done;
}

describe( 'savesSettled', () => {
	afterEach( () => {
		save = null;
		jest.useRealTimers();
	} );

	it( 'does not wait when nothing is being saved', async () => {
		expect( await ended( savesSettled() ) ).toBe( true );
	} );

	it( 'waits for a save on its way', async () => {
		let land = (): void => undefined;

		save = new Promise< void >( ( resolve ) => {
			land = resolve;
		} );

		const wait = savesSettled();

		expect( await ended( wait ) ).toBe( false );
		land();
		expect( await ended( wait ) ).toBe( true );
	} );

	it( 'goes on when the save fails', async () => {
		save = Promise.reject( new Error( 'offline' ) );

		await expect( savesSettled() ).resolves.toBeUndefined();
	} );

	it( 'goes on when the save never answers', async () => {
		jest.useFakeTimers();
		save = new Promise( () => undefined );

		const wait = savesSettled();

		jest.advanceTimersByTime( SAVE_WAIT_MS - 1 );
		expect( await ended( wait ) ).toBe( false );
		jest.advanceTimersByTime( 1 );
		expect( await ended( wait ) ).toBe( true );
	} );
} );
