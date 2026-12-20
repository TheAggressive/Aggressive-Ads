<?php
/**
 * The staff Billing screen's rows.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Invoices;

/**
 * Invoices across organizations, newest first, one server page at a time.
 *
 * What credit notes took off an invoice comes from the money movements this
 * site recorded from Stripe. `creditable` is that record's estimate of what is
 * left to credit or refund on a paid invoice; the action itself asks Stripe
 * and is bounded by Stripe's answer, so a stale estimate can never move more.
 * `owed` is likewise what a write-off of an open invoice would take, and
 * `overdue` marks an open invoice past its due date by the server's clock.
 */
final class Billing_Data {

	/** Rows per page unless asked otherwise. */
	public const DEFAULT_PER_PAGE = 25;

	/** States the list can be filtered by. */
	public const STATES = array(
		Invoice_Repository::PENDING,
		Invoice_Repository::OPEN,
		Invoice_Repository::PAID,
		Invoice_Repository::UNCOLLECTIBLE,
		Invoice_Repository::VOID,
		Invoice_Repository::CANCELLED,
	);

	/** A filter, not a state: open invoices past their due date. */
	public const OVERDUE = 'overdue';

	/**
	 * What the list can be filtered by: a state, or overdue.
	 *
	 * @var list<string>
	 */
	public const FILTERS = array( ...self::STATES, self::OVERDUE );

	/**
	 * Wires the data.
	 *
	 * @param Invoice_Repository        $invoices  Invoices.
	 * @param Money_Movement_Repository $movements Credits and refunds.
	 * @param Org_Repository            $orgs      Organization names.
	 * @param Campaign_Repository       $campaigns Campaign titles.
	 */
	public function __construct(
		private readonly Invoice_Repository $invoices,
		private readonly Money_Movement_Repository $movements,
		private readonly Org_Repository $orgs,
		private readonly Campaign_Repository $campaigns
	) {
	}

	/**
	 * One page of invoices.
	 *
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @param string $state    One of FILTERS, or '' for all.
	 * @param string $search   Text in the invoice number, the organization's name or the campaign's.
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}
	 */
	public function view( int $page = 1, int $per_page = self::DEFAULT_PER_PAGE, string $state = '', string $search = '' ): array {
		$now   = time();
		$found = match ( true ) {
			self::OVERDUE === $state               => $this->invoices->page( $page, $per_page, Invoice_Repository::OPEN, $now, $search ),
			in_array( $state, self::STATES, true ) => $this->invoices->page( $page, $per_page, $state, 0, $search ),
			default                                => $this->invoices->page( $page, $per_page, '', 0, $search ),
		};
		$taken = $this->movements->settled_for( array_column( $found['rows'], 'id' ) );
		$rows  = array();

		// A link only for somebody the review screen will open for.
		$reviews = current_user_can( Capabilities::REVIEW_CAMPAIGNS );

		// Every organization and campaign on the page in one load, so each row
		// reads its name from cache rather than querying.
		$this->campaigns->prime( array_merge( array_column( $found['rows'], 'org_id' ), array_column( $found['rows'], 'campaign_id' ) ) );

		foreach ( $found['rows'] as $invoice ) {
			$settled = $taken[ $invoice['id'] ] ?? array(
				'credited' => 0,
				'refunded' => 0,
			);

			$rows[] = array(
				'id'             => $invoice['id'],
				'number'         => $invoice['number'],
				'url'            => Invoices::stripe_url( $invoice['hosted_url'] ),
				'org_id'         => $invoice['org_id'],
				'org_name'       => $this->orgs->name( $invoice['org_id'] ),
				'campaign_id'    => $invoice['campaign_id'],
				'campaign_title' => $this->campaigns->title( $invoice['campaign_id'] ),
				'campaign_url'   => $reviews && $this->campaigns->exists( $invoice['campaign_id'] ) ? Review_Screen::campaign_url( $invoice['campaign_id'] ) : '',
				'package_change' => Order_Repository::KIND_CHARGE === $invoice['kind'],
				'currency'       => $invoice['currency'],
				'total'          => $invoice['total_minor'],
				'paid'           => $invoice['amount_paid_minor'],
				'credited'       => $settled['credited'],
				'refunded'       => $settled['refunded'],
				'creditable'     => Invoice_Repository::PAID === $invoice['state'] ? max( 0, $invoice['amount_paid_minor'] - $settled['credited'] - $settled['refunded'] ) : 0,
				'owed'           => Invoice_Repository::OPEN === $invoice['state'] ? max( 0, $invoice['amount_due_minor'] - $invoice['amount_paid_minor'] - $settled['credited'] ) : 0,
				'due_at'         => $invoice['due_at'],
				'overdue'        => Invoice_Repository::OPEN === $invoice['state'] && $invoice['due_at'] > 0 && $invoice['due_at'] < $now,
				'state'          => $invoice['state'],
			);
		}

		return array(
			'rows'    => $rows,
			'total'   => $found['total'],
			'page'    => max( 1, $page ),
			'perPage' => max( 1, $per_page ),
		);
	}
}
