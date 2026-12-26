<?php
/**
 * Event ingestion and qualification orchestration.
 *
 * @package ExtraChillEvents\Providers
 */

namespace ExtraChillEvents\Providers;

defined( 'ABSPATH' ) || exit;

/** Registers ingestion hooks and optional Data Machine adapters. */
final class IngestionProvider {

	/**
	 * Whether runtime hooks have been registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/** Register the ingestion feature group once. */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyVerdict.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyVerdictsTable.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyVerdictResolver.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyCohortDeriver.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/FlowOps.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyRecheckHandler.php';
		\ExtraChillEvents\Core\QualifyRecheckHandler::register();

		add_action( 'init', array( self::class, 'register_data_machine_handlers' ), 20 );
		add_filter( 'datamachine_tasks', array( self::class, 'register_tasks' ) );
		add_filter( 'datamachine_recurring_schedules', array( self::class, 'register_recurring_schedules' ) );
	}

	/**
	 * Add Events system tasks when Data Machine's task base class is available.
	 *
	 * @param array $tasks Registered task classes.
	 * @return array
	 */
	public static function register_tasks( array $tasks ): array {
		// Missing when Data Machine, a separate plugin, is inactive.
		if ( ! class_exists( '\\DataMachine\\Engine\\AI\\System\\Tasks\\SystemTask' ) ) {
			return $tasks;
		}

		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/QualifyDigest/QualifyDigestSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/LocalSceneDigest/LocalSceneDigestSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/VenueShowUpdates/VenueShowUpdatesSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/PendingEventSubmissions/PendingEventSubmissionsSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/VenueExpansionRunner.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/VenueExpansion/VenueExpansionSystemTask.php';
		$tasks[ \ExtraChillEvents\Steps\QualifyDigest\QualifyDigestSystemTask::TASK_TYPE ]                     = \ExtraChillEvents\Steps\QualifyDigest\QualifyDigestSystemTask::class;
		$tasks[ \ExtraChillEvents\Steps\LocalSceneDigest\LocalSceneDigestSystemTask::TASK_TYPE ]               = \ExtraChillEvents\Steps\LocalSceneDigest\LocalSceneDigestSystemTask::class;
		$tasks[ \ExtraChillEvents\Steps\VenueShowUpdates\VenueShowUpdatesSystemTask::TASK_TYPE ]               = \ExtraChillEvents\Steps\VenueShowUpdates\VenueShowUpdatesSystemTask::class;
		$tasks[ \ExtraChillEvents\Steps\PendingEventSubmissions\PendingEventSubmissionsSystemTask::TASK_TYPE ] = \ExtraChillEvents\Steps\PendingEventSubmissions\PendingEventSubmissionsSystemTask::class;
		$tasks[ \ExtraChillEvents\Steps\VenueExpansion\VenueExpansionSystemTask::TASK_TYPE ]                   = \ExtraChillEvents\Steps\VenueExpansion\VenueExpansionSystemTask::class;
		return $tasks;
	}

	/**
	 * Add the existing weekly Events schedules.
	 *
	 * @param array $schedules Registered recurring schedules.
	 * @return array
	 */
	public static function register_recurring_schedules( array $schedules ): array {
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/QualifyDigest/QualifyDigestSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/LocalSceneDigest/LocalSceneDigestSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/VenueShowUpdates/VenueShowUpdatesSystemTask.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Steps/PendingEventSubmissions/PendingEventSubmissionsSystemTask.php';
		// Fixed wall-clock slots are cron expressions (evaluated in UTC by Action
		// Scheduler). A named interval would anchor to whenever the schedule was
		// enabled; see Extra-Chill/data-machine#3618.
		$schedules['extrachill_local_scene_digest']        = apply_filters(
			'extrachill_local_scene_digest_schedule',
			array(
				'task_type'       => \ExtraChillEvents\Steps\LocalSceneDigest\LocalSceneDigestSystemTask::TASK_TYPE,
				'interval'        => '0 15 * * 4',
				'enabled_setting' => 'extrachill_local_scene_digest_enabled',
				'default_enabled' => false,
				'label'           => 'Weekly Local Scene Digest — Thursdays 15:00 UTC',
				'task_params'     => array(
					'days'    => 7,
					'limit'   => 8,
					'dry_run' => false,
				),
			)
		);
		$schedules['extrachill_venue_show_updates']        = apply_filters(
			'extrachill_venue_show_updates_schedule',
			array(
				'task_type'       => \ExtraChillEvents\Steps\VenueShowUpdates\VenueShowUpdatesSystemTask::TASK_TYPE,
				'interval'        => '0 16 * * 4',
				'enabled_setting' => \ExtraChillEvents\Steps\VenueShowUpdates\VenueShowUpdatesSystemTask::SETTING_KEY,
				'default_enabled' => false,
				'label'           => 'Weekly Venue Show Updates — Thursdays 16:00 UTC',
				'task_params'     => array(
					'days'    => 7,
					'limit'   => 8,
					'dry_run' => false,
				),
			)
		);
		$schedules['extrachill_qualify_digest']            = apply_filters(
			'dme_qualify_digest_schedule',
			array(
				'task_type'       => \ExtraChillEvents\Steps\QualifyDigest\QualifyDigestSystemTask::TASK_TYPE,
				'interval'        => '0 9 * * 1',
				'enabled_setting' => 'dme_qualify_digest_enabled',
				'default_enabled' => true,
				'label'           => 'Weekly — Mondays 09:00 UTC',
				'task_params'     => array(
					'since'   => '1 week ago',
					'format'  => 'html',
					'dry_run' => false,
				),
			)
		);
		$schedules['extrachill_pending_event_submissions'] = apply_filters(
			'extrachill_pending_event_submissions_schedule',
			array(
				'task_type'       => \ExtraChillEvents\Steps\PendingEventSubmissions\PendingEventSubmissionsSystemTask::TASK_TYPE,
				'interval'        => '0 9 * * *',
				'enabled_setting' => 'extrachill_pending_event_submissions_enabled',
				'default_enabled' => true,
				'label'           => 'Daily Pending Event Submission Review Digest — 09:00 UTC',
			)
		);
		return $schedules;
	}

	/** Initialize legacy handler adapters only when their Data Machine base exists. */
	public static function register_data_machine_handlers(): void {
		if ( ! class_exists( 'DataMachine\Core\Steps\Fetch\Handlers\FetchHandler' ) ) {
			return;
		}

		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/handlers/event-roundup/EventRoundupSettings.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/handlers/event-roundup/EventRoundupHandler.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/handlers/event-roundup/RoundupPublishSettings.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/handlers/event-roundup/RoundupPublishHandler.php';

		new \ExtraChillEvents\Handlers\EventRoundup\EventRoundupHandler();
		new \ExtraChillEvents\Handlers\EventRoundup\RoundupPublishHandler();

		if ( file_exists( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/templates/EventRoundupTemplate.php' ) ) {
			require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/templates/EventRoundupTemplate.php';
			add_filter( 'datamachine/image_generation/templates', array( self::class, 'register_image_template' ) );
		}

		if ( file_exists( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/templates/EventPosterTemplate.php' ) ) {
			require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/templates/EventPosterTemplate.php';
			add_filter( 'datamachine/image_generation/templates', array( self::class, 'register_poster_template' ) );
		}
	}

	/**
	 * Add the single-event poster image template.
	 *
	 * @param array $templates Registered image templates.
	 * @return array
	 */
	public static function register_poster_template( array $templates ): array {
		// event_poster composes Data Machine's core poster template.
		if ( ! class_exists( \DataMachine\Abilities\Media\Templates\PosterTemplate::class ) ) {
			return $templates;
		}
		$templates['event_poster'] = \ExtraChillEvents\Templates\EventPosterTemplate::class;
		return $templates;
	}

	/**
	 * Add the event roundup image template.
	 *
	 * @param array $templates Registered image templates.
	 * @return array
	 */
	public static function register_image_template( array $templates ): array {
		$templates['event_roundup'] = \ExtraChillEvents\Templates\EventRoundupTemplate::class;
		return $templates;
	}
}
