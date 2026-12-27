/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import { DataTable, type DataTableColumn } from '@extrachill/components';
import type { ReactElement } from 'react';

type Article = {
	id: number;
	title: string;
	status_label: string;
	date: string;
	views?: number;
	url?: string;
};

type ArticlePage = {
	articles: Article[];
	has_more: boolean;
};

const columns: DataTableColumn< Article >[] = [
	{
		key: 'title',
		label: __( 'Title', 'extrachill-studio' ),
		width: '38%',
		render: ( _, article ) => {
			const title = article.title || __( '(Untitled)', 'extrachill-studio' );
			return article.url ? <a href={ article.url }>{ title }</a> : title;
		},
	},
	{ key: 'status_label', label: __( 'Status', 'extrachill-studio' ), width: '22%' },
	{ key: 'date', label: __( 'Date', 'extrachill-studio' ) },
	{
		key: 'views',
		label: __( 'Views', 'extrachill-studio' ),
		width: '16%',
		render: ( _, article ) => article.views?.toLocaleString(),
	},
];

/** Read-only article list, refreshed each time the pane opens. */
export default function MyArticlesPane(): ReactElement {
	const [ articles, setArticles ] = useState< Article[] >( [] );
	const [ request, setRequest ] = useState( { page: 1 } );
	const [ hasMore, setHasMore ] = useState( false );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( false );

	useEffect( () => {
		let active = true;
		apiFetch< ArticlePage >( {
			path: `/extrachill/v1/studio/my-articles?page=${ request.page }`,
		} ).then( ( result ) => {
			if ( ! active ) {
				return;
			}
			if ( ! Array.isArray( result?.articles ) ) {
				setError( true );
				return;
			}
			setArticles( ( current ) => {
				const ids = new Set( current.map( ( article ) => article.id ) );
				return [ ...current, ...result.articles.filter( ( article ) => ! ids.has( article.id ) ) ];
			} );
			setHasMore( result.has_more );
		} ).catch( () => {
			if ( active ) {
				setError( true );
			}
		} ).finally( () => {
			if ( active ) {
				setLoading( false );
			}
		} );
		return () => { active = false; };
	}, [ request ] );

	return <section className="ec-studio-pane ec-studio-my-articles" aria-label={ __( 'My Articles', 'extrachill-studio' ) }>
		{ ( articles.length > 0 || ( ! loading && ! error ) ) && <DataTable
			columns={ columns }
			data={ articles }
			emptyMessage={ __( 'Nothing here yet. Write your first piece in Blog.', 'extrachill-studio' ) }
		/> }
		{ loading && <p role="status">{ __( 'Loading articles…', 'extrachill-studio' ) }</p> }
		{ error && <p className="ec-studio-message ec-studio-message--error" role="alert">
			{ __( 'Unable to load articles.', 'extrachill-studio' ) }
		</p> }
		{ ! loading && ( hasMore || error ) && <div>
			<button type="button" className="button-secondary button-small" onClick={ () => {
				setRequest( { page: error ? request.page : request.page + 1 } );
				setLoading( true );
				setError( false );
			} }>
				{ error ? __( 'Try again', 'extrachill-studio' ) : __( 'Load more', 'extrachill-studio' ) }
			</button>
		</div> }
	</section>;
}
