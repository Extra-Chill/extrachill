<?php
/**
 * Ticket spreadsheet import: bring another ticket vendor's buyers onto the door list.
 *
 * A venue moving to Extra Chill may still have a show on sale at another
 * ticketing service (Eventbrite, Wholly Ticket, ...). The host downloads that
 * vendor's buyer spreadsheet (CSV) and uploads it here; each ticket becomes
 * an account-less pass on the door list labeled with its source, e.g.
 * "Wholly Ticket", so the door checks everyone in by name.
 *
 * Name and quantity columns are detected from common headers, so any vendor
 * export works; the vendor choice only sets the door label. A buyer holding
 * more than one ticket gets grouped "+N" companion passes ("Mike", "Mike +1").
 *
 * Nothing is emailed and no email address or phone number is stored: the
 * buyers already hold their tickets. Re-importing a newer spreadsheet only
 * adds new tickets, and fills in the vendor barcode (extrachill#2355) on
 * tickets imported before barcodes were stored, so the door can scan them.
 * Uploading the same file again under another vendor label adds nothing
 * either (extrachill#2370): a ticket whose barcode is already on the show,
 * or whose key under another label is already there for the same name, is
 * already listed.
 *
 * Each vendor's buyers go on their own named door list (extrachill#2221),
 * the vendor label ("Wholly Ticket"), the same way add-guest-list-names
 * puts a batch on `list`, so the host screen shows each source as its own
 * collapsible A to Z section after the guest list.
 *
 * @package ExtraChillEvents
 */

use ExtraChillEvents\Core\RsvpPassesTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Idempotency-key prefix marking passes imported from Eventbrite. */
const EXTRACHILL_EVENTS_EVENTBRITE_KEY_PREFIX = 'eventbrite:';

/** Largest attendee report accepted, in bytes. */
const EXTRACHILL_EVENTS_EVENTBRITE_MAX_BYTES = 2097152;

/** Most tickets one spreadsheet row can expand into. */
const EXTRACHILL_EVENTS_TICKET_IMPORT_MAX_QUANTITY = 50;

/** How many leading lines are searched for the header row (extrachill#2360). */
const EXTRACHILL_EVENTS_TICKET_IMPORT_HEADER_SCAN_LINES = 10;

/**
 * Ticket vendors a spreadsheet can be imported from.
 *
 * Each vendor's key prefix marks its passes, so the door list can show the
 * source label and re-imports stay idempotent per vendor.
 *
 * @return array<string, array{label: string, prefix: string}>
 */
function extrachill_events_ticket_import_vendors(): array {
	return array(
		'eventbrite'    => array(
			'label'  => __( 'Eventbrite', 'extrachill-events' ),
			'prefix' => EXTRACHILL_EVENTS_EVENTBRITE_KEY_PREFIX,
		),
		'wholly_ticket' => array(
			'label'  => __( 'Wholly Ticket', 'extrachill-events' ),
			'prefix' => 'wholly_ticket:',
		),
		'spreadsheet'   => array(
			'label'  => __( 'Imported', 'extrachill-events' ),
			'prefix' => 'spreadsheet:',
		),
	);
}

/**
 * Which vendor a pass row was imported from.
 *
 * @param array $pass Pass row.
 * @return string Vendor key, or '' when the pass was not imported.
 */
function extrachill_events_pass_import_vendor( array $pass ): string {
	$key = (string) ( $pass['idempotency_key'] ?? '' );
	foreach ( extrachill_events_ticket_import_vendors() as $vendor => $definition ) {
		if ( 0 === strpos( $key, $definition['prefix'] ) ) {
			return $vendor;
		}
	}
	return '';
}

/**
 * Door list source label for an imported pass ("Wholly Ticket").
 *
 * @param array $pass Pass row.
 * @return string '' when the pass was not imported.
 */
function extrachill_events_pass_import_source_label( array $pass ): string {
	$vendor = extrachill_events_pass_import_vendor( $pass );
	return '' === $vendor ? '' : extrachill_events_ticket_import_vendors()[ $vendor ]['label'];
}

/**
 * Named door list a vendor's imported buyers go on (extrachill#2221): the
 * vendor label, e.g. "Wholly Ticket", so each source is its own host screen
 * section instead of joining the guest list.
 *
 * @param string $vendor Vendor key from extrachill_events_ticket_import_vendors().
 * @return string '' for an unknown vendor.
 */
function extrachill_events_ticket_import_door_list( string $vendor ): string {
	$vendors = extrachill_events_ticket_import_vendors();
	if ( ! isset( $vendors[ $vendor ] ) ) {
		return '';
	}
	$label = (string) $vendors[ $vendor ]['label'];

	return function_exists( 'extrachill_events_normalize_door_list_name' ) ? extrachill_events_normalize_door_list_name( $label ) : $label;
}

/**
 * Which ticket vendor a spreadsheet came from, read from its headers
 * (extrachill#2231), so Import list can send a buyer spreadsheet to the
 * ticket list import with no vendor to pick.
 *
 * - Eventbrite: its own fee columns, or "Attendee #" with "Attendee Status".
 * - Wholly Ticket: "wholly" in the headers.
 * - Any other buyer spreadsheet (an order, ticket, quantity or status
 *   column next to a name column): 'spreadsheet', labeled "Imported".
 * - A plain list of names: '' (Import list adds it as names).
 *
 * @param string $csv Spreadsheet contents.
 * @return string Vendor key from extrachill_events_ticket_import_vendors(), or ''.
 */
function extrachill_events_detect_ticket_import_vendor( string $csv ): string {
	$csv = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
	$csv = str_replace( array( "\r\n", "\r" ), "\n", $csv );
	// A report title above the header row (extrachill#2360) may name the
	// vendor; the header row itself is found past it.
	$title_line = strtolower( (string) strtok( ltrim( $csv, "\n" ), "\n" ) );
	$first_line = strtolower( (string) strtok( ltrim( extrachill_events_ticket_import_from_header_row( $csv ), "\n" ), "\n" ) );
	if ( '' === trim( $first_line ) ) {
		return '';
	}
	$header = array_map( static fn( $cell ) => trim( (string) preg_replace( '/\s+/', ' ', (string) $cell ) ), str_getcsv( $first_line, extrachill_events_ticket_import_delimiter( $first_line ), '"', '' ) );
	if ( $title_line !== $first_line ) {
		$first_line = $title_line . ' ' . $first_line;
	}

	if ( false !== strpos( $first_line, 'eventbrite' ) || ( in_array( 'attendee #', $header, true ) && in_array( 'attendee status', $header, true ) ) ) {
		return 'eventbrite';
	}
	if ( false !== strpos( $first_line, 'wholly' ) ) {
		return 'wholly_ticket';
	}

	$has_name   = (bool) array_intersect( $header, array( 'name', 'first name', 'last name', 'full name', 'buyer', 'buyer name', 'purchaser', 'purchaser name', 'customer', 'customer name', 'attendee', 'attendee name', 'ticket holder', 'ticket holder name' ) );
	$has_ticket = (bool) array_filter(
		$header,
		static fn( $cell ) => 1 === preg_match( '/\b(order|ticket|tickets|qty|quantity|confirmation|barcode|status)\b/', $cell )
	);

	return $has_name && $has_ticket ? 'spreadsheet' : '';
}

/**
 * Whether a pass row came from an Eventbrite import.
 *
 * @param array $pass Pass row.
 * @return bool
 */
function extrachill_events_pass_is_eventbrite_import( array $pass ): bool {
	return 'eventbrite' === extrachill_events_pass_import_vendor( $pass );
}

/**
 * Header names a buyer name column goes by, matched lower case with single
 * spaces: first name, last name, and full name columns.
 *
 * @return array{first: string[], last: string[], full: string[]}
 */
function extrachill_events_ticket_import_name_headers(): array {
	return array(
		'first' => array( 'first name', 'attendee first name', 'buyer first name', 'purchaser first name', 'customer first name', 'ticket holder first name', 'billing first name', 'firstname', 'first' ),
		'last'  => array( 'last name', 'attendee last name', 'buyer last name', 'purchaser last name', 'customer last name', 'ticket holder last name', 'billing last name', 'lastname', 'last' ),
		'full'  => array( 'name', 'attendee name', 'full name', 'buyer name', 'buyer', 'purchaser name', 'purchaser', 'customer name', 'customer', 'ticket holder name', 'ticket holder', 'holder name', 'guest name', 'billing name', 'attendee' ),
	);
}

/**
 * The delimiter a spreadsheet line uses: comma unless it holds more
 * semicolons or tabs.
 *
 * @param string $line One line of the file.
 * @return string
 */
function extrachill_events_ticket_import_delimiter( string $line ): string {
	$delimiter = ',';
	foreach ( array( ';', "\t" ) as $candidate ) {
		if ( substr_count( $line, $candidate ) > substr_count( $line, $delimiter ) ) {
			$delimiter = $candidate;
		}
	}
	return $delimiter;
}

/**
 * A spreadsheet from its header row on (extrachill#2360).
 *
 * Some exports put a report title ("Wholly Ticket Order Report") or blank
 * lines above the real header row. The first lines (up to
 * EXTRACHILL_EVENTS_TICKET_IMPORT_HEADER_SCAN_LINES) are checked for the
 * first one holding a recognizable buyer name column (or the column the
 * host named); everything above it is dropped. With no such line the file
 * comes back as it was, so the first line stays the header and the
 * importer's "which column has the buyer names" error still shows.
 *
 * @param string $csv         Spreadsheet contents, "\n" line endings.
 * @param string $name_column Optional header of the column holding buyer names.
 * @return string
 */
function extrachill_events_ticket_import_from_header_row( string $csv, string $name_column = '' ): string {
	$lines  = explode( "\n", $csv );
	$wanted = '' !== trim( $name_column )
		? array( strtolower( (string) preg_replace( '/\s+/', ' ', trim( $name_column ) ) ) )
		: array_merge( extrachill_events_ticket_import_name_headers()['first'], extrachill_events_ticket_import_name_headers()['full'] );

	$limit = min( count( $lines ), EXTRACHILL_EVENTS_TICKET_IMPORT_HEADER_SCAN_LINES );
	for ( $i = 0; $i < $limit; $i++ ) {
		$line = $lines[ $i ];
		if ( '' === trim( $line ) ) {
			continue;
		}
		$cells = array_map(
			static fn( $cell ) => strtolower( trim( (string) preg_replace( '/\s+/', ' ', (string) $cell ) ) ),
			str_getcsv( $line, extrachill_events_ticket_import_delimiter( $line ), '"', '' )
		);
		if ( array_intersect( $cells, $wanted ) ) {
			return implode( "\n", array_slice( $lines, $i ) );
		}
	}

	return $csv;
}

/**
 * Parse a ticket vendor's buyer spreadsheet into one entry per ticket.
 *
 * Header names are matched case-insensitively. A name comes from
 * "First Name" + "Last Name" or a single "Name"/"Buyer"-style column; when
 * neither is found the host names the column ($name_column). Rows whose
 * status says they are not attending (refunded, cancelled, transferred) are
 * skipped. With a per-ticket ID column ("Attendee #") each row is one
 * ticket, plus "+N" companions (keys "attendee:<id>:+N", no barcode) when
 * its quantity says it holds more (extrachill#2370); rows sharing an order
 * ref add only the order's shortfall (largest quantity on its rows minus
 * its rows), so a vendor repeating the order quantity on every ticket's
 * row never doubles up. Otherwise a row is "Qty"/"Tickets" tickets, the extra ones named
 * "<name> +1", "<name> +2", ... so the door groups them under the buyer.
 *
 * Comma, semicolon, and tab separated files are accepted.
 *
 * A barcode, QR or ticket number column (extrachill#2355) is kept on each
 * ticket, normalized, so the door can check the buyer in by scanning the
 * vendor ticket.
 *
 * @param string $csv         Spreadsheet contents.
 * @param string $name_column Optional header of the column holding buyer names.
 * @return array|WP_Error { tickets: array{key: string, name: string, barcode: string}[], skipped: int }
 */
function extrachill_events_parse_ticket_spreadsheet( string $csv, string $name_column = '' ) {
	$csv = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
	$csv = str_replace( array( "\r\n", "\r" ), "\n", $csv );
	if ( '' === trim( $csv ) ) {
		return new WP_Error( 'ticket_import_empty', __( 'That file is empty.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	// A report title or blank lines above the real header row are preamble
	// (extrachill#2360).
	$csv = extrachill_events_ticket_import_from_header_row( $csv, $name_column );

	$first_line = (string) strtok( ltrim( $csv, "\n" ), "\n" );
	$delimiter  = extrachill_events_ticket_import_delimiter( $first_line );

	$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory CSV parse.
	if ( false === $handle ) {
		return new WP_Error( 'ticket_import_failed', __( 'The file could not be read.', 'extrachill-events' ), array( 'status' => 500 ) );
	}
	fwrite( $handle, ltrim( $csv, "\n" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory CSV parse.
	rewind( $handle );

	$raw_header = fgetcsv( $handle, 0, $delimiter, '"', '' );
	$raw_header = is_array( $raw_header ) ? array_map( static fn( $h ) => trim( (string) $h ), $raw_header ) : array();
	$header     = array_map( static fn( $h ) => strtolower( (string) preg_replace( '/\s+/', ' ', $h ) ), $raw_header );
	$column     = static function ( array $names ) use ( $header ) {
		foreach ( $names as $name ) {
			$index = array_search( $name, $header, true );
			if ( false !== $index ) {
				return $index;
			}
		}
		return null;
	};

	$first = null;
	$last  = null;
	$full  = null;
	if ( '' !== trim( $name_column ) ) {
		$full = $column( array( strtolower( (string) preg_replace( '/\s+/', ' ', trim( $name_column ) ) ) ) );
		if ( null === $full ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory CSV parse.
			return extrachill_events_ticket_import_name_column_error( $raw_header, $name_column );
		}
	} else {
		$names = extrachill_events_ticket_import_name_headers();
		$first = $column( $names['first'] );
		$last  = $column( $names['last'] );
		$full  = $column( $names['full'] );
	}
	$order = $column( array( 'order #', 'order number', 'order no', 'order no.', 'order id', 'order', 'confirmation #', 'confirmation number', 'confirmation code', 'confirmation' ) );
	// The per-ticket ID column keys each ticket ("attendee:<id>"). This list
	// never changes, so re-importing a file imported before keeps its keys.
	$attendee = $column( array( 'attendee #', 'attendee id', 'ticket #', 'ticket id', 'ticket number', 'barcode #', 'barcode' ) );
	// The value the vendor's ticket QR / barcode carries (extrachill#2355),
	// stored on the pass so the door can scan it: an explicit barcode or QR
	// column first, then the vendor's per-ticket number.
	$barcode  = $column( array( 'barcode', 'barcode #', 'barcode number', 'barcode no', 'barcode no.', 'barcode id', 'ticket barcode', 'ticket barcode #', 'qr code', 'qr', 'qr code value', 'qr value', 'ticket code', 'scan code', 'ticket #', 'ticket number', 'ticket no', 'ticket no.', 'ticket id', 'attendee #', 'attendee id' ) );
	$quantity = $column( array( 'quantity', 'qty', 'tickets', 'ticket quantity', 'ticket qty', 'number of tickets', '# of tickets', '# tickets', 'ticket count', 'total tickets' ) );
	$status   = $column( array( 'attendee status', 'order status', 'ticket status', 'status' ) );

	if ( null === $first && null === $full ) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory CSV parse.
		return extrachill_events_ticket_import_name_column_error( $raw_header );
	}

	$tickets     = array();
	$skipped     = 0;
	$entries     = array();
	$order_seen  = array();
	$name_seen   = array();
	$name_length = static fn( string $value ): string => function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 100 ) : substr( $value, 0, 100 );
	// Per order ref, for rows with a per-ticket ID (extrachill#2370): how many
	// such rows the file has (attending or not) and the largest quantity any
	// of them states, so a vendor repeating the order quantity on each
	// ticket's row adds no companions for tickets that have their own row.
	$ticket_rows    = array();
	$order_quantity = array();
	while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Standard CSV read loop.
		if ( array( null ) === $row || '' === trim( implode( '', $row ) ) ) {
			continue;
		}
		$cell = static fn( $index ) => null === $index ? '' : trim( (string) ( $row[ $index ] ?? '' ) );

		$count = (int) preg_replace( '/[^0-9]/', '', $cell( $quantity ) );
		$count = max( 1, min( EXTRACHILL_EVENTS_TICKET_IMPORT_MAX_QUANTITY, $count ) );

		$order_ref = $cell( $order );
		if ( '' !== $cell( $attendee ) && '' !== $order_ref ) {
			$ticket_rows[ $order_ref ]    = ( $ticket_rows[ $order_ref ] ?? 0 ) + 1;
			$order_quantity[ $order_ref ] = max( $order_quantity[ $order_ref ] ?? 0, $count );
		}

		$name  = null !== $first ? trim( $cell( $first ) . ' ' . $cell( $last ) ) : $cell( $full );
		$name  = trim( sanitize_text_field( $name ) );
		$name  = $name_length( $name );
		$state = strtolower( $cell( $status ) );
		if ( '' === $name || ( '' !== $state && 1 === preg_match( '/not attending|refund|cancel|transfer|delet|void/', $state ) ) ) {
			++$skipped;
			continue;
		}

		$entries[] = array(
			'name'     => $name,
			'attendee' => $cell( $attendee ),
			'barcode'  => RsvpPassesTable::normalize_vendor_barcode( $cell( $barcode ) ),
			'count'    => $count,
			'order'    => $order_ref,
		);
	}
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory CSV parse.

	foreach ( $entries as $entry ) {
		$name           = $entry['name'];
		$count          = $entry['count'];
		$order_ref      = $entry['order'];
		$ticket_barcode = $entry['barcode'];

		if ( '' !== $entry['attendee'] ) {
			$tickets[] = array(
				'key'     => 'attendee:' . $entry['attendee'],
				'name'    => $name,
				'barcode' => $ticket_barcode,
			);
			// A row holding more tickets than it has rows (Quantity 2 on one
			// barcode row) adds "+N" companions without a barcode
			// (extrachill#2370), keyed off the row's ticket ID so re-uploads
			// match. Within an order only the shortfall is added, once, on
			// the order's first attending row.
			if ( '' === $order_ref ) {
				$companions = $count - 1;
			} else {
				$companions                   = max( 0, ( $order_quantity[ $order_ref ] ?? 0 ) - ( $ticket_rows[ $order_ref ] ?? 0 ) );
				$order_quantity[ $order_ref ] = 0;
			}
			for ( $i = 1; $i <= $companions; $i++ ) {
				$tickets[] = array(
					'key'     => 'attendee:' . $entry['attendee'] . ':+' . $i,
					'name'    => $name . ' +' . $i,
					'barcode' => '',
				);
			}
			continue;
		}

		// Keys stay stable across re-uploads of a growing spreadsheet: an
		// order's tickets number on from earlier rows of the same order, and
		// order-less rows are keyed by the buyer's name and occurrence.
		if ( '' !== $order_ref ) {
			$base  = 'order:' . $order_ref;
			$start = $order_seen[ $order_ref ] ?? 0;
		} else {
			$name_key               = md5( strtolower( $name ) );
			$name_seen[ $name_key ] = ( $name_seen[ $name_key ] ?? 0 ) + 1;
			$base                   = 'row:' . $name_key . ( $name_seen[ $name_key ] > 1 ? '.' . $name_seen[ $name_key ] : '' );
			$start                  = 0;
		}
		for ( $i = 1; $i <= $count; $i++ ) {
			// A row-level barcode belongs to the row's first ticket.
			$tickets[] = array(
				'key'     => $base . ':' . ( $start + $i ),
				'name'    => 1 === $i ? $name : $name . ' +' . ( $i - 1 ),
				'barcode' => 1 === $i ? $ticket_barcode : '',
			);
		}
		if ( '' !== $order_ref ) {
			$order_seen[ $order_ref ] = $start + $count;
		}
	}

	return array(
		'tickets' => $tickets,
		'skipped' => $skipped,
	);
}

/**
 * Error asking the host to pick the column that holds buyer names.
 *
 * @param string[] $columns     Headers found in the file.
 * @param string   $name_column Column the host asked for, when it was not found.
 * @return WP_Error
 */
function extrachill_events_ticket_import_name_column_error( array $columns, string $name_column = '' ): WP_Error {
	$columns = array_values( array_filter( $columns, static fn( $c ) => '' !== $c ) );
	$listed  = array() === $columns ? __( 'none', 'extrachill-events' ) : implode( ', ', array_slice( $columns, 0, 30 ) );
	if ( '' === $name_column ) {
		/* translators: %s: comma-separated column headers found in the file. */
		$message = sprintf( __( 'We couldn\'t tell which column has the buyer names. Columns in this file: %s. Type the one with names in "Name column" and upload again.', 'extrachill-events' ), $listed );
	} else {
		/* translators: 1: requested column, 2: comma-separated column headers found in the file. */
		$message = sprintf( __( 'There is no "%1$s" column in this file. Columns in this file: %2$s.', 'extrachill-events' ), sanitize_text_field( $name_column ), $listed );
	}

	return new WP_Error(
		'ticket_import_name_column_required',
		$message,
		array(
			'status'  => 400,
			'columns' => $columns,
		)
	);
}

/**
 * Parse an Eventbrite attendee report (Eventbrite preset of the spreadsheet parser).
 *
 * @param string $csv Report contents.
 * @return array|WP_Error
 */
function extrachill_events_parse_eventbrite_attendees( string $csv ) {
	return extrachill_events_parse_ticket_spreadsheet( $csv );
}

/**
 * Send consent-filtered venue confirmation requests, never door passes.
 * Missing or unfamiliar consent values fail closed. Counts are per CSV row;
 * duplicate eligible emails in the same file receive only one request.
 */
function extrachill_events_import_eventbrite_venue_list( int $event_id, string $csv ) {
	if ( strlen( $csv ) > EXTRACHILL_EVENTS_EVENTBRITE_MAX_BYTES ) {
		return new WP_Error( 'eventbrite_import_too_large', 'That file is too large.', array( 'status' => 413 ) );
	}
	$venues = wp_get_post_terms( $event_id, 'venue' );
	if ( is_wp_error( $venues ) || 1 !== count( $venues ) ) {
		return new WP_Error( 'eventbrite_venue_required', 'The event must have exactly one venue.', array( 'status' => 400 ) );
	}
	$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory CSV.
	if ( false === $handle ) {
		return new WP_Error( 'eventbrite_import_failed', 'The file could not be read.', array( 'status' => 500 ) );
	}
	fwrite( $handle, (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory CSV.
	rewind( $handle );
	$header  = fgetcsv( $handle, 0, ',', '"', '' );
	$header  = is_array( $header ) ? array_map( static fn( $value ) => strtolower( trim( $value ) ), $header ) : array();
	$email   = array_search( 'email', $header, true );
	$consent = array_search( 'wants organizer email', $header, true );
	if ( false === $consent ) {
		$consent = array_search( 'email opt-in', $header, true );
	}
	$unsubscribed = array_search( 'unsubscribed', $header, true );
	if ( false === $email || false === $consent || false === $unsubscribed ) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory CSV.
		return new WP_Error( 'eventbrite_consent_columns_required', 'Nobody imported: venue-list import requires Email, Wants Organizer Email (or Email Opt-In), and Unsubscribed columns. Export a report containing explicit consent; attendee reports without these fields cannot be used.', array( 'status' => 400 ) );
	}
	$result = array(
		'imported'             => 0,
		'skipped_no_consent'   => 0,
		'skipped_unsubscribed' => 0,
		'already_subscribed'   => 0,
		'skipped_duplicate'    => 0,
		'failed'               => 0,
	);
	$seen   = array();
	while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- CSV loop.
		if ( array( null ) === $row ) {
			continue;
		}
		$cell = static fn( $index ) => strtolower( trim( (string) ( $row[ $index ] ?? '' ) ) );
		if ( in_array( $cell( $unsubscribed ), array( 'yes', 'true', '1' ), true ) ) {
			++$result['skipped_unsubscribed'];
			continue;
		}
		if ( ! in_array( $cell( $consent ), array( 'yes', 'true', '1' ), true ) || ! in_array( $cell( $unsubscribed ), array( 'no', 'false', '0' ), true ) ) {
			++$result['skipped_no_consent'];
			continue;
		}
		$address = $cell( $email );
		if ( ! is_email( $address ) ) {
			++$result['failed'];
			continue;
		}
		if ( isset( $seen[ $address ] ) ) {
			++$result['skipped_duplicate'];
			continue;
		}
		$seen[ $address ] = true;
		$user             = get_user_by( 'email', $address );
		$definition       = extrachill_events_digest_scope( 'venue' );
		$status           = $user ? extrachill_users_entity_subscription_status( $user->ID, $definition['entity'], $definition['taxonomy'], $venues[0]->slug ) : array();
		if ( ! is_wp_error( $status ) && ! empty( $status['subscribed'] ) ) {
			++$result['already_subscribed'];
			continue;
		}
		$request = extrachill_events_guest_subscribe_local_scene_digest( $venues[0]->slug, $address, array( 'eventbrite_import' => true ), 'venue' );
		++$result[ is_wp_error( $request ) ? 'failed' : 'imported' ];
	}
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory CSV.
	return $result;
}

/**
 * Import a ticket vendor's buyer spreadsheet onto an event's door list.
 *
 * @param int    $event_id     Event post ID.
 * @param string $csv          Spreadsheet contents.
 * @param int    $host_user_id Host running the import.
 * @param string $vendor       Vendor key from extrachill_events_ticket_import_vendors().
 * @param string $mode         door_list, or venue_list for consent-filtered venue confirmations.
 * @param string $name_column  Optional header of the column holding buyer names.
 * @return array|WP_Error Door list: { added: int, already_listed: int, skipped: int }.
 *                        Passes go on the vendor's named door list (extrachill_events_ticket_import_door_list()).
 */
function extrachill_events_import_ticket_spreadsheet( int $event_id, string $csv, int $host_user_id, string $vendor = 'eventbrite', string $mode = 'door_list', string $name_column = '' ) {
	$vendors = extrachill_events_ticket_import_vendors();
	if ( ! isset( $vendors[ $vendor ] ) ) {
		return new WP_Error( 'invalid_import_vendor', __( 'Choose where the spreadsheet came from.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	if ( 'venue_list' === $mode ) {
		return extrachill_events_import_eventbrite_venue_list( $event_id, $csv );
	}
	if ( 'door_list' !== $mode ) {
		return new WP_Error( 'invalid_import_mode', 'Choose door_list or venue_list.', array( 'status' => 400 ) );
	}
	if ( ! extrachill_events_perk_enabled( $event_id ) ) {
		return new WP_Error( 'guest_list_unavailable', __( 'Turn on the guest list and save before importing, so there is a door list to add them to.', 'extrachill-events' ), array( 'status' => 409 ) );
	}
	if ( strlen( $csv ) > EXTRACHILL_EVENTS_EVENTBRITE_MAX_BYTES ) {
		return new WP_Error( 'ticket_import_too_large', __( 'That file is too large. Export only this show\'s buyers.', 'extrachill-events' ), array( 'status' => 413 ) );
	}

	$parsed = extrachill_events_parse_ticket_spreadsheet( $csv, $name_column );
	if ( is_wp_error( $parsed ) ) {
		return $parsed;
	}

	$result    = array(
		'added'          => 0,
		'already_listed' => 0,
		'skipped'        => (int) $parsed['skipped'],
	);
	$door_list = extrachill_events_ticket_import_door_list( $vendor );
	foreach ( $parsed['tickets'] as $ticket ) {
		$key = substr( $vendors[ $vendor ]['prefix'] . $event_id . ':' . $ticket['key'], 0, 191 );
		// The same file uploaded under another vendor label is the same
		// tickets (extrachill#2370): its keys differ only in the prefix.
		$aliases = array();
		foreach ( $vendors as $other => $definition ) {
			if ( $other !== $vendor ) {
				$aliases[] = substr( $definition['prefix'] . $event_id . ':' . $ticket['key'], 0, 191 );
			}
		}
		$status = RsvpPassesTable::import_external_pass( $event_id, $ticket['name'], $key, $host_user_id, $door_list, (string) ( $ticket['barcode'] ?? '' ), $aliases );
		if ( 'added' === $status ) {
			++$result['added'];
		} elseif ( 'exists' === $status ) {
			++$result['already_listed'];
		} else {
			++$result['skipped'];
		}
	}

	if ( $result['added'] > 0 && function_exists( 'extrachill_cache_purge_post' ) ) {
		extrachill_cache_purge_post( $event_id );
	}

	return $result;
}

/**
 * Import an Eventbrite attendee report onto an event's door list.
 *
 * @param int    $event_id     Event post ID.
 * @param string $csv          Report contents.
 * @param int    $host_user_id Host running the import.
 * @param string $mode         door_list or venue_list.
 * @return array|WP_Error { added: int, already_listed: int, skipped: int }
 */
function extrachill_events_import_eventbrite_attendees( int $event_id, string $csv, int $host_user_id, string $mode = 'door_list' ) {
	return extrachill_events_import_ticket_spreadsheet( $event_id, $csv, $host_user_id, 'eventbrite', $mode );
}
