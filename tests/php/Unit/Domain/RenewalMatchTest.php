<?php
/**
 * What makes a renewal "unchanged".
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Renewal_Match;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Renewal_Match compares everything a reviewer approves about a campaign.
 */
final class RenewalMatchTest extends TestCase {

	/**
	 * A campaign's reviewable facts.
	 *
	 * @return array<string, mixed>
	 */
	private static function campaign(): array {
		return array(
			'package_id'        => 7,
			'placement_ids'     => array( 3, 2 ),
			'default_click_url' => 'https://example.com/tickets',
			'click_tracker'     => '',
			'creatives'         => array(
				array(
					'placement_id' => 2,
					'size'         => '728x90',
					'kind'         => 'image',
					'sha256'       => str_repeat( 'a', 64 ),
					'click_url'    => 'https://example.com/tickets',
					'alt_text'     => 'Season poster',
				),
				array(
					'placement_id' => 3,
					'size'         => '300x250',
					'kind'         => 'image',
					'sha256'       => str_repeat( 'b', 64 ),
					'click_url'    => '',
					'alt_text'     => 'Season poster',
				),
			),
		);
	}

	public function test_the_same_campaign_in_any_order_is_unchanged(): void {
		$renewal                  = self::campaign();
		$renewal['placement_ids'] = array( 2, 3 );
		$renewal['creatives']     = array_reverse( $renewal['creatives'] );

		$this->assertTrue( Renewal_Match::unchanged( self::campaign(), $renewal ) );
	}

	/**
	 * Each change a reviewer would have to look at.
	 *
	 * @return array<string, array{0: callable(array<string, mixed>): array<string, mixed>}>
	 */
	public static function changes(): array {
		$creative = static function ( string $field, int|string $value ): callable {
			return static function ( array $campaign ) use ( $field, $value ): array {
				$campaign['creatives'][0][ $field ] = $value;

				return $campaign;
			};
		};
		$field    = static function ( string $name, mixed $value ): callable {
			return static function ( array $campaign ) use ( $name, $value ): array {
				$campaign[ $name ] = $value;

				return $campaign;
			};
		};

		return array(
			'package'          => array( $field( 'package_id', 8 ) ),
			'placements'       => array( $field( 'placement_ids', array( 2 ) ) ),
			'default link'     => array( $field( 'default_click_url', 'https://example.com/other' ) ),
			'click tracker'    => array( $field( 'click_tracker', 'https://t.example.com/?u={url}' ) ),
			'ad file'          => array( $creative( 'sha256', str_repeat( 'c', 64 ) ) ),
			'ad link'          => array( $creative( 'click_url', 'https://example.com/other' ) ),
			'ad alt text'      => array( $creative( 'alt_text', 'Another poster' ) ),
			'ad size'          => array( $creative( 'size', '970x250' ) ),
			'ad kind'          => array( $creative( 'kind', 'html5' ) ),
			'ad placement'     => array( $creative( 'placement_id', 9 ) ),
			'an ad removed'    => array(
				static function ( array $campaign ): array {
					array_pop( $campaign['creatives'] );

					return $campaign;
				},
			),
			'an ad duplicated' => array(
				static function ( array $campaign ): array {
					$campaign['creatives'][] = $campaign['creatives'][0];

					return $campaign;
				},
			),
		);
	}

	/**
	 * A reviewer is needed for any change.
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $change Change made to the renewal.
	 */
	#[DataProvider( 'changes' )]
	public function test_any_change_needs_a_reviewer( callable $change ): void {
		$this->assertFalse( Renewal_Match::unchanged( self::campaign(), $change( self::campaign() ) ) );
	}

	public function test_a_source_without_a_stored_file_cannot_vouch_for_its_renewal(): void {
		$source                           = self::campaign();
		$source['creatives'][0]['sha256'] = '';

		$this->assertFalse( Renewal_Match::unchanged( $source, $source ) );

		$empty              = self::campaign();
		$empty['creatives'] = array();

		$this->assertFalse( Renewal_Match::unchanged( $empty, $empty ) );
	}

	public function test_a_campaign_without_a_package_is_never_a_renewal(): void {
		$campaign               = self::campaign();
		$campaign['package_id'] = 0;

		$this->assertFalse( Renewal_Match::unchanged( $campaign, $campaign ) );
	}

	public function test_a_renewal_flight_starts_after_the_source_and_runs_its_length(): void {
		$zone   = 'UTC';
		$source = array(
			'start'  => strtotime( '2026-11-01 00:00:00 UTC' ),
			'end'    => strtotime( '2026-11-30 23:59:59 UTC' ),
			'budget' => 45000,
		);
		$start  = strtotime( '2026-12-01 00:00:00 UTC' );

		$this->assertSame( $start, Renewal_Match::first_start( $source['end'], $zone ) );
		// An end stored mid-day still renews from the next midnight.
		$this->assertSame( $start, Renewal_Match::first_start( strtotime( '2026-11-30 12:00:00 UTC' ), $zone ) );

		$renewal = array(
			'start'  => $start,
			'end'    => strtotime( '2026-12-30 23:59:59 UTC' ),
			'budget' => 45000,
		);

		$this->assertTrue( Renewal_Match::same_flight( $source, $renewal, 30, $zone ) );
		$this->assertFalse( Renewal_Match::same_flight( $source, array( 'end' => $renewal['end'] + 86400 ) + $renewal, 30, $zone ), 'longer' );
		$this->assertFalse( Renewal_Match::same_flight( $source, array( 'budget' => 45001 ) + $renewal, 30, $zone ), 'larger budget' );
		$this->assertFalse(
			Renewal_Match::same_flight(
				$source,
				array(
					'start'  => $start - 86400,
					'end'    => $renewal['end'] - 86400,
					'budget' => 45000,
				),
				30,
				$zone
			),
			'overlapping'
		);

		// A later start (renewed after the gap) is fine at the same length.
		$this->assertTrue(
			Renewal_Match::same_flight(
				$source,
				array(
					'start'  => $start + ( 5 * 86400 ),
					'end'    => $renewal['end'] + ( 5 * 86400 ),
					'budget' => 45000,
				),
				30,
				$zone
			)
		);
	}

	public function test_a_chosen_length_package_renews_for_the_source_length(): void {
		$this->assertSame( 30, Renewal_Match::days( 0, strtotime( '2026-11-01 00:00:00 UTC' ), strtotime( '2026-11-30 23:59:59 UTC' ) ) );
		$this->assertSame( 14, Renewal_Match::days( 14, strtotime( '2026-11-01 00:00:00 UTC' ), strtotime( '2026-11-30 23:59:59 UTC' ) ) );
		$this->assertSame( 1, Renewal_Match::days( 0, 100, 100 ) );
	}
}
