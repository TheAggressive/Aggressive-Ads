/**
 * The staff sales dashboard (#283).
 *
 * Read-only: every figure arrives with the page, and each section links to the
 * screen that does the work. Money comes from billing's orders and ledger and
 * from prepaid codes; the server decides every figure, and this file only
 * draws it. Amounts in different currencies are listed apart, never added.
 */

import type { ReactElement, ReactNode } from 'react';
import { createRoot, useMemo, useState } from '@wordpress/element';
import { DataViews } from '@wordpress/dataviews';
import type {
	Field as DataField,
	View as DataView,
} from '@wordpress/dataviews';

import './style.css';
import { setStrings, t } from '../shared/save';
import { Icon, type IconName } from '../shared/icon';
import { Empty } from '../shared/empty';
import { Named } from '../shared/initials';
import { exponentFor, money } from '../shared/money';
import { sameOriginUrl } from '../shared/navigate';
import { amountLines, monthName, thisMonth } from './figures';
import type {
	Advertiser,
	Amounts,
	Month,
	PackageRow,
	SalesPayload,
} from './types';

/** One summary figure: a label, the figure or one line per currency, and a note. */
const Tile = ( {
	icon,
	label,
	children,
	caption = '',
	alarm = false,
}: {
	icon: IconName;
	label: string;
	children: ReactNode;
	caption?: string;
	alarm?: boolean;
} ): ReactElement => (
	<div className="aggr-sales__tile">
		<p className="aggr-sales__label">
			<Icon name={ icon } size={ 16 } />
			{ label }
		</p>
		<div
			className={
				alarm
					? 'aggr-sales__figure aggr-sales__figure--alarm'
					: 'aggr-sales__figure'
			}
		>
			{ children }
		</div>
		{ '' === caption ? null : (
			<p className="aggr-sales__caption">{ caption }</p>
		) }
	</div>
);

/** Amounts per currency, one line each, or a plain word when there are none. */
const Lines = ( {
	amounts,
	exponents,
}: {
	amounts: Amounts;
	exponents: Record< string, number >;
} ): ReactElement => {
	const lines = amountLines( amounts, exponents );

	if ( 0 === lines.length ) {
		return <span className="aggr-sales__none">{ t( 'nothing' ) }</span>;
	}

	return (
		<>
			{ lines.map( ( line ) => (
				<span key={ line } className="aggr-sales__line">
					{ line }
				</span>
			) ) }
		</>
	);
};

/**
 * A link to the screen behind a figure, or nothing: the address is empty when
 * the reader may not open that screen, and never followed off this site.
 */
const Go = ( {
	to,
	icon,
	children,
}: {
	to: string;
	icon: IconName;
	children: string;
} ): ReactElement | null => {
	const safe = '' === to ? null : sameOriginUrl( to );

	return null === safe ? null : (
		<a className="aggr-sales__link" href={ safe }>
			<Icon name={ icon } size={ 16 } />
			{ children }
		</a>
	);
};

/** A section: its heading, what it counts, and the way to the screen that owns it. */
const Section = ( {
	id,
	heading,
	intro,
	link = null,
	children,
}: {
	id: string;
	heading: string;
	intro: string;
	link?: ReactNode;
	children: ReactNode;
} ): ReactElement => (
	<section className="aggr-sales__section" aria-labelledby={ id }>
		<div className="aggr-sales__head">
			<div>
				<h2 id={ id }>{ heading }</h2>
				{ '' === intro ? null : (
					<p className="aggr-sales__intro">{ intro }</p>
				) }
			</div>
			{ link }
		</div>
		{ children }
	</section>
);

/** A money column of one table. */
function moneyField< T extends { currency: string } >(
	id: string,
	label: string,
	value: ( item: T ) => number,
	exponents: Record< string, number >
): DataField< T > {
	return {
		id,
		label,
		type: 'integer',
		enableSorting: false,
		enableHiding: false,
		getValue: ( { item } ) => value( item ),
		render: ( { item } ) => (
			<>
				{ money(
					value( item ),
					item.currency,
					exponentFor( exponents, item.currency )
				) }
			</>
		),
	};
}

/** A count column of one table. */
function countField< T >(
	id: string,
	label: string,
	value: ( item: T ) => number
): DataField< T > {
	return {
		id,
		label,
		type: 'integer',
		enableSorting: false,
		enableHiding: false,
		getValue: ( { item } ) => value( item ),
		render: ( { item } ) => <>{ value( item ).toLocaleString() }</>,
	};
}

/** A name column that links to the screen behind it, when there is one. */
function nameField< T extends { name: string; url: string } >(
	id: string,
	label: string,
	organization: boolean
): DataField< T > {
	return {
		id,
		label,
		enableSorting: false,
		enableHiding: false,
		getValue: ( { item } ) => item.name,
		render: ( { item } ) => {
			const href = '' === item.url ? null : sameOriginUrl( item.url );
			const name = organization ? (
				<Named name={ item.name } variant="organization" />
			) : (
				item.name
			);

			return null === href ? (
				<>{ name }</>
			) : (
				<a href={ href }>{ name }</a>
			);
		},
	};
}

/**
 * A fixed table's view: every row on one page, with no search and no sorting,
 * because the server already chose the rows and their order.
 *
 * @param fields     The table's columns.
 * @param titleField The column that names the row.
 * @param count      How many rows there are.
 */
function useFixedView< T >(
	fields: DataField< T >[],
	titleField: string,
	count: number
): [ DataView, ( next: DataView ) => void ] {
	const [ view, setView ] = useState< DataView >( {
		type: 'table',
		page: 1,
		perPage: Math.max( 1, count ),
		titleField,
		fields: fields
			.map( ( field ) => field.id )
			.filter( ( id ) => id !== titleField ),
		layout: {},
	} );

	return [ view, setView ];
}

/** A table's scrolling surface, reachable and named for keyboard and screen reader users. */
const Region = ( {
	label,
	children,
}: {
	label: string;
	children: ReactNode;
} ): ReactElement => (
	<div
		className="aggr-scroll-region"
		role="region"
		tabIndex={ 0 }
		aria-label={ label }
	>
		{ children }
	</div>
);

/** Everything on one page. */
const onePage = ( count: number ) => ( {
	totalItems: count,
	totalPages: 1,
} );

const Dashboard = ( { payload }: { payload: SalesPayload } ): ReactElement => {
	const { view } = payload;
	const exponents = payload.currencyExponents;

	const monthFields = useMemo< DataField< Month >[] >(
		() => [
			{
				id: 'month',
				label: t( 'month' ),
				enableSorting: false,
				enableHiding: false,
				getValue: ( { item } ) => item.key,
				render: ( { item } ) => <>{ monthName( item.key ) }</>,
			},
			moneyField< Month >(
				'sold',
				t( 'sold' ),
				( m ) => m.sold,
				exponents
			),
			moneyField< Month >(
				'paid_directly',
				t( 'paidDirectly' ),
				( m ) => m.paid_directly,
				exponents
			),
			moneyField< Month >(
				'invoiced',
				t( 'invoiced' ),
				( m ) => m.invoiced,
				exponents
			),
			moneyField< Month >(
				'collected',
				t( 'collected' ),
				( m ) => m.collected,
				exponents
			),
			moneyField< Month >(
				'refunded',
				t( 'refunded' ),
				( m ) => m.refunded,
				exponents
			),
			moneyField< Month >(
				'credited',
				t( 'credited' ),
				( m ) => m.credited,
				exponents
			),
			moneyField< Month >(
				'written_off',
				t( 'writtenOff' ),
				( m ) => m.written_off,
				exponents
			),
		],
		[ exponents ]
	);

	const advertiserFields = useMemo< DataField< Advertiser >[] >(
		() => [
			nameField< Advertiser >( 'name', t( 'organization' ), true ),
			moneyField< Advertiser >(
				'sold',
				t( 'sold' ),
				( a ) => a.sold,
				exponents
			),
			countField< Advertiser >(
				'campaigns',
				t( 'campaigns' ),
				( a ) => a.campaigns
			),
			moneyField< Advertiser >(
				'collected',
				t( 'collected' ),
				( a ) => a.collected,
				exponents
			),
			moneyField< Advertiser >(
				'owed',
				t( 'owed' ),
				( a ) => a.owed,
				exponents
			),
		],
		[ exponents ]
	);

	const packageFields = useMemo< DataField< PackageRow >[] >(
		() => [
			nameField< PackageRow >( 'name', t( 'package' ), false ),
			moneyField< PackageRow >(
				'sold',
				t( 'sold' ),
				( p ) => p.sold,
				exponents
			),
			countField< PackageRow >(
				'campaigns',
				t( 'campaigns' ),
				( p ) => p.campaigns
			),
		],
		[ exponents ]
	);

	const [ monthView, setMonthView ] = useFixedView(
		monthFields,
		'month',
		view.months.length
	);
	const [ advertiserView, setAdvertiserView ] = useFixedView(
		advertiserFields,
		'name',
		view.advertisers.length
	);
	const [ packageView, setPackageView ] = useFixedView(
		packageFields,
		'name',
		view.packages.length
	);

	const renewals = view.renewals;
	const shortfalls = view.shortfalls;
	const inventory = view.inventory;

	return (
		<div className="aggr-sales">
			<div className="aggr-sales__tiles">
				<Tile icon="booked" label={ t( 'soldThisMonth' ) }>
					<Lines
						amounts={ thisMonth(
							view.months,
							view.current,
							'sold'
						) }
						exponents={ exponents }
					/>
				</Tile>
				<Tile icon="billing" label={ t( 'collectedThisMonth' ) }>
					<Lines
						amounts={ thisMonth(
							view.months,
							view.current,
							'collected'
						) }
						exponents={ exponents }
					/>
				</Tile>
				<Tile
					icon="clock"
					label={ t( 'owedNow' ) }
					caption={ t( 'overdue' ) }
					alarm={ view.overdue > 0 }
				>
					<Lines amounts={ view.owed } exponents={ exponents } />
				</Tile>
			</div>

			<Section
				id="aggr-sales-months"
				heading={ t( 'monthsHeading' ) }
				intro={ t( 'monthsIntro' ) }
				link={
					<Go to={ payload.billingUrl } icon="billing">
						{ t( 'openBilling' ) }
					</Go>
				}
			>
				<Region label={ t( 'monthsRegion' ) }>
					<DataViews< Month >
						data={ view.months }
						fields={ monthFields }
						view={ monthView }
						onChangeView={ setMonthView }
						paginationInfo={ onePage( view.months.length ) }
						defaultLayouts={ { table: {} } }
						getItemId={ ( m ) => `${ m.key }-${ m.currency }` }
						search={ false }
						empty={
							<Empty icon="billing">{ t( 'monthsEmpty' ) }</Empty>
						}
					/>
				</Region>
			</Section>

			<div className="aggr-sales__pair">
				<Section
					id="aggr-sales-advertisers"
					heading={ t( 'advertisersHeading' ) }
					intro={ t( 'lastTwelve' ) }
				>
					<Region label={ t( 'advertisersRegion' ) }>
						<DataViews< Advertiser >
							data={ view.advertisers }
							fields={ advertiserFields }
							view={ advertiserView }
							onChangeView={ setAdvertiserView }
							paginationInfo={ onePage(
								view.advertisers.length
							) }
							defaultLayouts={ { table: {} } }
							getItemId={ ( a ) => `${ a.id }-${ a.currency }` }
							search={ false }
							empty={
								<Empty icon="organization">
									{ t( 'advertisersEmpty' ) }
								</Empty>
							}
						/>
					</Region>
				</Section>
				<Section
					id="aggr-sales-packages"
					heading={ t( 'packagesHeading' ) }
					intro={ t( 'lastTwelve' ) }
				>
					<Region label={ t( 'packagesRegion' ) }>
						<DataViews< PackageRow >
							data={ view.packages }
							fields={ packageFields }
							view={ packageView }
							onChangeView={ setPackageView }
							paginationInfo={ onePage( view.packages.length ) }
							defaultLayouts={ { table: {} } }
							getItemId={ ( p ) => `${ p.id }-${ p.currency }` }
							search={ false }
							empty={
								<Empty icon="package">
									{ t( 'packagesEmpty' ) }
								</Empty>
							}
						/>
					</Region>
				</Section>
			</div>

			{ null === renewals ? null : (
				<Section
					id="aggr-sales-renewals"
					heading={ t( 'renewalsHeading' ) }
					intro={ t( 'renewalsIntro' ) }
					link={
						<Go to={ payload.opportunitiesUrl } icon="campaigns">
							{ t( 'openOpportunities' ) }
						</Go>
					}
				>
					<div className="aggr-sales__tiles">
						{ (
							[
								[ 'renewed', 'check', 'renewed' ],
								[ 'offered', 'clock', 'offered' ],
								[ 'declined', 'unknown', 'declined' ],
								[ 'none', 'campaigns', 'notOffered' ],
							] as const
						 ).map( ( [ group, icon, label ] ) => (
							<Tile
								key={ group }
								icon={ icon }
								label={ t( label ) }
							>
								<span className="aggr-sales__count">
									{ renewals[
										group
									].campaigns.toLocaleString() }
								</span>
								{ /* Campaigns sold while billing was off have no amount to show. */ }
								{ 0 ===
								Object.keys( renewals[ group ].sold )
									.length ? null : (
									<Lines
										amounts={ renewals[ group ].sold }
										exponents={ exponents }
									/>
								) }
							</Tile>
						) ) }
					</div>
				</Section>
			) }

			{ null === shortfalls ? null : (
				<Section
					id="aggr-sales-shortfalls"
					heading={ t( 'shortfallsHeading' ) }
					intro={ t( 'shortfallsIntro' ) }
					link={
						<Go to={ payload.shortfallsUrl } icon="warning">
							{ t( 'openShortfalls' ) }
						</Go>
					}
				>
					<div className="aggr-sales__tiles">
						<Tile
							icon="warning"
							label={ t( 'short' ) }
							alarm={ shortfalls.short > 0 }
						>
							<span className="aggr-sales__count">
								{ shortfalls.short.toLocaleString() }
							</span>
						</Tile>
						<Tile
							icon="billing"
							label={ t( 'creditAtMost' ) }
							caption={ t( 'uninvoiced' ) }
						>
							<Lines
								amounts={ shortfalls.credit }
								exponents={ exponents }
							/>
						</Tile>
						<Tile icon="clock" label={ t( 'behind' ) }>
							<span className="aggr-sales__count">
								{ shortfalls.behind.toLocaleString() }
							</span>
						</Tile>
					</div>
				</Section>
			) }

			{ null === inventory ? null : (
				<Section
					id="aggr-sales-inventory"
					heading={ t( 'inventoryHeading' ) }
					intro={ t( 'inventoryWindow' )
						.replace( '%1$s', inventory.window.from )
						.replace( '%2$s', inventory.window.to ) }
					link={
						<Go to={ payload.outlookUrl } icon="forecast">
							{ t( 'openOutlook' ) }
						</Go>
					}
				>
					<div className="aggr-sales__tiles">
						<Tile icon="forecast" label={ t( 'forecast' ) }>
							<span className="aggr-sales__count">
								{ inventory.totals.forecast.toLocaleString() }
							</span>
						</Tile>
						<Tile icon="booked" label={ t( 'booked' ) }>
							<span className="aggr-sales__count">
								{ inventory.totals.committed.toLocaleString() }
							</span>
						</Tile>
						<Tile
							icon="placements"
							label={ t( 'remaining' ) }
							caption={ t( 'unforecast' ) }
						>
							<span className="aggr-sales__count">
								{ inventory.totals.remaining.toLocaleString() }
							</span>
						</Tile>
						<Tile
							icon="warning"
							label={ t( 'oversold' ) }
							alarm={ inventory.totals.oversold > 0 }
						>
							<span className="aggr-sales__count">
								{ inventory.totals.oversold.toLocaleString() }
							</span>
						</Tile>
					</div>
				</Section>
			) }
		</div>
	);
};

const root = document.getElementById( 'aggr-sales-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-sales' );

	if ( raw ) {
		const payload: SalesPayload = JSON.parse( raw );

		setStrings( payload.i18n ?? {} );

		createRoot( root ).render( <Dashboard payload={ payload } /> );
	}
}
