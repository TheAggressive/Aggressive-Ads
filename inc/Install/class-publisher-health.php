<?php
/**
 * Site Health for the publisher workflow.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;

/**
 * P20's two follow-ups that can be forgotten: under-delivery nobody has
 * decided on, and renewals that failed.
 */
final class Publisher_Health implements Service {

	/** How long a shortfall may wait for a decision before it is flagged. */
	public const UNDECIDED_AFTER = 14 * DAY_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Repository $shortfalls Shortfall rows.
	 * @param Renewal_Repository   $renewals   Renewal rows.
	 * @param Proposal_Repository  $proposals  Agreement records.
	 */
	public function __construct(
		private readonly Shortfall_Repository $shortfalls,
		private readonly Renewal_Repository $renewals,
		private readonly Proposal_Repository $proposals
	) {
	}

	/**
	 * Registers the checks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'site_status_tests', array( $this, 'register_tests' ) );
	}

	/**
	 * Adds the checks.
	 *
	 * @param array<string, mixed> $tests Registered tests.
	 * @return array<string, mixed>
	 */
	public function register_tests( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct']['aggr_shortfalls'] = array(
			'label' => __( 'Under-delivered advertising has been dealt with', 'aggressive-ads' ),
			'test'  => array( $this, 'shortfalls_test' ),
		);
		$tests['direct']['aggr_renewals']   = array(
			'label' => __( 'Campaign renewals are completing', 'aggressive-ads' ),
			'test'  => array( $this, 'renewals_test' ),
		);

		$tests['direct']['aggr_proposals'] = array(
			'label' => __( 'Accepted advertising proposals are complete', 'aggressive-ads' ),
			'test'  => array( $this, 'proposals_test' ),
		);

		return $tests;
	}

	/**
	 * Checks agreement evidence and conversion recovery after the hourly sweep.
	 *
	 * @return array<string, mixed>
	 */
	public function proposals_test(): array {
		if ( $this->proposals->has_incomplete_agreements( time() - 2 * HOUR_IN_SECONDS ) ) {
			return self::result( 'aggr_proposals', 'critical', __( 'An accepted proposal needs reconciliation', 'aggressive-ads' ), __( 'Check the acceptance evidence and outstanding campaign conversion errors. Retry conversion only after verifying the agreement.', 'aggressive-ads' ) );
		}

		return self::result( 'aggr_proposals', 'good', __( 'Accepted advertising proposals are complete', 'aggressive-ads' ), __( 'No missing agreement record or overdue conversion was found.', 'aggressive-ads' ) );
	}

	/**
	 * Shortfalls waiting more than 14 days.
	 *
	 * @return array<string, mixed>
	 */
	public function shortfalls_test(): array {
		$incomplete = $this->shortfalls->incomplete_before( time() - Shortfall_Repository::CLAIM_TIMEOUT );

		if ( null === $incomplete || $incomplete > 0 ) {
			return self::result( 'aggr_shortfalls', 'critical', __( 'Under-delivery compensation needs reconciliation', 'aggressive-ads' ), __( 'Check incomplete shortfall resolutions against their campaigns or Stripe credit notes before issuing additional compensation.', 'aggressive-ads' ) );
		}

		$waiting = $this->shortfalls->undecided_before( time() - self::UNDECIDED_AFTER );

		if ( 0 === $waiting ) {
			return self::result(
				'aggr_shortfalls',
				'good',
				__( 'No under-delivered campaign has been waiting long for a decision', 'aggressive-ads' ),
				__( 'Campaigns that finished short of their goal are being given a make-good, a credit or a recorded waiver.', 'aggressive-ads' )
			);
		}

		return self::result(
			'aggr_shortfalls',
			'recommended',
			sprintf(
				/* translators: %d: number of under-delivered campaigns. */
				_n( '%d under-delivered campaign has waited more than 14 days for a decision', '%d under-delivered campaigns have waited more than 14 days for a decision', $waiting, 'aggressive-ads' ),
				$waiting
			),
			__( 'Each campaign that finished short of its goal needs a make-good flight, a credit or a waiver with a reason. Until then the advertiser has not been compensated.', 'aggressive-ads' )
		);
	}

	/**
	 * Renewals that failed.
	 *
	 * @return array<string, mixed>
	 */
	public function renewals_test(): array {
		$failed = $this->renewals->failed_count();

		if ( 0 === $failed ) {
			return self::result(
				'aggr_renewals',
				'good',
				__( 'No campaign renewal has failed', 'aggressive-ads' ),
				__( 'Every renewal an advertiser accepted made its campaign.', 'aggressive-ads' )
			);
		}

		return self::result(
			'aggr_renewals',
			'recommended',
			sprintf(
				/* translators: %d: number of failed renewals. */
				_n( '%d campaign renewal failed', '%d campaign renewals failed', $failed, 'aggressive-ads' ),
				$failed
			),
			__( 'The advertiser was told and can renew again, but a renewal usually fails for a reason staff must fix first, such as a placement that was switched off. The audit log shows renewal.failed with the reason.', 'aggressive-ads' )
		);
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $test        Test id.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Headline.
	 * @param string $description Explanation.
	 * @return array<string, mixed>
	 */
	private static function result( string $test, string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Advertising', 'aggressive-ads' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => $test,
		);
	}
}
