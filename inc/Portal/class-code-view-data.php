<?php
/**
 * What the campaign page shows about its discount code and its price.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Workflow\Campaign_Codes;
use Aggressive\Ads\Workflow\Draft_Price;

/**
 * The code panel's view model.
 *
 * The amounts are the ones recorded when the code was priced in, or the ones
 * the campaign would carry once a moved price is accepted: the saving shown
 * always adds up to the total beside it.
 */
final class Code_View_Data {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Codes $codes  The campaign's code.
	 * @param Draft_Price    $prices Whether the package's price has moved.
	 */
	public function __construct(
		private readonly Campaign_Codes $codes,
		private readonly Draft_Price $prices
	) {
	}

	/**
	 * The panel for one campaign.
	 *
	 * @param int $campaign_id Campaign being viewed.
	 * @return array{accepts: bool, code: string, prepaid: bool, dropped: string, list: string, saving: string, change: array{from: string, to: string, to_minor: int, currency: string, direction: string, code_ends: bool}|null}
	 */
	public function for_campaign( int $campaign_id ): array {
		$used   = $this->codes->summary( $campaign_id );
		$priced = null !== $used && ! $used['dropped'];
		$change = $this->prices->change( $campaign_id );
		$list   = $priced ? $used['list_minor'] : 0;
		$price  = $priced ? $used['price_minor'] : 0;

		if ( $priced && null !== $change ) {
			$list  = $change['list_minor'];
			$price = $change['price_minor'];
		}

		$currency = $change['currency'] ?? ( $priced ? $used['currency'] : '' );

		return array(
			'accepts' => $this->codes->accepts_codes( $campaign_id ),
			'code'    => $priced ? self::spoken( $used ) : '',
			'prepaid' => $priced && $used['prepaid'],
			'dropped' => null !== $used && $used['dropped'] ? self::spoken( $used ) : '',
			'list'    => $priced ? Money::format( $list, $currency ) : '',
			'saving'  => $priced ? Money::format( $list - $price, $currency ) : '',
			'change'  => null === $change ? null : self::moved( $change ),
		);
	}

	/**
	 * A moved price, written out.
	 *
	 * @param array{from_minor: int, from_currency: string, price_minor: int, currency: string, code_ends: bool} $change What moved.
	 * @return array{from: string, to: string, to_minor: int, currency: string, direction: string, code_ends: bool}
	 */
	private static function moved( array $change ): array {
		return array(
			'from'      => Money::format( $change['from_minor'], $change['from_currency'] ),
			'to'        => Money::format( $change['price_minor'], $change['currency'] ),
			'to_minor'  => $change['price_minor'],
			'currency'  => $change['currency'],
			'direction' => match ( true ) {
				// Two currencies cannot be compared, so neither is called higher.
				$change['from_currency'] !== $change['currency'] => '',
				$change['price_minor'] > $change['from_minor']   => 'up',
				default                                          => 'down',
			},
			'code_ends' => $change['code_ends'],
		);
	}

	/**
	 * A code as it is written in a sentence: a prepaid one by its last four
	 * characters, which is all that is kept of it.
	 *
	 * @param array{code: string, prepaid: bool} $used Summary.
	 */
	private static function spoken( array $used ): string {
		return $used['prepaid'] ? substr( $used['code'], -4 ) : $used['code'];
	}
}
