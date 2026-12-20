/**
 * The review queue: tabs, one page of campaigns, and paging.
 *
 * **The shell is the plugin's own design system; the table is DataViews.** That
 * split is the decision this file used to say had not been made — swapping the
 * design system was called out here as a visual-direction choice rather than
 * part of moving writes to REST, and it has now been made deliberately.
 *
 * The queue is a list of records, which is the one thing DataViews is for, and
 * it arrives with the search, column and pagination chrome every other staff
 * screen already has. Everything around it — tabs, panel, page head — stays in
 * `src/styles/admin.css`, which is contrast-gated and is what keeps
 * this screen looking like the portal rather than like stock wp-admin. The
 * status pill survives inside the table through the field's `render`. The
 * dialog is core's `Modal`, as on every other staff screen.
 *
 * Strings arrive from PHP. `wp i18n make-pot` does not parse .tsx, so an __()
 * call here would compile, run, and produce no catalog entry at all.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Modal,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { QueueTable } from './queue-table';
import { t } from '../shared/save';
import type { Advertiser, Owner, Queue, Tab } from './types';

/** "New advertiser" in the select: not an organization id. */
const NEW = -1;

/** What `POST /organizations` answers. */
type Created = { id: number; name: string; invite_error: string };

/** A refusal from apiFetch, as far as this dialog reads one. */
type Refusal = { code?: string; message?: string; data?: { org_id?: number } };

/**
 * Creating a campaign for an advertiser, who may not exist yet.
 *
 * The advertiser is chosen here and nowhere else. Every other campaign write
 * in the plugin reads the organization off an object that already has one, so
 * this is the single point where organization identity comes from input — the
 * reason the server re-checks the capability and the organization rather than
 * trusting that this dialog was only shown to staff.
 *
 * **A new advertiser is created first, then the campaign.** Staff who manage
 * organizations can name a business that has not signed up, and optionally
 * invite its contact (`Advertiser_Creation`). When the invitation does not go
 * out, or the name is already an advertiser, the dialog stays open with that
 * advertiser selected and says why, so nothing typed is lost and the next
 * press creates the campaign.
 */
function CreateDialog( {
	advertisers,
	canCreateAdvertiser,
	organizationsPath,
	busy,
	onClose,
	onCreate,
}: {
	advertisers: Advertiser[];
	canCreateAdvertiser: boolean;
	organizationsPath: string;
	busy: boolean;
	onClose: () => void;
	onCreate: ( orgId: number, title: string ) => void;
} ): ReactElement {
	const [ known, setKnown ] = useState( advertisers );
	const [ orgId, setOrgId ] = useState(
		0 === advertisers.length && canCreateAdvertiser ? NEW : 0
	);
	const [ title, setTitle ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ email, setEmail ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	// Both kinds ask for action, so both use the screen's error notice.
	const [ notice, setNotice ] = useState< string | null >( null );

	const working = busy || saving;
	const offers = known.length > 0 || canCreateAdvertiser;

	const select = ( id: number ): void => {
		setOrgId( id );
		setNotice( null );
	};

	const submit = async (): Promise< void > => {
		if ( NEW !== orgId ) {
			onCreate( orgId, title );
			return;
		}

		setSaving( true );
		setNotice( null );

		try {
			const created = await apiFetch< Created >( {
				path: organizationsPath,
				method: 'POST',
				data: { name, email },
			} );

			if ( '' === created.invite_error ) {
				onCreate( created.id, title );
				return;
			}

			setKnown( [ ...known, { id: created.id, name: created.name } ] );
			setOrgId( created.id );
			setNotice(
				t( 'advertiserInviteFailed' ).replace(
					'%s',
					created.invite_error
				)
			);
		} catch ( reason ) {
			const refusal = reason as Refusal;
			const existing = known.find(
				( advertiser ) => advertiser.id === refusal.data?.org_id
			);

			// Already an advertiser: select it, rather than make staff find it.
			if ( 'aggr_org_exists' === refusal.code && existing ) {
				setOrgId( existing.id );
			}

			setNotice( refusal.message ?? t( 'advertiserNotCreated' ) );
		} finally {
			setSaving( false );
		}
	};

	return (
		<Modal
			title={ t( 'createForAdvertiser' ) }
			className="aggr-review-modal"
			focusOnMount="firstContentElement"
			onRequestClose={ onClose }
		>
			{ /*
			 * The screen's own notice, as FlashNotice draws it: Review keeps
			 * to its design system and takes only the dialog from core.
			 */ }
			{ notice ? (
				<div className="aggr-flash aggr-flash--error" role="status">
					<p className="aggr-flash__message">{ notice }</p>
				</div>
			) : null }

			{ offers ? (
				<div className="aggr-review-modal__fields">
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ t( 'advertiserLabel' ) }
						value={ String( orgId ) }
						disabled={ working }
						options={ [
							{ value: '0', label: t( 'advertiserChoose' ) },
							...known.map( ( advertiser ) => ( {
								value: String( advertiser.id ),
								label: advertiser.name,
							} ) ),
							...( canCreateAdvertiser
								? [
										{
											value: String( NEW ),
											label: t( 'advertiserNew' ),
										},
								  ]
								: [] ),
						] }
						onChange={ ( value ) => select( Number( value ) ) }
					/>

					{ NEW === orgId ? (
						<>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ t( 'advertiserNameLabel' ) }
								value={ name }
								disabled={ working }
								autoComplete="organization"
								onChange={ setName }
							/>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								type="email"
								label={ t( 'advertiserEmailLabel' ) }
								help={ t( 'advertiserEmailHint' ) }
								value={ email }
								disabled={ working }
								autoComplete="email"
								onChange={ setEmail }
							/>
						</>
					) : null }

					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ t( 'campaignNameLabel' ) }
						help={ t( 'campaignNameHint' ) }
						value={ title }
						disabled={ working }
						onChange={ setTitle }
					/>
				</div>
			) : (
				<p>{ t( 'noAdvertisers' ) }</p>
			) }

			<div className="aggr-review-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
					disabled={ working }
				>
					{ t( 'cancel' ) }
				</Button>
				{ offers ? (
					<Button
						__next40pxDefaultSize
						variant="primary"
						disabled={
							working ||
							0 === orgId ||
							( NEW === orgId && '' === name.trim() )
						}
						onClick={ () => void submit() }
					>
						{ t( 'createAndOpen' ) }
					</Button>
				) : null }
			</div>
		</Modal>
	);
}

/**
 * The tab strip, with the count each filter is currently holding.
 */
function Tabs( {
	tabs,
	active,
	onSelect,
}: {
	tabs: Tab[];
	active: string;
	onSelect: ( key: string ) => void;
} ): ReactElement {
	const strip = useRef< HTMLElement >( null );

	// The strip scrolls on a phone, and a link can open any tab of it.
	useEffect( () => {
		strip.current
			?.querySelector( '[aria-current]' )
			?.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
	}, [ active ] );

	return (
		<nav
			ref={ strip }
			className="aggr-tabs"
			aria-label={ t( 'tabsLabel' ) }
		>
			{ tabs.map( ( tab ) => (
				<button
					key={ tab.key }
					type="button"
					className="aggr-tab"
					// aria-current, not aria-selected: these are still links
					// between views in the page's own sense, and the markup they
					// replaced used aria-current. A screen reader user who knows
					// this screen should not have to relearn it.
					aria-current={ tab.key === active ? 'page' : undefined }
					onClick={ () => onSelect( tab.key ) }
				>
					{ tab.label }
					<span className="aggr-tab__count">{ tab.count }</span>
				</button>
			) ) }
		</nav>
	);
}
export function QueueView( {
	tabs,
	queue,
	filter,
	search,
	onFilter,
	onPage,
	onSearch,
	onOpen,
	advertisers,
	canCreateAdvertiser,
	organizationsPath,
	busy,
	onCreate,
	owners,
	onBulk,
}: {
	tabs: Tab[];
	queue: Queue;
	filter: string;
	search: string;
	onFilter: ( key: string ) => void;
	onPage: ( page: number ) => void;
	onSearch: ( words: string ) => void;
	onOpen: ( id: number ) => void;
	advertisers: Advertiser[];
	canCreateAdvertiser: boolean;
	organizationsPath: string;
	busy: boolean;
	onCreate: ( orgId: number, title: string ) => void;
	owners: Owner[];
	onBulk: ( action: string, ids: number[], owner?: number ) => void;
} ): ReactElement {
	const [ creating, setCreating ] = useState( false );

	return (
		<>
			{ /*
			 * The same header every other Advertising screen gets from
			 * `Screen_Shell`, rendered here because the queue and the campaign
			 * view swap headers without a page load. The classes are the
			 * contract; `admin-native.css` draws them for both.
			 */ }
			<div className="aggr-admin-head">
				<div className="aggr-admin-head__text">
					<p className="aggr-admin-head__eyebrow">
						<span
							className="aggr-admin-head__mark"
							aria-hidden="true"
						></span>
						{ t( 'queueSection' ) }
					</p>
					<h1 className="aggr-admin-head__title">
						{ t( 'queueTitle' ) }
					</h1>
					<p className="aggr-admin-head__purpose">
						{ t( 'queueLede' ) }
					</p>
				</div>

				<div className="aggr-admin-head__actions">
					{ /*
					 * Graphite, the primary colour — not the green positive
					 * button. Green is approval's, the one edge that puts a
					 * campaign in front of the public; creating a draft is not
					 * that, and borrowing its colour dilutes what it means.
					 */ }
					<Button
						variant="primary"
						__next40pxDefaultSize
						onClick={ () => setCreating( true ) }
					>
						{ t( 'createCampaign' ) }
					</Button>
				</div>
			</div>

			{ creating ? (
				<CreateDialog
					advertisers={ advertisers }
					canCreateAdvertiser={ canCreateAdvertiser }
					organizationsPath={ organizationsPath }
					busy={ busy }
					onClose={ () => setCreating( false ) }
					onCreate={ onCreate }
				/>
			) : null }

			<Tabs tabs={ tabs } active={ filter } onSelect={ onFilter } />

			<section
				className="aggr-panel aggr-panel--flush"
				aria-labelledby="aggr-queue-heading"
			>
				{ /*
				 * Named for assistive technology and hidden from sight. The count
				 * is already on the selected tab directly above, and printing it
				 * again as a heading put a second "Campaigns (1)" and a band of
				 * empty space between the tabs and the table.
				 */ }
				<h2 id="aggr-queue-heading" className="screen-reader-text">
					{ t( 'campaignsCount' ).replace(
						'%s',
						String( queue.total )
					) }
				</h2>

				{ /*
				 * The empty state is for an empty tab. A search that finds
				 * nothing keeps the table, so its search box is still there to
				 * change the words.
				 */ }
				{ 0 === queue.rows.length && '' === search ? (
					<div className="aggr-empty">
						<h3 className="aggr-empty__title">
							{ t( 'queueEmptyTitle' ) }
						</h3>
						<p>{ t( 'queueEmptyBody' ) }</p>
					</div>
				) : (
					<QueueTable
						queue={ queue }
						busy={ busy }
						search={ search }
						onPage={ onPage }
						onSearch={ onSearch }
						onOpen={ onOpen }
						owners={ owners }
						onBulk={ onBulk }
					/>
				) }
			</section>
		</>
	);
}
