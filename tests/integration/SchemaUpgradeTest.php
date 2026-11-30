<?php declare(strict_types = 1);

namespace Crontrol\Tests;

use Crontrol\Pro\EventMetricModel;
use Crontrol\Pro\EventRunModel;

/**
 * A schema change that fails must not be recorded as done.
 *
 * @group ms-excluded
 */
final class SchemaUpgradeTest extends Test {
	#[\Override]
	public function set_up() {
		parent::set_up();

		// Work on the real table, not a temporary copy, so SHOW TABLES and ALTER behave as on a site.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	#[\Override]
	public function tear_down() {
		remove_all_filters( 'dbdelta_queries' );
		delete_site_transient( 'crontrol_event_logs_retry' );
		delete_site_option( 'crontrol_event_logs_version' );
		delete_site_transient( 'crontrol_event_metrics_retry' );
		delete_site_option( 'crontrol_event_metrics_version' );
		EventRunModel::init_db();
		EventMetricModel::init_db();

		parent::tear_down();
	}

	public function testAFailedAlterIsRetriedNotRecorded(): void {
		global $wpdb;

		EventRunModel::init_db();
		self::assertTrue( EventRunModel::columns_exist() );

		// Make the table look like an older version that lacks a column, and make the upgrade fail.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', EventRunModel::get_table(), 'mail_failed' ) );
		update_site_option( 'crontrol_event_logs_version', 11 );
		delete_site_transient( 'crontrol_event_logs_retry' );
		add_filter( 'dbdelta_queries', '__return_empty_array' );

		self::assertFalse( EventRunModel::init_db() );
		self::assertSame( 11, (int) get_site_option( 'crontrol_event_logs_version' ) );
		self::assertFalse( EventRunModel::is_ready() );

		// Once the upgrade can run, it completes.
		remove_filter( 'dbdelta_queries', '__return_empty_array' );
		delete_site_transient( 'crontrol_event_logs_retry' );

		self::assertTrue( EventRunModel::init_db() );
		self::assertTrue( EventRunModel::columns_exist() );
		self::assertTrue( EventRunModel::is_ready() );
	}

	/**
	 * MyISAM and Aria tables allow index keys of 1,000 bytes, and some hosts use them by default (#292).
	 *
	 * @return array<string,array{class-string<EventRunModel|EventMetricModel>}>
	 */
	public static function dataModels(): array {
		return array(
			'event logs' => array( EventRunModel::class ),
			'event metrics' => array( EventMetricModel::class ),
		);
	}

	/**
	 * @dataProvider dataModels
	 * @param class-string<EventRunModel|EventMetricModel> $model
	 */
	public function testTheTableCanBeCreatedOnMyIsam( string $model ): void {
		global $wpdb;

		$model::drop_table();

		$suppress = $wpdb->suppress_errors();
		$created = $wpdb->query( $model::get_db_delta() . ' ENGINE=MyISAM' );
		$error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		self::assertNotFalse( $created, $error );
		self::assertTrue( $model::table_exists() );
		self::assertTrue( $model::columns_exist() );

		$model::drop_table();
	}

	public function testAWaitFromAnOlderVersionDoesNotBlockTheUpgrade(): void {
		// A site where 2.0.0 failed to create the table: no version stored, and a retry wait set by the old code.
		EventRunModel::drop_table();
		set_site_transient( 'crontrol_event_logs_retry', 1, HOUR_IN_SECONDS );

		self::assertTrue( EventRunModel::init_db() );
		self::assertTrue( EventRunModel::table_exists() );
		self::assertTrue( EventRunModel::is_ready() );
	}
}
