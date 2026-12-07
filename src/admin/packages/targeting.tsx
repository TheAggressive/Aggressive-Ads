/**
 * Who a package's campaigns are shown to, as conditions.
 *
 * The rule tree, and the reading and writing of it, are the review screen's:
 * `../shared/policy`. A line item's targeting and a package's preset of it are
 * the same `Targeting_Rules` tree, so they are read the same way and a rule the
 * rows cannot show stays as JSON text on both screens.
 *
 * The controls are this screen's own. Review draws its delivery editor in the
 * plugin's design system; this dialog is built from `@wordpress/components`,
 * and a row of native selects in it would be the half-and-half form both
 * screens avoid. What is shared is everything that decides what is stored.
 */

import type { ReactElement } from 'react';
import {
	Button,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';

import { t } from '../shared/save';
import {
	isPositive,
	operatorFor,
	operatorForDimension,
	type Dimension,
	type FieldView,
	type TargetingRow,
} from '../shared/policy';

/** A fact matched as a list: a page has many categories, one page type. */
function listFact( dimension: Dimension ): boolean {
	return 'categories' === dimension || 'terms' === dimension;
}

export function TargetingDefaults( {
	view,
	problem,
	onChange,
}: {
	view: FieldView< TargetingRow[] >;
	problem: string;
	onChange: ( next: FieldView< TargetingRow[] > ) => void;
} ): ReactElement {
	if ( 'raw' === view.mode ) {
		return (
			<TextareaControl
				label={ t( 'targetingRules' ) }
				help={ t( 'policyRaw' ) }
				rows={ 6 }
				value={ view.text }
				onChange={ ( text: string ) =>
					onChange( { mode: 'raw', text } )
				}
				__nextHasNoMarginBottom
			/>
		);
	}

	const rows = view.value;
	const setRow = ( index: number, next: TargetingRow ): void =>
		onChange( {
			mode: 'form',
			value: rows.map( ( row, i ) => ( i === index ? next : row ) ),
		} );

	return (
		<fieldset className="aggr-package-targeting">
			<legend>{ t( 'targetingRules' ) }</legend>
			{ rows.map( ( row, index ) => (
				// Each row is one condition: a fact, a match, a value.
				<div className="aggr-package-targeting__row" key={ index }>
					<SelectControl
						label={ t( 'targetingRules' ) }
						hideLabelFromVision
						value={ row.dimension }
						options={ [
							{
								label: t( 'dimensionPageType' ),
								value: 'post_type',
							},
							{
								label: t( 'dimensionCategory' ),
								value: 'categories',
							},
							{ label: t( 'dimensionTerm' ), value: 'terms' },
							{ label: t( 'dimensionSize' ), value: 'size' },
						] }
						onChange={ ( next: string ) => {
							const dimension = next as Dimension;

							setRow( index, {
								...row,
								dimension,
								operator: operatorForDimension(
									dimension,
									row.operator
								),
							} );
						} }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<SelectControl
						label={ t( 'matchIs' ) }
						hideLabelFromVision
						value={ isPositive( row.operator ) ? 'yes' : 'no' }
						options={ [
							{
								label: listFact( row.dimension )
									? t( 'matchIncludes' )
									: t( 'matchIs' ),
								value: 'yes',
							},
							{
								label: listFact( row.dimension )
									? t( 'matchExcludes' )
									: t( 'matchIsNot' ),
								value: 'no',
							},
						] }
						onChange={ ( next: string ) =>
							setRow( index, {
								...row,
								operator: operatorFor(
									row.dimension,
									'yes' === next
								),
							} )
						}
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ t( 'targetingHelp' ) }
						hideLabelFromVision
						value={ row.value }
						onChange={ ( value: string ) =>
							setRow( index, { ...row, value } )
						}
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						onClick={ () =>
							onChange( {
								mode: 'form',
								value: rows.filter( ( _, i ) => i !== index ),
							} )
						}
					>
						{ t( 'targetingRemove' ) }
					</Button>
				</div>
			) ) }
			<Button
				variant="secondary"
				__next40pxDefaultSize
				onClick={ () =>
					onChange( {
						mode: 'form',
						value: [
							...rows,
							{
								dimension: 'post_type',
								operator: 'eq',
								value: '',
							},
						],
					} )
				}
			>
				{ t( 'targetingAdd' ) }
			</Button>
			<p className="aggr-package-terms__help">{ t( 'targetingHelp' ) }</p>
			{ '' !== problem ? (
				<p className="aggr-package-targeting__problem" role="alert">
					{ t( problem ) }
				</p>
			) : null }
		</fieldset>
	);
}
