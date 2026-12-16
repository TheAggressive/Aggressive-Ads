<?php
/**
 * Accepts the proposal seed-proposal.php sent, as the E2E advertiser.
 *
 * Prints {"proposal": id, "organization": "name"}. Accepting runs the real
 * conversion, so the line becomes a campaign draft as it would in the portal.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Workflow\Proposal_Responses;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$aggr_advertiser = get_user_by( 'login', 'advertiser' );

if ( ! $aggr_advertiser instanceof WP_User ) {
	WP_CLI::error( 'The E2E advertiser does not exist; seed-users.php runs first.' );
}

$aggr_container = Plugin::instance()->container();
$aggr_orgs      = $aggr_container->get( Org_Repository::class );
$aggr_org       = (int) ( $aggr_orgs->org_ids_for_user( $aggr_advertiser->ID )[0] ?? 0 );
$aggr_rows      = $aggr_container->get( Proposal_Repository::class );

global $wpdb;

// The newest offer still open for the organization: the one seed-proposal.php sent.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Disposable E2E site lookup.
$aggr_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE org_id = %d AND state = %s ORDER BY id DESC LIMIT 1', $aggr_rows->proposals_table(), $aggr_org, Proposal_Rules::SENT ) );

if ( $aggr_id < 1 ) {
	WP_CLI::error( 'No sent proposal to accept; seed-proposal.php runs first.' );
}

wp_set_current_user( $aggr_advertiser->ID );

$aggr_responses = $aggr_container->get( Proposal_Responses::class );
$aggr_offer     = $aggr_responses->offer( $aggr_id );

if ( is_wp_error( $aggr_offer ) ) {
	WP_CLI::error( $aggr_offer->get_error_message() );
}

$aggr_accepted = $aggr_responses->accept( $aggr_id, $aggr_offer['version'], $aggr_offer['terms_token'] );

if ( true !== $aggr_accepted ) {
	WP_CLI::error( is_wp_error( $aggr_accepted ) ? $aggr_accepted->get_error_message() : 'The E2E proposal could not be accepted.' );
}

WP_CLI::line(
	(string) wp_json_encode(
		array(
			'proposal'     => $aggr_id,
			'organization' => get_the_title( $aggr_org ),
		)
	)
);
