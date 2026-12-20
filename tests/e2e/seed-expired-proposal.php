<?php
/**
 * The seeded proposal after its offer ran out unanswered, as the hourly sweep
 * leaves it. Prints what seed-proposal.php prints.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Domain\Proposal_Rules;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require __DIR__ . '/seed-proposal.php';

if ( ! $aggr_rows->transition( $aggr_proposal, array( Proposal_Rules::SENT ), Proposal_Rules::EXPIRED, time() ) ) {
	WP_CLI::error( 'The E2E proposal could not be expired.' );
}
