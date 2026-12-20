<?php
/**
 * Data Machine migration `news-wire.post-type`.
 *
 * Thin adapter from Data Machine's migrations API to
 * EC_News_Wire_Post_Type_Migrator. Only loaded from the
 * `datamachine_migrations` filter, i.e. when Data Machine is active.
 *
 * Operator flow:
 *   wp option update ec_news_wire_migration_enabled 1
 *   wp datamachine migrate status
 *   wp datamachine migrate run news-wire.post-type
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-news-wire-post-type-migrator.php';

/**
 * Gated festival_wire → news_wire migration on the Data Machine runner.
 */
class EC_News_Wire_Post_Type_Migration extends \DataMachine\Core\Database\Migrations\Migration {

	/**
	 * Migration logic.
	 *
	 * @var EC_News_Wire_Post_Type_Migrator
	 */
	private EC_News_Wire_Post_Type_Migrator $migrator;

	/**
	 * Construct the adapter.
	 *
	 * @param EC_News_Wire_Post_Type_Migrator|null $migrator Optional logic instance.
	 */
	public function __construct( ?EC_News_Wire_Post_Type_Migrator $migrator = null ) {
		$this->migrator = $migrator ?? new EC_News_Wire_Post_Type_Migrator();
	}

	/**
	 * Stable identifier.
	 */
	public function id(): string {
		return EC_News_Wire_Post_Type_Migrator::ID;
	}

	/**
	 * One-line operator description.
	 */
	public function description(): string {
		return 'Move festival_wire posts to the news_wire post type (gated by ec_news_wire_migration_enabled).';
	}

	/**
	 * Completion marker including the gate state.
	 */
	public function marker(): string {
		return $this->migrator->marker();
	}

	/**
	 * Report remaining work without mutating data.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		return $this->migrator->inspect();
	}

	/**
	 * Process one bounded batch. No-op while gated.
	 *
	 * @param int $limit Maximum posts this invocation may touch.
	 * @return array<string,mixed>
	 */
	public function apply( int $limit ): array {
		return $this->migrator->apply( $limit );
	}

	/**
	 * Whether this site has nothing left to do. True while gated.
	 */
	public function isComplete(): bool {
		return $this->migrator->is_complete();
	}
}
