/**
 * Same-origin navigation for addresses that arrive as DOM text.
 *
 * The review screen receives its bootstrap through a `data-aggr-review`
 * attribute and campaign rows through REST. Both are server-generated, but by
 * the time the browser sees them they are DOM text, and assigning DOM text to
 * `location.href` executes it when the value carries a `javascript:` scheme.
 * CodeQL flags exactly that flow (js/xss-through-dom), and it is right to: the
 * guarantee lived in every producer upstream rather than at the point of use.
 *
 * A `javascript:` or `data:` URL parses with an origin of "null", so comparing
 * origins rejects it without this code enumerating dangerous schemes — a
 * denylist of schemes is the version of this that goes stale.
 */

/**
 * Resolves a URL and returns it only when it lands on the current origin.
 *
 * Separate from the navigation below so the decision is a pure function. It is
 * the half that carries the security property, and `window.location` cannot be
 * replaced under jsdom — testing it through the assignment would mean not
 * testing it at all.
 *
 * @param target Absolute or relative URL.
 * @return The resolved href, or null when it is not same-origin.
 */
export function sameOriginUrl( target: string ): string | null {
	let url: URL;

	try {
		url = new URL( target, window.location.origin );
	} catch {
		return null;
	}

	return url.origin === window.location.origin ? url.href : null;
}

/**
 * A same-origin address with one query parameter set, or null off-origin.
 *
 * @param target Absolute or relative URL.
 * @param key    Query parameter.
 * @param value  Its value, replacing any the address already had.
 * @return The resolved href, or null when it is not same-origin.
 */
export function sameOriginUrlWith(
	target: string,
	key: string,
	value: string | number
): string | null {
	const href = sameOriginUrl( target );

	if ( null === href ) {
		return null;
	}

	const url = new URL( href );

	url.searchParams.set( key, String( value ) );

	return url.href;
}

/**
 * Returns a Stripe-hosted page's address, or null for anything else.
 *
 * The one off-site destination staff screens link to on purpose: an invoice's
 * hosted page. Only `https` on `stripe.com` or a subdomain, which the server
 * already requires; checked again here because the value reaches the browser
 * as DOM text, like every other address this module guards.
 *
 * @param target Absolute URL.
 * @return The href, or null when it is not a Stripe page.
 */
export function stripePageUrl( target: string ): string | null {
	let url: URL;

	try {
		url = new URL( target );
	} catch {
		return null;
	}

	const onStripe =
		'stripe.com' === url.hostname || url.hostname.endsWith( '.stripe.com' );

	return 'https:' === url.protocol && onStripe ? url.href : null;
}

/**
 * Navigates, but only to an address on this origin.
 *
 * @param target Absolute or relative URL.
 * @return Whether the navigation was allowed and started.
 */
export function navigateSameOrigin( target: string ): boolean {
	const href = sameOriginUrl( target );

	if ( null === href ) {
		return false;
	}

	window.location.href = href;

	return true;
}
