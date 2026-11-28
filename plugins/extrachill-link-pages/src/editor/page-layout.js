/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-extraneous-dependencies -- WordPress external.
import { useEffect, useId, useState } from '@wordpress/element';

const run = ( name, input, read = false ) => {
	const path = `/wp-abilities/v1/abilities/extrachill/${ name }/run`;
	const apiFetch = window.wp.apiFetch;
	return read
		? apiFetch( {
				path: `${ path }?${ new URLSearchParams( { 'input[link_page_id]': input.link_page_id } ) }`,
				method: 'GET',
			} )
		: apiFetch( { path, method: 'POST', data: { input } } );
};

function TabFields( { tab, sections, save, remove, move, index, count } ) {
	const fieldId = useId();
	const [ label, setLabel ] = useState( tab.label );
	const [ ids, setIds ] = useState( tab.section_ids );
	const sectionLabel = ( id ) => {
		const section = sections.find( ( item ) => item.id === id );
		return section?.section_title || section?.type || 'Links';
	};
	return (
		<fieldset>
			<legend>
				{ tab.label }
				{ index === 0 ? ' (default)' : '' }
			</legend>
			<label htmlFor={ `${ fieldId }-field-1` }>
				Tab label{ ' ' }
				<input
					id={ `${ fieldId }-field-1` }
					value={ label }
					maxLength={ 100 }
					onChange={ ( event ) => setLabel( event.target.value ) }
				/>
			</label>
			<p>/{ tab.slug }/</p>
			<ol>
				{ ids.map( ( id, i ) => (
					<li key={ id }>
						{ sectionLabel( id ) }{ ' ' }
						<button
							type="button"
							disabled={ i === 0 }
							onClick={ () => {
								const ordered = [ ...ids ];
								[ ordered[ i - 1 ], ordered[ i ] ] = [
									ordered[ i ],
									ordered[ i - 1 ],
								];
								setIds( ordered );
							} }
						>
							Move section up
						</button>{ ' ' }
						<button
							type="button"
							onClick={ () =>
								setIds( ids.filter( ( item ) => item !== id ) )
							}
						>
							Unassign
						</button>
					</li>
				) ) }
			</ol>
			<label htmlFor={ `${ fieldId }-field-2` }>
				Add or move a section to this tab{ ' ' }
				<select
					id={ `${ fieldId }-field-2` }
					value=""
					onChange={ ( event ) =>
						setIds( [ ...ids, event.target.value ] )
					}
				>
					<option value="" disabled>
						Select a section
					</option>
					{ sections
						.filter(
							( section ) =>
								section.id && ! ids.includes( section.id )
						)
						.map( ( section ) => (
							<option key={ section.id } value={ section.id }>
								{ sectionLabel( section.id ) } ({ section.id })
							</option>
						) ) }
				</select>
			</label>
			<div>
				<button
					type="button"
					disabled={ ! label.trim() }
					onClick={ () =>
						save( { tab_id: tab.id, label, section_ids: ids } )
					}
				>
					Save tab
				</button>{ ' ' }
				<button
					type="button"
					disabled={ index === 0 }
					onClick={ () => move( -1 ) }
				>
					Move tab up
				</button>{ ' ' }
				<button
					type="button"
					disabled={ index === count - 1 }
					onClick={ () => move( 1 ) }
				>
					Move tab down
				</button>{ ' ' }
				<button type="button" onClick={ remove }>
					Delete tab
				</button>
			</div>
		</fieldset>
	);
}

function FeedFields( { section, sourceTypes, save, remove } ) {
	const fieldId = useId();
	const [ title, setTitle ] = useState( section.section_title || '' );
	const [ limit, setLimit ] = useState( section.source_config?.limit || 10 );
	const [ sources, setSources ] = useState(
		section.source_config?.sources || []
	);
	return (
		<fieldset>
			<legend>{ section.section_title || 'Feed section' }</legend>
			<label htmlFor={ `${ fieldId }-field-3` }>
				Feed title{ ' ' }
				<input
					id={ `${ fieldId }-field-3` }
					maxLength={ 200 }
					value={ title }
					onChange={ ( event ) => setTitle( event.target.value ) }
				/>
			</label>{ ' ' }
			<label htmlFor={ `${ fieldId }-field-4` }>
				Item limit{ ' ' }
				<input
					id={ `${ fieldId }-field-4` }
					type="number"
					min="1"
					max="25"
					value={ limit }
					onChange={ ( event ) =>
						setLimit( Number( event.target.value ) )
					}
				/>
			</label>
			{ sources.map( ( source, i ) => {
				const descriptor = sourceTypes.find(
					( item ) => item.id === source.type
				);
				return (
					<fieldset key={ `${ source.type }-${ i }` }>
						<legend>{ descriptor?.label || source.type }</legend>
						{ Object.entries( descriptor?.feed_schema || {} ).map(
							( [ key, field ] ) => (
								<label
									htmlFor={ `${ fieldId }-field-5-${ key }` }
									key={ key }
								>
									{ field.description }{ ' ' }
									<input
										id={ `${ fieldId }-field-5-${ key }` }
										type={
											field.type === 'integer'
												? 'number'
												: 'text'
										}
										min={ field.minimum }
										value={ source[ key ] ?? '' }
										onChange={ ( event ) => {
											const next = { ...source };
											if ( event.target.value === '' ) {
												delete next[ key ];
											} else {
												next[ key ] =
													field.type === 'integer'
														? Number(
																event.target
																	.value
															)
														: event.target.value;
											}
											setSources(
												sources.map( ( item, j ) =>
													j === i ? next : item
												)
											);
										} }
									/>
								</label>
							)
						) }
						<button
							type="button"
							onClick={ () =>
								setSources(
									sources.filter( ( item, j ) => j !== i )
								)
							}
						>
							Remove source
						</button>
					</fieldset>
				);
			} ) }
			<label htmlFor={ `${ fieldId }-field-6` }>
				Add feed source{ ' ' }
				<select
					id={ `${ fieldId }-field-6` }
					value=""
					disabled={ sources.length >= 10 }
					onChange={ ( event ) =>
						setSources( [
							...sources,
							{ type: event.target.value },
						] )
					}
				>
					<option value="" disabled>
						Select a source
					</option>
					{ sourceTypes.map( ( source ) => (
						<option key={ source.id } value={ source.id }>
							{ source.label }
						</option>
					) ) }
				</select>
			</label>
			<div>
				<button
					type="button"
					disabled={ limit < 1 || limit > 25 }
					onClick={ () =>
						save( {
							section_id: section.id,
							section_title: title,
							source_config: { limit, sources },
						} )
					}
				>
					Save feed
				</button>{ ' ' }
				<button type="button" onClick={ remove }>
					Remove feed
				</button>
			</div>
		</fieldset>
	);
}

export default function PageLayout( { pageId, config, dirty, onSaved } ) {
	const fieldId = useId();
	const [ layout, setLayout ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ label, setLabel ] = useState( '' );
	const [ preset, setPreset ] = useState( '' );
	const [ generation, setGeneration ] = useState( 0 );
	useEffect( () => {
		let active = true;
		run( 'list-link-page-tabs', { link_page_id: pageId }, true ).then(
			( result ) => {
				if ( active ) {
					setLayout( result );
				}
			},
			( failure ) => {
				if ( active ) {
					setError(
						failure.message || 'Could not load page layout.'
					);
				}
			}
		);
		return () => {
			active = false;
		};
	}, [ pageId ] );
	const mutate = async ( name, input = {} ) => {
		setBusy( true );
		setError( '' );
		try {
			const result = await run( name, {
				link_page_id: pageId,
				...input,
			} );
			setLayout( result );
			setGeneration( ( previous ) => previous + 1 );
			await onSaved();
		} catch ( failure ) {
			setError( failure.message || 'Could not save page layout.' );
		} finally {
			setBusy( false );
		}
	};
	const tabs = layout?.tabs || [];
	const sections = layout?.sections || [];
	return (
		<div className="ec-tab">
			<p>
				Layout changes save immediately. Sections without a tab appear
				on the first tab.
			</p>
			{ dirty && (
				<p>
					Save your other Link Page changes before editing its layout.
				</p>
			) }
			{ error && <p role="alert">{ error }</p> }
			{ ! layout && ! error && <p role="status">Loading layout…</p> }
			<fieldset disabled={ ! layout || dirty || busy }>
				<label htmlFor={ `${ fieldId }-field-7` }>
					New tab label{ ' ' }
					<input
						id={ `${ fieldId }-field-7` }
						value={ label }
						maxLength={ 100 }
						onChange={ ( event ) => setLabel( event.target.value ) }
					/>
				</label>{ ' ' }
				<button
					type="button"
					disabled={ ! label.trim() }
					onClick={ () =>
						mutate( 'create-link-page-tab', { label } )
					}
				>
					Create tab
				</button>
				<div>
					<label htmlFor={ `${ fieldId }-field-8` }>
						Preset{ ' ' }
						<select
							id={ `${ fieldId }-field-8` }
							value={ preset }
							onChange={ ( event ) =>
								setPreset( event.target.value )
							}
						>
							<option value="">Select a preset</option>
							{ Object.entries( config.presets ).map(
								( [ key, name ] ) => (
									<option key={ key } value={ key }>
										{ name }
									</option>
								)
							) }
						</select>
					</label>{ ' ' }
					<button
						type="button"
						disabled={ ! preset }
						onClick={ () =>
							mutate( 'apply-link-page-tab-preset', { preset } )
						}
					>
						Apply preset
					</button>
				</div>
				{ tabs.map( ( tab, index ) => (
					<TabFields
						key={ `${ tab.id }-${ generation }` }
						tab={ tab }
						sections={ sections }
						index={ index }
						count={ tabs.length }
						save={ ( fields ) =>
							mutate( 'update-link-page-tab', fields )
						}
						remove={ () =>
							mutate( 'delete-link-page-tab', { tab_id: tab.id } )
						}
						move={ ( delta ) => {
							const tabIds = tabs.map( ( item ) => item.id );
							[ tabIds[ index ], tabIds[ index + delta ] ] = [
								tabIds[ index + delta ],
								tabIds[ index ],
							];
							mutate( 'reorder-link-page-tabs', {
								tab_ids: tabIds,
							} );
						} }
					/>
				) ) }
				<h3>Feed sections</h3>
				<button
					type="button"
					onClick={ () => mutate( 'add-link-page-feed-section' ) }
				>
					Add feed section
				</button>
				{ sections
					.filter( ( section ) => section.type === 'feed' )
					.map( ( section ) => (
						<FeedFields
							key={ `${ section.id }-${ generation }` }
							section={ section }
							sourceTypes={ config.sources }
							save={ ( fields ) =>
								mutate(
									'update-link-page-feed-section',
									fields
								)
							}
							remove={ () =>
								mutate( 'remove-link-page-feed-section', {
									section_id: section.id,
								} )
							}
						/>
					) ) }
			</fieldset>
		</div>
	);
}
