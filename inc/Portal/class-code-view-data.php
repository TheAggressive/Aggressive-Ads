<?php
/**
 * What the campaign page shows about its discount code.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Workflow\Campaign_Codes;

/**
 * The code panel's view model.
 *
 * The amounts are the ones recorded when the code was priced in, so the saving
 * shown always adds up to the total beside it.
 */
final class Code_View_Data {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Codes $codes The campaign's code.
	 */
	public function __construct( private readonly Campaign_Codes $codes ) {
	}

	/**
	 * The panel for one campaign.
	 *
	 * @param int $campaign_id Campaign being viewed.
	 * @return array{accepts: bool, code: string, prepaid: bool, dropped: string, list: string, saving: string}
	 */
	public function for_campaign( int $campaign_id ): array {
		$used   = $this->codes->summary( $campaign_id );
		$priced = null !== $used && ! $used['dropped'];

		return array(
			'accepts' => $this->codes->accepts_codes( $campaign_id ),
			'code'    => $priced ? self::spoken( $used ) : '',
			'prepaid' => $priced && $used['prepaid'],
			'dropped' => null !== $used && $used['dropped'] ? self::spoken( $used ) : '',
			'list'    => $priced ? Money::format( $used['list_minor'], $used['currency'] ) : '',
			'saving'  => $priced ? Money::format( $used['list_minor'] - $used['price_minor'], $used['currency'] ) : '',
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
