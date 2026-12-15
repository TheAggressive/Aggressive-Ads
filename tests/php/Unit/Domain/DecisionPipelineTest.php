<?php
/**
 * Pure decision pipeline stages.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Decision_Candidate;
use Aggressive\Ads\Domain\Decision_Pipeline;
use Aggressive\Ads\Domain\Decision_Request;
use Aggressive\Ads\Domain\Exclusion_Reason;
use PHPUnit\Framework\TestCase;

/**
 * Every stage verdict and weighted selection without WordPress.
 */
final class DecisionPipelineTest extends TestCase {

	/**
	 * Builds one assignment row for pipeline tests.
	 *
	 * @param array<string, mixed> $overrides Row overrides.
	 * @return array<string, mixed>
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'            => 10,
				'line_item_id'  => 3,
				'campaign_id'   => 5,
				'revision_id'   => 9,
				'weight'        => 100,
				'attachment_id' => 77,
				'click_url'     => 'https://example.com/ad',
			),
			$overrides
		);
	}

	public function test_invalid_click_url_is_excluded_before_selection(): void {
		$pipeline = Decision_Pipeline::standard();
		$result   = $pipeline->decide(
			array( $this->row( array( 'click_url' => 'javascript:alert(1)' ) ) ),
			new Decision_Request( 1, 1_700_000_000, 3 )
		);

		$this->assertFalse( $result['result']->has_winner() );

		/*
		 * The slot's reason is the candidate's, because every candidate lost
		 * for it. A generic no-fill here would tell a publisher nothing was
		 * assigned when something was, and send them looking at a campaign that
		 * is working exactly as configured.
		 */
		$this->assertSame( Exclusion_Reason::ELIGIBILITY_INVALID_CLICK_URL, $result['result']->reason );
		$this->assertSame(
			Exclusion_Reason::ELIGIBILITY_INVALID_CLICK_URL,
			$result['trace']->entries[0]['reason']
		);
	}

	public function test_weight_decides_among_eligible_candidates(): void {
		$pipeline = Decision_Pipeline::standard();
		$rows     = array(
			$this->row(
				array(
					'id'     => 1,
					'weight' => 100,
				)
			),
			$this->row(
				array(
					'id'     => 2,
					'weight' => 900,
				)
			),
		);

		$result = $pipeline->decide( $rows, new Decision_Request( 1, 1_700_000_000, 850 ) );

		$this->assertTrue( $result['result']->has_winner() );
		$this->assertSame( 2, (int) $result['result']->winner['id'] );
		$this->assertSame(
			Exclusion_Reason::COMPETITION_LOST,
			$result['trace']->entries[0]['reason']
		);
	}

	public function test_every_loser_is_marked_once_and_the_winner_is_not(): void {
		$rows = array();

		for ( $id = 1; $id <= 500; ++$id ) {
			$rows[] = $this->row( array( 'id' => $id ) );
		}

		$result  = Decision_Pipeline::standard()->decide( $rows, new Decision_Request( 1, 1_700_000_000, 7 ) );
		$winner  = (int) ( $result['result']->winner['id'] ?? 0 );
		$lost    = 0;
		$entries = $result['trace']->entries;

		foreach ( $entries as $entry ) {
			if ( $entry['assignment_id'] === $winner ) {
				$this->assertFalse( $entry['excluded'] );
				continue;
			}

			$this->assertSame( Exclusion_Reason::COMPETITION_LOST, $entry['reason'] );
			++$lost;
		}

		$this->assertGreaterThan( 0, $winner );
		$this->assertSame( 499, $lost );
	}

	/**
	 * Marking the losers must stay linear in the candidates.
	 *
	 * It compared every loser with every candidate once: about 25 million
	 * comparisons here, seconds of work, against milliseconds in one pass. The
	 * limit sits far from both, so slow hardware cannot fail the linear pass.
	 */
	public function test_marking_the_losers_scales_linearly(): void {
		$rows = array();

		for ( $id = 1; $id <= 5_000; ++$id ) {
			$rows[] = $this->row( array( 'id' => $id ) );
		}

		$started = hrtime( true );
		$result  = Decision_Pipeline::standard()->decide( $rows, new Decision_Request( 1, 1_700_000_000, 7 ) );
		$elapsed = ( hrtime( true ) - $started ) / 1e6;

		$this->assertSame( 5_000, $result['servable'] );
		$this->assertLessThan( 750.0, $elapsed, sprintf( 'Deciding among 5,000 candidates took %.0f ms.', $elapsed ) );
	}

	public function test_the_servable_count_is_taken_before_selection(): void {
		$pipeline = Decision_Pipeline::standard();
		$rows     = array(
			$this->row(
				array(
					'id'     => 1,
					'weight' => 100,
				)
			),
			$this->row(
				array(
					'id'     => 2,
					'weight' => 900,
				)
			),
			$this->row(
				array(
					'id'     => 3,
					'weight' => 50,
				)
			),
		);

		$result = $pipeline->decide( $rows, new Decision_Request( 1, 1_700_000_000, 850 ) );

		$this->assertTrue( $result['result']->has_winner() );
		$this->assertSame(
			3,
			$result['servable'],
			'Selection marks every loser excluded, so counting eligibility on the way out always answers one. Taken afterwards this figure would tell a rotating slot there was nothing else to show while two other campaigns were waiting.'
		);
	}

	public function test_one_candidate_is_one_servable(): void {
		$pipeline = Decision_Pipeline::standard();

		$result = $pipeline->decide(
			array( $this->row( array( 'id' => 1 ) ) ),
			new Decision_Request( 1, 1_700_000_000, 1 )
		);

		$this->assertTrue( $result['result']->has_winner() );
		$this->assertSame(
			1,
			$result['servable'],
			'The slot rotates to the same advertisement for as long as the tab is open, firing a beacon each time, and this is the only number that says so.'
		);
	}

	public function test_an_excluded_candidate_is_not_something_else_to_show(): void {
		$pipeline = Decision_Pipeline::standard();
		$rows     = array(
			$this->row( array( 'id' => 1 ) ),
			$this->row(
				array(
					'id'        => 2,
					'click_url' => 'javascript:alert(1)',
				)
			),
		);

		$result = $pipeline->decide( $rows, new Decision_Request( 1, 1_700_000_000, 1 ) );

		$this->assertTrue( $result['result']->has_winner() );
		$this->assertSame(
			1,
			$result['servable'],
			'A candidate the stages threw out cannot take the slot, so counting it would keep a timer running that has nothing left to show.'
		);
	}

	public function test_nothing_served_is_nothing_to_rotate_to(): void {
		$pipeline = Decision_Pipeline::standard();

		$result = $pipeline->decide( array(), new Decision_Request( 1, 1_700_000_000, 1 ) );

		$this->assertFalse( $result['result']->has_winner() );
		$this->assertSame( 0, $result['servable'] );
	}

	public function test_candidates_that_cannot_win_are_not_servable(): void {
		$pipeline = Decision_Pipeline::standard();
		$rows     = array(
			$this->row(
				array(
					'id'     => 1,
					'weight' => 0,
				)
			),
			$this->row(
				array(
					'id'     => 2,
					'weight' => 0,
				)
			),
		);

		$result = $pipeline->decide( $rows, new Decision_Request( 1, 1_700_000_000, 1 ) );

		$this->assertFalse( $result['result']->has_winner() );
		$this->assertSame(
			0,
			$result['servable'],
			'Two candidates survived the stages and neither can be chosen. The question this answers is whether there is anything else to show, and a candidate that cannot win is not something else to show.'
		);
	}

	public function test_every_candidate_leaves_with_a_reason_when_none_survive(): void {
		$pipeline = Decision_Pipeline::standard();
		$result   = $pipeline->decide(
			array(
				$this->row(
					array(
						'id'            => 1,
						'attachment_id' => 0,
					)
				),
				$this->row(
					array(
						'id'     => 2,
						'weight' => 0,
					)
				),
			),
			new Decision_Request( 1, 1_700_000_000, 1 )
		);

		foreach ( $result['trace']->entries as $entry ) {
			$this->assertTrue( $entry['excluded'] );
			$this->assertIsString( $entry['reason'] );
		}
	}

	public function test_schedule_expired_candidate_is_excluded_in_pipeline(): void {
		$pipeline = Decision_Pipeline::standard();
		$result   = $pipeline->decide(
			array(
				$this->row(
					array(
						'id'          => 1,
						'start_at_ts' => 1_700_000_000,
						'end_at_ts'   => 1_700_000_100,
					)
				),
			),
			new Decision_Request( 1, 1_700_000_200, 1 )
		);

		$this->assertFalse( $result['result']->has_winner() );

		/*
		 * The slot's reason is the candidate's, because every candidate lost
		 * for it. A generic no-fill here would tell a publisher nothing was
		 * assigned when something was, and send them looking at a campaign that
		 * is working exactly as configured.
		 */
		$this->assertSame( Exclusion_Reason::SCHEDULE_EXPIRED, $result['result']->reason );
		$this->assertSame(
			Exclusion_Reason::SCHEDULE_EXPIRED,
			$result['trace']->entries[0]['reason']
		);
		$this->assertSame(
			Decision_Pipeline::STAGE_SCHEDULE,
			$result['trace']->entries[0]['stage']
		);
	}

	public function test_higher_priority_tier_candidate_wins_over_lower_tier_regardless_of_weight(): void {
		$pipeline = Decision_Pipeline::standard();
		$rows     = array(
			$this->row(
				array(
					'id'       => 1,
					'priority' => 10,
					'weight'   => 10, // Small weight, but high priority tier (10).
				)
			),
			$this->row(
				array(
					'id'       => 2,
					'priority' => 100,
					'weight'   => 990, // Massive weight, but lower priority tier (100).
				)
			),
		);

		$result = $pipeline->decide( $rows, new Decision_Request( 1, 1_700_000_000, 999 ) );

		$this->assertTrue( $result['result']->has_winner() );
		$this->assertSame( 1, (int) $result['result']->winner['id'] );

		// Candidate 2 was excluded by Priority stage.
		$this->assertSame(
			Exclusion_Reason::PRIORITY_LOWER,
			$result['trace']->entries[1]['reason']
		);
		$this->assertSame(
			Decision_Pipeline::STAGE_PRIORITY,
			$result['trace']->entries[1]['stage']
		);
	}

	public function test_lifetime_cap_candidate_is_excluded_in_pipeline_pacing_stage(): void {
		$pipeline = Decision_Pipeline::standard();
		$result   = $pipeline->decide(
			array(
				$this->row(
					array(
						'id'                 => 1,
						'lifetime_cap'       => 500,
						'delivered_lifetime' => 500,
					)
				),
			),
			new Decision_Request( 1, 1_700_000_000, 1 )
		);

		$this->assertFalse( $result['result']->has_winner() );

		/*
		 * The slot's reason is the candidate's, because every candidate lost
		 * for it. A generic no-fill here would tell a publisher nothing was
		 * assigned when something was, and send them looking at a campaign that
		 * is working exactly as configured.
		 */
		$this->assertSame( Exclusion_Reason::PACING_LIFETIME_CAP_REACHED, $result['result']->reason );
		$this->assertSame(
			Exclusion_Reason::PACING_LIFETIME_CAP_REACHED,
			$result['trace']->entries[0]['reason']
		);
		$this->assertSame(
			Decision_Pipeline::STAGE_PACING,
			$result['trace']->entries[0]['stage']
		);
	}
}
