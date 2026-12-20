/**
 * The staff Proposals screen: every proposal in DataViews, and one proposal's
 * editor — its lines, the discount approval, sending, withdrawing, and once
 * accepted, the campaigns it became.
 *
 * Nothing here decides anything. Each button is one request to a route that
 * checks the capability, the state and the terms hash the editor last read,
 * so a stale screen is refused rather than overwriting someone else's work.
 *
 * Strings arrive from PHP: `wp i18n make-pot` does not parse .tsx.
 */

import type { ReactElement } from 'react';
import { createRoot, useCallback, useState } from '@wordpress/element';
import './style.css';
import { setStrings } from '../shared/save';
import { EMPTY, type Bootstrap } from './bootstrap';
import { Editor } from './editor';
import { DEFAULT_VIEW, List } from './list';

/** Puts the open proposal in the address bar, so a reload or a link keeps it. */
function remember( id: number ): void {
	const url = new URL( window.location.href );

	if ( id > 0 ) {
		url.searchParams.set( 'proposal', String( id ) );
	} else {
		url.searchParams.delete( 'proposal' );
	}

	window.history.replaceState( null, '', url.toString() );
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ open, setOpen ] = useState( data.initialId );
	// Held here, so coming back from a proposal returns to the same search,
	// filter and page.
	const [ view, setView ] = useState( DEFAULT_VIEW );

	const show = useCallback( ( id: number ) => {
		remember( id );
		setOpen( id );
	}, [] );

	return open > 0 ? (
		<Editor
			key={ open }
			id={ open }
			data={ data }
			onBack={ () => show( 0 ) }
		/>
	) : (
		<List data={ data } view={ view } onView={ setView } onOpen={ show } />
	);
}

const root = document.getElementById( 'aggr-proposals-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-proposals' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
