/**
 * A screen's main actions, beside its title.
 *
 * The header is PHP's and the actions are the bundle's, so they are drawn into
 * the slot `Screen_Shell::mount( …, actions: true )` leaves. Every screen puts
 * them there: on some they were in the table's toolbar, so the button to add
 * something moved from one screen to the next.
 */

import type { ReactElement, ReactNode } from 'react';
import { createPortal } from '@wordpress/element';

export function HeaderActions( {
	rootId,
	children,
}: {
	/** The element the screen mounts on; its slot is named after it. */
	rootId: string;
	children: ReactNode;
} ): ReactElement | null {
	const slot = document.getElementById( `${ rootId }-actions` );

	return slot ? <>{ createPortal( children, slot ) }</> : null;
}
