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
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Rate_Limiter;
use Aggressive\Ads\Workflow\Campaign_Messages;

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
				$c->get( Notification_Delivery::class )
			)
		);
	}
}
