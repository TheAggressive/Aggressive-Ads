<?php
/**
 * The form of a prepaid code.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Prepaid_Code;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What is made, given out, typed back and stored.
 */
final class PrepaidCodeTest extends TestCase {

	public function test_every_bit_reaches_the_code(): void {
		$this->assertSame( '0000000000000000', Prepaid_Code::from_bytes( str_repeat( "\x00", 10 ) ) );
		$this->assertSame( 'ZZZZZZZZZZZZZZZZ', Prepaid_Code::from_bytes( str_repeat( "\xff", 10 ) ) );

		$seen = array();

		for ( $bit = 0; $bit < 80; $bit++ ) {
			$bytes                      = str_repeat( "\x00", 10 );
			$bytes[ intdiv( $bit, 8 ) ] = chr( 128 >> ( $bit % 8 ) );
			$seen[]                     = Prepaid_Code::from_bytes( $bytes );
		}

		$this->assertCount( 80, array_unique( $seen ) );
		$this->assertNotContains( '0000000000000000', $seen );
	}

	public function test_what_is_given_out_is_read_back(): void {
		for ( $i = 0; $i < 200; $i++ ) {
			$code = Prepaid_Code::from_bytes( random_bytes( Prepaid_Code::BYTES ) );

			$this->assertMatchesRegularExpression( '/\A[0-9A-Z]{4}(-[0-9A-Z]{4}){3}\z/', Prepaid_Code::display( $code ) );
			$this->assertSame( $code, Prepaid_Code::normalize( Prepaid_Code::display( $code ) ) );
		}
	}

	/**
	 * What people type, and the code it is.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function typed(): array {
		return array(
			'lower case'          => array( 'abcd-efgh-jkmn-pqrs', 'ABCDEFGHJKMNPQRS' ),
			'spaces for hyphens'  => array( " ABCD EFGH\tJKMN PQRS\n", 'ABCDEFGHJKMNPQRS' ),
			'letters as digits'   => array( 'oOiI-lL00-1111-2222', '0011110011112222' ),
			'too short'           => array( 'ABCD-EFGH-JKMN-PQR', '' ),
			'too long'            => array( 'ABCD-EFGH-JKMN-PQRST', '' ),
			'a letter never used' => array( 'ABCD-EFGH-JKMN-PQRU', '' ),
			'punctuation'         => array( "ABCD-EFGH-JKMN-PQR'", '' ),
			'not ASCII'           => array( 'ABCD-EFGH-JKMN-PQÉ', '' ),
			'nothing'             => array( '', '' ),
		);
	}

	#[DataProvider( 'typed' )]
	public function test_a_typed_code_is_read_one_way( string $typed, string $code ): void {
		$this->assertSame( $code, Prepaid_Code::normalize( $typed ) );
	}

	public function test_what_staff_see_is_never_taken_for_a_code_of_either_kind(): void {
		$masked = Prepaid_Code::masked( 'ABCDEFGHJKMNPQRS' );

		$this->assertSame( '****-PQRS', $masked );
		$this->assertSame( '', Prepaid_Code::normalize( $masked ) );
		$this->assertSame( '', Campaign_Code_Rules::normalize( $masked ) );
	}

	public function test_only_a_hash_is_stored(): void {
		$this->assertSame( hash( 'sha256', 'ABCDEFGHJKMNPQRS' ), Prepaid_Code::hash( 'ABCDEFGHJKMNPQRS' ) );
	}
}
