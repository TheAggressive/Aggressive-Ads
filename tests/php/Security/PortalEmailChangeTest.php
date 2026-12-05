<?php
/**
 * Portal-owned email change security.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Security;

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\View_Data;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Email_Change;
use Aggressive\Ads\Tests\Redirect_Trap;
use Aggressive\Ads\Portal\Email_Change_Actions;
use WP_UnitTestCase;

/**
 * Pins token issue, confirm, cancel and non-enumeration around email change.
 */
final class PortalEmailChangeTest extends WP_UnitTestCase {
	use Redirect_Trap;

	/**
	 * Email-change workflow.
	 *
	 * @var Email_Change
	 */
	private Email_Change $changes;

	/**
	 * User persistence.
	 *
	 * @var User_Repository
	 */
	private User_Repository $users;

	/**
	 * Portal view data.
	 *
	 * @var View_Data
	 */
	private View_Data $view;

	/**
	 * Captured mail.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mail = array();

	/** Capture transactional messages. */
	public function set_up(): void {
		parent::set_up();

		$container     = Plugin::instance()->container();
		$this->changes = $container->get( Email_Change::class );
		$this->users   = $container->get( User_Repository::class );
		$this->view    = $container->get( View_Data::class );
		$this->mail    = array();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/** Restore mail filter. */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Parameter.
	 *
	 * @param null|bool            $short_circuit Earlier short-circuit.
	 * @param array<string, mixed> $mail          Mail args.
	 */
	public function capture_mail( null|bool $short_circuit, array $mail ): bool {
		$this->mail[] = $mail;

		return true;
	}

	/** Create a portal-capable advertiser. */
	private function make_advertiser( string $email ): int {
		$user_id = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_email' => $email,
				'user_login' => 'aggr_' . wp_generate_password( 12, false, false ),
			)
		);

		return $user_id;
	}

	/** Extract the raw token from the confirmation mail. */
	private function token_from_mail(): string {
		$this->assertNotEmpty( $this->mail );
		$this->assertMatchesRegularExpression( '/[?&]key=([A-Za-z0-9_-]{43})/', (string) $this->mail[0]['message'] );
		preg_match( '/[?&]key=([A-Za-z0-9_-]{43})/', (string) $this->mail[0]['message'], $matches );

		return $matches[1];
	}

	/** A request stores only a hash and mails a portal confirmation URL. */
	public function test_request_stores_hash_and_mails_portal_url(): void {
		$user_id = $this->make_advertiser( 'current@example.test' );

		$this->assertTrue( $this->changes->request( $user_id, 'next@example.test' ) );

		$pending = $this->users->email_change( $user_id );
		$this->assertIsArray( $pending );
		$this->assertSame( 'next@example.test', $pending['new_email'] );
		$this->assertSame( 64, strlen( $pending['token_hash'] ) );
		$this->assertStringNotContainsString( $this->token_from_mail(), (string) wp_json_encode( $pending ) );
		$this->assertStringContainsString( '/advertiser/confirm-email/', (string) $this->mail[0]['message'] );
		$this->assertStringNotContainsString( 'profile.php', (string) $this->mail[0]['message'] );
	}

	/** Confirmation requires the owning session and is single-use. */
	public function test_confirm_requires_owner_session_and_is_single_use(): void {
		$user_id = $this->make_advertiser( 'owner@example.test' );
		$other   = $this->make_advertiser( 'other@example.test' );
		$this->assertTrue( $this->changes->request( $user_id, 'confirmed@example.test' ) );
		$token = $this->token_from_mail();
		$login = (string) get_userdata( $user_id )->user_login;

		$denied = $this->changes->confirm( $other, $login, $token );
		$this->assertWPError( $denied );
		$this->assertSame( 'aggr_invalid_email_change', $denied->get_error_code() );
		$this->assertSame( 'owner@example.test', strtolower( (string) get_userdata( $user_id )->user_email ) );

		$this->assertTrue( $this->changes->confirm( $user_id, $login, $token ) );
		$this->assertSame( 'confirmed@example.test', strtolower( (string) get_userdata( $user_id )->user_email ) );
		$this->assertNull( $this->users->email_change( $user_id ) );

		$replay = $this->changes->confirm( $user_id, $login, $token );
		$this->assertWPError( $replay );
		$this->assertSame( 'aggr_invalid_email_change', $replay->get_error_code() );
	}

	/** Taken addresses are suppressed without revealing the collision. */
	public function test_taken_address_is_suppressed_without_mail(): void {
		$this->make_advertiser( 'taken@example.test' );
		$user_id = $this->make_advertiser( 'seeker@example.test' );

		$this->assertTrue( $this->changes->request( $user_id, 'taken@example.test' ) );
		$this->assertSame( array(), $this->mail );
		$this->assertSame( 'taken@example.test', $this->users->email_change( $user_id )['new_email'] );
	}

	/** A later account read must not undo the request's non-enumerating response. */
	public function test_email_availability_is_not_revealed_by_pending_view_state(): void {
		$this->make_advertiser( 'occupied@example.test' );
		$user_id = $this->make_advertiser( 'requester@example.test' );
		wp_set_current_user( $user_id );
		foreach ( array( 'unused@example.test', 'occupied@example.test' ) as $email ) {
			$this->assertTrue( $this->changes->request( $user_id, $email ) );
			$this->assertSame( $email, $this->view->account()['pending_email'], 'Pending state disclosed whether the address has an account.' );
			$this->assertSame( 'requester@example.test', get_userdata( $user_id )->user_email );
			$this->assertTrue( $this->changes->cancel( $user_id ) );
		}
	}

	/** Mail failure must not distinguish an available address from a suppressed one. */
	public function test_email_availability_stays_opaque_when_mail_fails(): void {
		$this->make_advertiser( 'occupied@example.test' );
		$user_id = $this->make_advertiser( 'requester@example.test' );
		wp_set_current_user( $user_id );
		add_filter( 'pre_wp_mail', '__return_false', 20 );
		try {
			foreach ( array( 'unused@example.test', 'occupied@example.test' ) as $email ) {
				$this->assertTrue( $this->changes->request( $user_id, $email ) );
				$this->assertSame( $email, $this->view->account()['pending_email'] );
				$this->assertTrue( $this->changes->cancel( $user_id ) );
			}
			$events = Plugin::instance()->container()->get( \Aggressive\Ads\Repository\Audit_Repository::class )->for_object( 'user', $user_id, 0 );
			$failed = array_values( array_filter( $events, static fn ( array $event ): bool => 'portal.email_change_mail_failed' === $event['event'] ) );
			$this->assertCount( 1, $failed );
			$this->assertSame( 'failed', $failed[0]['outcome'] );
		} finally {
			remove_filter( 'pre_wp_mail', '__return_false', 20 );
		}
	}

	/** The form redirect and the account notice preserve the same opaque receipt. */
	public function test_email_request_form_and_notice_do_not_disclose_availability(): void {
		$this->make_advertiser( 'occupied@example.test' );
		$user_id = $this->make_advertiser( 'requester@example.test' );
		wp_set_current_user( $user_id );
		try {
			foreach ( array( false, true ) as $mail_failure ) {
				if ( $mail_failure ) {
					add_filter( 'pre_wp_mail', '__return_false', 20 );
				}
				foreach ( array( 'unused@example.test', 'occupied@example.test' ) as $email ) {
					$request   = array(
						'new_email' => $email,
						'_wpnonce'  => wp_create_nonce( Email_Change_Actions::REQUEST_ACTION ),
					);
					$_POST     = $request;
					$_REQUEST  = $request;
					$redirects = $this->trap_redirects( static fn () => do_action( 'admin_post_' . Email_Change_Actions::REQUEST_ACTION ) );
					$this->assertCount( 1, $redirects );
					parse_str( (string) wp_parse_url( $redirects[0], PHP_URL_QUERY ), $query );
					$_GET = $query;
					$this->assertSame( 'email_requested', Email_Change_Actions::account_notice() );
					$this->assertSame( $email, $this->view->account()['pending_email'] );
				}
			}
		} finally {
			remove_filter( 'pre_wp_mail', '__return_false', 20 );
			$_POST    = array();
			$_GET     = array();
			$_REQUEST = array();
		}
	}

	/** Cancel clears pending state; view data exposes it only while fresh. */
	public function test_cancel_and_pending_view_data(): void {
		$user_id = $this->make_advertiser( 'view@example.test' );
		$this->assertTrue( $this->changes->request( $user_id, 'pending@example.test' ) );

		wp_set_current_user( $user_id );
		$data = $this->view->account();
		$this->assertSame( 'pending@example.test', $data['pending_email'] );

		$this->assertTrue( $this->changes->cancel( $user_id ) );
		$this->assertNull( $this->users->email_change( $user_id ) );
		$this->assertSame( '', $this->view->account()['pending_email'] );
	}

	/** Details save still cannot set email even after email change exists. */
	public function test_account_save_still_cannot_set_email(): void {
		$user_id = $this->make_advertiser( 'locked@example.test' );
		$actions = Plugin::instance()->container()->get( \Aggressive\Ads\Portal\Account_Actions::class );

		$this->assertTrue(
			$actions->process_save(
				$user_id,
				array(
					'display_name' => 'Locked User',
					'first_name'   => 'Locked',
					'last_name'    => 'User',
					'user_email'   => 'hijack@example.test',
					'email'        => 'hijack@example.test',
					'role'         => 'administrator',
				)
			)
		);

		$user = get_userdata( $user_id );
		$this->assertSame( 'locked@example.test', strtolower( (string) $user->user_email ) );
		$this->assertContains( Roles::ADVERTISER, $user->roles );
		$this->assertNotContains( 'administrator', $user->roles );
	}
}
