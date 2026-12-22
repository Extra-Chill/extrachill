<?php
/**
 * Event Source Import Abilities
 *
 * Qualifies, previews, submits, approves, and rejects recurring artist,
 * venue, and regional listings event sources through the canonical generic
 * ability contracts.
 *
 * Substrate consumption (layer purity): the preview probe reuses the raw
 * output of the single `data-machine-events/test-event-scraper` ability
 * execution venue qualification already ran for the events URL — never
 * a second scrape, and never the internal
 * `\DataMachineEvents\…\UniversalWebScraper` class. The approve path
 * uses only public DM abilities (`datamachine/create-pipeline`,
 * `datamachine/create-flow`, `datamachine/get-pipeline-configuration`,
 * `datamachine/update-step-configuration`, `datamachine/run-flow`).
 *
 * All four abilities use `SelectionMode` constants from Data Machine
 * core (issue #320 hard requirement — no bare strings).
 *
 * @package ExtraChillEvents\Abilities
 * @since   0.35.0
 */

namespace ExtraChillEvents\Abilities;

use DataMachine\Core\Selection\SelectionMode;
use ExtraChillEvents\Core\ArtistUrlSubmissionsTable;
use ExtraChillEvents\Core\DataMachineFlowGateway;
use ExtraChillEvents\Core\QualifyFingerprinter;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\VenueExpansionRunner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SubmissionTrustPolicy.php';
require_once dirname( __DIR__ ) . '/core/DataMachineFlowGateway.php';
require_once dirname( __DIR__ ) . '/core/EventSourceHandler.php';

use ExtraChillEvents\Core\EventSourceHandler;

class ArtistUrlImportAbilities {
	/** Feature-owned producer for submitter moderation notifications. */
	private const NOTIFICATION_PRODUCER = 'extrachill-events-artist-url-import';

	/** Legacy scraper reads use the same compatibility fallback as resolution. */
	private const SCRAPER_HANDLER_SLUG = EventSourceHandler::FALLBACK_HANDLER;

	/**
	 * Stable name of the single shared Artist Tour Import pipeline (B1).
	 * One pipeline is reused across every approved artist URL; each
	 * approval creates a NEW FLOW on it.
	 */
	private const SHARED_PIPELINE_NAME = 'Artist Tour Import';

	/**
	 * Stable name of the shared Regional Listings Import pipeline (portable
	 * slug `regional-listings-import`). Listings sources are curated
	 * multi-venue gig lists; each approval creates a NEW FLOW on it. Resolved
	 * through the same public exact-name contract as the artist pipeline.
	 */
	private const LISTINGS_PIPELINE_NAME = 'Regional Listings Import';

	/**
	 * Region-neutral AI system prompt for the shared listings pipeline. It
	 * must not name a city: city "feed for <City>" prompts make the AI reject
	 * shows in neighbouring towns.
	 */
	private const LISTINGS_SYSTEM_PROMPT = "You process events from regional listings sources for the Extra Chill Events feed. A listings source is a curated gig list (a radio station's band schedule, a regional calendar) covering many venues across many towns, so each event can be at any venue in the region the source covers. No venue or city is pre-selected: identify the venue, city/location, performing artist(s), and festival (if any) for each event from the event data. Keep venue and city spelling exactly as extracted. Skip WordPress categories and post tags entirely.\n\nTitles: write the title as a reader would want to see it on a calendar, led by the performing act(s). Fold in support acts when the source gives them.";

	/**
	 * Default schedule interval for newly approved listings flows.
	 */
	private const LISTINGS_DEFAULT_INTERVAL = 'daily';

	/**
	 * Default schedule interval for newly approved artist flows.
	 */
	private const DEFAULT_INTERVAL = 'weekly';

	/**
	 * Allowed scheduling intervals admins can pick during approval.
	 */
	private const ALLOWED_INTERVALS = array( 'hourly', 'every_6_hours', 'twicedaily', 'daily', 'weekly', 'monthly' );

	/**
	 * Fuzzy-match threshold for suggesting an existing artist term from
	 * the auto-detected name. similar_text() percentage.
	 */
	private const ARTIST_FUZZY_MATCH_THRESHOLD = 85;

	/** Page labels that never identify an artist on their own. */
	private const GENERIC_SOURCE_LABELS = array( 'tour', 'tours', 'tour dates', 'dates', 'events', 'upcoming events', 'shows', 'upcoming shows', 'concerts', 'live', 'calendar', 'gigs', 'home', 'schedule', 'official site', 'official website', 'music' );

	/** Host-owned platform/aggregator pages are not bounded recurring entities. */
	private const UNSUPPORTED_SOURCE_HOSTS = array(
		'axs.com'         => 'platform',
		'bandsintown.com' => 'aggregator',
		'dice.fm'         => 'platform',
		'eventbrite.com'  => 'platform',
		'jambase.com'     => 'aggregator',
		'songkick.com'    => 'aggregator',
		'allevents.in'    => 'aggregator',
	);

	/**
	 * Default author for events published by an approved pipeline.
	 */
	private const DEFAULT_POST_AUTHOR = 32;

	private static bool $registered = false;

	/**
	 * Data Machine gateway (see flowGateway()).
	 *
	 * @var DataMachineFlowGateway|null
	 */
	private ?DataMachineFlowGateway $flow_gateway = null;

	/**
	 * Resolve the system agent context used to own pipelines/flows and to
	 * act as a fallback notification actor for non-interactive approvals.
	 *
	 * Reuses datamachine_resolve_system_agent_context(), the substrate helper
	 * that attributes system tasks to the install's default agent (events-bot
	 * in production). Falls back to the default agent user + agent_id resolution
	 * if the helper is unavailable.
	 *
	 * @return array{agent_id:int|null,user_id:int|null}
	 */
	private function resolveSystemAgentContext(): array {
		static $context = null;
		if ( null !== $context ) {
			return $context;
		}

		$context = array(
			'agent_id' => null,
			'user_id'  => null,
		);

		if ( function_exists( 'datamachine_resolve_system_agent_context' ) ) {
			$resolved = datamachine_resolve_system_agent_context();
			if ( ! empty( $resolved['agent_id'] ) ) {
				$context['agent_id'] = (int) $resolved['agent_id'];
			}
			if ( ! empty( $resolved['user_id'] ) ) {
				$context['user_id'] = (int) $resolved['user_id'];
			}
		}

		if (
			( null === $context['agent_id'] || $context['agent_id'] <= 0 || $context['user_id'] <= 0 )
			&& class_exists( '\DataMachine\Core\FilesRepository\DirectoryManager' )
		) {
			$default_user_id = (int) \DataMachine\Core\FilesRepository\DirectoryManager::get_default_agent_user_id();
			if ( $default_user_id > 0 ) {
				$context['user_id'] = $default_user_id;
				if ( function_exists( 'datamachine_resolve_or_create_agent_id' ) ) {
					$agent_id = datamachine_resolve_or_create_agent_id( $default_user_id );
					if ( $agent_id > 0 ) {
						$context['agent_id'] = $agent_id;
					}
				}
			}
		}

		return $context;
	}

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	/**
	 * Register the event-source abilities. Registration is gated on
	 * `wp_abilities_api_init` so registration is idempotent regardless
	 * of when this class is instantiated.
	 */
	private function registerAbilities(): void {
		$register_callback = function () {
			$this->registerGenericAbilities();
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/** Register the source-neutral contracts. */
	private function registerGenericAbilities(): void {
		$qualify_schema = array(
			'type'       => 'object',
			'required'   => array( 'url' ),
			'properties' => array(
				'url' => array(
					'type'   => 'string',
					'format' => 'uri',
				),
			),
		);

		wp_register_ability(
			'extrachill/qualify-event-source',
			array(
				'label'               => __( 'Qualify Event Source', 'extrachill-events' ),
				'description'         => __( 'Discover and test a canonical recurring event source, classify its bounded domain identity, and recommend moderation routing.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => $qualify_schema,
				'output_schema'       => $this->qualificationOutputSchema(),
				'execute_callback'    => array( $this, 'executeQualifyEventSource' ),
				'permission_callback' => array( $this, 'permissionLoggedIn' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);

		wp_register_ability(
			'extrachill-events/preview-event-source',
			array(
				'label'               => __( 'Preview Event Source', 'extrachill-events' ),
				'description'         => __( 'Preview a qualified recurring event source.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => $qualify_schema,
				'output_schema'       => $this->qualificationOutputSchema(),
				'execute_callback'    => array( $this, 'executePreview' ),
				'permission_callback' => array( $this, 'permissionLoggedIn' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);

		wp_register_ability(
			'extrachill-events/record-event-source-preview-timeout',
			array(
				'label'               => __( 'Record Event Source Preview Timeout', 'extrachill-events' ),
				'description'         => __( 'Record that a signed-in browser stopped waiting for an event source preview.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'url', 'duration_ms' ),
					'additionalProperties' => false,
					'properties'           => array(
						'url'         => array(
							'type'      => 'string',
							'maxLength' => 4096,
						),
						'duration_ms' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 2147483647,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'recorded' ),
					'properties' => array( 'recorded' => array( 'type' => 'boolean' ) ),
				),
				'execute_callback'    => array( $this, 'executeRecordPreviewTimeout' ),
				'permission_callback' => array( $this, 'permissionLoggedIn' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);

		wp_register_ability(
			'extrachill-events/submit-event-source',
			array(
				'label'               => __( 'Submit Event Source', 'extrachill-events' ),
				'description'         => __( 'Server-side requalify and persist an event source. Events staff submissions are approved immediately; others go to moderation.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'url' ),
					'properties' => array(
						'url'           => array(
							'type'   => 'string',
							'format' => 'uri',
						),
						'contact_email' => array( 'type' => 'string' ),
						'contact_name'  => array( 'type' => 'string' ),
						'pipeline_id'   => array(
							'type'        => 'integer',
							'description' => __( 'City pipeline for a staff venue submission whose own city pipeline cannot be found. Ignored for other submitters.', 'extrachill-events' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'success', 'submission_id', 'status', 'message', 'events_found', 'source_kind' ),
					'properties' => array(
						'success'       => array( 'type' => 'boolean' ),
						'submission_id' => array( 'type' => 'integer' ),
						'status'        => array( 'type' => 'string' ),
						'message'       => array( 'type' => 'string' ),
						'events_found'  => array( 'type' => 'integer' ),
						'source_kind'   => array(
							'type' => 'string',
							'enum' => array( 'artist', 'venue', 'listing', 'promoter' ),
						),
						'auto_approved' => array( 'type' => 'boolean' ),
						'flow_id'       => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'executeSubmit' ),
				'permission_callback' => array( $this, 'permissionLoggedIn' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);

		$approval_properties = array(
			'submission_id'     => array( 'type' => 'integer' ),
			'source_kind'       => array(
				'type' => 'string',
				'enum' => array( 'artist', 'venue', 'listing', 'promoter', 'unknown' ),
			),
			'entity_term_id'    => array( 'type' => 'integer' ),
			'entity_name'       => array( 'type' => 'string' ),
			'artist_term_id'    => array( 'type' => 'integer' ),
			'artist_name'       => array( 'type' => 'string' ),
			'venue_term_id'     => array( 'type' => 'integer' ),
			'venue_name'        => array( 'type' => 'string' ),
			'pipeline_id'       => array( 'type' => 'integer' ),
			'schedule_interval' => array( 'type' => 'string' ),
		);
		wp_register_ability(
			'extrachill-events/approve-event-source-submission',
			array(
				'label'               => __( 'Approve Event Source Submission', 'extrachill-events' ),
				'description'         => __( 'Approve a moderated artist, venue, or regional listings source through its existing owner flow primitive.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'submission_id' ),
					'properties' => $approval_properties,
				),
				'output_schema'       => array(
					'oneOf' => array(
						array(
							'type'       => 'object',
							'required'   => array( 'success', 'pipeline_id', 'flow_id', 'source_kind', 'artist_term_id' ),
							'properties' => array(
								'success'        => array( 'type' => 'boolean' ),
								'pipeline_id'    => array( 'type' => 'integer' ),
								'flow_id'        => array( 'type' => 'integer' ),
								'source_kind'    => array(
									'type' => 'string',
									'enum' => array( 'artist' ),
								),
								'artist_term_id' => array( 'type' => 'integer' ),
								'events_imported_immediately' => array( 'type' => array( 'integer', 'null' ) ),
							),
						),
						array(
							'type'       => 'object',
							'required'   => array( 'success', 'pipeline_id', 'flow_id', 'source_kind', 'venue_term_id' ),
							'properties' => array(
								'success'       => array( 'type' => 'boolean' ),
								'pipeline_id'   => array( 'type' => 'integer' ),
								'flow_id'       => array( 'type' => 'integer' ),
								'source_kind'   => array(
									'type' => 'string',
									'enum' => array( 'venue' ),
								),
								'venue_term_id' => array( 'type' => 'integer' ),
							),
						),
						array(
							'type'       => 'object',
							'required'   => array( 'success', 'pipeline_id', 'flow_id', 'source_kind' ),
							'properties' => array(
								'success'              => array( 'type' => 'boolean' ),
								'pipeline_id'          => array( 'type' => 'integer' ),
								'flow_id'              => array( 'type' => 'integer' ),
								'source_kind'          => array(
									'type' => 'string',
									'enum' => array( 'listing', 'promoter' ),
								),
								'linked_existing_flow' => array( 'type' => 'boolean' ),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'executeApprove' ),
				'permission_callback' => array( $this, 'permissionAdmin' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);

		wp_register_ability(
			'extrachill-events/reject-event-source-submission',
			array(
				'label'               => __( 'Reject Event Source Submission', 'extrachill-events' ),
				'description'         => __( 'Reject a moderated event source.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'submission_id' ),
					'properties' => array(
						'submission_id' => array( 'type' => 'integer' ),
						'reason'        => array( 'type' => 'string' ),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'success' ),
					'properties' => array( 'success' => array( 'type' => 'boolean' ) ),
				),
				'execute_callback'    => array( $this, 'executeReject' ),
				'permission_callback' => array( $this, 'permissionAdmin' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	/** JSON Schema for qualification and generic preview responses. */
	private function qualificationOutputSchema(): array {
		$binding = array(
			'type'       => 'object',
			'properties' => array(
				'taxonomy' => array( 'type' => 'string' ),
				'term_id'  => array( 'type' => array( 'integer', 'null' ) ),
				'name'     => array( 'type' => 'string' ),
			),
		);
		return array(
			'type'       => 'object',
			'required'   => array( 'success', 'qualified', 'canonical_events_url', 'source_identity_url', 'verdict', 'events_found', 'events_preview', 'extraction_method', 'source_kind', 'classification_confidence', 'entity_candidates', 'existing_coverage', 'warnings', 'recommended_route', 'recommended_binding', 'recurring_eligible' ),
			'properties' => array(
				'success'                   => array( 'type' => 'boolean' ),
				'qualified'                 => array( 'type' => 'boolean' ),
				'canonical_events_url'      => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'source_identity_url'       => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'verdict'                   => array( 'type' => 'string' ),
				'events_found'              => array( 'type' => 'integer' ),
				'events_preview'            => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'title'     => array( 'type' => 'string' ),
							'startDate' => array( 'type' => 'string' ),
							'startTime' => array( 'type' => 'string' ),
							'venue'     => array( 'type' => 'string' ),
							'ticketUrl' => array( 'type' => 'string' ),
						),
					),
				),
				'extraction_method'         => array( 'type' => 'string' ),
				'source_kind'               => array(
					'type' => 'string',
					'enum' => array( 'artist', 'venue', 'listing', 'promoter', 'unknown' ),
				),
				'classification_confidence' => array(
					'type' => 'string',
					'enum' => array( 'low', 'medium', 'high' ),
				),
				'entity_candidates'         => array(
					'type'  => 'array',
					'items' => $binding,
				),
				'existing_coverage'         => array(
					'type'       => 'object',
					'required'   => array( 'covered', 'type' ),
					'properties' => array(
						'covered'   => array( 'type' => 'boolean' ),
						'type'      => array( 'type' => 'string' ),
						'flow_id'   => array( 'type' => 'integer' ),
						'flow_name' => array( 'type' => 'string' ),
					),
				),
				'warnings'                  => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'recommended_route'         => array(
					'type' => 'string',
					'enum' => array( 'moderation', 'reject_duplicate', 'explicit_review' ),
				),
				'recommended_binding'       => $binding,
				'recurring_eligible'        => array( 'type' => 'boolean' ),
				'scope_evidence'            => array(
					'type'       => 'object',
					'required'   => array( 'bounded', 'type', 'host' ),
					'properties' => array(
						'bounded'          => array( 'type' => 'boolean' ),
						'type'             => array( 'type' => 'string' ),
						'host'             => array( 'type' => 'string' ),
						'official_host'    => array( 'type' => 'string' ),
						'event_page_shape' => array( 'type' => 'string' ),
					),
				),
				'detected_format'           => array( 'type' => 'string' ),
				'source_metadata'           => array( 'type' => 'object' ),
				'suggested_artist_name'     => array( 'type' => 'string' ),
				'suggested_artist_term_id'  => array( 'type' => array( 'integer', 'null' ) ),
			),
		);
	}

	// ────────────────────────────────────────────────────────────────────
	// Ability registration
	// ────────────────────────────────────────────────────────────────────

	// ────────────────────────────────────────────────────────────────────
	// Permission callbacks
	// ────────────────────────────────────────────────────────────────────

	public function permissionLoggedIn(): bool {
		$is_cli = defined( 'WP_CLI' ) ? wp_validate_boolean( constant( 'WP_CLI' ) ) : false;
		if ( $is_cli ) {
			return true;
		}
		return is_user_logged_in();
	}

	public function permissionAdmin(): bool {
		$is_cli = defined( 'WP_CLI' ) ? wp_validate_boolean( constant( 'WP_CLI' ) ) : false;
		if ( $is_cli ) {
			return true;
		}
		return current_user_can( 'manage_options' );
	}

	/** Testable admission seam; mutations must always call this fresh. */
	protected function qualifyForAdmission( string $url ) {
		return $this->executeQualifyEventSource( array( 'url' => $url ) );
	}

	/**
	 * Source-neutral qualification facade over the existing venue qualifier
	 * and Data Machine Events scraper handler.
	 */
	public function executeQualifyEventSource( array $input ) {
		$url = $this->normalizeInputUrl( (string) ( $input['url'] ?? '' ) );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$source = EventSourceHandler::resolve( $url );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( ! EventSourceHandler::is_web( $source ) ) {
			return $this->qualifyClaimedSource( $url, $source );
		}

		$qualification = ( new VenueQualificationAbilities() )->qualifyWithPage(
			array(
				'url'             => $url,
				'persist_verdict' => true,
			)
		);
		if ( is_wp_error( $qualification ) ) {
			return $qualification;
		}
		$fetched_page = (array) ( $qualification['page'] ?? array() );
		$scrape       = (array) ( $qualification['scrape'] ?? array() );
		unset( $qualification['page'], $qualification['scrape'] );

		$events_url = $this->normalizeInputUrl( (string) ( $qualification['events_url'] ?? $url ) );
		if ( is_wp_error( $events_url ) ) {
			$events_url = $url;
		}
		$identity_url = ArtistUrlSubmissionsTable::normalize_url( $events_url );
		$probe        = $this->probeUrl( $events_url, $fetched_page, $scrape );
		if ( is_wp_error( $probe ) ) {
			return $probe;
		}

		$classification = $this->classifySource( $events_url, $probe, $qualification );
		$coverage       = array(
			'covered' => false,
			'type'    => 'none',
		);
		$flow           = ( new VenueExpansionRunner() )->lookupExistingFlow( $events_url, 'artist' === $classification['source_kind'] );
		if ( $flow ) {
			$coverage = array(
				'covered'   => true,
				'type'      => 'universal_scraper_flow',
				'flow_id'   => (int) ( $flow['flow_id'] ?? 0 ),
				'flow_name' => (string) ( $flow['flow_name'] ?? '' ),
			);
		}
		foreach ( (array) ( $qualification['warnings'] ?? array() ) as $warning ) {
			if ( false !== stripos( (string) $warning, 'already covered' ) ) {
				$coverage = array(
					'covered' => true,
					'type'    => 'platform_pipeline',
				);
				break;
			}
		}

		$host_scope = $this->unsupportedHostScope( $events_url );
		if ( $host_scope && empty( $coverage['covered'] ) ) {
			$coverage = array(
				'covered' => false,
				'type'    => 'unsupported_' . $host_scope,
			);
		}
		$warnings = array_values( array_unique( array_merge( (array) ( $qualification['warnings'] ?? array() ), $classification['warnings'] ) ) );
		if ( ! empty( $coverage['covered'] ) ) {
			$warnings[] = __( 'This source is already covered and should not create another recurring flow.', 'extrachill-events' );
		}

		$recurring_eligible = ! empty( $qualification['qualified'] )
			&& (int) $probe['events_found'] >= 2
			&& in_array( $classification['source_kind'], array( 'artist', 'venue', 'listing' ), true )
			&& empty( $coverage['covered'] );
		$extraction_method  = '' !== (string) $probe['detected_format']
			? (string) $probe['detected_format']
			: (string) ( $qualification['method'] ?? '' );

		return array(
			'success'                   => (int) $probe['events_found'] > 0,
			'qualified'                 => ! empty( $qualification['qualified'] ),
			'canonical_events_url'      => $events_url,
			'source_identity_url'       => $identity_url,
			'verdict'                   => (string) ( $qualification['verdict'] ?? '' ),
			'events_found'              => (int) $probe['events_found'],
			'events_preview'            => $probe['events_preview'],
			'extraction_method'         => $extraction_method,
			'source_kind'               => $classification['source_kind'],
			'classification_confidence' => $classification['confidence'],
			'scope_evidence'            => $classification['scope_evidence'],
			'entity_candidates'         => $classification['candidates'],
			'existing_coverage'         => $coverage,
			'warnings'                  => array_values( array_unique( $warnings ) ),
			'recommended_route'         => $recurring_eligible ? 'moderation' : ( ! empty( $coverage['covered'] ) ? 'reject_duplicate' : 'explicit_review' ),
			'recommended_binding'       => $classification['binding'],
			'recurring_eligible'        => $recurring_eligible,
			'detected_format'           => (string) $probe['detected_format'],
			'source_metadata'           => $probe['source_metadata'],
			'suggested_artist_name'     => 'artist' === $classification['source_kind'] ? (string) ( $classification['binding']['name'] ?? '' ) : '',
			'suggested_artist_term_id'  => 'artist' === $classification['source_kind'] ? ( $classification['binding']['term_id'] ?? null ) : null,
		);
	}

	/** Classify a readable profile using canonical taxonomy identity, never a caption guess. */
	private function qualifyClaimedSource( string $url, array $source ) {
		$result = EventSourceHandler::preflight( $source );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$metadata = (array) ( $result['items'][0]['data']['metadata'] ?? array() );
		$name     = (string) ( $metadata['account_name'] ?? $source['handler_config']['username'] ?? '' );
		$binding  = array();
		$kind     = 'unknown';
		foreach ( array( 'venue', 'promoter', 'artist' ) as $taxonomy ) {
			$term_id = $this->matchTerm( $name, $taxonomy );
			if ( class_exists( '\\DataMachineEvents\\Core\\InstagramHandle' ) ) {
				$handle = \DataMachineEvents\Core\InstagramHandle::normalize( (string) ( $source['handler_config']['username'] ?? '' ) );
				$terms  = is_wp_error( $handle ) || '' === $handle ? array() : get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'meta_query' => array(
							array(
								'key'   => 'venue' === $taxonomy ? '_venue_instagram' : 'instagram',
								'value' => $handle,
							),
						),
					)
				);
				if ( ! is_wp_error( $terms ) && ! is_wp_error( $handle ) && '' !== $handle ) {
					foreach ( $terms as $term ) {
						if ( \DataMachineEvents\Core\InstagramHandle::read( (int) $term->term_id, $taxonomy ) === $handle ) {
							$term_id = (int) $term->term_id;
							$name    = $term->name;
							break;
						}
					}
				}
			}
			if ( $term_id ) {
				$kind    = $taxonomy;
				$binding = array(
					'taxonomy' => $taxonomy,
					'term_id'  => $term_id,
					'name'     => $name,
				);
				break;
			}
		}
		$readable = ! empty( $result['success'] );
		return array(
			'success'                   => $readable,
			'qualified'                 => $readable,
			'canonical_events_url'      => $url,
			'source_identity_url'       => ArtistUrlSubmissionsTable::normalize_url( $url ),
			'verdict'                   => $readable ? 'qualified' : 'unreadable',
			'events_found'              => 0,
			'events_preview'            => array(),
			'extraction_method'         => $source['handler_slug'],
			'detected_format'           => $source['handler_slug'],
			'source_kind'               => $kind,
			'classification_confidence' => $binding ? 'high' : 'low',
			'scope_evidence'            => $this->claimedScopeEvidence( $url, (string) $source['handler_slug'], $binding ),
			'entity_candidates'         => $binding ? array( $binding ) : array(),
			'existing_coverage'         => array(
				'covered' => false,
				'type'    => 'none',
			),
			'warnings'                  => $binding ? array() : array( 'No canonical entity matches this account. Explicit review is required.' ),
			'recommended_route'         => $binding ? 'moderation' : 'explicit_review',
			'recommended_binding'       => $binding,
			'recurring_eligible'        => $readable && ! empty( $binding ),
			'source_metadata'           => $metadata,
			'suggested_artist_name'     => 'artist' === $kind ? $name : '',
			'suggested_artist_term_id'  => 'artist' === $kind ? $binding['term_id'] : null,
			'handler_slug'              => $source['handler_slug'],
			'handler_config'            => $source['handler_config'],
		);
	}

	/**
	 * Scope evidence for a claimed (handler-backed) source such as an Instagram account.
	 *
	 * Matches the shared qualification output schema: the account is bounded when it
	 * resolves to one canonical entity, and its type is the handler that reads it.
	 */
	private function claimedScopeEvidence( string $url, string $handler_slug, array $binding ): array {
		return array(
			'bounded'        => ! empty( $binding ),
			'type'           => $handler_slug,
			'host'           => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			'source_handler' => $handler_slug,
		);
	}

	/** Validate an operational http(s) source URL without changing its query. */
	private function normalizeInputUrl( string $raw_url ) {
		$url = esc_url_raw( $raw_url );
		if ( '' === $url ) {
			return new \WP_Error( 'invalid_url', __( 'URL is required.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new \WP_Error( 'invalid_protocol', __( 'Only http and https URLs are supported.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return new \WP_Error( 'invalid_url', __( 'URL could not be parsed.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		return preg_replace( '/#.*$/', '', $url );
	}

	/** Classify bounded artist/venue identity from repeated extracted events. */
	protected function classifySource( string $url, array $probe, array $qualification = array() ): array {
		$venues             = array();
		$performers         = array();
		$missing_headliners = false;
		foreach ( (array) ( $probe['raw_events'] ?? array() ) as $event ) {
			$venue = $event['venue'] ?? '';
			if ( is_array( $venue ) ) {
				$venue = $venue['name'] ?? '';
			}
			$performer = $this->eventHeadliner( $event );
			if ( '' === $performer ) {
				$missing_headliners = true;
			}
			if ( is_string( $venue ) && '' !== trim( $venue ) ) {
				$venues[ strtolower( trim( $venue ) ) ] = trim( $venue );
			}
			if ( '' !== $performer ) {
				$performers[ $this->normalizeArtistName( $performer ) ] = trim( $performer );
			}
		}

		$artist = $this->suggestArtist( $url, $probe );
		if ( empty( $performers ) && count( $venues ) > 1 ) {
			$artist = $this->sharedTitleArtist( $probe, $artist );
		}
		$venue_name = 1 === count( $venues ) ? (string) reset( $venues ) : '';
		$candidates = array();
		if ( '' !== $artist['name'] ) {
			$candidates[] = array(
				'source_kind' => 'artist',
				'taxonomy'    => 'artist',
				'term_id'     => $artist['term_id'],
				'name'        => $artist['name'],
			);
		}
		$venue_term_id = $this->matchTerm( $venue_name, 'venue' );
		if ( '' !== $venue_name ) {
			$candidates[] = array(
				'source_kind' => 'venue',
				'taxonomy'    => 'venue',
				'term_id'     => $venue_term_id,
				'name'        => $venue_name,
			);
		}

		$kind              = 'unknown';
		$confidence        = 'low';
		$warnings          = array();
		$scope_evidence    = array(
			'bounded'          => false,
			'type'             => 'none',
			'host'             => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			'event_page_shape' => (string) ( $qualification['fingerprint']['structured_data']['event_page_shape'] ?? '' ),
		);
		$binding           = array(
			'taxonomy' => '',
			'term_id'  => null,
			'name'     => '',
		);
		$unsupported_scope = $this->unsupportedHostScope( $url );
		if ( $unsupported_scope ) {
			$warnings[] = sprintf(
				/* translators: %s: unsupported source scope. */
				__( 'This %s host is not a bounded artist or venue source.', 'extrachill-events' ),
				$unsupported_scope
			);
		} elseif ( (int) $probe['events_found'] < 2 ) {
			$warnings[] = __( 'A one-off event page is not enough evidence for a recurring source.', 'extrachill-events' );
		} elseif ( 1 === count( $venues ) && count( $performers ) > 1 ) {
			$ownership = $this->venueOwnershipEvidence( $venue_term_id, $url );
			if ( $ownership['bounded'] ) {
				$kind           = 'venue';
				$confidence     = 'high';
				$scope_evidence = $ownership;
				$binding        = array(
					'taxonomy' => 'venue',
					'term_id'  => $venue_term_id,
					'name'     => $venue_name,
				);
			} else {
				$warnings[] = __( 'Repeated venue data does not prove that this host is the venue’s official source.', 'extrachill-events' );
			}
		} elseif ( 1 === count( $performers ) && ! $missing_headliners && count( $venues ) > 1 ) {
			$performer_name = (string) reset( $performers );
			$performer_id   = $this->matchTerm( $performer_name, 'artist' );
			$kind           = 'artist';
			$confidence     = null !== $performer_id ? 'high' : 'medium';
			$scope_evidence = array(
				'bounded' => true,
				'type'    => 'single_performer_multiple_venues',
				'host'    => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			);
			$binding        = array(
				'taxonomy' => 'artist',
				'term_id'  => $performer_id,
				'name'     => $performer_name,
			);
		} elseif ( 0 === count( $performers ) && count( $venues ) > 1 && $this->isMultiArtistListing( $probe, $artist ) ) {
			// Performerless titles that name many different acts are a regional
			// listings page, not one artist's tour widget (#1347). Route it to
			// the shared Regional Listings Import pipeline (#1515).
			$kind           = 'listing';
			$confidence     = 'medium';
			$scope_evidence = array(
				'bounded' => true,
				'type'    => 'multi_artist_listing',
				'host'    => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			);
			$binding        = array(
				'taxonomy' => '',
				'term_id'  => null,
				'name'     => $this->listingSourceName( $url, $probe ),
			);
			$warnings[]     = __( 'Event titles name many different acts across multiple venues; this looks like a multi-artist listings source, not one artist or venue.', 'extrachill-events' );
		} elseif ( 0 === count( $performers ) && count( $venues ) > 1 && $this->isCredibleSiteArtist( $artist ) ) {
			// Tour widgets (Seated, Bandsintown embeds) list dates without a
			// per-event performer; the artist is implied by the site itself.
			$kind           = 'artist';
			$confidence     = null !== $artist['term_id'] ? 'high' : 'medium';
			$scope_evidence = array(
				'bounded' => true,
				'type'    => 'shared_title' === $artist['source'] ? 'shared_title_multiple_venues' : 'site_artist_multiple_venues',
				'host'    => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			);
			$binding        = array(
				'taxonomy' => 'artist',
				'term_id'  => $artist['term_id'],
				'name'     => $artist['name'],
			);
		} else {
			$warnings[] = __( 'The extracted events do not establish one bounded artist or venue identity.', 'extrachill-events' );
		}

		return array(
			'source_kind'    => $kind,
			'confidence'     => $confidence,
			'candidates'     => $candidates,
			'warnings'       => $warnings,
			'binding'        => $binding,
			'scope_evidence' => $scope_evidence,
		);
	}

	/**
	 * Recognize performerless tours whose titles corroborate an artist identity.
	 * Require at least two titles and 80% of all extracted events, including
	 * untitled events, so a small matching subset cannot establish scope.
	 *
	 * @param array $probe  Extracted event probe.
	 * @param array $artist Site-derived artist candidate.
	 * @return array Corroborated artist or the original candidate.
	 */
	private function sharedTitleArtist( array $probe, array $artist ): array {
		$events = (array) ( $probe['raw_events'] ?? array() );
		$titles = array();
		$names  = array();
		foreach ( $events as $event ) {
			$title = $event['title'] ?? '';
			if ( ! is_string( $title ) || '' === trim( $title ) ) {
				continue;
			}
			$title          = trim( preg_replace( '/\s+/u', ' ', $title ) );
			$key            = strtolower( $title );
			$titles[ $key ] = ( $titles[ $key ] ?? 0 ) + 1;
			$names[ $key ]  = $title;
		}
		arsort( $titles );
		$key = key( $titles );
		if ( null === $key || $titles[ $key ] < 2 || $titles[ $key ] < 0.8 * count( $events ) ) {
			return $artist;
		}
		$name = $names[ $key ];
		if ( $this->isGenericSourceLabel( $name ) ) {
			return $artist;
		}
		$term_id      = $this->matchTerm( $name, 'artist' );
		$matches_site = sanitize_title( $name ) === sanitize_title( (string) $artist['name'] );
		if ( null === $term_id && ! $matches_site ) {
			return $artist;
		}
		return array(
			'name'    => $name,
			'term_id' => $term_id,
			'source'  => 'shared_title',
		);
	}

	/**
	 * Recognize performerless multi-venue pages whose titles are themselves
	 * different acts (regional listings, station band schedules) (#1347).
	 *
	 * A title is "foreign" when it neither names the site artist nor repeats
	 * the event's own venue. Tour widgets title dates with the artist, the tour,
	 * the venue, or nothing, so a listing needs at least three distinct foreign
	 * titles that also cover at least half of all extracted events. That keeps
	 * a tour with a couple of specially named shows classified as an artist.
	 * No single title may cover half of the events either: a page dominated by
	 * one act is that act's tour with outliers, not a listings source (#1515).
	 *
	 * @param array $probe  Extracted event probe.
	 * @param array $artist Site-derived artist candidate.
	 */
	private function isMultiArtistListing( array $probe, array $artist ): bool {
		$events      = (array) ( $probe['raw_events'] ?? array() );
		$artist_slug = sanitize_title( (string) ( $artist['name'] ?? '' ) );
		$distinct    = array();
		$foreign     = 0;
		foreach ( $events as $event ) {
			$title = is_array( $event ) ? ( $event['title'] ?? '' ) : '';
			if ( ! is_string( $title ) || '' === trim( $title ) ) {
				continue;
			}
			$title_slug = sanitize_title( $title );
			if ( '' === $title_slug ) {
				continue;
			}
			if ( '' !== $artist_slug && false !== strpos( $title_slug, $artist_slug ) ) {
				continue;
			}
			$venue = $event['venue'] ?? '';
			if ( is_array( $venue ) ) {
				$venue = $venue['name'] ?? '';
			}
			if ( is_string( $venue ) && '' !== trim( $venue ) && sanitize_title( $venue ) === $title_slug ) {
				continue;
			}
			$distinct[ $title_slug ] = ( $distinct[ $title_slug ] ?? 0 ) + 1;
			++$foreign;
		}
		$dominant = empty( $distinct ) ? 0 : max( $distinct );
		return count( $distinct ) >= 3 && $foreign >= 0.5 * count( $events ) && $dominant < 0.5 * count( $events );
	}

	/**
	 * Name a listings source by its site branding (og:site_name), falling back
	 * to the host. Page titles describe the schedule ("Live Music & Band
	 * Schedule"), not the source, so they are not used.
	 *
	 * @param string $url   Source URL.
	 * @param array  $probe Extracted event probe.
	 */
	private function listingSourceName( string $url, array $probe ): string {
		$html = (string) ( $probe['page_html'] ?? '' );
		// Quote-delimited capture: site names often contain apostrophes ("Mo's Place Radio").
		if ( '' !== $html && preg_match( '/<meta\s[^>]*property=(["\'])og:site_name\1[^>]*\scontent=(["\'])(.*?)\2/is', $html, $m ) ) {
			$name = trim( html_entity_decode( $m[3], ENT_QUOTES ) );
			if ( '' !== $name && ! $this->isGenericSourceLabel( $name ) ) {
				return $name;
			}
		}
		$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$root = '' !== $host ? explode( '.', $host )[0] : '';
		return '' !== $root ? $this->titleCaseFromSlug( $root ) : '';
	}

	/**
	 * A site-derived artist is credible when it matches an existing artist
	 * term, or comes from page metadata rather than a bare domain guess.
	 */
	private function isCredibleSiteArtist( array $artist ): bool {
		$name = trim( (string) ( $artist['name'] ?? '' ) );
		if ( '' === $name || $this->isGenericSourceLabel( $name ) ) {
			return false;
		}
		return null !== ( $artist['term_id'] ?? null ) || 'domain' !== ( $artist['source'] ?? '' );
	}

	/** Return the unsupported scope for a known platform/aggregator host. */
	private function unsupportedHostScope( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		foreach ( self::UNSUPPORTED_SOURCE_HOSTS as $domain => $scope ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return $scope;
			}
		}
		return '';
	}

	/** Prove venue ownership by matching the source to its stored official website. */
	private function venueOwnershipEvidence( ?int $venue_term_id, string $url ): array {
		$source_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$website     = '';
		if ( $venue_term_id && function_exists( 'data_machine_events_get_venue_data' ) ) {
			$data    = data_machine_events_get_venue_data( $venue_term_id );
			$website = is_array( $data ) ? (string) ( $data['website'] ?? '' ) : '';
		} elseif ( $venue_term_id ) {
			$website = (string) get_term_meta( $venue_term_id, '_venue_website', true );
		}
		$website_host = strtolower( (string) wp_parse_url( $website, PHP_URL_HOST ) );
		$matches      = '' !== $source_host && '' !== $website_host
			&& ( $source_host === $website_host || str_ends_with( $source_host, '.' . $website_host ) || str_ends_with( $website_host, '.' . $source_host ) );
		return array(
			'bounded'       => $matches,
			'type'          => $matches ? 'official_venue_website' : 'unverified_venue_host',
			'host'          => $source_host,
			'official_host' => $website_host,
		);
	}

	/** Read the first billed artist from supported extracted event packets. */
	private function eventHeadliner( array $event ): string {
		$performer = $event['artists'] ?? $event['lineup'] ?? $event['performer'] ?? $event['artist'] ?? '';
		if ( is_array( $performer ) && array_is_list( $performer ) ) {
			$performer = $performer[0] ?? '';
		}
		if ( is_array( $performer ) ) {
			$performer = $performer['title'] ?? $performer['name'] ?? '';
		}
		return is_string( $performer ) ? trim( $performer ) : '';
	}

	/** Compare identity, not typography or a leading definite article. */
	private function normalizeArtistName( string $name ): string {
		$name = strtolower( remove_accents( $name ) );
		$name = preg_replace( '/[^\p{L}\p{N}\s]/u', '', $name );
		$name = trim( preg_replace( '/\s+/u', ' ', $name ) );
		return preg_replace( '/^the\s+/u', '', $name );
	}

	/** Exact taxonomy candidate lookup without creating terms during preview. */
	private function matchTerm( string $name, string $taxonomy ): ?int {
		if ( '' === $name || ! taxonomy_exists( $taxonomy ) ) {
			return null;
		}
		$term = get_term_by( 'name', $name, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			$term = get_term_by( 'slug', sanitize_title( $name ), $taxonomy );
		}
		if ( $term instanceof \WP_Term ) {
			return (int) $term->term_id;
		}
		if ( 'artist' === $taxonomy ) {
			// Prefilter on the most selective word; the artist taxonomy is large.
			$normalized = $this->normalizeArtistName( $name );
			$words      = explode( ' ', $normalized );
			usort( $words, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
			$terms = '' === $normalized ? array() : get_terms(
				array(
					'taxonomy'   => 'artist',
					'hide_empty' => false,
					'fields'     => 'id=>name',
					'name__like' => $words[0],
					'number'     => 200,
				)
			);
			if ( '' !== $normalized && ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term_id => $term_name ) {
					if ( $normalized === $this->normalizeArtistName( (string) $term_name ) ) {
						return (int) $term_id;
					}
				}
			}
		}
		return null;
	}

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executePreview( array $input ) {
		$url           = (string) ( $input['url'] ?? '' );
		$started       = hrtime( true );
		$qualification = array();
		$result        = null;
		// Finish recording even if the browser gives up before qualification returns.
		$previous_abort_setting = ignore_user_abort( true );
		try {
			$result = $this->preview( $url, $qualification );
			return $result;
		} finally {
			try {
				$outcome = is_wp_error( $result ) ? (string) $result->get_error_code() : ( is_array( $result ) ? 'success' : 'preview_failed' );
				$this->trackPreview( $url, $outcome, (int) round( ( hrtime( true ) - $started ) / 1e6 ), 'server', $qualification );
			} finally {
				ignore_user_abort( (bool) $previous_abort_setting );
			}
		}
	}

	/** Record browser timeouts separately from the server qualification result. */
	public function executeRecordPreviewTimeout( array $input ): array {
		$recorded = $this->trackPreview( (string) $input['url'], 'timeout', (int) $input['duration_ms'], 'browser' );
		return array( 'recorded' => $recorded );
	}

	/** Write only bounded, diagnostic metadata. Never send the raw URL to analytics. */
	private function trackPreview( string $url, string $outcome, int $duration_ms, string $origin, array $qualification = array() ): bool {
		if ( ! function_exists( 'extrachill_track_analytics_event' ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		$host  = strtolower( $parts['host'] ?? '' );
		$path  = '';
		if ( preg_match( '/\A[a-z0-9.-]{1,253}\z/', $host ) && in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			// Free-form path segments can contain names, emails, or private tokens.
			// Keep recognizable calendar routes and the shape, not arbitrary slugs.
			$public_segments = array( 'calendar', 'calendars', 'event', 'events', 'e', 'show', 'shows', 'tour', 'tour-dates', 'schedule', 'live', 'upcoming', 'tickets', 'venue', 'venues', 'festival', 'festivals', 'music', 'whats-on' );
			$segments        = explode( '/', trim( $parts['path'] ?? '', '/' ), 9 );
			foreach ( $segments as $segment ) {
				if ( '' === $segment ) {
					continue;
				}
				$segment = strtolower( $segment );
				$path   .= '/' . ( in_array( $segment, $public_segments, true ) ? $segment : ':redacted' );
			}
			$path = '' !== $path ? $path : '/';
		} else {
			$host = '';
		}

		return false !== extrachill_track_analytics_event(
			'event_source_preview',
			array(
				'url_host'          => $host,
				'url_path'          => $path,
				'outcome'           => $outcome,
				'origin'            => $origin,
				'verdict'           => $qualification['verdict'] ?? null,
				'extraction_method' => $qualification['extraction_method'] ?? null,
				'events_found'      => $qualification['events_found'] ?? null,
				'duration_ms'       => $duration_ms,
			)
		);
	}

	/** Run a preview and retain qualification metadata even when admission fails. */
	private function preview( string $url, array &$qualification ) {
		$normalized = $this->normalizeInputUrl( $url );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$existing = ArtistUrlSubmissionsTable::find_tracked_by_url( $normalized );
		if ( $existing ) {
			return new \WP_Error(
				'url_already_tracked',
				__( 'This URL is already being tracked.', 'extrachill-events' ),
				array(
					'status'          => 409,
					'existing_status' => $existing['status'],
					'submission_id'   => (int) $existing['id'],
				)
			);
		}

		$result = $this->qualifyForAdmission( $normalized );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$qualification = $result;
		$canonical_row = ArtistUrlSubmissionsTable::find_tracked_by_url( (string) $result['canonical_events_url'] );
		if ( $canonical_row ) {
			return new \WP_Error(
				'url_already_tracked',
				__( 'This event source is already being tracked.', 'extrachill-events' ),
				array(
					'status'          => 409,
					'existing_status' => $canonical_row['status'],
					'submission_id'   => (int) $canonical_row['id'],
				)
			);
		}

		// URL-claimed handler sources (e.g. Instagram accounts) report
		// events_found = 0 by design: posts are read on schedule, not scraped
		// now. Readability is the admission signal, not an event count.
		if ( $this->isClaimedSource( $result ) ) {
			if ( empty( $result['success'] ) ) {
				return new \WP_Error(
					'source_unreadable',
					__( "We couldn't access that account. Make sure it is a public business or creator profile, or enter the event details manually.", 'extrachill-events' ),
					array(
						'status'       => 422,
						'handler_slug' => (string) $result['handler_slug'],
					)
				);
			}
			return $result;
		}

		// An already-covered source (e.g. Ticketmaster) may be short-circuited
		// before scraping; return the coverage result instead of steering the
		// submitter to the manual form for a duplicate.
		if ( 0 === $result['events_found'] && empty( $result['existing_coverage']['covered'] ) ) {
			return new \WP_Error(
				'no_events_found',
				__( "We couldn't read events from that page. Upload a flyer or enter the event details manually.", 'extrachill-events' ),
				array( 'status' => 422 )
			);
		}

		return $result;
	}

	// ────────────────────────────────────────────────────────────────────
	// Submit event source.
	// ────────────────────────────────────────────────────────────────────

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executeSubmit( array $input ) {
		$normalized = $this->normalizeInputUrl( (string) ( $input['url'] ?? '' ) );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$existing = ArtistUrlSubmissionsTable::find_tracked_by_url( $normalized );
		if ( $existing ) {
			return new \WP_Error(
				'url_already_tracked',
				__( 'This URL is already being tracked.', 'extrachill-events' ),
				array(
					'status'          => 409,
					'existing_status' => $existing['status'],
					'submission_id'   => (int) $existing['id'],
				)
			);
		}

		// Resolve submitter identity. Logged-in users override any
		// client-provided name/email with the WP user record.
		$user_id       = get_current_user_id();
		$contact_email = isset( $input['contact_email'] ) ? sanitize_email( (string) $input['contact_email'] ) : '';
		$contact_name  = isset( $input['contact_name'] ) ? sanitize_text_field( (string) $input['contact_name'] ) : '';

		if ( $user_id > 0 ) {
			$user          = wp_get_current_user();
			$contact_email = (string) $user->user_email;
			$contact_name  = (string) ( $user->display_name ? $user->display_name : $user->user_login );
		} else {
			// Issue #320 says "any logged-in user" — we hard-reject
			// anonymous to match that contract.
			return new \WP_Error(
				'login_required',
				__( 'You must be logged in to submit an event source.', 'extrachill-events' ),
				array( 'status' => 401 )
			);
		}

		// Re-qualify server-side regardless of what the preview saw.
		$qualification = $this->qualifyForAdmission( $normalized );

		if ( is_wp_error( $qualification ) ) {
			return $qualification;
		}
		if ( ! empty( $qualification['existing_coverage']['covered'] ) ) {
			return new \WP_Error(
				'source_already_covered',
				__( 'This event source is already covered by an existing import.', 'extrachill-events' ),
				array(
					'status'            => 409,
					'existing_coverage' => $qualification['existing_coverage'],
				)
			);
		}
		if ( empty( $qualification['recurring_eligible'] ) ) {
			return new \WP_Error(
				'source_not_admissible',
				__( 'This page is not eligible for a recurring event import. Submit individual events with the manual form.', 'extrachill-events' ),
				array(
					'status'        => 422,
					'qualification' => $qualification,
				)
			);
		}
		$canonical_url  = (string) ( $qualification['canonical_events_url'] ?? $normalized );
		$canonical_hash = ArtistUrlSubmissionsTable::url_hash( $canonical_url );
		$canonical_row  = ArtistUrlSubmissionsTable::find_tracked_by_url( $canonical_url );
		if ( $canonical_row ) {
			return new \WP_Error(
				'url_already_tracked',
				__( 'This event source is already being tracked.', 'extrachill-events' ),
				array(
					'status'          => 409,
					'existing_status' => $canonical_row['status'],
					'submission_id'   => (int) $canonical_row['id'],
				)
			);
		}

		$binding     = (array) ( $qualification['recommended_binding'] ?? array() );
		$source_kind = (string) ( $qualification['source_kind'] ?? 'unknown' );
		$suggestion  = array(
			'name'    => 'artist' === $source_kind ? (string) ( $binding['name'] ?? '' ) : '',
			'term_id' => 'artist' === $source_kind ? ( $binding['term_id'] ?? null ) : null,
		);

		$submission_id = ArtistUrlSubmissionsTable::insert(
			array(
				'user_id'                  => $user_id,
				'contact_email'            => $contact_email,
				'contact_name'             => $contact_name,
				'url'                      => $normalized,
				'url_hash'                 => $canonical_hash,
				'canonical_url'            => $canonical_url,
				'source_kind'              => $source_kind,
				'entity_taxonomy'          => (string) ( $binding['taxonomy'] ?? '' ),
				'entity_term_id'           => isset( $binding['term_id'] ) ? (int) $binding['term_id'] : null,
				'entity_name'              => (string) ( $binding['name'] ?? '' ),
				'qualification_verdict'    => (string) ( $qualification['verdict'] ?? '' ),
				'qualification_data'       => wp_json_encode( $qualification ),
				'suggested_artist_name'    => $suggestion['name'],
				'suggested_artist_term_id' => $suggestion['term_id'],
				'detected_format'          => $qualification['extraction_method'],
				'events_found_count'       => (int) $qualification['events_found'],
				'status'                   => ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW,
			)
		);

		if ( null === $submission_id ) {
			return new \WP_Error( 'insert_failed', __( 'Failed to record submission.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		// Events staff skip the review queue: approve their own submission
		// through the same admission path admins use. If approval fails, the
		// row stays pending and goes to review as usual.
		$auto_approve_error = null;
		if ( SubmissionTrustPolicy::isStaff( $user_id ) ) {
			$approved = $this->autoApproveStaffSubmission( (int) $submission_id, $source_kind, $binding, (int) ( $input['pipeline_id'] ?? 0 ) );
			if ( ! is_wp_error( $approved ) ) {
				return array_merge(
					$approved,
					array(
						'success'       => true,
						'submission_id' => (int) $submission_id,
						'status'        => ArtistUrlSubmissionsTable::STATUS_APPROVED,
						'auto_approved' => true,
						'message'       => $this->autoApprovedMessage( $qualification ),
						'events_found'  => (int) $qualification['events_found'],
						'source_kind'   => $source_kind,
					)
				);
			}
			$auto_approve_error = $approved->get_error_code();
		}

		$this->notifyAdminSubmission(
			array(
				'url'                   => $normalized,
				'contact_name'          => $contact_name,
				'contact_email'         => $contact_email,
				'detected_format'       => $qualification['extraction_method'],
				'events_found_count'    => (int) $qualification['events_found'],
				'suggested_artist_name' => $suggestion['name'],
				'status'                => ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW,
			)
		);

		$this->notifySubmitterConfirmation(
			array(
				'url'           => $normalized,
				'contact_name'  => $contact_name,
				'contact_email' => $contact_email,
			)
		);

		return array(
			'success'       => true,
			'submission_id' => (int) $submission_id,
			'status'        => ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW,
			'message'       => __( "Submitted for review. We'll set up automatic imports if approved.", 'extrachill-events' ),
			'events_found'  => (int) $qualification['events_found'],
			'source_kind'   => $source_kind,
		) + ( null !== $auto_approve_error ? array( 'auto_approve_error' => $auto_approve_error ) : array() );
	}

	/** Whether a qualification came from a URL-claimed handler rather than the scraper. */
	private function isClaimedSource( array $qualification ): bool {
		return '' !== (string) ( $qualification['handler_slug'] ?? '' );
	}

	/** Success copy for auto-approved submissions. */
	private function autoApprovedMessage( array $qualification ): string {
		if ( $this->isClaimedSource( $qualification ) ) {
			return __( 'Added. New posts from this account will be checked for shows on schedule.', 'extrachill-events' );
		}
		$count = (int) $qualification['events_found'];
		return sprintf(
			/* translators: %d: number of shows found */
			_n( 'Added. %d show is importing now, and new dates will be checked automatically.', 'Added. %d shows are importing now, and new dates will be checked automatically.', $count, 'extrachill-events' ),
			$count
		);
	}

	/**
	 * Approve a staff member's own submission using the qualification binding.
	 *
	 * @param int                  $submission_id Pending submission row.
	 * @param string               $source_kind   Qualified source kind.
	 * @param array<string, mixed> $binding       Recommended binding from qualification.
	 * @param int                  $pipeline_id   Pipeline for a venue without its own city pipeline, or 0.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function autoApproveStaffSubmission( int $submission_id, string $source_kind, array $binding, int $pipeline_id = 0 ) {
		$input = array(
			'submission_id' => $submission_id,
			'source_kind'   => $source_kind,
		);
		$name  = trim( (string) ( $binding['name'] ?? '' ) );
		if ( '' !== $name ) {
			$input['entity_name'] = $name;
		}
		$term_id = (int) ( $binding['term_id'] ?? 0 );
		if ( $term_id > 0 ) {
			$input['entity_term_id'] = $term_id;
		}
		if ( $pipeline_id > 0 && 'venue' === $source_kind ) {
			// The venue's own city pipeline wins. A venue without events, or in
			// a suburb without a pipeline, uses the caller's. Any other error is
			// left for executeApprove() to report.
			$found = ( new VenueAddAbilities() )->findCityPipelineForVenue( $term_id );
			if ( ! is_wp_error( $found ) ) {
				$input['pipeline_id'] = (int) $found['pipeline_id'];
			} elseif ( in_array( $found->get_error_code(), array( 'venue_city_unknown', 'no_city_pipeline' ), true ) ) {
				$input['pipeline_id'] = $pipeline_id;
			}
		}
		return $this->executeApprove( $input );
	}

	// ────────────────────────────────────────────────────────────────────
	// Approve event source submission.
	// ────────────────────────────────────────────────────────────────────

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executeApprove( array $input ) {
		$submission_id = (int) ( $input['submission_id'] ?? 0 );
		if ( $submission_id <= 0 ) {
			return new \WP_Error( 'invalid_submission_id', __( 'submission_id is required.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$submission = ArtistUrlSubmissionsTable::get( $submission_id );
		if ( ! $submission ) {
			return new \WP_Error( 'not_found', __( 'Submission not found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		if ( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW !== $submission['status'] ) {
			return new \WP_Error(
				'invalid_state',
				sprintf(
					/* translators: %s: current submission status */
					__( 'Submission is in %s state; only pending_review submissions can be approved.', 'extrachill-events' ),
					$submission['status']
				),
				array( 'status' => 409 )
			);
		}

		$fresh = $this->qualifyForAdmission( (string) ( $submission['canonical_url'] ?? $submission['url'] ) );
		if ( is_wp_error( $fresh ) ) {
			return $fresh;
		}
		if ( empty( $fresh['recurring_eligible'] ) && ! $this->isListingCoveredByScraperFlow( $fresh ) ) {
			return new \WP_Error(
				'source_no_longer_admissible',
				__( 'Fresh qualification no longer admits this source for a recurring import.', 'extrachill-events' ),
				array(
					'status'        => 409,
					'qualification' => $fresh,
				)
			);
		}

		$source_kind = $this->resolveApprovalKind( (string) $submission['source_kind'], $input['source_kind'] ?? null );
		if ( is_wp_error( $source_kind ) ) {
			return $source_kind;
		}
		if ( $source_kind !== (string) $fresh['source_kind'] ) {
			return new \WP_Error(
				'source_kind_changed',
				__( 'Fresh qualification does not match the selected source kind.', 'extrachill-events' ),
				array(
					'status'        => 409,
					'qualification' => $fresh,
				)
			);
		}
		$duplicate = ArtistUrlSubmissionsTable::find_tracked_by_url( (string) $fresh['canonical_events_url'], $submission_id );
		if ( $duplicate ) {
			return new \WP_Error(
				'source_already_covered',
				__( 'Another moderation record already tracks this canonical event source.', 'extrachill-events' ),
				array(
					'status'        => 409,
					'submission_id' => (int) $duplicate['id'],
				)
			);
		}

		$fresh_binding                     = (array) ( $fresh['recommended_binding'] ?? array() );
		$submission['canonical_url']       = (string) $fresh['canonical_events_url'];
		$submission['fresh_qualification'] = $fresh;

		if ( in_array( $source_kind, array( 'listing', 'promoter' ), true ) ) {
			return $this->approveListingSubmission( $submission_id, $submission, $input );
		}

		if ( 'venue' === $source_kind ) {
			$fresh_venue_id = (int) ( $fresh_binding['term_id'] ?? 0 );
			$selected_id    = (int) ( $input['venue_term_id'] ?? $input['entity_term_id'] ?? $fresh_venue_id );
			if ( $fresh_venue_id <= 0 || $selected_id !== $fresh_venue_id ) {
				return new \WP_Error( 'venue_identity_changed', __( 'Venue approval must use the canonical venue proven by fresh qualification.', 'extrachill-events' ), array( 'status' => 409 ) );
			}
			if ( (int) ( $input['pipeline_id'] ?? 0 ) <= 0 ) {
				// One-click approve (#988): resolve the venue's city pipeline.
				$found = ( new VenueAddAbilities() )->findCityPipelineForVenue( $fresh_venue_id );
				if ( is_wp_error( $found ) ) {
					return $found;
				}
				$input['pipeline_id'] = (int) $found['pipeline_id'];
			}
			$pipeline_check = ( new VenueAddAbilities() )->validateCityPipeline( (int) ( $input['pipeline_id'] ?? 0 ) );
			if ( is_wp_error( $pipeline_check ) ) {
				return $pipeline_check;
			}
			$input['venue_term_id'] = $fresh_venue_id;
			$input['venue_name']    = (string) ( $fresh_binding['name'] ?? '' );
			return $this->approveVenueSubmission( $submission_id, $submission, $input );
		}

		$expected_artist_id   = (int) ( $fresh_binding['term_id'] ?? 0 );
		$expected_artist_name = (string) ( $fresh_binding['name'] ?? '' );
		$artist_identity      = $this->validateArtistApprovalIdentity( $expected_artist_id, $expected_artist_name, $input );
		if ( is_wp_error( $artist_identity ) ) {
			return $artist_identity;
		}
		if ( ! $this->flowGateway()->is_available( 'datamachine/create-flow' ) ) {
			return new \WP_Error( 'missing_ability', __( 'datamachine/create-flow ability is not available.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		// Resolve or create only the identity that passed every admission gate.
		$artist_term_id = $this->resolveArtistTerm(
			$artist_identity['term_id'],
			$artist_identity['name'],
			$expected_artist_id
		);

		if ( is_wp_error( $artist_term_id ) ) {
			return $artist_term_id;
		}

		$interval = isset( $input['schedule_interval'] ) ? sanitize_key( (string) $input['schedule_interval'] ) : self::DEFAULT_INTERVAL;
		if ( ! in_array( $interval, self::ALLOWED_INTERVALS, true ) ) {
			$interval = self::DEFAULT_INTERVAL;
		}

		$artist_term = get_term( $artist_term_id, 'artist' );
		$artist_name = ( $artist_term && ! is_wp_error( $artist_term ) ) ? (string) $artist_term->name : 'Artist ' . $artist_term_id;

		// 1. Resolve the single shared Artist Tour Import pipeline (B1).
		// One pipeline is reused across every approved artist URL; each
		// approval creates a NEW FLOW on it carrying the per-artist
		// config (source_url + PRE_SELECTED artist term). There is no
		// per-artist pipeline and no per-artist pipeline-level AI prompt.
		$pipeline_id = $this->resolveSharedArtistImportPipeline();
		if ( $pipeline_id instanceof \WP_Error ) {
			return $pipeline_id;
		}

		// 2. Create the flow with universal_web_scraper handler and the
		// SelectionMode-driven taxonomy bindings on the shared pipeline.
		// Only fields upsert_event declares: Data Machine rejects unknown
		// handler_config keys, and the venue is resolved from each event.
		$upsert_handler_config = array(
			'post_status'                 => 'publish',
			'include_images'              => false,
			'post_author'                 => self::DEFAULT_POST_AUTHOR,
			'taxonomy_artist_selection'   => (string) $artist_term_id,
			'taxonomy_location_selection' => SelectionMode::AI_DECIDES,
			'taxonomy_festival_selection' => SelectionMode::AI_DECIDES,
			'taxonomy_genre_selection'    => SelectionMode::SKIP,
			'taxonomy_promoter_selection' => SelectionMode::SKIP,
		);

		$source = EventSourceHandler::resolve( (string) $submission['canonical_url'] );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$import_handler_config = $source['handler_config'];
		if ( EventSourceHandler::is_social( $source ) ) {
			$interval = 'daily';
		}

		$ai_message = EventSourceHandler::is_social( $source ) ? EventSourceHandler::EVENT_POLICY : sprintf(
			/* translators: %s: artist name */
			__( 'Process this event from %s\'s tour page. The artist is already known and pre-selected. Identify the venue, city, and festival (if any) at extraction time.', 'extrachill-events' ),
			$artist_name
		);

		$flow_input = array(
			'pipeline_id'       => $pipeline_id,
			'flow_name'         => $artist_name . ' — Tour URL',
			'scheduling_config' => array( 'interval' => $interval ),
			'step_configs'      => array(
				'event_import' => array(
					'handler_slug'   => $source['handler_slug'],
					'handler_config' => $import_handler_config,
				),
				'upsert'       => array(
					'handler_slug'   => 'upsert_event',
					'handler_config' => $upsert_handler_config,
				),
				'ai'           => array(
					'user_message' => $ai_message,
				),
			),
		);

		$flow_agent_id = $this->resolveSystemAgentContext()['agent_id'] ?? null;
		if ( $flow_agent_id > 0 ) {
			$flow_input['agent_id'] = $flow_agent_id;
		}

		$flow_result = $this->flowGateway()->create_flow( $flow_input );
		if ( is_wp_error( $flow_result ) ) {
			return new \WP_Error( 'flow_creation_failed', 'Failed to create flow: ' . $flow_result->get_error_message(), array( 'status' => 500 ) );
		}

		if ( empty( $flow_result['success'] ) || empty( $flow_result['flow_id'] ) ) {
			$err = $flow_result['error'] ?? 'Unknown error';
			return new \WP_Error( 'flow_creation_failed', 'Failed to create flow: ' . $err, array( 'status' => 500 ) );
		}

		$flow_id = (int) $flow_result['flow_id'];

		// Verify and apply the supported flow settings through Data Machine's
		// revisioned owner contract.
		$configured = $this->configureFlowSteps(
			$pipeline_id,
			$flow_id,
			$import_handler_config,
			$upsert_handler_config,
			$ai_message,
			$source['handler_slug']
		);
		if ( $configured instanceof \WP_Error ) {
			return $configured;
		}

		// 3. Update the submission row: approved + linked shared pipeline/flow.
		ArtistUrlSubmissionsTable::update(
			$submission_id,
			array_merge(
				$this->freshQualificationPersistence( $submission ),
				array(
					'status'          => ArtistUrlSubmissionsTable::STATUS_APPROVED,
					'pipeline_id'     => $pipeline_id,
					'flow_id'         => $flow_id,
					'artist_term_id'  => $artist_term_id,
					'source_kind'     => 'artist',
					'entity_taxonomy' => 'artist',
					'entity_term_id'  => $artist_term_id,
					'entity_name'     => $artist_name,
					'reviewed_at'     => current_time( 'mysql', true ),
					'reviewed_by'     => get_current_user_id(),
				)
			)
		);

		// Bust the rank-engine points cache so the submitter's leaderboard
		// total reflects the newly approved submission (10 points per approval).
		delete_transient( 'user_points_' . (int) $submission['user_id'] );

		// 3a. Notify the submitter that the import was approved.
		$events_found_count = isset( $submission['events_found_count'] ) ? (int) $submission['events_found_count'] : 0;
		$approve_title      = sprintf(
			/* translators: 1: artist name, 2: number of events found */
			__( 'Your tour import for %1$s was approved — %2$d events added', 'extrachill-events' ),
			$artist_name,
			$events_found_count
		);
		$artist_archive_link = get_term_link( $artist_term_id, 'artist' );
		if ( is_wp_error( $artist_archive_link ) || '' === $artist_archive_link ) {
			$artist_archive_link = home_url();
		}

		$this->notifySubmitter(
			$submission,
			'artist_import_approved',
			$approve_title,
			$artist_archive_link,
			$artist_term_id
		);

		// 4. Trigger first scrape immediately.
		// datamachine/run-flow starts the job asynchronously, so a real
		// immediate import count is not available. Returning null keeps the
		// output schema (integer|null) clean; a boolean here caused
		// validation failures (#221). If a future run result ever exposes a
		// count, use it.
		$events_imported_immediately = null;
		$run_result                  = $this->flowGateway()->run_flow_result( $flow_id );
		if ( is_array( $run_result ) && isset( $run_result['events_imported'] ) && is_numeric( $run_result['events_imported'] ) ) {
			$events_imported_immediately = (int) $run_result['events_imported'];
		}

		return array(
			'success'                     => true,
			'pipeline_id'                 => $pipeline_id,
			'flow_id'                     => $flow_id,
			'source_kind'                 => 'artist',
			'artist_term_id'              => $artist_term_id,
			'events_imported_immediately' => $events_imported_immediately,
		);
	}

	/** Resolve approval dispatch without silently coercing unknown sources. */
	private function resolveApprovalKind( string $stored_kind, $explicit_kind = null ) {
		$kind = null !== $explicit_kind ? sanitize_key( (string) $explicit_kind ) : sanitize_key( $stored_kind );
		if ( in_array( $kind, array( 'artist', 'venue', 'listing', 'promoter' ), true ) ) {
			return $kind;
		}
		return new \WP_Error(
			'explicit_source_kind_required',
			__( 'Select artist, venue, or listing (and a concrete entity for artist or venue) before approving this ambiguous source.', 'extrachill-events' ),
			array( 'status' => 400 )
		);
	}

	/** Validate moderator identity against the artist proven by admission. */
	private function validateArtistApprovalIdentity( int $expected_id, string $expected_name, array $input ) {
		$explicit_id   = (int) ( $input['artist_term_id'] ?? $input['entity_term_id'] ?? 0 );
		$explicit_name = trim( (string) ( $input['artist_name'] ?? $input['entity_name'] ?? '' ) );
		$expected_name = trim( $expected_name );
		$expected_term = $expected_id > 0 ? get_term( $expected_id, 'artist' ) : null;
		if ( $expected_term instanceof \WP_Term && '' === $expected_name ) {
			$expected_name = (string) $expected_term->name;
		}
		$explicit_term = null;
		if ( $explicit_id > 0 ) {
			$explicit_term = get_term( $explicit_id, 'artist' );
			if ( ! $explicit_term instanceof \WP_Term ) {
				return new \WP_Error( 'artist_not_found', __( 'The selected artist term does not exist.', 'extrachill-events' ), array( 'status' => 404 ) );
			}
		}
		if ( $expected_id > 0 && $explicit_id > 0 && $expected_id !== $explicit_id ) {
			return new \WP_Error( 'artist_identity_changed', __( 'Artist approval must use the artist proven by fresh qualification.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		if ( '' !== $expected_name && $explicit_term instanceof \WP_Term && ! $this->artistNamesMatch( $expected_name, (string) $explicit_term->name ) ) {
			return new \WP_Error( 'artist_identity_changed', __( 'The selected artist term does not match the artist proven by qualification.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		if ( '' !== $expected_name && '' !== $explicit_name && ! $this->artistNamesMatch( $expected_name, $explicit_name ) ) {
			return new \WP_Error( 'artist_identity_changed', __( 'The supplied artist name does not match the artist proven by qualification.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		if ( $explicit_term instanceof \WP_Term && '' !== $explicit_name && ! $this->artistNamesMatch( (string) $explicit_term->name, $explicit_name ) ) {
			return new \WP_Error( 'artist_identity_changed', __( 'The supplied artist name does not match the selected artist term.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		$resolved_name = '' !== $expected_name ? $expected_name : $explicit_name;
		if ( '' === $resolved_name && $explicit_term instanceof \WP_Term ) {
			$resolved_name = (string) $explicit_term->name;
		}
		if ( $expected_id <= 0 && $explicit_id <= 0 && '' === $resolved_name ) {
			return new \WP_Error( 'artist_required', __( 'Qualification did not prove a concrete artist identity.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		return array(
			'term_id' => $explicit_id > 0 ? $explicit_id : $expected_id,
			'name'    => $resolved_name,
		);
	}

	/** Compare artist labels without allowing unrelated term substitution. */
	private function artistNamesMatch( string $left, string $right ): bool {
		return '' !== $this->normalizeArtistName( $left ) && $this->normalizeArtistName( $left ) === $this->normalizeArtistName( $right );
	}

	/** Persist fresh qualification evidence only with a successful approval. */
	private function freshQualificationPersistence( array $submission ): array {
		$fresh   = (array) ( $submission['fresh_qualification'] ?? array() );
		$binding = (array) ( $fresh['recommended_binding'] ?? array() );
		if ( 'instagram_account' === ( $fresh['handler_slug'] ?? '' ) && ! empty( $binding['term_id'] ) ) {
			$key = 'venue' === $binding['taxonomy'] ? '_venue_instagram' : 'instagram';
			if ( ! get_term_meta( (int) $binding['term_id'], $key, true ) ) {
				update_term_meta( (int) $binding['term_id'], $key, $fresh['handler_config']['username'] ?? '' );
			}
		}
		return array(
			'canonical_url'         => (string) ( $fresh['canonical_events_url'] ?? $submission['canonical_url'] ?? $submission['url'] ?? '' ),
			'qualification_verdict' => (string) ( $fresh['verdict'] ?? '' ),
			'qualification_data'    => wp_json_encode( $fresh ),
			'detected_format'       => (string) ( $fresh['extraction_method'] ?? '' ),
			'events_found_count'    => (int) ( $fresh['events_found'] ?? 0 ),
			'entity_taxonomy'       => (string) ( $binding['taxonomy'] ?? '' ),
			'entity_term_id'        => isset( $binding['term_id'] ) ? (int) $binding['term_id'] : null,
			'entity_name'           => (string) ( $binding['name'] ?? '' ),
		);
	}

	/**
	 * Whether fresh qualification only withheld admission because a listings
	 * source already has a scraper flow. Approval may then link that flow
	 * (when it lives on the shared listings pipeline) instead of creating a
	 * second one; approveListingSubmission() enforces the pipeline check.
	 */
	private function isListingCoveredByScraperFlow( array $fresh ): bool {
		return 'listing' === (string) ( $fresh['source_kind'] ?? '' )
			&& ! empty( $fresh['qualified'] )
			&& (int) ( $fresh['events_found'] ?? 0 ) >= 2
			&& ! empty( $fresh['existing_coverage']['covered'] )
			&& 'universal_scraper_flow' === (string) ( $fresh['existing_coverage']['type'] ?? '' );
	}

	/**
	 * Approve a regional listings source onto the shared Regional Listings
	 * Import pipeline. Mirrors the artist path (shared pipeline, one flow per
	 * source) but pins nothing: venue, location, artist and festival are all
	 * decided per event. A source whose URL already has a flow on the
	 * listings pipeline links that flow instead of creating a duplicate.
	 *
	 * @param int   $submission_id Pending submission row.
	 * @param array $submission    Submission row with fresh qualification.
	 * @param array $input         Approval input.
	 * @return array|\WP_Error
	 */
	private function approveListingSubmission( int $submission_id, array $submission, array $input ) {
		$fresh       = (array) ( $submission['fresh_qualification'] ?? array() );
		$source_url  = (string) $submission['canonical_url'];
		$source_name = $this->resolveListingSourceName( $submission, $input );

		$interval = isset( $input['schedule_interval'] ) ? sanitize_key( (string) $input['schedule_interval'] ) : self::LISTINGS_DEFAULT_INTERVAL;
		if ( ! in_array( $interval, self::ALLOWED_INTERVALS, true ) ) {
			$interval = self::LISTINGS_DEFAULT_INTERVAL;
		}

		$pipeline_id = $this->resolveSharedImportPipeline( self::LISTINGS_PIPELINE_NAME, static fn(): string => self::LISTINGS_SYSTEM_PROMPT );
		if ( $pipeline_id instanceof \WP_Error ) {
			return $pipeline_id;
		}

		$existing_flow_id = $this->findPipelineFlowForSourceUrl( $pipeline_id, $source_url );
		if ( $existing_flow_id instanceof \WP_Error ) {
			return $existing_flow_id;
		}
		if ( $existing_flow_id <= 0 && ! empty( $fresh['existing_coverage']['covered'] ) ) {
			return new \WP_Error(
				'source_already_covered',
				__( 'This listings source is already covered by a flow outside the Regional Listings Import pipeline.', 'extrachill-events' ),
				array(
					'status'            => 409,
					'existing_coverage' => $fresh['existing_coverage'],
				)
			);
		}

		$linked_existing = $existing_flow_id > 0;
		$flow_id         = $existing_flow_id;
		if ( ! $linked_existing ) {
			$flow_id = $this->createListingFlow( $pipeline_id, $source_url, $source_name, $interval, (array) ( $fresh['recommended_binding'] ?? array() ) );
			if ( $flow_id instanceof \WP_Error ) {
				return $flow_id;
			}
		}

		ArtistUrlSubmissionsTable::update(
			$submission_id,
			array_merge(
				$this->freshQualificationPersistence( $submission ),
				array(
					'status'          => ArtistUrlSubmissionsTable::STATUS_APPROVED,
					'pipeline_id'     => $pipeline_id,
					'flow_id'         => $flow_id,
					'source_kind'     => (string) ( $fresh['source_kind'] ?? 'listing' ),
					'entity_taxonomy' => (string) ( $fresh['recommended_binding']['taxonomy'] ?? '' ),
					'entity_term_id'  => $fresh['recommended_binding']['term_id'] ?? null,
					'entity_name'     => $source_name,
					'reviewed_at'     => current_time( 'mysql', true ),
					'reviewed_by'     => get_current_user_id(),
				)
			)
		);

		delete_transient( 'user_points_' . (int) $submission['user_id'] );
		$this->notifySubmitter(
			$submission,
			'event_source_approved',
			/* translators: %s: listings source name. */
			sprintf( __( 'Your event source for %s was approved', 'extrachill-events' ), $source_name ),
			home_url(),
			$flow_id
		);

		// A linked flow is already scheduled; only kick off a new one.
		if ( ! $linked_existing ) {
			$this->flowGateway()->run_flow( $flow_id );
		}

		return array(
			'success'              => true,
			'pipeline_id'          => $pipeline_id,
			'flow_id'              => $flow_id,
			'source_kind'          => (string) ( $fresh['source_kind'] ?? 'listing' ),
			'linked_existing_flow' => $linked_existing,
		);
	}

	/** Moderator-supplied name, then qualification branding, then the host. */
	private function resolveListingSourceName( array $submission, array $input ): string {
		$fresh      = (array) ( $submission['fresh_qualification'] ?? array() );
		$candidates = array(
			$input['entity_name'] ?? '',
			$fresh['recommended_binding']['name'] ?? '',
			$submission['entity_name'] ?? '',
		);
		foreach ( $candidates as $candidate ) {
			$name = sanitize_text_field( (string) $candidate );
			if ( '' !== trim( $name ) ) {
				return trim( $name );
			}
		}
		$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) $submission['canonical_url'], PHP_URL_HOST ) );
		return '' !== $host ? $host : __( 'Listings source', 'extrachill-events' );
	}

	/**
	 * Find a flow on a pipeline whose scraper already reads this source URL,
	 * compared by canonical URL identity.
	 *
	 * @param int    $pipeline_id Pipeline ID.
	 * @param string $source_url  Source URL.
	 * @return int|\WP_Error Flow ID, 0 when none, or WP_Error.
	 */
	private function findPipelineFlowForSourceUrl( int $pipeline_id, string $source_url ) {
		$configuration = $this->getPipelineConfiguration( array( 'pipeline_id' => $pipeline_id ) );
		if ( $configuration instanceof \WP_Error ) {
			return $configuration;
		}
		$identity = ArtistUrlSubmissionsTable::normalize_url( $source_url );
		if ( '' === $identity ) {
			return 0;
		}
		foreach ( (array) ( $configuration['flows'] ?? array() ) as $flow ) {
			foreach ( (array) ( $flow['steps'] ?? array() ) as $step ) {
				$handler_url = (string) ( $step['handler_configs'][ self::SCRAPER_HANDLER_SLUG ]['source_url'] ?? '' );
				if ( '' !== $handler_url && ArtistUrlSubmissionsTable::normalize_url( $handler_url ) === $identity ) {
					return (int) ( $flow['flow_id'] ?? 0 );
				}
			}
		}
		return 0;
	}

	/**
	 * Create and configure a listings flow on the shared listings pipeline.
	 *
	 * @return int|\WP_Error Flow ID or WP_Error.
	 */
	private function createListingFlow( int $pipeline_id, string $source_url, string $source_name, string $interval, array $binding = array() ) {
		if ( ! $this->flowGateway()->is_available( 'datamachine/create-flow' ) ) {
			return new \WP_Error( 'missing_ability', __( 'datamachine/create-flow ability is not available.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		$source = EventSourceHandler::resolve( $source_url );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$import_handler_config = $source['handler_config'];
		if ( EventSourceHandler::is_social( $source ) ) {
			$interval = 'daily';
		}
		$upsert_handler_config = array(
			'post_status'                 => 'publish',
			'include_images'              => false,
			'post_author'                 => self::DEFAULT_POST_AUTHOR,
			'taxonomy_location_selection' => SelectionMode::AI_DECIDES,
			'taxonomy_artist_selection'   => SelectionMode::AI_DECIDES,
			'taxonomy_festival_selection' => SelectionMode::AI_DECIDES,
			'taxonomy_genre_selection'    => SelectionMode::SKIP,
			'taxonomy_promoter_selection' => SelectionMode::SKIP,
		);
		if ( 'promoter' === ( $binding['taxonomy'] ?? '' ) ) {
			$upsert_handler_config['taxonomy_promoter_selection'] = (string) $binding['term_id'];
		}
		$ai_message = EventSourceHandler::is_social( $source ) ? EventSourceHandler::EVENT_POLICY : sprintf(
			/* translators: %s: listings source name */
			__( 'Process this event from %s, a regional listings source covering many venues. No venue or city is pre-selected: identify the venue, city, performing artist(s), and festival (if any) from the event data.', 'extrachill-events' ),
			$source_name
		);

		$flow_input = array(
			'pipeline_id'       => $pipeline_id,
			'flow_name'         => $source_name . ' — Listings',
			'scheduling_config' => array( 'interval' => $interval ),
			'step_configs'      => array(
				'event_import' => array(
					'handler_slug'   => $source['handler_slug'],
					'handler_config' => $import_handler_config,
				),
				'upsert'       => array(
					'handler_slug'   => 'upsert_event',
					'handler_config' => $upsert_handler_config,
				),
				'ai'           => array(
					'user_message' => $ai_message,
				),
			),
		);

		$flow_agent_id = $this->resolveSystemAgentContext()['agent_id'] ?? null;
		if ( $flow_agent_id > 0 ) {
			$flow_input['agent_id'] = $flow_agent_id;
		}

		$flow_result = $this->flowGateway()->create_flow( $flow_input );
		if ( is_wp_error( $flow_result ) ) {
			return new \WP_Error( 'flow_creation_failed', 'Failed to create flow: ' . $flow_result->get_error_message(), array( 'status' => 500 ) );
		}
		if ( empty( $flow_result['success'] ) || empty( $flow_result['flow_id'] ) ) {
			$err = $flow_result['error'] ?? 'Unknown error';
			return new \WP_Error( 'flow_creation_failed', 'Failed to create flow: ' . $err, array( 'status' => 500 ) );
		}

		$flow_id    = (int) $flow_result['flow_id'];
		$configured = $this->configureFlowSteps( $pipeline_id, $flow_id, $import_handler_config, $upsert_handler_config, $ai_message, $source['handler_slug'] );
		if ( $configured instanceof \WP_Error ) {
			return $configured;
		}

		return $flow_id;
	}

	/** Approve a venue source through the existing city/venue flow owner. */
	private function approveVenueSubmission( int $submission_id, array $submission, array $input ) {
		$pipeline_id = (int) ( $input['pipeline_id'] ?? 0 );
		if ( $pipeline_id <= 0 ) {
			return new \WP_Error( 'venue_pipeline_required', __( 'A city pipeline_id is required for venue approval.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$venue_term_id = (int) ( $input['venue_term_id'] ?? $input['entity_term_id'] ?? $submission['entity_term_id'] ?? 0 );
		$venue_name    = sanitize_text_field( (string) ( $input['venue_name'] ?? $input['entity_name'] ?? $submission['entity_name'] ?? '' ) );
		if ( $venue_term_id > 0 ) {
			$term = get_term( $venue_term_id, 'venue' );
			if ( $term instanceof \WP_Term ) {
				$venue_name = (string) $term->name;
			}
		}
		if ( '' === $venue_name ) {
			return new \WP_Error( 'venue_required', __( 'Select a venue term or provide a venue name.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$interval = isset( $input['schedule_interval'] ) ? sanitize_key( (string) $input['schedule_interval'] ) : 'daily';
		$ability  = wp_get_ability( 'extrachill/add-venue' );
		if ( ! $ability ) {
			return new \WP_Error( 'missing_ability', __( 'extrachill/add-venue ability is not available.', 'extrachill-events' ), array( 'status' => 500 ) );
		}
		$result = $ability->execute(
			array(
				'pipeline_id'   => $pipeline_id,
				'name'          => $venue_name,
				'venue_term_id' => $venue_term_id,
				'url'           => (string) ( $submission['canonical_url'] ?? $submission['url'] ),
				'website'       => (string) $submission['url'],
				'interval'      => $interval,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$flow_id       = (int) ( $result['flow_id'] ?? 0 );
		$venue_term_id = (int) ( $result['venue_term_id'] ?? $venue_term_id );
		ArtistUrlSubmissionsTable::update(
			$submission_id,
			array_merge(
				$this->freshQualificationPersistence( $submission ),
				array(
					'status'          => ArtistUrlSubmissionsTable::STATUS_APPROVED,
					'pipeline_id'     => $pipeline_id,
					'flow_id'         => $flow_id,
					'source_kind'     => 'venue',
					'entity_taxonomy' => 'venue',
					'entity_term_id'  => $venue_term_id,
					'entity_name'     => $venue_name,
					'reviewed_at'     => current_time( 'mysql', true ),
					'reviewed_by'     => get_current_user_id(),
				)
			)
		);

		delete_transient( 'user_points_' . (int) $submission['user_id'] );
		$link = get_term_link( $venue_term_id, 'venue' );
		$this->notifySubmitter(
			$submission,
			'event_source_approved',
			/* translators: %s: venue name. */
			sprintf( __( 'Your event source for %s was approved', 'extrachill-events' ), $venue_name ),
			is_wp_error( $link ) ? home_url() : $link,
			$venue_term_id
		);

		if ( $flow_id > 0 ) {
			$this->flowGateway()->run_flow( $flow_id );
		}

		return array(
			'success'       => true,
			'pipeline_id'   => $pipeline_id,
			'flow_id'       => $flow_id,
			'source_kind'   => 'venue',
			'venue_term_id' => $venue_term_id,
		);
	}

	// ────────────────────────────────────────────────────────────────────
	// Reject event source submission.
	// ────────────────────────────────────────────────────────────────────

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executeReject( array $input ) {
		$submission_id = (int) ( $input['submission_id'] ?? 0 );
		if ( $submission_id <= 0 ) {
			return new \WP_Error( 'invalid_submission_id', __( 'submission_id is required.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$submission = ArtistUrlSubmissionsTable::get( $submission_id );
		if ( ! $submission ) {
			return new \WP_Error( 'not_found', __( 'Submission not found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		$reason = isset( $input['reason'] ) ? sanitize_textarea_field( (string) $input['reason'] ) : '';

		ArtistUrlSubmissionsTable::update(
			$submission_id,
			array(
				'status'           => ArtistUrlSubmissionsTable::STATUS_REJECTED,
				'rejection_reason' => $reason,
				'reviewed_at'      => current_time( 'mysql', true ),
				'reviewed_by'      => get_current_user_id(),
			)
		);

		// Notify the submitter that the import was rejected.
		$reject_title = __( 'Your event source submission was not approved', 'extrachill-events' );
		if ( '' !== $reason ) {
			$reject_title = sprintf(
				/* translators: %s: rejection reason */
				__( 'Your event source submission was not approved: %s', 'extrachill-events' ),
				$reason
			);
		}

		$submit_page_link = home_url( '/submit' );

		$this->notifySubmitter(
			$submission,
			'artist_import_rejected',
			$reject_title,
			$submit_page_link,
			$submission_id
		);

		return array( 'success' => true );
	}

	// ────────────────────────────────────────────────────────────────────
	// Shared helpers
	// ────────────────────────────────────────────────────────────────────

	/**
	 * Normalize the scrape venue qualification already ran for a URL into
	 * the preview probe shape.
	 *
	 * Qualification runs `data-machine-events/test-event-scraper` once per
	 * candidate in raw output mode and passes the events URL's raw output
	 * through its internal `scrape` key; the probe reuses it so a submitted
	 * URL is scraped exactly once. When qualification did not scrape this
	 * URL (short-circuited verdicts, scraper error), the probe is empty.
	 *
	 * Returns an array with:
	 *   detected_format (string)
	 *   events_found (int)
	 *   events_preview (array of up to 5 event records)
	 *   source_metadata (array)
	 *   raw_first_event (array)  ← used by suggestArtist()
	 *   raw_events (array)
	 *   page_html (string)       ← used by suggestArtist()
	 *
	 * Returns a WP_Error only when the scraper ability is not registered.
	 *
	 * @param string $url          Already-normalized URL.
	 * @param array  $fetched_page Page qualification already fetched, if any.
	 * @param array  $scrape       Scrape qualification already ran, if any.
	 * @return array|\WP_Error
	 */
	private function probeUrl( string $url, array $fetched_page = array(), array $scrape = array() ) {
		$scrape_url = $this->normalizeInputUrl( (string) ( $scrape['url'] ?? '' ) );
		if ( is_wp_error( $scrape_url ) || $scrape_url !== $url ) {
			$scrape = array();
		}

		if ( empty( $scrape ) ) {
			$scraper = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'data-machine-events/test-event-scraper' ) : null;
			if ( ! $scraper ) {
				return new \WP_Error(
					'scraper_unavailable',
					sprintf(
						/* translators: %s: handler slug */
						__( 'The %s event-import handler is not registered.', 'extrachill-events' ),
						self::SCRAPER_HANDLER_SLUG
					),
					array( 'status' => 500 )
				);
			}

			return array(
				'detected_format' => '',
				'events_found'    => 0,
				'events_preview'  => array(),
				'source_metadata' => array(),
				'raw_first_event' => array(),
				'raw_events'      => array(),
				'page_html'       => '',
			);
		}

		$first_meta      = is_array( $scrape['source_metadata'] ?? null ) ? $scrape['source_metadata'] : array();
		$detected_format = (string) ( $first_meta['extraction_method'] ?? $first_meta['source_type'] ?? '' );

		$events_preview = array();
		$raw_events     = array();
		foreach ( (array) ( $scrape['raw_events'] ?? array() ) as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$raw_events[] = $event;
			if ( count( $events_preview ) < 5 ) {
				$events_preview[] = array(
					'title'     => (string) ( $event['title'] ?? '' ),
					'startDate' => (string) ( $event['startDate'] ?? '' ),
					'startTime' => (string) ( $event['startTime'] ?? '' ),
					'venue'     => (string) ( $event['venue'] ?? '' ),
					'ticketUrl' => (string) ( $event['ticketUrl'] ?? '' ),
				);
			}
		}

		return array(
			'detected_format' => $detected_format,
			'events_found'    => count( $raw_events ),
			'events_preview'  => $events_preview,
			'source_metadata' => $first_meta,
			'raw_first_event' => $raw_events[0] ?? array(),
			'raw_events'      => $raw_events,
			'page_html'       => $this->fetchPageHtml( $url, $fetched_page ),
		);
	}

	/**
	 * Page HTML for metadata-based artist name detection.
	 *
	 * Reuses the page qualification already fetched when it is the same URL;
	 * otherwise fetches through the shared qualification fetcher.
	 * Best-effort, short-timeout, no caching — failure is non-fatal.
	 *
	 * @param string $url          Page URL.
	 * @param array  $fetched_page Page qualification already fetched, if any.
	 * @return string Raw HTML body, or '' on error.
	 */
	private function fetchPageHtml( string $url, array $fetched_page = array() ): string {
		$reusable = ! empty( $fetched_page )
			&& in_array( $url, array( (string) ( $fetched_page['url'] ?? '' ), (string) ( $fetched_page['final_url'] ?? '' ) ), true );
		if ( ! $reusable ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			if ( '' === $host ) {
				$host = 'localhost';
			}

			$default_user_agent = sprintf(
				'Mozilla/5.0 (compatible; ExtraChillEventsBot/1.0; +https://%s)',
				$host
			);

			/**
			 * Filter the User-Agent sent when fetching an artist's tour/events page.
			 *
			 * @param string $default_user_agent UA derived from the deploying site host.
			 * @param string $url                The page URL being fetched.
			 */
			$user_agent = (string) apply_filters( 'extrachill_events_artist_url_fetch_user_agent', $default_user_agent, $url );

			$fetched_page = QualifyFingerprinter::fetch_homepage(
				$url,
				array(
					'timeout'            => 5,
					'redirection'        => 3,
					'user-agent'         => $user_agent,
					'reject_unsafe_urls' => true,
				)
			);
		}

		$code = (int) ( $fetched_page['http_status'] ?? 0 );
		if ( $code < 200 || $code >= 300 ) {
			return '';
		}

		return (string) ( $fetched_page['html'] ?? '' );
	}

	/**
	 * Suggest an artist binding for a probed URL.
	 *
	 * Tries (in order):
	 *   1. Consistent first-billed artist across extracted events.
	 *   2. Consistent event titles from Seated's single-artist tour API.
	 *   3. og:title / og:site_name / <title> / first <h1> on the fetched HTML.
	 *   4. URL domain → Title Case.
	 *
	 * Prefers the first non-generic candidate matching an existing artist term,
	 * otherwise the first non-generic candidate. Matches existing `artist` terms
	 * using similar_text(). Returns:
	 *   { name: string, term_id: int|null }
	 *
	 * @param string $url   Normalized URL.
	 * @param array  $probe Output from probeUrl().
	 * @return array{name:string,term_id:int|null}
	 */
	private function suggestArtist( string $url, array $probe ): array {
		$candidates = array();

		// Prefer a headliner only when every extracted event agrees.
		$events = (array) ( $probe['raw_events'] ?? array( $probe['raw_first_event'] ?? array() ) );
		$names  = array();
		foreach ( $events as $event ) {
			$name = $this->eventHeadliner( $event );
			$names[ $this->normalizeArtistName( $name ) ] = $name;
		}
		if ( 1 === count( $names ) && ! isset( $names[''] ) ) {
			$candidates[] = array( (string) reset( $names ), 'structured' );
		}

		// Seated titles are the API's artist name, not per-show labels.
		// Other extractors (including Bandzoogle/Gigwell) can use show titles.
		if ( 'seated' === ( $probe['detected_format'] ?? '' ) ) {
			$events = $probe['raw_events'] ?? array();
			$title  = '';
			foreach ( $events as $event ) {
				$value = trim( (string) ( $event['title'] ?? '' ) );
				if ( '' === $value || ( '' !== $title && 0 !== strcasecmp( $title, $value ) ) ) {
					$title = '';
					break;
				}
				$title = $value;
			}
			if ( '' !== $title ) {
				$candidates[] = array( $title, 'structured' );
			}
		}

		$html = $probe['page_html'] ?? '';
		if ( '' !== $html ) {
			// 3a. og:title
			if ( preg_match( '/<meta[^>]+property=[\"\']og:title[\"\'][^>]+content=[\"\']([^\"\']+)[\"\']/i', $html, $m ) ) {
				$candidates[] = array( $this->stripSiteTokens( html_entity_decode( $m[1] ) ), 'page' );
			}
			// Site branding is another fallback when event identity is absent.
			if ( preg_match( '/<meta[^>]+property=[\"\']og:site_name[\"\'][^>]+content=[\"\']([^\"\']+)[\"\']/i', $html, $m ) ) {
				$candidates[] = array( $this->stripSiteTokens( html_entity_decode( $m[1] ) ), 'page' );
			}
			// 3b. <title>
			if ( preg_match( '/<title>([^<]+)<\/title>/i', $html, $m ) ) {
				$candidates[] = array( $this->stripSiteTokens( html_entity_decode( $m[1] ) ), 'page' );
			}
			// 3c. first <h1>
			if ( preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $html, $m ) ) {
				$candidates[] = array( $this->stripSiteTokens( wp_strip_all_tags( $m[1] ) ), 'page' );
			}
		}

		// 4. URL domain.
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' !== $host ) {
			$host = preg_replace( '/^www\./i', '', $host );
			$root = explode( '.', $host )[0];
			if ( '' !== $root ) {
				$candidates[] = array( $this->titleCaseFromSlug( $root ), 'domain' );
			}
		}

		$name    = '';
		$source  = '';
		$term_id = null;
		foreach ( $candidates as $candidate ) {
			$value = trim( (string) $candidate[0] );
			if ( '' === $value || $this->isGenericSourceLabel( $value ) ) {
				continue;
			}
			if ( '' === $name ) {
				$name   = $value;
				$source = $candidate[1];
			}
			$match = $this->fuzzyMatchArtistTerm( $value );
			if ( null !== $match ) {
				$name    = $value;
				$source  = $candidate[1];
				$term_id = $match;
				break;
			}
		}

		return array(
			'name'    => $name,
			'term_id' => $term_id,
			'source'  => $source,
		);
	}

	/**
	 * Strip site-name / generic suffixes from a page title or h1, e.g.
	 * "Theo Katzman | Tour" → "Theo Katzman", "Tour - Theo Katzman" → "Theo Katzman".
	 *
	 * @param string $title
	 * @return string
	 */
	private function stripSiteTokens( string $title ): string {
		$title = trim( $title );
		$title = preg_replace( '/,\s*(?:(?:a|the)\s+)?band\s*(?=$|[|–—:]|\s-\s)/iu', '', $title );
		// Split on common separators and drop any segment that's a generic token.
		$parts = preg_split( '/\s*[|\-–—:]\s*/u', $title );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return $title;
		}

		$kept = array();
		foreach ( $parts as $part ) {
			if ( '' === trim( $part ) || $this->isGenericSourceLabel( $part ) || preg_match( '/^(?:the\s+)?official(?:\s+(?:site|website|home(?:page)?))?$/i', trim( $part ) ) ) {
				continue;
			}
			$kept[] = trim( $part );
		}

		if ( empty( $kept ) ) {
			// Only generic labels ("Tour Dates") — not an artist identity.
			return '';
		}

		// The longest remaining segment is usually the artist name.
		usort(
			$kept,
			static function ( $a, $b ) {
				return mb_strlen( $b ) <=> mb_strlen( $a );
			}
		);

		return $kept[0];
	}

	/** Whether a title segment is a generic page label rather than an identity. */
	private function isGenericSourceLabel( string $label ): bool {
		$normalized = strtolower( trim( preg_replace( '/\s+/u', ' ', $label ) ) );
		return in_array( $normalized, self::GENERIC_SOURCE_LABELS, true );
	}

	/**
	 * Convert a URL slug to Title Case ("theokatzman" → "Theokatzman",
	 * "theo-katzman" → "Theo Katzman").
	 *
	 * @param string $slug
	 * @return string
	 */
	private function titleCaseFromSlug( string $slug ): string {
		$slug = preg_replace( '/[\-_]+/', ' ', $slug );
		return ucwords( trim( (string) $slug ) );
	}

	/**
	 * Fuzzy-match a candidate artist name against existing `artist`
	 * taxonomy terms using similar_text() percentage.
	 *
	 * Returns the closest term ID if its similarity meets
	 * ARTIST_FUZZY_MATCH_THRESHOLD, else null.
	 *
	 * @param string $name
	 * @return int|null
	 */
	private function fuzzyMatchArtistTerm( string $name ): ?int {
		$name = trim( $name );
		if ( '' === $name || ! taxonomy_exists( 'artist' ) ) {
			return null;
		}

		// Prefer normalized identity matches over approximate similarity.
		$exact = $this->matchTerm( $name, 'artist' );
		if ( null !== $exact ) {
			return $exact;
		}

		// Fall back to slug match — handles minor casing/punctuation drift.
		$by_slug = get_term_by( 'slug', sanitize_title( $name ), 'artist' );
		if ( $by_slug instanceof \WP_Term ) {
			return (int) $by_slug->term_id;
		}

		// Fuzzy scan: walk artist terms and keep the highest similar_text
		// percentage. Capped to a reasonable batch so this stays O(N) on
		// small-to-medium artist taxonomies (current site is ~1200 terms).
		$terms = get_terms(
			array(
				'taxonomy'   => 'artist',
				'hide_empty' => false,
				'number'     => 5000,
				'fields'     => 'id=>name',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return null;
		}

		$best_id  = null;
		$best_pct = 0.0;
		foreach ( $terms as $term_id => $term_name ) {
			$pct = 0.0;
			similar_text( strtolower( $name ), strtolower( (string) $term_name ), $pct );
			if ( $pct > $best_pct ) {
				$best_pct = $pct;
				$best_id  = (int) $term_id;
			}
		}

		return ( $best_pct >= self::ARTIST_FUZZY_MATCH_THRESHOLD ) ? $best_id : null;
	}

	/**
	 * Resolve the artist term ID during approval.
	 *
	 * Resolution order:
	 *   1. Explicit `artist_term_id` input.
	 *   2. Explicit `artist_name` input (looks up existing, creates if missing).
	 *   3. Submission's suggested term_id.
	 *
	 * Returns the term ID, or a WP_Error if none of the above yields a
	 * valid term.
	 *
	 * @param int    $explicit_id
	 * @param string $explicit_name
	 * @param int    $suggested_id
	 * @return int|\WP_Error
	 */
	private function resolveArtistTerm( int $explicit_id, string $explicit_name, int $suggested_id ) {
		if ( ! taxonomy_exists( 'artist' ) ) {
			return new \WP_Error( 'artist_taxonomy_missing', __( 'Artist taxonomy is not registered on this site.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		if ( $explicit_id > 0 ) {
			$term = get_term( $explicit_id, 'artist' );
			if ( $term instanceof \WP_Term ) {
				return (int) $term->term_id;
			}
		}

		$explicit_name = trim( $explicit_name );
		if ( '' !== $explicit_name ) {
			$existing = $this->matchTerm( $explicit_name, 'artist' );
			if ( null !== $existing ) {
				return $existing;
			}

			$inserted = wp_insert_term( $explicit_name, 'artist' );
			if ( is_wp_error( $inserted ) ) {
				// Slug collision — try slug lookup as a recovery.
				$by_slug = get_term_by( 'slug', sanitize_title( $explicit_name ), 'artist' );
				if ( $by_slug instanceof \WP_Term ) {
					return (int) $by_slug->term_id;
				}
				return new \WP_Error( 'artist_create_failed', $inserted->get_error_message(), array( 'status' => 500 ) );
			}
			return (int) $inserted['term_id'];
		}

		if ( $suggested_id > 0 ) {
			$term = get_term( $suggested_id, 'artist' );
			if ( $term instanceof \WP_Term ) {
				return (int) $term->term_id;
			}
		}

		return new \WP_Error(
			'artist_required',
			__( 'Provide artist_term_id or artist_name, or have a suggested_artist_term_id on the submission.', 'extrachill-events' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Resolve the single shared Artist Tour Import pipeline (architecture
	 * model B1 — one pipeline reused across all approved artist URLs).
	 *
	 * Idempotent: Data Machine resolves the stable exact name through its
	 * public configuration contract. If no pipeline exists, a new one is
	 * created (event_import → ai → upsert) and given its artist-agnostic
	 * AI system prompt once.
	 *
	 * Per-artist identity never lives at the pipeline level — it lives on
	 * each flow (source_url + PRE_SELECTED artist term + per-artist
	 * user_message). That is what makes a single shared pipeline safe.
	 *
	 * @return int|\WP_Error Pipeline ID, or WP_Error on creation failure.
	 */
	private function resolveSharedArtistImportPipeline() {
		return $this->resolveSharedImportPipeline( self::SHARED_PIPELINE_NAME, fn(): string => $this->artistPipelineSystemPrompt() );
	}

	/**
	 * Find (by exact name through Data Machine's public configuration
	 * contract) or create a shared event_import → ai → upsert pipeline, and
	 * give a newly created pipeline its source-agnostic AI system prompt once.
	 * Existing pipelines keep whatever prompt operators have set.
	 *
	 * @param string   $pipeline_name Stable shared pipeline name.
	 * @param callable $system_prompt Builds the AI system prompt; only called on creation.
	 * @return int|\WP_Error Pipeline ID, or WP_Error on failure.
	 */
	private function resolveSharedImportPipeline( string $pipeline_name, callable $system_prompt ) {
		$system_context = $this->resolveSystemAgentContext();
		$agent_id       = $system_context['agent_id'] ?? null;
		$configuration  = $this->getPipelineConfiguration( array( 'pipeline_name' => $pipeline_name ) );

		if ( ! $configuration instanceof \WP_Error ) {
			$pipeline_id = (int) ( $configuration['pipeline']['pipeline_id'] ?? 0 );
			if ( $pipeline_id <= 0 ) {
				return new \WP_Error( 'datamachine_configuration_error', __( 'Data Machine returned an invalid pipeline configuration response.', 'extrachill-events' ), array( 'status' => 502 ) );
			}
			return $pipeline_id;
		}

		if ( 'pipeline_not_found' !== $configuration->get_error_code() ) {
			return $configuration;
		}

		// Create the shared pipeline scaffold (event_import → ai → upsert).
		if ( ! $this->flowGateway()->is_available( 'datamachine/create-pipeline' ) ) {
			return new \WP_Error( 'missing_ability', __( 'datamachine/create-pipeline ability is not available.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		$pipeline_input = array(
			'pipeline_name' => $pipeline_name,
			'steps'         => array(
				array(
					'step_type' => 'event_import',
					'label'     => 'Event Import',
				),
				array(
					'step_type' => 'ai',
					'label'     => 'AI Agent',
				),
				array(
					'step_type' => 'upsert',
					'label'     => 'Upsert',
				),
			),
		);

		if ( $agent_id > 0 ) {
			$pipeline_input['agent_id'] = $agent_id;
		} else {
			do_action(
				'datamachine_log',
				'warning',
				'ArtistUrlImportAbilities: could not resolve system agent for shared pipeline',
				array( 'pipeline_name' => $pipeline_name )
			);
		}

		$pipeline_result = $this->flowGateway()->create_pipeline( $pipeline_input );
		if ( is_wp_error( $pipeline_result ) ) {
			return new \WP_Error( 'pipeline_creation_failed', 'Failed to create shared ' . $pipeline_name . ' pipeline: ' . $pipeline_result->get_error_message(), array( 'status' => 500 ) );
		}

		if ( ! is_array( $pipeline_result ) || empty( $pipeline_result['success'] ) || empty( $pipeline_result['pipeline_id'] ) ) {
			$err = $pipeline_result['error'] ?? 'Unknown error';
			return new \WP_Error( 'pipeline_creation_failed', 'Failed to create shared ' . $pipeline_name . ' pipeline: ' . $err, array( 'status' => 500 ) );
		}

		$pipeline_id = (int) $pipeline_result['pipeline_id'];

		// Set the source-agnostic AI system prompt ONCE at creation.
		$configured = $this->configureSharedPipelineAiStep( $pipeline_id, (string) $system_prompt() );
		if ( $configured instanceof \WP_Error ) {
			return $configured;
		}

		return $pipeline_id;
	}

	/**
	 * Read normalized pipeline configuration through Data Machine's owner contract.
	 *
	 * @param array $selector Pipeline ID or exact-name selector.
	 * @return array|\WP_Error
	 */
	private function getPipelineConfiguration( array $selector ) {
		if ( ! $this->flowGateway()->is_available( 'datamachine/get-pipeline-configuration' ) ) {
			return $this->configurationDependencyUnavailable();
		}

		return $this->normalizeConfigurationResult( $this->flowGateway()->describe_pipeline( $selector ) );
	}

	/**
	 * Configure the shared pipeline's AI step with an artist-agnostic
	 * system prompt. Called ONCE at shared-pipeline creation — never per
	 * artist. Per-artist identity is carried by each flow's user_message,
	 * so the pipeline prompt must not name any specific artist (doing so
	 * on a shared pipeline would clobber every other artist's flow).
	 *
	 * Does not set a provider/model — those are resolved by AIStep from
	 * agent_config and site settings at runtime.
	 *
	 * @param int    $pipeline_id Pipeline ID.
	 * @param string $prompt      AI system prompt.
	 * @return array|\WP_Error
	 */
	private function configureSharedPipelineAiStep( int $pipeline_id, string $prompt ) {
		$configuration = $this->getPipelineConfiguration( array( 'pipeline_id' => $pipeline_id ) );
		if ( $configuration instanceof \WP_Error ) {
			return $configuration;
		}

		return $this->updateStepConfiguration(
			array(
				'target'            => 'pipeline',
				'pipeline_id'       => $pipeline_id,
				'step_type'         => 'ai',
				'expected_revision' => (string) ( $configuration['pipeline']['revision'] ?? '' ),
				'configuration'     => array( 'system_prompt' => $prompt ),
			)
		);
	}

	/** Artist-agnostic system prompt for the shared Artist Tour Import pipeline. */
	private function artistPipelineSystemPrompt(): string {
		/**
		 * Filter the events feed name written into the AI step prompt.
		 *
		 * @param string $feed_name Default feed name (site name).
		 */
		$feed_name = (string) apply_filters( 'extrachill_events_artist_url_feed_name', get_bloginfo( 'name' ) );
		return sprintf(
			'You process events from tour/events pages for the %s events feed. The artist for each flow is already pre-selected and named in the flow\'s user message — do not change the artist binding. Identify the venue, city/location, and festival (if any) for each event based on the available information. Skip WordPress categories and post tags entirely.',
			$feed_name
		);
	}

	/**
	 * Apply supported flow-step settings through Data Machine's revisioned contract.
	 *
	 * @param int    $pipeline_id          Pipeline ID.
	 * @param int    $flow_id              Flow ID.
	 * @param array  $import_handler_config Import handler settings.
	 * @param array  $upsert_handler_config Upsert handler settings.
	 * @param string $ai_message            Per-artist AI message.
	 * @return true|\WP_Error
	 */
	private function configureFlowSteps( int $pipeline_id, int $flow_id, array $import_handler_config, array $upsert_handler_config, string $ai_message, string $handler_slug = EventSourceHandler::FALLBACK_HANDLER ) {
		$configuration = $this->getPipelineConfiguration( array( 'pipeline_id' => $pipeline_id ) );
		if ( $configuration instanceof \WP_Error ) {
			return $configuration;
		}

		$flow = null;
		foreach ( $configuration['flows'] ?? array() as $candidate ) {
			if ( (int) ( $candidate['flow_id'] ?? 0 ) === $flow_id ) {
				$flow = $candidate;
				break;
			}
		}
		if ( null === $flow ) {
			return new \WP_Error( 'flow_not_found', __( 'Flow not found in Data Machine pipeline configuration.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		$revision = (string) ( $flow['revision'] ?? '' );
		$updates  = array(
			'event_import' => array(
				'handler_slug'   => $handler_slug,
				'handler_config' => $import_handler_config,
			),
			'upsert'       => array(
				'handler_slug'   => 'upsert_event',
				'handler_config' => $upsert_handler_config,
			),
			'ai'           => array( 'user_message' => $ai_message ),
		);

		foreach ( $updates as $step_type => $patch ) {
			$result = $this->updateStepConfiguration(
				array(
					'target'            => 'flow',
					'flow_id'           => $flow_id,
					'step_type'         => $step_type,
					'expected_revision' => $revision,
					'configuration'     => $patch,
				)
			);
			if ( $result instanceof \WP_Error ) {
				return $result;
			}
			$revision = (string) ( $result['revision'] ?? '' );
		}

		return true;
	}

	/**
	 * Update one step through Data Machine's owner contract.
	 *
	 * @param array $input Owner-contract input.
	 * @return array|\WP_Error
	 */
	private function updateStepConfiguration( array $input ) {
		if ( ! $this->flowGateway()->is_available( 'datamachine/update-step-configuration' ) ) {
			return $this->configurationDependencyUnavailable();
		}

		return $this->normalizeConfigurationResult( $this->flowGateway()->update_step_configuration( $input ) );
	}

	/**
	 * Data Machine gateway. Each call runs as the system: the events
	 * ability's own permission callback is the authorization boundary, so
	 * events staff without Data Machine manage caps can finish approval.
	 * Built lazily so reflection-built test instances work.
	 */
	private function flowGateway(): DataMachineFlowGateway {
		if ( null === $this->flow_gateway ) {
			$this->flow_gateway = new DataMachineFlowGateway();
		}

		return $this->flow_gateway;
	}

	/**
	 * Preserve Data Machine error codes, messages, and statuses for callers.
	 *
	 * @param mixed $result Ability result.
	 * @return array|\WP_Error
	 */
	private function normalizeConfigurationResult( $result ) {
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			return new \WP_Error( 'datamachine_configuration_error', __( 'Data Machine returned an invalid configuration response.', 'extrachill-events' ), array( 'status' => 502 ) );
		}
		if ( empty( $result['success'] ) ) {
			return new \WP_Error(
				(string) ( $result['error_code'] ?? 'datamachine_configuration_error' ),
				(string) ( $result['error'] ?? __( 'Data Machine configuration request failed.', 'extrachill-events' ) ),
				array( 'status' => (int) ( $result['status'] ?? 500 ) )
			);
		}

		return $result;
	}

	/**
	 * Return an explicit dependency error instead of bypassing owner storage.
	 *
	 * @return \WP_Error
	 */
	private function configurationDependencyUnavailable(): \WP_Error {
		return new \WP_Error(
			'datamachine_configuration_unavailable',
			__( 'Data Machine pipeline configuration abilities are not available.', 'extrachill-events' ),
			array( 'status' => 503 )
		);
	}

	// ────────────────────────────────────────────────────────────────────
	// Submission notifications (issue #210)
	// ────────────────────────────────────────────────────────────────────

	/**
	 * Send an admin notification about a new artist URL submission.
	 *
	 * Fires for both `pending_review` and `scraping_failed` statuses so the
	 * admin always knows a submission is waiting in the moderation queue.
	 * Mirrors the dispatch pattern from EventSubmissionAbilities::notifyAdmin()
	 * — uses the `extrachill/minimal` template through the EC mail layer.
	 *
	 * @param array $data Submission details: url, contact_name, contact_email,
	 *                    detected_format, events_found_count,
	 *                    suggested_artist_name, status.
	 */
	private function notifyAdminSubmission( array $data ): void {
		$to = get_option( 'admin_email' );
		if ( empty( $to ) || ! is_email( $to ) ) {
			return;
		}

		$site_name = get_bloginfo( 'name' );
		$url       = (string) ( $data['url'] ?? '' );
		$status    = (string) ( $data['status'] ?? '' );

		$status_label = ArtistUrlSubmissionsTable::STATUS_SCRAPING_FAILED === $status
			? __( 'Scrape failed', 'extrachill-events' )
			: __( 'Pending review', 'extrachill-events' );

		$subject = sprintf(
			/* translators: 1: site name, 2: status label. */
			__( '[%1$s] New Event Source Submission: %2$s', 'extrachill-events' ),
			$site_name,
			$status_label
		);

		$preheader = sprintf(
			/* translators: %s: submitter name. */
			__( 'Event source submission from %s.', 'extrachill-events' ),
			(string) ( $data['contact_name'] ?? '' )
		);

		$body_html  = '<p>' . esc_html__( 'A new event source submission has been received:', 'extrachill-events' ) . '</p>';
		$body_html .= '<ul>';
		$body_html .= '<li>' . sprintf(
			/* translators: %s: submitted URL. */
			esc_html__( 'URL: %s', 'extrachill-events' ),
			'<strong>' . esc_html( $url ) . '</strong>'
		) . '</li>';
		$body_html .= '<li>' . sprintf(
			/* translators: 1: submitter name, 2: submitter email. */
			esc_html__( 'Submitted by: %1$s (%2$s)', 'extrachill-events' ),
			esc_html( (string) ( $data['contact_name'] ?? '' ) ),
			esc_html( (string) ( $data['contact_email'] ?? '' ) )
		) . '</li>';
		$body_html .= '<li>' . sprintf(
			/* translators: %s: detected format. */
			esc_html__( 'Detected format: %s', 'extrachill-events' ),
			'<code>' . esc_html( (string) ( $data['detected_format'] ?? '' ) ) . '</code>'
		) . '</li>';
		$body_html .= '<li>' . sprintf(
			/* translators: %d: events found count. */
			esc_html__( 'Events found: %d', 'extrachill-events' ),
			(int) ( $data['events_found_count'] ?? 0 )
		) . '</li>';

		$suggested_artist = (string) ( $data['suggested_artist_name'] ?? '' );
		if ( '' !== $suggested_artist ) {
			$body_html .= '<li>' . sprintf(
				/* translators: %s: suggested artist name. */
				esc_html__( 'Suggested artist: %s', 'extrachill-events' ),
				'<strong>' . esc_html( $suggested_artist ) . '</strong>'
			) . '</li>';
		}

		$body_html .= '<li>' . sprintf(
			/* translators: %s: status label. */
			esc_html__( 'Status: %s', 'extrachill-events' ),
			esc_html( $status_label )
		) . '</li>';
		$body_html .= '</ul>';

		$queue_url = $this->moderationQueueUrl();

		$body_html .= '<p><a href="' . esc_url( $queue_url ) . '">' . esc_html__( 'Review event source submissions', 'extrachill-events' ) . '</a></p>';

		$context = array(
			'subject_html' => esc_html( $subject ),
			'preheader'    => $preheader,
			'body_html'    => $body_html,
		);

		$this->dispatchEmail(
			array(
				'to'       => $to,
				'subject'  => $subject,
				'template' => 'extrachill/minimal',
				'context'  => array_merge(
					$context,
					array(
						'cta_url'   => $queue_url,
						'cta_label' => __( 'Review event source submissions', 'extrachill-events' ),
					)
				),
			),
			'admin'
		);
	}

	/**
	 * Send a confirmation email to the submitter of an artist URL.
	 *
	 * Mirrors EventSubmissionAbilities::notifySubmitter() — uses the
	 * `extrachill/branded` template through the EC mail layer. Only sent
	 * for `pending_review` submissions (not for `scraping_failed`, where
	 * the API response already carries the failure message).
	 *
	 * @param array $data Submission details: url, contact_name, contact_email.
	 */
	private function notifySubmitterConfirmation( array $data ): void {
		$to = (string) ( $data['contact_email'] ?? '' );
		if ( '' === $to || ! is_email( $to ) ) {
			return;
		}

		$site_name = get_bloginfo( 'name' );
		$url       = (string) ( $data['url'] ?? '' );

		$subject = sprintf(
			/* translators: 1: site name, 2: submitted URL. */
			__( '[%1$s] Event Source Submission Received: %2$s', 'extrachill-events' ),
			$site_name,
			$url
		);

		$preheader = sprintf(
			/* translators: %s: submitted URL. */
			__( 'We received your event source submission for %s.', 'extrachill-events' ),
			$url
		);

		$body_html  = '<p>' . esc_html__( 'Thanks for submitting a recurring event source!', 'extrachill-events' ) . '</p>';
		$body_html .= '<p>' . sprintf(
			/* translators: %s: submitted URL. */
			esc_html__( 'We received your submission for: %s', 'extrachill-events' ),
			'<strong>' . esc_html( $url ) . '</strong>'
		) . '</p>';
		$body_html .= '<p>' . esc_html__( "We'll review it and set up automatic event imports if it looks good. You'll hear from us once it's been reviewed.", 'extrachill-events' ) . '</p>';

		$context = array(
			'subject_html'   => esc_html( $subject ),
			'preheader'      => $preheader,
			'recipient_name' => (string) ( $data['contact_name'] ?? '' ),
			'body_html'      => $body_html,
		);

		$this->dispatchEmail(
			array(
				'to'       => $to,
				'subject'  => $subject,
				'template' => 'extrachill/branded',
				'context'  => $context,
			),
			'submitter'
		);
	}

	/**
	 * Dispatch an outgoing notification through the EC mail layer.
	 *
	 * Mirrors EventSubmissionAbilities::dispatchEmail(): sends through
	 * `ec_send_email()` (which sends as the system), falling back to the raw
	 * `datamachine/send-email` ability when the network mail layer is absent.
	 * Failures are logged (never thrown) so a transient send error does not
	 * break submission.
	 *
	 * @param array  $args     Arguments forwarded to the ability.
	 * @param string $audience Tag used in log context ("submitter" | "admin").
	 */
	private function dispatchEmail( array $args, string $audience ): void {
		$result = null;

		if ( function_exists( 'ec_send_email' ) ) {
			$result = ec_send_email( $args );
		} elseif ( function_exists( 'wp_get_ability' ) ) {
			$send_ability = wp_get_ability( 'datamachine/send-email' );
			if ( $send_ability ) {
				$result = $send_ability->execute( $args );
			}
		}

		$sent = is_array( $result ) ? (bool) ( $result['success'] ?? false ) : false;

		if ( ! $sent ) {
			do_action(
				'datamachine_log',
				'warning',
				sprintf( 'ArtistUrlImport: %s notification failed to send', $audience ),
				array(
					'audience' => $audience,
					'to'       => $args['to'] ?? '',
					'subject'  => $args['subject'] ?? '',
					'result'   => is_array( $result ) ? $result : array( 'result' => $result ),
				)
			);
		}
	}

	/**
	 * Build the admin URL for the artist URL submissions moderation queue.
	 *
	 * Resolves the events post-type slug via data-machine-events' public
	 * constant and the page slug from EventSourceSubmissionsAdmin when the
	 * admin class is loaded (admin context). Falls back to the known slug
	 * literal for non-admin contexts (REST/CLI) where the admin class may
	 * not be loaded.
	 *
	 * @return string
	 */
	private function moderationQueueUrl(): string {
		$post_type = defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ? DATA_MACHINE_EVENTS_POST_TYPE : 'data_machine_events';

		$page_slug = class_exists( '\ExtraChillEvents\Admin\EventSourceSubmissionsAdmin' )
			? \ExtraChillEvents\Admin\EventSourceSubmissionsAdmin::PAGE_SLUG
			: 'extrachill-events-artist-url-submissions';

		return admin_url( 'edit.php?post_type=' . $post_type . '&page=' . $page_slug );
	}

	/**
	 * Fire a bell notification for the submitter after approval/rejection.
	 *
	 * Consumes the network notification substrate from extrachill-users.
	 * Failures are logged and never allowed to break the approval/rejection
	 * transaction.
	 *
	 * @param array  $submission Submission row from ArtistUrlSubmissionsTable.
	 * @param string $type       Notification type (sanitize_key'd by substrate).
	 * @param string $title      Human-readable title.
	 * @param string $link       Target URL for the notification.
	 * @param int    $item_id    Optional related object ID.
	 */
	private function notifySubmitter( array $submission, string $type, string $title, string $link, int $item_id = 0 ): void {
		if ( ! function_exists( 'ec_users_notify_with_receipts' ) ) {
			return;
		}

		$submitter_id  = isset( $submission['user_id'] ) ? (int) $submission['user_id'] : 0;
		$submission_id = isset( $submission['id'] ) ? (int) $submission['id'] : 0;
		if ( $submitter_id <= 0 || $submission_id <= 0 ) {
			return;
		}

		$actor_id = get_current_user_id();
		if ( $actor_id <= 0 ) {
			$system_context = $this->resolveSystemAgentContext();
			$actor_id       = $system_context['user_id'] ?? 0;
		}

		if ( $actor_id <= 0 || ! get_userdata( $actor_id ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'ArtistUrlImportAbilities: no valid actor for submitter notification',
				array(
					'type'    => $type,
					'user_id' => $submitter_id,
				)
			);
			return;
		}

		$data = array(
			'actor_id'        => $actor_id,
			'type'            => $type,
			'title'           => $title,
			'link'            => $link,
			'producer'        => self::NOTIFICATION_PRODUCER,
			'idempotency_key' => 'submission:' . $submission_id . ':' . $type,
		);
		if ( $item_id > 0 ) {
			$data['item_id'] = $item_id;
		}

		try {
			$receipt = ec_users_notify_with_receipts( array( $submitter_id ), $data );
		} catch ( \Throwable $e ) {
			do_action(
				'datamachine_log',
				'warning',
				'ArtistUrlImportAbilities: submitter notification threw an exception',
				array(
					'type'     => $type,
					'user_id'  => $submitter_id,
					'actor_id' => $actor_id,
					'error'    => $e->getMessage(),
				)
			);
			return;
		}

		if ( 0 < $receipt['failed'] ) {
			do_action(
				'datamachine_log',
				'warning',
				'ArtistUrlImportAbilities: submitter notification failed',
				array(
					'type'     => $type,
					'user_id'  => $submitter_id,
					'actor_id' => $actor_id,
					'receipt'  => $receipt,
				)
			);
		}
	}
}
