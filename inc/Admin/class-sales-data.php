<?php
/**
 * The sales dashboard: what was sold, invoiced and collected, and what is next.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Sales_Figures;
use Aggressive\Ads\Domain\Sales_Periods;
use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\Sales_Figures_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * Assembles the screen from figures other features own (#283).
 *
 * Every amount comes from billing's orders and ledger or from a prepaid
 * code's use, never from a package's list price, a campaign's label or a
 * forecast (docs/platform-sales-dashboard.md). A read that fails makes the
 * whole view an error: a dashboard that quietly showed zero for one part
 * would look like a bad month.
 *
 * The renewal, under-delivery and inventory parts are each assembled only for
 * somebody who may open the screen that owns them, and are null otherwise.
 *
 * @phpstan-import-type Month from Sales_Figures
 * @phpstan-import-type Seller from Sales_Figures
 */
final class Sales_Data {

	/** Most advertisers and packages listed per currency. */
	public const TOP = 10;

	/** How far ahead the renewal pipeline looks. */
	public const ENDING_DAYS = 30;

	/**
	 * Reads what the dashboard shows.
	 *
	 * @param Sales_Figures_Repository $figures  Sums from billing, codes, renewals and delivery.
	 * @param Org_Repository           $orgs     Organization names.
	 * @param Package_Repository       $packages Package names.
	 * @param Forecast_Data            $forecast The Outlook's own figures.
	 */
	public function __construct(
		private readonly Sales_Figures_Repository $figures,
		private readonly Org_Repository $orgs,
		private readonly Package_Repository $packages,
		private readonly Forecast_Data $forecast
	) {
	}

	/**
	 * Everything the screen draws.
	 *
	 * @param int                                                      $now      Unix time.
	 * @param array{renewals: bool, shortfalls: bool, inventory: bool} $sections Which optional parts this reader may see.
	 * @return array<string, mixed>|WP_Error
	 */
	public function view( int $now, array $sections ): array|WP_Error {
		$periods = Sales_Periods::months( $now, wp_timezone() );
		$span    = Sales_Periods::span( $periods );

		$ledger   = $this->figures->ledger_by_period( $periods );
		$orders   = $this->figures->orders_by_period( $periods );
		$prepaid  = $this->figures->prepaid_by_period( $periods );
		$balances = $this->figures->balances();
		$overdue  = $this->figures->overdue_invoices( $now );

		if ( null === $ledger || null === $orders || null === $prepaid || null === $balances || null === $overdue ) {
			return self::unavailable();
		}

		$advertisers = $this->advertisers( $span, $balances );
		$packages    = $this->packages( $span );
		$renewals    = $sections['renewals'] ? $this->renewals( $now ) : null;
		$shortfalls  = $sections['shortfalls'] ? $this->shortfalls() : null;

		if ( null === $advertisers || null === $packages || false === $renewals || false === $shortfalls ) {
			return self::unavailable();
		}

		$months = Sales_Figures::monthly( $periods, $ledger, $orders, $prepaid );

		return array(
			'months'      => $months,
			'current'     => $periods[0]['key'],
			'span'        => $span,
			'owed'        => self::owed( $balances ),
			'overdue'     => $overdue,
			'advertisers' => $advertisers,
			'packages'    => $packages,
			'renewals'    => $renewals,
			'shortfalls'  => $shortfalls,
			'inventory'   => $sections['inventory'] ? $this->inventory() : null,
		);
	}

	/**
	 * The organizations that sold most in the span, per currency.
	 *
	 * @param array{from: int, to: int}      $span     The months shown.
	 * @param array<int, array<string, int>> $balances Every organization's balance.
	 * @return list<array<string, int|string>>|null
	 */
	private function advertisers( array $span, array $balances ): ?array {
		$sold      = $this->figures->sold_by_org( $span['from'], $span['to'] );
		$collected = $this->figures->collected_by_org( $span['from'], $span['to'] );

		if ( null === $sold || null === $collected ) {
			return null;
		}

		$top = Sales_Figures::top( $sold, self::TOP );

		$this->orgs->prime( array_column( $top, 'id' ) );

		return array_map(
			function ( array $row ) use ( $collected, $balances ): array {
				$name = $this->orgs->name( $row['id'] );

				return array(
					'id'        => $row['id'],
					'name'      => '' === $name ? __( '(deleted organization)', 'aggressive-ads' ) : $name,
					'url'       => '' === $name ? '' : add_query_arg( 'search', rawurlencode( $name ), Billing_Screen::url() ),
					'currency'  => $row['currency'],
					'sold'      => $row['sold'],
					'campaigns' => $row['campaigns'],
					'collected' => $collected[ $row['id'] ][ $row['currency'] ] ?? 0,
					'owed'      => max( 0, $balances[ $row['id'] ][ $row['currency'] ] ?? 0 ),
				);
			},
			$top
		);
	}

	/**
	 * The packages that sold most in the span, per currency.
	 *
	 * @param array{from: int, to: int} $span The months shown.
	 * @return list<array<string, int|string>>|null
	 */
	private function packages( array $span ): ?array {
		$sold = $this->figures->sold_by_package( $span['from'], $span['to'] );

		if ( null === $sold ) {
			return null;
		}

		$top = Sales_Figures::top( $sold, self::TOP );

		$this->packages->prime( array_column( $top, 'id' ) );

		$url = current_user_can( Capabilities::MANAGE_PACKAGES ) ? Package_Screen::url() : '';

		return array_map(
			function ( array $row ) use ( $url ): array {
				$name = $row['id'] > 0 ? $this->packages->name( $row['id'] ) : '';

				return array(
					'id'        => $row['id'],
					'name'      => $row['id'] > 0 ? ( '' === $name ? __( '(deleted package)', 'aggressive-ads' ) : $name ) : __( 'No package', 'aggressive-ads' ),
					'url'       => $row['id'] > 0 && '' !== $name ? $url : '',
					'currency'  => $row['currency'],
					'sold'      => $row['sold'],
					'campaigns' => $row['campaigns'],
				);
			},
			$top
		);
	}

	/**
	 * Campaigns ending in the next month, by what has happened to their renewal.
	 *
	 * @param int $now Unix time.
	 * @return array<string, array{campaigns: int, sold: array<string, int>}>|false False when a read failed.
	 */
	private function renewals( int $now ): array|false {
		$ending = $this->figures->ending( $now, $now + ( self::ENDING_DAYS * DAY_IN_SECONDS ) );

		if ( null === $ending ) {
			return false;
		}

		$sold = $this->figures->sold_by_campaign( array_column( $ending, 'campaign_id' ) );

		if ( null === $sold ) {
			return false;
		}

		$groups = array_fill_keys(
			array( 'renewed', 'offered', 'declined', 'none' ),
			array(
				'campaigns' => 0,
				'sold'      => array(),
			)
		);

		foreach ( $ending as $row ) {
			$group = match ( true ) {
				$row['renewed']                                                    => 'renewed',
				Renewal_Repository::OFFERED === $row['renewal_state']              => 'offered',
				in_array( $row['renewal_state'], array( Renewal_Repository::DECLINED, Renewal_Repository::EXPIRED ), true ) => 'declined',
				default                                                            => 'none',
			};

			++$groups[ $group ]['campaigns'];

			if ( isset( $sold[ $row['campaign_id'] ] ) ) {
				$currency = $sold[ $row['campaign_id'] ]['currency'];

				$groups[ $group ]['sold'][ $currency ] = ( $groups[ $group ]['sold'][ $currency ] ?? 0 ) + $sold[ $row['campaign_id'] ]['sold'];
			}
		}

		return array_map(
			static function ( array $group ): array {
				ksort( $group['sold'] );

				return $group;
			},
			$groups
		);
	}

	/**
	 * Under-delivery still waiting on a decision, and the most a credit for it
	 * could cost.
	 *
	 * The credit is `Shortfall_Rules::credit_amount()` of the invoice
	 * `Shortfall_Credits` would credit, so it is what the Under-delivery
	 * screen's *Credit* would offer. Stripe may give less if less is left to
	 * credit, hence "at most". A shortfall with no such invoice can only be
	 * made good or waived, and is counted apart.
	 *
	 * @return array{behind: int, short: int, uninvoiced: int, credit: array<string, int>}|false False when a read failed.
	 */
	private function shortfalls(): array|false {
		$rows = $this->figures->open_shortfalls();

		if ( null === $rows ) {
			return false;
		}

		$summary = array(
			'behind'     => 0,
			'short'      => 0,
			'uninvoiced' => 0,
			'credit'     => array(),
		);

		foreach ( $rows as $row ) {
			if ( Shortfall_Repository::AT_RISK === $row['state'] ) {
				++$summary['behind'];

				continue;
			}

			++$summary['short'];

			if ( '' === $row['currency'] ) {
				++$summary['uninvoiced'];

				continue;
			}

			$summary['credit'][ $row['currency'] ] = ( $summary['credit'][ $row['currency'] ] ?? 0 ) + Shortfall_Rules::credit_amount( $row['total'], $row['goal'], $row['delivered'] );
		}

		ksort( $summary['credit'] );

		return $summary;
	}

	/**
	 * The Outlook's own totals for its default window.
	 *
	 * @return array<string, mixed>
	 */
	private function inventory(): array {
		$window = $this->forecast->default_window();
		$view   = $this->forecast->view( Opportunity::PAGE, $window['from'], $window['to'] );

		return array(
			'window' => $view['window'],
			'totals' => $view['totals'],
		);
	}

	/**
	 * What advertisers owe, per currency.
	 *
	 * Organizations holding credit are not netted against those that owe:
	 * one advertiser's credit does not pay another's invoice.
	 *
	 * @param array<int, array<string, int>> $balances Every organization's balance.
	 * @return array<string, int>
	 */
	private static function owed( array $balances ): array {
		$owed = array();

		foreach ( $balances as $currencies ) {
			foreach ( $currencies as $currency => $amount ) {
				$owed[ $currency ] = ( $owed[ $currency ] ?? 0 ) + max( 0, $amount );
			}
		}

		ksort( $owed );

		return $owed;
	}

	/** The answer when any figure could not be read. */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'aggr_sales_unavailable', __( 'The sales figures could not be read. Reload the page to try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
	}
}
