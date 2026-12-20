<?php
/**
 * Using a code on a campaign.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Prepaid_Code;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use WP_Error;

/**
 * Puts a code on a campaign, counts it at submission and gives it back.
 *
 * A campaign's price is the copy it carries (`budget_cents`), which orders,
 * invoices and credits all read. A code lowers that copy and nothing else
 * computes a discount. A prepaid code sets it to what was paid, and billing
 * then records no sale. See [codes](../../docs/platform-codes.md).
 *
 * The use row records the price the code produced. Submission compares the
 * two and refuses when they differ, so every way a write could be half done
 * ends in a refusal, never in a discount nobody granted.
 *
 * The state machine runs `take()` as an effect, so this class cannot depend
 * on it.
 *
 * @phpstan-import-type Code from Campaign_Code_Rules
 * @phpstan-import-type Code_Use from Campaign_Code_Repository
 */
final class Campaign_Codes implements Service {

	/** Where a code may be put on or taken off: before submission. */
	private const OPEN = array( Post_Statuses::DRAFT, Post_Statuses::CHANGES );

	/** Where a campaign that has not run gives its use back. */
	private const ENDINGS = array( Post_Statuses::DRAFT, Post_Statuses::REJECTED, Post_Statuses::CANCELLED, Post_Statuses::COMPLETE );

	/**
	 * Constructor.
	 *
	 * @param Campaign_Code_Repository $codes      Codes and uses.
	 * @param Campaign_Repository      $campaigns  The campaign and its price.
	 * @param Package_Repository       $packages   Package prices.
	 * @param Line_Item_Repository     $line_items The line the price is copied to.
	 * @param Proposal_Terms           $proposals  Whether the price was agreed in a proposal.
	 * @param Renewal_Repository       $renewals   Whether the campaign is a renewal.
	 * @param Make_Good_Repository     $make_goods Whether the campaign is owed, not sold.
	 * @param Audit_Repository         $audit      Audit log.
	 * @param Rate_Limiter             $limiter    Bounds guessing.
	 */
	public function __construct(
		private readonly Campaign_Code_Repository $codes,
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Line_Item_Repository $line_items,
		private readonly Proposal_Terms $proposals,
		private readonly Renewal_Repository $renewals,
		private readonly Make_Good_Repository $make_goods,
		private readonly Audit_Repository $audit,
		private readonly Rate_Limiter $limiter
	) {
	}

	/** Follows the campaign. */
	public function init(): void {
		add_action( 'aggr_campaign_transitioned', array( $this, 'on_transition' ), 7, 3 );
		add_action( 'aggr_campaign_package_changed', array( $this, 'on_package_changed' ), 5 );
		add_action( 'before_delete_post', array( $this, 'forget_deleted' ), 10, 2 );
	}

	/**
	 * Puts a code on a draft and lowers its price.
	 *
	 * @param int    $campaign_id  Campaign.
	 * @param string $typed        What the advertiser typed.
	 * @param int    $expected_rev The revision their page showed.
	 * @return int|WP_Error The new revision.
	 */
	public function enter( int $campaign_id, string $typed, int $expected_rev ): int|WP_Error {
		$allowed = $this->authorize( $campaign_id );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// After authorization, so nobody can spend another organization's
		// attempts; per organization too, so one cannot guess through many users.
		foreach ( array( 'user-' . get_current_user_id(), 'org-' . $this->campaigns->org_id( $campaign_id ) ) as $subject ) {
			$limited = $this->limiter->attempt_for( Rate_Limiter::ACTION_CODE, $subject, get_current_user_id() );

			if ( is_wp_error( $limited ) ) {
				return $limited;
			}
		}

		return $this->locked( $campaign_id, $expected_rev, fn (): bool|WP_Error => $this->enter_locked( $campaign_id, $typed ) );
	}

	/**
	 * Takes the code off a draft and restores the package's price.
	 *
	 * @param int $campaign_id  Campaign.
	 * @param int $expected_rev The revision their page showed.
	 * @return int|WP_Error The new revision.
	 */
	public function remove( int $campaign_id, int $expected_rev ): int|WP_Error {
		$allowed = $this->authorize( $campaign_id );

		return is_wp_error( $allowed ) ? $allowed : $this->locked( $campaign_id, $expected_rev, fn (): bool|WP_Error => $this->remove_locked( $campaign_id ) );
	}

	/**
	 * What a campaign costs when its package is saved, its code included.
	 *
	 * The editor calls this with the package's own price, because saving a
	 * package writes that price over whatever the campaign carried.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $package_id  Package being saved.
	 * @param int    $list_minor  Its price.
	 * @param string $currency    Its currency.
	 * @return int
	 */
	public function price( int $campaign_id, int $package_id, int $list_minor, string $currency ): int {
		$code = $this->code_on( $campaign_id );

		return is_array( $code ) ? Campaign_Code_Rules::price( $code, $package_id, $list_minor, $currency ) ?? $list_minor : $list_minor;
	}

	/**
	 * Whether a campaign's code, when it has one, works at a package's price.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $package_id  Package.
	 * @param int    $list_minor  Its price.
	 * @param string $currency    Currency.
	 */
	public function covers( int $campaign_id, int $package_id, int $list_minor, string $currency ): bool {
		$code = $this->code_on( $campaign_id );

		return ! is_array( $code ) || null !== Campaign_Code_Rules::price( $code, $package_id, $list_minor, $currency );
	}

	/**
	 * Records what `price()` gave, once the campaign carries it.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $package_id  Package saved.
	 * @param int    $list_minor  Its price.
	 * @param int    $price_minor The price the campaign now carries.
	 * @param string $currency    Currency.
	 */
	public function priced( int $campaign_id, int $package_id, int $list_minor, int $price_minor, string $currency ): void {
		$used = $this->priced_use( $campaign_id );

		if ( null === $used || is_wp_error( $used ) ) {
			return;
		}

		$code = $this->codes->find( $used['code_id'] );

		if ( is_wp_error( $code ) ) {
			return;
		}

		$covered = null === $code ? null : Campaign_Code_Rules::price( $code, $package_id, $list_minor, $currency );

		// Recorded only when it is what the campaign carries. Anything else
		// was read differently a moment ago; the row then no longer matches,
		// and submission refuses it.
		if ( $covered === $price_minor ) {
			$this->codes->reprice( $campaign_id, $package_id, $list_minor, $price_minor, $currency );
		} elseif ( null === $covered && $price_minor === $list_minor ) {
			$this->drop( $used );
		}
	}

	/**
	 * Counts the campaign's use, as part of submitting it.
	 *
	 * @param int $campaign_id Campaign.
	 * @return true|WP_Error A refusal stops the submission.
	 */
	public function take( int $campaign_id ): bool|WP_Error {
		$used = $this->priced_use( $campaign_id );

		if ( is_wp_error( $used ) || null === $used ) {
			return $used ?? true;
		}

		if ( $used['price_minor'] !== $this->campaigns->budget_cents( $campaign_id ) || $used['package_id'] !== $this->campaigns->package_id( $campaign_id ) ) {
			return self::error( 'aggr_code_price_changed', __( 'The price changed after your code was entered. Remove the code and enter it again.', 'aggressive-ads' ), 409 );
		}

		// Sent back for changes and submitted again: the use is still held, and
		// a code that has expired since is still honored.
		if ( Campaign_Code_Rules::ENTERED !== $used['state'] ) {
			return true;
		}

		$code = $this->codes->find( $used['code_id'] );

		if ( is_wp_error( $code ) ) {
			return $code;
		}

		if ( null === $code || ! $this->may_use( $code, $campaign_id, $used['org_id'] ) || ! $this->codes->take( $used, $code, time() ) ) {
			return self::error( 'aggr_code_gone', __( 'Your code can no longer be used. Remove it to submit at the package’s price, or ask us about it.', 'aggressive-ads' ), 409 );
		}

		$this->record( 'campaign.code_used', 'Code used.', $used );

		return true;
	}

	/**
	 * The campaign's code, for a screen to show.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{code: string, prepaid: bool, dropped: bool, list_minor: int, price_minor: int, currency: string}|null
	 */
	public function summary( int $campaign_id ): ?array {
		$used = $this->codes->use_for( $campaign_id );
		$code = is_array( $used ) ? $this->codes->find( $used['code_id'] ) : null;

		return is_array( $used ) && is_array( $code ) ? array(
			'code'        => $code['code'],
			'prepaid'     => Campaign_Code_Rules::PREPAID === $code['kind'],
			'dropped'     => Campaign_Code_Rules::DROPPED === $used['state'],
			'list_minor'  => $used['list_price_minor'],
			'price_minor' => $used['price_minor'],
			'currency'    => $used['currency'],
		) : null;
	}

	/**
	 * Whether a submitted campaign was paid for outside the plugin.
	 *
	 * @param int $campaign_id Campaign.
	 * @return bool|WP_Error
	 */
	public function prepaid( int $campaign_id ): bool|WP_Error {
		return $this->codes->is_prepaid( $campaign_id );
	}

	/**
	 * Whether a code can set a campaign's price at all.
	 *
	 * @param int $campaign_id Campaign.
	 * @return bool
	 */
	public function accepts_codes( int $campaign_id ): bool {
		return in_array( $this->campaigns->status( $campaign_id ), self::OPEN, true )
			&& null === $this->proposals->of( $campaign_id )
			&& null === $this->renewals->for_renewal_campaign( $campaign_id )
			&& ! $this->make_goods->is_make_good( $campaign_id );
	}

	/**
	 * Marks a use spent when the campaign runs, or gives it back when it ends
	 * without running.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $from        Status it left.
	 * @param string $to          Status it reached.
	 */
	public function on_transition( int $campaign_id, string $from = '', string $to = '' ): void {
		unset( $from );

		if ( Post_Statuses::LIVE === $to ) {
			$this->codes->move( $campaign_id, array( Campaign_Code_Rules::HELD ), Campaign_Code_Rules::USED, time() );

			return;
		}

		// A use that was spent is not held, so ending a campaign that ran
		// returns nothing.
		if ( in_array( $to, self::ENDINGS, true ) && $this->codes->move( $campaign_id, array( Campaign_Code_Rules::HELD ), Campaign_Code_Rules::ENTERED, time() ) ) {
			$used = $this->codes->use_for( $campaign_id );

			if ( is_array( $used ) ) {
				$this->record( 'campaign.code_returned', 'Code returned: the campaign did not run.', $used );
			}
		}
	}

	/**
	 * Ends the code of a running campaign that moved to another package.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function on_package_changed( int $campaign_id ): void {
		$used = $this->priced_use( $campaign_id );

		if ( is_array( $used ) ) {
			$this->drop( $used );
		}
	}

	/**
	 * Forgets a deleted campaign's use.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public function forget_deleted( int $post_id, \WP_Post $post ): void {
		if ( Post_Types::CAMPAIGN === $post->post_type ) {
			$this->codes->remove( $post_id );
		}
	}

	/**
	 * Enters a code while this request owns the campaign.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $typed       What was typed.
	 * @return true|WP_Error
	 */
	private function enter_locked( int $campaign_id, string $typed ): bool|WP_Error {
		// None of these depends on the code, so none tells a guesser anything.
		if ( ! $this->accepts_codes( $campaign_id ) ) {
			return self::error( 'aggr_code_not_here', __( 'This campaign’s price is already agreed, so a code cannot be used on it.', 'aggressive-ads' ), 409 );
		}

		$current = $this->priced_use( $campaign_id );

		if ( is_wp_error( $current ) ) {
			return $current;
		}

		if ( null !== $current ) {
			return self::error( 'aggr_code_already', __( 'This campaign already has a code. Remove it before entering another.', 'aggressive-ads' ), 409 );
		}

		$package_id = $this->campaigns->package_id( $campaign_id );
		$list       = $this->campaigns->budget_cents( $campaign_id );
		$currency   = $this->campaigns->currency( $campaign_id );

		if ( $package_id <= 0 || $list <= 0 || '' === $currency ) {
			return self::error( 'aggr_package_required', __( 'Choose a package.', 'aggressive-ads' ), 422 );
		}

		$org_id = $this->campaigns->org_id( $campaign_id );
		$code   = $this->typed( $typed );

		if ( is_wp_error( $code ) ) {
			return $code;
		}

		$usable = null !== $code && $this->may_use( $code, $campaign_id, $org_id ) && $this->codes->has_room( $code, $org_id );
		$price  = $usable ? Campaign_Code_Rules::price( $code, $package_id, $list, $currency ) : null;

		// Nobody guesses a prepaid code, so whoever typed one paid for it and
		// is told what is wrong.
		if ( $usable && null === $price && Campaign_Code_Rules::PREPAID === $code['kind'] ) {
			return self::error( 'aggr_code_other_package', __( 'This code paid for a different package. Choose that package, then enter the code again.', 'aggressive-ads' ), 409 );
		}

		// One answer for a code that does not exist, is over, is used up, or is
		// for someone or something else: which it was is what a guesser wants.
		if ( null === $code || null === $price ) {
			return self::error( 'aggr_code_refused', __( 'That code cannot be used for this campaign. Check the spelling, or ask us which packages it covers.', 'aggressive-ads' ), 422 );
		}

		// The row before the price: a price without its row would be a discount
		// nothing accounts for, while a row without its price is refused.
		if ( ! $this->codes->enter( $campaign_id, $code['id'], $org_id, $package_id, $list, $price, $currency, time() ) ) {
			return self::not_saved();
		}

		if ( ! $this->write_price( $campaign_id, $price ) ) {
			$this->codes->remove( $campaign_id );

			return self::not_saved();
		}

		$used = $this->codes->use_for( $campaign_id );

		if ( is_array( $used ) ) {
			$this->record( 'campaign.code_entered', 'Code entered.', $used );
		}

		return true;
	}

	/**
	 * Removes a code while this request owns the campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return true|WP_Error
	 */
	private function remove_locked( int $campaign_id ): bool|WP_Error {
		$used = $this->priced_use( $campaign_id );

		if ( is_wp_error( $used ) || null === $used ) {
			return $used ?? true;
		}

		$package_id = $this->campaigns->package_id( $campaign_id );

		// The price it was discounted from, unless a half-finished save left
		// the row describing another package.
		$list = $used['package_id'] === $package_id ? $used['list_price_minor'] : $this->packages->price_cents( $package_id );

		// The price before the row, for the same reason entering does the reverse.
		if ( $list <= 0 || ! $this->write_price( $campaign_id, $list ) || ! $this->codes->remove( $campaign_id ) ) {
			return self::not_saved();
		}

		$this->record( 'campaign.code_removed', 'Code removed.', $used );

		return true;
	}

	/**
	 * The code somebody typed, of either kind.
	 *
	 * @param string $typed What was typed.
	 * @return Code|WP_Error|null
	 */
	private function typed( string $typed ): array|WP_Error|null {
		$discount = Campaign_Code_Rules::normalize( $typed );
		$found    = '' === $discount ? null : $this->codes->find_by_code( $discount );

		if ( null !== $found ) {
			return $found;
		}

		$prepaid = Prepaid_Code::normalize( $typed );

		return '' === $prepaid ? null : $this->codes->find_by_secret( Prepaid_Code::hash( $prepaid ) );
	}

	/**
	 * Whether a code is open to an organization, limits aside.
	 *
	 * @param array<string, mixed> $code        Code.
	 * @param int                  $campaign_id The campaign it is for.
	 * @param int                  $org_id      Its organization.
	 * @phpstan-param Code $code
	 * @return bool
	 */
	private function may_use( array $code, int $campaign_id, int $org_id ): bool {
		return Campaign_Code_Rules::is_open( $code, time() ) && ( 0 === $code['org_id'] || $code['org_id'] === $org_id ) && ( ! $code['first_only'] || ! $this->codes->has_bought( $org_id, $campaign_id ) );
	}

	/**
	 * The code whose price a campaign carries.
	 *
	 * @param int $campaign_id Campaign.
	 * @return Code|WP_Error|null
	 */
	private function code_on( int $campaign_id ): array|WP_Error|null {
		$used = $this->priced_use( $campaign_id );

		return null === $used || is_wp_error( $used ) ? null : $this->codes->find( $used['code_id'] );
	}

	/**
	 * The use whose price a campaign carries.
	 *
	 * @param int $campaign_id Campaign.
	 * @return Code_Use|WP_Error|null
	 */
	private function priced_use( int $campaign_id ): array|WP_Error|null {
		$used = $this->codes->use_for( $campaign_id );

		return is_array( $used ) && ! in_array( $used['state'], Campaign_Code_Rules::PRICED, true ) ? null : $used;
	}

	/**
	 * Stops a code being priced in, and gives its use back.
	 *
	 * @param array<string, mixed> $used The use.
	 * @phpstan-param Code_Use $used
	 */
	private function drop( array $used ): void {
		if ( $this->codes->move( $used['campaign_id'], Campaign_Code_Rules::PRICED, Campaign_Code_Rules::DROPPED, time() ) ) {
			$this->record( 'campaign.code_dropped', 'Code ended: the package changed.', $used );
		}
	}

	/**
	 * Writes a campaign's price, and the line that copies it.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $price_minor Price.
	 * @return bool
	 */
	private function write_price( int $campaign_id, int $price_minor ): bool {
		if ( is_wp_error( $this->campaigns->update_draft( $campaign_id, array( 'budget_cents' => $price_minor ) ) ) ) {
			return false;
		}

		$this->line_items->sync_default_from_campaign( $campaign_id );

		return true;
	}

	/**
	 * Runs a change while owning the campaign, against the revision shown.
	 *
	 * The revision moves with the price, so a review page still showing the
	 * other price cannot submit the campaign.
	 *
	 * @param int                         $campaign_id  Campaign.
	 * @param int                         $expected_rev The revision shown.
	 * @param callable(): (bool|WP_Error) $change    The change.
	 * @return int|WP_Error The new revision.
	 */
	private function locked( int $campaign_id, int $expected_rev, callable $change ): int|WP_Error {
		$conflict = self::error( 'aggr_edit_conflict', __( 'This campaign changed in another window. Reload it before saving again.', 'aggressive-ads' ), 409 );
		$lock     = $this->campaigns->claim_transition_lock( $campaign_id );

		if ( '' === $lock ) {
			return $conflict;
		}

		try {
			// Read here, where nothing else can move it.
			if ( ! in_array( $this->campaigns->status( $campaign_id ), self::OPEN, true ) ) {
				return self::error( 'aggr_campaign_not_editable', __( 'This campaign cannot be changed right now.', 'aggressive-ads' ), 409 );
			}

			// Compared here as well: the claim treats a revision of 0 as "any".
			$revision = $expected_rev >= 0 && $this->campaigns->autosave_revision( $campaign_id ) === $expected_rev
				? $this->campaigns->claim_autosave_revision( $campaign_id, $expected_rev )
				: false;

			if ( false === $revision ) {
				return $conflict;
			}

			$done = $change();

			if ( is_wp_error( $done ) ) {
				$this->campaigns->release_autosave_revision( $campaign_id, $revision, $expected_rev );

				return $done;
			}

			return $revision;
		} finally {
			$this->campaigns->release_transition_lock( $campaign_id, $lock );
		}
	}

	/**
	 * Whether the current user may change this campaign's code.
	 *
	 * @param int $campaign_id Campaign.
	 * @return true|WP_Error
	 */
	private function authorize( int $campaign_id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::SUBMIT_CAMPAIGN ) || ! $this->campaigns->exists( $campaign_id ) || ! current_user_can( 'edit_aggr_campaign', $campaign_id ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to edit that campaign.', 'aggressive-ads' ), 403 );
		}

		return true;
	}

	/**
	 * Audits a use. The code itself is left out; its id finds it for the
	 * people who manage codes.
	 *
	 * @param string               $event   Event.
	 * @param string               $message Fixed summary.
	 * @param array<string, mixed> $used    The use.
	 * @phpstan-param Code_Use $used
	 */
	private function record( string $event, string $message, array $used ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				object_type: 'campaign',
				object_id: $used['campaign_id'],
				org_id: $used['org_id'],
				message: $message,
				context: array(
					'code_id'          => $used['code_id'],
					'list_price_minor' => $used['list_price_minor'],
					'price_minor'      => $used['price_minor'],
					'currency'         => $used['currency'],
				),
				actor_user_id: get_current_user_id()
			)
		);
	}

	/** A write that did not happen. */
	private static function not_saved(): WP_Error {
		return self::error( 'aggr_code_not_saved', __( 'The code could not be saved. Please try again.', 'aggressive-ads' ), 500 );
	}

	/**
	 * A refusal.
	 *
	 * @param string $code    Error code.
	 * @param string $message What to tell the person.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
