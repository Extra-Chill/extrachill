/**
 * In-place builder for Link Page tabs and feed sections.
 *
 * Tabs are edited on a tab bar; sections are added from a card picker built
 * from the section-source registry. Every mutation goes through the tab and
 * feed abilities. Source descriptors drive the UI generically: `icon`,
 * `description`, and per-field `label` / `ui` (`auto` or `hidden` fields are
 * resolved server-side and never rendered).
 */

/**
 * WordPress dependencies
 */
import { useEffect, useId, useState } from '@wordpress/element';

export const run = ( name, input, read = false ) => {
	const path = `/wp-abilities/v1/abilities/extrachill/${ name }/run`;
	const apiFetch = window.wp.apiFetch;
	return read
		? apiFetch( {
				path: `${ path }?${ new URLSearchParams( { 'input[link_page_id]': input.link_page_id } ) }`,
				method: 'GET',
			} )
		: apiFetch( { path, method: 'POST', data: { input } } );
};

/**
 * Fields the owner edits for a source; `ui: auto|hidden` fields are omitted.
 *
 * @param {Object} descriptor Source descriptor.
 * @return {Array} [ key, field ] pairs.
 */
export const visibleFields = ( descriptor ) =>
	Object.entries( descriptor?.feed_schema || {} ).filter(
		( [ , field ] ) => ! field?.ui
	);

/**
 * Visible fields needed to connect a source.
 *
 * @param {Object} descriptor Source descriptor.
 * @return {Array} [ key, field ] pairs.
 */
export const connectFields = ( descriptor ) =>
	visibleFields( descriptor ).filter( ( [ , field ] ) => field.required );

/**
 * Move one item of a list to another index.
 *
 * @param {Array}  list List.
 * @param {number} from Source index.
 * @param {number} to   Target index.
 * @return {Array} Reordered copy.
 */
export const moveItem = ( list, from, to ) => {
	if ( to < 0 || to >= list.length || from === to ) {
		return list;
	}
	const next = [ ...list ];
	const [ item ] = next.splice( from, 1 );
	next.splice( to, 0, item );
	return next;
};

/**
 * Section IDs shown on a tab; unassigned sections render on the first tab.
 *
 * @param {Array}  tabs     Tabs.
 * @param {number} index    Selected tab index, or -1 with no tabs.
 * @param {Array}  sections Sections.
 * @return {Array} Section IDs.
 */
export const sectionIdsForTab = ( tabs, index, sections ) => {
	const all = sections.map( ( section ) => section.id ).filter( Boolean );
	if ( index < 0 || ! tabs[ index ] ) {
		return all;
	}
	const own = tabs[ index ].section_ids.filter( ( id ) =>
		all.includes( id )
	);
	if ( index !== 0 ) {
		return own;
	}
	const claimed = tabs.flatMap( ( tab ) => tab.section_ids );
	return [ ...own, ...all.filter( ( id ) => ! claimed.includes( id ) ) ];
};

/**
 * Suggestion text for a preset: its name plus what it would hold now.
 *
 * @param {string}      name   Preset label.
 * @param {Object|null} status Preset state from the layout document.
 * @return {string} Label such as "Shows · 3 upcoming".
 */
export const suggestionLabel = ( name, status ) =>
	status?.summary ? `${ name } · ${ status.summary }` : String( name );

/**
 * Whether "Set up my page" has something to do: the page still has only the
 * default layout, or a preset with items is not on the page yet.
 *
 * @param {Array}  tabs    Tabs.
 * @param {Object} presets Preset state from the layout document.
 * @return {boolean} Whether to offer the button.
 */
export const canSetUp = ( tabs, presets ) =>
	tabs.length <= 1 ||
	Object.values( presets || {} ).some( ( status ) => status?.addable );

export const HIDDEN_TAB_TEXT = 'Hidden until it has something to show';

const fieldLabel = ( key, field ) => field?.label || key.replace( /_/g, ' ' );

/**
 * Decorative source icon. `icon` is a Font Awesome class list from the source
 * descriptor (Font Awesome is enqueued with the editor).
 *
 * @param {Object} props           Props.
 * @param {string} props.icon      Font Awesome classes, e.g. `fas fa-rss`.
 * @param {string} props.className Extra classes.
 * @return {Element|null} Icon or nothing.
 */
function SourceIcon( { icon, className = '' } ) {
	if ( ! icon ) {
		return null;
	}
	return (
		<i
			className={ `${ icon }${ className ? ' ' + className : '' }` }
			aria-hidden="true"
		/>
	);
}

const castField = ( field, value ) =>
	field?.type === 'integer' ? Number( value ) : value;

function FieldInput( {
	id,
	fieldKey,
	field,
	value,
	onChange,
	label,
	onEnter,
} ) {
	return (
		<label className="ec-lpe-field" htmlFor={ id }>
			<span>{ label || fieldLabel( fieldKey, field ) }</span>
			<input
				id={ id }
				type={
					// eslint-disable-next-line no-nested-ternary
					field.type === 'integer'
						? 'number'
						: field.format === 'uri'
							? 'url'
							: 'text'
				}
				min={ field.minimum }
				maxLength={ field.maxLength }
				required={ !! field.required }
				value={ value ?? '' }
				onChange={ ( event ) => onChange( event.target.value ) }
				onKeyDown={ ( event ) => {
					if ( onEnter && 'Enter' === event.key ) {
						event.preventDefault();
						onEnter();
					}
				} }
			/>
		</label>
	);
}

function TabPill( {
	tab,
	isDefault,
	hidden,
	index,
	count,
	selected,
	onSelect,
	onRename,
	onMove,
	onRemove,
	dragging,
	setDragging,
} ) {
	const [ editing, setEditing ] = useState( false );
	const [ label, setLabel ] = useState( tab.label );
	const [ menu, setMenu ] = useState( false );
	const commit = () => {
		setEditing( false );
		const trimmed = label.trim();
		if ( trimmed && trimmed !== tab.label ) {
			onRename( trimmed );
		} else {
			setLabel( tab.label );
		}
	};
	const startRename = () => {
		setMenu( false );
		setLabel( tab.label );
		setEditing( true );
	};
	return (
		<li
			className="ec-lpe-tab-bar__item"
			draggable={ ! editing }
			onDragStart={ ( event ) => {
				setDragging( index );
				if ( event.dataTransfer ) {
					event.dataTransfer.effectAllowed = 'move';
				}
			} }
			onDragOver={ ( event ) => event.preventDefault() }
			onDrop={ ( event ) => {
				event.preventDefault();
				if ( null !== dragging ) {
					onMove( dragging, index );
				}
				setDragging( null );
			} }
			onDragEnd={ () => setDragging( null ) }
		>
			{ editing ? (
				<input
					aria-label="Tab name"
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus
					maxLength={ 100 }
					value={ label }
					onChange={ ( event ) => setLabel( event.target.value ) }
					onBlur={ commit }
					onKeyDown={ ( event ) => {
						if ( 'Enter' === event.key ) {
							event.preventDefault();
							commit();
						} else if ( 'Escape' === event.key ) {
							setLabel( tab.label );
							setEditing( false );
						}
					} }
				/>
			) : (
				<button
					type="button"
					className={ `button-secondary button-small ec-lpe-tab-pill${
						selected ? ' is-active' : ''
					}` }
					aria-pressed={ selected }
					aria-describedby={ `${ tab.id }-reorder-hint` }
					title={
						selected
							? 'Click to rename. Alt + arrow keys reorder.'
							: undefined
					}
					onClick={ () => ( selected ? startRename() : onSelect() ) }
					onKeyDown={ ( event ) => {
						if ( event.altKey && 'ArrowLeft' === event.key ) {
							event.preventDefault();
							onMove( index, index - 1 );
						} else if (
							event.altKey &&
							'ArrowRight' === event.key
						) {
							event.preventDefault();
							onMove( index, index + 1 );
						} else if ( 'F2' === event.key ) {
							event.preventDefault();
							startRename();
						}
					} }
				>
					{ tab.label }
					{ isDefault && (
						<span className="ec-lpe-tab-pill__default">
							{ ' ' }
							(default)
						</span>
					) }
					{ hidden && (
						<span
							className="ec-lpe-tab-pill__hidden"
							title={ HIDDEN_TAB_TEXT }
						>
							{ ' ' }
							(hidden)
						</span>
					) }
				</button>
			) }
			<span id={ `${ tab.id }-reorder-hint` } hidden>
				Press Alt with the left or right arrow key to move this tab.
			</span>
			<div className="ec-mini-dropdown" aria-expanded={ menu }>
				<button
					type="button"
					className="button-tertiary button-small"
					aria-haspopup="menu"
					aria-expanded={ menu }
					aria-label={ `Tab options for ${ tab.label }` }
					onClick={ () => setMenu( ! menu ) }
					onKeyDown={ ( event ) => {
						if ( 'Escape' === event.key ) {
							setMenu( false );
						}
					} }
				>
					⋯
				</button>
				<ul className="ec-mini-dropdown-menu" role="menu">
					<li role="none">
						<button
							type="button"
							role="menuitem"
							className="button-tertiary button-small"
							onClick={ startRename }
						>
							Rename
						</button>
					</li>
					<li role="none">
						<button
							type="button"
							role="menuitem"
							className="button-tertiary button-small"
							disabled={ index === 0 }
							onClick={ () => {
								setMenu( false );
								onMove( index, index - 1 );
							} }
						>
							Move left
						</button>
					</li>
					<li role="none">
						<button
							type="button"
							role="menuitem"
							className="button-tertiary button-small"
							disabled={ index === count - 1 }
							onClick={ () => {
								setMenu( false );
								onMove( index, index + 1 );
							} }
						>
							Move right
						</button>
					</li>
					<li role="none">
						<button
							type="button"
							role="menuitem"
							className="button-danger button-small"
							onClick={ () => {
								setMenu( false );
								onRemove();
							} }
						>
							Remove tab
						</button>
					</li>
				</ul>
			</div>
		</li>
	);
}

export function TabBar( {
	tabs,
	defaultTabId,
	hiddenTabIds = [],
	selected,
	presets,
	presetStatus = {},
	onSelect,
	onCreate,
	onApplyPreset,
	onRename,
	onReorder,
	onRemove,
} ) {
	const fieldId = useId();
	const [ adding, setAdding ] = useState( false );
	const [ label, setLabel ] = useState( '' );
	const submitNewTab = () => {
		if ( label.trim() ) {
			onCreate( label.trim() );
			setLabel( '' );
			setAdding( false );
		}
	};
	const [ dragging, setDragging ] = useState( null );
	const used = tabs.map( ( tab ) => tab.label.toLowerCase() );
	const suggestions = Object.entries( presets || {} ).filter(
		( [ , name ] ) => ! used.includes( String( name ).toLowerCase() )
	);
	const move = ( from, to ) => {
		const ids = moveItem(
			tabs.map( ( tab ) => tab.id ),
			from,
			to
		);
		if ( ids.some( ( id, i ) => id !== tabs[ i ].id ) ) {
			onReorder( ids );
		}
	};
	return (
		<div className="ec-lpe-tab-builder">
			<ul className="ec-lpe-tab-bar" aria-label="Page tabs">
				{ tabs.map( ( tab, index ) => (
					<TabPill
						key={ tab.id }
						tab={ tab }
						isDefault={ defaultTabId === tab.id }
						hidden={ hiddenTabIds.includes( tab.id ) }
						index={ index }
						count={ tabs.length }
						selected={ selected === tab.id }
						onSelect={ () => onSelect( tab.id ) }
						onRename={ ( next ) => onRename( tab.id, next ) }
						onMove={ move }
						onRemove={ () => onRemove( tab.id ) }
						dragging={ dragging }
						setDragging={ setDragging }
					/>
				) ) }
				<li className="ec-lpe-tab-bar__item">
					<button
						type="button"
						className="button-tertiary button-small"
						aria-label="Add tab"
						aria-expanded={ adding }
						onClick={ () => setAdding( ! adding ) }
					>
						+
					</button>
				</li>
			</ul>
			{ adding && (
				// Not a <form>: this renders inside the editor's own form, and a
				// nested form submits natively instead of reaching React.
				<div
					role="group"
					aria-label="Add a tab"
					className="ec-lpe-tab-builder__add"
				>
					<label
						className="ec-lpe-field"
						htmlFor={ `${ fieldId }-new` }
					>
						<span>New tab name</span>
						<input
							id={ `${ fieldId }-new` }
							maxLength={ 100 }
							value={ label }
							onChange={ ( event ) =>
								setLabel( event.target.value )
							}
							onKeyDown={ ( event ) => {
								if ( 'Escape' === event.key ) {
									setAdding( false );
								}
								if ( 'Enter' === event.key ) {
									event.preventDefault();
									submitNewTab();
								}
							} }
						/>
					</label>
					<div className="ec-lpe-tab-builder__actions">
						<button
							type="button"
							className="button-primary button-small"
							disabled={ ! label.trim() }
							onClick={ submitNewTab }
						>
							Add tab
						</button>
						<button
							type="button"
							className="button-tertiary button-small"
							onClick={ () => setAdding( false ) }
						>
							Cancel
						</button>
					</div>
					{ suggestions.length > 0 && (
						<div
							className="ec-lpe-tab-builder__actions"
							role="group"
							aria-label="Suggested tabs"
						>
							<span>Suggestions:</span>
							{ suggestions.map( ( [ key, name ] ) => {
								const status = presetStatus[ key ];
								return (
									<span
										key={ key }
										className="ec-lpe-suggestion"
									>
										<button
											type="button"
											className="button-secondary button-small"
											onClick={ () => {
												onApplyPreset( key );
												setAdding( false );
											} }
										>
											{ suggestionLabel( name, status ) }
										</button>
										{ 0 === status?.count &&
											status?.action?.url && (
												<a
													className="button-tertiary button-small"
													href={ status.action.url }
													target="_blank"
													rel="noopener noreferrer"
												>
													{ status.action.label }
												</a>
											) }
									</span>
								);
							} ) }
						</div>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * Card picker over registered sources, then a connect form for any visible
 * required fields. Sources with nothing to enter connect on click.
 *
 * @param {Object}                   props           Props.
 * @param {Array}                    props.sources   Source descriptors.
 * @param {(source: Object) => void} props.onConnect Called with the new source config.
 * @param {() => void}               props.onCancel  Close the picker.
 * @param {() => void}               props.onBack    Called when the connect form goes back.
 * @param {string}                   props.error     Connect error, shown in the form.
 * @param {string}                   props.heading   Accessible group label.
 */
export function SourcePicker( {
	sources,
	onConnect,
	onCancel,
	onBack,
	error = '',
	heading = 'Choose a source',
} ) {
	const fieldId = useId();
	const [ picked, setPicked ] = useState( null );
	const [ values, setValues ] = useState( {} );
	const descriptor = sources.find( ( source ) => source.id === picked );
	const fields = connectFields( descriptor );
	const missing = fields.some(
		( [ key ] ) => '' === String( values[ key ] ?? '' )
	);
	const connect = () => onConnect( { type: descriptor.id, ...values } );
	if ( descriptor ) {
		return (
			// Not a <form>: see the tab builder note above.
			<div
				role="group"
				aria-label={ `Connect ${ descriptor.label }` }
				className="ec-surface-card ec-lpe-connect"
			>
				<h4>
					<SourceIcon icon={ descriptor.icon } /> Connect{ ' ' }
					{ descriptor.label }
				</h4>
				{ fields.map( ( [ key, field ] ) => (
					<FieldInput
						key={ key }
						id={ `${ fieldId }-${ key }` }
						fieldKey={ key }
						field={ field }
						value={ values[ key ] }
						onEnter={ () => ! missing && connect() }
						onChange={ ( value ) => {
							const next = { ...values };
							if ( '' === value ) {
								delete next[ key ];
							} else {
								next[ key ] = castField( field, value );
							}
							setValues( next );
						} }
					/>
				) ) }
				{ error && (
					<p className="notice notice-error" role="alert">
						{ error }
					</p>
				) }
				<div className="ec-lpe-tab-builder__actions">
					<button
						type="button"
						className="button-primary button-small"
						disabled={ missing }
						onClick={ connect }
					>
						Connect
					</button>
					<button
						type="button"
						className="button-tertiary button-small"
						onClick={ () => {
							setPicked( null );
							setValues( {} );
							onBack?.();
						} }
					>
						Back
					</button>
				</div>
			</div>
		);
	}
	return (
		<div
			className="ec-lpe-source-picker"
			role="group"
			aria-label={ heading }
		>
			<ul className="ec-lpe-source-grid">
				{ sources.map( ( source ) => (
					<li key={ source.id }>
						<button
							type="button"
							className="ec-surface-card ec-lpe-source-card"
							onClick={ () =>
								connectFields( source ).length
									? setPicked( source.id )
									: onConnect( { type: source.id } )
							}
						>
							<SourceIcon
								icon={ source.icon }
								className="ec-lpe-source-card__icon"
							/>
							<strong>{ source.label }</strong>
							{ source.description && (
								<span>{ source.description }</span>
							) }
						</button>
					</li>
				) ) }
			</ul>
			<button
				type="button"
				className="button-tertiary button-small"
				onClick={ onCancel }
			>
				Cancel
			</button>
		</div>
	);
}

/**
 * Human status line for a connected source.
 *
 * @param {Object|null} status Read-only status from the layout document.
 * @return {string} Status text, or ''.
 */
export const statusText = ( status ) => {
	if ( ! status ) {
		return '';
	}
	if ( 'error' === status.state ) {
		return status.error || 'The feed could not be updated.';
	}
	if ( 'pending' === status.state ) {
		return 'Waiting for the first fetch.';
	}
	const count = Number( status.item_count || 0 );
	const items = `${ count } ${ 1 === count ? 'item' : 'items' }`;
	const date = status.fetched_at ? new Date( status.fetched_at ) : null;
	return date && ! Number.isNaN( date.getTime() )
		? `Last fetched ${ date.toLocaleString() } · ${ items }`
		: items;
};

function FeedSection( { section, sources, save, remove, connectError } ) {
	const fieldId = useId();
	const [ title, setTitle ] = useState( section.section_title || '' );
	const [ limit, setLimit ] = useState( section.source_config?.limit || 10 );
	const [ list, setList ] = useState( () =>
		( section.source_config?.sources || [] ).map( ( config, i ) => ( {
			config,
			status: section.source_status?.[ i ] || null,
		} ) )
	);
	const [ picking, setPicking ] = useState( false );
	const describe = ( config ) =>
		sources.find( ( item ) => item.id === config.type );
	const sourceName = ( config ) =>
		config.label || describe( config )?.label || config.type;
	const payload = ( configs ) => ( {
		section_id: section.id,
		section_title: title,
		source_config: { limit, sources: configs },
	} );
	const heading =
		section.section_title ||
		list.map( ( item ) => sourceName( item.config ) ).join( ', ' ) ||
		'Feed section';
	const update = ( i, key, field, value ) =>
		setList(
			list.map( ( item, j ) => {
				if ( j !== i ) {
					return item;
				}
				const config = { ...item.config };
				if ( '' === value ) {
					delete config[ key ];
				} else {
					config[ key ] = castField( field, value );
				}
				return { ...item, config };
			} )
		);
	return (
		<li className="ec-lpe-section ec-lpe-feed-section">
			<div className="ec-lpe-section__header">
				<h4>{ heading }</h4>
			</div>
			<div className="ec-lpe-section__content">
				<ul
					className="ec-lpe-source-list"
					aria-label="Connected sources"
				>
					{ list.map( ( item, i ) => {
						const descriptor = describe( item.config );
						const primary = connectFields( descriptor )[ 0 ];
						const text = statusText( item.status );
						return (
							<li
								key={ `${ item.config.type }-${ i }` }
								className="ec-lpe-source"
							>
								<SourceIcon icon={ descriptor?.icon } />{ ' ' }
								<strong>{ sourceName( item.config ) }</strong>
								{ primary && item.config[ primary[ 0 ] ] && (
									<small>
										{ ' ' }
										{ item.config.site_url ||
											item.config[ primary[ 0 ] ] }
									</small>
								) }
								{ text && (
									<p
										className={ `ec-lpe-source__status${
											'error' === item.status?.state
												? ' notice notice-error'
												: ''
										}` }
									>
										{ text }
									</p>
								) }
								<button
									type="button"
									className="button-tertiary button-small"
									onClick={ () =>
										save(
											payload(
												list
													.filter(
														( x, j ) => j !== i
													)
													.map( ( x ) => x.config )
											)
										)
									}
								>
									Remove { sourceName( item.config ) }
								</button>
							</li>
						);
					} ) }
				</ul>
				{ picking ? (
					<SourcePicker
						sources={ sources }
						heading="Add a source to this section"
						error={ connectError }
						onCancel={ () => setPicking( false ) }
						onConnect={ ( config ) =>
							// A successful save remounts this section; a failed
							// connect keeps the picker open with its values.
							save(
								payload( [
									...list.map( ( item ) => item.config ),
									config,
								] ),
								{ inline: true }
							)
						}
					/>
				) : (
					<button
						type="button"
						className="button-secondary button-small"
						disabled={ list.length >= 10 }
						onClick={ () => setPicking( true ) }
					>
						Add source
					</button>
				) }
				<details className="ec-lpe-more-options">
					<summary>More options</summary>
					<FieldInput
						id={ `${ fieldId }-title` }
						fieldKey="section_title"
						field={ { type: 'string', maxLength: 200 } }
						label="Section title"
						value={ title }
						onChange={ setTitle }
					/>
					<FieldInput
						id={ `${ fieldId }-limit` }
						fieldKey="limit"
						field={ { type: 'integer', minimum: 1 } }
						label="Item limit"
						value={ limit }
						onChange={ ( value ) => setLimit( Number( value ) ) }
					/>
					{ list.map( ( item, i ) =>
						visibleFields( describe( item.config ) ).map(
							( [ key, field ] ) => (
								<FieldInput
									key={ `${ i }-${ key }` }
									id={ `${ fieldId }-${ i }-${ key }` }
									fieldKey={ key }
									field={ field }
									label={ `${ fieldLabel(
										key,
										field
									) } (${ sourceName(
										section.source_config?.sources?.[ i ] ||
											item.config
									) })` }
									value={ item.config[ key ] }
									onChange={ ( value ) =>
										update( i, key, field, value )
									}
								/>
							)
						)
					) }
					<div className="ec-lpe-tab-builder__actions">
						<button
							type="button"
							className="button-primary button-small"
							disabled={ limit < 1 || limit > 25 }
							onClick={ () =>
								save(
									payload(
										list.map( ( item ) => item.config )
									)
								)
							}
						>
							Save changes
						</button>
						<button
							type="button"
							className="button-danger button-small"
							onClick={ remove }
						>
							Remove section
						</button>
					</div>
				</details>
			</div>
		</li>
	);
}

export default function PageLayout( {
	pageId,
	config,
	dirty,
	onSaved,
	needsPhoto = false,
} ) {
	const defaultTabFieldId = useId();
	const [ layout, setLayout ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ connectError, setConnectError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	const [ selected, setSelected ] = useState( null );
	const [ picking, setPicking ] = useState( false );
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
	const tabs = layout?.tabs || [];
	const defaultTabId = layout?.default_tab_id ?? tabs[ 0 ]?.id;
	const sections = layout?.sections || [];
	const sources = config.sources || [];
	const hiddenTabIds = layout?.hidden_tab_ids || [];
	const presetStatus = layout?.presets || {};
	// `inline` failures belong to the connect form, not the panel.
	const mutate = async ( name, input = {}, { inline = false } = {} ) => {
		setBusy( true );
		setError( '' );
		setConnectError( '' );
		setNotice( '' );
		try {
			const result = await run( name, {
				link_page_id: pageId,
				...input,
			} );
			// Edits return tabs without preset state (it reads every
			// source); keep the last state the list or set-up call returned.
			setLayout( ( previous ) =>
				result && ! result.presets && previous?.presets
					? { ...result, presets: previous.presets }
					: result
			);
			setGeneration( ( previous ) => previous + 1 );
			await onSaved();
			return result;
		} catch ( failure ) {
			( inline ? setConnectError : setError )(
				failure.message || 'Could not save page layout.'
			);
			return null;
		} finally {
			setBusy( false );
		}
	};
	const selectNewTab = ( result ) => {
		const known = tabs.map( ( tab ) => tab.id );
		const added = ( result?.tabs || [] ).find(
			( tab ) => ! known.includes( tab.id )
		);
		if ( added ) {
			setSelected( added.id );
		}
	};
	const selectedIndex = Math.max(
		tabs.findIndex( ( tab ) => tab.id === selected ),
		tabs.length ? 0 : -1
	);
	const activeTab = tabs[ selectedIndex ] || null;
	const setUp = async () => {
		const before = tabs.length;
		const result = await mutate( 'setup-link-page-layout' );
		if ( ! result ) {
			return;
		}
		const photoStep = needsPhoto
			? 'Next: add a profile photo on the Info tab.'
			: '';
		if ( ( result.tabs || [] ).length === before ) {
			setNotice(
				[
					'Nothing new to add yet. Tabs for shows, merch and Extra Chill coverage appear once you have some.',
					photoStep,
				]
					.filter( Boolean )
					.join( ' ' )
			);
		} else if ( photoStep ) {
			setNotice( `Your page is set up. ${ photoStep }` );
		}
	};
	const shown = sectionIdsForTab( tabs, selectedIndex, sections )
		.map( ( id ) => sections.find( ( section ) => section.id === id ) )
		.filter( Boolean );
	return (
		<div className="ec-tab ec-lpe-layout">
			<p>
				Layout changes save immediately. Sections without a tab appear
				on the first tab.
			</p>
			{ dirty && (
				<p className="notice notice-info">
					Save your other Link Page changes before editing its layout.
				</p>
			) }
			{ error && (
				<p className="notice notice-error" role="alert">
					{ error }
				</p>
			) }
			{ notice && (
				<p className="notice notice-info" role="status">
					{ notice }
				</p>
			) }
			{ ! layout && ! error && <p role="status">Loading layout…</p> }
			<fieldset
				className="ec-lpe-layout__builder"
				disabled={ ! layout || dirty || busy }
				aria-busy={ busy }
			>
				<legend>Tabs</legend>
				{ layout && canSetUp( tabs, presetStatus ) && (
					<div className="ec-lpe-tab-builder__actions">
						<button
							type="button"
							className="button-primary button-small"
							onClick={ setUp }
						>
							Set up my page
						</button>
						<span>
							Adds a tab for each thing Extra Chill already has
							for you, like shows, merch or coverage.
						</span>
					</div>
				) }
				{ tabs.length > 0 && (
					<label htmlFor={ defaultTabFieldId }>
						Default tab
						<select
							id={ defaultTabFieldId }
							value={ defaultTabId }
							onChange={ ( event ) =>
								mutate( 'set-link-page-default-tab', {
									tab_id: event.target.value,
								} )
							}
						>
							{ tabs.map( ( tab ) => (
								<option key={ tab.id } value={ tab.id }>
									{ tab.label }
								</option>
							) ) }
						</select>
					</label>
				) }
				<TabBar
					tabs={ tabs }
					defaultTabId={ defaultTabId }
					hiddenTabIds={ hiddenTabIds }
					selected={ activeTab?.id || null }
					presets={ config.presets }
					presetStatus={ presetStatus }
					onSelect={ setSelected }
					onCreate={ async ( label ) =>
						selectNewTab(
							await mutate( 'create-link-page-tab', { label } )
						)
					}
					onApplyPreset={ async ( preset ) =>
						selectNewTab(
							await mutate( 'apply-link-page-tab-preset', {
								preset,
							} )
						)
					}
					onRename={ ( tabId, label ) =>
						mutate( 'update-link-page-tab', {
							tab_id: tabId,
							label,
						} )
					}
					onReorder={ ( tabIds ) =>
						mutate( 'reorder-link-page-tabs', { tab_ids: tabIds } )
					}
					onRemove={ ( tabId ) =>
						mutate( 'delete-link-page-tab', { tab_id: tabId } )
					}
				/>
				<section
					className="ec-lpe-layout__sections"
					aria-label={
						activeTab
							? `Sections on ${ activeTab.label }`
							: 'Sections'
					}
				>
					<h3>
						{ activeTab
							? `${ activeTab.label } sections`
							: 'Sections' }
					</h3>
					{ activeTab && hiddenTabIds.includes( activeTab.id ) && (
						<p className="notice notice-info">
							{ HIDDEN_TAB_TEXT } on your public page.
						</p>
					) }
					{ ! shown.length && <p>No sections on this tab yet.</p> }
					<ul className="ec-lpe-section-list">
						{ shown.map( ( section ) =>
							'feed' === section.type ? (
								<FeedSection
									key={ `${ section.id }-${ generation }` }
									section={ section }
									sources={ sources }
									connectError={ connectError }
									save={ ( fields, options ) =>
										mutate(
											'update-link-page-feed-section',
											fields,
											options
										)
									}
									remove={ () =>
										mutate(
											'remove-link-page-feed-section',
											{ section_id: section.id }
										)
									}
								/>
							) : (
								<li
									key={ section.id }
									className="ec-lpe-section"
								>
									<div className="ec-lpe-section__header">
										<h4>
											{ section.section_title || 'Links' }
										</h4>
									</div>
									<p className="ec-lpe-section__content">
										Edit these links in the Links panel.
									</p>
								</li>
							)
						) }
					</ul>
					{ picking ? (
						<SourcePicker
							sources={ sources }
							heading="Choose a section source"
							error={ connectError }
							onBack={ () => setConnectError( '' ) }
							onCancel={ () => {
								setPicking( false );
								setConnectError( '' );
							} }
							onConnect={ async ( source ) => {
								const result = await mutate(
									'add-link-page-feed-section',
									{
										...( activeTab
											? { tab_id: activeTab.id }
											: {} ),
										source_config: {
											limit: 10,
											sources: [ source ],
										},
									},
									{ inline: true }
								);
								if ( result ) {
									setPicking( false );
								}
							} }
						/>
					) : (
						<button
							type="button"
							className="button-secondary"
							onClick={ () => setPicking( true ) }
						>
							Add section
						</button>
					) }
				</section>
			</fieldset>
		</div>
	);
}
