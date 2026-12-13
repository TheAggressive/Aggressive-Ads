<?php
/**
 * Site Health: is the P2 backfill actually finished?
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;

/**
 * The one thing watching whether P2 backfill has finished.
 *
 * Fill reads assignments only after the completion marker is set, so a stalled
 * backfill shows up as empty paid slots rather than as silent wrong ads. This
 * counts the gap so a publisher can see it without reading logs.
 *
 * It compares counts, not field values: a snapshot disagreeing with its revision
 * has no consequence until serving reads this table, and that is when to add the
 * comparison.
 */
final class Assignment_Health implements Service {

	/**
	 * Builds the check.
	 *
	 * @param Creative_Assignment_Repository $assignments Assignment persistence.
	 */
	public function __construct(
		private readonly Creative_Assignment_Repository $assignments
	) {
	}

	/** Registers the direct test. */
	public function init(): void {
		add_filter( 'site_status_tests', array( $this, 'register_test' ) );
	}

	/**
	 * Adds the test to Site Health.
	 *
	 * @param array<string, mixed> $tests Registered tests.
	 * @return array<string, mixed>
	 */
	public function register_test( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct']['aggr_creative_assignments'] = array(
			'label' => __( 'Every creative has a delivery assignment', 'aggressive-ads' ),
			'test'  => array( $this, 'run_test' ),
		);
		$tests['direct']['aggr_static_html5']         = array(
			'label' => __( 'Static HTML5 runtime', 'aggressive-ads' ),
			'test'  => array( $this, 'static_html5' ),
		);

		$tests['direct']['aggr_native_video'] = array(
			'label' => __( 'Native video import', 'aggressive-ads' ),
			'test'  => array( $this, 'native_video' ),
		);

		return $tests;
	}

	/**
	 * Report optional parser/schema readiness without qualifying executable modes or stored files.
	 *
	 * @return array<string,mixed> Site Health direct-test result.
	 */
	public function static_html5(): array {
		$ready          = \Aggressive\Ads\Support\Html5_Runtime::available() && ( new \Aggressive\Ads\Repository\Image_Projection_Repository() )->available();
		$result         = $this->result(
			$ready ? 'good' : 'recommended',
			$ready ? __( 'Static HTML5 runtime is available', 'aggressive-ads' ) : __( 'Static HTML5 runtime is unavailable', 'aggressive-ads' ),
			$ready
				? __( 'Staff may upload the supported static HTML5 profile with a reviewed raster fallback. Script and external modes remain unavailable. This check does not verify every published resource.', 'aggressive-ads' )
				: __( 'Static HTML5 requires PHP 8.4 or later with ZIP and the HTML5 DOM parser, plus the completed image eligibility schema. Existing image delivery remains available. See the plugin runbook.', 'aggressive-ads' )
		);
		$result['test'] = 'aggr_static_html5';
		return $result;
	}

	/**
	 * Report import readiness without claiming every published video is intact.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public function native_video(): array {
		$ready          = \Aggressive\Ads\Workflow\Video_Handler::available();
		$result         = $this->result(
			$ready ? 'good' : 'recommended',
			$ready ? __( 'Native video import is available', 'aggressive-ads' ) : __( 'Native video import is unavailable', 'aggressive-ads' ),
			$ready ? __( 'Staff may import the bounded native VAST profile from local public media. External media and trackers remain unavailable. This check does not inspect every published resource.', 'aggressive-ads' )
			: __( 'Native video import is unavailable. Check the XML parser, WordPress media files and database upgrade.', 'aggressive-ads' )
		);
		$result['test'] = 'aggr_native_video';
		return $result;
	}

	/**
	 * Counts creatives without an assignment.
	 *
	 * @return array<string, mixed> Site Health direct-test result.
	 */
	public function run_test(): array {
		if ( ! $this->assignments->table_exists() ) {
			return $this->result(
				'critical',
				__( 'The creative assignment table is missing', 'aggressive-ads' ),
				__( 'A database upgrade has not completed. Deactivating and reactivating the plugin runs it again.', 'aggressive-ads' )
			);
		}

		$missing = $this->assignments->creatives_without_assignment();

		if ( 0 === $missing ) {
			return $this->result(
				'good',
				__( 'Every creative has a delivery assignment', 'aggressive-ads' ),
				__( 'Every creative on this site can be delivered.', 'aggressive-ads' )
			);
		}

		return $this->result(
			'recommended',
			__( 'Some creatives have no delivery assignment', 'aggressive-ads' ),
			sprintf(
				/* translators: %d: number of creatives without an assignment. */
				__( '%d creatives have no delivery assignment. Advertising still serves normally. A creative with no campaign or placement is expected here; anything else is worth reporting.', 'aggressive-ads' ),
				$missing
			)
		);
	}

	/**
	 * Builds a Site Health result.
	 *
	 * @param string $status      Site Health status.
	 * @param string $label       Result heading.
	 * @param string $description Result explanation.
	 * @return array<string, mixed>
	 */
	private function result( string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Advertising', 'aggressive-ads' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => 'aggr_creative_assignments',
		);
	}
}
