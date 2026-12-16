<?php
namespace DataMachineEvents\Core {
	class EventDatesTable {
		public static function get( int $id ) {
			return isset( $GLOBALS['bot_dates'][ $id ] ) ? (object) array( 'start_datetime' => $GLOBALS['bot_dates'][ $id ] ) : null;
		}
	}
	class Venue_Taxonomy {
		public static function get_venue_data( $term_id ) {
			return $GLOBALS['bot_venues'][ $term_id ] ?? array();
		}
		public static function normalize_address_for_matching( string $address ): string {
			$address = strtolower( trim( (string) preg_replace( '/[^a-z0-9]+/i', ' ', $address ) ) );
			return (string) preg_replace( '/\bavenue\b/', 'ave', $address );
		}
		public static function normalize_geographic_value( string $value, string $field ): string {
			$value = trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', strtolower( $value ) ) );
			if ( 'city' === $field ) {
				$value = (string) preg_replace( '/\b(saint|st)\b/', 'st', $value );
			}
			if ( 'state' === $field ) {
				$states = array(
					'ca' => 'california',
					'fl' => 'florida',
					'ga' => 'georgia',
					'md' => 'maryland',
				);
				foreach ( $states as $abbreviation => $name ) {
					if ( $abbreviation === $value || $name === $value ) {
						return $abbreviation;
					}
				}
			}
			return $value;
		}
	}
}

namespace DataMachineEvents\Blocks\Calendar {
	class Geo_Query {
		public static function find_venues_within_radius( float $lat, float $lng, float $radius = 25, string $unit = 'mi' ): array {
			$GLOBALS['bot_geo_calls'][] = array( $lat, $lng, $radius, $unit );
			$rows = array();
			foreach ( $GLOBALS['bot_venues'] as $term_id => $venue ) {
				$coords = explode( ',', (string) ( $venue['coordinates'] ?? '' ) );
				if ( 2 !== count( $coords ) ) {
					continue;
				}
				// Flat approximation is plenty for a fixture.
				$distance = round( sqrt( ( ( (float) $coords[0] - $lat ) * 111 ) ** 2 + ( ( (float) $coords[1] - $lng ) * 92 ) ** 2 ), 1 );
				if ( $distance <= $radius ) {
					$rows[] = array(
						'term_id'  => $term_id,
						'distance' => $distance,
					);
				}
			}
			return $rows;
		}
	}
}

namespace DataMachineEvents\Abilities {
	class EventDateQueryAbilities {
		public function executeQueryEvents( array $input ): array {
			$GLOBALS['bot_event_queries'][] = $input;
			$ids                            = array();
			foreach ( $GLOBALS['bot_posts'] as $id => $post ) {
				$on_venue = array_intersect( $GLOBALS['bot_terms'][ $id ] ?? array(), $input['tax_filters']['venue'] );
				$same_day = str_starts_with( (string) ( $GLOBALS['bot_dates'][ $id ] ?? '' ), $input['date_match'] );
				if ( $on_venue && $same_day && in_array( $post->post_status, $input['status'], true ) && ! in_array( $id, $input['exclude'], true ) ) {
					$ids[] = $id;
				}
			}
			return array(
				'posts'      => $ids,
				'total'      => count( $ids ),
				'post_count' => count( $ids ),
			);
		}
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function run_as_authenticated( callable $callback, int $user_id = 0 ) {
			$GLOBALS['bot_run_as'][] = $user_id;
			return $callback();
		}
		public static function run_as_agent_context( int $agent_id, int $owner_id, callable $callback ) {
			$GLOBALS['bot_agent_context'][] = array( $agent_id, $owner_id );
			$previous                       = $GLOBALS['bot_acting_agent'] ?? null;
			$GLOBALS['bot_acting_agent']    = $agent_id;
			try {
				return $callback();
			} finally {
				$GLOBALS['bot_acting_agent'] = $previous;
			}
		}
		public static function get_acting_agent_id(): ?int {
			return $GLOBALS['bot_acting_agent'] ?? null;
		}
		public static function can_manage(): bool {
			return $GLOBALS['bot_manager'];
		}
	}
}

namespace DataMachine\Core\Database\Jobs {
	class Jobs {
		public function get_job( int $job_id ): ?array {
			return $GLOBALS['bot_jobs'][ $job_id ] ?? null;
		}
	}
}

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function list( array $filters ): array {
			$GLOBALS['bot_store_filters'][] = $filters;
			return array_values(
				array_filter(
					$GLOBALS['bot_store_rows'] ?? array(),
					static fn( $row ) => $row['resolver'] === $filters['resolver'] && $row['kind'] === $filters['kind']
				)
			);
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public function __construct( public $code, public $message, public $data = null ) {}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_code() {
			return $this->code;
		}
	}
	function is_wp_error( $v ) {
		return $v instanceof WP_Error;
	}
	function add_action( ...$args ) {
		$GLOBALS['bot_hooks'][ $args[0] ] = $args[1];
	}
	function add_filter( ...$args ) {
		add_action( ...$args );
	}
	function apply_filters( $name, $value ) {
		return array_key_exists( $name, $GLOBALS['bot_filters'] ) ? $GLOBALS['bot_filters'][ $name ] : $value;
	}
	function get_option( $name, $default = false ) {
		return $GLOBALS['bot_options'][ $name ] ?? $default;
	}
	function get_site_option( $name, $default = false ) {
		return $GLOBALS['bot_site_options'][ $name ] ?? $default;
	}
	function add_option( $name, $value, $deprecated, $autoload ) {
		$GLOBALS['bot_options'][ $name ] ??= $value;
	}
	function wp_salt( $scheme ) {
		return 'unit-test-salt';
	}
	function get_posts( $args ) {
		$ids = array();
		foreach ( $GLOBALS['bot_posts'] as $id => $post ) {
			if ( $args['post_type'] !== $post->post_type || $args['post_status'] !== $post->post_status || in_array( $id, $args['post__not_in'], true ) ) {
				continue;
			}
			foreach ( $args['meta_query'] as $meta ) {
				if ( 0 !== strcasecmp( $meta['value'], get_post_meta( $id, $meta['key'], true ) ) ) {
					continue 2;
				}
			}
			$ids[] = $id;
		}
		return array_slice( $ids, 0, $args['posts_per_page'] );
	}
	class WP_Post {
		public int $ID;
		public string $post_type;
		public string $post_status;
		public string $post_title;
		public string $post_content = '';
	}
	function get_post( $id ) {
		return $GLOBALS['bot_posts'][ $id ] ?? null;
	}
	function wp_extract_urls( $content ) {
		preg_match_all( '~https?://[^\s<"\']+~', $content, $matches );
		return array_unique( $matches[0] );
	}
	function get_the_title( $id ) {
		return get_post( $id )->post_title ?? '';
	}
	function get_post_meta( $id, $key, $single ) {
		return $GLOBALS['bot_meta'][ $id ][ $key ] ?? '';
	}
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['bot_meta'][ $id ][ $key ] = $value;
	}
	function add_post_meta( $id, $key, $value ) {
		$GLOBALS['bot_meta'][ $id ][ $key ][] = $value;
		return 1;
	}
	function wp_get_post_terms( $id, $taxonomy, $args = array() ) {
		return 'artist' === $taxonomy ? ( $GLOBALS['bot_artists'][ $id ] ?? array() ) : ( $GLOBALS['bot_terms'][ $id ] ?? array() );
	}
	function get_objects_in_term( $term_id, $taxonomy ) {
		return array_keys( array_filter( $GLOBALS['bot_terms'], static fn( $terms ) => in_array( $term_id, $terms, true ) ) );
	}
	function get_term_meta( $term_id, $key, $single ) {
		return $GLOBALS['bot_venues'][ $term_id ][ substr( $key, 7 ) ] ?? '';
	}
	function update_term_meta( $term_id, $key, $value ) {
		$GLOBALS['bot_venues'][ $term_id ][ substr( $key, 7 ) ] = $value;
		return true;
	}
	function sanitize_text_field( $text ) {
		return trim( strip_tags( $text ) );
	}
	function esc_url_raw( $url, $schemes ) {
		return in_array( parse_url( $url, PHP_URL_SCHEME ), $schemes, true ) ? $url : '';
	}
	function wp_parse_url( $url, $component ) {
		return parse_url( $url, $component );
	}
	function wp_slash( $value ) {
		return $value;
	}
	function parse_blocks( $content ) {
		return json_decode( $content, true ) ?: array();
	}
	function serialize_blocks( $blocks ) {
		return json_encode( $blocks );
	}
	function wp_update_post( $post, $wp_error ) {
		$GLOBALS['bot_posts'][ $post['ID'] ]->post_content = $post['post_content'];
		return $post['ID'];
	}
	function wp_remove_object_terms( $post_id, $terms, $taxonomy ) {
		$GLOBALS['bot_artists'][ $post_id ] = array_values( array_filter( $GLOBALS['bot_artists'][ $post_id ], static fn( $term ) => ! in_array( $term->term_id, $terms, true ) ) );
		return true;
	}
	function get_terms( $args ) {
		$GLOBALS['bot_term_queries'][] = $args;
		$number                        = $args['meta_query'][0]['value'];
		$ids                           = array();
		foreach ( $GLOBALS['bot_venues'] as $term_id => $venue ) {
			if ( ! in_array( $term_id, $args['exclude'], true ) && str_contains( (string) ( $venue['address'] ?? '' ), $number ) ) {
				$ids[] = $term_id;
			}
		}
		return $ids;
	}
	function wp_get_ability( $name ) {
		return $GLOBALS['bot_abilities'][ $name ] ?? null;
	}
	function wp_register_ability( $name, $args ) {
		$GLOBALS['bot_registered'][ $name ] = $args;
	}
	function is_email( $email ) {
		$GLOBALS['bot_email_checks'][] = $email;
		return 'admin@example.test' !== $email && filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
	function __( $text ) {
		return $text;
	}
	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/EventSubmissionApproval.php';

	use ExtraChillEvents\Abilities\EventSubmissionApproval as Approval;
	use ExtraChillEvents\Abilities\EventSubmissionAutoReview as Bot;
	use ExtraChillEvents\Abilities\EventSubmissionCorrection as Correction;
	use ExtraChillEvents\Abilities\SubmissionTrustPolicy as Trust;

	final class EventSubmissionAutoReviewTest extends \PHPUnit\Framework\TestCase {
		private array $resolutions = array();
		private array $notified    = array();
		private string $date;

		protected function setUp(): void {
			$this->date                            = gmdate( 'Y-m-d', strtotime( '+20 days' ) );
			$this->resolutions                     = array();
			$this->notified                        = array();
			$GLOBALS['bot_filters']                = array(
				'extrachill_events_bot_agent' => array(
					'agent_id' => 6,
					'owner_id' => 1,
				),
			);
			$GLOBALS['bot_options']                = array();
			$GLOBALS['bot_site_options']           = array();
			$GLOBALS['bot_manager']                = false;
			$GLOBALS['bot_artists']                = array();
			$GLOBALS['bot_meta']                   = array();
			$GLOBALS['bot_telemetry']              = array();
			$GLOBALS['bot_abilities']              = array(
				'extrachill/track-analytics-event' => new class() {
					public function execute( array $input ): int {
						$GLOBALS['bot_telemetry'][] = $input;
						return 1;
					}
				},
			);
			$GLOBALS['bot_run_as']                 = array();
			$GLOBALS['bot_agent_context']          = array();
			$GLOBALS['bot_jobs']                   = array();
			$GLOBALS['bot_store_rows']             = array();
			$GLOBALS['bot_store_filters']          = array();
			$GLOBALS['bot_acting_agent']           = null;
			$GLOBALS['bot_email_checks']           = array();
			$GLOBALS['bot_event_queries']          = array();
			$GLOBALS['bot_term_queries']           = array();
			$GLOBALS['bot_geo_calls']              = array();
			$GLOBALS['bot_posts']                  = array();
			$GLOBALS['bot_terms']                  = array();
			$GLOBALS['bot_dates']                  = array();
			$GLOBALS['bot_options']['admin_email'] = 'admin@example.test';
			$GLOBALS['bot_venues']                 = array(
				10 => array(
					'name'    => 'Cathedral Street Hall',
					'address' => '811 Cathedral St',
					'city'    => 'Baltimore',
					'state'   => 'MD',
				),
				// The pre-existing same-named venue the motivating submission was attached to (#2044).
				20 => array(
					'name'  => 'Cathedral Street Hall',
					'city'  => 'Athens',
					'state' => 'GA',
				),
			);
			$this->submission( 1, 10, $this->date );
			Bot::resetAgent();
		}

		/** Post 790345 shape: "Ernest Aines - Live in Baltimore", typed city Baltimore. */
		private function submission( int $id, int $venue_term, string $date ): void {
			$post                        = new WP_Post();
			$post->ID                    = $id;
			$post->post_type             = 'data_machine_events';
			$post->post_status           = 'pending';
			$post->post_title            = 'Ernest Aines - Live in Baltimore';
			$GLOBALS['bot_posts'][ $id ] = $post;
			$GLOBALS['bot_meta'][ $id ]  = array(
				'_datamachine_event_source'    => 'event_submission',
				'_datamachine_submitter_email' => 'guest@example.test',
				Approval::ACTION_META => 'act_' . $id,
				Bot::FACTS_META       => array(
					'title'     => 'Ernest Aines - Live in Baltimore',
					'performer' => 'Ernest Aines',
					'venue'     => 'Cathedral Street Hall',
					'city'      => 'Baltimore',
					'state'     => '',
					'date'      => $date,
					'time'      => '19:00',
					'info_url'  => 'https://tickets.example.test/ernest-aines',
				),
			);
			$GLOBALS['bot_terms'][ $id ] = array( $venue_term );
			$GLOBALS['bot_dates'][ $id ] = $date . ' 19:00:00';
		}

		private function bot( $resolver = null ): Bot {
			return new Bot(
				$resolver ?? function ( $action_id, $decision, $payload ) {
					$this->resolutions[] = compact( 'action_id', 'decision', 'payload' );
					return array( 'success' => true );
				},
				function ( $id, $review ) {
					$this->notified[] = array( $id, $review );
				}
			);
		}

		private function checks( string $status = 'pass', array $overrides = array() ): array {
			$checks = array();
			foreach ( Bot::APPROVAL_CHECKS as $name ) {
				$checks[ $name ] = array(
					'status' => $status,
					'detail' => 'checked',
				);
			}
			return array_merge( $checks, $overrides );
		}

		private function decide( int $id, string $decision, array $checks, string $rationale = 'Evidence gathered.' ) {
			return $this->bot()->decide( compact( 'decision', 'checks', 'rationale' ) + array( 'post_id' => $id ) );
		}

		public function test_workflow_is_one_ai_step_with_policy_tools_and_submission_facts(): void {
			$workflow = Bot::buildWorkflow( Bot::facts( 1 ) );
			$this->assertCount( 1, $workflow['steps'] );
			$step = $workflow['steps'][0];
			$this->assertSame( 'ai', $step['step_type'] );
			$this->assertSame( Bot::POLICY, $step['system_prompt'] );
			$this->assertSame(
				array( 'web_fetch', 'events_get_event', 'events_get_venue', 'events_get_venue_events', 'events_query_events', 'events_bot_correct_submission', 'events_bot_review_decision' ),
				$step['enabled_tools']
			);
			foreach ( array( 'APPROVE only', 'REJECT only clear junk', 'ESCALATE', 'web_fetch', 'events_bot_review_decision' ) as $policy ) {
				$this->assertStringContainsString( $policy, $step['system_prompt'] );
			}
			foreach ( array( 'post_id: 1', 'Ernest Aines - Live in Baltimore', 'Performer(s): Ernest Aines', $this->date . ' 19:00:00', 'https://tickets.example.test/ernest-aines', 'Submitted city: Baltimore', 'Cathedral Street Hall (term_id 10)', 'Baltimore, MD' ) as $fact ) {
				$this->assertStringContainsString( $fact, $step['user_message'] );
			}
		}

		public function test_homepage_and_blocked_sources_prompt_an_event_specific_fallback(): void {
			$primary = 'https://boychoir.example.test/';
			$listing = 'https://box-office.example.test/boychoir-concert';

			$GLOBALS['bot_meta'][1][ Bot::FACTS_META ]['info_url'] = $primary;
			$GLOBALS['bot_posts'][1]->post_content                = "<p>$primary $listing</p>";
			$GLOBALS['bot_venues'][10]['website']                 = 'https://venue.example.test/calendar';

			$step = Bot::buildWorkflow( Bot::facts( 1 ) )['steps'][0];
			$this->assertStringContainsString( 'blocked or only a homepage', $step['system_prompt'] );
			$this->assertStringContainsString( 'Venue website (look for the official calendar): https://venue.example.test/calendar', $step['user_message'] );
			$this->assertStringContainsString( 'Other URLs in submission (unverified): ' . $listing, $step['user_message'] );
			$this->assertSame( 1, substr_count( $step['user_message'], $primary ) );

			$checks  = $this->checks( 'pass', array( 'source_date' => array( 'status' => 'unknown' ) ) );
			$refusal = $this->decide( 1, 'approve', $checks );
			$this->assertSame( 'events_bot_checks_incomplete', $refusal->get_error_code() );
			$this->assertSame( array(), $this->resolutions );
		}

		public function test_presenter_must_be_named_in_passing_source_evidence(): void {
			$GLOBALS['bot_meta'][1][ Bot::FACTS_META ]['performer'] = '';
			$GLOBALS['bot_meta'][1][ Bot::FACTS_META ]['organizer'] = 'Rising Frequency';
			$step = Bot::buildWorkflow( Bot::facts( 1 ) )['steps'][0];
			$this->assertStringContainsString( 'Organizer: Rising Frequency', $step['user_message'] );

			$refusal = $this->decide( 1, 'approve', $this->checks() );
			$this->assertSame( 'events_bot_presenter_uncorroborated', $refusal->get_error_code() );
			$this->assertSame( array(), $this->resolutions );

			$checks = $this->checks( 'pass', array( 'source_artist' => array( 'status' => 'pass', 'detail' => 'Eventbrite lists Rising Frequency as the presenter.' ) ) );
			$this->assertTrue( $this->decide( 1, 'approve', $checks )['success'] );
		}

		public function test_tools_project_data_machine_events_read_abilities_and_decision_ability(): void {
			$tools = Bot::toolProjections( array( 'web_fetch_other' => array( 'ability' => 'x/y' ) ) );
			$this->assertArrayHasKey( 'web_fetch_other', $tools );
			foreach ( array(
				'events_get_event'           => 'data-machine-events/get-event',
				'events_get_venue'           => 'data-machine-events/get-venue',
				'events_get_venue_events'    => 'data-machine-events/get-venue-events',
				'events_query_events'        => 'data-machine-events/query-events',
				'events_bot_review_decision'    => Bot::DECISION_ABILITY,
				'events_bot_correct_submission' => Bot::CORRECT_ABILITY,
			) as $tool => $ability ) {
				$this->assertSame( $ability, $tools[ $tool ]['ability'] );
				$this->assertSame( array( 'pipeline' ), $tools[ $tool ]['modes'] );
			}
			Bot::registerAbility();
			$this->assertSame( array( 'post_id', 'decision', 'rationale', 'checks' ), $GLOBALS['bot_registered'][ Bot::DECISION_ABILITY ]['input_schema']['required'] );
			$correct = $GLOBALS['bot_registered'][ Bot::CORRECT_ABILITY ];
			$this->assertSame( array( 'post_id', 'field', 'value', 'evidence' ), $correct['input_schema']['required'] );
			$this->assertFalse( $correct['meta']['show_in_rest'] );
			$this->assertSame( $GLOBALS['bot_registered'][ Bot::DECISION_ABILITY ]['permission_callback'], $correct['permission_callback'] );
		}

		public function test_queue_runs_execute_workflow_owned_by_events_bot(): void {
			$calls = array();
			$GLOBALS['bot_abilities']['datamachine/execute-workflow'] = new class( $calls ) {
				public function __construct( private array &$calls ) {}
				public function execute( array $input ) {
					$this->calls[] = $input + array( 'acting_agent' => \DataMachine\Abilities\PermissionHelper::get_acting_agent_id() );
					return array(
						'success' => true,
						'job_id'  => 77,
					);
				}
			};
			// Another agent's context is active at queue time (the submission's own job, #2496).
			$GLOBALS['bot_acting_agent'] = 1;
			$this->assertTrue( Bot::queue( 1 ) );
			$this->assertCount( 1, $calls );
			$this->assertSame( array(), $GLOBALS['bot_run_as'] );
			$this->assertSame( array( array( 6, 1 ) ), $GLOBALS['bot_agent_context'] );
			// Data Machine pins job ownership to the scope's acting agent: it must be the reviewer.
			$this->assertSame( 6, $calls[0]['acting_agent'] );
			$this->assertSame( 1, $GLOBALS['bot_acting_agent'] );
			$data = $calls[0]['initial_data'];
			$this->assertSame( 6, $data['agent_id'] );
			$this->assertSame( Bot::JOB_SOURCE, $data['job_source'] );
			$this->assertSame(
				array(
					'post_id'   => 1,
					'action_id' => 'act_1',
				),
				$data['events_bot_review']
			);
			$this->assertSame( 'events-bot-review:1:act_1', $calls[0]['operation_key'] );
			$this->assertSame( 'ai', $calls[0]['workflow']['steps'][0]['step_type'] );
			$this->assertSame( 77, $GLOBALS['bot_meta'][1][ Bot::JOB_META ] );
			// The reviewer job context is exactly what the decision ability and grant accept.
			$GLOBALS['bot_acting_agent'] = $calls[0]['acting_agent'];
			$this->assertTrue( Bot::canDecide() );
			$this->assertTrue( Bot::isBotResolver( 'agent:' . $calls[0]['acting_agent'] ) );
			$this->assertTrue( Bot::isBotResolver( 'system_task:' . $calls[0]['acting_agent'] ) );
			$this->assertFalse( Bot::isBotResolver( 'agent:1' ) );
		}

		public function test_queue_fails_without_agent_or_data_machine(): void {
			$this->assertFalse( Bot::queue( 1 ) );
			$GLOBALS['bot_filters']['extrachill_events_bot_agent'] = array( 'agent_id' => 0 );
			Bot::resetAgent();
			$GLOBALS['bot_abilities']['datamachine/execute-workflow'] = new class() {
				public function execute( array $input ) {
					return array( 'success' => true );
				}
			};
			$this->assertFalse( Bot::queue( 1 ) );
		}

		public function test_grant_shape_is_unchanged(): void {
			$this->assertSame(
				array(
					array(
						'types'                   => array( 'system_task', 'agent' ),
						'resolvers'               => array( 'system_task:6', 'agent:6' ),
						'kinds'                   => array( Approval::KIND ),
						'decisions'               => array( 'accepted', 'rejected' ),
						'required_payload_fields' => array( 'rationale', 'checks', 'decision' ),
					),
				),
				Bot::resolverGrants()
			);
		}

		public function test_approve_resolves_pending_action_with_evidence(): void {
			$GLOBALS['bot_meta'][1][ Bot::JOB_META ] = 42;
			$result = $this->decide( 1, 'approve', $this->checks() );
			$this->assertTrue( $result['success'] );
			$this->assertSame(
				array(
					'event_type' => 'event_submission_review',
					'event_data' => array(
						'stage'              => 'bot_verdict',
						'post_id'            => 1,
						'decision'           => 'approve',
						'would_decide'       => 'approve',
						'refusal_code'       => null,
						'non_passing_checks' => array(),
						'agent_slug'         => 'events-bot',
						'review_job_id'      => 42,
					),
				),
				$GLOBALS['bot_telemetry'][0]
			);
			$this->assertCount( 1, $this->resolutions );
			$this->assertSame( 'act_1', $this->resolutions[0]['action_id'] );
			$this->assertSame( 'accepted', $this->resolutions[0]['decision'] );
			$this->assertSame( array( 'rationale', 'checks', 'decision' ), array_keys( $this->resolutions[0]['payload'] ) );
			$this->assertSame( 'approve', $GLOBALS['bot_meta'][1][ Bot::REVIEW_META ]['decision'] );
		}

		public function test_synchronous_bot_resolution_matches_the_in_flight_verdict(): void {
			$GLOBALS['bot_meta'][1][ Bot::FACTS_META ]['submitted_at'] = time() - 30;
			$GLOBALS['bot_meta'][1][ Bot::REVIEW_META ] = array( 'would_decide' => 'reject' );
			$bot = $this->bot(
				static function () {
					$action = new class() {
						public function get_kind() {
							return Approval::KIND;
						}
						public function get_apply_input() {
							return array( 'post_id' => 1 );
						}
						public function get_resolution_result() {
							return array( 'success' => true, 'status' => 'publish' );
						}
					};
					$decision = new class() {
						public function is_accepted() {
							return true;
						}
						public function is_rejected() {
							return false;
						}
					};
					Approval::onResolved( $action, $decision, 'agent:6' );
					return array( 'success' => true );
				}
			);
			$bot->decide( array( 'post_id' => 1, 'decision' => 'approve', 'checks' => $this->checks(), 'rationale' => 'All checks pass.' ) );
			$this->assertSame( array( 'resolved', 'bot_verdict' ), array_column( array_column( $GLOBALS['bot_telemetry'], 'event_data' ), 'stage' ) );
			$this->assertTrue( $GLOBALS['bot_telemetry'][0]['event_data']['matched_would_decide'] );
			$this->assertNull( Bot::inFlightDecision( 1 ) );
		}

		public function test_resolve_tool_refuses_without_rationale_or_checks(): void {
			$missing_rationale = $this->decide( 1, 'approve', $this->checks(), '' );
			$missing_checks    = $this->decide( 1, 'approve', array() );
			foreach ( array( $missing_rationale, $missing_checks ) as $result ) {
				$this->assertInstanceOf( WP_Error::class, $result );
				$this->assertSame( 'events_bot_missing_evidence', $result->get_error_code() );
			}
			$this->assertSame( array(), $this->resolutions );
		}

		public function test_kill_switch_off_blocks_bot_accept_and_reject(): void {
			$GLOBALS['bot_options'][ Bot::ENABLED_OPTION ] = '0';
			$approve                                       = $this->decide( 1, 'approve', $this->checks() );
			$reject                                        = $this->decide( 1, 'reject', $this->checks( 'pass', array( 'not_junk' => array( 'status' => 'fail' ) ) ) );
			foreach ( array( $approve, $reject ) as $result ) {
				$this->assertInstanceOf( WP_Error::class, $result );
				$this->assertSame( 'events_bot_auto_decisions_off', $result->get_error_code() );
			}
			$this->assertSame( array(), $this->resolutions );
			$review = $GLOBALS['bot_meta'][1][ Bot::REVIEW_META ];
			$this->assertSame( 'escalate', $review['decision'] );
			$this->assertSame( 'reject', $review['would_decide'] );
			$this->assertStringContainsString( 'Auto-decisions are off', $review['rationale'] );
			$refusal = $GLOBALS['bot_telemetry'][1]['event_data'];
			$this->assertSame( 'events_bot_auto_decisions_off', $refusal['refusal_code'] );
			$this->assertSame( 'escalate', $refusal['decision'] );
			$this->assertSame( 'reject', $refusal['would_decide'] );
			$this->assertSame( array( 'check' => 'not_junk', 'status' => 'fail' ), $refusal['non_passing_checks'][0] );
			$this->assertArrayNotHasKey( 'rationale', $refusal );
			$this->assertTrue( $this->decide( 1, 'escalate', $this->checks() )['success'] );
			$this->assertSame( 'reject', $GLOBALS['bot_telemetry'][2]['event_data']['would_decide'] );

			// Grant path: the pending-action handler refuses the bot resolver while the switch is off.
			$payload = array( 'apply_input' => array( 'post_id' => 1 ) );
			$this->assertInstanceOf( WP_Error::class, Approval::canResolve( $payload, 'accepted', 0, array( 'resolver' => 'system_task:6' ) ) );
			$GLOBALS['bot_options'][ Bot::ENABLED_OPTION ] = '1';
			$this->assertTrue( Approval::canResolve( $payload, 'accepted', 0, array( 'resolver' => 'system_task:6' ) ) );
		}

		public function test_reject_requires_clear_junk_or_past_date(): void {
			$result = $this->decide( 1, 'reject', $this->checks() );
			$this->assertSame( 'events_bot_reject_unjustified', $result->get_error_code() );
			$result = $this->decide( 1, 'reject', $this->checks( 'pass', array( 'future_date' => array( 'status' => 'fail' ) ) ) );
			$this->assertTrue( $result['success'] );
			$this->assertSame( 'rejected', $this->resolutions[0]['decision'] );
		}

		public function test_post_790345_venue_mismatch_is_explicit_and_cannot_be_approved(): void {
			$this->submission( 790345, 20, $this->date );
			$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/events-bot/ernest-aines-790345.html' );
			$this->assertStringContainsString( '811 Cathedral St, Baltimore, MD', $html );

			$facts = Bot::facts( 790345 );
			$city  = Bot::venueCity( $facts );
			$this->assertSame( 'mismatch', $city['status'] );
			$this->assertSame( 'MISMATCH: submitted city "Baltimore" but venue term "Cathedral Street Hall" is in Athens, GA.', $city['detail'] );
			$message = Bot::buildWorkflow( $facts )['steps'][0]['user_message'];
			$this->assertStringContainsString( 'Venue term city/state: Athens, GA', $message );
			$this->assertStringContainsString( 'Venue city check: MISMATCH', $message );
			$this->assertStringContainsString( 'https://tickets.example.test/ernest-aines', $message );

			// Agent claims a venue_city failure: refused as incomplete.
			$result = $this->decide( 790345, 'approve', $this->checks( 'pass', array( 'venue_city' => array( 'status' => 'fail' ) ) ) );
			$this->assertSame( 'events_bot_checks_incomplete', $result->get_error_code() );
			// Agent wrongly claims every check passed: the server-side venue fact still refuses it.
			$result = $this->decide( 790345, 'approve', $this->checks() );
			$this->assertSame( 'events_bot_venue_city_mismatch', $result->get_error_code() );
			$this->assertStringContainsString( 'Athens, GA', $result->get_error_message() );
			$this->assertSame( array(), $this->resolutions );
			$this->assertSame( 'escalate', $GLOBALS['bot_meta'][790345][ Bot::REVIEW_META ]['decision'] );
		}

		/** Issue #2495: post 869463, Shakedown Citi at Miami Beach Bandshell, submitted with a blank city. */
		public function test_blank_submitted_city_with_venue_city_is_a_match_and_can_be_approved(): void {
			$GLOBALS['bot_venues'][869] = array(
				'name'  => 'Miami Beach Bandshell',
				'city'  => 'Miami Beach',
				'state' => 'FL',
			);
			$this->submission( 869463, 869, $this->date );
			$GLOBALS['bot_meta'][869463][ Bot::FACTS_META ]['city'] = '';

			$city = Bot::venueCity( Bot::facts( 869463 ) );
			$this->assertSame( 'match', $city['status'] );
			$this->assertSame( 'No city submitted; venue term "Miami Beach Bandshell" is in Miami Beach, FL (source_city must corroborate).', $city['detail'] );

			$result = $this->decide( 869463, 'approve', $this->checks() );
			$this->assertTrue( $result['success'] );
			$this->assertSame( 'accepted', $this->resolutions[0]['decision'] );
		}

		public function test_blank_submitted_city_and_blank_venue_city_stays_unknown(): void {
			$GLOBALS['bot_venues'][870] = array(
				'name'  => 'Nowhere Room',
				'city'  => '',
				'state' => '',
			);
			$this->submission( 870001, 870, $this->date );
			$GLOBALS['bot_meta'][870001][ Bot::FACTS_META ]['city'] = '';

			$this->assertSame( 'unknown', Bot::venueCity( Bot::facts( 870001 ) )['status'] );
			$result = $this->decide( 870001, 'approve', $this->checks() );
			$this->assertSame( 'events_bot_venue_city_mismatch', $result->get_error_code() );
			$this->assertSame( array(), $this->resolutions );
		}

		public function test_submitted_city_with_state_suffix_matches_full_state_name(): void {
			$facts = array(
				'venue_name'      => 'Pauhaus',
				'venue_city'      => 'Los Angeles',
				'venue_state'     => 'California',
				'submitted_city'  => 'Los Angeles, CA',
				'submitted_state' => '',
			);
			$this->assertSame( 'match', Bot::venueCity( $facts )['status'] );

			$facts['submitted_city'] = 'Los Angeles, GA';
			$this->assertSame( 'mismatch', Bot::venueCity( $facts )['status'] );

			$facts['submitted_city'] = 'San Diego, CA';
			$this->assertSame( 'mismatch', Bot::venueCity( $facts )['status'] );
		}

		/** Issue #2493: Pauhaus split across terms 140650 and 140499 with one physical address. */
		private function pauhaus(): void {
			$GLOBALS['bot_venues'][140650] = array(
				'name'        => 'Pauhaus',
				'address'     => '5239 Melrose Ave',
				'city'        => 'Los Angeles',
				'state'       => 'CA',
				'coordinates' => '34.0835860,-118.3148541',
			);
			$GLOBALS['bot_venues'][140499] = array(
				'name'        => 'PAUHAUS',
				'address'     => '5239 Melrose Avenue',
				'city'        => 'Los Angeles',
				'state'       => 'CA',
				'coordinates' => '34.0835860,-118.3148541',
			);
			$this->submission( 869340, 140650, $this->date );
			$GLOBALS['bot_posts'][869340]->post_title                  = "NEW YEAR'S RAVE 2027 | SHADOWBEATS";
			$GLOBALS['bot_meta'][869340][ Bot::FACTS_META ]['title']     = "NEW YEAR'S RAVE 2027 | SHADOWBEATS";
			$GLOBALS['bot_meta'][869340][ Bot::FACTS_META ]['performer'] = 'Shadowbeats';
			$GLOBALS['bot_meta'][869340][ Bot::FACTS_META ]['venue']     = 'Pauhaus';
			$GLOBALS['bot_meta'][869340][ Bot::FACTS_META ]['city']      = 'Los Angeles';
			$GLOBALS['bot_meta'][869340][ Bot::FACTS_META ]['state']     = 'CA';
			// The published Dice import on the other term, same day.
			$GLOBALS['bot_posts'][867815] = (object) array(
				'ID'          => 867815,
				'post_type'   => 'data_machine_events',
				'post_status' => 'publish',
				'post_title'  => "New Year's Rave 2027 | Shadowbeats",
			);
			$GLOBALS['bot_terms'][867815] = array( 140499 );
			$GLOBALS['bot_dates'][867815] = $this->date . ' 21:00:00';
		}

		public function test_colocated_same_day_event_on_another_venue_term_is_listed_and_blocks_approval(): void {
			$this->pauhaus();
			$facts = Bot::facts( 869340 );
			$this->assertSame( array( 140499 ), Bot::colocatedVenueIds( 140650, $GLOBALS['bot_venues'][140650] ) );
			$this->assertCount( 1, $facts['colocated'] );
			$this->assertSame( 867815, $facts['colocated'][0]['post_id'] );
			$this->assertSame( 140499, $facts['colocated'][0]['venue_term_id'] );
			$query = $GLOBALS['bot_event_queries'][0];
			$this->assertSame( $this->date, $query['date_match'] );
			$this->assertSame( array( 'publish', 'pending' ), $query['status'] );
			$this->assertSame( array( 869340 ), $query['exclude'] );

			$message = Bot::buildWorkflow( $facts )['steps'][0]['user_message'];
			$this->assertStringContainsString( 'Same-day events at co-located venue terms', $message );
			$this->assertStringContainsString( "post 867815 \"New Year's Rave 2027 | Shadowbeats\" at PAUHAUS (term_id 140499), start " . $this->date . ' 21:00:00, status publish', $message );
			$this->assertStringContainsString( 'co-located venue term', Bot::POLICY );

			$result = $this->decide( 869340, 'approve', $this->checks() );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'events_bot_colocated_duplicate', $result->get_error_code() );
			$this->assertStringContainsString( 'post 867815', $result->get_error_message() );
			$this->assertSame( array(), $this->resolutions );
			$this->assertSame( 'escalate', $GLOBALS['bot_meta'][869340][ Bot::REVIEW_META ]['decision'] );
		}

		public function test_colocated_venue_matches_by_address_without_coordinates(): void {
			$this->pauhaus();
			unset( $GLOBALS['bot_venues'][140650]['coordinates'], $GLOBALS['bot_venues'][140499]['coordinates'] );
			$this->assertSame( array( 140499 ), Bot::colocatedVenueIds( 140650, $GLOBALS['bot_venues'][140650] ) );
			$this->assertSame( array(), $GLOBALS['bot_geo_calls'] );
		}

		public function test_colocated_event_with_different_headliner_is_listed_but_does_not_block(): void {
			$this->pauhaus();
			$GLOBALS['bot_posts'][867815]->post_title = 'Matinee Jazz Brunch';
			$facts                                    = Bot::facts( 869340 );
			$this->assertCount( 1, $facts['colocated'] );
			$this->assertSame( array(), Bot::colocatedDuplicates( $facts ) );
			$this->assertTrue( $this->decide( 869340, 'approve', $this->checks() )['success'] );
		}

		public function test_no_colocated_events_is_stated_in_message(): void {
			$message = Bot::buildWorkflow( Bot::facts( 1 ) )['steps'][0]['user_message'];
			$this->assertStringContainsString( 'co-located venue terms (same address or coordinates, different term): none found.', $message );
		}

		public function test_refused_resolution_is_recorded_as_escalation(): void {
			$bot    = $this->bot( fn() => new WP_Error( 'missing_resolver_evidence', 'Resolver grant requires checks.' ) );
			$result = $bot->decide(
				array(
					'post_id'   => 1,
					'decision'  => 'approve',
					'rationale' => 'All good.',
					'checks'    => $this->checks(),
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result );
			$review = $GLOBALS['bot_meta'][1][ Bot::REVIEW_META ];
			$this->assertSame( 'escalate', $review['decision'] );
			$this->assertSame( 'fail', $review['checks']['events_bot_decision']['status'] );
		}

		public function test_resolver_permission_refusal_is_recorded_as_configuration_error(): void {
			$bot    = $this->bot(
				fn() => array(
					'success' => false,
					'error'   => 'You do not have permission to resolve this pending action.',
				)
			);
			$result = $bot->decide(
				array(
					'post_id'   => 1,
					'decision'  => 'approve',
					'rationale' => 'All good.',
					'checks'    => $this->checks(),
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'events_bot_resolver_not_granted', $result->get_error_code() );
			$review = $GLOBALS['bot_meta'][1][ Bot::REVIEW_META ];
			$this->assertSame( 'escalate', $review['decision'] );
			$this->assertStringContainsString( 'Configuration error', $review['checks']['events_bot_decision']['detail'] );
			$this->assertStringContainsString( 'agent:6', $review['checks']['events_bot_decision']['detail'] );
			$this->assertStringNotContainsString( 'Resolution was refused', $review['rationale'] );
		}

		public function test_escalation_sends_reviewer_email_with_agent_notes(): void {
			$this->decide( 1, 'escalate', $this->checks( 'pass', array(
				'source_city' => array(
					'status' => 'fail',
					'detail' => 'Page says Baltimore.',
				),
			) ), 'Venue looks wrong.' );
			$this->assertTrue( $this->bot()->escalateIfUnresolved( 1, 'completed' ) );
			$this->assertCount( 1, $this->notified );
			$this->assertSame( 'Venue looks wrong.', $this->notified[0][1]['rationale'] );
			$this->assertSame( 'fail', $this->notified[0][1]['checks']['source_city']['status'] );
		}

		public function test_failed_or_silent_job_sends_reviewer_email(): void {
			$this->assertTrue( $this->bot()->escalateIfUnresolved( 1, 'failed' ) );
			$this->assertStringContainsString( 'failed', $this->notified[0][1]['rationale'] );
			$this->assertSame( 'fail', $this->notified[0][1]['checks']['events_bot_job']['status'] );

			// Approved by the bot but still pending (apply failed): still escalates.
			$GLOBALS['bot_meta'][1][ Bot::REVIEW_META ] = array(
				'decision'  => 'approve',
				'rationale' => 'Looked fine.',
				'checks'    => $this->checks(),
			);
			$this->assertTrue( $this->bot()->escalateIfUnresolved( 1, 'completed' ) );
			$this->assertSame( 'escalate', $this->notified[1][1]['decision'] );

			// Resolved (published or trashed): no email.
			$GLOBALS['bot_posts'][1]->post_status = 'publish';
			$this->assertFalse( $this->bot()->escalateIfUnresolved( 1, 'completed' ) );
			$this->assertCount( 2, $this->notified );
		}

		public function test_job_complete_hook_only_handles_review_jobs(): void {
			$GLOBALS['bot_jobs'][5] = array(
				'source'      => 'event_submission',
				'engine_data' => array( 'events_bot_review' => array( 'post_id' => 1 ) ),
			);
			Bot::onJobComplete( 5, 'failed' );
			$this->assertSame( array(), $GLOBALS['bot_email_checks'] );

			// A failed review job reaches the reviewer email (notifyReviewer checks the recipient first).
			$GLOBALS['bot_jobs'][6] = array(
				'source'      => Bot::JOB_SOURCE,
				'engine_data' => array( 'events_bot_review' => array( 'post_id' => 1 ) ),
			);
			Bot::onJobComplete( 6, 'failed' );
			$this->assertSame( array( 'admin@example.test' ), $GLOBALS['bot_email_checks'] );
			$this->assertCount( 1, $GLOBALS['bot_telemetry'] );
			$data = $GLOBALS['bot_telemetry'][0]['event_data'];
			$this->assertSame( 'events_bot_job_no_verdict', $data['refusal_code'] );
			$this->assertSame( 'escalate', $data['decision'] );
			$this->assertSame( 6, $data['review_job_id'] );
		}

		public function test_digest_decisions_come_from_pending_action_records(): void {
			$GLOBALS['bot_meta'][1][ Bot::REVIEW_META ] = array( 'rationale' => 'Corroborated.' );
			$GLOBALS['bot_store_rows']                  = array(
				array(
					'kind'        => Approval::KIND,
					'resolver'    => 'system_task:6',
					'status'      => 'accepted',
					'resolved_at' => time() - 60,
					'apply_input' => array( 'post_id' => 1 ),
				),
				array(
					'kind'        => Approval::KIND,
					'resolver'    => 'system_task:6',
					'status'      => 'rejected',
					'resolved_at' => time() - 200000,
					'apply_input' => array( 'post_id' => 2 ),
				),
			);
			$decisions                                  = Bot::recentBotDecisions( time() - 86400 );
			$this->assertCount( 1, $decisions );
			$this->assertSame( 1, $decisions[0]['post_id'] );
			$this->assertSame( 'approve', $decisions[0]['decision'] );
			$this->assertSame( 'Corroborated.', $decisions[0]['rationale'] );
			$this->assertSame( array( 'system_task:6', 'agent:6' ), array_column( $GLOBALS['bot_store_filters'], 'resolver' ) );
		}

		public function test_decision_ability_is_limited_to_the_bot_agent(): void {
			$this->assertFalse( Bot::canDecide() );
			$GLOBALS['bot_acting_agent'] = 6;
			$this->assertTrue( Bot::canDecide() );
			$GLOBALS['bot_acting_agent'] = 7;
			$this->assertFalse( Bot::canDecide() );
		}

		public function test_no_grant_without_configured_bot(): void {
			$GLOBALS['bot_filters']['extrachill_events_bot_agent'] = array( 'agent_id' => 0 );
			Bot::resetAgent();
			$this->assertSame( array(), Bot::resolverGrants() );
			$this->assertFalse( Bot::isBotResolver( 'system_task:0' ) );
			$GLOBALS['bot_options'][ Bot::AGENT_OPTION ] = 'custom-bot';
			$this->assertSame( 'custom-bot', Bot::agentSlug() );
		}

		private function correct( string $field, string $value, string $evidence = 'Official listing: Cathedral Street Hall, Baltimore, MD.' ) {
			return Correction::apply( compact( 'field', 'value', 'evidence' ) + array( 'post_id' => 1 ) );
		}

		public function test_venue_corrections_are_applied_before_approval_and_audited(): void {
			$GLOBALS['bot_acting_agent']                            = 6;
			$GLOBALS['bot_venues'][10]['city']                      = '811 Cathedral St';
			$GLOBALS['bot_venues'][10]['state']                     = '';
			$GLOBALS['bot_meta'][1][ Bot::FACTS_META ]['city']       = '811 Cathedral St';
			foreach ( array( 'venue_city' => 'Baltimore', 'venue_state' => 'MD', 'venue_address' => '815 Cathedral St' ) as $field => $value ) {
				$this->assertSame( array( $field ), $this->correct( $field, $value, '815 Cathedral St, Baltimore, MD' )['corrected_fields'] );
			}
			$this->assertSame( '815 Cathedral St', Bot::facts( 1 )['venue_address'] );
			$this->assertSame( 'MD', Bot::facts( 1 )['venue_state'] );
			$this->assertTrue( $this->decide( 1, 'approve', $this->checks() )['success'] );
			$corrections = get_post_meta( 1, Bot::REVIEW_META, true )['corrections'];
			$this->assertSame( array( 'venue_city', 'venue_state', 'venue_address' ), array_column( $corrections, 'field' ) );
			$this->assertSame( '811 Cathedral St', $corrections[0]['old_value'] );
			$this->assertSame( 'Baltimore', $corrections[0]['new_value'] );
			$this->assertSame( '815 Cathedral St, Baltimore, MD', $corrections[0]['evidence'] );
			$this->assertGreaterThan( 0, $corrections[0]['time'] );
		}

		public function test_ticket_and_organizer_corrections_update_the_canonical_block(): void {
			$GLOBALS['bot_manager'] = true;
			$post = get_post( 1 );
			$post->post_content = serialize_blocks(
				array( array( 'blockName' => 'data-machine-events/event-details', 'attrs' => array( 'performer' => 'Ernest Aines', 'ticketUrl' => 'https://example.test/old' ) ) )
			);
			$GLOBALS['bot_artists'][1] = array( (object) array( 'term_id' => 9, 'name' => 'Ernest Aines' ), (object) array( 'term_id' => 7, 'name' => 'Other Act' ) );
			$this->assertSame( 'events_bot_performer_not_organizer', $this->correct( 'performer', 'Other Act' )->get_error_code() );
			$ticket = 'https://example.test/tickets?ref=S%26B';
			$this->assertSame( array( 'ticket_url' ), $this->correct( 'ticket_url', $ticket, $ticket )['corrected_fields'] );
			$this->assertSame( array( 'performer', 'artist_terms', 'organizer' ), $this->correct( 'performer', 'Ernest Aines', 'Presented by Ernest Aines' )['corrected_fields'] );
			$attrs = parse_blocks( $post->post_content )[0]['attrs'];
			$this->assertSame( $ticket, $attrs['ticketUrl'] );
			$this->assertSame( '', $attrs['performer'] );
			$this->assertSame( 'Ernest Aines', $attrs['organizer'] );
			$this->assertSame( array( 7 ), array_column( $GLOBALS['bot_artists'][1], 'term_id' ) );
			$this->assertSame( 'events_bot_presenter_uncorroborated', $this->decide( 1, 'approve', $this->checks() )->get_error_code() );
		}

		public function test_correction_permissions_and_bounds(): void {
			$this->assertSame( 'events_bot_correction_forbidden', $this->correct( 'venue_city', 'Baltimore' )->get_error_code() );
			$GLOBALS['bot_acting_agent'] = 6;
			$this->assertSame( 'events_bot_invalid_correction_field', $this->correct( 'title', 'New title' )->get_error_code() );
			$this->assertSame( 'events_bot_missing_correction_evidence', $this->correct( 'venue_city', 'Baltimore', '' )->get_error_code() );
			$this->assertSame( 'events_bot_invalid_ticket_url', $this->correct( 'ticket_url', 'javascript:alert(1)' )->get_error_code() );
			get_post( 1 )->post_status = 'publish';
			$this->assertSame( 'events_bot_not_pending', $this->correct( 'venue_city', 'Baltimore' )->get_error_code() );
			$this->assertSame( array(), Correction::history( 1 ) );
		}

		public function test_shared_venue_is_not_changed_and_requires_escalation(): void {
			$GLOBALS['bot_acting_agent'] = 6;
			$this->submission( 2, 10, $this->date );
			$this->assertSame( 'events_bot_shared_venue', $this->correct( 'venue_city', 'Annapolis' )->get_error_code() );
			$this->assertSame( 'Baltimore', $GLOBALS['bot_venues'][10]['city'] );
			$this->assertSame( 'events_bot_correction_requires_escalation', $this->decide( 1, 'approve', $this->checks() )->get_error_code() );
			$this->assertSame( 'escalate', get_post_meta( 1, Bot::REVIEW_META, true )['decision'] );
			$this->assertSame( array(), $this->resolutions );
		}

		private function repeatHistory( int $approvals ): void {
			for ( $id = 2; $id <= $approvals + 1; ++$id ) {
				$this->submission( $id, 20, $this->date );
				get_post( $id )->post_status = 'publish';
			}
		}

		private function unreadableChecks(): array {
			return $this->checks( 'pass', array( 'source_date' => array( 'status' => 'unknown', 'reason' => 'source_unreadable', 'detail' => 'Ticket page denied access; no readable alternate listing.' ) ) );
		}

		public function test_repeat_trust_is_off_by_default(): void {
			$this->repeatHistory( 3 );
			$this->assertSame( 'events_bot_checks_incomplete', $this->decide( 1, 'approve', $this->unreadableChecks() )->get_error_code() );
		}

		public function test_repeat_trust_requires_enough_approved_submissions_from_the_same_email(): void {
			$GLOBALS['bot_site_options'][ Trust::REPEAT_OPTION ] = array( 'enabled' => true, 'minimum_approvals' => 4 );
			$this->repeatHistory( 6 );
			$GLOBALS['bot_meta'][5]['_datamachine_submitter_email'] = 'other@example.test';
			$GLOBALS['bot_meta'][6]['_datamachine_event_source'] = 'venue_import';
			get_post( 7 )->post_status = 'pending';
			$this->assertSame( 'events_bot_checks_incomplete', $this->decide( 1, 'approve', $this->unreadableChecks() )->get_error_code() );
		}

		public function test_repeat_trust_refuses_a_submitter_with_prior_rejection(): void {
			$GLOBALS['bot_site_options'][ Trust::REPEAT_OPTION ] = array( 'enabled' => true );
			$this->repeatHistory( 4 );
			get_post( 5 )->post_status = 'trash';
			$this->assertSame( 'events_bot_checks_incomplete', $this->decide( 1, 'approve', $this->unreadableChecks() )->get_error_code() );
			Trust::recordRejection( 5 );
			unset( $GLOBALS['bot_posts'][5], $GLOBALS['bot_meta'][5] );
			$this->assertSame( 'events_bot_checks_incomplete', $this->decide( 1, 'approve', $this->unreadableChecks() )->get_error_code() );
		}

		public function test_eligible_repeat_submitter_can_only_waive_unreadable_source_checks(): void {
			$GLOBALS['bot_site_options'][ Trust::REPEAT_OPTION ] = array( 'enabled' => true );
			$this->repeatHistory( 3 );
			$checks = $this->unreadableChecks();
			foreach ( array( 'source_city' => array( 'status' => 'fail' ), 'source_artist' => array( 'status' => 'unknown' ), 'not_duplicate' => $checks['source_date'] ) as $name => $check ) {
				$this->assertSame( 'events_bot_checks_incomplete', $this->decide( 1, 'approve', array_merge( $checks, array( $name => $check ) ) )->get_error_code() );
			}
			$this->assertTrue( $this->decide( 1, 'approve', $checks )['success'] );
		}

		public function test_non_pending_posts_are_left_alone(): void {
			$GLOBALS['bot_posts'][1]->post_status = 'publish';
			$this->assertSame( 'events_bot_not_pending', $this->decide( 1, 'approve', $this->checks() )->get_error_code() );
			$this->assertSame( array(), $this->resolutions );
		}
	}
}
