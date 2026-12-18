/**
 * One-switch sections: registered section sources Extra Chill fills for the
 * page owner (Upcoming Shows, Shop, coverage). Free for every owner; nothing
 * to type. Each switch saves at once through
 * `extrachill/set-link-page-source-section`.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { run } from './page-layout';

/**
 * Plain-language status for one switch.
 *
 * @param {Object}  state         Source state from the list ability.
 * @param {boolean} state.enabled Whether the section is on the page.
 * @param {number}  state.count   Items available now (capped at 10).
 * @return {string} Status line.
 */
export const switchStatus = ( { enabled, count } ) => {
	const amount = count >= 10 ? '10+' : String( count );
	if ( enabled ) {
		return count
			? `On your page: ${ amount } showing.`
			: 'On. It appears on your page as soon as there is something to show.';
	}
	return count
		? `${ amount } ready to show.`
		: 'Nothing yet. Turn it on and it fills in by itself.';
};

export default function SourceSections( { pageId, sources, onSaved } ) {
	const [ states, setStates ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let current = true;
		setStates( null );
		setError( '' );
		run(
			'list-link-page-source-sections',
			{ link_page_id: pageId },
			true
		).then(
			( document ) => current && setStates( document.sources || [] ),
			( failure ) => {
				if ( current ) {
					setStates( [] );
					setError(
						failure?.message || 'Could not load these sections.'
					);
				}
			}
		);
		return () => {
			current = false;
		};
	}, [ pageId ] );

	const toggle = async ( id, enabled ) => {
		setBusy( id );
		setError( '' );
		try {
			const document = await run( 'set-link-page-source-section', {
				link_page_id: pageId,
				source: id,
				enabled,
			} );
			setStates( document.sources || [] );
			await onSaved?.();
		} catch ( failure ) {
			setError( failure?.message || 'Could not save that change.' );
		} finally {
			setBusy( '' );
		}
	};

	const byId = Object.fromEntries(
		( states || [] ).map( ( state ) => [ state.id, state ] )
	);
	const shown = sources.filter( ( source ) => byId[ source.id ] );

	return (
		<section className="ec-lpe-source-sections card">
			<h3>Show automatically</h3>
			<p className="ec-lpe-source-sections__intro">
				Extra Chill fills these in for you and keeps them up to date.
				There is nothing to type.
			</p>
			{ error && (
				<div className="notice notice-error" role="alert">
					<p>{ error }</p>
				</div>
			) }
			{ null === states && <p aria-live="polite">Loading…</p> }
			<ul className="ec-lpe-source-sections__list">
				{ shown.map( ( source ) => {
					const state = byId[ source.id ];
					const inputId = `ec-lpe-source-switch-${ pageId }-${ source.id }`;
					return (
						<li
							key={ source.id }
							className="ec-lpe-source-switch"
							data-source={ source.id }
						>
							<input
								id={ inputId }
								type="checkbox"
								role="switch"
								checked={ state.enabled }
								disabled={ !! busy }
								aria-describedby={ `${ inputId }-status` }
								onChange={ ( event ) =>
									toggle( source.id, event.target.checked )
								}
							/>
							<label htmlFor={ inputId }>
								{ source.icon && (
									<i
										className={ source.icon }
										aria-hidden="true"
									/>
								) }{ ' ' }
								<strong>{ source.label }</strong>
								{ source.description && (
									<span className="ec-lpe-source-switch__description">
										{ source.description }
									</span>
								) }
							</label>
							<p
								id={ `${ inputId }-status` }
								className="ec-lpe-source-switch__status"
								aria-live="polite"
							>
								{ busy === source.id
									? 'Saving…'
									: switchStatus( state ) }
							</p>
						</li>
					);
				} ) }
			</ul>
		</section>
	);
}
