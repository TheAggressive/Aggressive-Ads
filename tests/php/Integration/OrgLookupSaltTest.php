<?php
/**
 * Organization lookup keys and the salt they are derived from.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Repository\Org_Access_Repository;
use WP_UnitTestCase;

/**
 * Organization lookup keys survive an auth salt rotation.
 *
 * Auth salts rotate, deliberately or when a database is restored into a site
 * with different keys. A lookup key derived from them would stop matching
 * stored rows: an organization could never be renamed again, and
 * duplicate-name detection would silently stop detecting anything.
 */
final class OrgLookupSaltTest extends WP_UnitTestCase {

	/**
	 * Registry under test.
	 *
	 * @var Org_Access_Repository
	 */
	private Org_Access_Repository $access;

	/**
	 * Organization the identity row belongs to.
	 *
	 * @var int
	 */
	private int $org_id = 0;

	/**
	 * Starts from a genuinely new table.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->access = new Org_Access_Repository();
		$this->access->drop_table();
		$this->access->install_table();

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'  => 'aggr_org',
				'post_title' => 'REINDEX SUBJECT',
			)
		);
	}

	/**
	 * Replaces a row's key with one this site can never recompute.
	 *
	 * This is what a salt rotation leaves behind: the plaintext columns are
	 * intact and the key beside them is meaningless.
	 *
	 * @param int $row_id Registry row id.
	 * @return void
	 */
	private function orphan_key( int $row_id ): void {
		global $wpdb;

		$wpdb->update(
			$this->access->table_name(),
			array( 'active_key' => str_repeat( 'f', 64 ) ),
			array( 'id' => $row_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * The id of the single identity row.
	 *
	 * @return int
	 */
	private function identity_row_id(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE kind = %s LIMIT 1',
				$this->access->table_name(),
				Org_Access_Repository::KIND_IDENTITY
			)
		);
	}

	/**
	 * One row's stored columns.
	 *
	 * @param int $row_id Registry row id.
	 * @return array<string, string>
	 */
	private function row( int $row_id ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT active_key, token_hash, canonical_name FROM %i WHERE id = %d',
				$this->access->table_name(),
				$row_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? array_map( 'strval', $row ) : array();
	}

	/**
	 * One row's active_key.
	 *
	 * @param int $row_id Registry row id.
	 * @return string
	 */
	private function active_key_of( int $row_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT active_key FROM %i WHERE id = %d',
				$this->access->table_name(),
				$row_id
			)
		);
	}

	/**
	 * An organization holding no identity row can still be renamed.
	 *
	 * Rows predating the registry, imported sites and seeded fixtures all
	 * produce this state, and refusing it made those organizations permanently
	 * unrenameable under an error blaming an entry that was never written.
	 */
	public function test_rename_registers_an_identity_that_was_never_written(): void {
		// Assert the fixture is the state under test before asserting on it.
		$this->assertSame( 0, $this->identity_row_id() );

		$result = $this->access->rename_identity( $this->org_id, 'REINDEX SUBJECT', 'RENAMED SUBJECT' );

		$this->assertTrue( true === $result );
		$this->assertSame( $this->org_id, $this->access->org_id_for_canonical( 'RENAMED SUBJECT' ) );
	}

	/**
	 * A name another organization holds is still refused.
	 *
	 * The negative half. Self-healing a missing registration must not become a
	 * way to take a name that is already taken.
	 */
	public function test_self_heal_cannot_claim_a_name_another_organization_holds(): void {
		$other = (int) self::factory()->post->create(
			array(
				'post_type'  => 'aggr_org',
				'post_title' => 'ALREADY TAKEN',
			)
		);

		$this->assertTrue( true === $this->access->register_identity( $other, 'ALREADY TAKEN' ) );
		$this->assertSame( 0, $this->identity_row_count_for( $this->org_id ) );

		$result = $this->access->rename_identity( $this->org_id, 'REINDEX SUBJECT', 'ALREADY TAKEN' );

		$this->assertInstanceOf( \WP_Error::class, $result );

		// And the name must still belong to whoever held it.
		$this->assertSame( $other, $this->access->org_id_for_canonical( 'ALREADY TAKEN' ) );
	}

	/**
	 * An organization registered under some other name is still refused.
	 *
	 * The guard must keep meaning something: only a *missing* registration is
	 * repaired, never a contradictory one.
	 */
	public function test_rename_refuses_when_registered_under_another_name(): void {
		$this->assertTrue( true === $this->access->register_identity( $this->org_id, 'REGISTERED NAME' ) );

		$result = $this->access->rename_identity( $this->org_id, 'SOME OTHER NAME', 'THIRD NAME' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'aggr_org_identity_mismatch', $result->get_error_code() );
		$this->assertSame( 0, $this->access->org_id_for_canonical( 'THIRD NAME' ) );
	}

	/**
	 * Active identity rows held by one organization.
	 *
	 * @param int $org_id Organization id.
	 * @return int
	 */
	private function identity_row_count_for( int $org_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE org_id = %d AND kind = %s',
				$this->access->table_name(),
				$org_id,
				Org_Access_Repository::KIND_IDENTITY
			)
		);
	}

	/**
	 * Lookup keys survive an auth-salt rotation, which is the entire point.
	 *
	 * Simulated the way a real rotation presents: `wp_salt( 'auth' )` returns a
	 * different value, and nothing else about the row changes.
	 */
	public function test_lookup_survives_an_auth_salt_rotation(): void {
		$this->assertTrue( true === $this->access->register_identity( $this->org_id, 'REINDEX SUBJECT' ) );

		$rotate = static fn (): string => 'a-completely-different-auth-salt';
		add_filter( 'salt', $rotate, 10, 0 );

		try {
			$this->assertSame(
				$this->org_id,
				$this->access->org_id_for_canonical( 'REINDEX SUBJECT' ),
				'A rotated auth salt must not orphan the lookup index.'
			);
		} finally {
			remove_filter( 'salt', $rotate, 10 );
		}
	}
	/** Unavailable option reads cannot create an identity keyed by unpersisted randomness. */
	public function test_lookup_storage_failure_refuses_identity_and_recovers(): void {
		$unavailable = static fn (): string => '';
		add_filter( 'pre_option_' . Org_Access_Repository::LOOKUP_SALT_OPTION, $unavailable );
		try {
			$result = $this->access->register_identity( $this->org_id, 'REINDEX SUBJECT' );
			$this->assertWPError( $result );
			$this->assertSame( 'aggr_org_access_unavailable', $result->get_error_code() );
			$this->assertSame( 0, $this->identity_row_count_for( $this->org_id ) );
		} finally {
			remove_filter( 'pre_option_' . Org_Access_Repository::LOOKUP_SALT_OPTION, $unavailable );
		}
		$this->assertTrue( $this->access->register_identity( $this->org_id, 'REINDEX SUBJECT' ) );
		$this->assertSame( $this->org_id, $this->access->org_id_for_canonical( 'REINDEX SUBJECT' ) );
	}

	/** Corrupt stored option types refuse before mutation rather than casting or replacing the key. */
	public function test_malformed_lookup_salt_refuses_identity_without_replacing_it(): void {
		update_option( Org_Access_Repository::LOOKUP_SALT_OPTION, new \stdClass() );
		$result = $this->access->register_identity( $this->org_id, 'REINDEX SUBJECT' );
		$this->assertWPError( $result );
		$this->assertSame( 'aggr_org_access_unavailable', $result->get_error_code() );
		$this->assertSame( 0, $this->identity_row_count_for( $this->org_id ) );
		$this->assertInstanceOf( \stdClass::class, get_option( Org_Access_Repository::LOOKUP_SALT_OPTION ) );
	}
	/** Invitation writes refuse unavailable lookup storage and recover without an orphaned pending row. */
	public function test_lookup_storage_failure_refuses_invitation_and_recovers(): void {
		$unavailable = static fn (): string => '';
		add_filter( 'pre_option_' . Org_Access_Repository::LOOKUP_SALT_OPTION, $unavailable );
		try {
			$result = $this->access->create_invite( $this->org_id, 'invite@example.test', 1 );
			$this->assertWPError( $result );
			$this->assertSame( 'aggr_org_access_unavailable', $result->get_error_code() );
			$this->assertSame( array(), $this->access->pending_for_org( $this->org_id ) );
		} finally {
			remove_filter( 'pre_option_' . Org_Access_Repository::LOOKUP_SALT_OPTION, $unavailable );
		}
		$result = $this->access->create_invite( $this->org_id, 'invite@example.test', 1 );
		$this->assertIsArray( $result );
		$this->assertIsArray( $this->access->invitation( $result['token'], 'invite@example.test' ) );
	}
}
