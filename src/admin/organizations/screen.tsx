/**
 * What the Organizations screen shares with its action modals.
 */

import type { ReactElement } from 'react';
import { createContext, useContext, useEffect } from '@wordpress/element';
import { Notice } from '@wordpress/components';

export type Member = {
	id: number;
	name: string;
	email: string;
	is_owner: boolean;
};

export type Organization = {
	id: number;
	name: string;
	state: string;
	active: boolean;
	owner_id: number;
	owner_name: string;
	members: number;
	campaigns: number;
};

/**
 * One organization with the roster attached.
 *
 * The list does not carry rosters. A roster is a list of people and their
 * email addresses, and the table shows none of them — sending every one of
 * them to paint a page of twenty-five rows put the whole directory into the
 * page source. It arrives from `/detail` when a modal opens.
 */
export type OrganizationDetail = Organization & { member_list: Member[] };

export type ViewPayload = {
	rows: Organization[];
	total: number;
	page: number;
	perPage: number;
};

export type WriteResult = {
	view: ViewPayload;
	organization: OrganizationDetail | null;
};

/**
 * What the action modals need, reached by context rather than by closure.
 *
 * DataViews stores the action *object* when a modal opens
 * (`setActiveModalAction( action )`) and keeps rendering that same object until
 * the modal closes. So a `RenderModal` defined inside a `useMemo` is frozen at
 * the moment of the click: rebuilding the actions array afterwards produces a
 * new object DataViews never looks at, and the modal on screen goes on reading
 * the state as it was when it opened.
 *
 * That is not theoretical — it shipped. "Manage members" fetched its roster,
 * the fetch resolved, the state updated, and the modal spun forever because the
 * copy being rendered had captured an empty roster map and could not be
 * reached by any subsequent render.
 *
 * The fix has two halves, and both are required. Every RenderModal below is a
 * module-level component, so its identity never changes and the object
 * DataViews froze still points at the live component. And everything volatile
 * arrives through this context, which re-renders consumers normally, instead of
 * through a closure that cannot be refreshed.
 */
export type Screen = {
	restPath: string;
	busy: boolean;
	/** Longest invoice term the server accepts, in days. */
	maxNetDays: number;

	/**
	 * The last write failure, or ''.
	 *
	 * Modals need their own copy. `SaveError` renders in the page, and a
	 * DataViews action modal is a portal painted on top of it, so a rejected
	 * removal used to leave the modal open, the roster unchanged, and the
	 * explanation hidden behind the overlay.
	 */
	error: string;

	write: (
		options: Record< string, unknown >,
		message: string
	) => Promise< WriteResult | null >;

	clearError: () => void;
};

export const ScreenContext = createContext< Screen | null >( null );

/** The screen context, or a throw naming the mistake rather than a null crash. */
export function useScreen(): Screen {
	const screen = useContext( ScreenContext );

	if ( null === screen ) {
		throw new Error(
			'Organization modals must render inside ScreenContext.'
		);
	}

	return screen;
}

/**
 * Keeps one dialog's refusal in that dialog.
 *
 * The screen holds a single error, so a rename somebody gave up on was still
 * explained on the page after it closed, and at the top of the next dialog
 * opened for another organization.
 */
export function useCleanSlate(): void {
	const { clearError } = useScreen();

	useEffect( () => {
		clearError();

		return clearError;
	}, [ clearError ] );
}

/** The write failure, rendered where the modal can actually be seen. */
export function ModalError(): ReactElement | null {
	const { error } = useScreen();

	if ( '' === error ) {
		return null;
	}

	return (
		<Notice status="error" isDismissible={ false }>
			{ error }
		</Notice>
	);
}
