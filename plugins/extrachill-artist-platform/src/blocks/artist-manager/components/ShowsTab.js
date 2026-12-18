/**
 * External dependencies
 */
import React from 'react';

export default function ShowsTab( { artistName, submitUrl, ticketSalesUrl } ) {
	if ( ! submitUrl ) {
		return null;
	}

	return (
		<div>
			<h2>Shows for { artistName }</h2>
			<p>
				Add your shows to Extra Chill Events. Include { artistName } in
				the lineup when submitting.
			</p>
			<h3>Add a show</h3>
			<p>Upload a flyer or enter the show details manually.</p>
			<a className="button-primary" href={ submitUrl }>
				Add a show
			</a>
			{ ticketSalesUrl && (
				<>
					<h3>Ticket sales</h3>
					<p>
						See who bought tickets to the shows you sell, refunds
						and totals, and open each show&apos;s door list to
						check people in.
					</p>
					<a className="button-2" href={ ticketSalesUrl }>
						See ticket sales
					</a>
				</>
			) }
			<h3>Import a recurring source</h3>
			<p>
				Have a calendar or another source for your shows? Set up a
				recurring import on Extra Chill Events.
			</p>
			<a
				className="button-secondary"
				href={ `${ submitUrl }#ec-event-source-import` }
			>
				Import a show source
			</a>
		</div>
	);
}
