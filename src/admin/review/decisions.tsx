/**
 * The campaign view's decisions: the bar that offers them and the dialog that
 * asks before the ones that need a reason or cannot be undone.
 *
 * Strings arrive from PHP. `wp i18n make-pot` does not parse .tsx, so an __()
 * call here would compile, run, and produce no catalog entry at all.
 */

import type { ReactElement } from 'react';
import { useState } from '@wordpress/element';
import { Button, Modal, TextareaControl } from '@wordpress/components';
import { t } from '../shared/save';
import { verdictOf } from './readiness';
import type { Campaign, ReviewAction } from './types';

/**
 * The tone a transition is drawn in, as core `Button` props.
 *
 * Approval is the only filled assertion, in the Live green that marks the one
 * edge putting a campaign in front of the public (`.aggr-positive`).
 * Everything else is a step, so it stays secondary — a solid Pause beside Edit
 * read as the thing to click. A destructive step is outlined in red where it
 * is offered and filled only in the dialog that confirms it
 * (`docs/admin-ui.md`, Actions).
 *
 * @param action The transition.
 */
function tone( action: ReviewAction ): {
	variant: 'primary' | 'secondary';
	isDestructive?: boolean;
	className?: string;
} {
	if ( action.destructive ) {
		return { variant: 'secondary', isDestructive: true };
	}

	if ( action.positive ) {
		return { variant: 'primary', className: 'aggr-positive' };
	}

	return { variant: 'secondary' };
}

/**
 * Moves the reader to the checklist and puts focus on its heading, so a
 * keyboard or screen-reader user lands where a sighted one is looking.
 */
function showChecklist(): void {
	const heading = document.getElementById( 'aggr-approval-heading' );

	if ( ! heading ) {
		return;
	}

	const reduced = window.matchMedia(
		'(prefers-reduced-motion: reduce)'
	).matches;

	heading.scrollIntoView( {
		behavior: reduced ? 'auto' : 'smooth',
		block: 'start',
	} );
	heading.focus( { preventScroll: true } );
}

/**
 * Opens the next campaign nobody has claimed, without the trip to the queue.
 *
 * @param props        Component props.
 * @param props.next   The campaign and how many are waiting, or null for none.
 * @param props.busy   Whether a write is in flight.
 * @param props.onNext Called with its id.
 */
export function NextWaiting( {
	next,
	busy,
	onNext,
}: {
	next: Campaign[ 'next' ];
	busy: boolean;
	onNext: ( id: number ) => void;
} ): ReactElement | null {
	return next ? (
		<Button
			className="aggr-next-waiting"
			variant="tertiary"
			__next40pxDefaultSize
			disabled={ busy }
			onClick={ () => onNext( next.id ) }
		>
			<span className="aggr-next-waiting__title">
				{ t( 'nextWaiting' ).replace( '%s', () => next.title ) }
			</span>{ ' ' }
			<span>
				{ t( 'waitingCount' ).replace( '%s', String( next.waiting ) ) }
			</span>
			<span aria-hidden="true">→</span>
		</Button>
	) : null;
}

/**
 * Every status decision the server offers, kept in reach on a long page.
 *
 * They lived in the page header, so a reviewer read the artwork, the checklist,
 * the delivery policy and the trail, then scrolled back past all of it to act.
 * The bar sits at the end of the content and sticks to the bottom of the
 * screen (`_action-bar.css`), with one copy of each button.
 *
 * It repeats the status and the checklist's verdict beside the buttons,
 * because that is where the eye is when a decision lands: the flash notice is
 * at the top of the page, off screen by then.
 *
 * Once the campaign is decided, the next waiting one is here for the same
 * reason. Until then that button is at the top, beside the way back, where it
 * cannot be mistaken for part of the decision.
 *
 * @param props          Component props.
 * @param props.campaign The campaign under review.
 * @param props.busy     Whether a write is in flight.
 * @param props.onChoose Called with the action a reviewer picked.
 * @param props.onNext   Called with the next waiting campaign's id.
 */
export function DecisionBar( {
	campaign,
	busy,
	onChoose,
	onNext,
}: {
	campaign: Campaign;
	busy: boolean;
	onChoose: ( action: ReviewAction ) => void;
	onNext: ( id: number ) => void;
} ): ReactElement {
	const readiness = campaign.readiness;

	return (
		<div
			className="aggr-actionbar"
			role="region"
			aria-label={ t( 'reviewActions' ) }
		>
			<div className="aggr-actionbar__status">
				<span className={ `aggr-pill aggr-pill--${ campaign.pill }` }>
					{ campaign.status_text }
				</span>
				{ readiness ? (
					<span className="aggr-actionbar__reason">
						{ verdictOf( readiness ) }
					</span>
				) : null }
				{ 0 === campaign.actions.length ? (
					<span className="aggr-actionbar__reason">
						{ t( 'noActions' ) }
					</span>
				) : null }
				{ readiness && ! readiness.ready ? (
					<button
						type="button"
						className="aggr-linkbutton"
						onClick={ showChecklist }
					>
						{ t( 'showBlockers' ) }
					</button>
				) : null }
			</div>

			<div className="aggr-actionbar__actions">
				{ readiness ? null : (
					<NextWaiting
						next={ campaign.next }
						busy={ busy }
						onNext={ onNext }
					/>
				) }
				{ campaign.actions.map( ( action ) => (
					<Button
						key={ action.to }
						{ ...tone( action ) }
						__next40pxDefaultSize
						disabled={ busy }
						onClick={ () => onChoose( action ) }
					>
						{ action.label }
					</Button>
				) ) }
			</div>
		</div>
	);
}

/**
 * The question asked before a decision that needs a reason or cannot be undone.
 *
 * Core's `Modal`, like every other staff screen's dialog: it traps focus,
 * closes on Escape, hides the page from assistive technology and hands focus
 * back to the button that opened it. Review had its own dialog on the portal's
 * overlay because the portal's tokens did not reach a dialog rendered outside
 * the screen's wrap; they are declared on `body.aggr-admin-screen` now
 * (`_admin-tokens.css`), so that reason is gone.
 *
 * Every refusal on the screen is asked for here. Those beside an ad, a change
 * or a request used to print an empty box under their approve button, so a
 * page with four ads showed four of them, and the box looked like the thing to
 * fill in. The box has focus when the dialog opens, so a refusal is still one
 * press, the reason, and one press.
 *
 * A destructive move that needs no reason — Cancel — still needs a second step:
 * it used to go through on one click, and a cancelled campaign has no way back.
 *
 * @param props             Component props.
 * @param props.label       What is being decided; the title and the button.
 * @param props.noteLabel   Label for the reason, or empty when none is asked.
 * @param props.initial     What the box opens with.
 * @param props.required    Whether it can go through without a reason. The
 *                          workflow refuses an empty one anyway; this says so
 *                          before the press.
 * @param props.destructive Whether the confirm button is drawn in red.
 * @param props.busy        Whether a write is in flight.
 * @param props.onConfirm   Called with the reason.
 * @param props.onClose     Called when the reviewer backs out.
 */
export function ReasonDialog( {
	label,
	noteLabel,
	initial = '',
	required = true,
	destructive = false,
	busy,
	onConfirm,
	onClose,
}: {
	label: string;
	noteLabel: string;
	initial?: string;
	required?: boolean;
	destructive?: boolean;
	busy: boolean;
	onConfirm: ( notes: string ) => void;
	onClose: () => void;
} ): ReactElement {
	const [ notes, setNotes ] = useState( initial );
	const asks = '' !== noteLabel;

	return (
		<Modal
			title={ label }
			className="aggr-review-modal"
			// The feedback box when there is one, so a reviewer can type at
			// once; otherwise "Go back", the safe answer to "cannot be undone".
			focusOnMount="firstContentElement"
			onRequestClose={ onClose }
		>
			{ asks ? (
				<TextareaControl
					__nextHasNoMarginBottom
					label={ noteLabel }
					rows={ 6 }
					maxLength={ 2000 }
					value={ notes }
					onChange={ setNotes }
				/>
			) : (
				<p className="aggr-confirm-body">{ t( 'confirmFinal' ) }</p>
			) }
			<div className="aggr-review-modal__actions">
				{ /*
				 * "Go back", not "Cancel": beside a button that says "Cancel
				 * campaign", a second "Cancel" is the one word that could mean
				 * either.
				 */ }
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ t( 'goBack' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive={ destructive }
					disabled={
						busy || ( asks && required && '' === notes.trim() )
					}
					onClick={ () => onConfirm( notes ) }
				>
					{ label }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * A button that asks for a reason before it does anything.
 *
 * It remembers the reason it sent: if the server refuses, the button is still
 * here and opening it again must not mean typing that again.
 *
 * @param props             Component props.
 * @param props.label       What it does.
 * @param props.noteLabel   Label for the reason.
 * @param props.required    Whether the reason is compulsory.
 * @param props.destructive Whether it is drawn in red.
 * @param props.busy        Whether a write is in flight.
 * @param props.onConfirm   Called with the reason.
 */
export function ReasonButton( {
	onConfirm,
	...ask
}: {
	label: string;
	noteLabel: string;
	required?: boolean;
	destructive?: boolean;
	busy: boolean;
	onConfirm: ( notes: string ) => void;
} ): ReactElement {
	const [ open, setOpen ] = useState( false );
	const [ sent, setSent ] = useState( '' );

	return (
		<>
			<Button
				variant="secondary"
				isDestructive={ ask.destructive }
				__next40pxDefaultSize
				disabled={ ask.busy }
				onClick={ () => setOpen( true ) }
			>
				{ ask.label }
			</Button>
			{ open ? (
				<ReasonDialog
					{ ...ask }
					initial={ sent }
					onConfirm={ ( notes ) => {
						setSent( notes );
						setOpen( false );
						onConfirm( notes );
					} }
					onClose={ () => setOpen( false ) }
				/>
			) : null }
		</>
	);
}
