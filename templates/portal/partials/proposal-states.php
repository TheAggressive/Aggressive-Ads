<?php
/**
 * Pill tone and label for each state a member sees a proposal in.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Workflow\Proposal_Responses;

return array(
	Proposal_Responses::SHOWN_REQUESTED => array( 'pending', _x( 'Quote requested', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Responses::SHOWN_REVISING  => array( 'pending', _x( 'Being revised', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Rules::SENT                => array( 'attention', _x( 'Waiting for your answer', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Rules::CHANGES_REQUESTED   => array( 'pending', _x( 'Changes requested', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Rules::ACCEPTED            => array( 'live', _x( 'Accepted', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Rules::DECLINED            => array( 'neutral', _x( 'Declined', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Rules::EXPIRED             => array( 'neutral', _x( 'Expired', 'proposal state', 'aggressive-ads' ) ),
	Proposal_Rules::WITHDRAWN           => array( 'neutral', _x( 'Withdrawn', 'proposal state', 'aggressive-ads' ) ),
);
