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
import { createPortal, useEffect, useId, useState } from '@wordpress/element';

// eslint-disable-next-line no-alert -- Confirm destructive layout changes.
const confirmRemoval = ( message ) => window.confirm( message );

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

const fieldLabel = ( key, field ) => field?.label || key.replace( /_/g, ' ' );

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
	disabled,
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
				disabled={ disabled }
				min={ field.minimum }
				maxLength={ field.maxLength }
				value={ value ?? '' }
				onChange={ ( event ) => onChange( event.target.value ) }
				onKeyDown={ ( event ) => {
					if ( 'Enter' === event.key ) {
						event.preventDefault();
						onEnter?.();
					}
				} }
			/>
		</label>
	);
}

function TabPill( {
	tab,
	index,
	count,
	selected,
	onSelect,
	onRename,
	onMove,
	onRemove,
	disabled,
	menuHost,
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
		if ( disabled ) {
			return;
		}
		setMenu( false );
		setLabel( tab.label );
		setEditing( true );
	};
	return (
		<li
			className="ec-lpe-tab-bar__item"
			draggable={ ! editing && ! disabled }
			onDragStart={ ( event ) => {
				setDragging( index );
				if ( event.dataTransfer ) {
					event.dataTransfer.effectAllowed = 'move';
				}
			} }
			onDragOver={ ( event ) => event.preventDefault() }
			onDrop={ ( event ) => {
				event.preventDefault();
				if ( ! disabled && null !== dragging ) {
					onMove( dragging, index );
				}
				setDragging( null );
			} }
			onDragEnd={ () => setDragging( null ) }
		>
			{ editing ? (
				<input
					aria-label="Tab name"
					disabled={ disabled }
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
					className={ `button-${ selected ? 'primary' : 'secondary' } button-small ec-lpe-tab-pill` }
					aria-pressed={ selected }
					aria-describedby={ `${ tab.id }-reorder-hint` }
					title={
						selected && ! disabled
							? 'Click to rename. Alt + arrow keys reorder.'
							: undefined
					}
					onClick={ () => ( selected ? startRename() : onSelect() ) }
					onKeyDown={ ( event ) => {
						if ( disabled ) {
							return;
						}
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
					{ index === 0 && (
						<span className="ec-lpe-tab-pill__default">
							{ ' ' }
							(default)
						</span>
					) }
				</button>
			) }
			<span id={ `${ tab.id }-reorder-hint` } hidden>
				Press Alt with the left or right arrow key to move this tab.
			</span>
			<div>
				<button
					type="button"
					className="button-tertiary button-small"
					disabled={ disabled }
					aria-expanded={ menu && ! disabled }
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
				{ menu &&
					! disabled &&
					menuHost &&
					createPortal(
						<ul
							className="ec-lpe-tab-bar__menu"
							aria-label={ `Options for ${ tab.label }` }
						>
							<li>
								<button
									type="button"
									className="button-tertiary button-small"
									onClick={ startRename }
								>
									Rename
								</button>
							</li>
							<li>
								<button
									type="button"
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
							<li>
								<button
									type="button"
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
							<li>
								<button
									type="button"
									className="button-danger button-small"
									onClick={ () => {
										setMenu( false );
										onRemove();
									} }
								>
									Remove tab
								</button>
							</li>
						</ul>,
						menuHost
					) }
			</div>
		</li>
	);
}

export function TabBar( {
	tabs,
	selected,
	presets,
	onSelect,
	onCreate,
	onApplyPreset,
	onRename,
	onReorder,
	onRemove,
	disabled,
} ) {
	const fieldId = useId();
	const [ menuHost, setMenuHost ] = useState( null );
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
						index={ index }
						count={ tabs.length }
						disabled={ disabled }
						menuHost={ menuHost }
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
						disabled={ disabled }
						aria-expanded={ adding }
						onClick={ () => setAdding( ! adding ) }
					>
						+
					</button>
				</li>
			</ul>
			<div ref={ setMenuHost } />
			{ adding && ! disabled && (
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
							{ suggestions.map( ( [ key, name ] ) => (
								<button
									type="button"
									key={ key }
									className="button-secondary button-small"
									onClick={ () => {
										onApplyPreset( key );
										setAdding( false );
									} }
								>
									{ name }
								</button>
							) ) }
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
 * @param {string}                   props.heading   Accessible group label.
 * @param {Object}                   props.extraCard Optional section choice.
 * @param {boolean}                  props.disabled  Whether connecting is blocked.
 */
export function SourcePicker( {
	sources,
	onConnect,
	onCancel,
	heading = 'Choose a source',
	extraCard,
	disabled = false,
} ) {
	const fieldId = useId();
	const [ picked, setPicked ] = useState( null );
	const [ values, setValues ] = useState( {} );
	const descriptor = sources.find( ( source ) => source.id === picked );
	const fields = connectFields( descriptor );
	const missing = fields.some(
		( [ key ] ) => '' === String( values[ key ] ?? '' )
	);
	const connect = () =>
		! disabled && onConnect( { type: descriptor.id, ...values } );
	if ( descriptor ) {
		return (
			// Not a <form>: see the tab builder note above.
			<div
				role="group"
				aria-label={ `Connect ${ descriptor.label }` }
				className="ec-surface-card ec-lpe-connect"
			>
				<h4>
					<span aria-hidden="true">{ descriptor.icon }</span> Connect{ ' ' }
					{ descriptor.label }
				</h4>
				{ fields.map( ( [ key, field ] ) => (
					<FieldInput
						key={ key }
						id={ `${ fieldId }-${ key }` }
						fieldKey={ key }
						field={ field }
						value={ values[ key ] }
						disabled={ disabled }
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
				<div className="ec-lpe-tab-builder__actions">
					<button
						type="button"
						className="button-primary button-small"
						disabled={ missing || disabled }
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
				{ extraCard }
				{ sources.map( ( source ) => (
					<li key={ source.id }>
						<button
							type="button"
							className="ec-surface-card ec-lpe-source-card"
							disabled={ disabled }
							onClick={ () =>
								connectFields( source ).length
									? setPicked( source.id )
									: onConnect( { type: source.id } )
							}
						>
							<span
								className="ec-lpe-source-card__icon"
								aria-hidden="true"
							>
								{ source.icon }
							</span>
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

function FeedSection( { section, sources, save, remove, disabled } ) {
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
	const sourceName = ( config ) => {
		if ( 'rss' === config.type ) {
			if ( config.label?.trim() ) {
				return config.label.trim();
			}
			try {
				return (
					new URL( config.url ).hostname.replace( /^www\./, '' ) ||
					'RSS'
				);
			} catch {
				return 'RSS';
			}
		}
		const descriptor = describe( config );
		return descriptor?.display_label || descriptor?.label || config.type;
	};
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
				<button
					type="button"
					className="button-danger button-small"
					disabled={ disabled }
					onClick={ remove }
				>
					Remove section
				</button>
			</div>
			<fieldset
				className="ec-lpe-section__content ec-lpe-feed-section__controls"
				disabled={ disabled }
			>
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
								<span aria-hidden="true">
									{ descriptor?.icon }
								</span>{ ' ' }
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
						disabled={ disabled }
						heading="Add a source to this section"
						onCancel={ () => setPicking( false ) }
						onConnect={ ( config ) =>
							// A successful save remounts this section; a failed
							// connect keeps the picker open with its values.
							save(
								payload( [
									...list.map( ( item ) => item.config ),
									config,
								] )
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
							Save feed changes
						</button>
					</div>
				</details>
			</fieldset>
		</li>
	);
}

export default function PageLayout( {
	pageId,
	config,
	dirty,
	runLayoutSave,
	linksSnapshot,
	linkSections,
	renderLinkSection,
	addLinkSection,
	canAddLinkSection,
	renderLegacy,
} ) {
	const [ layout, setLayout ] = useState( null );
	const [ loadedSnapshot, setLoadedSnapshot ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ selected, setSelected ] = useState( null );
	const [ picking, setPicking ] = useState( false );
	const [ generation, setGeneration ] = useState( 0 );
	useEffect( () => {
		let active = true;
		run( 'list-link-page-tabs', { link_page_id: pageId }, true ).then(
			( result ) => {
				if ( active ) {
					setLayout( result );
					setLoadedSnapshot( linksSnapshot );
					setError( '' );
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
	}, [ pageId, linksSnapshot ] );
	const tabs = layout?.tabs || [];
	const feeds = ( layout?.sections || [] ).filter(
		( section ) => 'feed' === section.type
	);
	const sources = config.sources || [];
	const blocked = dirty || busy || linksSnapshot !== loadedSnapshot;
	const mutate = async ( name, input = {} ) => {
		if ( blocked ) {
			return null;
		}
		setBusy( true );
		setError( '' );
		try {
			const result = await runLayoutSave( () =>
				run( name, {
					link_page_id: pageId,
					...input,
				} )
			);
			if ( result ) {
				setLayout( result );
				setGeneration( ( previous ) => previous + 1 );
			}
			return result;
		} catch ( failure ) {
			setError( failure.message || 'Could not save page layout.' );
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
	// The draft supplies editable links, including new and removed sections.
	// Use stored tab order, then append the unassigned sections in page order.
	const links = linkSections.map( ( section, index ) => ( {
		...section,
		id: section.id || `legacy-${ index }`,
		linkIndex: index,
	} ) );
	const displayTabs = tabs.map( ( tab ) => ( {
		...tab,
		section_ids: [
			...tab.section_ids,
			...links
				.filter( ( section ) => section.tab_id === tab.id )
				.map( ( section ) => section.id ),
		],
	} ) );
	const sections = [ ...links, ...feeds ];
	const storedOrder = new Map(
		( layout?.sections || [] ).map( ( section, index ) => [
			section.id,
			index,
		] )
	);
	// Manual sections have their own draft order. Keep the feed slots in the
	// stored order when projecting unassigned sections onto the default tab.
	const ordered = [ ...sections ].sort(
		( a, b ) =>
			( storedOrder.get( a.id ) ?? Infinity ) -
			( storedOrder.get( b.id ) ?? Infinity )
	);
	const manualSlots = ordered
		.map( ( section, index ) =>
			section.linkIndex === undefined ? -1 : index
		)
		.filter( ( index ) => index !== -1 );
	manualSlots.forEach( ( slot, index ) => {
		ordered[ slot ] = links[ index ];
	} );
	const byId = new Map(
		sections.map( ( section ) => [ section.id, section ] )
	);
	const shown = sectionIdsForTab( displayTabs, selectedIndex, ordered ).map(
		( id ) => byId.get( id )
	);
	const claimed = new Set(
		displayTabs.flatMap( ( tab ) => tab.section_ids )
	);
	const movable = shown.filter(
		( section ) =>
			section.linkIndex !== undefined && ! claimed.has( section.id )
	);
	if ( ! tabs.length && ! feeds.length ) {
		return (
			<>
				{ error && <p role="alert">{ error }</p> }
				{ renderLegacy() }
			</>
		);
	}
	return (
		<div className="ec-tab ec-tab--links ec-lpe-layout" aria-busy={ busy }>
			{ !! tabs.length && (
				<TabBar
					tabs={ tabs }
					selected={ activeTab?.id || null }
					presets={ config.presets }
					disabled={ blocked }
					onSelect={ ( id ) => {
						setSelected( id );
						setPicking( false );
					} }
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
						! blocked &&
						confirmRemoval(
							'Remove this tab? Its sections will stay on the page.'
						) &&
						mutate( 'delete-link-page-tab', { tab_id: tabId } )
					}
				/>
			) }
			{ dirty && (
				<p className="notice notice-info" role="status">
					Save your Link Page changes before editing tabs or feeds.
				</p>
			) }
			{ ! dirty && ! error && linksSnapshot !== loadedSnapshot && (
				<p role="status">Refreshing tabs and feeds…</p>
			) }
			{ error && (
				<p className="notice notice-error" role="alert">
					{ error }
				</p>
			) }
			<section
				className="ec-lpe-layout__sections"
				aria-label={
					activeTab ? `Sections on ${ activeTab.label }` : 'Sections'
				}
			>
				{ ! shown.length && <p>No sections on this tab yet.</p> }
				<ul className="ec-lpe-section-list">
					{ shown.map( ( section ) => {
						if ( section.linkIndex !== undefined ) {
							const position = movable.indexOf( section );
							return (
								<li key={ section.id }>
									{ renderLinkSection( section.linkIndex, {
										merged: true,
										up:
											position > 0
												? movable[ position - 1 ]
														.linkIndex
												: undefined,
										down:
											position >= 0
												? movable[ position + 1 ]
														?.linkIndex
												: undefined,
									} ) }
								</li>
							);
						}
						return (
							<FeedSection
								key={ `${ section.id }-${ generation }` }
								section={ section }
								sources={ sources }
								disabled={ blocked }
								save={ ( fields ) =>
									mutate(
										'update-link-page-feed-section',
										fields
									)
								}
								remove={ () =>
									! blocked &&
									confirmRemoval( 'Remove this section?' ) &&
									mutate( 'remove-link-page-feed-section', {
										section_id: section.id,
									} )
								}
							/>
						);
					} ) }
				</ul>
				{ picking ? (
					<SourcePicker
						sources={ sources }
						disabled={ blocked }
						heading="Choose a section source"
						onCancel={ () => setPicking( false ) }
						extraCard={
							<li>
								<button
									type="button"
									className="ec-surface-card ec-lpe-source-card"
									disabled={ ! canAddLinkSection }
									onClick={ () => {
										addLinkSection( activeTab?.id );
										setPicking( false );
									} }
								>
									<strong>Links</strong>
								</button>
							</li>
						}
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
								}
							);
							if ( result ) {
								setPicking( false );
							}
						} }
					/>
				) : (
					<button
						type="button"
						className="button-secondary button-small"
						onClick={ () => setPicking( true ) }
					>
						Add section
					</button>
				) }
			</section>
		</div>
	);
}
