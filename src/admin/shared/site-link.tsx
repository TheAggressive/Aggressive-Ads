/** A link from server data that only ever opens this site. */

import type { ReactElement } from 'react';
import { sameOriginUrl } from './navigate';

/** The link, or just its text when the address is empty or somewhere else. */
export function SiteLink( {
	url,
	text,
}: {
	url: string;
	text: string;
} ): ReactElement {
	// Checked here, not trusted from the payload.
	const href = '' === url ? null : sameOriginUrl( url );

	return null === href ? (
		<span>{ text }</span>
	) : (
		<a href={ href }>{ text }</a>
	);
}
