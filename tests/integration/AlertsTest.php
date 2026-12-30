<?php declare(strict_types = 1);

namespace Crontrol\Tests;

use Crontrol\Alerts;
use Crontrol\Pro\EventRun;
use Crontrol\Pro\EventRunModel;
use Crontrol\Pro\Log;
use WP_Error;

/**
 * Cron alerts, failed-email capture during logged runs, and the local referral record.
 */
final class AlertsTest extends Test {
	/**
	 * @var list<string>
	 */
	private array $observed = array();

	#[\Override]
	public function set_up() {
		parent::set_up();

		EventRunModel::truncate();
		delete_option( Alerts\SETTINGS_OPTION );
		delete_option( Alerts\STATE_OPTION );
		delete_option( \Crontrol\Promos\REFERRED_OPTION );

		$queue = &Alerts\queue();
		$queue = array();
	}

	#[\Override]
	public function tear_down() {
		foreach ( $this->observed as $hook ) {
			Log::get_instance()->unobserve( $hook );
		}

		remove_all_filters( 'crontrol/should_log' );
		remove_all_filters( 'pre_wp_mail' );
		EventRunModel::truncate();
		delete_option( Alerts\SETTINGS_OPTION );
		delete_option( Alerts\STATE_OPTION );
		wp_clear_scheduled_hook( Alerts\DIGEST_HOOK );

		$queue = &Alerts\queue();
		$queue = array();

		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $settings Alert settings.
	 */
	private function settings( array $settings ): void {
		update_option( Alerts\SETTINGS_OPTION, $settings, false );
	}

	private function failed_run( string $hook ): EventRun {
		$run           = EventRun::start( $hook, '', time(), array() );
		$run->status   = EventRun::STATUS_ERRORED;
		$run->errors[] = array(
			'level'   => 'error',
			'message' => 'Something broke',
		);

		return $run;
	}

	public function testNothingIsQueuedWhileAlertsAreOff(): void {
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_hook' ) );

		self::assertSame( array(), Alerts\queue() );
	}

	public function testCompletedRunsDoNotAlert(): void {
		$this->settings( array( 'enabled' => true ) );

		$run         = EventRun::start( 'crontrol_alert_hook', '', time(), array() );
		$run->status = EventRun::STATUS_COMPLETED;
		Alerts\on_run_finished( $run );

		self::assertSame( array(), Alerts\queue() );
	}

	public function testAHookAlertsAtMostOnceAnHour(): void {
		$this->settings( array( 'enabled' => true ) );

		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_hook' ) );
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_hook' ) );
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_other' ) );

		self::assertCount( 2, Alerts\queue() );
		self::assertSame( array( 'crontrol_alert_hook', 'crontrol_alert_other' ), wp_list_pluck( Alerts\queue(), 'hook' ) );
	}

	public function testTheSiteHasAnHourlyCeiling(): void {
		$this->settings( array( 'enabled' => true ) );

		for ( $i = 0; $i < Alerts\SITE_LIMIT + 5; $i++ ) {
			Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_storm_' . $i ) );
		}

		self::assertCount( Alerts\SITE_LIMIT, Alerts\queue() );
	}

	public function testDigestModeCollectsFailures(): void {
		$this->settings( array( 'enabled' => true, 'mode' => 'digest' ) );

		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_hook' ) );
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_hook' ) );

		self::assertSame( array(), Alerts\queue() );
		self::assertCount( 2, Alerts\get_state()['digest'] );

		add_filter( 'pre_wp_mail', '__return_true' );
		Alerts\send_digest();

		self::assertSame( array(), Alerts\get_state()['digest'] );
		self::assertTrue( Alerts\get_state()['last_result']['sent'] );
	}

	public function testAFailedSendIsRecordedWithItsReason(): void {
		$this->settings( array( 'enabled' => true ) );

		add_filter(
			'pre_wp_mail',
			static function () {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Could not instantiate mail function.' ) );
				return false;
			}
		);

		self::assertFalse( Alerts\send( 'Subject', 'Body', true ) );

		$last = Alerts\get_state()['last_result'];
		self::assertFalse( $last['sent'] );
		self::assertTrue( $last['test'] );
		self::assertSame( 'Could not instantiate mail function.', $last['error'] );
	}

	public function testRecipientsAreValidatedAndCapped(): void {
		$addresses = array( 'not an email' );

		for ( $i = 0; $i < 15; $i++ ) {
			$addresses[] = "person{$i}@example.com";
		}

		$this->settings(
			array(
				'enabled'    => true,
				'recipients' => implode( ', ', $addresses ),
			)
		);

		$recipients = Alerts\get_recipients();
		self::assertCount( 10, $recipients );
		self::assertNotContains( 'not an email', $recipients );
	}

	public function testRecipientsFallBackToTheAdminEmail(): void {
		$this->settings( array( 'enabled' => true ) );

		self::assertSame( array( get_option( 'admin_email' ) ), Alerts\get_recipients() );
	}

	public function testDigestScheduleFollowsTheSettings(): void {
		$this->settings( array( 'enabled' => true, 'mode' => 'digest' ) );
		Alerts\sync_digest_schedule();
		self::assertIsInt( wp_next_scheduled( Alerts\DIGEST_HOOK ) );

		$this->settings( array( 'enabled' => false ) );
		Alerts\sync_digest_schedule();
		self::assertFalse( wp_next_scheduled( Alerts\DIGEST_HOOK ) );
	}

	public function testFailedEmailsAreCountedOnTheRun(): void {
		add_filter( 'crontrol/should_log', '__return_true' );
		Log::get_instance()->observe( 'crontrol_alert_mail_hook' );
		$this->observed[] = 'crontrol_alert_mail_hook';

		add_action(
			'crontrol_alert_mail_hook',
			static function (): void {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) );
			}
		);

		do_action( 'crontrol_alert_mail_hook' );

		$runs = array_values(
			array_filter(
				EventRunModel::query()->per_page( 10 )->get(),
				static fn ( EventRun $run ): bool => 'crontrol_alert_mail_hook' === $run->hook
			)
		);

		self::assertCount( 1, $runs );
		self::assertSame( 1, $runs[0]->mail_failed );
		self::assertTrue( $runs[0]->warning );
		self::assertStringContainsString( 'SMTP connect() failed.', (string) wp_json_encode( $runs[0]->logs ) );

		// Outside a logged run, a failed email isn't counted anywhere.
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Elsewhere' ) );
		self::assertCount( 1, EventRunModel::query()->per_page( 10 )->get() );
	}

	/**
	 * While another request holds the alert lock, a failure must not slip past the throttle.
	 */
	public function testAlertsAreSkippedWhileAnotherRequestHoldsTheLock(): void {
		global $wpdb;

		$this->settings( array( 'enabled' => true ) );

		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = 'crontrol_alerts_' . md5( DB_NAME . '|' . $wpdb->prefix );
		self::assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_locked' ) );
		} finally {
			$other->query( (string) $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		self::assertSame( array(), Alerts\queue() );

		// Once the lock is free, the same failure goes through.
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_locked' ) );
		self::assertCount( 1, Alerts\queue() );
	}

	/**
	 * Some databases don't support GET_LOCK(). Alerts still go out there, with the usual limits.
	 */
	public function testAlertsAreSentWhenTheDatabaseCannotLock(): void {
		$this->settings( array( 'enabled' => true ) );

		$no_lock = static fn ( string $query ): string => false !== strpos( $query, 'GET_LOCK(' ) ? 'SELECT NULL' : $query;
		add_filter( 'query', $no_lock );

		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_no_lock' ) );
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_no_lock' ) );

		remove_filter( 'query', $no_lock );

		self::assertCount( 1, Alerts\queue() );
	}

	/**
	 * A logged event whose HTTP request fails ends in an email, sent on the 'shutdown' action: a
	 * plugin's own shutdown function can call exit, which stops every one registered after it.
	 */
	public function testAFailedHTTPRequestIsEmailedOnTheShutdownAction(): void {
		$this->settings( array( 'enabled' => true ) );
		add_filter( 'crontrol/should_log', '__return_true' );
		Log::get_instance()->observe( 'crontrol_alert_http' );
		$this->observed[] = 'crontrol_alert_http';

		$subjects = array();
		add_filter( 'pre_wp_mail', static function ( $sent, array $mail ) use ( &$subjects ): bool {
			$subjects[] = $mail['subject'];
			return true;
		}, 10, 2 );

		add_action( 'crontrol_alert_http', static function (): void {
			wp_remote_post( 'http://httpbin/status/500' );
		} );

		do_action( 'crontrol_alert_http' );
		self::assertSame( array(), $subjects );

		// Only WP Crontrol's own callbacks, since core's would close PHPUnit's output buffers.
		global $wp_filter;

		foreach ( array_keys( $wp_filter['shutdown']->callbacks ) as $priority ) {
			if ( PHP_INT_MAX !== (int) $priority ) {
				remove_all_actions( 'shutdown', (int) $priority );
			}
		}

		do_action( 'shutdown' );

		self::assertCount( 1, $subjects );
		self::assertStringContainsString( 'crontrol_alert_http', implode( '', $subjects ) );
	}

	/**
	 * If the throttle can't be stored, the alert isn't sent, so repeats can't get through.
	 */
	public function testAFailedStateWriteSendsNothing(): void {
		$this->settings( array( 'enabled' => true ) );

		// Make every write of the alert state fail.
		add_filter( 'pre_update_option_' . Alerts\STATE_OPTION, static fn ( $value, $old ) => $old, 10, 2 );

		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_unsaved' ) );
		Alerts\on_run_finished( $this->failed_run( 'crontrol_alert_unsaved' ) );

		remove_all_filters( 'pre_update_option_' . Alerts\STATE_OPTION );

		self::assertSame( array(), Alerts\queue() );
	}

	/**
	 * A site can filter suggestions out. The screens that mention them must still render.
	 */
	public function testScreensRenderWithNoSuggestedPlugins(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::assertIsInt( $user );
		wp_set_current_user( $user );

		add_filter( 'crontrol/promos/plugins', '__return_empty_array' );
		update_option(
			Alerts\STATE_OPTION,
			array(
				'last_result' => array(
					'time'  => time(),
					'sent'  => false,
					'error' => 'Could not instantiate mail function.',
					'test'  => true,
				),
			),
			false
		);

		ob_start();
		Alerts\admin_alerts_page();
		\Crontrol\Abilities\admin_ai_page();
		$html = (string) ob_get_clean();

		$run              = EventRun::start( 'crontrol_alert_notes', '', time(), array() );
		$run->status      = EventRun::STATUS_ERRORED;
		$run->mail_failed = 1;
		$notes            = new \ReflectionMethod( \Crontrol\Pro\Logs\Table::class, 'run_details_notes' );
		if ( PHP_VERSION_ID < 80100 ) {
			// Only needed before PHP 8.1, and deprecated from PHP 8.5.
			$notes->setAccessible( true );
		}
		$table = new \Crontrol\Pro\Logs\Table();
		$html .= (string) $notes->invoke( $table, $run );

		remove_all_filters( 'crontrol/promos/plugins' );

		self::assertStringContainsString( 'Cron Alerts', $html );
		self::assertStringContainsString( 'Cron AI', $html );
		self::assertStringContainsString( 'failed to send', $html );
		self::assertStringNotContainsString( 'WP Mail SMTP sends it', $html );
	}

	public function testReferralsAreRecordedOnceAndLocally(): void {
		\Crontrol\Promos\record_referral( 'wp-mail-smtp' );
		$first = get_option( \Crontrol\Promos\REFERRED_OPTION );

		\Crontrol\Promos\record_referral( 'wp-mail-smtp' );

		self::assertSame( $first, get_option( \Crontrol\Promos\REFERRED_OPTION ) );
		self::assertIsArray( $first );
		self::assertArrayHasKey( 'wp-mail-smtp', $first );

		$autoload = wp_load_alloptions();
		self::assertArrayNotHasKey( \Crontrol\Promos\REFERRED_OPTION, $autoload );
	}
}
