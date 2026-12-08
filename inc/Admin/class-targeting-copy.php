<?php
/**
 * The words of the targeting editor, shared by every screen that has one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

/**
 * Labels and help for editing `targeting_rules`.
 *
 * The review screen edits a line item's targeting and the package screen edits
 * the targeting a package presets; both are the same rule tree
 * (`Targeting_Rules`) read and written by `src/admin/shared/policy.ts`. One
 * source keeps a condition called the same thing on both, and one catalog
 * entry for translators.
 */
final class Targeting_Copy {

	/**
	 * The editor's strings, keyed as the shared client code reads them.
	 *
	 * @return array<string, string>
	 */
	public static function strings(): array {
		return array(
			'targetingRules'        => __( 'Who can see it', 'aggressive-ads' ),
			'targetingAdd'          => __( 'Add a condition', 'aggressive-ads' ),
			'targetingRemove'       => __( 'Remove condition', 'aggressive-ads' ),
			'targetingValueMissing' => __( 'Each condition needs a value.', 'aggressive-ads' ),
			'dimensionPageType'     => __( 'Page type', 'aggressive-ads' ),
			'dimensionCategory'     => __( 'Category', 'aggressive-ads' ),
			'dimensionTerm'         => __( 'Term', 'aggressive-ads' ),
			'dimensionSize'         => __( 'Ad size', 'aggressive-ads' ),
			'matchIs'               => __( 'is', 'aggressive-ads' ),
			'matchIsNot'            => __( 'is not', 'aggressive-ads' ),
			'matchIncludes'         => __( 'includes', 'aggressive-ads' ),
			'matchExcludes'         => __( 'does not include', 'aggressive-ads' ),
			'targetingHelp'         => __( 'Blank means everyone. A category is its slug. A term is taxonomy:slug, such as post_tag:news. A size is widthxheight, such as 300x250.', 'aggressive-ads' ),
			'policyRaw'             => __( 'This was saved in a shape the fields cannot show. Edit the JSON, or clear the box and save to start over.', 'aggressive-ads' ),
		);
	}
}
