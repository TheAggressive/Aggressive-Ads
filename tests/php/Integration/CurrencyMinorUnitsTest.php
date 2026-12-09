<?php
/**
 * Amounts in each currency's own minor unit.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Currency_Options;
use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Migration_Map;
use Aggressive\Ads\Install\Minor_Unit_Migrator;
use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Minor_Unit_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use WP_UnitTestCase;

/**
 * Yen and won have no subdivision, so their minor unit is the whole unit.
 *
 * Every amount used to be treated as cents: ¥50,000 was stored as 5,000,000
 * and shown as "JPY 50,000.00". A payment provider reads the stored integer in
 * yen, so billing (P19) would have charged a hundred times the price.
 */
final class CurrencyMinorUnitsTest extends WP_UnitTestCase {

	/**
	 * Migration under test.
	 *
	 * @var Minor_Unit_Migrator
	 */
	private Minor_Unit_Migrator $migrator;

	/**
	 * Campaign persistence.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * Line-item persistence.
	 *
	 * @var Line_Item_Repository
	 */
	private Line_Item_Repository $line_items;

	/** The services, from the production container. */
	public function set_up(): void {
		parent::set_up();

		$container        = Plugin::instance()->container();
		$this->migrator   = $container->get( Minor_Unit_Migrator::class );
		$this->campaigns  = $container->get( Campaign_Repository::class );
		$this->line_items = $container->get( Line_Item_Repository::class );

		$this->line_items->install_table();
	}

	/**
	 * A package at a stored price.
	 *
	 * @param string $currency ISO 4217 code.
	 * @param int    $stored   Stored amount.
	 */
	private function package( string $currency, int $stored ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
			)
		);

		update_post_meta( $id, Package_Repository::META_CURRENCY, $currency );
		update_post_meta( $id, Package_Repository::META_PRICE_CENTS, $stored );

		return $id;
	}

	/**
	 * A campaign at a stored budget, with its default line item.
	 *
	 * @param string $currency ISO 4217 code.
	 * @param int    $stored   Stored amount.
	 */
	private function campaign( string $currency, int $stored ): int {
		$id = (int) self::factory()->post->create( array( 'post_type' => Post_Types::CAMPAIGN ) );

		update_post_meta( $id, Campaign_Repository::META_CURRENCY, $currency );
		update_post_meta( $id, Campaign_Repository::META_BUDGET_CENTS, $stored );
		$this->line_items->ensure_default( $id );

		return $id;
	}

	/**
	 * The default line item's projected budget.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function line_item_budget( int $campaign_id ): int {
		$row = $this->line_items->default_for_campaign( $campaign_id );

		$this->assertIsArray( $row );

		return (int) $row['budget_cents'];
	}

	public function test_yen_and_won_have_no_decimals_and_every_offered_currency_is_covered(): void {
		$this->assertSame( 0, Currency::exponent( 'JPY' ) );
		$this->assertSame( 0, Currency::exponent( 'krw' ) );
		$this->assertSame( 2, Currency::exponent( 'USD' ) );

		foreach ( array_keys( Currency_Options::names() ) as $code ) {
			$this->assertContains( Currency::exponent( $code ), array( 0, 2 ), "{$code} has no reviewed exponent." );
		}
	}

	public function test_money_is_written_at_each_currency_s_own_precision(): void {
		$this->assertSame( 'JPY ' . number_format_i18n( 50000 ), Money::format( 50000, 'JPY' ) );
		$this->assertSame( 'USD ' . number_format_i18n( 450, 2 ), Money::format( 45000, 'USD' ) );
	}

	public function test_zero_decimal_amounts_are_corrected_and_others_left_alone(): void {
		$yen      = $this->package( 'JPY', 5000000 );
		$dollars  = $this->package( 'USD', 45000 );
		$won      = $this->campaign( 'KRW', 1230000 );
		$euro     = $this->campaign( 'EUR', 99900 );
		$packages = Plugin::instance()->container()->get( Package_Repository::class );

		$totals = $this->migrator->run();

		$this->assertSame(
			array(
				'fixed'   => 2,
				'blocked' => 0,
			),
			$totals
		);
		$this->assertSame( 50000, $packages->price_cents( $yen ) );
		$this->assertSame( 45000, $packages->price_cents( $dollars ) );
		$this->assertSame( 12300, $this->campaigns->budget_cents( $won ) );
		$this->assertSame( 12300, $this->line_item_budget( $won ), 'The line item kept the budget at a hundred times its value.' );
		$this->assertSame( 99900, $this->campaigns->budget_cents( $euro ) );
	}

	public function test_running_again_never_divides_twice(): void {
		$yen      = $this->package( 'JPY', 5000000 );
		$packages = Plugin::instance()->container()->get( Package_Repository::class );

		$this->migrator->run();
		$this->migrator->run();

		$this->assertSame( 50000, $packages->price_cents( $yen ) );
	}

	public function test_a_run_interrupted_after_the_amount_was_written_finishes_without_dividing_again(): void {
		$yen = $this->package( 'JPY', 50000 );

		// The amount and its original were written; the marker was not.
		add_post_meta( $yen, Minor_Unit_Repository::META_LEGACY, 5000000, true );

		$this->migrator->run();

		$this->assertSame( 50000, Plugin::instance()->container()->get( Package_Repository::class )->price_cents( $yen ) );
		$this->assertSame( '1', get_post_meta( $yen, Minor_Unit_Repository::META_DONE, true ) );
	}

	public function test_an_inexact_amount_is_left_for_a_person_and_said_so(): void {
		$odd = $this->campaign( 'JPY', 1234 );

		$totals = $this->migrator->run();

		$this->assertSame( 1, $totals['blocked'] );
		$this->assertSame( 1234, $this->campaigns->budget_cents( $odd ), 'An inexact amount was rounded.' );
		$this->assertTrue( Plugin::instance()->container()->get( Minor_Unit_Repository::class )->has_blocked() );

		$events = ( new Audit_Repository() )->for_object( 'campaign', $odd, 0 );
		$this->assertContains( 'currency.minor_units_blocked', array_column( $events, 'event' ) );
	}

	public function test_the_upgrade_runs_the_correction(): void {
		$this->assertGreaterThanOrEqual( 36, Schema::DB_VERSION );
		$this->assertArrayHasKey( 36, Migration_Map::steps( Plugin::instance()->container() ) );
	}
}
