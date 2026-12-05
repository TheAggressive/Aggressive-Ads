/**
 * Numbers the timer is allowed to use, and whether a tick may swap the ad.
 *
 * Split out of the store so the cap, the floor and the pause rules can be
 * tested without booting `@wordpress/interactivity`. The store owns the timer;
 * this owns *how far* it may go and *when it must wait*.
 */

/**
 * The shortest rotation this will honour, in seconds.
 *
 * One second, by product decision — the publisher wants rotation to be visible
 * rather than paced. **Every rotation is still a new impression**, so a slot at
 * this floor records sixty an hour per minute of viewing, which is the kind of
 * volume an exchange classifies as invalid traffic. The publisher's policy is
 * what prevents that; this floor only stops a zero or a negative from becoming
 * an interval of no length at all.
 */
export const MIN_ROTATE_SECONDS = 1;

/**
 * The most times one slot will rotate for a single page view.
 *
 * A last-resort ceiling, not the publisher's policy. The policy arrives as
 * `context.maxRefreshes` and is usually much smaller. This is what a tab left
 * open overnight hits if the context key is missing — a page cached before
 * the key existed — and what the migration hands existing placements so an
 * upgrade does not silently stop rotation.
 */
export const MAX_ROTATIONS = 100;

/**
 * Seconds an attribute asks for, clamped to something honest.
 *
 * @param {unknown} seconds Requested interval.
 * @return {number} Interval to use.
 */
export const rotationInterval = ( seconds ) => {
	const requested = Number( seconds );

	if ( ! Number.isFinite( requested ) ) {
		return MIN_ROTATE_SECONDS;
	}

	return Math.max( MIN_ROTATE_SECONDS, Math.floor( requested ) );
};

/**
 * Refreshes one slot will perform, floored at zero and capped at the hard stop.
 *
 * The publisher's number arrives as `context.maxRefreshes`. An absent or
 * unreadable value — a page cached before the key existed — falls back to
 * `MAX_ROTATIONS`, which is what that page already permitted.
 *
 * @param {unknown} requested Publisher cap from slot context.
 * @return {number} Cap to apply.
 */
export const rotationCap = ( requested ) => {
	const cap = Number( requested );

	if ( ! Number.isFinite( cap ) ) {
		return MAX_ROTATIONS;
	}

	return Math.min( MAX_ROTATIONS, Math.max( 0, Math.floor( cap ) ) );
};

/**
 * The media query under which a slot does not rotate at all.
 */
export const REDUCED_MOTION = '(prefers-reduced-motion: reduce)';

/**
 * Whether the visitor has asked for less motion.
 *
 * Read on every tick rather than once, so changing the setting with the page
 * open stops the next swap.
 *
 * @return {boolean} Whether motion is reduced.
 */
export const prefersReducedMotion = () =>
	Boolean( window.matchMedia?.( REDUCED_MOTION ).matches );

/**
 * Whether a visitor is watching a video the slot is showing.
 *
 * The player element exists only after the visitor asked for it, and is
 * removed again when playback fails. Swapping it out mid-play takes away
 * something the visitor started.
 *
 * @param {HTMLElement} root Slot wrapper.
 * @return {boolean} Whether a video is loaded and has not finished.
 */
const watching = ( root ) =>
	Array.from( root.querySelectorAll( 'video' ) ).some(
		( video ) => ! video.ended
	);

/**
 * What decides whether a rotation tick may replace the ad. WCAG 2.2.2 and 2.4.3.
 *
 * A rotating slot is content that changes on its own beside the content
 * somebody came to read, so they need a way to stop it, and it must never
 * pull something they are using out from under them:
 *
 * - **The control.** A server-rendered button (`data-aggr-rotation-toggle`)
 *   pauses and resumes. Its space is reserved from first paint and it only
 *   becomes visible here, so the page does not shift when rotation starts.
 * - **Pointer or keyboard inside the slot.** Hovering pauses, and so does
 *   focus on anything in the slot other than the control. Replacing a focused
 *   link would drop keyboard focus to the top of the document.
 * - **A video in progress**, and **reduced motion**, which stops rotation.
 *
 * @param {HTMLElement} root Slot wrapper.
 * @return {{allows: function(): boolean, stop: function(): void}} The gate.
 */
export const rotationGate = ( root ) => {
	let hovering = false;
	let paused = false;
	const toggle = root.querySelector( '[data-aggr-rotation-toggle]' );

	root.addEventListener( 'pointerenter', () => {
		hovering = true;
	} );
	root.addEventListener( 'pointerleave', () => {
		hovering = false;
	} );

	if ( toggle ) {
		toggle.addEventListener( 'click', () => {
			paused = ! paused;
			toggle.textContent = paused
				? toggle.dataset.resumeLabel
				: toggle.dataset.pauseLabel;
		} );
		toggle.classList.add( 'is-active' );
	}

	return {
		allows: () => {
			const active = root.ownerDocument.activeElement;

			return (
				! paused &&
				! hovering &&
				! prefersReducedMotion() &&
				! ( active !== toggle && root.contains( active ) ) &&
				! watching( root )
			);
		},

		/*
		 * Rotation is over, so the control has nothing left to do. A control
		 * that has focus stays until focus leaves it: hiding it now would drop
		 * focus to the top of the document, the defect this exists to prevent.
		 */
		stop: () => {
			if ( ! toggle ) {
				return;
			}

			if ( root.ownerDocument.activeElement === toggle ) {
				toggle.addEventListener(
					'blur',
					() => toggle.classList.remove( 'is-active' ),
					{ once: true }
				);

				return;
			}

			toggle.classList.remove( 'is-active' );
		},
	};
};
