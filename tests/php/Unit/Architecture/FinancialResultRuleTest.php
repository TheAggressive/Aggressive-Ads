<?php
/**
 * Verifies both the refusal and the permitted result propagation.
 *
 * @package Aggressive\Ads\Tests
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Architecture;

use Aggressive\Ads\Tests\PHPStan\FinancialResultRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;

/**
 * Exercises the PHPStan guard with real inferred method types.
 *
 * @extends RuleTestCase<FinancialResultRule>
 */
final class FinancialResultRuleTest extends RuleTestCase {

	protected function getRule(): FinancialResultRule {
		return new FinancialResultRule();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_discarded_financial_result_is_refused(): void {
		$this->analyse(
			array( __DIR__ . '/fixtures/financial-result.php' ),
			array(
				array( 'Handle the financial operation result before acknowledging completion.', 18 ),
			)
		);
	}
}
