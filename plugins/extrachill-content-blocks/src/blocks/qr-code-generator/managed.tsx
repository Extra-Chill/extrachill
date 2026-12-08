/**
 * WordPress dependencies
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * External dependencies
 */
import {
	ActionRow,
	DataTable,
	FieldGroup,
	InlineStatus,
	Panel,
	PanelHeader,
} from '@extrachill/components';

export interface Team {
	type: string;
	id: number;
	name: string;
}
export interface TeamUsage {
	team_type: string;
	team_id: number;
	quota: number;
	used: number;
	unlimited: boolean;
	/** Added by a sibling backend change; absent means "not allowed". */
	custom_slugs?: boolean;
	/** Optional art-photo gate; absent means the backend does not gate art. */
	art_photos?: boolean;
}
export interface ManagedArt {
	image: number | string;
	dot?: number | null;
	strength?: number | null;
}
export interface ManagedCode extends Record< string, unknown > {
	id: number;
	label: string;
	destination: string;
	short_url: string;
	team_type: string;
	team_id: number;
	scans: number;
	code?: string;
	logo?: number | string | null;
	art?: ManagedArt | null;
	qr_input?: { url?: string } & Record< string, unknown >;
	qr_scans?: number;
	link_clicks?: number;
}

export type QrVariant = 'plain' | 'logo' | 'art';

/** Server error codes rendered inline beside the custom slug field. */
export const SLUG_ERRORS = [
	'qr_invalid_slug',
	'qr_slug_taken',
	'qr_custom_slug_supporters',
];

export function validDestination( value: string ) {
	try {
		return [ 'http:', 'https:' ].includes( new URL( value ).protocol );
	} catch {
		return false;
	}
}

function ability< T >(
	operation: string,
	input: Record< string, unknown > = {}
) {
	return apiFetch< T >( {
		path: `/wp-abilities/v1/abilities/extrachill/${ operation }-managed-qr-code/run`,
		method: 'POST',
		data: { input },
	} );
}

/**
 * The record's QR URL, verbatim. `qr_input.url` may carry attribution such as
 * `?src=qr`, so it is never rebuilt from `short_url` unless it is missing.
 *
 * @param code Short link record.
 */
export function qrUrl( code: ManagedCode ) {
	return code.qr_input?.url ?? code.short_url;
}

/**
 * Build the extrachill/generate-qr-code input for one download variant.
 *
 * @param code    Short link record.
 * @param variant Plain, logo, or art.
 */
export function qrVariantInput(
	code: ManagedCode,
	variant: QrVariant
): Record< string, unknown > {
	const url = qrUrl( code );
	if ( 'logo' === variant ) {
		return { url, logo: code.logo ?? 'default' };
	}
	if ( 'art' === variant && code.art?.image ) {
		const input: Record< string, unknown > = {
			url,
			style: 'art',
			image: code.art.image,
		};
		if ( typeof code.art.dot === 'number' ) {
			input.dot = code.art.dot;
		}
		if ( typeof code.art.strength === 'number' ) {
			input.strength = code.art.strength;
		}
		return input;
	}
	return { url };
}

/**
 * Generation is a read-only ability, so core requires GET with the input in
 * the query string (bracket notation, parsed by PHP into an array).
 *
 * @param input Ability input.
 */
function generateQr( input: Record< string, unknown > ) {
	const query = Object.entries( input )
		.map(
			( [ key, value ] ) =>
				`input%5B${ encodeURIComponent( key ) }%5D=${ encodeURIComponent(
					String( value )
				) }`
		)
		.join( '&' );
	return apiFetch< { image?: string; mime_type?: string } >( {
		path: `/wp-abilities/v1/abilities/extrachill/generate-qr-code/run?${ query }`,
		method: 'GET',
	} );
}

/**
 * File slug for downloads, from the immutable code.
 *
 * @param code Short link record.
 */
export function codeSlug( code: ManagedCode ) {
	return (
		code.code ??
		code.short_url.replace( /\/+$/, '' ).split( '/' ).pop() ??
		'short-link'
	);
}

export function ManagedCodes( {
	teams,
	supporterUrl = '',
	openInitially = false,
}: {
	teams: Team[];
	supporterUrl?: string;
	openInitially?: boolean;
} ) {
	const [ usage, setUsage ] = useState< TeamUsage[] >( [] );
	const [ open, setOpen ] = useState( openInitially );
	const [ items, setItems ] = useState< ManagedCode[] >( [] );
	const [ loaded, setLoaded ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const [ editing, setEditing ] = useState< ManagedCode | null >( null );
	const [ teamKey, setTeamKey ] = useState(
		`${ teams[ 0 ].type }:${ teams[ 0 ].id }`
	);
	const [ label, setLabel ] = useState( '' );
	const [ destination, setDestination ] = useState( '' );
	const [ pendingDelete, setPendingDelete ] = useState< ManagedCode | null >(
		null
	);
	const [ image, setImage ] = useState< {
		href: string;
		filename: string;
	} | null >( null );
	const [ slug, setSlug ] = useState( '' );
	const [ slugError, setSlugError ] = useState( '' );
	const [ artImage, setArtImage ] = useState( '' );
	const [ artMode, setArtMode ] = useState( false );
	const lock = useRef( false );
	const id = useRef(
		`ec-managed-qr-${ Math.random().toString( 36 ).slice( 2 ) }`
	).current;

	function teamUsage( team: Team | { type: string; id: number } ) {
		return usage.find(
			( item ) => item.team_type === team.type && item.team_id === team.id
		);
	}

	function atCap( team: Team, count: number ) {
		const found = teamUsage( team );
		return !! found && ! found.unlimited && count >= found.quota;
	}

	function artAllowed( code: ManagedCode ) {
		const found = teamUsage( { type: code.team_type, id: code.team_id } );
		return found?.art_photos ?? true;
	}

	function quotaLabel( team: Team, count: number ) {
		const found = teamUsage( team );
		if ( ! found ) {
			return '';
		}
		if ( found.unlimited ) {
			return __(
				'Unlimited short links: thanks for supporting Extra Chill.',
				'extrachill-content-blocks'
			);
		}
		return sprintf(
			/* translators: 1: short links used, 2: free short link limit. */
			__(
				'%1$d of %2$d free short links used',
				'extrachill-content-blocks'
			),
			count,
			found.quota
		);
	}

	function statsLabel( code: ManagedCode ) {
		const qrScans = code.qr_scans ?? undefined;
		const linkClicks = code.link_clicks ?? undefined;
		if ( typeof qrScans === 'number' || typeof linkClicks === 'number' ) {
			return sprintf(
				/* translators: 1: QR scans, 2: link clicks. */
				__(
					'%1$d QR scans, %2$d link clicks',
					'extrachill-content-blocks'
				),
				qrScans ?? 0,
				linkClicks ?? 0
			);
		}
		return sprintf(
			/* translators: %d: number of recorded visits. */
			__( 'Scanned %d times', 'extrachill-content-blocks' ),
			code.scans ?? 0
		);
	}

	function resetForm() {
		setEditing( null );
		setLabel( '' );
		setDestination( '' );
		setSlug( '' );
		setSlugError( '' );
		setArtImage( '' );
		setArtMode( false );
	}

	function startEditing( code: ManagedCode, withArt = false ) {
		setEditing( code );
		setLabel( code.label );
		setDestination( code.destination );
		setArtImage( code.art?.image ? String( code.art.image ) : '' );
		setArtMode( withArt || !! code.art?.image );
		setSlugError( '' );
	}

	async function run( action: () => Promise< void > ) {
		if ( lock.current ) {
			return;
		}
		lock.current = true;
		setBusy( true );
		setError( '' );
		setStatus( '' );
		try {
			await action();
		} catch ( failure ) {
			setError(
				( failure as { message?: string } )?.message ||
					__(
						'Could not manage short links. Please try again.',
						'extrachill-content-blocks'
					)
			);
		} finally {
			lock.current = false;
			setBusy( false );
		}
	}

	async function load() {
		await run( async () => {
			const result = await ability< {
				items: ManagedCode[];
				teams?: TeamUsage[];
			} >( 'list' );
			setItems( result.items );
			setUsage( result.teams ?? [] );
			setLoaded( true );
		} );
	}

	useEffect( () => {
		if ( open && ! loaded ) {
			void load();
		}
		// Loading is triggered on opening; failed requests can be retried explicitly.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const createTeam = teams.find(
		( item ) => `${ item.type }:${ item.id }` === teamKey
	)!;
	const slugsAllowed = teamUsage( createTeam )?.custom_slugs === true;

	async function prepare( code: ManagedCode, variant: QrVariant ) {
		await run( async () => {
			setImage( null );
			const result = await generateQr( qrVariantInput( code, variant ) );
			if ( ! result?.image ) {
				throw new Error(
					__(
						'QR generation returned an invalid image.',
						'extrachill-content-blocks'
					)
				);
			}
			const suffix = 'plain' === variant ? '' : `-${ variant }`;
			setImage( {
				href: `data:image/png;base64,${ result.image }`,
				filename: `${ codeSlug( code ) }${ suffix }.png`,
			} );
		} );
	}

	async function save( event: React.FormEvent ) {
		event.preventDefault();
		if ( ! validDestination( destination.trim() ) ) {
			setError(
				__(
					'Please enter a valid HTTP or HTTPS URL.',
					'extrachill-content-blocks'
				)
			);
			return;
		}
		await run( async () => {
			setSlugError( '' );
			const input: Record< string, unknown > = {
				label: label.trim(),
				destination: destination.trim(),
			};
			if ( editing && artMode ) {
				input.art_image = artImage.trim();
			}
			if ( ! editing && slugsAllowed && slug.trim() ) {
				input.slug = slug.trim();
			}
			let result: ManagedCode;
			try {
				result = await ability< ManagedCode >(
					editing ? 'update' : 'create',
					editing
						? { ...input, id: editing.id }
						: {
								...input,
								team_type: createTeam.type,
								team_id: createTeam.id,
							}
				);
			} catch ( failure ) {
				const { code, message } = failure as {
					code?: string;
					message?: string;
				};
				if ( code && SLUG_ERRORS.includes( code ) ) {
					setSlugError(
						message ||
							__(
								'That short link is not available.',
								'extrachill-content-blocks'
							)
					);
					return;
				}
				throw failure;
			}
			setItems(
				editing
					? items.map( ( item ) =>
							item.id === result.id ? result : item
						)
					: [ ...items, result ]
			);
			resetForm();
			setStatus( __( 'Short link saved.', 'extrachill-content-blocks' ) );
		} );
	}

	return (
		<Panel>
			<PanelHeader
				title={ __( 'Short Links', 'extrachill-content-blocks' ) }
				description={ __(
					'Editable extrachill.link short links with QR codes. Change the destination any time, even after printing.',
					'extrachill-content-blocks'
				) }
				actions={
					<button
						type="button"
						className="button-secondary"
						aria-expanded={ open }
						onClick={ () => setOpen( ! open ) }
					>
						{ open
							? __( 'Close', 'extrachill-content-blocks' )
							: __( 'Open', 'extrachill-content-blocks' ) }
					</button>
				}
			/>
			{ open && (
				<div aria-busy={ busy }>
					{ error && (
						<div role="alert">
							<InlineStatus tone="error">{ error }</InlineStatus>
						</div>
					) }
					<div aria-live="polite">
						{ status && (
							<InlineStatus tone="success">
								{ status }
							</InlineStatus>
						) }
					</div>
					{ ! loaded && (
						<button
							type="button"
							className="button-secondary"
							disabled={ busy }
							onClick={ load }
						>
							{ __(
								'Load short links',
								'extrachill-content-blocks'
							) }
						</button>
					) }
					{ loaded && (
						<>
							{ teams.map( ( team ) => {
								const codes = items.filter(
									( item ) =>
										item.team_type === team.type &&
										item.team_id === team.id
								);
								return (
									<Panel
										key={ `${ team.type }:${ team.id }` }
									>
										<PanelHeader
											title={ team.name }
											description={ quotaLabel(
												team,
												codes.length
											) }
										/>
										{ atCap( team, codes.length ) &&
											supporterUrl && (
												<InlineStatus tone="info">
													{ __(
														'Supporters get unlimited short links and no ads.',
														'extrachill-content-blocks'
													) }{ ' ' }
													<a href={ supporterUrl }>
														{ __(
															'Become a supporter',
															'extrachill-content-blocks'
														) }
													</a>
												</InlineStatus>
											) }
										<DataTable< ManagedCode >
											data={ codes }
											emptyMessage={ __(
												'No short links yet.',
												'extrachill-content-blocks'
											) }
											columns={ [
												{
													key: 'label',
													label: __(
														'Name',
														'extrachill-content-blocks'
													),
												},
												{
													key: 'short_url',
													label: __(
														'Short link',
														'extrachill-content-blocks'
													),
													render: ( value, code ) => (
														<>
															<a
																href={ String(
																	value
																) }
															>
																{ String(
																	value
																) }
															</a>{ ' ' }
															<button
																type="button"
																className="button-tertiary button-small"
																disabled={
																	busy
																}
																onClick={ () =>
																	run(
																		async () => {
																			await navigator.clipboard.writeText(
																				code.short_url
																			);
																			setStatus(
																				__(
																					'Short link copied.',
																					'extrachill-content-blocks'
																				)
																			);
																		}
																	)
																}
															>
																{ __(
																	'Copy',
																	'extrachill-content-blocks'
																) }
															</button>
														</>
													),
												},
												{
													key: 'destination',
													label: __(
														'Destination',
														'extrachill-content-blocks'
													),
													render: ( value ) => (
														<a
															href={ String(
																value
															) }
															rel="noopener noreferrer"
														>
															{ String( value ) }
														</a>
													),
												},
												{
													key: 'scans',
													label: __(
														'Stats (last 90 days)',
														'extrachill-content-blocks'
													),
													render: ( _value, code ) =>
														statsLabel( code ),
												},
												{
													key: 'actions',
													label: __(
														'Actions',
														'extrachill-content-blocks'
													),
													render: (
														_value,
														code
													) => (
														<ActionRow>
															<button
																type="button"
																className="button-secondary button-small"
																disabled={
																	busy
																}
																onClick={ () =>
																	startEditing(
																		code
																	)
																}
															>
																{ __(
																	'Edit / rename',
																	'extrachill-content-blocks'
																) }
															</button>
															<button
																type="button"
																className="button-tertiary button-small"
																disabled={
																	busy
																}
																onClick={ () =>
																	prepare(
																		code,
																		'plain'
																	)
																}
															>
																{ __(
																	'Plain QR',
																	'extrachill-content-blocks'
																) }
															</button>
															<button
																type="button"
																className="button-tertiary button-small"
																disabled={
																	busy
																}
																onClick={ () =>
																	prepare(
																		code,
																		'logo'
																	)
																}
															>
																{ __(
																	'Logo QR',
																	'extrachill-content-blocks'
																) }
															</button>
															{ code.art
																?.image ? (
																<button
																	type="button"
																	className="button-tertiary button-small"
																	disabled={
																		busy
																	}
																	onClick={ () =>
																		prepare(
																			code,
																			'art'
																		)
																	}
																>
																	{ __(
																		'Art QR',
																		'extrachill-content-blocks'
																	) }
																</button>
															) : (
																artAllowed(
																	code
																) && (
																	<button
																		type="button"
																		className="button-tertiary button-small"
																		disabled={
																			busy
																		}
																		onClick={ () =>
																			startEditing(
																				code,
																				true
																			)
																		}
																	>
																		{ __(
																			'Add an art photo',
																			'extrachill-content-blocks'
																		) }
																	</button>
																)
															) }
															<button
																type="button"
																className="button-tertiary button-small"
																disabled={
																	busy
																}
																onClick={ () =>
																	setPendingDelete(
																		code
																	)
																}
															>
																{ __(
																	'Delete',
																	'extrachill-content-blocks'
																) }
															</button>
														</ActionRow>
													),
												},
											] }
										/>
									</Panel>
								);
							} ) }
							{ image && (
								<a
									className="button-secondary"
									href={ image.href }
									download={ image.filename }
								>
									{ sprintf(
										/* translators: %s: PNG file name. */
										__(
											'Download %s',
											'extrachill-content-blocks'
										),
										image.filename
									) }
								</a>
							) }
							{ pendingDelete && (
								<Panel>
									<InlineStatus tone="warning">
										{ __(
											'Delete this short link? Printed QR codes will no longer reach your destination.',
											'extrachill-content-blocks'
										) }
									</InlineStatus>
									<ActionRow>
										<button
											type="button"
											className="button-secondary"
											disabled={ busy }
											onClick={ () =>
												run( async () => {
													await ability( 'delete', {
														id: pendingDelete.id,
													} );
													setItems(
														items.filter(
															( item ) =>
																item.id !==
																pendingDelete.id
														)
													);
													if (
														editing?.id ===
														pendingDelete.id
													) {
														resetForm();
													}
													setPendingDelete( null );
												} )
											}
										>
											{ __(
												'Confirm delete',
												'extrachill-content-blocks'
											) }
										</button>
										<button
											type="button"
											className="button-secondary"
											disabled={ busy }
											onClick={ () =>
												setPendingDelete( null )
											}
										>
											{ __(
												'Cancel',
												'extrachill-content-blocks'
											) }
										</button>
									</ActionRow>
								</Panel>
							) }
							<form onSubmit={ save }>
								<fieldset disabled={ busy }>
									<legend>
										{ editing
											? __(
													'Edit short link',
													'extrachill-content-blocks'
												)
											: __(
													'Create short link',
													'extrachill-content-blocks'
												) }
									</legend>
									{ ! editing && (
										<FieldGroup
											label={ __(
												'Team',
												'extrachill-content-blocks'
											) }
											htmlFor={ `${ id }-team` }
										>
											<select
												id={ `${ id }-team` }
												value={ teamKey }
												onChange={ ( event ) =>
													setTeamKey(
														event.target.value
													)
												}
											>
												{ teams.map( ( team ) => (
													<option
														key={ `${ team.type }:${ team.id }` }
														value={ `${ team.type }:${ team.id }` }
													>
														{ team.name }
													</option>
												) ) }
											</select>
										</FieldGroup>
									) }
									<FieldGroup
										label={ __(
											'Name',
											'extrachill-content-blocks'
										) }
										htmlFor={ `${ id }-name` }
									>
										<input
											id={ `${ id }-name` }
											value={ label }
											maxLength={ 200 }
											required
											onChange={ ( event ) =>
												setLabel( event.target.value )
											}
										/>
									</FieldGroup>
									<FieldGroup
										label={ __(
											'Destination',
											'extrachill-content-blocks'
										) }
										htmlFor={ `${ id }-destination` }
									>
										<input
											id={ `${ id }-destination` }
											type="url"
											value={ destination }
											maxLength={ 2000 }
											required
											onChange={ ( event ) =>
												setDestination(
													event.target.value
												)
											}
										/>
									</FieldGroup>
									{ ! editing && slugsAllowed && (
										<FieldGroup
											label={ __(
												'Custom short link (optional)',
												'extrachill-content-blocks'
											) }
											htmlFor={ `${ id }-slug` }
										>
											<input
												id={ `${ id }-slug` }
												value={ slug }
												maxLength={ 64 }
												onChange={ ( event ) => {
													setSlug(
														event.target.value
													);
													setSlugError( '' );
												} }
											/>
										</FieldGroup>
									) }
									{ slugError && (
										<p
											className="notice notice-error"
											role="alert"
										>
											{ slugError }
										</p>
									) }
									{ ! editing && ! slugsAllowed && (
										<p>
											{ __(
												'Supporters can pick a custom short link.',
												'extrachill-content-blocks'
											) }
											{ supporterUrl && (
												<>
													{ ' ' }
													<a href={ supporterUrl }>
														{ __(
															'Become a supporter',
															'extrachill-content-blocks'
														) }
													</a>
												</>
											) }
										</p>
									) }
									{ editing && artMode && (
										<FieldGroup
											label={ __(
												'Art photo (image URL or media ID; empty removes it)',
												'extrachill-content-blocks'
											) }
											htmlFor={ `${ id }-art` }
										>
											<input
												id={ `${ id }-art` }
												value={ artImage }
												maxLength={ 2000 }
												onChange={ ( event ) =>
													setArtImage(
														event.target.value
													)
												}
											/>
										</FieldGroup>
									) }
									<ActionRow>
										<button
											type="submit"
											className="button-primary"
										>
											{ editing
												? __(
														'Save changes',
														'extrachill-content-blocks'
													)
												: __(
														'Create short link',
														'extrachill-content-blocks'
													) }
										</button>
										{ editing && (
											<button
												type="button"
												className="button-secondary"
												onClick={ resetForm }
											>
												{ __(
													'Cancel editing',
													'extrachill-content-blocks'
												) }
											</button>
										) }
									</ActionRow>
								</fieldset>
							</form>
						</>
					) }
				</div>
			) }
		</Panel>
	);
}
