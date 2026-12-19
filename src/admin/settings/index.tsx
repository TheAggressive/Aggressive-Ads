/**
 * The Settings screen in core's component set, saving as you change it.
 *
 * Every user-visible string arrives from PHP in the bootstrap payload rather
 * than being translated here. `wp i18n make-pot` does not parse .tsx, so an
 * __() call in this file would compile, run, and produce no catalog entry —
 * correct-looking code that no translator can ever see. Hydrating server-side
 * is the same convention the portal's Interactivity stores use.
 *
 * `@wordpress/components` is a devDependency for its types only. wp-scripts'
 * dependency extraction externalises it, so the shipped bundle contains none of
 * it and the browser uses the copy WordPress already loads.
 *
 * Rendered only when the URL carries `?aggr_preview=1`, beside the native
 * screen rather than replacing it. Without JavaScript this mount point renders
 * nothing, which is exactly why the native screen is still the default: it is
 * the no-JS path, not a fallback that needs building later.
 */

import type { CSSProperties, ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { createRoot, useCallback, useState } from '@wordpress/element';
import {
	Button,
	ColorIndicator,
	ColorPicker,
	Dropdown,
	Notice,
	SelectControl,
	TextControl,
	ToggleControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { IconChip, type IconName } from '../shared/icon';
import { initialsOf } from '../shared/initials';
import { Billing } from './billing';
import type { BillingHealth, StripeStatus } from './stripe';
import './style.css';
import {
	AFTER_DRAGGING,
	AFTER_TYPING,
	AT_ONCE,
	SaveError,
	SaveStatus,
	errorMessage,
	setStrings,
	t,
	useAutosave,
} from '../shared/save';

type Toggle = {
	key: string;
	label: string;
	help: string;
	enabled: boolean;
};

type Colour = { key: string; label: string; value: string };

type Person = {
	id: number;
	name: string;
	email: string;
	roles: string;
	is_admin: boolean;
};

type Brand = {
	productName: string;
	tagline: string;
	supportEmail: string;
	logoUrl: string;
	colours: Colour[];
};

/**
 * The editable document, held whole in one place.
 *
 * Numeric fields are strings because that is what a text input holds mid-edit;
 * a half-typed "3" is not the number 3, and pretending otherwise means the
 * field fights the person typing in it. PHP decides what is numeric.
 */
type Doc = {
	modules: Toggle[];
	liveEdits: Toggle[];
	brand: Brand;
	delivery: {
		fillTtl: string;
		housePolicy: string;
		shortfallPct: string;
		clickRateFall: string;
		clickRateMin: string;
	};
	tracking: { retentionDays: string };
	creative: { retentionDays: string };
	audit: { retentionDays: string };
};

type Bootstrap = {
	modules: Toggle[];
	liveEdits: Toggle[];
	brand: Brand;
	delivery: {
		fillTtl: number;
		housePolicy: string;
		shortfallPct: number;
		clickRateFall: number;
		clickRateMin: number;
		houseOptions: { value: string; label: string }[];
	};
	tracking: { retentionDays: number };
	creative: { retentionDays: number };
	audit: {
		retentionDays: number;
		choices: { value: number; label: string }[];
	};
	roster: Person[];
	billing: {
		enabled: boolean;
		stripe: StripeStatus;
		health: BillingHealth;
	} | null;
	i18n: Record< string, string >;
	restPath: string;
};

const EMPTY: Bootstrap = {
	modules: [],
	liveEdits: [],
	brand: {
		productName: '',
		tagline: '',
		supportEmail: '',
		logoUrl: '',
		colours: [],
	},
	delivery: {
		fillTtl: 30,
		housePolicy: '',
		shortfallPct: 90,
		clickRateFall: 30,
		clickRateMin: 1000,
		houseOptions: [],
	},
	tracking: { retentionDays: 90 },
	creative: { retentionDays: 30 },
	audit: { retentionDays: 0, choices: [] },
	roster: [],
	billing: null,
	i18n: {},
	restPath: '',
};

/** The document in the field names PHP allowlists. */
function payload( doc: Doc ): Record< string, unknown > {
	const flags = ( items: Toggle[] ): Record< string, boolean > =>
		Object.fromEntries(
			items.map( ( item ) => [ item.key, item.enabled ] )
		);

	return {
		modules: flags( doc.modules ),
		live_edits: flags( doc.liveEdits ),
		brand: {
			product_name: doc.brand.productName,
			tagline: doc.brand.tagline,
			support_email: doc.brand.supportEmail,
			logo_url: doc.brand.logoUrl,
			...Object.fromEntries(
				doc.brand.colours.map( ( colour ) => [
					colour.key,
					colour.value,
				] )
			),
		},
		delivery: {
			fill_ttl: doc.delivery.fillTtl,
			house_policy: doc.delivery.housePolicy,
			shortfall_threshold_pct: doc.delivery.shortfallPct,
			click_rate_fall_pct: doc.delivery.clickRateFall,
			click_rate_min_impressions: doc.delivery.clickRateMin,
		},
		tracking: { retention_days: doc.tracking.retentionDays },
		creative: { retention_days: doc.creative.retentionDays },
		audit: { retention_days: doc.audit.retentionDays },
	};
}

/**
 * One settings section: what it is on the left, its controls on the right.
 *
 * It was a full-width card with the explanation printed inside, above the
 * controls — six of them stacked into a page nearly three thousand pixels
 * long, each control stretched across a monitor and the explanation read as
 * one more field. Beside the controls, the explanation is where the eye starts
 * and the controls keep a width a person can aim at. Below 960px the two stack,
 * explanation first, so the reading order never changes.
 *
 * The heading is level 2: these are the page's sections, directly under its
 * h1, and a skipped level tells a screen-reader user there is a parent section
 * they cannot find. `aria-labelledby` names the region by that heading.
 */
function Section( {
	id,
	icon,
	title,
	help,
	children,
}: {
	id: string;
	icon: IconName;
	title: string;
	help?: string;
	children: ReactElement | ReactElement[];
} ): ReactElement {
	const headingId = `aggr-settings-${ id }`;

	return (
		<section
			className="aggr-settings-section"
			aria-labelledby={ headingId }
		>
			<div className="aggr-settings-section__intro">
				<IconChip name={ icon } />
				<h2 id={ headingId }>{ title }</h2>
				{ help ? <p>{ help }</p> : null }
			</div>
			<div className="aggr-settings-section__panel">
				<VStack spacing={ 4 }>{ children }</VStack>
			</div>
		</section>
	);
}

function Toggles( {
	items,
	onChange,
}: {
	items: Toggle[];
	onChange: ( next: Toggle[] ) => void;
} ): ReactElement {
	return (
		<VStack spacing={ 3 }>
			{ items.map( ( item, index ) => (
				<ToggleControl
					key={ item.key }
					label={ item.label }
					help={ item.help || undefined }
					checked={ item.enabled }
					__nextHasNoMarginBottom
					onChange={ ( enabled: boolean ) => {
						const next = [ ...items ];
						next[ index ] = { ...item, enabled };
						onChange( next );
					} }
				/>
			) ) }
		</VStack>
	);
}

/**
 * The advertiser portal in miniature, in the colours being chosen.
 *
 * Five hex codes say nothing about how a screen will look, and the only way to
 * find out was to save and open the portal in another tab. This draws the
 * portal's own furniture — the rail and its active item, a heading, a panel
 * with a pill, a link and the primary button — from the same roles the colours
 * play there: accent marks the current item, accent-for-links is the link,
 * text is the primary button.
 *
 * Shapes, not words, apart from the product name: it is a picture of a layout,
 * announced once as a picture (`role="img"`), and a preview full of sample
 * text would be sample text a translator has to translate.
 *
 * It shows unsaved values on purpose. The server refuses a combination that
 * fails contrast, and seeing it here first is how somebody finds out why.
 */
function PortalPreview( { brand }: { brand: Brand } ): ReactElement {
	const colour = ( key: string, fallback: string ): string =>
		brand.colours.find( ( item ) => item.key === key )?.value ?? fallback;

	const style = {
		'--preview-accent': colour( 'accent', '#f05a28' ),
		'--preview-link': colour( 'accent_strong', '#b5401a' ),
		'--preview-canvas': colour( 'canvas', '#f7f7f5' ),
		'--preview-surface': colour( 'surface', '#ffffff' ),
		'--preview-text': colour( 'text', '#111214' ),
	} as CSSProperties;

	return (
		<div
			className="aggr-brand-preview"
			role="img"
			aria-label={ t( 'brandPreview' ) }
			style={ style }
		>
			<div className="aggr-brand-preview__rail">
				<span className="aggr-brand-preview__name">
					{ brand.productName }
				</span>
				<span className="aggr-brand-preview__nav aggr-brand-preview__nav--current" />
				<span className="aggr-brand-preview__nav" />
				<span className="aggr-brand-preview__nav" />
				<span className="aggr-brand-preview__rail-button" />
			</div>
			<div className="aggr-brand-preview__main">
				<span className="aggr-brand-preview__title" />
				<span className="aggr-brand-preview__lede" />
				<div className="aggr-brand-preview__panel">
					<span className="aggr-brand-preview__row">
						<span className="aggr-brand-preview__line" />
						<span className="aggr-brand-preview__pill" />
					</span>
					<span className="aggr-brand-preview__row">
						<span className="aggr-brand-preview__link" />
						<span className="aggr-brand-preview__button" />
					</span>
				</div>
			</div>
		</div>
	);
}

function BrandFields( {
	brand,
	onText,
	onColour,
}: {
	brand: Brand;
	onText: ( patch: Partial< Brand > ) => void;
	onColour: ( colours: Colour[] ) => void;
} ): ReactElement {
	return (
		<VStack spacing={ 4 }>
			<TextControl
				label={ t( 'productName' ) }
				value={ brand.productName }
				onChange={ ( productName: string ) =>
					onText( { productName } )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'tagline' ) }
				help={ t( 'taglineHelp' ) }
				value={ brand.tagline }
				onChange={ ( tagline: string ) => onText( { tagline } ) }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'supportEmail' ) }
				help={ t( 'supportHelp' ) }
				type="email"
				value={ brand.supportEmail }
				onChange={ ( supportEmail: string ) =>
					onText( { supportEmail } )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'logoUrl' ) }
				type="url"
				value={ brand.logoUrl }
				onChange={ ( logoUrl: string ) => onText( { logoUrl } ) }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<div className="aggr-brand-colours">
				<VStack spacing={ 2 }>
					{ brand.colours.map( ( colour, index ) => (
						<HStack
							key={ colour.key }
							justify="flex-start"
							spacing={ 3 }
						>
							<Dropdown
								popoverProps={ { placement: 'bottom-start' } }
								renderToggle={ ( { isOpen, onToggle } ) => (
									<Button
										variant="tertiary"
										onClick={ onToggle }
										aria-expanded={ isOpen }
										// The swatch alone would identify the
										// control by colour only, which is exactly
										// what a colour-blind reader cannot use.
										aria-label={ colour.label }
									>
										<HStack spacing={ 2 }>
											<ColorIndicator
												colorValue={ colour.value }
											/>
											<span>{ colour.label }</span>
											<code>{ colour.value }</code>
										</HStack>
									</Button>
								) }
								renderContent={ () => (
									<ColorPicker
										color={ colour.value }
										enableAlpha={ false }
										onChange={ ( value: string ) => {
											const next = [ ...brand.colours ];
											next[ index ] = {
												...colour,
												value,
											};
											onColour( next );
										} }
									/>
								) }
							/>
						</HStack>
					) ) }
				</VStack>
				<PortalPreview brand={ brand } />
			</div>
		</VStack>
	);
}

function Delivery( {
	delivery,
	houseOptions,
	onDelivery,
}: {
	delivery: Doc[ 'delivery' ];
	houseOptions: { value: string; label: string }[];
	onDelivery: ( patch: Partial< Doc[ 'delivery' ] >, delay: number ) => void;
} ): ReactElement {
	return (
		<VStack spacing={ 4 }>
			<TextControl
				label={ t( 'fillTtl' ) }
				type="number"
				min={ 0 }
				step={ 1 }
				value={ delivery.fillTtl }
				onChange={ ( fillTtl: string ) =>
					onDelivery( { fillTtl }, AFTER_TYPING )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<SelectControl
				label={ t( 'houseAds' ) }
				value={ delivery.housePolicy }
				options={ houseOptions }
				onChange={ ( housePolicy: string ) =>
					onDelivery( { housePolicy }, AT_ONCE )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'shortfallPct' ) }
				help={ t( 'shortfallPctHelp' ) }
				type="number"
				min={ 50 }
				max={ 100 }
				step={ 1 }
				value={ delivery.shortfallPct }
				onChange={ ( shortfallPct: string ) =>
					onDelivery( { shortfallPct }, AFTER_TYPING )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'clickRateFall' ) }
				help={ t( 'clickRateFallHelp' ) }
				type="number"
				min={ 10 }
				max={ 90 }
				step={ 1 }
				value={ delivery.clickRateFall }
				onChange={ ( clickRateFall: string ) =>
					onDelivery( { clickRateFall }, AFTER_TYPING )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'clickRateMin' ) }
				help={ t( 'clickRateMinHelp' ) }
				type="number"
				min={ 100 }
				max={ 1000000 }
				step={ 1 }
				value={ delivery.clickRateMin }
				onChange={ ( clickRateMin: string ) =>
					onDelivery( { clickRateMin }, AFTER_TYPING )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
		</VStack>
	);
}

/**
 * Both retention windows, read together.
 *
 * They are separate values on purpose. Deleting a delivery row costs per-event
 * detail that the rollups already summarised; deleting creative destroys the
 * only remaining copy of artwork nobody approved. One control for both would
 * let a decision about audit depth quietly decide when an advertiser's file is
 * gone.
 *
 * Bounds mirror Domain\Settings_Schema. The server is still the authority —
 * these stop the field offering a value it will refuse, which is how it came to
 * accept a negative number of days.
 */
function Retention( {
	tracking,
	creative,
	audit,
	auditChoices,
	onTracking,
	onCreative,
	onAudit,
}: {
	tracking: Doc[ 'tracking' ];
	creative: Doc[ 'creative' ];
	audit: Doc[ 'audit' ];
	auditChoices: { value: number; label: string }[];
	onTracking: ( patch: Partial< Doc[ 'tracking' ] > ) => void;
	onCreative: ( patch: Partial< Doc[ 'creative' ] > ) => void;
	onAudit: ( patch: Partial< Doc[ 'audit' ] > ) => void;
} ): ReactElement {
	return (
		<VStack spacing={ 4 }>
			<TextControl
				label={ t( 'retentionDays' ) }
				help={ t( 'retentionDaysHelp' ) }
				type="number"
				min={ 30 }
				max={ 730 }
				step={ 1 }
				value={ tracking.retentionDays }
				onChange={ ( retentionDays: string ) =>
					onTracking( { retentionDays } )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TextControl
				label={ t( 'creativeDays' ) }
				help={ t( 'creativeDaysHelp' ) }
				type="number"
				min={ 7 }
				max={ 365 }
				step={ 1 }
				value={ creative.retentionDays }
				onChange={ ( retentionDays: string ) =>
					onCreative( { retentionDays } )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ /*
			 * A choice, not a number. An audit window is a policy decision with
			 * a small set of real answers, and a free-text field would let
			 * somebody type 3 and shred three years of evidence for who
			 * approved what. "Keep forever" is the default and the first
			 * option.
			 */ }
			<SelectControl
				label={ t( 'auditDays' ) }
				help={ t( 'auditDaysHelp' ) }
				value={ audit.retentionDays }
				options={ auditChoices.map( ( choice ) => ( {
					value: String( choice.value ),
					label: choice.label,
				} ) ) }
				onChange={ ( retentionDays: string ) =>
					onAudit( { retentionDays } )
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
		</VStack>
	);
}

/**
 * The review roster, which saves on the action rather than on change.
 *
 * Access is not a setting and is deliberately not autosaved. Granting somebody
 * the ability to read every organization's unpublished work is a decision, not
 * an adjustment, and a decision should happen when it is asked for — not a
 * second after the last keystroke of a half-typed username that might resolve
 * to somebody else entirely.
 *
 * Every response carries the roster back, so the list is the server's answer
 * rather than a guess about what the server did.
 */
function Access( {
	initial,
	path,
}: {
	initial: Person[];
	path: string;
} ): ReactElement {
	const [ roster, setRoster ] = useState( initial );
	const [ identifier, setIdentifier ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const call = ( options: Record< string, unknown > ): void => {
		setBusy( true );
		setError( '' );

		apiFetch< { roster: Person[] } >( options )
			.then( ( result ) => {
				setRoster( result.roster );
				setIdentifier( '' );
			} )
			.catch( ( reason: unknown ) => setError( errorMessage( reason ) ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<VStack spacing={ 4 }>
			{ error ? (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) : null }

			{ roster.length === 0 ? (
				<p>{ t( 'accessEmpty' ) }</p>
			) : (
				<VStack spacing={ 3 }>
					{ roster.map( ( person ) => (
						<HStack key={ person.id } justify="space-between">
							<span className="aggr-named">
								<span
									className="aggr-initials aggr-initials--person"
									aria-hidden="true"
								>
									{ initialsOf( person.name ) }
								</span>
								<VStack spacing={ 0 }>
									<strong>{ person.name }</strong>
									<span>{ person.email }</span>
								</VStack>
							</span>
							{ person.is_admin ? (
								<span>{ t( 'alwaysAdmin' ) }</span>
							) : (
								<HStack
									justify="flex-end"
									spacing={ 3 }
									expanded={ false }
								>
									<span>{ person.roles }</span>
									<Button
										variant="tertiary"
										isDestructive
										disabled={ busy }
										// The row shows a name; the button
										// alone would just say "Remove" to a
										// screen reader moving control to
										// control.
										aria-label={ `${ t( 'remove' ) }: ${
											person.name
										}` }
										onClick={ () =>
											call( {
												path: `${ path }/${ person.id }`,
												method: 'DELETE',
											} )
										}
									>
										{ t( 'remove' ) }
									</Button>
								</HStack>
							) }
						</HStack>
					) ) }
				</VStack>
			) }

			<VStack spacing={ 2 }>
				<HStack justify="flex-start" alignment="flex-end" spacing={ 3 }>
					<TextControl
						label={ t( 'addReviewer' ) }
						value={ identifier }
						autoComplete="off"
						onChange={ setIdentifier }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						disabled={ busy || '' === identifier.trim() }
						onClick={ () =>
							call( {
								path,
								method: 'POST',
								data: { user: identifier.trim() },
							} )
						}
					>
						{ t( 'add' ) }
					</Button>
				</HStack>
				<Text variant="muted">{ t( 'addReviewerHint' ) }</Text>
			</VStack>
		</VStack>
	);
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ doc, setDoc ] = useState< Doc >( {
		modules: data.modules,
		liveEdits: data.liveEdits,
		brand: data.brand,
		delivery: {
			fillTtl: String( data.delivery.fillTtl ),
			housePolicy: data.delivery.housePolicy,
			shortfallPct: String( data.delivery.shortfallPct ),
			clickRateFall: String( data.delivery.clickRateFall ),
			clickRateMin: String( data.delivery.clickRateMin ),
		},
		tracking: { retentionDays: String( data.tracking.retentionDays ) },
		creative: { retentionDays: String( data.creative.retentionDays ) },
		audit: { retentionDays: String( data.audit.retentionDays ) },
	} );

	const { status, error, schedule, retry } = useAutosave< Doc >( ( next ) =>
		apiFetch( {
			path: data.restPath,
			method: 'POST',
			data: payload( next ),
		} )
	);

	// One writer for the whole document, so there is exactly one place a change
	// becomes both new state and a scheduled save. Splitting those two steps is
	// how a field ends up editable but never stored.
	const edit = useCallback(
		( patch: ( current: Doc ) => Doc, delay: number ) => {
			setDoc( ( current ) => {
				const next = patch( current );
				schedule( next, delay );

				return next;
			} );
		},
		[ schedule ]
	);

	return (
		<VStack spacing={ 5 }>
			<SaveError message={ error } onRetry={ retry } />

			<SaveStatus status={ status } />

			<Section
				id="modules"
				icon="modules"
				title={ t( 'modules' ) }
				help={ t( 'modulesHelp' ) }
			>
				<Toggles
					items={ doc.modules }
					onChange={ ( modules ) =>
						edit(
							( current ) => ( { ...current, modules } ),
							AT_ONCE
						)
					}
				/>
			</Section>

			<Section
				id="live-edits"
				icon="edit"
				title={ t( 'liveEdits' ) }
				help={ t( 'liveEditsHelp' ) }
			>
				<Toggles
					items={ doc.liveEdits }
					onChange={ ( liveEdits ) =>
						edit(
							( current ) => ( { ...current, liveEdits } ),
							AT_ONCE
						)
					}
				/>
			</Section>

			<Section
				id="brand"
				icon="brand"
				title={ t( 'brand' ) }
				help={ t( 'brandHelp' ) }
			>
				<BrandFields
					brand={ doc.brand }
					onText={ ( patch ) =>
						edit(
							( current ) => ( {
								...current,
								brand: { ...current.brand, ...patch },
							} ),
							AFTER_TYPING
						)
					}
					onColour={ ( colours ) =>
						edit(
							( current ) => ( {
								...current,
								brand: { ...current.brand, colours },
							} ),
							AFTER_DRAGGING
						)
					}
				/>
			</Section>

			<Section
				id="delivery"
				icon="delivery"
				title={ t( 'delivery' ) }
				help={ t( 'deliveryHelp' ) }
			>
				<Delivery
					delivery={ doc.delivery }
					houseOptions={ data.delivery.houseOptions }
					onDelivery={ ( patch, delay ) =>
						edit(
							( current ) => ( {
								...current,
								delivery: { ...current.delivery, ...patch },
							} ),
							delay
						)
					}
				/>
			</Section>

			<Section
				id="retention"
				icon="retention"
				title={ t( 'retention' ) }
				help={ t( 'retentionHelp' ) }
			>
				<Retention
					tracking={ doc.tracking }
					creative={ doc.creative }
					audit={ doc.audit }
					auditChoices={ data.audit.choices }
					onTracking={ ( patch ) =>
						edit(
							( current ) => ( {
								...current,
								tracking: { ...current.tracking, ...patch },
							} ),
							AFTER_TYPING
						)
					}
					onCreative={ ( patch ) =>
						edit(
							( current ) => ( {
								...current,
								creative: { ...current.creative, ...patch },
							} ),
							AFTER_TYPING
						)
					}
					onAudit={ ( patch ) =>
						edit(
							( current ) => ( {
								...current,
								audit: { ...current.audit, ...patch },
							} ),
							AT_ONCE
						)
					}
				/>
			</Section>

			{ data.billing ? (
				<Section
					id="billing"
					icon="billing"
					title={ t( 'billing' ) }
					help={ t( 'billingHelp' ) }
				>
					<Billing
						initial={ data.billing.enabled }
						stripe={ data.billing.stripe }
						health={ data.billing.health }
						path={ `${ data.restPath }/billing` }
					/>
				</Section>
			) : null }

			<Section
				id="access"
				icon="access"
				title={ t( 'access' ) }
				help={ t( 'accessHelp' ) }
			>
				<Access
					initial={ data.roster }
					path={ `${ data.restPath }/reviewers` }
				/>
			</Section>
		</VStack>
	);
}

const root = document.getElementById( 'aggr-settings-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-settings' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		// A malformed payload renders an empty screen rather than throwing
		// inside a page the administrator still needs to use.
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
