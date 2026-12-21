<?php
/**
 * RSVP Perk Pass Storage
 *
 * One row per (event, user): the attendee's RSVP perk pass. Storage lives
 * here, in extrachill-events, because the perk/pass/redemption concept is an
 * Events product feature — attendance itself stays owned by extrachill-users
 * (extrachill-users#414/#415, ec_concert_tracking). This table only exists
 * for events that have a perk enabled; see inc/admin/event-perks.php.
 *
 * Pass codes are stored in plaintext, not hashed. This is a deliberate
 * choice, not an oversight: a pass code is a single-use, single-event,
 * instantly-revocable bearer token analogous to a boarding-pass barcode or a
 * PNR — not a password whose compromise threatens a reusable credential
 * elsewhere. The attendee legitimately needs the same code redisplayed on
 * page reload, in the confirmation email, and later in My Shows; hashing it
 * would require a parallel plaintext-recovery path that adds complexity
 * without a matching security benefit. Exposure is bounded by scope (one
 * event, one attendee), by revocation (unmarking Going kills the code
 * forever — a reactivated pass gets a fresh code, see issue_or_reactivate()),
 * and by single-use redemption (once redeemed, the code is dead).
 *
 * Owner passes (extrachill#1130, #1521) share this table and its code
 * namespace: a venue's or promoter's standing guest list pass is a row with
 * event_id 0 plus owner_type/owner_term_id. It never counts against any
 * event's spots (every count is scoped to one event_id), is never
 * `redeemed`, and checks in once per show through the pass check-ins table.
 * Revoking it (taking the person off the list) kills the code at once.
 *
 * @package ExtraChillEvents\Core
 * @since   0.69.0
 */

namespace ExtraChillEvents\Core;

defined( 'ABSPATH' ) || exit;

/** Owns the RSVP perk pass table: schema, issuance, revocation, redemption. */
final class RsvpPassesTable {

	/** Schema version. Bump when the CREATE TABLE definition changes. */
	const SCHEMA_VERSION = '13';

	/** Site option key that stores the installed schema version. */
	const VERSION_OPTION = 'extrachill_events_rsvp_passes_db_version';

	const STATUS_ACTIVE   = 'active';
	const STATUS_REVOKED  = 'revoked';
	const STATUS_REDEEMED = 'redeemed';

	/**
	 * A name an invited or requesting band submitted for the venue's OK
	 * (extrachill#1129). Holds no spot and never redeems.
	 */
	const STATUS_PENDING = 'pending';

	/** A submitted name the venue turned down. Dead forever; never redeems. */
	const STATUS_DENIED = 'denied';

	/**
	 * Ticket type a paid pass belongs to when its row has none: passes sold
	 * before ticket types existed (extrachill#1716), and single-price offers.
	 */
	const DEFAULT_TICKET_TYPE = 'general';

	/** Owner types of an owner pass, which are also the owning taxonomies. */
	const OWNER_VENUE    = 'venue';
	const OWNER_PROMOTER = 'promoter';

	/** Tables of the old standalone owner's list (schema 6-7), dropped by schema 8 when empty. */
	private const LEGACY_OWNER_TABLES = array( 'ec_owner_guest_list', 'ec_owner_guest_list_checkins' );

	/** Charset-safe alphabet for pass codes: no ambiguous 0/O/1/I/L. */
	private const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

	/** Random bytes consumed per code (75 bits of entropy at 5 bits/char). */
	private const CODE_BYTES = 15;

	/**
	 * Get the full table name. Site-scoped: this plugin is Network: false
	 * and runs only on events.extrachill.com.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'ec_event_rsvp_passes';
	}

	/**
	 * Owner pass check-ins: one row per (pass, event).
	 *
	 * @return string
	 */
	public static function checkins_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'ec_event_pass_checkins';
	}

	/**
	 * Owner types that can hold a standing list.
	 *
	 * @return string[]
	 */
	public static function owner_types(): array {
		return array( self::OWNER_VENUE, self::OWNER_PROMOTER );
	}

	/**
	 * Whether a pass row is an owner pass rather than a per-event pass.
	 *
	 * @param array $pass Pass row.
	 * @return bool
	 */
	public static function is_owner_pass( array $pass ): bool {
		return 0 === (int) ( $pass['event_id'] ?? 0 ) && '' !== (string) ( $pass['owner_type'] ?? '' );
	}

	/**
	 * Install / upgrade the table via dbDelta. Idempotent.
	 */
	public static function create_table(): void {
		global $wpdb;

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NULL DEFAULT NULL,
			code varchar(20) NOT NULL,
			guest_name varchar(100) NULL DEFAULT NULL,
			email varchar(200) NULL DEFAULT NULL,
			owner_type varchar(16) NULL DEFAULT NULL,
			owner_term_id bigint(20) unsigned NULL DEFAULT NULL,
			status varchar(16) NOT NULL DEFAULT 'active',
			issued_at datetime NOT NULL,
			revoked_at datetime NULL,
			revoke_reason varchar(32) NULL DEFAULT NULL,
			redeemed_at datetime NULL,
			redeemed_by_user_id bigint(20) unsigned NULL,
			issued_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
			party_id bigint(20) unsigned NULL DEFAULT NULL,
			order_reference varchar(191) NULL DEFAULT NULL,
			payment_reference varchar(191) NULL DEFAULT NULL,
			idempotency_key varchar(191) NULL DEFAULT NULL,
			ticket_type varchar(40) NULL DEFAULT NULL,
			door_list varchar(60) NULL DEFAULT NULL,
			vendor_barcode varchar(191) NULL DEFAULT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_user (event_id, user_id),
			UNIQUE KEY code (code),
			KEY event_status (event_id, status),
			KEY event_party (event_id, party_id),
			KEY order_reference (order_reference),
			KEY idempotency_key (idempotency_key),
			KEY event_vendor_barcode (event_id, vendor_barcode),
			KEY owner_status (owner_type, owner_term_id, status)
		) ENGINE=InnoDB {$charset};";

		$checkins = self::checkins_table_name();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// Schema 13 (extrachill#2355) adds vendor_barcode: the barcode an
		// imported Eventbrite / Wholly Ticket buyer carries on their vendor
		// ticket, stored normalized (normalize_vendor_barcode()) and indexed
		// per event, so the door can check them in by scanning it. NULL when
		// the import had no barcode column. dbDelta adds the column and key.
		//
		// Schema 12 (extrachill#1143) adds door_list: the host's named list
		// a hand-added name belongs to ("WholyTickets", "Paper list"), so the
		// door screen can show it in its own section. NULL is the event's
		// guest list. dbDelta adds the column itself.
		//
		// Schema 11 (extrachill#2177) adds member_count and spots_per_member
		// to the party table: a band's allotment can be members x spots per
		// member. Plain dbDelta work on the party table below.
		//
		// Schema 10 (extrachill#1716) adds ticket_type: which of the show's
		// ticket types a paid pass was sold as. Rows without one count as
		// DEFAULT_TICKET_TYPE. dbDelta adds the column itself.
		//
		// Schema 9 (extrachill#1510) adds revoke_reason: why a paid order's
		// passes were revoked (`dispute`, `seller_refund`, ...), so a won
		// dispute restores only the passes the dispute cancelled. dbDelta
		// adds the column itself.
		//
		// Schema 8 (extrachill#1521): the owner's list (#1130) moves into
		// this table as owner passes (event_id 0 + owner_type/owner_term_id,
		// plus email). Their once-per-show check-ins get a small table whose
		// unique key is the compare-and-set. The two old owner tables are
		// dropped only while empty.
		dbDelta(
			"CREATE TABLE {$checkins} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			pass_id bigint(20) unsigned NOT NULL,
			event_id bigint(20) unsigned NOT NULL,
			checked_in_at datetime NOT NULL,
			checked_in_by_user_id bigint(20) unsigned NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY pass_event (pass_id, event_id),
			KEY event_id (event_id)
		) ENGINE=InnoDB {$charset};"
		);
		self::drop_legacy_owner_tables();

		// Schema 5 (extrachill#1129) adds the party request columns (origin,
		// requested_spots, request_note, requested_at, decided_*). Pass rows
		// only gain the pending/denied status values, which fit the existing
		// varchar. Both are plain dbDelta work on the party table below.
		//
		// Schema 4 (extrachill#1128) adds party_id, the invited band or
		// management that put a guest on the list, and the party table
		// itself. Both are plain dbDelta additions.
		if ( class_exists( GuestListPartiesTable::class ) ) {
			dbDelta( GuestListPartiesTable::schema_sql( $charset ) );
		}

		// Schema 3 (extrachill#1119) adds issued_by_user_id: the host who put
		// a guest on the list by name. dbDelta adds the column itself.
		//
		// Schema 2 (guest list passes): user_id became nullable so a pass can
		// be held by no account. dbDelta compares column types only, never
		// nullability, so the existing NOT NULL column needs an explicit
		// MODIFY. NULLs never collide on the (event_id, user_id) unique key,
		// so any number of account-less passes fit on one event.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time schema migration on a trusted internal table name.
		$wpdb->query( "ALTER TABLE {$table} MODIFY user_id bigint(20) unsigned NULL DEFAULT NULL" );

		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Drop the old standalone owner's-list tables, but only when both are
	 * empty. Rows left behind mean someone wrote to them after the move: the
	 * tables stay and the upgrade logs it rather than destroying data.
	 */
	private static function drop_legacy_owner_tables(): void {
		global $wpdb;

		$rows  = 0;
		$found = array();
		foreach ( self::LEGACY_OWNER_TABLES as $suffix ) {
			$legacy = $wpdb->prefix . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema existence cannot use cached data.
			if ( $legacy !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy ) ) ) {
				continue;
			}
			$found[] = $legacy;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name; live count.
			$rows += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$legacy}" );
		}

		if ( $rows > 0 ) {
			do_action(
				'datamachine_log',
				'warning',
				'Legacy owner guest list tables still hold rows; left in place',
				array(
					'tables' => $found,
					'rows'   => $rows,
				)
			);
			return;
		}

		foreach ( $found as $legacy ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time drop of an empty legacy table with a trusted internal name.
			$wpdb->query( "DROP TABLE IF EXISTS {$legacy}" );
		}
	}

	/** Install only when the stored schema version is stale. */
	public static function maybe_install(): void {
		if ( self::SCHEMA_VERSION === get_option( self::VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

	/** Check if the table exists. */
	public static function table_exists(): bool {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name; schema existence cannot use cached data.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/** Cheap request-time readiness signal, mirroring the repo's other schema classes. */
	public static function is_ready(): bool {
		return self::SCHEMA_VERSION === (string) get_option( self::VERSION_OPTION, '' );
	}

	/**
	 * Generate a fresh, unguessable pass code.
	 *
	 * Not derived from the user or event ID. 15 random bytes over a
	 * 32-symbol alphabet (256 is evenly divisible by 32, so no modulo
	 * bias) yields 75 bits of entropy, grouped for on-screen readability.
	 *
	 * @return string e.g. "ABCDE-FGH2J-K3LMN"
	 */
	public static function generate_code(): string {
		$bytes    = random_bytes( self::CODE_BYTES );
		$alphabet = self::CODE_ALPHABET;
		$length   = strlen( $alphabet );
		$code     = '';
		foreach ( str_split( $bytes ) as $byte ) {
			$code .= $alphabet[ ord( $byte ) % $length ];
		}
		return implode( '-', str_split( $code, 5 ) );
	}

	/**
	 * Find a pass by its (event, user) pair, regardless of status.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $user_id  User ID.
	 * @return array|null
	 */
	public static function find_for_user_event( int $event_id, int $user_id ): ?array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event_id = %d AND user_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id,
				$user_id
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Find a pass by its exact code. Used by the slice-2 verify/redeem-by-scan
	 * path; harmless to ship now since the unique index already exists.
	 *
	 * @param string $code Exact pass code, as issued.
	 * @return array|null
	 */
	public static function find_by_code( string $code ): ?array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE code = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$code
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * List every pass issued for an event, keyed by user_id, for the door list.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $limit    Max rows. Clamped to 1-1000.
	 * @return array<int, array> Keyed by user_id.
	 */
	public static function list_for_event( int $event_id, int $limit = 500 ): array {
		global $wpdb;
		$table = self::table_name();
		$limit = max( 1, min( 1000, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event_id = %d ORDER BY issued_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id,
				$limit
			),
			ARRAY_A
		);

		$by_user = array();
		foreach ( (array) $rows as $row ) {
			$by_user[ (int) $row['user_id'] ] = $row;
		}
		return $by_user;
	}

	/**
	 * Count an event's outstanding passes for guest list capacity.
	 *
	 * `claimed` is every pass that holds a spot (active + redeemed); a
	 * revoked pass gives its spot back. `checked_in` is the redeemed subset.
	 *
	 * @param int $event_id Event post ID.
	 * @return array{claimed:int, checked_in:int}
	 */
	public static function count_for_event( int $event_id ): array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Capacity must read live rows, never a cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM(status IN (%s, %s)) AS claimed, SUM(status = %s) AS checked_in FROM {$table} WHERE event_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				self::STATUS_ACTIVE,
				self::STATUS_REDEEMED,
				self::STATUS_REDEEMED,
				$event_id
			),
			ARRAY_A
		);

		return array(
			'claimed'    => (int) ( $row['claimed'] ?? 0 ),
			'checked_in' => (int) ( $row['checked_in'] ?? 0 ),
		);
	}

	/**
	 * Count the spots one invited party holds (active + redeemed).
	 *
	 * @param int $event_id Event post ID.
	 * @param int $party_id Party ID.
	 * @return int
	 */
	public static function count_for_party( int $event_id, int $party_id ): int {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Allotments must read live rows, never a cache.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND party_id = %d AND status IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id,
				$party_id,
				self::STATUS_ACTIVE,
				self::STATUS_REDEEMED
			)
		);
	}

	/**
	 * Idempotently issue a pass, or reactivate a previously revoked one.
	 *
	 * Called only from the transition unmarked -> marked (see
	 * inc/core/rsvp-pass-service.php), so a genuine double-issue race is
	 * already rare; the unique (event_id, user_id) key makes the remaining
	 * window safe: a losing concurrent insert fails on the duplicate key and
	 * simply re-selects the winner's row.
	 *
	 * With a capacity (guest list, extrachill#433), the count-and-issue runs
	 * under a per-event MySQL named lock (GET_LOCK), so two guests claiming
	 * the last spot at the same moment can't both get it. An attendee who
	 * already holds an active pass always gets it back; capacity only gates
	 * new or reactivated passes.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $user_id  User ID.
	 * @param int $capacity Max outstanding passes (active + redeemed). 0 = unlimited.
	 * @return array|null The active pass row, or null when full or on unrecoverable failure.
	 */
	public static function issue_or_reactivate( int $event_id, int $user_id, int $capacity = 0 ): ?array {
		$existing = self::find_for_user_event( $event_id, $user_id );
		if ( $existing && self::STATUS_ACTIVE === $existing['status'] ) {
			return $existing;
		}

		if ( $capacity <= 0 ) {
			return self::write_pass( $event_id, $user_id, $existing );
		}

		if ( ! self::acquire_capacity_lock( $event_id ) ) {
			return null;
		}

		try {
			// Re-read under the lock: a concurrent request may have issued
			// this user's pass, or filled the last spot, since the check above.
			$existing = self::find_for_user_event( $event_id, $user_id );
			if ( $existing && self::STATUS_ACTIVE === $existing['status'] ) {
				return $existing;
			}

			$counts = self::count_for_event( $event_id );
			if ( $counts['claimed'] >= $capacity ) {
				return null;
			}

			return self::write_pass( $event_id, $user_id, $existing );
		} finally {
			self::release_capacity_lock( $event_id );
		}
	}

	/**
	 * Whether an event has room for one more pass for this user.
	 *
	 * A non-locking pre-check for friendly errors; issue_or_reactivate()
	 * remains the authority under its lock.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $user_id  User ID.
	 * @param int $capacity Capacity; 0 = unlimited.
	 * @return bool
	 */
	public static function has_room_for( int $event_id, int $user_id, int $capacity ): bool {
		if ( $capacity <= 0 ) {
			return true;
		}

		$existing = self::find_for_user_event( $event_id, $user_id );
		if ( $existing && self::STATUS_REVOKED !== $existing['status'] ) {
			return true;
		}

		return self::count_for_event( $event_id )['claimed'] < $capacity;
	}

	/**
	 * Per-event capacity lock name. Includes the table name so blogs and
	 * installs sharing a MySQL server never contend.
	 *
	 * @param int $event_id Event post ID.
	 * @return string
	 */
	private static function capacity_lock_name( int $event_id ): string {
		return substr( 'ec_rsvp_cap_' . md5( self::table_name() . ':' . $event_id ), 0, 64 );
	}

	/**
	 * Acquire the per-event capacity lock, waiting up to 5 seconds.
	 *
	 * @param int $event_id Event post ID.
	 * @return bool
	 */
	private static function acquire_capacity_lock( int $event_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock is the concurrency primitive.
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::capacity_lock_name( $event_id ), 5 ) );
	}

	/**
	 * Release the per-event capacity lock.
	 *
	 * @param int $event_id Event post ID.
	 */
	private static function release_capacity_lock( int $event_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock is the concurrency primitive.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::capacity_lock_name( $event_id ) ) );
	}

	/**
	 * Insert a new pass, or reactivate an existing non-active row.
	 *
	 * @param int        $event_id Event post ID.
	 * @param int        $user_id  User ID.
	 * @param array|null $existing Existing non-active row, if any.
	 * @return array|null
	 */
	private static function write_pass( int $event_id, int $user_id, ?array $existing ): ?array {
		global $wpdb;
		$table = self::table_name();

		$now  = current_time( 'mysql', true );
		$code = self::generate_code();

		if ( $existing ) {
			// Reactivating a revoked pass gets a fresh code — the previous
			// code is dead forever, even if it had already been shown/shared.
			$wpdb->update(
				$table,
				array(
					'code'                => $code,
					'status'              => self::STATUS_ACTIVE,
					'issued_at'           => $now,
					'revoked_at'          => null,
					'redeemed_at'         => null,
					'redeemed_by_user_id' => null,
					'updated_at'          => $now,
				),
				array( 'id' => $existing['id'] )
			);
			return self::find_for_user_event( $event_id, $user_id );
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'event_id'   => $event_id,
				'user_id'    => $user_id,
				'code'       => $code,
				'status'     => self::STATUS_ACTIVE,
				'issued_at'  => $now,
				'updated_at' => $now,
			)
		);

		if ( false === $inserted ) {
			// Lost a concurrent-insert race against the unique (event_id,
			// user_id) key; the winner's row is the correct one to return.
			$existing = self::find_for_user_event( $event_id, $user_id );
			return $existing ? $existing : null;
		}

		return self::find_for_user_event( $event_id, $user_id );
	}

	/**
	 * Issue a pass that belongs to no account (guest list, extrachill#433).
	 *
	 * The holder proves nothing but knowledge of the guest list password;
	 * the code itself is the bearer token they keep on their phone. Always
	 * issues a new row, so capacity is the only bound, and it is enforced
	 * under the same per-event lock as account passes.
	 *
	 * @param int    $event_id   Event post ID.
	 * @param int    $capacity   Max outstanding passes (active + redeemed). 0 = unlimited.
	 * @param string $guest_name        Name the guest gave, shown at check-in.
	 * @param int    $issued_by_user_id Host who added the guest by name (extrachill#1119); 0 when the guest claimed it with the password.
	 * @param int    $party_id          Invited party that added the guest (extrachill#1128); 0 for none.
	 * @param int    $party_cap         The party's allotment, enforced under the same lock. 0 = no party cap.
	 * @param string $door_list         Host's named door list (extrachill#1143); '' for the guest list.
	 * @return array|null The new active pass row, or null when full or the lock can't be taken.
	 */
	public static function issue_anonymous( int $event_id, int $capacity = 0, string $guest_name = '', int $issued_by_user_id = 0, int $party_id = 0, int $party_cap = 0, string $door_list = '' ): ?array {
		$party_cap = $party_id > 0 ? $party_cap : 0;
		$locked    = $capacity > 0 || $party_cap > 0;
		if ( $locked && ! self::acquire_capacity_lock( $event_id ) ) {
			return null;
		}

		try {
			if ( $capacity > 0 && self::count_for_event( $event_id )['claimed'] >= $capacity ) {
				return null;
			}
			if ( $party_cap > 0 && self::count_for_party( $event_id, $party_id ) >= $party_cap ) {
				return null;
			}

			global $wpdb;
			$now  = current_time( 'mysql', true );
			$code = self::generate_code();

			$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table write; cache is purged by the caller.
				self::table_name(),
				array(
					'event_id'   => $event_id,
					'code'       => $code,
					'guest_name' => '' === $guest_name ? null : $guest_name,
					'status'     => self::STATUS_ACTIVE,
					'issued_at'  => $now,
					'updated_at' => $now,
				)
				+ ( $issued_by_user_id > 0 ? array( 'issued_by_user_id' => $issued_by_user_id ) : array() )
				+ ( $party_id > 0 ? array( 'party_id' => $party_id ) : array() )
				+ ( '' !== $door_list ? array( 'door_list' => $door_list ) : array() )
			);

			return false === $inserted ? null : self::find_by_code( $code );
		} finally {
			if ( $locked ) {
				self::release_capacity_lock( $event_id );
			}
		}
	}

	/** Find the passes belonging to a paid order or issuance key. */
	public static function ticket_rows( string $reference, bool $by_key = false ): array {
		global $wpdb;
		$table  = self::table_name();
		$column = $by_key ? 'idempotency_key' : 'order_reference';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$column} = %s ORDER BY id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name and a fixed column choice.
				$reference
			),
			ARRAY_A
		);
	}

	/**
	 * Paid ticket pass rows for a set of events, newest first.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @return array[] Rows with event_id, order_reference, guest_name, status, issued_at, ticket_type.
	 */
	public static function ticket_rows_for_events( array $event_ids ): array {
		global $wpdb;
		$event_ids = array_values( array_filter( array_map( 'absint', $event_ids ) ) );
		if ( empty( $event_ids ) ) {
			return array();
		}
		$table        = self::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted internal table name; one %d per event ID.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event_id, order_reference, guest_name, status, issued_at, ticket_type FROM {$table} WHERE event_id IN ({$placeholders}) AND order_reference IS NOT NULL ORDER BY issued_at DESC, id ASC",
				...$event_ids
			),
			ARRAY_A
		);
		// phpcs:enable
	}

	/**
	 * Add an account-less pass for an attendee who bought elsewhere (e.g.
	 * Eventbrite), at most once per source key. Ignores capacity: the
	 * attendee already holds a ticket.
	 *
	 * @param int      $event_id          Event post ID.
	 * @param string   $guest_name        Name shown at the door.
	 * @param string   $source_key        Stable source key, stored as the idempotency key.
	 * @param int      $issued_by_user_id Host who ran the import.
	 * @param string   $door_list         Named door list the pass goes on (extrachill#1143, #2221), e.g. "Wholly Ticket"; '' for the guest list.
	 * @param string   $vendor_barcode    The ticket's vendor barcode (extrachill#2355), scanned at the door; '' for none.
	 *                                    A pass imported before barcodes were stored gets it on re-import.
	 * @param string[] $alias_keys        The same ticket's key under other source labels (extrachill#2370), e.g.
	 *                                    `spreadsheet:<event>:order:<ref>:1` for a `wholly_ticket:` import. A pass
	 *                                    on the event holding one of them and the same guest name is this ticket.
	 * @return string 'added', 'exists', or 'failed'. 'exists' also when a pass on the event already
	 *                carries the same (normalized) vendor barcode, whatever source imported it.
	 */
	public static function import_external_pass( int $event_id, string $guest_name, string $source_key, int $issued_by_user_id, string $door_list = '', string $vendor_barcode = '', array $alias_keys = array() ): string {
		global $wpdb;
		$table = self::table_name();

		// The source key itself, then the same ticket imported under another
		// label (extrachill#2370). An alias only matches a pass with the same
		// guest name, so two vendors' unrelated order numbers never collide.
		$clauses = array( '( event_id = %d AND idempotency_key = %s )' );
		$args    = array( $event_id, $source_key );
		foreach ( array_unique( array_map( 'strval', $alias_keys ) ) as $alias_key ) {
			if ( '' === $alias_key || $alias_key === $source_key ) {
				continue;
			}
			$clauses[] = '( event_id = %d AND idempotency_key = %s AND guest_name = %s )';
			array_push( $args, $event_id, $alias_key, $guest_name );
		}
		$where = implode( ' OR ', $clauses );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted internal table name; fixed clauses with one placeholder per argument.
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$where} LIMIT 1", ...$args ) );
		// phpcs:enable

		$vendor_barcode = self::normalize_vendor_barcode( $vendor_barcode );
		if ( ! $exists && '' !== $vendor_barcode ) {
			// A ticket with a barcode is one ticket on this show however it was
			// labeled when imported (extrachill#2370).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$same_barcode = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE event_id = %d AND vendor_barcode = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
					$event_id,
					$vendor_barcode
				)
			);
			if ( $same_barcode ) {
				return 'exists';
			}
		}
		if ( $exists ) {
			if ( '' !== $vendor_barcode ) {
				// Backfill only a pass that has no barcode yet: a stored one is never overwritten.
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; cache is purged by the caller.
					$table,
					array(
						'vendor_barcode' => $vendor_barcode,
						'updated_at'     => current_time( 'mysql', true ),
					),
					array(
						'id'             => (int) $exists,
						'vendor_barcode' => null,
					)
				);
			}
			return 'exists';
		}

		$now      = current_time( 'mysql', true );
		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table write; cache is purged by the caller.
			$table,
			array(
				'event_id'          => $event_id,
				'code'              => self::generate_code(),
				'guest_name'        => $guest_name,
				'status'            => self::STATUS_ACTIVE,
				'issued_at'         => $now,
				'updated_at'        => $now,
				'issued_by_user_id' => $issued_by_user_id > 0 ? $issued_by_user_id : null,
				'idempotency_key'   => $source_key,
			) + ( '' !== $door_list ? array( 'door_list' => $door_list ) : array() )
			+ ( '' !== $vendor_barcode ? array( 'vendor_barcode' => $vendor_barcode ) : array() )
		);

		return false === $inserted ? 'failed' : 'added';
	}

	/**
	 * Normalize a vendor ticket barcode (extrachill#2355) the one way it is
	 * both stored and looked up: control characters (a scanner's trailing
	 * Enter or Tab) dropped, trimmed, upper case, at most 191 characters.
	 *
	 * @param string $barcode Raw barcode from a spreadsheet cell or a scan.
	 * @return string '' when nothing is left.
	 */
	public static function normalize_vendor_barcode( string $barcode ): string {
		$barcode = strtoupper( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $barcode ) ) );
		return substr( $barcode, 0, 191 );
	}

	/** Query keys a ticket URL may carry its code in, in lookup order (extrachill#2360). */
	const SCAN_CODE_QUERY_KEYS = array( 'code', 'barcode', 'ticket', 'ticket_id', 'ticketcode', 'id' );

	/**
	 * Codes a raw door scan may stand for, in lookup order (extrachill#2360).
	 *
	 * A phone camera reads a ticket QR as whatever text it encodes: our own
	 * pass QR is the verify URL (`/rsvp-verify?code=<CODE>`), a vendor QR is
	 * often a URL like `https://whollyticket.com/t/ABC123` or
	 * `...?barcode=ABC123`, and some print `TICKET:12345`. Candidates are:
	 * the trimmed raw value; for an http(s) URL the `code`, `barcode`,
	 * `ticket`, `ticket_id`, `ticketcode` and `id` query values (keys in any
	 * case), then the last non-empty path segment; for a `key:value` or
	 * `key=value` payload with one of those keys, the value. Pure: no lookups.
	 *
	 * @param string $raw Raw scan text.
	 * @return string[] Unique non-empty candidates, the raw value first.
	 */
	public static function scan_code_candidates( string $raw ): array {
		$raw = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $raw ) );
		if ( '' === $raw ) {
			return array();
		}

		$candidates = array( $raw );

		if ( preg_match( '#^https?://#i', $raw ) ) {
			$parts = parse_url( $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure helper, no WordPress needed.
			if ( is_array( $parts ) ) {
				$query = array();
				if ( ! empty( $parts['query'] ) ) {
					parse_str( (string) $parts['query'], $parsed );
					foreach ( $parsed as $key => $value ) {
						$key = strtolower( (string) $key );
						if ( is_string( $value ) && ! isset( $query[ $key ] ) ) {
							$query[ $key ] = $value;
						}
					}
				}
				foreach ( self::SCAN_CODE_QUERY_KEYS as $key ) {
					if ( isset( $query[ $key ] ) ) {
						$candidates[] = $query[ $key ];
					}
				}

				$segments = array_values( array_filter( explode( '/', (string) ( $parts['path'] ?? '' ) ), static fn( $segment ) => '' !== trim( $segment ) ) );
				if ( $segments ) {
					$candidates[] = rawurldecode( (string) end( $segments ) );
				}
			}
		} elseif ( preg_match( '/^(' . implode( '|', self::SCAN_CODE_QUERY_KEYS ) . ')\s*[:=]\s*(.+)$/i', $raw, $match ) ) {
			$candidates[] = $match[2];
		}

		$unique = array();
		foreach ( $candidates as $candidate ) {
			$candidate = trim( (string) $candidate );
			$key       = strtoupper( $candidate );
			if ( '' !== $candidate && ! isset( $unique[ $key ] ) ) {
				$unique[ $key ] = $candidate;
			}
		}

		return array_values( $unique );
	}

	/**
	 * Find an event's pass by the vendor barcode it was imported with
	 * (extrachill#2355). Scoped to one event: a barcode on another show's
	 * pass never matches.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $barcode  Scanned barcode (normalized here).
	 * @return array|null
	 */
	public static function find_by_vendor_barcode( int $event_id, string $barcode ): ?array {
		$barcode = self::normalize_vendor_barcode( $barcode );
		if ( $event_id < 1 || '' === $barcode ) {
			return null;
		}

		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Door state must read live rows.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event_id = %d AND vendor_barcode = %s ORDER BY id ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id,
				$barcode
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/** Idempotency-key prefix marking a pass added from a photo of a list (extrachill#2231). */
	const PHOTO_IMPORT_PREFIX = 'photo:';

	/**
	 * Whether a pass was added from a photo or screenshot of a list
	 * (extrachill#2231), so the door's source line reads "Photo import".
	 *
	 * @param array $pass Pass row.
	 * @return bool
	 */
	public static function is_photo_import( array $pass ): bool {
		return 0 === strpos( (string) ( $pass['idempotency_key'] ?? '' ), self::PHOTO_IMPORT_PREFIX );
	}

	/**
	 * Mark freshly added account-less passes as read from a photo
	 * (extrachill#2231). Only passes with no idempotency key yet are touched,
	 * so a ticket or vendor import never changes source.
	 *
	 * @param int      $event_id Event post ID.
	 * @param string[] $codes    Pass codes the photo review just added.
	 * @return int Passes marked.
	 */
	public static function mark_photo_import( int $event_id, array $codes ): int {
		global $wpdb;
		$marked = 0;
		foreach ( array_unique( array_filter( array_map( 'strval', $codes ) ) ) as $code ) {
			$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; cache is purged by the caller.
				self::table_name(),
				array( 'idempotency_key' => substr( self::PHOTO_IMPORT_PREFIX . $event_id . ':' . $code, 0, 191 ) ),
				array(
					'event_id'        => $event_id,
					'code'            => $code,
					'user_id'         => null,
					'idempotency_key' => null,
				)
			);
			$marked += false === $updated ? 0 : (int) $updated;
		}

		return $marked;
	}

	/** Idempotency-key prefix marking a walk-up door staff added at the door (extrachill#2392). */
	const WALK_UP_PREFIX = 'walkup:';

	/**
	 * Whether a pass is a walk-up added and checked in from the door screen
	 * (extrachill#2392), so the door's source line reads "Door (walk-up)".
	 *
	 * @param array $pass Pass row.
	 * @return bool
	 */
	public static function is_walk_up( array $pass ): bool {
		return 0 === strpos( (string) ( $pass['idempotency_key'] ?? '' ), self::WALK_UP_PREFIX );
	}

	/**
	 * Mark a freshly added account-less pass as a door walk-up
	 * (extrachill#2392). Only a pass with no idempotency key yet is touched.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $code     Pass code the door just added.
	 * @return bool Whether the pass was marked.
	 */
	public static function mark_walk_up( int $event_id, string $code ): bool {
		if ( '' === $code ) {
			return false;
		}

		global $wpdb;
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; cache is purged by the caller.
			self::table_name(),
			array( 'idempotency_key' => substr( self::WALK_UP_PREFIX . $event_id . ':' . $code, 0, 191 ) ),
			array(
				'event_id'        => $event_id,
				'code'            => $code,
				'user_id'         => null,
				'idempotency_key' => null,
			)
		);

		return false !== $updated && $updated > 0;
	}

	/** Count live paid passes for an event (active or checked in). */
	public static function paid_ticket_count( int $event_id ): int {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND order_reference IS NOT NULL AND status IN ('active','redeemed')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id
			)
		);
	}

	/**
	 * Live paid passes for an event (active or checked in), per ticket type.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<string,int> Ticket type ID => passes. Typeless rows count as DEFAULT_TICKET_TYPE.
	 */
	public static function paid_ticket_counts_by_type( int $event_id ): array {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ticket_type, COUNT(*) AS sold FROM {$table} WHERE event_id = %d AND order_reference IS NOT NULL AND status IN ('active','redeemed') GROUP BY ticket_type", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id
			),
			ARRAY_A
		);
		$counts = array();
		foreach ( $rows as $row ) {
			$type            = self::ticket_type_of( $row );
			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + (int) $row['sold'];
		}
		return $counts;
	}

	/**
	 * The ticket type a pass row was sold as.
	 *
	 * @param array $row Pass row.
	 * @return string
	 */
	public static function ticket_type_of( array $row ): string {
		$type = (string) ( $row['ticket_type'] ?? '' );
		return '' === $type ? self::DEFAULT_TICKET_TYPE : $type;
	}

	/**
	 * All-or-nothing paid issuance, serialized with every capacity-capped pass writer.
	 * A key lock also prevents the same key being used concurrently across events.
	 * Returns rows flagged with pre_existing, null only for insufficient room,
	 * or an error on failure. Only the creator may send the initial pass email.
	 *
	 * $ticket_type records which of the show's types the passes were sold as;
	 * $type_quantity caps that type on its own (0 for no separate cap).
	 */
	public static function issue_tickets( int $event_id, int $quantity, int $capacity, int $ticket_quantity, string $name, string $key, string $order, string $payment, string $ticket_type = self::DEFAULT_TICKET_TYPE, int $type_quantity = 0 ) {
		global $wpdb;
		if ( $quantity < 1 || $quantity > 10 || '' === trim( $name ) || strlen( $name ) > 100 || '' === $key || strlen( $key ) > 191 || '' === $order || strlen( $order ) > 191 || '' === $payment || strlen( $payment ) > 191 || strlen( $ticket_type ) > 40 ) {
			return new \WP_Error( 'invalid_ticket_purchase', 'A bounded purchase reference and quantity from 1 to 10 are required.', array( 'status' => 400 ) );
		}
		$key_lock = 'ec_ticket_' . md5( self::table_name() . ':' . $key );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $key_lock ) ) ) {
			return new \WP_Error( 'ticket_lock_unavailable', 'Please retry fulfillment.', array( 'status' => 503 ) );
		}
		$locked      = false;
		$transaction = false;
		try {
			$locked = self::acquire_capacity_lock( $event_id );
			if ( ! $locked ) {
				return new \WP_Error( 'ticket_lock_unavailable', 'Please retry fulfillment.', array( 'status' => 503 ) );
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return new \WP_Error( 'ticket_storage_failed', 'Could not start issuance.', array( 'status' => 500 ) );
			}
			$transaction = true;
			$rows        = self::ticket_rows( $key, true );
			if ( $rows ) {
				if ( (int) $rows[0]['event_id'] !== $event_id || count( $rows ) !== $quantity || $rows[0]['order_reference'] !== $order || $rows[0]['payment_reference'] !== $payment ) {
					return new \WP_Error( 'ticket_idempotency_conflict', 'Key already used for another purchase.', array( 'status' => 409 ) );
				}
				foreach ( $rows as &$row ) {
					$row['pre_existing'] = true;
				}
				return $rows;
			}
			$table = self::table_name();
			$paid  = self::paid_ticket_count( $event_id );
			if ( ( $capacity > 0 && self::count_for_event( $event_id )['claimed'] + $quantity > $capacity ) || ( $ticket_quantity > 0 && $paid + $quantity > $ticket_quantity ) ) {
				return null;
			}
			$ticket_type = '' === $ticket_type ? self::DEFAULT_TICKET_TYPE : $ticket_type;
			if ( $type_quantity > 0 && (int) ( self::paid_ticket_counts_by_type( $event_id )[ $ticket_type ] ?? 0 ) + $quantity > $type_quantity ) {
				return null;
			}
			$now = current_time( 'mysql', true );
			for ( $i = 0; $i < $quantity; ++$i ) {
				if ( false === $wpdb->insert( $table, array(
					'event_id'          => $event_id,
					'code'              => self::generate_code(),
					'guest_name'        => $name,
					'status'            => self::STATUS_ACTIVE,
					'issued_at'         => $now,
					'updated_at'        => $now,
					'idempotency_key'   => $key,
					'order_reference'   => $order,
					'payment_reference' => $payment,
					'ticket_type'       => $ticket_type,
				) ) ) {
					$wpdb->query( 'ROLLBACK' );
					return new \WP_Error( 'ticket_storage_failed', 'No tickets issued; retry fulfillment.', array( 'status' => 500 ) );
				}
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'ticket_storage_failed', 'Could not commit issuance.', array( 'status' => 500 ) );
			}
			$transaction = false;
			$rows        = self::ticket_rows( $key, true );
			foreach ( $rows as &$row ) {
				$row['pre_existing'] = false;
			}
		} finally {
			if ( $transaction ) {
				$wpdb->query( 'ROLLBACK' );
			}
			if ( $locked ) {
				self::release_capacity_lock( $event_id );
			}
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key_lock ) );
		}

		// Invalidate only after the new inventory is visible and locks are released.
		do_action( 'extrachill_cache_purge_post', $event_id );
		return $rows;
	}

	/**
	 * Lock all order rows so redemption and refund cannot both win.
	 *
	 * @param string $order  Order reference.
	 * @param string $reason Why the order is revoked (`dispute`, `seller_refund`,
	 *                       `stripe_refund`), stored on each revoked pass so a
	 *                       later restore can tell its own revocations apart.
	 * @return array|\WP_Error `{ revoked }`.
	 */
	public static function revoke_ticket_order( string $order, string $reason = '' ) {
		global $wpdb;
		$table = self::table_name();
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new \WP_Error( 'ticket_storage_failed', 'Could not start revocation.', array( 'status' => 500 ) );
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name; row lock must hit the database.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_reference = %s ORDER BY id FOR UPDATE", $order ), ARRAY_A );
			if ( null === $rows ) {
				throw new \RuntimeException( 'Could not read ticket order.' );
			}
			foreach ( $rows as $row ) {
				if ( self::STATUS_REDEEMED === $row['status'] ) {
					$wpdb->query( 'ROLLBACK' );
					return new \WP_Error( 'ticket_already_redeemed', 'Checked-in tickets cannot be refunded.', array( 'status' => 409 ) );
				}
			}
			$now   = current_time( 'mysql', true );
			$count = $wpdb->update( $table, array(
				'status'        => self::STATUS_REVOKED,
				'revoked_at'    => $now,
				'revoke_reason' => '' === $reason ? null : substr( $reason, 0, 32 ),
				'updated_at'    => $now,
			), array(
				'order_reference' => $order,
				'status'          => self::STATUS_ACTIVE,
			) );
			if ( false === $count || false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'Could not revoke ticket order.' );
			}
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'ticket_storage_failed', $error->getMessage(), array( 'status' => 500 ) );
		}

		if ( $count > 0 ) {
			do_action( 'extrachill_cache_purge_post', (int) $rows[0]['event_id'] );
		}
		return array( 'revoked' => (int) $count );
	}

	/**
	 * Reactivate the passes on an order that were revoked for one reason.
	 *
	 * Only passes revoked by `revoke_ticket_order()` with exactly this reason
	 * come back; passes revoked for anything else (a refund, a host removing
	 * a name, or a revocation from before reasons were recorded) stay
	 * revoked. Each pass keeps its code, so the pass the buyer already holds
	 * scans again. Capacity is not re-checked: the buyer paid for these spots.
	 * Restoring again is a no-op.
	 *
	 * @param string $order  Order reference.
	 * @param string $reason Revocation reason to undo.
	 * @return array|\WP_Error `{ restored: int, rows: array[] }`, rows being the restored passes.
	 */
	public static function restore_ticket_order( string $order, string $reason ) {
		global $wpdb;
		if ( '' === $reason ) {
			return new \WP_Error( 'invalid_restore_reason', 'A revocation reason is required.', array( 'status' => 400 ) );
		}
		$table = self::table_name();
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new \WP_Error( 'ticket_storage_failed', 'Could not start restore.', array( 'status' => 500 ) );
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name; row lock must hit the database.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_reference = %s ORDER BY id FOR UPDATE", $order ), ARRAY_A );
			if ( null === $rows ) {
				throw new \RuntimeException( 'Could not read ticket order.' );
			}
			$restore = array_values(
				array_filter(
					(array) $rows,
					static function ( $row ) use ( $reason ) {
						return self::STATUS_REVOKED === ( $row['status'] ?? '' ) && (string) ( $row['revoke_reason'] ?? '' ) === $reason;
					}
				)
			);
			if ( ! $restore ) {
				$wpdb->query( 'COMMIT' );
				return array(
					'restored' => 0,
					'rows'     => array(),
				);
			}
			$now   = current_time( 'mysql', true );
			$count = $wpdb->update( $table, array(
				'status'        => self::STATUS_ACTIVE,
				'revoked_at'    => null,
				'revoke_reason' => null,
				'updated_at'    => $now,
			), array(
				'order_reference' => $order,
				'status'          => self::STATUS_REVOKED,
				'revoke_reason'   => $reason,
			) );
			if ( false === $count || false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'Could not restore ticket order.' );
			}
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'ticket_storage_failed', $error->getMessage(), array( 'status' => 500 ) );
		}

		if ( $count > 0 ) {
			do_action( 'extrachill_cache_purge_post', (int) $restore[0]['event_id'] );
		}
		return array(
			'restored' => (int) $count,
			'rows'     => $restore,
		);
	}

	/**
	 * List an event's account-less guest list passes for the door list,
	 * plus, in the same query, the active owner passes of the venues and
	 * promoters given (the owners the event is tagged with).
	 *
	 * @param int     $event_id Event post ID.
	 * @param int     $limit    Max rows. Clamped to 1-1000.
	 * @param array[] $owners   Each `array( owner_type, owner_term_id )`.
	 * @return array[] Pass rows, oldest first.
	 */
	public static function list_guest_passes( int $event_id, int $limit = 500, array $owners = array() ): array {
		global $wpdb;
		$table = self::table_name();
		$limit = max( 1, min( 1000, $limit ) );

		$where = $wpdb->prepare( 'event_id = %d AND user_id IS NULL', $event_id );
		foreach ( $owners as $owner ) {
			$where .= $wpdb->prepare( ' OR event_id = 0 AND status = %s AND owner_type = %s AND owner_term_id = %d', self::STATUS_ACTIVE, (string) $owner[0], (int) $owner[1] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY issued_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name; WHERE built from prepared fragments.
				$limit
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * Put a person on a venue's or promoter's standing list: a fresh owner
	 * pass that is no event's.
	 *
	 * @param string $owner_type        venue|promoter.
	 * @param int    $owner_term_id     Venue or promoter term ID.
	 * @param string $guest_name        Name shown at the door.
	 * @param string $email             Optional email ('' for none).
	 * @param int    $issued_by_user_id Team member adding them.
	 * @return array|null The new pass row, or null on write failure.
	 */
	public static function issue_owner_pass( string $owner_type, int $owner_term_id, string $guest_name, string $email, int $issued_by_user_id ): ?array {
		global $wpdb;
		$now = current_time( 'mysql', true );

		// A code collision on the unique key (75 bits; vanishingly rare)
		// fails the insert; one retry with a new code covers it.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$code     = self::generate_code();
			$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table write.
				self::table_name(),
				array(
					'event_id'      => 0,
					'code'          => $code,
					'guest_name'    => $guest_name,
					'email'         => '' === $email ? null : $email,
					'owner_type'    => $owner_type,
					'owner_term_id' => $owner_term_id,
					'status'        => self::STATUS_ACTIVE,
					'issued_at'     => $now,
					'updated_at'    => $now,
				)
				+ ( $issued_by_user_id > 0 ? array( 'issued_by_user_id' => $issued_by_user_id ) : array() )
			);
			if ( false !== $inserted ) {
				return self::find_by_code( $code );
			}
		}

		return null;
	}

	/**
	 * Active owner passes of one venue or promoter, oldest first.
	 *
	 * @param string $owner_type    venue|promoter.
	 * @param int    $owner_term_id Term ID.
	 * @return array[]
	 */
	public static function list_owner_passes( string $owner_type, int $owner_term_id ): array {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event_id = 0 AND owner_type = %s AND owner_term_id = %d AND status = %s ORDER BY issued_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$owner_type,
				$owner_term_id,
				self::STATUS_ACTIVE,
				500
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * Take someone off a standing list: the owner pass is revoked and its
	 * code dies at once. Past check-ins stay on record.
	 *
	 * @param string $owner_type    venue|promoter the pass must belong to.
	 * @param int    $owner_term_id Term the pass must belong to.
	 * @param int    $pass_id       Pass ID.
	 * @return bool Whether an active owner pass was revoked.
	 */
	public static function revoke_owner_pass( string $owner_type, int $owner_term_id, int $pass_id ): bool {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; the status in WHERE is the compare-and-set.
			self::table_name(),
			array(
				'status'     => self::STATUS_REVOKED,
				'revoked_at' => $now,
				'updated_at' => $now,
			),
			array(
				'id'            => $pass_id,
				'event_id'      => 0,
				'owner_type'    => $owner_type,
				'owner_term_id' => $owner_term_id,
				'status'        => self::STATUS_ACTIVE,
			)
		);

		return false !== $updated && $updated > 0;
	}

	/**
	 * An owner pass's check-in at one event, if any.
	 *
	 * @param int $pass_id  Pass ID.
	 * @param int $event_id Event post ID.
	 * @return array|null
	 */
	public static function find_checkin( int $pass_id, int $event_id ): ?array {
		global $wpdb;
		$table = self::checkins_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Door state must read live rows.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE pass_id = %d AND event_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$pass_id,
				$event_id
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Every owner pass check-in at one event, keyed by pass ID.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array>
	 */
	public static function list_checkins_for_event( int $event_id ): array {
		global $wpdb;
		$table = self::checkins_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Door state must read live rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event_id = %d LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id,
				1000
			),
			ARRAY_A
		);

		$by_pass = array();
		foreach ( (array) $rows as $row ) {
			$by_pass[ (int) $row['pass_id'] ] = $row;
		}
		return $by_pass;
	}

	/**
	 * Check an owner pass in at one event. Atomic: the (pass, event) unique
	 * key is the compare-and-set, so a double-tap or two door staff at once
	 * record one check-in and the loser reads the winner's.
	 *
	 * Eligibility (active pass, event tagged with the owner) is the caller's
	 * job; see extrachill_events_owner_list_check_in().
	 *
	 * @param int $pass_id    Owner pass ID.
	 * @param int $event_id   Event post ID.
	 * @param int $by_user_id Door staff checking them in.
	 * @return array{already_redeemed: bool, redeemed_at: string, redeemed_by_user_id: int}
	 */
	public static function check_in( int $pass_id, int $event_id, int $by_user_id ): array {
		$existing = self::find_checkin( $pass_id, $event_id );
		if ( ! $existing ) {
			global $wpdb;
			$now = current_time( 'mysql', true );

			$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table write; the unique key is the concurrency primitive.
				self::checkins_table_name(),
				array(
					'pass_id'       => $pass_id,
					'event_id'      => $event_id,
					'checked_in_at' => $now,
				)
				+ ( $by_user_id > 0 ? array( 'checked_in_by_user_id' => $by_user_id ) : array() )
			);

			if ( false !== $inserted ) {
				return array(
					'already_redeemed'    => false,
					'redeemed_at'         => $now,
					'redeemed_by_user_id' => $by_user_id,
				);
			}

			// Lost the race on the unique key: report the winner's check-in.
			$existing = self::find_checkin( $pass_id, $event_id );
			if ( ! $existing ) {
				return array(
					'already_redeemed'    => true,
					'redeemed_at'         => $now,
					'redeemed_by_user_id' => $by_user_id,
				);
			}
		}

		return array(
			'already_redeemed'    => true,
			'redeemed_at'         => (string) $existing['checked_in_at'],
			'redeemed_by_user_id' => (int) ( $existing['checked_in_by_user_id'] ?? 0 ),
		);
	}

	/**
	 * Undo an owner pass's check-in at one event (extrachill#2391): the
	 * check-in record is deleted, so the pass checks in fresh at the next tap.
	 * Authorization is the caller's job.
	 *
	 * @param int $pass_id  Owner pass ID.
	 * @param int $event_id Event post ID.
	 * @return bool Whether a check-in was removed.
	 */
	public static function undo_check_in( int $pass_id, int $event_id ): bool {
		global $wpdb;

		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; door state is live.
			self::checkins_table_name(),
			array(
				'pass_id'  => $pass_id,
				'event_id' => $event_id,
			)
		);

		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Undo a per-event pass's check-in (extrachill#2391): a redeemed pass goes
	 * back to active with no redemption, so the door counts it as not in and
	 * Check in works again. Atomic: the WHERE status='redeemed' clause is the
	 * compare-and-set, so two undo taps restore it once. Authorization is the
	 * caller's job.
	 *
	 * @param array $pass Pass row.
	 * @return bool Whether this call undid the check-in.
	 */
	public static function undo_redeem( array $pass ): bool {
		global $wpdb;

		if ( self::STATUS_REDEEMED !== (string) ( $pass['status'] ?? '' ) || empty( $pass['id'] ) ) {
			return false;
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic CAS on status; door state is live.
			self::table_name(),
			array(
				'status'              => self::STATUS_ACTIVE,
				'redeemed_at'         => null,
				'redeemed_by_user_id' => null,
				'updated_at'          => current_time( 'mysql', true ),
			),
			array(
				'id'     => (int) $pass['id'],
				'status' => self::STATUS_REDEEMED,
			)
		);

		return false !== $updated && $updated > 0;
	}

	/**
	 * Redeem a pass by its code, for passes that belong to no account.
	 *
	 * @param int    $event_id            Event post ID the code must belong to.
	 * @param string $code                Exact pass code.
	 * @param int    $redeemed_by_user_id Host user ID performing the redemption.
	 * @return array|\WP_Error Same shape as redeem().
	 */
	public static function redeem_by_code( int $event_id, string $code, int $redeemed_by_user_id ) {
		return self::redeem_for_event( '' === $code ? null : self::find_by_code( $code ), $event_id, $redeemed_by_user_id );
	}

	/**
	 * Redeem an already looked-up per-event pass at its event.
	 *
	 * @param array|null $pass                Pass row from find_by_code(), or null.
	 * @param int        $event_id            Event post ID the pass must belong to.
	 * @param int        $redeemed_by_user_id Host user ID performing the redemption.
	 * @return array|\WP_Error Same shape as redeem().
	 */
	public static function redeem_for_event( ?array $pass, int $event_id, int $redeemed_by_user_id ) {
		// An owner pass (event_id 0) is never redeemed here: it checks in
		// per show through check_in().
		if ( ! $pass || $event_id < 1 || (int) $pass['event_id'] !== $event_id ) {
			return new \WP_Error( 'rsvp_pass_not_found', __( 'No pass found for this code.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		return self::redeem_row( $pass, $redeemed_by_user_id );
	}

	/**
	 * Revoke a guest list pass (no account or ticket order) by its code.
	 * Frees the spot. A pass that was already checked in stays checked in.
	 *
	 * @param int    $event_id Event post ID the code must belong to.
	 * @param string $code     Exact pass code.
	 * @param int    $party_id When set, the pass must also belong to this invited party.
	 * @return bool Whether a pass was revoked.
	 */
	public static function revoke_by_code( int $event_id, string $code, int $party_id = 0 ): bool {
		if ( '' === $code ) {
			return false;
		}

		global $wpdb;
		$now = current_time( 'mysql', true );

		// A name still waiting for the venue's OK (extrachill#1129) can be
		// taken off too; it never held a spot.
		foreach ( array( self::STATUS_ACTIVE, self::STATUS_PENDING ) as $status ) {
			$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; cache is purged by the caller.
				self::table_name(),
				array(
					'status'     => self::STATUS_REVOKED,
					'revoked_at' => $now,
					'updated_at' => $now,
				),
				array(
					'event_id'        => $event_id,
					'code'            => $code,
					'user_id'         => null,
					'order_reference' => null,
					'status'          => $status,
				)
				+ ( $party_id > 0 ? array( 'party_id' => $party_id ) : array() )
			);
			if ( false !== $updated && $updated > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Put a new name on an account-less pass that has not checked in yet
	 * (extrachill#2178): the rest of a multi-ticket name, typed at the door
	 * so each person can check in on their own later. The code, its spot,
	 * and any ticket order stay as they were; only the door name changes.
	 *
	 * @param int    $event_id Event post ID the code must belong to.
	 * @param string $code     Exact pass code.
	 * @param string $name     New guest name (already sanitized, at most 100 characters).
	 * @return bool Whether a pass was renamed.
	 */
	public static function rename_by_code( int $event_id, string $code, string $name ): bool {
		if ( '' === $code || '' === $name ) {
			return false;
		}

		global $wpdb;
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; cache is purged by the caller.
			self::table_name(),
			array(
				'guest_name' => $name,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'event_id' => $event_id,
				'code'     => $code,
				'user_id'  => null,
				'status'   => self::STATUS_ACTIVE,
			)
		);

		return false !== $updated && $updated > 0;
	}

	/**
	 * Hold a submitted name for the venue's approval (extrachill#1129).
	 *
	 * The row is an account-less pass in `pending`: it holds no spot (only
	 * active and redeemed rows count), never redeems, and is never shown to
	 * the band as a pass link until the venue approves it.
	 *
	 * @param int    $event_id   Event post ID.
	 * @param string $guest_name Guest name.
	 * @param int    $party_id   Party that submitted it.
	 * @return array|null The pending row, or null on write failure.
	 */
	public static function issue_pending( int $event_id, string $guest_name, int $party_id ): ?array {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$code = self::generate_code();

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table write.
			self::table_name(),
			array(
				'event_id'   => $event_id,
				'code'       => $code,
				'guest_name' => '' === $guest_name ? null : $guest_name,
				'status'     => self::STATUS_PENDING,
				'party_id'   => $party_id,
				'issued_at'  => $now,
				'updated_at' => $now,
			)
		);

		return false === $inserted ? null : self::find_by_code( $code );
	}

	/**
	 * Count a party's names waiting for the venue's approval.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $party_id Party ID.
	 * @return int
	 */
	public static function count_pending_for_party( int $event_id, int $party_id ): int {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Approval must read live rows, never a cache.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND party_id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				$event_id,
				$party_id,
				self::STATUS_PENDING
			)
		);
	}

	/**
	 * The venue approves a party's pending names: they go live together.
	 *
	 * With a capacity, the count-and-activate runs under the same per-event
	 * lock as every other issue, so approving a list can never push the
	 * event past its spots. All or nothing: a list that doesn't fit is left
	 * pending and the host raises the spots first.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $party_id Party ID.
	 * @param int $capacity Event capacity; 0 = unlimited.
	 * @return int|null Names activated, or null when they don't fit (or the lock can't be taken).
	 */
	public static function activate_pending_for_party( int $event_id, int $party_id, int $capacity = 0 ): ?int {
		if ( $capacity > 0 && ! self::acquire_capacity_lock( $event_id ) ) {
			return null;
		}

		try {
			$pending = self::count_pending_for_party( $event_id, $party_id );
			if ( 0 === $pending ) {
				return 0;
			}
			if ( $capacity > 0 && self::count_for_event( $event_id )['claimed'] + $pending > $capacity ) {
				return null;
			}

			return self::set_party_pending_status( $event_id, $party_id, self::STATUS_ACTIVE );
		} finally {
			if ( $capacity > 0 ) {
				self::release_capacity_lock( $event_id );
			}
		}
	}

	/**
	 * The venue declines a party's pending names. They stay dead.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $party_id Party ID.
	 * @return int Names denied.
	 */
	public static function deny_pending_for_party( int $event_id, int $party_id ): int {
		return self::set_party_pending_status( $event_id, $party_id, self::STATUS_DENIED );
	}

	/**
	 * Move every pending row of a party to a new status.
	 *
	 * @param int    $event_id Event post ID.
	 * @param int    $party_id Party ID.
	 * @param string $status   STATUS_ACTIVE or STATUS_DENIED.
	 * @return int Rows moved.
	 */
	private static function set_party_pending_status( int $event_id, int $party_id, string $status ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$data = array(
			'status'     => $status,
			'updated_at' => $now,
		);
		if ( self::STATUS_ACTIVE === $status ) {
			$data['issued_at'] = $now;
		} else {
			$data['revoked_at'] = $now;
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; cache is purged by the caller.
			self::table_name(),
			$data,
			array(
				'event_id' => $event_id,
				'party_id' => $party_id,
				'status'   => self::STATUS_PENDING,
			)
		);

		return false === $updated ? 0 : (int) $updated;
	}

	/**
	 * Revoke an active pass. No-op against a pass that is already revoked
	 * or already redeemed — a redemption record must never be erased by a
	 * later unmark; the perk was already given.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $user_id  User ID.
	 * @return bool Whether a pass was revoked.
	 */
	public static function revoke( int $event_id, int $user_id ): bool {
		global $wpdb;
		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		$updated = $wpdb->update(
			$table,
			array(
				'status'     => self::STATUS_REVOKED,
				'revoked_at' => $now,
				'updated_at' => $now,
			),
			array(
				'event_id' => $event_id,
				'user_id'  => $user_id,
				'status'   => self::STATUS_ACTIVE,
			)
		);

		return false !== $updated && $updated > 0;
	}

	/**
	 * Atomically redeem a pass. Safe against a double-tap or two hosts
	 * redeeming at once: the UPDATE's WHERE status='active' clause is the
	 * compare-and-set primitive, not an application-level lock.
	 *
	 * @param int $event_id            Event post ID.
	 * @param int $user_id             Attendee user ID.
	 * @param int $redeemed_by_user_id Host user ID performing the redemption.
	 * @return array|\WP_Error {
	 *     @type bool        $already_redeemed    Whether this call found the pass already redeemed.
	 *     @type string      $redeemed_at         MySQL UTC datetime.
	 *     @type int         $redeemed_by_user_id Host who redeemed it (first winner on a race).
	 * }
	 */
	public static function redeem( int $event_id, int $user_id, int $redeemed_by_user_id ) {
		$pass = self::find_for_user_event( $event_id, $user_id );
		if ( ! $pass ) {
			return new \WP_Error( 'rsvp_pass_not_found', __( 'No pass found for this attendee.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		return self::redeem_row( $pass, $redeemed_by_user_id );
	}

	/**
	 * Atomically redeem a loaded pass row (compare-and-set on status).
	 *
	 * @param array $pass                Pass row.
	 * @param int   $redeemed_by_user_id Host user ID.
	 * @return array|\WP_Error
	 */
	private static function redeem_row( array $pass, int $redeemed_by_user_id ) {
		global $wpdb;
		$table = self::table_name();

		if ( self::STATUS_REVOKED === $pass['status'] ) {
			$message = empty( $pass['user_id'] )
				? __( 'Not on the list: this guest was taken off the guest list.', 'extrachill-events' )
				: __( "This attendee's RSVP was cancelled; their pass is no longer valid.", 'extrachill-events' );
			return new \WP_Error( 'rsvp_pass_revoked', $message, array( 'status' => 409 ) );
		}

		// Pending and denied names (extrachill#1129) were never put on the
		// list by the venue: nothing a band submits works at the door until
		// the venue accepts it.
		if ( self::STATUS_PENDING === $pass['status'] || self::STATUS_DENIED === $pass['status'] ) {
			$message = self::STATUS_PENDING === $pass['status']
				? __( 'Not on the list: the venue has not approved this name yet.', 'extrachill-events' )
				: __( 'Not on the list: the venue declined this name.', 'extrachill-events' );
			return new \WP_Error( 'rsvp_pass_not_approved', $message, array( 'status' => 409 ) );
		}

		if ( self::STATUS_REDEEMED !== $pass['status'] && self::STATUS_ACTIVE !== $pass['status'] ) {
			return new \WP_Error( 'rsvp_pass_not_approved', __( 'Not on the list.', 'extrachill-events' ), array( 'status' => 409 ) );
		}

		if ( self::STATUS_REDEEMED === $pass['status'] ) {
			return array(
				'already_redeemed'    => true,
				'redeemed_at'         => $pass['redeemed_at'],
				'redeemed_by_user_id' => (int) $pass['redeemed_by_user_id'],
			);
		}

		$now = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic CAS; the WHERE status='active' clause is the concurrency primitive, not an application lock.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, redeemed_at = %s, redeemed_by_user_id = %d, updated_at = %s WHERE id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
				self::STATUS_REDEEMED,
				$now,
				$redeemed_by_user_id,
				$now,
				$pass['id'],
				self::STATUS_ACTIVE
			)
		);

		if ( 1 !== (int) $updated ) {
			// Lost the race to a concurrent redeemer (two hosts tapping at
			// the same moment). Report the winner's state, not an error.
			$current = self::find_by_code( (string) $pass['code'] );
			if ( ! $current || self::STATUS_REDEEMED !== $current['status'] ) {
				return new \WP_Error( 'rsvp_pass_revoked', 'This pass is no longer active.', array( 'status' => 409 ) );
			}
			return array(
				'already_redeemed'    => true,
				'redeemed_at'         => $current['redeemed_at'] ?? $now,
				'redeemed_by_user_id' => (int) ( $current['redeemed_by_user_id'] ?? $redeemed_by_user_id ),
			);
		}

		return array(
			'already_redeemed'    => false,
			'redeemed_at'         => $now,
			'redeemed_by_user_id' => $redeemed_by_user_id,
		);
	}
}
