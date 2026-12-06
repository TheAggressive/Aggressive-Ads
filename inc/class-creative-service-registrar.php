<?php
/**
 * Creative pipeline factories.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads;

use Aggressive\Ads\Integration\Ad_Provider_Interface;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Creative_Attachment_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Creative_Revision_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Security\Rate_Limiter;
use Aggressive\Ads\Service_Container;
use Aggressive\Ads\Storage\Creative_Cipher;
use Aggressive\Ads\Storage\Private_Storage;
use Aggressive\Ads\Workflow\Creative_Approval;
use Aggressive\Ads\Workflow\Creative_Change_Manager;
use Aggressive\Ads\Workflow\Creative_Copies;
use Aggressive\Ads\Workflow\Creative_Manager;
use Aggressive\Ads\Workflow\Creative_Promoter;
use Aggressive\Ads\Workflow\Creative_Source;
use Aggressive\Ads\Workflow\Creative_Uploader;
use Aggressive\Ads\Workflow\Edit_Window;
use Aggressive\Ads\Workflow\Revision_Policy;
use Aggressive\Ads\Workflow\Share_Editor;

/**
 * Registers the creative pipeline: encryption, private storage, the upload
 * handlers and ingestion, then the workflows that write, share, copy, publish
 * and promote creatives.
 *
 * Split out of `Service_Registrar` when that file reached 980 lines, twenty
 * short of the length check's limit. The pipeline is one subsystem with one
 * direction of dependency, so it reads as a unit here.
 *
 * Registration still stores a closure and runs nothing. `Plugin` composes the
 * registrars in a visible order.
 */
final class Creative_Service_Registrar {

	/**
	 * Registers creative pipeline factories.
	 *
	 * @param Service_Container $container Container to populate.
	 */
	public function register( Service_Container $container ): void {
		$container->register(
			Creative_Cipher::class,
			static fn (): Creative_Cipher => new Creative_Cipher()
		);

		$container->register(
			Private_Storage::class,
			static fn ( Service_Container $c ): Private_Storage => new Private_Storage(
				$c->get( Creative_Cipher::class )
			)
		);

		$container->register(
			Creative_Uploader::class,
			static fn ( Service_Container $c ): Creative_Uploader => new Creative_Uploader(
				$c->get( Private_Storage::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Image_Handler::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Image_Handler => new \Aggressive\Ads\Workflow\Image_Handler(
				$c->get( Creative_Uploader::class ),
				$c->get( Private_Storage::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Video_Handler::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Video_Handler => new \Aggressive\Ads\Workflow\Video_Handler( $c->get( Creative_Uploader::class ), $c->get( Private_Storage::class ) )
		);

		$container->register(
			\Aggressive\Ads\Workflow\Creative_Ingestion::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Creative_Ingestion => new \Aggressive\Ads\Workflow\Creative_Ingestion(
				$c->get( \Aggressive\Ads\Workflow\Image_Handler::class ),
				new \Aggressive\Ads\Workflow\Html5_Handler( $c->get( Creative_Uploader::class ), $c->get( Private_Storage::class ) ),
				$c->get( \Aggressive\Ads\Workflow\Video_Handler::class )
			)
		);

		$container->register(
			Creative_Manager::class,
			static fn ( Service_Container $c ): Creative_Manager => new Creative_Manager(
				$c->get( Campaign_Repository::class ),
				$c->get( Creative_Repository::class ),
				$c->get( Placement_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Creative_Ingestion::class ),
				$c->get( Private_Storage::class ),
				$c->get( Rate_Limiter::class ),
				$c->get( Audit_Repository::class ),
				$c->get( Edit_Window::class ),
				$c->get( Creative_Approval::class ),
				$c->get( Creative_Assignment_Repository::class ),
				$c->get( Revision_Policy::class )
			)
		);

		$container->register(
			Share_Editor::class,
			static fn ( Service_Container $c ): Share_Editor => new Share_Editor(
				$c->get( Creative_Repository::class ),
				$c->get( Creative_Assignment_Repository::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Edit_Window::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			Creative_Copies::class,
			static fn ( Service_Container $c ): Creative_Copies => new Creative_Copies(
				$c->get( Creative_Manager::class ),
				$c->get( Creative_Repository::class ),
				$c->get( Creative_Source::class ),
				$c->get( Campaign_Repository::class ),
				$c->get( Audit_Repository::class )
			)
		);

		$container->register(
			\Aggressive\Ads\Workflow\Image_Publication::class,
			static fn ( Service_Container $c ): \Aggressive\Ads\Workflow\Image_Publication => new \Aggressive\Ads\Workflow\Image_Publication(
				$c->get( Creative_Repository::class ),
				$c->get( Creative_Attachment_Repository::class ),
				new \Aggressive\Ads\Repository\Image_Resource_Repository(),
				$c->get( Private_Storage::class ),
				$c->get( \Aggressive\Ads\Workflow\Video_Handler::class )
			)
		);

		$container->register(
			Creative_Promoter::class,
			static fn ( Service_Container $c ): Creative_Promoter => new Creative_Promoter(
				$c->get( Creative_Repository::class ),
				$c->get( Creative_Attachment_Repository::class ),
				$c->get( Private_Storage::class ),
				$c->get( \Aggressive\Ads\Workflow\Image_Publication::class )
			)
		);

		$container->register(
			Creative_Change_Manager::class,
			static fn ( Service_Container $c ): Creative_Change_Manager => new Creative_Change_Manager(
				$c->get( Campaign_Repository::class ),
				$c->get( Creative_Repository::class ),
				$c->get( Creative_Revision_Repository::class ),
				$c->get( Placement_Repository::class ),
				$c->get( \Aggressive\Ads\Workflow\Creative_Ingestion::class ),
				$c->get( Private_Storage::class ),
				$c->get( Rate_Limiter::class ),
				$c->get( Ad_Provider_Interface::class ),
				$c->get( Audit_Repository::class )
			)
		);
	}
}
