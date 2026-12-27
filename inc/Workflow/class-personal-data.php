<?php
/**
 * Personal-data export, erasure and the suggested privacy text.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Personal_Data_Repository;
use Aggressive\Ads\Repository\User_Repository;
use WP_Error;

/**
 * Answers WordPress's own privacy tools for what this plugin stores.
 *
 * Core owns the request: who may make one, the confirmation email, the file and
 * its expiry. This supplies the rows, and removes the ones that are only about
 * the person.
 *
 * **Erasure keeps the publisher's business records and says so.** Messages,
 * proposals and the activity log are evidence of what was agreed and who
 * approved it, and belong to the organization as much as to the person. The
 * administrator is told what stayed and what they can still do about it,
 * because a result that only reported the deletions would read as everything
 * being gone. docs/personal-data.md lists every store and which rule it follows.
 */
final class Personal_Data implements Service {

	/** Prefix of the ids registered with core. */
	private const ID = 'aggressive-ads';

	/**
	 * Constructor.
	 *
	 * @param Personal_Data_Repository $records       Person-keyed rows.
	 * @param User_Repository          $users         Accounts and their metadata.
	 * @param Org_Repository           $organizations Memberships and names.
	 * @param Settings                 $settings      Retention, for the policy text.
	 */
	public function __construct(
		private readonly Personal_Data_Repository $records,
		private readonly User_Repository $users,
		private readonly Org_Repository $organizations,
		private readonly Settings $settings
	) {
	}

	/** Registers with core's privacy tools. */
	public function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'suggest_policy' ) );
	}

	/**
	 * One exporter per kind of record, so core pages through each on its own.
	 *
	 * @param array<string, mixed> $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public function register_exporters( array $exporters ): array {
		foreach ( self::groups() as $group => $label ) {
			$exporters[ self::ID . '-' . $group ] = array(
				'exporter_friendly_name' => $label,
				'callback'               => fn ( string $email, int $page = 1 ): array|WP_Error => $this->export( $group, $email, $page ),
			);
		}

		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array<string, mixed> $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Advertising records', 'aggressive-ads' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Erases what is only about the person, and reports what stays.
	 *
	 * Core calls this again until it says it is done. A failure is returned as
	 * an error, which core shows the administrator and lets them retry; every
	 * step can safely run twice.
	 *
	 * @param string $email Address the request is about.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}|WP_Error
	 */
	public function erase( string $email ): array|WP_Error {
		$user_id = $this->user_id( $email );
		$access  = $this->records->erase_access( $email, $user_id );

		if ( is_wp_error( $access ) ) {
			return $access;
		}

		if ( $access >= Personal_Data_Repository::PER_PAGE ) {
			return array(
				'items_removed'  => true,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => false,
			);
		}

		$account = $this->erase_account( $user_id );

		if ( is_wp_error( $account ) ) {
			return $account;
		}

		$kept = $this->kept( $email, $user_id );

		if ( is_wp_error( $kept ) ) {
			return $kept;
		}

		return array(
			'items_removed'  => $access > 0 || $account,
			'items_retained' => array() !== $kept,
			'messages'       => $kept,
			'done'           => true,
		);
	}

	/** Suggests text for the site's privacy policy. */
	public function suggest_policy(): void {
		$days  = $this->settings->retention_days();
		$until = sprintf(
			/* translators: %s: number of days. */
			_n( 'These records are deleted after %s day.', 'These records are deleted after %s days.', $days, 'aggressive-ads' ),
			number_format_i18n( $days )
		);

		$paragraphs = array(
			__( 'When an advertisement on this site is shown, seen or clicked, we record the time, the advertisement and a code made from your IP address. The code changes every day, so it cannot be used to follow you from one day to the next. We do not store the address itself, and we do not set cookies for advertising.', 'aggressive-ads' ) . ' ' . __( 'If an advertiser tells us that a click led to a sale or a sign-up, we also record that and the reference they gave it.', 'aggressive-ads' ) . ' ' . $until,
			__( 'If you advertise with us, we also store the organizations you belong to, invitations sent to your email address, the messages and proposals you write or answer, your report settings, and a log of what you do in the advertiser portal.', 'aggressive-ads' ),
			__( 'If we invoice your organization online, its name and its owner’s email address are sent to Stripe, which handles the payment.', 'aggressive-ads' ),
		);

		wp_add_privacy_policy_content( __( 'Aggressive Ads', 'aggressive-ads' ), '<p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>' );
	}

	/**
	 * One page of one kind of record, in core's shape.
	 *
	 * @param string $group Key of `groups()`.
	 * @param string $email Address the request is about.
	 * @param int    $page  Page, from 1.
	 * @return array{data: list<array<string, mixed>>, done: bool}|WP_Error
	 */
	private function export( string $group, string $email, int $page ): array|WP_Error {
		$rows = $this->rows( $group, $email, $this->user_id( $email ), $page );

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$data = array();

		foreach ( $rows as $row ) {
			$fields = array();

			foreach ( $this->describe( $group, $row ) as $name => $value ) {
				if ( '' !== $value ) {
					$fields[] = array(
						'name'  => $name,
						'value' => esc_html( $value ),
					);
				}
			}

			$data[] = array(
				'group_id'    => self::ID . '-' . $group,
				'group_label' => self::groups()[ $group ],
				'item_id'     => self::ID . '-' . $group . '-' . $row['id'],
				'data'        => $fields,
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < Personal_Data_Repository::PER_PAGE,
		);
	}

	/**
	 * The kinds of record exported.
	 *
	 * @return array<string, string> Key to heading.
	 */
	private static function groups(): array {
		return array(
			'account'   => __( 'Advertising account', 'aggressive-ads' ),
			'access'    => __( 'Advertising invitations and access requests', 'aggressive-ads' ),
			'reports'   => __( 'Advertising report emails', 'aggressive-ads' ),
			'messages'  => __( 'Advertising messages', 'aggressive-ads' ),
			'quotes'    => __( 'Advertising quote requests', 'aggressive-ads' ),
			'proposals' => __( 'Advertising proposal answers', 'aggressive-ads' ),
			'activity'  => __( 'Advertising activity', 'aggressive-ads' ),
		);
	}

	/**
	 * Reads one page of a group.
	 *
	 * Only an invitation can be about somebody with no account; everything else
	 * is keyed by one, so without it there is nothing to look up.
	 *
	 * @param string $group   Key of `groups()`.
	 * @param string $email   Address the request is about.
	 * @param int    $user_id Their account, or 0.
	 * @param int    $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	private function rows( string $group, string $email, int $user_id, int $page ): array|WP_Error {
		if ( 'access' === $group ) {
			return $this->records->access( $email, $user_id, $page );
		}

		if ( 0 === $user_id ) {
			return array();
		}

		return match ( $group ) {
			'account'   => $this->account_rows( $user_id ),
			'reports'   => $this->records->reports( $user_id, $page ),
			'messages'  => $this->records->messages( $user_id, $page ),
			'quotes'    => $this->records->quote_requests( $user_id, $page ),
			'proposals' => $this->records->proposal_answers( $user_id, $page ),
			'activity'  => $this->records->activity( $user_id, $page ),
			default     => array(),
		};
	}

	/**
	 * The account's memberships and any unfinished email change, as one row.
	 *
	 * @param int $user_id Account.
	 * @return list<array<string, string>>
	 */
	private function account_rows( int $user_id ): array {
		$organizations = array_map(
			fn ( int $org_id ): string => $this->organizations->name( $org_id ),
			$this->organizations->org_ids_for_user( $user_id )
		);
		$new_email     = $this->users->email_change( $user_id )['new_email'] ?? '';

		if ( array() === $organizations && '' === $new_email ) {
			return array();
		}

		return array(
			array(
				'id'            => (string) $user_id,
				'organizations' => implode( ', ', $organizations ),
				'new_email'     => $new_email,
			),
		);
	}

	/**
	 * A row as the labelled values a person reads.
	 *
	 * @param string                $group Key of `groups()`.
	 * @param array<string, string> $row   Stored row.
	 * @return array<string, string> Label to value; empty values are left out.
	 */
	private function describe( string $group, array $row ): array {
		$date         = __( 'Date', 'aggressive-ads' );
		$organization = __( 'Organization', 'aggressive-ads' );

		return match ( $group ) {
			'account'   => array(
				__( 'Organizations', 'aggressive-ads' ) => $row['organizations'],
				__( 'New email address waiting to be confirmed', 'aggressive-ads' ) => $row['new_email'],
			),
			'access'    => array(
				$organization                           => $this->organizations->name( (int) $row['org_id'] ),
				__( 'Type', 'aggressive-ads' )          => $row['kind'],
				__( 'Status', 'aggressive-ads' )        => $row['status'],
				__( 'Email address', 'aggressive-ads' ) => $row['email'],
				$date                                   => self::date( $row['created_at_ts'] ),
			),
			'reports'   => array(
				$organization                       => $this->organizations->name( (int) $row['org_id'] ),
				__( 'How often', 'aggressive-ads' ) => $row['cadence'],
				__( 'Time zone', 'aggressive-ads' ) => $row['timezone'],
			),
			'messages'  => array(
				__( 'Campaign number', 'aggressive-ads' ) => $row['campaign_id'],
				__( 'Message', 'aggressive-ads' )         => $row['body'],
				$date                                     => self::date( $row['created_at_ts'] ),
			),
			'quotes'    => array(
				$organization                  => $this->organizations->name( (int) $row['org_id'] ),
				__( 'Note', 'aggressive-ads' ) => $row['request_note'],
				$date                          => self::date( $row['created_at_ts'] ),
			),
			'proposals' => array(
				__( 'Proposal number', 'aggressive-ads' ) => $row['proposal_id'],
				__( 'Answer', 'aggressive-ads' )          => $row['decision'],
				__( 'Note', 'aggressive-ads' )            => $row['decision_note'],
				$date                                     => self::date( $row['decided_at_ts'] ),
			),
			'activity'  => array(
				__( 'Action', 'aggressive-ads' ) => $row['event'],
				__( 'Result', 'aggressive-ads' ) => $row['outcome'],
				__( 'Code made from the IP address', 'aggressive-ads' ) => $row['actor_ip_hash'],
				$date                            => self::date( $row['created_at_ts'] ),
			),
			default     => array(),
		};
	}

	/**
	 * Erases settings and unfinished changes attached to an account.
	 *
	 * @param int $user_id Account, or 0.
	 * @return bool|WP_Error Whether anything was there.
	 */
	private function erase_account( int $user_id ): bool|WP_Error {
		if ( 0 === $user_id ) {
			return false;
		}

		$reports = $this->records->erase_reports( $user_id );

		if ( is_wp_error( $reports ) ) {
			return $reports;
		}

		$had_change = null !== $this->users->email_change( $user_id );
		$this->users->clear_email_change( $user_id );

		return $reports > 0 || $had_change;
	}

	/**
	 * What erasure left behind, and what the administrator can do about it.
	 *
	 * @param string $email   Address the request is about.
	 * @param int    $user_id Their account, or 0.
	 * @return list<string>|WP_Error
	 */
	private function kept( string $email, int $user_id ): array|WP_Error {
		$reasons = array(
			'access'    => __( 'An access request is being decided and was kept. Run the erasure again in an hour.', 'aggressive-ads' ),
			'account'   => __( 'Organization membership was kept. Remove the person on the Organizations screen.', 'aggressive-ads' ),
			'messages'  => __( 'Campaign messages were kept as a record of what was agreed. Staff can remove the text of a message on its campaign.', 'aggressive-ads' ),
			'quotes'    => __( 'Quote requests were kept as sales records.', 'aggressive-ads' ),
			'proposals' => __( 'Answers to proposals were kept as proof of what was agreed.', 'aggressive-ads' ),
			'activity'  => __( 'The advertising activity log was kept as a security record. It has no email or IP addresses in it.', 'aggressive-ads' ),
		);
		$kept    = array();

		foreach ( $reasons as $group => $reason ) {
			$rows = $this->rows( $group, $email, $user_id, 1 );

			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			if ( array() !== $rows ) {
				$kept[] = $reason;
			}
		}

		$notes = $user_id > 0 ? $this->records->wrote_internal_notes( $user_id ) : false;

		if ( is_wp_error( $notes ) ) {
			return $notes;
		}

		if ( $notes ) {
			$kept[] = __( 'Staff-only campaign notes this person wrote were kept. They are left out of the export because they are about somebody else.', 'aggressive-ads' );
		}

		return $kept;
	}

	/**
	 * The account behind an address.
	 *
	 * @param string $email Address the request is about.
	 */
	private function user_id( string $email ): int {
		return (int) ( $this->users->by_email( $email )->ID ?? 0 );
	}

	/**
	 * A stored time, in UTC as core writes its own exports.
	 *
	 * @param string $timestamp Unix timestamp.
	 */
	private static function date( string $timestamp ): string {
		return (int) $timestamp > 0 ? gmdate( 'Y-m-d H:i:s', (int) $timestamp ) . ' UTC' : '';
	}
}
