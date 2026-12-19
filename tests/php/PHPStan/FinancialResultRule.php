<?php
/**
 * Detects discarded financial persistence errors using PHPStan's resolved types.
 *
 * @package Aggressive\Ads\Tests
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\PHPStan;

use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Workflow\Credit_Notes;
use Aggressive\Ads\Workflow\Ledger;
use Aggressive\Ads\Workflow\Stripe_Events;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeUtils;

/**
 * A standalone call returning WP_Error from a financial workflow discards
 * the information its caller needs to decide whether the operation finished.
 *
 * @implements Rule<Expression>
 */
final class FinancialResultRule implements Rule {

	/**
	 * Analyses standalone expression statements.
	 *
	 * @return class-string<Expression>
	 */
	public function getNodeType(): string {
		return Expression::class;
	}

	/**
	 * Checks the inferred result of each financial method call.
	 *
	 * @param Node  $node Statement.
	 * @param Scope $scope Inferred types.
	 * @return list<\PHPStan\Rules\IdentifierRuleError>
	 */
	public function processNode( Node $node, Scope $scope ): array {
		$call = $node->expr;

		if ( ! $call instanceof MethodCall ) {
			return array();
		}

		$financial = array( Ledger::class, Money_Movement_Repository::class, Credit_Notes::class, Stripe_Events::class );

		if ( array() === array_intersect( $financial, $scope->getType( $call->var )->getObjectClassNames() ) ) {
			return array();
		}

		foreach ( TypeUtils::flattenTypes( $scope->getType( $call ) ) as $type ) {
			if ( in_array( 'WP_Error', $type->getObjectClassNames(), true ) ) {
				return array( RuleErrorBuilder::message( 'Handle the financial operation result before acknowledging completion.' )->identifier( 'aggr.financialResult' )->build() );
			}
		}

		return array();
	}
}
