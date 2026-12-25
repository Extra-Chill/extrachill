<?php
/**
 * The weekly qualify digest as a Data Machine system task.
 *
 * QualifyDigestAbilityTest covers the digest's content.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Engine\Tasks\TaskScheduler;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Steps\QualifyDigest\QualifyDigestSystemTask;
use ExtraChillEvents\Tests\Support\DigestFixtures;
use ExtraChillEvents\Tests\Support\QualifyFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/DigestFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/QualifyFixtures.php';

/** Schedules and runs the digest task with nobody logged in, as the weekly schedule does. */
class QualifyDigestSystemTaskTest extends \WP_UnitTestCase {

	use DigestFixtures {
		DigestFixtures::wpSetUpBeforeClass as private install_digest_tables;
	}
	use QualifyFixtures {
		QualifyFixtures::wpSetUpBeforeClass as private install_verdicts_table;
	}

	public static function wpSetUpBeforeClass(): void {
		self::install_digest_tables();
		self::install_verdicts_table();
	}

	public function test_task_type_slug(): void {
		$this->assertSame( 'extrachill_qualify_digest', ( new QualifyDigestSystemTask() )->getTaskType() );
		$this->assertSame( 'extrachill_qualify_digest', QualifyDigestSystemTask::TASK_TYPE );
	}

	public function test_task_meta_exposes_setting_key_and_default_enabled(): void {
		$meta = QualifyDigestSystemTask::getTaskMeta();

		$this->assertArrayHasKey( 'label', $meta );
		$this->assertArrayHasKey( 'description', $meta );
		$this->assertSame( 'dme_qualify_digest_enabled', $meta['setting_key'] );
		$this->assertTrue( $meta['default_enabled'] );
		$this->assertTrue( $meta['supports_run'] );
	}

	/**
	 * The weekly schedule is site-scoped, so Data Machine fires it with an
	 * empty context; without the opt-out TaskScheduler rejects every tick
	 * with task_scheduler_agent_context_required (#904).
	 */
	public function test_site_scoped_schedule_does_not_require_agent_context(): void {
		$this->assertFalse( ( new QualifyDigestSystemTask() )->requiresAgentContext() );

		$job_id = TaskScheduler::schedule( QualifyDigestSystemTask::TASK_TYPE, array() );

		$this->assertNull( TaskScheduler::getLastScheduleError() );
		$this->assertIsInt( $job_id );
		$this->assertSame( $job_id, (int) ( new Jobs() )->get_job( $job_id )['job_id'] );
	}

	/** The principal-less digest must send through the queued (system-issuer) path (#904). */
	public function test_digest_sends_through_queued_email_ability(): void {
		update_site_option( 'dme_qualify_digest_recipient', 'operator@example.test' );
		$this->add_verdict( 'https://venue.example/events', QualifyVerdict::QUALIFIED_STRUCTURED, current_datetime()->modify( '-1 day' )->format( 'Y-m-d H:i:s' ) );
		$sends = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name ) use ( &$sends ): void {
				if ( str_starts_with( $name, 'datamachine/send-email' ) ) {
					$sends[] = $name;
				}
			}
		);

		$job = $this->run_task( new QualifyDigestSystemTask(), array() );

		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( PermissionHelper::is_authenticated_context(), 'System authority must not outlive the run.' );
		$this->assertSame( 'completed', $job['status'] );
		$this->assertTrue( $job['engine_data']['sent'] );
		$this->assertSame( 1, $job['engine_data']['counts']['new_qualified_total'] );
		$this->assertSame( array( 'datamachine/send-email-queued' ), $sends );

		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertSame( array( 'operator@example.test' ), (array) $mail[0]['to'] );
		$this->assertStringStartsWith( 'Event Calendar Qualify Digest', $mail[0]['subject'] );
	}
}
