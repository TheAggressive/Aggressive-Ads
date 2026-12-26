<?php
/**
 * One WordPress site is one publisher tenant.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Multisite;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Site_Lifecycle;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Asset_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Event_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Access_Repository;
use Aggressive\Ads\Repository\Report_Bucket_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Workflow\Fill_Cache;
use Aggressive\Ads\Workflow\Fill_Token;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Even_Claim;

/**
 * These assertions are inexpressible on single-site PHPUnit: post ids restart
 * per blog, and factory()->blog does not exist. They must not skip — this
 * file is loaded only when WP_TESTS_MULTISITE is defined.
 *
 * See docs/data-schema.md.
 */
final class SiteScopedTenancyTest extends WP_UnitTestCase {

	/**
	 * The config, not a runtime skip, is what makes this suite exist.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->fail( 'phpunit-multisite.xml.dist must define WP_TESTS_MULTISITE. This suite does not skip.' );
		}
	}

	/**
	 * The hooks exist before any site is created.
	 *
	 * @return void
	 */
	public function test_site_lifecycle_hooks_are_registered(): void {
		$lifecycle = Plugin::instance()->container()->get( Site_Lifecycle::class );

		$this->assertNotFalse( has_action( 'wp_initialize_site', array( $lifecycle, 'initialize_site' ) ) );
		$this->assertNotFalse( has_action( 'wp_uninitialize_site', array( $lifecycle, 'uninitialize_site' ) ) );
	}

	/** Newly installed sites qualify their own schema and revision-publication claims. */
	public function test_responsive_image_schema_and_locks_are_site_scoped(): void {
		$this->network_activate();
		$first   = (int) self::factory()->blog->create();
		$second  = (int) self::factory()->blog->create();
		$records = new \Aggressive\Ads\Repository\Image_Resource_Repository();
		$rows    = new \Aggressive\Ads\Repository\Creative_Assignment_Repository();
		// The suite creates a new site's tables as temporary tables, which SHOW TABLES cannot see.
		$image_ready = static fn (): bool => in_array( 'image_hash', array_column( (array) $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SHOW COLUMNS FROM %i', $rows->table_name() ), ARRAY_A ), 'Field' ), true );
		$first_lock  = '';
		$second_lock = '';
		try {
			switch_to_blog( $first );
			$this->assertTrue( $image_ready() );
			$first_lock = $records->claim( 777 );
			$this->assertNotSame( '', $first_lock );
			restore_current_blog();
			switch_to_blog( $second );
			$this->assertTrue( $image_ready() );
			$second_lock = $records->claim( 777 );
			$this->assertNotSame( '', $second_lock );
			$this->assertNotSame( $first_lock, $second_lock );
			$this->assertNull( $records->source( 777 ) );
		} finally {
			if ( '' !== $second_lock ) {
				$records->release( $second_lock );
			}
			if ( '' !== $first_lock ) {
				$records->release( $first_lock );
			}
			while ( ms_is_switched() ) {
				restore_current_blog();
			}
		}
	}

	/** A real static HTML5 publication remains bound to its site when identical ids and metadata exist elsewhere. */
	public function test_static_html5_publication_cannot_cross_site_scope(): void {
		$this->network_activate();
		$first         = (int) self::factory()->blog->create();
		$second        = (int) self::factory()->blog->create();
		$staff         = (int) self::factory()->user->create();
		$previous_user = get_current_user_id();
		$temporary     = array();
		$published     = array();
		try {
			switch_to_blog( $first );
			add_user_to_blog( $first, $staff, 'administrator' );
			wp_set_current_user( $staff );
			$org = (int) self::factory()->post->create(
				array(
					'post_type'   => Post_Types::ORGANIZATION,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $org, Org_Repository::META_OWNER_USER, $staff );
			$placement = (int) self::factory()->post->create(
				array(
					'post_type'   => Post_Types::PLACEMENT,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $placement, \Aggressive\Ads\Repository\Placement_Repository::META_IS_ACTIVE, 1 );
			update_post_meta( $placement, \Aggressive\Ads\Repository\Placement_Repository::META_SIZE, '728x90' );
			$campaign = (int) self::factory()->post->create(
				array(
					'post_type'   => Post_Types::CAMPAIGN,
					'post_status' => \Aggressive\Ads\Core\Post_Statuses::DRAFT,
					'post_author' => $staff,
				)
			);
			update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $org );
			update_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $placement );
			$archive   = wp_tempnam( 'aggr-site-html5' );
			$raster    = wp_tempnam( 'aggr-site-raster' );
			$temporary = array( $archive, $raster );
			$zip       = new \ZipArchive();
			$this->assertTrue( $zip->open( $archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			$this->assertTrue( $zip->addFromString( 'index.html', '<div>Site-owned static creative</div>' ) );
			$this->assertTrue( $zip->close() );
			$image = imagecreatetruecolor( 728, 90 );
			$this->assertTrue( imagepng( $image, $raster ) );
			$input  = array(
				'name'     => 'creative.zip',
				'tmp_name' => $archive,
				'error'    => UPLOAD_ERR_OK,
				'fallback' => array(
					'name'     => 'fallback.png',
					'tmp_name' => $raster,
					'error'    => UPLOAD_ERR_OK,
				),
			);
			$upload = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Creative_Manager::class )->upload( $campaign, $placement, $input, 'https://example.com/site', 'Site-owned ad' );
			$this->assertIsArray( $upload );
			$id = $upload['id'];
			$this->assertIsInt( Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Creative_Promoter::class )->promote( $id ) );
			$records = new \Aggressive\Ads\Repository\Image_Resource_Repository();
			$receipt = $records->publication( $id );
			$this->assertIsArray( $receipt );
			$published = array_merge( array_column( $receipt['resources'], 'attachment_id' ), array( $receipt['html5']['attachment_id'] ) );
			$this->assertTrue( $records->ready( $id ) );
			$metadata = get_post_meta( $id );
			$tuple    = array(
				'revision_id'  => $id,
				'campaign_id'  => $campaign,
				'placement_id' => $placement,
			);
			$this->assertIsArray( $records->delivery( $tuple, '728x90' ) );
			restore_current_blog();
			switch_to_blog( $second );
			$this->assertNull( $records->source( $id ) );
			$this->assertSame(
				$id,
				wp_insert_post(
					array(
						'import_id'   => $id,
						'post_type'   => Post_Types::CREATIVE,
						'post_status' => 'publish',
						'post_title'  => 'Foreign copied metadata',
					)
				)
			);
			foreach ( $metadata as $key => $values ) {
				foreach ( $values as $value ) {
					add_post_meta( $id, $key, wp_slash( $value ) );
				}
			}
			$this->assertIsArray( $records->source( $id ) );
			$this->assertNull( $records->publication( $id ) );
			$this->assertFalse( $records->ready( $id ) );
			$this->assertNull( $records->delivery( $tuple, '728x90' ) );
			$this->assertNull( ( new \Aggressive\Ads\Workflow\Image_Resources( $records, Plugin::instance()->container()->get( \Aggressive\Ads\Storage\Private_Storage::class ) ) )->read( $id ) );
		} finally {
			while ( ms_is_switched() ) {
				restore_current_blog();
			}
			switch_to_blog( $first );
			foreach ( $published as $attachment ) {
				wp_delete_attachment( $attachment, true );
			}
			restore_current_blog();
			foreach ( $temporary as $path ) {
				wp_delete_file( $path );
			}
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * A new site does not inherit schema from a per-site install elsewhere.
	 *
	 * @return void
	 */
	public function test_a_new_site_is_not_installed_unless_the_plugin_is_network_active(): void {
		$this->network_deactivate();

		$blog_id = (int) self::factory()->blog->create();

		$this->assertSame(
			$this->all_tables( false ),
			$this->plugin_tables_on( $blog_id ),
			'A site created while the plugin was not network-active received plugin tables.'
		);
	}

	/**
	 * Network-active install must finish before public fill can run.
	 *
	 * @return void
	 */
	public function test_network_active_install_creates_schema_on_a_new_site(): void {
		$this->network_activate();

		$blog_id = (int) self::factory()->blog->create();

		$this->assertSame(
			$this->all_tables( true ),
			$this->plugin_tables_on( $blog_id ),
			'A network-active install did not create every plugin table on the new site.'
		);
		$this->assertNotSame( get_current_blog_id(), $blog_id );
	}

	/**
	 * A valid token from site A must not parse on site B, even when post ids collide.
	 *
	 * @return void
	 */
	public function test_a_fill_token_from_another_site_does_not_parse(): void {
		$this->network_activate();

		$blog_b = (int) self::factory()->blog->create();
		$tokens = new Fill_Token();
		$minted = $tokens->mint( 5, 10, 12 );

		$this->assertIsArray( $tokens->parse( $minted['token'] ) );

		$this->on_site(
			$blog_b,
			function () use ( $tokens, $minted ): void {
				$this->assertNull( $tokens->parse( $minted['token'] ) );

				$local = $tokens->mint( 5, 10, 12 );
				$this->assertIsArray( $tokens->parse( $local['token'] ) );
				$this->assertSame( get_current_blog_id(), $local['blog_id'] );
			}
		);
	}

	/**
	 * Candidate sets for the same placement id must not leak across sites.
	 *
	 * @return void
	 */
	public function test_fill_cache_keys_do_not_collide_across_sites(): void {
		$this->network_activate();

		$blog_b = (int) self::factory()->blog->create();
		$cache  = Plugin::instance()->container()->get( Fill_Cache::class );

		// Core's in-memory cache already prefixes non-global groups by blog id,
		// which would make this assertion pass with a key of aggr_fill_{id}
		// alone. Some drop-ins treat groups as global. Force that so the key
		// itself has to carry the blog id.
		wp_cache_add_global_groups( Fill_Cache::GROUP );

		$cache->put( 42, array( 'site' => 'one' ) );

		$this->on_site(
			$blog_b,
			static function () use ( $cache ): void {
				$cache->put( 42, array( 'site' => 'two' ) );
			}
		);

		$from_a = $cache->get( 42 );
		$this->assertIsArray( $from_a );
		$this->assertSame( 'one', $from_a['site'] );

		$this->on_site(
			$blog_b,
			function () use ( $cache ): void {
				$from_b = $cache->get( 42 );
				$this->assertIsArray( $from_b );
				$this->assertSame( 'two', $from_b['site'] );
			}
		);
	}

	/**
	 * Membership is org post meta. Those posts live on one site.
	 *
	 * @return void
	 */
	public function test_an_organization_on_site_a_is_invisible_on_site_b(): void {
		$this->network_activate();

		$user_id = (int) self::factory()->user->create();
		$orgs    = Plugin::instance()->container()->get( Org_Repository::class );
		$org_id  = $orgs->create_for_owner( 'Tenant A', $user_id );

		$this->assertIsInt( $org_id );
		$orgs->flush_cache();
		$this->assertSame( array( $org_id ), $orgs->org_ids_for_user( $user_id ) );

		$blog_b = (int) self::factory()->blog->create();

		$this->on_site(
			$blog_b,
			function () use ( $orgs, $user_id, $org_id ): void {
				$orgs->flush_cache();
				$this->assertSame( array(), $orgs->org_ids_for_user( $user_id ) );
				$this->assertNotSame( Post_Types::ORGANIZATION, get_post_type( $org_id ) );
			}
		);
	}

	/**
	 * Site deletion must drop plugin tables core will not drop.
	 *
	 * @return void
	 */
	public function test_uninitialize_site_drops_plugin_tables(): void {
		$this->network_activate();

		$blog_id = (int) self::factory()->blog->create();
		$this->assertSame(
			$this->all_tables( true ),
			$this->plugin_tables_on( $blog_id ),
			'A network-active install did not create every plugin table on the new site.'
		);

		$site = get_site( $blog_id );
		$this->assertInstanceOf( \WP_Site::class, $site );

		// Accounts belong to the network, so another site's record must outlive this one.
		$user  = self::factory()->user->create();
		$users = new \Aggressive\Ads\Repository\User_Repository();
		$this->assertTrue( $users->store_acting_as( $user, 7, time() + HOUR_IN_SECONDS ) );

		Plugin::instance()->container()->get( Site_Lifecycle::class )->uninitialize_site( $site );

		$this->assertSame( 7, $users->acting_as( $user ), 'Deleting one site deleted an account record the others use.' );

		$this->assertSame(
			$this->all_tables( false ),
			$this->plugin_tables_on( $blog_id ),
			'Deleting a site left plugin tables — and the tenant rows in them — behind.'
		);
	}

	/** Matching subscription ids and worker lock scopes stay within each site. */
	public function test_report_schedules_and_locks_are_site_scoped_and_deactivation_preserves_preferences(): void {
		$this->network_activate();
		$sites  = array( (int) self::factory()->blog->create(), (int) self::factory()->blog->create() );
		$repo   = new \Aggressive\Ads\Repository\Report_Subscription_Repository();
		$worker = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Scheduled_Reports::class );
		foreach ( $sites as $index => $site ) {
			$this->on_site(
				$site,
				function () use ( $repo, $worker, $index ): void {
					$this->assertNull( $repo->for_member( 123, 456 ) );
					$this->assertTrue( $repo->save( 123, 456, 0 === $index ? 'weekly' : 'monthly', 'UTC', 1234567890 ) );
					$this->assertTrue( $repo->acquire( 'worker' ), 'A different site must not inherit the first worker lock.' );
					$worker->ensure_scheduled();
					$this->assertNotFalse( wp_next_scheduled( \Aggressive\Ads\Workflow\Scheduled_Reports::HOOK ) );
				}
			);
		}
		try {
			\Aggressive\Ads\Install\Uninstaller::unschedule_reports( true );
			foreach ( $sites as $index => $site ) {
				$this->on_site(
					$site,
					function () use ( $repo, $index ): void {
						$this->assertSame( 0 === $index ? 'weekly' : 'monthly', $repo->for_member( 123, 456 )['cadence'] );
						$this->assertFalse( wp_next_scheduled( \Aggressive\Ads\Workflow\Scheduled_Reports::HOOK ) );
					}
				);
			}
		} finally {
			foreach ( $sites as $site ) {
				$this->on_site( $site, static fn () => $repo->release( 'worker' ) );
			}
		}
	}

	/** Current report settings and counters cannot cross sites with identical ids. */
	public function test_campaign_summary_reader_keeps_colliding_site_ids_separate(): void {
		$this->network_activate();
		$sites      = array( (int) self::factory()->blog->create(), (int) self::factory()->blog->create() );
		$reader     = new \Aggressive\Ads\Repository\Campaign_Report_Repository();
		$identities = array();
		foreach ( $sites as $index => $site ) {
			$this->on_site(
				$site,
				function () use ( $index, &$identities ): void {
					$org      = (int) self::factory()->post->create(
						array(
							'post_type'   => Post_Types::ORGANIZATION,
							'post_status' => 'publish',
							'post_title'  => 'Site report organization',
							'import_id'   => 45000,
						)
					);
					$campaign = (int) self::factory()->post->create(
						array(
							'post_type'   => Post_Types::CAMPAIGN,
							'post_status' => 'aggr_live',
							'post_title'  => 'Site report ' . $index,
							'import_id'   => 45001,
						)
					);
					update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $org );
					global $wpdb;
					$items = new Line_Item_Repository( new Campaign_Repository() );
					$this->assertSame( Post_Types::CAMPAIGN, get_post_type( $campaign ) );
					// Core's temporary tables are omitted by SHOW TABLES; seed identity, then use the real settings writer.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Physical per-site fixture, not a supplied report outcome.
					$this->assertSame(
						1,
						$wpdb->insert(
							$items->table_name(),
							array(
								'campaign_id'     => $campaign,
								'organization_id' => $org,
								'status'          => 'live',
							)
						)
					);
					$line_id = (int) $wpdb->insert_id;
					$this->assertIsInt(
						$items->update(
							$line_id,
							$campaign,
							array(
								'goal_type'   => 'impressions',
								'goal_amount' => 100,
							),
							1
						)
					);
					$identities[] = array( $org, $campaign, $line_id );
					for ( $count = 0; $count <= $index; ++$count ) {
						$this->assertTrue( ( new Rollup_Repository() )->increment( 'impressions', 1, $campaign, '2026-11-03', $line_id, $org ) );
					}
				}
			);
		}
		$this->assertSame( $identities[0], $identities[1], 'The fixture must actually collide across publisher sites.' );
		foreach ( $sites as $index => $site ) {
			$this->on_site(
				$site,
				function () use ( $reader, $index, $identities ): void {
					$page = $reader->page( $identities[ $index ][0] );
					$this->assertIsArray( $page );
					$this->assertCount( 1, $page['rows'] );
					$this->assertSame( 'Site report ' . $index, $page['rows'][0]['campaign_name'] );
					$totals = $reader->totals( $identities[ $index ][0], $page['rows'], null, strtotime( '2026-11-16 UTC' ) );
					$this->assertIsArray( $totals );
					$this->assertSame( $index + 1, $totals['totals'][ $identities[ $index ][2] ]['impressions'] );
				}
			);
		}
	}

	/** Planning facts with identical placement ids remain isolated across repeated site switches. */
	public function test_inventory_reader_keeps_forecasts_and_reservations_site_scoped(): void {
		$this->network_activate();
		$clock      = time();
		$from       = gmdate( 'Y-m-d', $clock + 10 * DAY_IN_SECONDS );
		$to         = gmdate( 'Y-m-d', $clock + 12 * DAY_IN_SECONDS );
		$sites      = array( (int) self::factory()->blog->create(), (int) self::factory()->blog->create() );
		$reader     = new \Aggressive\Ads\Repository\Inventory_Availability_Repository();
		$holds      = array();
		$placements = array();
		foreach ( $sites as $index => $site ) {
			$this->on_site(
				$site,
				function () use ( $index, &$holds, &$placements, $from, $to ): void {
					$id           = (int) self::factory()->post->create(
						array(
							'post_type' => Post_Types::PLACEMENT,
							'import_id' => 46000,
						)
					);
					$placements[] = $id;
					$this->assertSame(
						1,
						( new \Aggressive\Ads\Repository\Forecast_Repository() )->record(
							$id,
							'page',
							$from,
							$to,
							array(
								'estimate'      => 0 === $index ? 100 : 50,
								'optimistic'    => 200,
								'confidence'    => 'high',
								'days_observed' => 30,
								'days_forecast' => 3,
							)
						)
					);
					if ( 0 === $index ) {
						$hold = ( new Reservation_Repository() )->claim(
							Even_Claim::of(
								array(
									'placement'        => $id,
									'opportunity'      => 'page',
									'from'             => $from,
									'to'               => $to,
									'campaign'         => 0,
									'org'              => 1,
									'quantity'         => 100,
									'capacity'         => 100,
									'forecast_version' => 1,
								)
							)
						);
						$this->assertGreaterThan( 0, $hold['id'] );
						$holds[] = $hold['id'];
					}
				}
			);
		}
		$this->assertSame( $placements[0], $placements[1], 'Isolation requires a real id collision, not disjoint fixtures.' );
		foreach ( $sites as $index => $site ) {
			$this->on_site(
				$site,
				function () use ( $index, $reader, $placements, $from, $to ): void {
					$this->assertSame( 0 === $index ? 'unavailable' : 'available', $reader->assess( array( $placements[ $index ] ), strtotime( $from . ' UTC' ), strtotime( $to . ' 23:59:59 UTC' ), time() ) );
				}
			);
		}
		$this->on_site(
			$sites[0],
			function () use ( $holds ): void {
				$this->assertTrue( ( new Reservation_Repository() )->move( $holds[0], 'held', 'released' ) );
			}
		);
		$this->on_site(
			$sites[1],
			function () use ( $placements, $from, $to ): void {
				$this->assertSame(
					2,
					( new \Aggressive\Ads\Repository\Forecast_Repository() )->record(
						$placements[1],
						'page',
						$from,
						$to,
						array(
							'estimate'      => 0,
							'optimistic'    => 0,
							'confidence'    => 'high',
							'days_observed' => 30,
							'days_forecast' => 3,
						)
					)
				);
			}
		);
		foreach ( $sites as $index => $site ) {
			$this->on_site(
				$site,
				function () use ( $index, $reader, $placements, $from, $to ): void {
					$this->assertSame( 0 === $index ? 'available' : 'unavailable', $reader->assess( array( $placements[ $index ] ), strtotime( $from . ' UTC' ), strtotime( $to . ' 23:59:59 UTC' ), time() ) );
				}
			);
		}
	}

	/**
	 * Network-activates this plugin. The test bootstrap loads it as an
	 * mu-plugin, which is not the same as active_sitewide_plugins.
	 *
	 * @return void
	 */
	private function network_activate(): void {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$basename = plugin_basename( AGGR_PLUGIN_FILE );
		$result   = activate_plugin( $basename, '', true );

		$this->assertFalse( is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertTrue( is_plugin_active_for_network( $basename ) );
	}

	/**
	 * Ensures the plugin is not network-active.
	 *
	 * @return void
	 */
	private function network_deactivate(): void {
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		deactivate_plugins( plugin_basename( AGGR_PLUGIN_FILE ), true, true );
		$this->assertFalse( is_plugin_active_for_network( plugin_basename( AGGR_PLUGIN_FILE ) ) );
	}

	/**
	 * Which of this plugin's tables exist on a blog, keyed by a readable name.
	 *
	 * This used to ask about `aggr_events` alone and stand in for the rest. That
	 * is a proxy, and a proxy only reports on the thing it proxies: a table
	 * added to `Installer::install()` and forgotten in the uninstaller would
	 * leave one tenant's rows behind on a deleted site with this suite green.
	 * The line-item table was exactly that shape — installed per site, dropped
	 * per site, and asserted by nothing.
	 *
	 * So every table is named, and the assertions compare whole sets. A new
	 * table is one line here, and then it has to satisfy both directions.
	 *
	 * @param int $blog_id Site id.
	 * @return array<string, bool> Table label to existence.
	 */
	private function plugin_tables_on( int $blog_id ): array {
		$found = array();

		$this->on_site(
			$blog_id,
			static function () use ( &$found ): void {
				global $wpdb;

				$tables = array(
					'audit'                  => ( new Audit_Repository() )->table_name(),
					'org_access'             => ( new Org_Access_Repository() )->table_name(),
					'events'                 => ( new Event_Repository() )->table_name(),
					'rollups'                => ( new Rollup_Repository() )->table_name(),
					'report_buckets'         => ( new Report_Bucket_Repository() )->table_name(),
					'report_subscriptions'   => ( new \Aggressive\Ads\Repository\Report_Subscription_Repository() )->table_name(),
					'line_items'             => ( new Line_Item_Repository( new Campaign_Repository() ) )->table_name(),
					'creative_assets'        => ( new Creative_Asset_Repository() )->table_name(),
					'creative_assignments'   => ( new Creative_Assignment_Repository() )->table_name(),
					'ledger_transactions'    => ( new \Aggressive\Ads\Repository\Ledger_Repository() )->transactions_table(),
					'ledger_entries'         => ( new \Aggressive\Ads\Repository\Ledger_Repository() )->entries_table(),
					'commercial_accounts'    => ( new \Aggressive\Ads\Repository\Commercial_Account_Repository() )->table_name(),
					'orders'                 => ( new \Aggressive\Ads\Repository\Order_Repository() )->table_name(),
					'commercial_eligibility' => ( new \Aggressive\Ads\Repository\Commercial_Eligibility_Repository() )->table_name(),
					'campaign_messages'      => ( new \Aggressive\Ads\Repository\Campaign_Message_Repository() )->table_name(),
					'renewals'               => ( new \Aggressive\Ads\Repository\Renewal_Repository() )->table_name(),
					'delivery_shortfalls'    => ( new \Aggressive\Ads\Repository\Shortfall_Repository() )->table_name(),
					'sales_dismissals'       => ( new \Aggressive\Ads\Repository\Sales_Opportunity_Repository() )->table_name(),
					'codes'                  => ( new \Aggressive\Ads\Repository\Campaign_Code_Repository() )->codes_table(),
					'code_uses'              => ( new \Aggressive\Ads\Repository\Campaign_Code_Repository() )->uses_table(),
					'proposals'              => ( new \Aggressive\Ads\Repository\Proposal_Repository() )->proposals_table(),
					'proposal_versions'      => ( new \Aggressive\Ads\Repository\Proposal_Repository() )->versions_table(),
					'proposal_lines'         => ( new \Aggressive\Ads\Repository\Proposal_Repository() )->lines_table(),
				);

				$suppress = $wpdb->suppress_errors();

				foreach ( $tables as $label => $table ) {
					// Core makes per-test tables temporary; MySQL omits those from SHOW TABLES.
					$found[ $label ] = (bool) $wpdb->get_results( "DESCRIBE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion must see Core's temporary table.
				}

				$wpdb->suppress_errors( $suppress );
			}
		);

		return $found;
	}

	/**
	 * Every plugin table, mapped to whether it should exist.
	 *
	 * @param bool $expected Expected existence for all of them.
	 * @return array<string, bool>
	 */
	private function all_tables( bool $expected ): array {
		return array(
			'audit'                  => $expected,
			'org_access'             => $expected,
			'events'                 => $expected,
			'rollups'                => $expected,
			'report_buckets'         => $expected,
			'report_subscriptions'   => $expected,
			'line_items'             => $expected,
			'creative_assets'        => $expected,
			'creative_assignments'   => $expected,
			'ledger_transactions'    => $expected,
			'ledger_entries'         => $expected,
			'commercial_accounts'    => $expected,
			'orders'                 => $expected,
			'commercial_eligibility' => $expected,
			'campaign_messages'      => $expected,
			'renewals'               => $expected,
			'delivery_shortfalls'    => $expected,
			'sales_dismissals'       => $expected,
			'codes'                  => $expected,
			'code_uses'              => $expected,
			'proposals'              => $expected,
			'proposal_versions'      => $expected,
			'proposal_lines'         => $expected,
		);
	}

	/**
	 * Runs a callback against another blog's prefix.
	 *
	 * @param int      $blog_id  Target site.
	 * @param callable $callback Work.
	 */
	private function on_site( int $blog_id, callable $callback ): void {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- This is the suite that proves fill never has to.
		switch_to_blog( $blog_id );

		try {
			$callback();
		} finally {
			restore_current_blog();
		}
	}
}
