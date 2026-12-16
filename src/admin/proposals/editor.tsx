/**
 * One proposal: its lines and note while it can be revised, the discount
 * approval, sending and withdrawing, and once accepted, the campaigns it
 * became and its insertion order.
 *
 * Every button is one request to a route that checks the capability, the
 * state and the terms hash this editor last read, so a stale screen is
 * refused rather than overwriting someone else's work.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	Card,
	CardBody,
	Notice,
	Spinner,
	TextControl,
	TextareaControl,
	__experimentalHStack as HStack,
	__experimentalHeading as Heading,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { errorMessage, t, useAction } from '../shared/save';
import { State } from '../shared/state';
import { exponentFor } from '../shared/money';
import { sameOriginUrl } from '../shared/navigate';
import {
	blankLine,
	isDirty,
	isRevisable,
	isSendable,
	isWithdrawable,
	toForm,
	toneOf,
	toWire,
	type Detail,
	type FormLine,
	type WireLine,
} from './proposal';
import { stateLabel, type Bootstrap } from './bootstrap';
import { LineEditor, LinesTable } from './lines';

/** One proposal. */
export function Editor( {
	id,
	data,
	onBack,
}: {
	id: number;
	data: Bootstrap;
	onBack: () => void;
} ): ReactElement {
	const [ detail, setDetail ] = useState< Detail | null >( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ lines, setLines ] = useState< FormLine[] >( [] );
	const [ note, setNote ] = useState( '' );
	const [ reason, setReason ] = useState( '' );
	const [ expiry, setExpiry ] = useState( String( data.defaultExpiry ) );
	const [ done, setDone ] = useState( '' );
	const { error, busy, run, clearError } = useAction< Detail >();

	const exponent = exponentFor(
		data.currencyExponents,
		detail?.version.currency ?? ''
	);

	const adopt = useCallback(
		( next: Detail ) => {
			const exp = exponentFor(
				data.currencyExponents,
				next.version.currency
			);

			setDetail( next );
			setLines(
				next.version.lines.map( ( line ) => toForm( line, exp ) )
			);
			setNote( next.version.note );
		},
		[ data.currencyExponents ]
	);

	useEffect( () => {
		let live = true;

		apiFetch< Detail >( { path: `${ data.restPath }/${ id }` } )
			.then( ( result ) => {
				if ( live ) {
					adopt( result );
				}
			} )
			.catch( ( reason: unknown ) => {
				if ( live ) {
					setLoadError( errorMessage( reason ) || t( 'loadFailed' ) );
				}
			} );

		return () => {
			live = false;
		};
	}, [ id, data.restPath, adopt ] );

	const saved = useMemo(
		() =>
			null === detail
				? { lines: [], note: '' }
				: {
						lines: detail.version.lines.map( ( line ) =>
							toForm( line, exponent )
						),
						note: detail.version.note,
				  },
		[ detail, exponent ]
	);

	if ( '' !== loadError ) {
		return (
			<VStack spacing={ 4 }>
				<Button variant="link" onClick={ onBack }>
					{ t( 'back' ) }
				</Button>
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			</VStack>
		);
	}

	if ( null === detail ) {
		return <Spinner />;
	}

	const state = detail.proposal.state;
	const editable = isRevisable( state );
	const dirty = editable && isDirty( { lines, note }, saved );
	const wire = lines.map( ( line ) =>
		toWire(
			line,
			data.packages.find( ( entry ) => entry.id === line.packageId ),
			exponentFor(
				data.currencyExponents,
				data.packages.find( ( entry ) => entry.id === line.packageId )
					?.currency ?? ''
			)
		)
	);
	const complete =
		lines.length > 0 && wire.every( ( line ) => null !== line );
	const discountBlocks =
		detail.needsDiscountApproval && ! detail.discountApproved;
	const expiryDays = Number( expiry );
	const expiryOk =
		Number.isInteger( expiryDays ) &&
		expiryDays >= data.minExpiry &&
		expiryDays <= data.maxExpiry;
	const organization =
		data.organizations.find( ( org ) => org.id === detail.proposal.org_id )
			?.name ?? `#${ detail.proposal.org_id }`;
	const orderUrl = sameOriginUrl(
		addQueryArgs( data.orderUrl, { insertion_order: id } )
	);
	const unconverted =
		'accepted' === state &&
		detail.version.lines.some( ( line ) => 0 === line.converted_at_ts );

	const act = async (
		path: string,
		method: 'POST' | 'PUT',
		body: Record< string, unknown >,
		message: string
	): Promise< void > => {
		setDone( '' );
		clearError();

		const result = await run( () =>
			apiFetch< Detail >( {
				path: `${ data.restPath }/${ id }${ path }`,
				method,
				data: body,
			} )
		);

		if ( null !== result ) {
			adopt( result );
			setDone( message );
		}
	};

	const terms = {
		version: detail.version.version,
		terms_hash: detail.version.terms_hash,
	};

	return (
		<VStack spacing={ 4 }>
			<HStack justify="flex-start">
				<Button variant="link" onClick={ onBack }>
					{ t( 'back' ) }
				</Button>
			</HStack>

			<HStack justify="space-between" wrap>
				<VStack spacing={ 1 }>
					<Heading level={ 2 } size={ 20 }>
						{ t( 'detailHeading' )
							.replace( '%1$d', String( id ) )
							.replace( '%2$s', organization ) }
					</Heading>
					<HStack justify="flex-start" spacing={ 2 }>
						<State tone={ toneOf( state ) }>
							{ stateLabel( state ) }
						</State>
						<Text variant="muted">
							{ t( 'versionLabel' ).replace(
								'%d',
								String( detail.version.version )
							) }
						</Text>
					</HStack>
				</VStack>
				{ 'accepted' === state && null !== orderUrl ? (
					<Button variant="secondary" href={ orderUrl }>
						{ t( 'insertionOrder' ) }
					</Button>
				) : null }
			</HStack>

			{ done ? (
				<Notice
					status="success"
					isDismissible
					onRemove={ () => setDone( '' ) }
				>
					{ done }
				</Notice>
			) : null }
			{ error ? (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) : null }

			{ '' === detail.proposal.request_note ? null : (
				<Notice status="info" isDismissible={ false }>
					<strong>{ t( 'askedFor' ) }</strong>{ ' ' }
					{ detail.proposal.request_note }
				</Notice>
			) }

			{ editable ? (
				<Card>
					<CardBody>
						<VStack spacing={ 4 }>
							{ detail.version.sent_at_ts > 0 ? (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ t( 'revisingSent' ) }
								</Notice>
							) : null }
							{ lines.map( ( line, index ) => (
								<LineEditor
									key={ index }
									index={ index }
									line={ line }
									data={ data }
									currency={ detail.version.currency }
									onChange={ ( next ) =>
										setLines( ( current ) =>
											current.map( ( entry, at ) =>
												at === index ? next : entry
											)
										)
									}
									onRemove={ () =>
										setLines( ( current ) =>
											current.filter(
												( _, at ) => at !== index
											)
										)
									}
								/>
							) ) }
							<HStack justify="flex-start">
								<Button
									variant="secondary"
									accessibleWhenDisabled
									disabled={ lines.length >= data.maxLines }
									onClick={ () =>
										setLines( ( current ) => [
											...current,
											blankLine(
												data.packages[ 0 ],
												exponentFor(
													data.currencyExponents,
													data.packages[ 0 ]
														?.currency ?? ''
												)
											),
										] )
									}
								>
									{ t( 'addLine' ) }
								</Button>
							</HStack>
							<TextareaControl
								label={ t( 'noteLabel' ) }
								help={ t( 'noteHelp' ) }
								value={ note }
								maxLength={ data.maxNote }
								onChange={ setNote }
								__nextHasNoMarginBottom
							/>
							<HStack justify="flex-end">
								<Button
									variant="primary"
									__next40pxDefaultSize
									accessibleWhenDisabled
									disabled={ busy || ! dirty || ! complete }
									onClick={ () =>
										void act(
											'/draft',
											'PUT',
											{
												...terms,
												lines: wire.filter(
													(
														line
													): line is WireLine =>
														null !== line
												),
												note,
											},
											t( 'saved' )
										)
									}
								>
									{ t( 'save' ) }
								</Button>
							</HStack>
						</VStack>
					</CardBody>
				</Card>
			) : (
				<>
					<LinesTable detail={ detail } data={ data } />
					{ '' === detail.version.note ? null : (
						<Text>{ detail.version.note }</Text>
					) }
				</>
			) }

			{ unconverted ? (
				<Notice status="warning" isDismissible={ false }>
					<VStack spacing={ 2 }>
						<span>{ t( 'retryIntro' ) }</span>
						<HStack justify="flex-start">
							<Button
								variant="secondary"
								accessibleWhenDisabled
								disabled={ busy }
								onClick={ () =>
									void act(
										'/convert',
										'POST',
										{},
										t( 'retried' )
									)
								}
							>
								{ t( 'retry' ) }
							</Button>
						</HStack>
					</VStack>
				</Notice>
			) : null }

			{ editable && detail.needsDiscountApproval && ! dirty ? (
				<Card>
					<CardBody>
						<VStack spacing={ 3 }>
							<Heading level={ 3 } size={ 15 }>
								{ t( 'discountHeading' ) }
							</Heading>
							{ detail.discountApproved ? (
								<Text>
									{ t( 'discountApproved' ).replace(
										'%s',
										detail.version.discount_reason
									) }
								</Text>
							) : (
								<Text>{ t( 'discountNeeded' ) }</Text>
							) }
							{ ! detail.discountApproved &&
							data.canApproveDiscount ? (
								<>
									<TextareaControl
										label={ t( 'discountReason' ) }
										value={ reason }
										maxLength={ data.maxReason }
										onChange={ setReason }
										__nextHasNoMarginBottom
									/>
									<HStack justify="flex-end">
										<Button
											variant="primary"
											__next40pxDefaultSize
											accessibleWhenDisabled
											disabled={
												busy || '' === reason.trim()
											}
											onClick={ () =>
												void act(
													'/discount-approval',
													'POST',
													{
														...terms,
														reason: reason.trim(),
													},
													t( 'discountDone' )
												)
											}
										>
											{ t( 'approveDiscount' ) }
										</Button>
									</HStack>
								</>
							) : null }
						</VStack>
					</CardBody>
				</Card>
			) : null }

			{ isSendable( state ) || isWithdrawable( state ) ? (
				<Card>
					<CardBody>
						<VStack spacing={ 3 }>
							{ isSendable( state ) ? (
								<>
									<Heading level={ 3 } size={ 15 }>
										{ t( 'sendHeading' ) }
									</Heading>
									{ dirty ? (
										<Text variant="muted">
											{ t( 'saveFirst' ) }
										</Text>
									) : null }
									{ ! dirty && discountBlocks ? (
										<Text variant="muted">
											{ t( 'approveFirst' ) }
										</Text>
									) : null }
									<HStack
										alignment="bottom"
										justify="flex-start"
										wrap
									>
										<TextControl
											type="number"
											label={ t( 'expiryLabel' ) }
											min={ data.minExpiry }
											max={ data.maxExpiry }
											value={ expiry }
											onChange={ setExpiry }
											__next40pxDefaultSize
											__nextHasNoMarginBottom
										/>
										<Button
											variant="primary"
											__next40pxDefaultSize
											accessibleWhenDisabled
											disabled={
												busy ||
												dirty ||
												discountBlocks ||
												! expiryOk ||
												0 ===
													detail.version.lines.length
											}
											onClick={ () =>
												void act(
													'/send',
													'POST',
													{
														...terms,
														expires_days:
															expiryDays,
													},
													t( 'sent' )
												)
											}
										>
											{ t( 'send' ) }
										</Button>
									</HStack>
								</>
							) : null }
							{ isWithdrawable( state ) ? (
								<HStack justify="flex-end">
									<Button
										variant="tertiary"
										isDestructive
										accessibleWhenDisabled
										disabled={ busy }
										onClick={ () => {
											if (
												window.confirm(
													t( 'withdrawConfirm' )
												)
											) {
												void act(
													'/withdraw',
													'POST',
													{},
													t( 'withdrawn' )
												);
											}
										} }
									>
										{ t( 'withdraw' ) }
									</Button>
								</HStack>
							) : null }
						</VStack>
					</CardBody>
				</Card>
			) : null }
		</VStack>
	);
}
