/**
 * External dependencies
 */
import type { ReactElement } from 'react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Tabs } from '@extrachill/components';

/**
 * Internal dependencies
 */
import type { StudioPaneProps } from '../../types/studio';
import ClaimsQueue from './claims';

interface Submission {
	id: number;
	title: string;
	author: string;
	submitted_at: string;
	modified_gmt: string;
	edit_url?: string;
	content?: string;
	featured_image?: string;
	categories?: string[];
	tags?: string[];
	guidelines_acknowledged?: boolean;
}

export const guidelinesLabel = ( row: Pick< Submission, 'guidelines_acknowledged' > ): string =>
	row.guidelines_acknowledged
		? __( 'Guidelines agreed', 'extrachill-studio' )
		: __( 'Guidelines not agreed', 'extrachill-studio' );

const run = < T, >( action: string, input: Record< string, unknown > = {} ): Promise< T > =>
	apiFetch( {
		path: `/wp-abilities/v1/abilities/extrachill/${ action }-review-submissions/run?${ new URLSearchParams( { input: JSON.stringify( input ) } ).toString() }`,
		method: 'GET',
	} );

type ReviewQueue = 'submissions' | 'claims';

/**
 * Review tab: article submissions and team claims, each shown only to users
 * who may review it, with a Submissions | Claims switch when both are open.
 *
 * @param root0         Pane props.
 * @param root0.context Studio block context.
 */
export default function ReviewPane( { context }: StudioPaneProps ): ReactElement | null {
	const queues: { id: ReviewQueue; label: string }[] = [];
	if ( context.canReviewSubmissions ) {
		queues.push( { id: 'submissions', label: __( 'Submissions', 'extrachill-studio' ) } );
	}
	if ( context.canReviewClaims ) {
		queues.push( { id: 'claims', label: __( 'Claims', 'extrachill-studio' ) } );
	}
	const [ queue, setQueue ] = useState< ReviewQueue >(
		context.canReviewClaims && ( context.focusClaimId || ! context.canReviewSubmissions ) ? 'claims' : 'submissions'
	);

	if ( ! queues.length ) {
		return null;
	}
	const active = queues.some( ( item ) => item.id === queue ) ? queue : queues[ 0 ].id;

	return <>
		{ queues.length > 1 && <Tabs
			tabs={ queues }
			active={ active }
			onChange={ ( id: string ) => setQueue( id as ReviewQueue ) }
		/> }
		{ 'claims' === active
			? <ClaimsQueue focusClaimId={ context.focusClaimId } />
			: <SubmissionsQueue /> }
	</>;
}

function SubmissionsQueue(): ReactElement {
	const [ rows, setRows ] = useState< Submission[] >( [] );
	const [ article, setArticle ] = useState< Submission | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let active = true;
		run< Submission[] >( 'list' ).then( ( result ) => {
			if ( active ) {
				setRows( result );
			}
		} ).catch( () => {
			if ( active ) {
				setError( __( 'Unable to load submissions.', 'extrachill-studio' ) );
			}
		} ).finally( () => {
			if ( active ) {
				setLoading( false );
			}
		} );
		return () => { active = false; };
	}, [] );

	const open = async ( id: number ): Promise< void > => {
		setLoading( true );
		setError( '' );
		try {
			setArticle( await run< Submission >( 'read', { id } ) );
		} catch {
			setError( __( 'This submission is unavailable.', 'extrachill-studio' ) );
		} finally {
			setLoading( false );
		}
	};

	let body: ReactElement;
	if ( loading ) {
		body = <p role="status">{ __( 'Loading…', 'extrachill-studio' ) }</p>;
	} else if ( article ) {
		body = <>
			<button type="button" className="button-secondary button-small" onClick={ () => setArticle( null ) }>{ __( 'Back to submissions', 'extrachill-studio' ) }</button>
			<article className="ec-surface-card ec-card-padding">
				<h2>{ article.title }</h2>
				<p>{ article.author } · { article.submitted_at || article.modified_gmt } · { guidelinesLabel( article ) }</p>
				{ article.featured_image && <img src={ article.featured_image } alt="" /> }
				<p>{ [ ...( article.categories || [] ), ...( article.tags || [] ) ].join( ', ' ) }</p>
				<div className="entry-content" dangerouslySetInnerHTML={ { __html: article.content || '' } } />
				{ article.edit_url && <a className="button-primary button-medium" href={ article.edit_url }>{ __( 'Edit / publish on main', 'extrachill-studio' ) }</a> }
			</article>
		</>;
	} else if ( rows.length ) {
		body = <ul>{ rows.map( ( row ) => <li key={ row.id }>
			<button type="button" className="button-tertiary button-small" onClick={ () => void open( row.id ) }>{ row.title }</button>
			<p>{ row.author } · { row.submitted_at || row.modified_gmt } · { guidelinesLabel( row ) }</p>
		</li> ) }</ul>;
	} else {
		body = <p>{ __( 'No pending submissions.', 'extrachill-studio' ) }</p>;
	}

	return <section aria-label={ __( 'Review submissions', 'extrachill-studio' ) }>
		{ error && <div className="notice notice-error" role="alert"><p>{ error }</p></div> }
		{ body }
	</section>;
}
