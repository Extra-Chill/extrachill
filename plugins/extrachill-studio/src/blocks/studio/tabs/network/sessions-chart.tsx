/**
 * Sessions-over-time chart — GA4 daily sessions line.
 *
 * Reads GET /extrachill/v1/analytics/sessions, the team-readable GA4 report.
 */
/**
 * WordPress dependencies
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import type { ReactElement } from 'react';

/**
 * Internal dependencies
 */
import { studioAnalyticsApi } from '../../app/client';
import type { SessionsResponse } from '../../types/analytics';
import type { AnalyticsDateRange } from '../../types/date-range';
import { ChartCard, type ChartCardState } from './chart-card';
import { ChartCanvas } from './chart-canvas';
import type { ChartConfiguration } from './chart-loader';

interface SessionsChartProps {
	/** Empty means the full GA property; otherwise scope to one network host. */
	host?: string;
	dateRange: AnalyticsDateRange;
}

export const SessionsChart = ( {
	host = '',
	dateRange,
}: SessionsChartProps ): ReactElement => {
	const [ data, setData ] = useState< SessionsResponse | null >( null );
	const [ state, setState ] = useState< ChartCardState >( 'loading' );
	const [ errorMessage, setErrorMessage ] = useState( '' );
	const rangeDescription = host
		? __(
				'GA4 daily sessions for the selected site, over the selected range.',
				'extrachill-studio'
		  )
		: __(
				'GA4 daily sessions across the network, over the selected range.',
				'extrachill-studio'
		  );

	useEffect( () => {
		let cancelled = false;
		setState( 'loading' );
		setErrorMessage( '' );

		studioAnalyticsApi
			.getSessions( {
				hostname: host,
				start_date: dateRange.startDate,
				end_date: dateRange.endDate,
			} )
			.then( ( response ) => {
				if ( cancelled ) {
					return;
				}
				if ( ! response || response.success === false ) {
					// A structured non-success (e.g. GA unconfigured) is a
					// coverage gap, not a hard error — treat as not-instrumented.
					setState( 'notInstrumented' );
					return;
				}
				setData( response );
				const rows = response.results ?? [];
				setState( rows.length > 0 ? 'ready' : 'empty' );
			} )
			.catch( ( error: unknown ) => {
				if ( cancelled ) {
					return;
				}
				setErrorMessage( ( error as Error )?.message || '' );
				setState( 'error' );
			} );

		return () => {
			cancelled = true;
		};
	}, [ dateRange.endDate, dateRange.startDate, host ] );

	const configuration = useMemo< ChartConfiguration | null >( () => {
		const rows = [ ...( data?.results ?? [] ) ].sort( ( a, b ) =>
			String( a.date ?? '' ).localeCompare( String( b.date ?? '' ) )
		);
		if ( rows.length === 0 ) {
			return null;
		}

		return {
			type: 'line',
			data: {
				labels: rows.map( ( r ) => {
					const date = String( r.date ?? '' );
					return date.length === 8
						? `${ date.slice( 4, 6 ) }/${ date.slice( 6, 8 ) }`
						: date;
				} ),
				datasets: [
					{
						label: __( 'Sessions', 'extrachill-studio' ),
						data: rows.map( ( r ) => Number( r.sessions ?? 0 ) ),
						borderColor: 'rgba(60, 132, 206, 1)',
						backgroundColor: 'rgba(60, 132, 206, 0.2)',
						fill: true,
						tension: 0.3,
					},
				],
			},
			options: {
				responsive: true,
				maintainAspectRatio: false,
				plugins: { legend: { display: false } },
				scales: { y: { beginAtZero: true } },
			},
		};
	}, [ data ] );

	return (
		<ChartCard
			title={ __( 'Sessions over time', 'extrachill-studio' ) }
			description={ rangeDescription }
			state={ state }
			errorMessage={ errorMessage }
			emptyMessage={ __(
				'No GA4 sessions returned for this window.',
				'extrachill-studio'
			) }
		>
			{ configuration ? (
				<ChartCanvas
					configuration={ configuration }
					ariaLabel={ __(
						'Daily sessions line chart',
						'extrachill-studio'
					) }
				/>
			) : null }
		</ChartCard>
	);
};

export default SessionsChart;
