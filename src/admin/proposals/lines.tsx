/**
 * A proposal's lines: the editable form of a draft, and the read-only table
 * of a sent or accepted version with the campaigns it became.
 */

import type { ReactElement } from 'react';
import {
	Button,
	SelectControl,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
} from '@wordpress/components';
import { t } from '../shared/save';
import { State } from '../shared/state';
import { exponentFor, money } from '../shared/money';
import { sameOriginUrl } from '../shared/navigate';
import {
	blankLine,
	GOAL_TYPES,
	toWire,
	type Detail,
	type FormLine,
} from './proposal';
import { GOAL_LABELS, type Bootstrap } from './bootstrap';

/** One editable line. */
export function LineEditor( {
	index,
	line,
	data,
	currency,
	onChange,
	onRemove,
}: {
	index: number;
	line: FormLine;
	data: Bootstrap;
	currency: string;
	onChange: ( next: FormLine ) => void;
	onRemove: () => void;
} ): ReactElement {
	const pkg = data.packages.find( ( entry ) => entry.id === line.packageId );
	const exponent = exponentFor(
		data.currencyExponents,
		pkg?.currency ?? currency
	);
	const wire = toWire( line, pkg, exponent );
	const belowList =
		null !== wire && undefined !== pkg && wire.price_minor < pkg.priceMinor;

	return (
		<fieldset className="aggr-proposal-line">
			<legend>
				{ t( 'lineLegend' ).replace( '%d', String( index + 1 ) ) }
			</legend>
			<div className="aggr-proposal-line__grid">
				<SelectControl
					label={ t( 'package' ) }
					value={ String( line.packageId ) }
					options={ [
						{ value: '0', label: t( 'choosePackage' ) },
						...data.packages.map( ( entry ) => ( {
							value: String( entry.id ),
							label: entry.name,
						} ) ),
					] }
					onChange={ ( value ) => {
						const next = data.packages.find(
							( entry ) => entry.id === Number( value )
						);

						// A new package starts at its own list price.
						onChange( {
							...line,
							packageId: Number( value ),
							price: next
								? blankLine(
										next,
										exponentFor(
											data.currencyExponents,
											next.currency
										)
								  ).price
								: line.price,
						} );
					} }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextControl
					type="date"
					label={ t( 'startDate' ) }
					value={ line.startDate }
					onChange={ ( value ) =>
						onChange( { ...line, startDate: value } )
					}
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ pkg && 0 === pkg.days ? (
					<TextControl
						type="date"
						label={ t( 'endDate' ) }
						value={ line.endDate }
						onChange={ ( value ) =>
							onChange( { ...line, endDate: value } )
						}
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) : (
					<Text className="aggr-proposal-line__runs">
						{ pkg
							? t( 'runsDays' ).replace(
									'%d',
									String( pkg.days )
							  )
							: '' }
					</Text>
				) }
				<TextControl
					label={ t( 'price' ).replace(
						'%s',
						pkg?.currency ?? currency
					) }
					inputMode="decimal"
					value={ line.price }
					help={
						pkg
							? t( 'listPrice' ).replace(
									'%s',
									money(
										pkg.priceMinor,
										pkg.currency,
										exponent
									)
							  )
							: undefined
					}
					onChange={ ( value ) =>
						onChange( { ...line, price: value } )
					}
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ t( 'goal' ) }
					value={ line.goalType }
					options={ GOAL_TYPES.map(
						( type ): { value: string; label: string } => ( {
							value: type,
							label: t( GOAL_LABELS[ type ] ?? '' ),
						} )
					) }
					onChange={ ( value ) =>
						onChange( {
							...line,
							goalType: value,
							goalAmount: '' === value ? '' : line.goalAmount,
						} )
					}
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ '' === line.goalType ? null : (
					<TextControl
						label={ t( 'goalAmount' ) }
						inputMode="numeric"
						value={ line.goalAmount }
						onChange={ ( value ) =>
							onChange( { ...line, goalAmount: value } )
						}
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
			</div>
			<HStack justify="space-between" wrap>
				<span>
					{ belowList ? (
						<State tone="attention">{ t( 'belowList' ) }</State>
					) : null }
					{ null === wire ? (
						<Text variant="muted">{ t( 'lineIncomplete' ) }</Text>
					) : null }
				</span>
				<Button variant="tertiary" isDestructive onClick={ onRemove }>
					{ t( 'removeLine' ) }
				</Button>
			</HStack>
		</fieldset>
	);
}

/** The lines as sent: read-only, with the campaigns an accepted offer became. */
export function LinesTable( {
	detail,
	data,
}: {
	detail: Detail;
	data: Bootstrap;
} ): ReactElement {
	const accepted = 'accepted' === detail.proposal.state;
	const exponent = exponentFor(
		data.currencyExponents,
		detail.version.currency
	);

	return (
		<table className="widefat striped aggr-proposal-table">
			<thead>
				<tr>
					<th scope="col">{ t( 'package' ) }</th>
					<th scope="col">{ t( 'runs' ) }</th>
					<th scope="col">{ t( 'goal' ) }</th>
					<th scope="col">{ t( 'agreedPrice' ) }</th>
					{ accepted ? (
						<th scope="col">{ t( 'campaign' ) }</th>
					) : null }
				</tr>
			</thead>
			<tbody>
				{ detail.version.lines.map( ( line ) => {
					const pkg = data.packages.find(
						( entry ) => entry.id === line.package_id
					);
					const campaign = sameOriginUrl( line.campaign_url );

					return (
						<tr key={ line.line_no }>
							<td>{ pkg?.name ?? `#${ line.package_id }` }</td>
							<td>{ `${ line.start_date } – ${ line.end_date }` }</td>
							<td>
								{ '' === line.goal_type
									? t( 'goalPackage' )
									: `${ line.goal_amount.toLocaleString() } ${ t(
											GOAL_LABELS[ line.goal_type ] ?? ''
									  ) }` }
							</td>
							<td>
								{ money(
									line.price_minor,
									detail.version.currency,
									exponent
								) }
							</td>
							{ accepted ? (
								<td>
									{ line.converted_at_ts > 0 &&
									null !== campaign ? (
										<a href={ campaign }>
											{ t( 'openCampaign' ) }
										</a>
									) : null }
									{ line.converted_at_ts > 0 &&
									null === campaign ? (
										<Text variant="muted">
											{ t( 'campaignGone' ) }
										</Text>
									) : null }
									{ 0 === line.converted_at_ts ? (
										<State tone="danger">
											{ '' === line.conversion_error
												? t( 'notConverted' )
												: t(
														'notConvertedBecause'
												  ).replace(
														'%s',
														line.conversion_error
												  ) }
										</State>
									) : null }
								</td>
							) : null }
						</tr>
					);
				} ) }
			</tbody>
			<tfoot>
				<tr>
					<th scope="row" colSpan={ 3 }>
						{ t( 'total' ) }
					</th>
					<td>
						{ money(
							detail.version.total_minor,
							detail.version.currency,
							exponent
						) }
					</td>
					{ accepted ? <td /> : null }
				</tr>
			</tfoot>
		</table>
	);
}
