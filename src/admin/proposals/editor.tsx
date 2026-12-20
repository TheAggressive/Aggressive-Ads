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
import { errorMessage, t, useAction, useLeaveWarning } from '../shared/save';
import { State } from '../shared/state';
import { exponentFor, money } from '../shared/money';
import { sameOriginUrl } from '../shared/navigate';
import {
	isDirty,
	isDiscounted,
	isResendable,
	isRevisable,
	isWithdrawable,
	nextLine,
	offerTotal,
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

	/** A line on the first package, over the dates of the one before it. */
	const addedTo = useCallback(
		( current: FormLine[] ): FormLine[] => {
			const pkg = data.packages[ 0 ];

			return [
				...current,
				nextLine(
					current[ current.length - 1 ],
					pkg,
					exponentFor( data.currencyExponents, pkg?.currency ?? '' )
				),
			];
		},
		[ data.packages, data.currencyExponents ]
	);

	/**
	 * The form as it opens. An offer always needs a line, so one nobody has
	 * written yet opens with the first one ready rather than an empty card.
	 */
	const opened = useCallback(
		( from: Detail ): { lines: FormLine[]; note: string } => {
			const exp = exponentFor(
				data.currencyExponents,
				from.version.currency
			);

			return {
				lines:
					0 === from.version.lines.length
						? addedTo( [] )
						: from.version.lines.map( ( line ) =>
								toForm( line, exp )
						  ),
				note: from.version.note,
			};
		},
		[ data.currencyExponents, addedTo ]
	);

	const adopt = useCallback(
		( next: Detail ) => {
			const form = opened( next );

			setDetail( next );
			setLines( form.lines );
			setNote( form.note );
		},
		[ opened ]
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
		() => ( null === detail ? { lines: [], note: '' } : opened( detail ) ),
		[ detail, opened ]
	);
	const dirty =
		null !== detail &&
		isRevisable( detail.proposal.state ) &&
		isDirty( { lines, note }, saved );

	useLeaveWarning( dirty );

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
	const total = offerTotal( wire, data.packages );
	const lapsed = 'expired' === state;

	// Saving comes first when there is something to save, or when the version
	// on file is closed: an offer that ran out is sent again as a new one.
	const saveFirst = dirty || lapsed;
	const discountBlocks = saveFirst
		? isDiscounted( wire, data.packages )
		: detail.needsDiscountApproval && ! detail.discountApproved;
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

	const termsOf = (
		from: Detail
	): { version: number; terms_hash: string } => ( {
		version: from.version.version,
		terms_hash: from.version.terms_hash,
	} );
	const terms = termsOf( detail );
	const draft = {
		...terms,
		lines: wire.filter( ( line ): line is WireLine => null !== line ),
		note,
	};
	// Changing a sent offer makes a new one, so sending is offered with it.
	const offersSending = editable && ( dirty || isResendable( state ) );
	const label = dirty ? 'saveAndSend' : 'send';
	const sendLabel = t( lapsed && ! dirty ? 'sendAgain' : label );
	// An offer that ran out can be saved unchanged when its discount needs
	// approving again, which only a saved draft can be.
	const canSave =
		! busy && complete && ( dirty || ( lapsed && discountBlocks ) );
	const canSend =
		! busy &&
		! discountBlocks &&
		expiryOk &&
		( saveFirst ? complete : detail.version.lines.length > 0 );

	/**
	 * Sends what is on screen, saving it first when it is not on file.
	 *
	 * Two requests, each checked by the server, the second with the version
	 * and terms the first one answered with. What was saved is adopted before
	 * it is sent, so a send that is refused leaves a saved draft on screen and
	 * not an editor whose next save is refused as out of date.
	 */
	const send = async (): Promise< void > => {
		setDone( '' );
		clearError();

		const result = await run( async () => {
			let from = detail;

			if ( saveFirst ) {
				from = await apiFetch< Detail >( {
					path: `${ data.restPath }/${ id }/draft`,
					method: 'PUT',
					data: draft,
				} );
				adopt( from );
			}

			return apiFetch< Detail >( {
				path: `${ data.restPath }/${ id }/send`,
				method: 'POST',
				data: { ...termsOf( from ), expires_days: expiryDays },
			} );
		} );

		if ( null !== result ) {
			adopt( result );
			setDone( t( 'sent' ) );
		}
	};

	const leave = (): void => {
		if ( ! dirty || window.confirm( t( 'leaveConfirm' ) ) ) {
			onBack();
		}
	};

	return (
		<VStack spacing={ 4 }>
			<HStack justify="flex-start">
				<Button variant="link" onClick={ leave }>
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
						<form
							noValidate
							onSubmit={ ( event ) => {
								event.preventDefault();

								if ( canSave ) {
									void act(
										'/draft',
										'PUT',
										draft,
										t( 'saved' )
									);
								}
							} }
						>
							<VStack spacing={ 4 }>
								{ detail.version.sent_at_ts > 0 && ! lapsed ? (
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
								<HStack justify="space-between" wrap>
									<Button
										variant="secondary"
										accessibleWhenDisabled
										disabled={
											lines.length >= data.maxLines
										}
										onClick={ () => setLines( addedTo ) }
									>
										{ t( 'addLine' ) }
									</Button>
									{ null === total ? null : (
										<Text weight={ 600 }>
											{ t( 'totalSoFar' ).replace(
												'%s',
												money(
													total.minor,
													total.currency,
													exponentFor(
														data.currencyExponents,
														total.currency
													)
												)
											) }
										</Text>
									) }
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
										type="submit"
										variant="secondary"
										__next40pxDefaultSize
										accessibleWhenDisabled
										disabled={ ! canSave }
									>
										{ t( 'save' ) }
									</Button>
								</HStack>
							</VStack>
						</form>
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

			{ offersSending || isWithdrawable( state ) ? (
				<Card>
					<CardBody>
						<VStack spacing={ 3 }>
							{ offersSending ? (
								<>
									<Heading level={ 3 } size={ 15 }>
										{ t( 'sendHeading' ) }
									</Heading>
									{ lapsed && ! dirty ? (
										<Text>{ t( 'lapsed' ) }</Text>
									) : null }
									{ discountBlocks ? (
										<Text variant="muted">
											{ t(
												saveFirst
													? 'saveForApproval'
													: 'approveFirst'
											) }
										</Text>
									) : null }
									<form
										noValidate
										onSubmit={ ( event ) => {
											event.preventDefault();

											if ( canSend ) {
												void send();
											}
										} }
									>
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
												type="submit"
												variant="primary"
												__next40pxDefaultSize
												accessibleWhenDisabled
												disabled={ ! canSend }
											>
												{ sendLabel }
											</Button>
										</HStack>
									</form>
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
