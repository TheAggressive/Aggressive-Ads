<?php
/**
 * Publisher workflow service wiring.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads;

use Aggressive\Ads\Notification\Message_Mailer;
use Aggressive\Ads\Notification\Notification_Delivery;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Rate_Limiter;
use Aggressive\Ads\Workflow\Campaign_Bulk_Actions;
use Aggressive\Ads\Workflow\Campaign_Copier;
use Aggressive\Ads\Workflow\Campaign_Editor;
use Aggressive\Ads\Workflow\Campaign_Messages;
use Aggressive\Ads\Workflow\Campaign_Owners;
use Aggressive\Ads\Workflow\Campaign_Renewals;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Renewal_Approval_Guard;

/**
 * Registers the P20 publisher workflow services.
 *
 * Kept apart from Service_Registrar, as billing's are, so the phase's wiring
 * reads as one unit and neither file trips the length gate.
 */
final class Publisher_Service_Registrar {

	/**
	 * Registers the publisher workflow services.
	 *
	 * @param Service_Container $container The container.
	 */
	public function register( Service_Container $container ): void {
		$container->register(
			Campaign_Message_Repository::class,
			static fn (): Campaign_Message_Repository => new Campaign_Message_Repository()
		);

		$container->register(
			Campaign_Messages::class,
			static fn ( Service_Container $c ): Campaign_Messages => new Campaign_Messages(
				$c->get( Campaign_Message_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( Rate_Limiter::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Message_Actions::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Message_Actions => new \Aggressive\Ads\Portal\Message_Actions(
				$c->get( Campaign_Messages::class )
			)
		);

		$container->register(
			Message_Mailer::class,
			static fn ( Service_Container $c ): Message_Mailer => new Message_Mailer(
				$c->get( Campaign_Message_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( User_Repository::class ),
				$c->get( Audit_Repository::class ),
				$c->get( Notification_Delivery::class ),
				$c->get( Campaign_Owners::class )
			)
		);

		$container->register(
			Campaign_Owners::class,
			static fn ( Service_Container $c ): Campaign_Owners => new Campaign_Owners(
				$c->get( Campaign_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			Renewal_Repository::class,
			static fn (): Renewal_Repository => new Renewal_Repository()
		);

		$container->register(
			Renewal_Approval_Guard::class,
			static fn ( Service_Container $c ): Renewal_Approval_Guard => new Renewal_Approval_Guard(
				$c->get( Renewal_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Creative_Repository::class ),
				$c->get( Campaign_Message_Repository::class )
			)
		);

		$container->register(
			Campaign_Renewals::class,
			static fn ( Service_Container $c ): Campaign_Renewals => new Campaign_Renewals(
				$c->get( Renewal_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( Campaign_Copier::class ),
				$c->get( Campaign_Editor::class ),
				$c->get( Campaign_State_Machine::class ),
				$c->get( Campaign_Owners::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Make_Good_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Calendar_View_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Calendar_View_Data => new \Aggressive\Ads\Portal\Calendar_View_Data(
				$c->get( \Aggressive\Ads\Repository\Forecast_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Reservation_Repository::class ),
				$c->get( \Aggressive\Ads\Admin\Forecast_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Renewal_View_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Renewal_View_Data => new \Aggressive\Ads\Portal\Renewal_View_Data(
				$c->get( Campaign_Renewals::class ),
				$c->get( Renewal_Repository::class ),
				$c->get( Campaign_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Renewal_Actions::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Renewal_Actions => new \Aggressive\Ads\Portal\Renewal_Actions(
				$c->get( Campaign_Renewals::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Rate_Limiter::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Shortfall_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Shortfall_Repository => new \Aggressive\Ads\Repository\Shortfall_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Shortfall_Detector::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Shortfall_Detector => new \Aggressive\Ads\Workflow\Shortfall_Detector(
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Rollup_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Rollup_Reconciler::class ),
				$c->get( \Aggressive\Ads\Core\Settings::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Shortfalls::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Shortfalls => new \Aggressive\Ads\Workflow\Shortfalls(
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Shortfall_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Shortfall_Data => new \Aggressive\Ads\Admin\Shortfall_Data(
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Org_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Shortfall_Screen::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Shortfall_Screen => new \Aggressive\Ads\Admin\Shortfall_Screen(
				$c->get( \Aggressive\Ads\Admin\Shortfall_Data::class ),
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Core\Settings::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Install\Publisher_Health::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Install\Publisher_Health => new \Aggressive\Ads\Install\Publisher_Health(
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( Renewal_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Shortfalls_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Shortfalls_Controller => new \Aggressive\Ads\REST\Shortfalls_Controller(
				$c->get( \Aggressive\Ads\Admin\Shortfall_Data::class ),
				$c->get( \Aggressive\Ads\Workflow\Shortfalls::class ),
				$c->get( \Aggressive\Ads\Workflow\Make_Goods::class ),
				$c->get( \Aggressive\Ads\Workflow\Shortfall_Credits::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Make_Goods::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Make_Goods => new \Aggressive\Ads\Workflow\Make_Goods(
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Make_Good_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Line_Item_Repository::class ),
				$c->get( Campaign_Copier::class ),
				$c->get( Campaign_Editor::class ),
				$c->get( \Aggressive\Ads\Workflow\Line_Item_Editor::class ),
				$c->get( Campaign_State_Machine::class ),
				$c->get( Campaign_Owners::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Shortfall_Credits::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Shortfall_Credits => new \Aggressive\Ads\Workflow\Shortfall_Credits(
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Credit_Notes::class ),
				$c->get( \Aggressive\Ads\Repository\Money_Movement_Repository::class ),
				$c->get( \Aggressive\Ads\Security\Rate_Limiter::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Sales_Opportunity_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Sales_Opportunity_Repository => new \Aggressive\Ads\Repository\Sales_Opportunity_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Sales_Opportunities::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Sales_Opportunities => new \Aggressive\Ads\Workflow\Sales_Opportunities(
				$c->get( \Aggressive\Ads\Repository\Sales_Opportunity_Repository::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Core\Settings::class ),
				$c->get( \Aggressive\Ads\Workflow\Rollup_Reconciler::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Package_Upgrades::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Package_Upgrades => new \Aggressive\Ads\Workflow\Package_Upgrades(
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Inventory_Availability_Repository::class ),
				$c->get( \Aggressive\Ads\Admin\Forecast_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Sales_Opportunity_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Sales_Opportunity_Data => new \Aggressive\Ads\Admin\Sales_Opportunity_Data(
				$c->get( \Aggressive\Ads\Repository\Sales_Opportunity_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class ),
				$c->get( Renewal_Repository::class ),
				$c->get( Campaign_Renewals::class ),
				$c->get( \Aggressive\Ads\Repository\Inventory_Availability_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Creative_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Placement_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Package_Upgrades::class ),
				$c->get( \Aggressive\Ads\Workflow\Sales_Opportunities::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Sales_Opportunity_Screen::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Sales_Opportunity_Screen => new \Aggressive\Ads\Admin\Sales_Opportunity_Screen(
				$c->get( \Aggressive\Ads\Admin\Sales_Opportunity_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Sales_Opportunities_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Sales_Opportunities_Controller => new \Aggressive\Ads\REST\Sales_Opportunities_Controller(
				$c->get( \Aggressive\Ads\Admin\Sales_Opportunity_Data::class ),
				$c->get( \Aggressive\Ads\Workflow\Sales_Opportunities::class )
			)
		);

		$this->register_codes( $container );

		$container->register(
			Campaign_Bulk_Actions::class,
			static fn ( Service_Container $c ): Campaign_Bulk_Actions => new Campaign_Bulk_Actions(
				$c->get( Campaign_State_Machine::class ),
				$c->get( Campaign_Owners::class ),
				$c->get( Campaign_Renewals::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Rate_Limiter::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Campaign_Bulk_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Campaign_Bulk_Controller => new \Aggressive\Ads\REST\Campaign_Bulk_Controller(
				$c->get( Campaign_Bulk_Actions::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Proposal_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Proposal_Repository => new \Aggressive\Ads\Repository\Proposal_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Proposals::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Proposals => new \Aggressive\Ads\Workflow\Proposals(
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Campaign_Editor::class ),
				$c->get( Org_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Proposal_Terms::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Proposal_Terms => new \Aggressive\Ads\Workflow\Proposal_Terms(
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Line_Item_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Proposal_Conversion::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Proposal_Conversion => new \Aggressive\Ads\Workflow\Proposal_Conversion(
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Campaign_Editor::class ),
				$c->get( \Aggressive\Ads\Workflow\Package_Terms::class ),
				$c->get( Line_Item_Repository::class ),
				$c->get( Campaign_Owners::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Proposals_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Proposals_Controller => new \Aggressive\Ads\REST\Proposals_Controller(
				$c->get( \Aggressive\Ads\Workflow\Proposals::class ),
				$c->get( \Aggressive\Ads\Workflow\Proposal_Conversion::class ),
				$c->get( \Aggressive\Ads\Admin\Proposal_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Proposal_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Proposal_Data => new \Aggressive\Ads\Admin\Proposal_Data(
				$c->get( \Aggressive\Ads\Workflow\Proposals::class ),
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( Package_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Proposal_Screen::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Proposal_Screen => new \Aggressive\Ads\Admin\Proposal_Screen(
				$c->get( \Aggressive\Ads\Admin\Proposal_Data::class ),
				$c->get( \Aggressive\Ads\Portal\Proposals_View_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Proposal_Responses::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Proposal_Responses => new \Aggressive\Ads\Workflow\Proposal_Responses(
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Storefront_Request::class ),
				$c->get( Campaign_Editor::class ),
				$c->get( Rate_Limiter::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Proposal_Actions::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Proposal_Actions => new \Aggressive\Ads\Portal\Proposal_Actions(
				$c->get( \Aggressive\Ads\Workflow\Proposal_Responses::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Proposals_View_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Proposals_View_Data => new \Aggressive\Ads\Portal\Proposals_View_Data(
				$c->get( \Aggressive\Ads\Portal\View_Data::class ),
				$c->get( \Aggressive\Ads\Workflow\Proposal_Responses::class ),
				$c->get( Package_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Campaign_Repository::class ),
				$c->get( Org_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Notification\Proposal_Mailer::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Notification\Proposal_Mailer => new \Aggressive\Ads\Notification\Proposal_Mailer(
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( User_Repository::class ),
				$c->get( Notification_Delivery::class ),
				$c->get( Audit_Repository::class )
			)
		);
	}

	/**
	 * Registers discount codes.
	 *
	 * @param Service_Container $container The container.
	 */
	private function register_codes( Service_Container $container ): void {
		$container->register( \Aggressive\Ads\Repository\Campaign_Code_Repository::class, static fn (): \Aggressive\Ads\Repository\Campaign_Code_Repository => new \Aggressive\Ads\Repository\Campaign_Code_Repository() );

		$container->register(
			\Aggressive\Ads\Workflow\Campaign_Codes::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Campaign_Codes => new \Aggressive\Ads\Workflow\Campaign_Codes(
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Line_Item_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Proposal_Terms::class ),
				$c->get( Renewal_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Make_Good_Repository::class ),
				$c->get( Audit_Repository::class ),
				$c->get( Rate_Limiter::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Draft_Price::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Draft_Price => new \Aggressive\Ads\Workflow\Draft_Price(
				$c->get( Campaign_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Line_Item_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Campaign_Codes::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Campaign_Code_Manager::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Campaign_Code_Manager => new \Aggressive\Ads\Workflow\Campaign_Code_Manager(
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Campaign_Code_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Campaign_Code_Data => new \Aggressive\Ads\Admin\Campaign_Code_Data(
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class ),
				$c->get( Package_Repository::class ),
				$c->get( Org_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Campaign_Code_Screen::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Campaign_Code_Screen => new \Aggressive\Ads\Admin\Campaign_Code_Screen(
				$c->get( \Aggressive\Ads\Admin\Campaign_Code_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Campaign_Codes_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Campaign_Codes_Controller => new \Aggressive\Ads\REST\Campaign_Codes_Controller(
				$c->get( \Aggressive\Ads\Admin\Campaign_Code_Data::class ),
				$c->get( \Aggressive\Ads\Workflow\Campaign_Code_Manager::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Code_Actions::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Code_Actions => new \Aggressive\Ads\Portal\Code_Actions(
				$c->get( \Aggressive\Ads\Workflow\Campaign_Codes::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Portal\Code_View_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Portal\Code_View_Data => new \Aggressive\Ads\Portal\Code_View_Data(
				$c->get( \Aggressive\Ads\Workflow\Campaign_Codes::class ),
				$c->get( \Aggressive\Ads\Workflow\Draft_Price::class )
			)
		);
	}
}
