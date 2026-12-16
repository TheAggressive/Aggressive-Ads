<?php
/**
 * The advertiser's billing page.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Invoices;

/**
 * An organization's invoices as its own people see them.
 *
 * What an advertiser sees and nothing more: the number, campaign, amount, what
 * was paid, the due date, the state, and Stripe's page to pay an open one. Never
 * a Stripe id, a ledger row, a credit note's reason or another organization.
 * Shown to the organization's members, and to staff who manage billing while
 * acting for it; anyone else is shown nothing.
 */
final class Billing_View_Data {

	/** Most invoices listed: a year of weekly campaigns, with room to spare. */
	public const LIMIT = 100;

	/**
	 * Constructor.
	 *
	 * @param View_Data           $view      Which organization the viewer is in.
	 * @param Invoice_Repository  $invoices  Invoices.
	 * @param Org_Repository      $orgs      Membership.
	 * @param Campaign_Repository $campaigns Campaign titles.
	 */
	public function __construct(
		private readonly View_Data $view,
		private readonly Invoice_Repository $invoices,
		private readonly Org_Repository $orgs,
		private readonly Campaign_Repository $campaigns
	) {
	}

	/**
	 * The page, or null when the viewer has no organization.
	 *
	 * @return array{org_name: string, rows: list<array{number: string, campaign: string, amount: string, paid: string, due: string, state: string, overdue: bool, pay_url: string}>, open_total: int}|null
	 */
	public function page(): ?array {
		$org_id = $this->view->org_id();

		if ( 0 === $org_id ) {
			return null;
		}

		$rows     = array();
		$open     = 0;
		$now      = time();
		$invoices = $this->may_see( $org_id ) ? $this->invoices->for_org( $org_id, self::LIMIT ) : array();

		// Every campaign on the page in one load, so each row reads its title
		// from cache rather than querying.
		$this->campaigns->prime( array_column( $invoices, 'campaign_id' ) );

		foreach ( $invoices as $invoice ) {
			$is_open = Invoice_Repository::OPEN === $invoice['state'];
			$overdue = $is_open && $invoice['due_at'] > 0 && $invoice['due_at'] < $now;

			if ( $is_open ) {
				++$open;
			}

			$rows[] = array(
				'number'   => $invoice['number'],
				'campaign' => $this->campaigns->title( $invoice['campaign_id'] ),
				'amount'   => Money::format( $invoice['total_minor'], $invoice['currency'] ),
				'paid'     => Money::format( $invoice['amount_paid_minor'], $invoice['currency'] ),
				'due'      => $invoice['due_at'] > 0 ? (string) wp_date( (string) get_option( 'date_format' ), $invoice['due_at'] ) : '',
				'state'    => $overdue ? 'overdue' : $invoice['state'],
				'overdue'  => $overdue,
				'pay_url'  => $is_open ? Invoices::stripe_url( $invoice['hosted_url'] ) : '',
			);
		}

		return array(
			'org_name'   => $this->orgs->name( $org_id ),
			'rows'       => $rows,
			'open_total' => $open,
		);
	}

	/**
	 * Whether the viewer may see this organization's invoices.
	 *
	 * A member of it, or staff who manage billing (acting for it). Acting for
	 * an organization changes which one the page is about, never who may read
	 * it.
	 *
	 * @param int $org_id Organization.
	 */
	private function may_see( int $org_id ): bool {
		return in_array( $org_id, $this->orgs->org_ids_for_user( get_current_user_id() ), true )
			|| current_user_can( Capabilities::MANAGE_BILLING );
	}
}
