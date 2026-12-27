<?php
/**
 * First-run installation.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Workflow\Reviewer_Access;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Event_Repository;
use Aggressive\Ads\Repository\Org_Access_Repository;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Repository\Report_Bucket_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Conversion_Credential_Repository;
use Aggressive\Ads\Repository\Conversion_Definition_Repository;
use Aggressive\Ads\Repository\Conversion_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Asset_Repository;
use Aggressive\Ads\Repository\Creative_Decision_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Storage\Creative_Cipher;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Click_Hop;
use Aggressive\Ads\Workflow\Rollup_Reconciler;

/**
 * Brings a site up to the current schema, roles and options.
 *
 * Every step is idempotent, because this runs from more than one place: the
 * activation hook, and the upgrader on any request where a version option is
 * behind. Activation is a hint, not the mechanism — see
 * docs/data-schema.md.
 */
final class Installer {

	public const OPTION_DB_VERSION      = 'aggr_db_version';
	public const OPTION_PLUGIN_VERSION  = 'aggr_plugin_version';
	public const OPTION_ROLES_VERSION   = 'aggr_roles_version';
	public const OPTION_REWRITE_VERSION = 'aggr_rewrite_version';
	public const OPTION_SEED_VERSION    = 'aggr_seed_version';
	public const OPTION_UPGRADE_LOCK    = 'aggr_upgrade_lock';
	public const OPTION_DELETE_DATA     = 'aggr_delete_data_on_uninstall';

	/**
	 * Every option this plugin owns, for uninstall.
	 *
	 * @return array<int, string>
	 */
	public static function options(): array {
		return array(
			self::OPTION_DB_VERSION,
			self::OPTION_PLUGIN_VERSION,
			self::OPTION_ROLES_VERSION,
			self::OPTION_REWRITE_VERSION,
			self::OPTION_SEED_VERSION,
			self::OPTION_UPGRADE_LOCK,
			self::OPTION_DELETE_DATA,
			Reviewer_Access::OPTION,
			'aggr_settings',
			Click_Hop::OPTION_REWRITE,
			Rollup_Reconciler::OPTION,
			Report_Bucket_Repository::OPTION_SINCE,
			\Aggressive\Ads\Repository\Rollup_Repository::OPTION_VIEWABILITY_SINCE,
			Org_Access_Repository::LOOKUP_SALT_OPTION,
			\Aggressive\Ads\Billing\Stripe_Credentials::OPTION,
			\Aggressive\Ads\Workflow\Invoices::SITE_OPTION,
			\Aggressive\Ads\Workflow\Stripe_Events::RECONCILE_CURSOR,
			\Aggressive\Ads\Workflow\Stripe_Events::RECONCILED_OPTION,
			\Aggressive\Ads\Repository\Shortfall_Repository::OPTION_SINCE,
			\Aggressive\Ads\Workflow\Shortfall_Detector::OPTION_CURSOR,
			\Aggressive\Ads\Workflow\Proposal_Conversion::OPTION_CURSOR,
			\Aggressive\Ads\Workflow\Campaign_Bookings::OPTION_CURSOR,
			\Aggressive\Ads\Workflow\Conversion_Metrics::OPTION_REFUSALS,
			\Aggressive\Ads\Repository\Campaign_Lifecycle_Repository::CURSOR_CLOCK,
			\Aggressive\Ads\Repository\Campaign_Lifecycle_Repository::CURSOR_ENDING_SOON,
			\Aggressive\Ads\Repository\Campaign_Lifecycle_Repository::CURSOR_RETENTION,
			// Removed last, and only on a data-deleting uninstall: the private
			// files it decrypts are deleted in the same run, so leaving it
			// behind would keep a secret for bytes that no longer exist.
			Creative_Cipher::KEY_OPTION,
		);
	}

	/**
	 * Stored schema version.
	 *
	 * @return int
	 */
	public static function stored_db_version(): int {
		return self::stored_int( self::OPTION_DB_VERSION );
	}

	/**
	 * Whether the stored schema is older than this build can adopt.
	 *
	 * Such a database is never installed over or migrated: stamping it current
	 * would serve from tables whose data was never converted.
	 */
	public static function predates_baseline(): bool {
		$stored = self::stored_db_version();

		return $stored > 0 && $stored < Schema::BASELINE;
	}

	/**
	 * Whether this site's schema is behind the code and can still be brought
	 * forward: never installed, or an upgrade that has not finished.
	 */
	public static function upgrade_pending(): bool {
		return self::stored_db_version() < Schema::DB_VERSION && ! self::predates_baseline();
	}

	/**
	 * Stored roles-matrix version.
	 *
	 * @return int
	 */
	public static function stored_roles_version(): int {
		return self::stored_int( self::OPTION_ROLES_VERSION );
	}

	/**
	 * Stored plugin version string.
	 *
	 * @return string
	 */
	public static function stored_plugin_version(): string {
		$current = get_option( self::OPTION_PLUGIN_VERSION, null );

		return is_string( $current ) ? $current : '';
	}

	/**
	 * Integer option, or zero when absent.
	 *
	 * @param string $current Current option name.
	 * @return int
	 */
	private static function stored_int( string $current ): int {
		$value = get_option( $current, null );

		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Constructor.
	 *
	 * @param Audit_Repository          $audit_repository Audit persistence.
	 * @param Roles                     $roles            Role installer.
	 * @param Line_Item_Repository|null $line_items Line-item persistence.
	 */
	public function __construct(
		private readonly Audit_Repository $audit_repository,
		private readonly Roles $roles,
		private readonly ?Line_Item_Repository $line_items = null
	) {
	}

	/**
	 * Installs everything a fresh site needs, and repairs an existing one.
	 *
	 * Tables exist before anything writes an audit row, and the version
	 * options are stamped last so a fatal midway leaves them behind — which
	 * makes the next request retry rather than skip.
	 *
	 * @return void
	 */
	public function install(): void {
		if ( self::predates_baseline() ) {
			return;
		}

		$this->audit_repository->install_table();
		$this->install_org_access();
		$this->install_delivery_tables();
		$this->install_conversions();
		( new Report_Bucket_Repository() )->start_history();
		$this->install_line_items();
		$this->install_creative_model();
		( new \Aggressive\Ads\Repository\Ledger_Repository() )->install_tables();
		( new \Aggressive\Ads\Repository\Commercial_Account_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Order_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Invoice_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Money_Movement_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Provider_Event_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Commercial_Eligibility_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Campaign_Message_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Renewal_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Shortfall_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Proposal_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Sales_Opportunity_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Campaign_Code_Repository() )->install_table();

		$this->install_roles();

		// Never lower. The marker records how far the *database* has been taken,
		// and dbDelta drops nothing, so an older build reactivating over a newer
		// schema would stamp a version its own tables contradict — and on the way
		// forward re-run migrations whose backfills would restart from zero.
		update_option( self::OPTION_DB_VERSION, max( self::stored_db_version(), Schema::DB_VERSION ), true );
		update_option( self::OPTION_PLUGIN_VERSION, AGGR_VERSION, true );

		$this->audit_repository->insert(
			new Audit_Event(
				event: 'plugin.installed',
				object_type: 'plugin',
				message: 'Installed or repaired plugin schema, roles and options.',
				context: array(
					'db_version'     => Schema::DB_VERSION,
					'roles_version'  => Roles::VERSION,
					'plugin_version' => AGGR_VERSION,
				)
			)
		);
	}

	/**
	 * Install the organization identity/access registry and backfill identities.
	 *
	 * This is public so the versioned migration can run the exact same
	 * idempotent operation as a fresh installation.
	 *
	 * @return void
	 */
	public function install_org_access(): void {
		( new Org_Access_Repository() )->install_table();
	}

	/**
	 * Installs native fill event and rollup tables.
	 *
	 * Decision counters install here too, so a repair install heals a site the
	 * upgrade missed — the same reason the dropped indexes live in
	 * `install_table()` rather than only in their migration.
	 */
	public function install_delivery_tables(): void {
		( new Event_Repository() )->install_table();
		( new Rollup_Repository() )->install_table();
		( new Report_Bucket_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Report_Subscription_Repository() )->install_table();
		( new Decision_Rollup_Repository() )->install_table();
		( new Forecast_Repository() )->install_table();
		( new Reservation_Repository() )->install_table();
	}

	/** Creates or repairs the attributed-conversion ledger and its definitions. */
	public function install_conversions(): void {
		( new Conversion_Repository() )->install_table();
		( new Conversion_Definition_Repository() )->install_table();
		( new Conversion_Credential_Repository() )->install_table();
	}

	/** Creates or repairs the campaign line-item table. */
	public function install_line_items(): void {
		$this->line_items()->install_table();
	}

	/** Creates or repairs the P2 creative asset and assignment tables. */
	public function install_creative_model(): void {
		( new Creative_Asset_Repository() )->install_table();
		( new Creative_Decision_Repository() )->install_table();
		( new \Aggressive\Ads\Repository\Creative_Assignment_Repository() )->install_table();
	}

	/** Repository supplied by the container, with a standalone-test fallback. */
	private function line_items(): Line_Item_Repository {
		return $this->line_items ?? new Line_Item_Repository( new Campaign_Repository() );
	}

	/**
	 * Applies the role matrix and records the version it came from.
	 *
	 * Split out so the upgrader can re-run roles alone when only the matrix
	 * changed, without touching the schema.
	 *
	 * @return void
	 */
	public function install_roles(): void {
		$this->roles->install();

		update_option( self::OPTION_ROLES_VERSION, Roles::VERSION, true );
	}
}
