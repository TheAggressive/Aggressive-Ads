<?php
/**
 * Removes this plugin's schema, roles, cron and options from the current site.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Event_Repository;
use Aggressive\Ads\Repository\Org_Access_Repository;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Repository\Report_Bucket_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Repository\Conversion_Credential_Repository;
use Aggressive\Ads\Repository\Conversion_Definition_Repository;
use Aggressive\Ads\Repository\Conversion_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Asset_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Creative_Decision_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Storage\Private_Storage;
use Aggressive\Ads\Workflow\Campaign_Clock;
use Aggressive\Ads\Workflow\Audit_Retention;
use Aggressive\Ads\Workflow\Creative_Retention;
use Aggressive\Ads\Workflow\Ending_Soon_Notifier;
use Aggressive\Ads\Workflow\Event_Retention;
use Aggressive\Ads\Workflow\Forecast_Scheduler;
use Aggressive\Ads\Workflow\Rollup_Reconciler;

/**
 * The current-site half of uninstall.php.
 *
 * Post deletion stays in uninstall.php: get_posts() is forbidden outside
 * inc/Repository/, and the root uninstall file is the documented exception
 * for a one-shot content wipe. This class drops tables, roles, cron and
 * options — the work site deletion also needs, because core's
 * wp_uninitialize_site() does not drop plugin tables.
 */
final class Uninstaller {

	/**
	 * Removes the private creative directory and everything under it.
	 *
	 * Lives here rather than in uninstall.php because that file executes an
	 * uninstall the moment it is required, so nothing in it can be reached by a
	 * test without destroying the site running the test. This deletes an
	 * advertiser's only remaining copy of unapproved artwork; it is the last
	 * code in the plugin that should be taken on trust.
	 *
	 * Tied to the same opt-in as the content deletion beside it, not run
	 * unconditionally. The creative posts and the bytes they point at are one
	 * record: deleting the files while preserving the posts leaves a campaign
	 * history whose creatives cannot be opened, which is worse than leaving
	 * both.
	 *
	 * @return int Files deleted.
	 */
	public static function delete_private_files(): int {
		$uploads = wp_upload_dir();
		$base    = isset( $uploads['basedir'] ) && is_string( $uploads['basedir'] ) ? $uploads['basedir'] : '';

		if ( '' === $base ) {
			return 0;
		}

		global $wp_filesystem;

		if ( ! $wp_filesystem instanceof \WP_Filesystem_Base ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';

			WP_Filesystem();
		}

		$root  = rtrim( $base, '/\\' ) . '/' . Private_Storage::DIRECTORY;
		$names = is_dir( $root ) ? scandir( $root ) : false;

		if ( false === $names ) {
			return 0;
		}

		$deleted = 0;

		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			$path = $root . '/' . $name;

			if ( is_file( $path ) ) {
				wp_delete_file( $path );
				++$deleted;
			}
		}

		// Left in place when anything unexpected remains: a stray directory is
		// somebody else's, and this is not the code to decide otherwise.
		if ( $wp_filesystem instanceof \WP_Filesystem_Base ) {
			$wp_filesystem->rmdir( $root );
		}

		return $deleted;
	}

	/**
	 * Whether the current site opted to delete campaign content.
	 *
	 * Read before run_for_current_site() deletes the option that holds the
	 * answer.
	 */
	public static function should_delete_content(): bool {
		return (bool) get_option( Installer::OPTION_DELETE_DATA, false );
	}

	/**
	 * Stop report polling on deactivation while preserving saved preferences.
	 *
	 * @param bool $network_wide Whether WordPress is deactivating the network plugin.
	 */
	public static function unschedule_reports( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( self::site_ids() as $blog_id ) {
				self::on_site( $blog_id, static fn () => \Aggressive\Ads\Workflow\Scheduled_Reports::unschedule() );
			}
			return;
		}
		\Aggressive\Ads\Workflow\Scheduled_Reports::unschedule();
	}

	/**
	 * Every hook this plugin has ever put on the schedule.
	 *
	 * @return list<string>
	 */
	public static function cron_hooks(): array {
		return array(
			Campaign_Clock::HOOK,
			Ending_Soon_Notifier::HOOK,
			Creative_Retention::HOOK,
			Audit_Retention::HOOK,
			Event_Retention::HOOK,
			Rollup_Reconciler::HOOK,
			Forecast_Scheduler::HOOK,
			\Aggressive\Ads\Workflow\Scheduled_Reports::HOOK,
			\Aggressive\Ads\Workflow\Invoices::HOOK,
			\Aggressive\Ads\Workflow\Stripe_Events::HOOK,
			\Aggressive\Ads\Workflow\Stripe_Events::RECONCILE_HOOK,
			\Aggressive\Ads\Workflow\Package_Change_Billing::HOOK,
			\Aggressive\Ads\Workflow\Shortfall_Detector::HOOK,
			\Aggressive\Ads\Notification\Creative_Mailer::RETRY_HOOK,
			\Aggressive\Ads\Notification\Ending_Soon_Mailer::RETRY_HOOK,
			\Aggressive\Ads\Notification\Message_Mailer::RETRY_HOOK,
			\Aggressive\Ads\Notification\Notification_Service::RETRY_HOOK,
			\Aggressive\Ads\Notification\Notification_Service::ADVERTISER_RETRY_HOOK,
			\Aggressive\Ads\Notification\Request_Mailer::RETRY_HOOK,
			// Legacy: the service that owned it is gone, and a site that ran an
			// older version still has it scheduled.
			'aggr_verify_private_storage',
		);
	}

	/**
	 * Takes every one of those off the current site's schedule.
	 *
	 * By hook, not by event: a retry carries arguments, and
	 * wp_clear_scheduled_hook() only finds an event whose arguments it is given.
	 */
	public static function clear_schedule(): void {
		foreach ( self::cron_hooks() as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Deletes what the plugin stored against WordPress accounts.
	 *
	 * Not part of run_for_current_site(): accounts belong to the network, so
	 * deleting one site must leave the records its other sites still use.
	 */
	public static function delete_user_records(): void {
		( new User_Repository() )->delete_all_records();
	}

	/**
	 * Drops plugin tables, roles, cron and options on the current blog.
	 *
	 * Does not delete posts. WordPress drops wp_{n}_posts on site deletion;
	 * uninstall.php deletes posts only when the site owner opted in.
	 */
	public static function run_for_current_site(): void {
		( new Roles() )->remove();

		( new Audit_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Ledger_Repository() )->drop_tables();
		( new \Aggressive\Ads\Repository\Commercial_Account_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Order_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Invoice_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Money_Movement_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Provider_Event_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Commercial_Eligibility_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Campaign_Message_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Renewal_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Shortfall_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Proposal_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Sales_Opportunity_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Campaign_Code_Repository() )->drop_table();
		( new Org_Access_Repository() )->drop_table();
		( new Event_Repository() )->drop_table();
		( new Rollup_Repository() )->drop_table();
		( new Report_Bucket_Repository() )->drop_table();
		( new \Aggressive\Ads\Repository\Report_Subscription_Repository() )->drop_table();
		( new Decision_Rollup_Repository() )->drop_table();
		( new Forecast_Repository() )->drop_table();
		( new Reservation_Repository() )->drop_table();
		( new Conversion_Repository() )->drop_table();
		( new Conversion_Definition_Repository() )->drop_table();
		( new Conversion_Credential_Repository() )->drop_table();
		( new Line_Item_Repository( new Campaign_Repository() ) )->drop_table();
		( new Creative_Assignment_Repository() )->drop_table();
		( new Creative_Asset_Repository() )->drop_table();
		( new Creative_Decision_Repository() )->drop_table();

		self::clear_schedule();

		// Legacy: the service that wrote it is gone, and a site that ran an older
		// version still has it.
		delete_option( 'aggr_private_storage_status' );

		foreach ( Installer::options() as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Walks every site and runs the current-site cleanup on each, then deletes
	 * the account records the sites shared.
	 *
	 * Only the network Plugins screen should call this. A per-site uninstall
	 * that walked the network would wipe tenants still using the plugin.
	 *
	 * @param callable(bool): void|null $after_schema Called on each site after
	 *                                                schema removal, with the
	 *                                                pre-read delete-content flag.
	 */
	public static function run_network( ?callable $after_schema = null ): void {
		foreach ( self::site_ids() as $blog_id ) {
			self::on_site(
				$blog_id,
				static function () use ( $after_schema ): void {
					$delete = self::should_delete_content();
					self::run_for_current_site();

					if ( null !== $after_schema ) {
						$after_schema( $delete );
					}
				}
			);
		}

		self::delete_user_records();
	}

	/**
	 * Runs a callback against another blog's prefix, then restores.
	 *
	 * Fill, beacon, and the click hop must never call this. Install and
	 * uninstall are the only legitimate switch_to_blog() uses in this plugin.
	 *
	 * @param int      $blog_id  Target site.
	 * @param callable $callback Work that reads $wpdb->prefix.
	 */
	public static function on_site( int $blog_id, callable $callback ): void {
		if ( $blog_id <= 0 ) {
			return;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Site install and uninstall must run against the target prefix. The fill path never switches.
		switch_to_blog( $blog_id );

		try {
			$callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Every site id, including archived, in bounded pages.
	 *
	 * @return array<int, int>
	 */
	private static function site_ids(): array {
		$ids    = array();
		$offset = 0;

		do {
			$page = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'deleted' => 0,
				)
			);

			if ( ! is_array( $page ) || array() === $page ) {
				break;
			}

			$ids     = array_merge( $ids, array_map( 'intval', $page ) );
			$offset += 100;
			$got     = count( $page );
		} while ( 100 === $got );

		return $ids;
	}
}
