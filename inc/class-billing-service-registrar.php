<?php
/**
 * Billing service wiring.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads;

use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Workflow\Campaign_State_Machine;

/**
 * Registers the P19 billing services: accounts, orders, invoices, the
 * ledger, Stripe, eligibility and overrides.
 *
 * Kept apart from Service_Registrar so billing's wiring reads as one unit and
 * neither file trips the length gate.
 */
final class Billing_Service_Registrar {

	/**
	 * Registers the billing services.
	 *
	 * @param Service_Container $container The container.
	 */
	public function register( Service_Container $container ): void {
		$container->register(
			\Aggressive\Ads\Repository\Ledger_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Ledger_Repository => new \Aggressive\Ads\Repository\Ledger_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Ledger::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Ledger => new \Aggressive\Ads\Workflow\Ledger(
				$c->get( \Aggressive\Ads\Repository\Ledger_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Commercial_Account_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Commercial_Account_Repository => new \Aggressive\Ads\Repository\Commercial_Account_Repository()
		);

		$container->register(
			\Aggressive\Ads\Repository\Order_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Order_Repository => new \Aggressive\Ads\Repository\Order_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Commercial_Accounts::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Commercial_Accounts => new \Aggressive\Ads\Workflow\Commercial_Accounts(
				$c->get( \Aggressive\Ads\Repository\Commercial_Account_Repository::class ),
				$c->get( Org_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Orders::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Orders => new \Aggressive\Ads\Workflow\Orders(
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Commercial_Accounts::class ),
				$c->get( Settings::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Invoices::class ),
				$c->get( \Aggressive\Ads\Repository\Make_Good_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Invoice_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Invoice_Repository => new \Aggressive\Ads\Repository\Invoice_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Invoices::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Invoices => new \Aggressive\Ads\Workflow\Invoices(
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Commercial_Account_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Org_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Client::class ),
				$c->get( \Aggressive\Ads\Workflow\Ledger::class ),
				$c->get( Settings::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Money_Movement_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Commercial_Eligibility_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Commercial_Eligibility_Repository => new \Aggressive\Ads\Repository\Commercial_Eligibility_Repository()
		);

		$container->register(
			\Aggressive\Ads\Storage\Secret_Box::class,
			static fn (): \Aggressive\Ads\Storage\Secret_Box => new \Aggressive\Ads\Storage\Secret_Box()
		);

		$container->register(
			\Aggressive\Ads\Billing\Stripe_Credentials::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Billing\Stripe_Credentials => new \Aggressive\Ads\Billing\Stripe_Credentials(
				$c->get( \Aggressive\Ads\Storage\Secret_Box::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Billing\Stripe_Client::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Billing\Stripe_Client => new \Aggressive\Ads\Billing\Stripe_Client(
				$c->get( \Aggressive\Ads\Billing\Stripe_Credentials::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Stripe_Connection::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Stripe_Connection => new \Aggressive\Ads\Workflow\Stripe_Connection(
				$c->get( \Aggressive\Ads\Billing\Stripe_Credentials::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Client::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Billing_Switch::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Billing_Switch => new \Aggressive\Ads\Workflow\Billing_Switch(
				$c->get( Settings::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Commercial_Eligibility::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Commercial_Eligibility => new \Aggressive\Ads\Workflow\Commercial_Eligibility(
				$c->get( \Aggressive\Ads\Repository\Commercial_Eligibility_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Orders::class ),
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class ),
				$c->get( Settings::class ),
				$c->get( Audit_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Make_Good_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Commercial_Overrides::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Commercial_Overrides => new \Aggressive\Ads\Workflow\Commercial_Overrides(
				$c->get( \Aggressive\Ads\Workflow\Commercial_Eligibility::class ),
				$c->get( \Aggressive\Ads\Repository\Commercial_Eligibility_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Campaign_State_Machine::class ),
				$c->get( Settings::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Commercial_Overrides_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Commercial_Overrides_Controller => new \Aggressive\Ads\REST\Commercial_Overrides_Controller(
				$c->get( \Aggressive\Ads\Workflow\Commercial_Overrides::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Provider_Event_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Provider_Event_Repository => new \Aggressive\Ads\Repository\Provider_Event_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Stripe_Events::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Stripe_Events => new \Aggressive\Ads\Workflow\Stripe_Events(
				$c->get( \Aggressive\Ads\Repository\Provider_Event_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Client::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Credentials::class ),
				$c->get( \Aggressive\Ads\Storage\Secret_Box::class ),
				$c->get( \Aggressive\Ads\Workflow\Ledger::class ),
				$c->get( \Aggressive\Ads\Workflow\Commercial_Eligibility::class ),
				$c->get( Campaign_State_Machine::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Credit_Notes::class ),
				$c->get( \Aggressive\Ads\Repository\Money_Movement_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Money_Movement_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Money_Movement_Repository => new \Aggressive\Ads\Repository\Money_Movement_Repository()
		);

		$container->register(
			\Aggressive\Ads\Workflow\Credit_Notes::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Credit_Notes => new \Aggressive\Ads\Workflow\Credit_Notes(
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Money_Movement_Repository::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Client::class ),
				$c->get( \Aggressive\Ads\Workflow\Ledger::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Security\Rate_Limiter::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Write_Offs::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Write_Offs => new \Aggressive\Ads\Workflow\Write_Offs(
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Client::class ),
				$c->get( \Aggressive\Ads\Workflow\Stripe_Events::class ),
				$c->get( Audit_Repository::class ),
				$c->get( \Aggressive\Ads\Security\Rate_Limiter::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Package_Change_Billing::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Package_Change_Billing => new \Aggressive\Ads\Workflow\Package_Change_Billing(
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Invoices::class ),
				$c->get( \Aggressive\Ads\Workflow\Credit_Notes::class ),
				$c->get( \Aggressive\Ads\Workflow\Commercial_Accounts::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Settings::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Billing_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Billing_Data => new \Aggressive\Ads\Admin\Billing_Data(
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Money_Movement_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Org_Repository::class ),
				$c->get( Campaign_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Billing_Screen::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Billing_Screen => new \Aggressive\Ads\Admin\Billing_Screen(
				$c->get( \Aggressive\Ads\Admin\Billing_Data::class ),
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( Settings::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Repository\Sales_Figures_Repository::class,
			static fn (): \Aggressive\Ads\Repository\Sales_Figures_Repository => new \Aggressive\Ads\Repository\Sales_Figures_Repository()
		);

		$container->register(
			\Aggressive\Ads\Admin\Sales_Data::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Sales_Data => new \Aggressive\Ads\Admin\Sales_Data(
				$c->get( \Aggressive\Ads\Repository\Sales_Figures_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Org_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Package_Repository::class ),
				$c->get( \Aggressive\Ads\Admin\Forecast_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Admin\Sales_Screen::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Admin\Sales_Screen => new \Aggressive\Ads\Admin\Sales_Screen(
				$c->get( \Aggressive\Ads\Admin\Sales_Data::class ),
				$c->get( \Aggressive\Ads\Admin\Billing_Screen::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Billing_Invoices_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Billing_Invoices_Controller => new \Aggressive\Ads\REST\Billing_Invoices_Controller(
				$c->get( \Aggressive\Ads\Admin\Billing_Data::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Credit_Notes_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Credit_Notes_Controller => new \Aggressive\Ads\REST\Credit_Notes_Controller(
				$c->get( \Aggressive\Ads\Workflow\Credit_Notes::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Write_Offs_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Write_Offs_Controller => new \Aggressive\Ads\REST\Write_Offs_Controller(
				$c->get( \Aggressive\Ads\Workflow\Write_Offs::class )
			)
		);

		$container->register(
			\Aggressive\Ads\REST\Stripe_Events_Controller::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\REST\Stripe_Events_Controller => new \Aggressive\Ads\REST\Stripe_Events_Controller(
				$c->get( \Aggressive\Ads\Workflow\Stripe_Events::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Install\Billing_Health::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Install\Billing_Health => new \Aggressive\Ads\Install\Billing_Health(
				$c->get( Settings::class ),
				$c->get( \Aggressive\Ads\Billing\Stripe_Credentials::class ),
				$c->get( \Aggressive\Ads\Repository\Provider_Event_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Ledger_Repository::class ),
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class )
			)
		);
	}
}
