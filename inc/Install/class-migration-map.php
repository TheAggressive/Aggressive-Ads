<?php
/**
 * The version-to-migration map.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Domain\Refresh_Policy;
use Aggressive\Ads\Domain\Slot_Options;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Creative_Decision_Repository;
use Aggressive\Ads\Repository\Report_Bucket_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Workflow\Decision_Metrics;
use Aggressive\Ads\Repository\Creative_Attachment_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Org_Access_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Service_Container;
use Aggressive\Ads\Storage\Private_Storage;

/**
 * What each database version does, in one place.
 *
 * Separate from `Service_Registrar` because a wrong factory throws on boot while
 * a wrong migration runs once against real data. Each step names the service
 * doing the work, so the history reads as decisions rather than implementation
 * and `LineItemUpgradeWiringTest` exercises the real map.
 */
final class Migration_Map {

	/**
	 * Every migration step, keyed by the database version it produces.
	 *
	 * @param Service_Container $c Container, for resolving the services each step drives.
	 * @return array<int, callable(): void>
	 */
	public static function steps( Service_Container $c ): array {
		return array(
			2  => static function () use ( $c ): void {
				$c->get( Installer::class )->install_org_access();
			},
			4  => static function () use ( $c ): void {
				$c->get( Installer::class )->install_delivery_tables();
			},
			5  => static function () use ( $c ): void {
				$c->get( Installer::class )->migrate_event_token_uniqueness();
			},
			// Renames the private creative directory. No admin notice:
			// a site whose server rule still names the old path is
			// covered because the migration leaves nothing behind it.
			6  => static function () use ( $c ): void {
				$c->get( Private_Storage::class )->migrate_legacy_directory();
			},
			// Creative promoted before the marker existed is still in
			// the Media Library until it is marked.
			7  => static function () use ( $c ): void {
				$c->get( Creative_Attachment_Repository::class )->backfill_creative_attachment_marks();
			},
			// The daily private-storage probe and its stored verdict
			// outlived the notice they fed. Left alone they would stay
			// on the schedule of every upgraded site forever, firing a
			// callback nothing registers any more.
			8  => static function (): void {
				wp_clear_scheduled_hook( 'aggr_verify_private_storage' );
				delete_option( 'aggr_private_storage_status' );
			},
			// The object index gains org_id, which for_object() also
			// filters on. Without it the optimizer index-merges and
			// filesorts; see Audit_Repository::migrate_object_index().
			9  => static function () use ( $c ): void {
				$c->get( Audit_Repository::class )->migrate_object_index();
			},
			// Lookup keys move off wp_salt( 'auth' ) onto a salt that
			// does not rotate. Until this runs, a site whose auth salts
			// ever changed cannot rename an organization and is not
			// detecting duplicate names at all. Recomputed from the
			// plaintext the same rows already carry, so nothing is lost.
			10 => static function () use ( $c ): void {
				$c->get( Org_Access_Repository::class )->reindex_active_keys();
			},
			// Creative uploaded before encryption at rest is still
			// plaintext on disk. Non-destructive and resumable: a file
			// that will not encrypt cleanly stays as it was, and reads
			// pass an unencrypted file through, so an interrupted run
			// leaves a working mixture rather than a broken queue.
			11 => static function () use ( $c ): void {
				$c->get( Private_Storage::class )->encrypt_existing_files();
			},
			12 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_line_items();
				$c->get( Line_Item_Migrator::class )->start();
			},
			// The default line item's name is derived from the campaign
			// title, and nothing re-derived it after a rename. Adding
			// the column gives every existing row the "derived"
			// default, which is wrong for any line item a publisher
			// renamed, so the rows are classified rather than assumed.
			13 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_line_items();
				$c->get( Line_Item_Migrator::class )->start_name_provenance();
			},

			/*
			 * P2 schema only. No backfill runs here: the tables are
			 * empty and nothing reads them yet, so a site upgrading to
			 * 14 gains two tables and no behaviour. The migration that
			 * fills them ships with the code that reads them, so a
			 * half-migrated site is never a site serving from a table
			 * nobody has finished writing.
			 */
			14 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_creative_model();
			},

			/*
			 * The asset table gains root_creative_id, which is the key
			 * every revision of one artwork shares. Version 14 shipped
			 * the table empty and nothing read it, so adding the column
			 * and starting the backfill together is safe: there is no
			 * existing row to reconcile.
			 */
			15 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_creative_model();
				$c->get( Creative_Assignment_Migrator::class )->start();
			},

			/*
			 * A cap belongs to the line item, so its counter must too. Counting
			 * by campaign was right only while a campaign had exactly one line
			 * item; a second would have spent its sibling's impressions.
			 */
			16 => static function () use ( $c ): void {
				$c->get( Rollup_Repository::class )->migrate_line_item_attribution();
			},

			/*
			 * Additive only. History is deliberately left NULL — a day before
			 * measurement existed has no viewability, and writing zero would
			 * read as "nothing was seen" rather than "nobody was looking".
			 */
			17 => static function () use ( $c ): void {
				$c->get( Rollup_Repository::class )->install_table();

				// The boundary between "nobody was measuring" and "nothing was
				// seen". Recorded once, so the reconciler can tell days either
				// side of it apart rather than zeroing history.
				add_option( Rollup_Repository::OPTION_VIEWABILITY_SINCE, gmdate( 'Y-m-d' ), '', false );
			},

			/*
			 * P12 storage only. The conversion ledger is created empty and
			 * nothing writes it yet, so a site upgrading to 18 gains a table,
			 * a nullable column and no behaviour — the same staging that
			 * version 14 used for the creative model, and for the same reason:
			 * the code that fills a table must ship with the code that reads
			 * it, or a half-migrated site is a site serving from a table
			 * nobody has finished writing.
			 *
			 * `conversions` is left NULL on history for P11's reason one phase
			 * on. A day before conversions were measured did not convert
			 * nobody; nobody was counting.
			 */
			18 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_conversions();
				$c->get( Rollup_Repository::class )->install_table();
			},

			/*
			 * The definitions table, which version 18's ledger points at by id.
			 * A definition is created by staff, so an upgraded site has none
			 * until somebody makes one — and with no definition, ingestion
			 * accepts nothing, which is the correct default for a site that has
			 * not asked to measure conversions.
			 *
			 * `install_conversions()` creates both tables, so a repair install
			 * heals a site whose upgrade stopped between them.
			 */
			19 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_conversions();
			},

			/*
			 * Repairs assignments whose denormalized snapshot went stale.
			 *
			 * `candidates_for_placement()` selects on `status = 'live'` and
			 * reads `attachment_id` off the row. The only code that ever wrote
			 * either from the campaign was version 15's backfill, so a campaign
			 * that went live afterwards kept assignments at `draft` and could
			 * never serve — and `Assignment_Projection` only fixes that from
			 * the next transition onwards. Existing rows need this.
			 *
			 * Data, not schema, and the first migration here that changes what
			 * delivers. It is idempotent and derives from the campaign rather
			 * than stepping from the current value, so a re-run reaches the same
			 * state; terminal rows are excluded, so a withdrawal survives.
			 */
			20 => static function () use ( $c ): void {
				$c->get( Creative_Assignment_Repository::class )->reproject_all();
			},

			/*
			 * The credential table for server-to-server reporting.
			 *
			 * Empty on arrival, and unlike versions 14 and 18 that is the end
			 * state rather than a staging one: a credential is a secret staff
			 * issue deliberately, so an upgraded site has none until somebody
			 * makes one, and with none the new route authenticates nobody. That
			 * is the correct default for a site that has not asked for
			 * server-side reporting.
			 *
			 * `install_conversions()` creates all three tables, so a repair
			 * install heals a site whose upgrade stopped part way.
			 */
			21 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_conversions();
			},

			/*
			 * `operator_paused` records who paused an assignment.
			 *
			 * Additive, and every existing row is correctly 0: before this
			 * column there was no way for a person to pause one assignment and
			 * have it stay paused, so no historical row can have been in that
			 * state. Defaulting to zero is the true answer rather than a
			 * convenient one — unlike `viewables`, where zero would have meant
			 * "nothing was seen" instead of "nobody was counting".
			 *
			 * A campaign-paused assignment stays exactly as it is and is
			 * resumed by the next campaign transition, which is the behaviour it
			 * already had.
			 */
			22 => static function () use ( $c ): void {
				$c->get( Creative_Assignment_Repository::class )->install_table();
			},

			/*
			 * Decision outcome counters, and the end of the option they replace.
			 *
			 * The option is deleted rather than backfilled, and that loss is
			 * deliberate: it held one unbounded running total with no time
			 * dimension, so there is no day to attribute any of it to. Carrying
			 * the number forward would put a total of unknown age beside
			 * per-day rows and invite somebody to add them together.
			 *
			 * Additive otherwise — a new table, nothing existing changes shape,
			 * so a site that rolls back loses counters and no history.
			 */
			23 => static function () use ( $c ): void {
				$c->get( Decision_Rollup_Repository::class )->install_table();

				delete_option( Decision_Metrics::LEGACY_OPTION_EXCLUSIONS );
			},

			/*
			 * Schema versioning, and tenancy that stops moving.
			 *
			 * `aggr_rollups` gains `org_id` and `projector_version`;
			 * `aggr_events` gains `schema_version`. All three are additive with
			 * defaults, so `dbDelta` adds columns and no existing row changes
			 * meaning.
			 *
			 * **The rows are filled in place rather than rebuilt**, and the
			 * reason is that this table is not only the reporting source: it is
			 * the pacing and frequency counter. Emptying it to let the
			 * reconciler regenerate history would also reset every live cap,
			 * and a campaign whose counter starts from nothing overdelivers for
			 * the rest of the day — `ReleaseUpgradePathTest` names that
			 * consequence for the same table one migration earlier.
			 *
			 * One `UPDATE` with a join, no cursor and no staging, because there
			 * is nothing to stage: the statement is idempotent on `org_id = 0`,
			 * so an interrupted run resumes by being run again, and a site with
			 * no unattributed rows does no work.
			 *
			 * What it cannot do is recover *historical* tenancy. Nothing ever
			 * recorded which organization owned a campaign last month, so this
			 * writes today's answer onto older rows — which is exactly what the
			 * read-time join it replaces already returned. The value of the
			 * column is that tenancy stops moving from here, not that the past
			 * becomes knowable.
			 */
			24 => static function () use ( $c ): void {
				$c->get( Installer::class )->install_delivery_tables();

				$c->get( \Aggressive\Ads\Repository\Rollup_Repository::class )->backfill_org_ids();
			},

			/*
			 * The refresh policy, and the behaviour it must not change.
			 *
			 * P15 gives a publisher a rule about their own inventory, and the
			 * rule bounds what a block may ask for. Refresh defaults to off,
			 * because a placement nobody has decided about is not inventory
			 * somebody chose to multiply.
			 *
			 * **That default cannot apply to placements that already exist.**
			 * Rotation ships and works: a site whose editors set `rotate` on a
			 * slot would upgrade into a policy that forbids it, the ads would
			 * stop changing, and nothing would error or log. So every existing
			 * placement is handed what the client already permitted it — the
			 * one-second floor and the hundred-refresh stop from `view.js` —
			 * and the strict default governs only what is created afterwards.
			 *
			 * The backfill skips a placement that already carries the flag, so
			 * an interrupted run resumes by being run again and a publisher who
			 * has since tightened their own policy is not overwritten.
			 */
			25 => static function () use ( $c ): void {
				$c->get( Placement_Repository::class )->backfill_refresh_policies(
					Slot_Options::MIN_ROTATE_SECONDS,
					Refresh_Policy::LEGACY_CLIENT_MAX_PER_VIEW
				);
			},

			/*
			 * The grain, in the table that counts it.
			 *
			 * `aggr_decision_rollups` gains `opportunity` and its unique widens
			 * to include it, because a page opportunity and a refresh of one are
			 * different inventory and must not share a row.
			 *
			 * **The column is additive with a default and nothing is
			 * backfilled.** Every existing row is `page`, which is the honest
			 * reading rather than a convenient one: rotation existed, but
			 * nothing recorded that a fill was a refresh, so no `UPDATE` can
			 * recover which of them were. Writing a guess would invent supply
			 * data that P16 is contractually required to forecast from.
			 *
			 * `install_table()` drops the superseded unique as well as this, so
			 * a repair install heals a site the upgrade missed. Without the drop
			 * `dbDelta` leaves `slot_day_outcome` enforcing one row per outcome
			 * per day, and the first refresh of the day collides with the page
			 * opportunity beside it — the counter stops advancing for whichever
			 * arrives second, silently.
			 */
			26 => static function () use ( $c ): void {
				$c->get( Decision_Rollup_Repository::class )->install_table();
			},

			/*
			 * P16's forecast snapshots. A create, so there is nothing to
			 * backfill: a forecast describes a window from history available
			 * when it was made, and inventing rows for windows nobody forecast
			 * would put figures in the table that no publisher was ever told.
			 */
			27 => static function () use ( $c ): void {
				$c->get( Forecast_Repository::class )->install_table();
			},

			/*
			 * P16's reservation ledger. A create, and deliberately no backfill:
			 * inventory nobody booked is not a reservation, and inventing rows
			 * for live campaigns would consume capacity against forecasts those
			 * campaigns were never checked against.
			 */
			28 => static function () use ( $c ): void {
				$c->get( Reservation_Repository::class )->install_table();
			},

			/*
			 * Two meta keys nothing ever read.
			 *
			 * `_aggr_pending_edits_at` and `_aggr_pending_edits_by` recorded
			 * when a change was proposed and by whom — the same two facts the
			 * audit row written on the very next line already carried, in
			 * `actor_user_id` and `created_at_ts`. Storage that nothing reads
			 * is not free: it is a second answer to a question, and the next
			 * person to need it has to work out which copy is trustworthy.
			 *
			 * Deleted rather than left orphaned, because a row that outlives
			 * the code which wrote it is exactly the thing that makes a future
			 * reader believe a feature exists.
			 */
			29 => static function () use ( $c ): void {
				unset( $c );

				delete_post_meta_by_key( '_aggr_pending_edits_at' );
				delete_post_meta_by_key( '_aggr_pending_edits_by' );
			},

			/*
			 * The creative dimension on the delivery rollups.
			 *
			 * `install_table()` adds the column and the new unique, and drops
			 * the superseded `slot_line_day` — which `dbDelta` would leave in
			 * place, still enforcing one row per line item per day and silently
			 * collapsing every variant of a line item back into one row.
			 *
			 * Existing rows keep `creative_id = 0`, which is the honest reading
			 * of history: those counters were never attributed to a creative
			 * and cannot be, because the rollup is the only surviving record at
			 * that grain. They are not backfilled from `aggr_events` — the
			 * ledger is retained for a window, so a backfill would attribute
			 * the days still in it and leave the rest at zero, producing a
			 * comparison that silently changes meaning partway along its own
			 * x-axis. `runbook.md` records the reading rule.
			 */
			30 => static function () use ( $c ): void {
				$c->get( Rollup_Repository::class )->install_table();
			},

			/*
			 * The review history's own table. Nothing is backfilled into it:
			 * decisions taken before it existed are in the audit log, and
			 * inventing rows for them would put a date and an actor on a
			 * record that is a guess. A screen shows what it has.
			 */
			31 => static function () use ( $c ): void {
				$c->get( Creative_Decision_Repository::class )->install_table();
			},

			/*
			 * Quarter-hour buckets, so a report can be cut on the site's local day.
			 *
			 * Daily `aggr_rollups` stay the pacing counter — growing that unique
			 * key by an hour would turn `delivered_today` into a twenty-four-row
			 * sum. This table is written beside it from increment() and rebuilt
			 * by the same reconciler pass.
			 *
			 * Buckets are backfilled from the event ledger where it still has
			 * them. History the ledger has already purged is not invented from
			 * daily rows: a UTC day cannot be split honestly, and stuffing
			 * every daily total into midnight would make a local-day chart
			 * look precise about a guess. Those days stay on the daily table
			 * for pacing and lifetime tiles.
			 *
			 * `install_table()` is also called from `install_delivery_tables()`,
			 * so a repair install heals a site the upgrade missed.
			 */
			32 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Conversion_Repository::class )->install_table();
				$c->get( Rollup_Repository::class )->install_table();
				$buckets = $c->get( Report_Bucket_Repository::class );
				$buckets->install_table();

				$buckets->begin_backfill();
			},
			33 => static function (): void {
				( new \Aggressive\Ads\Repository\Report_Subscription_Repository() )->install_table();
			},
			34 => static function () use ( $c ): void {
				$c->get( Line_Item_Repository::class )->install_table();
				$c->get( Rollup_Repository::class )->install_table();
				$c->get( Report_Bucket_Repository::class )->install_table();
				( new \Aggressive\Ads\Repository\Campaign_Report_Repository() )->verify_indexes();
			},
			35 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Image_Projection_Repository::class )->install();
				$c->get( \Aggressive\Ads\Install\Image_Projection_Migrator::class )->start();
			},

			/*
			 * Amounts in yen and won, in yen and won.
			 *
			 * Every amount was treated as cents, so a zero-decimal price was
			 * stored at a hundred times its value; display divided it back, so
			 * nothing looked wrong until a payment provider would have read
			 * the stored integer (P19). Packages and campaigns priced in a
			 * zero-decimal currency are divided by 100 from their kept
			 * original, so an interrupted run cannot divide twice, and an
			 * amount that does not divide exactly is left for a person.
			 *
			 * One-way: a rollback does not multiply them back. An older build
			 * would show these amounts a hundred times too small, which is
			 * visible and harmless, where the reverse is a charge.
			 */
			36 => static function () use ( $c ): void {
				$c->get( Minor_Unit_Migrator::class )->run();
			},

			/*
			 * The commercial ledger (P19): two new tables, empty, and nothing
			 * existing changes. A rollback leaves them unread; uninstall is
			 * the only thing that drops them.
			 */
			37 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Ledger_Repository::class )->install_tables();
			},

			/*
			 * Commercial accounts and orders (P19): two new, empty tables.
			 * Nothing writes an order until the billing module is on.
			 */
			38 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Commercial_Account_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class )->install_table();
			},

			/*
			 * Commercial eligibility (P19): one new, empty table. With billing
			 * off the go-live guard passes without reading it; turning billing
			 * on grandfathers every campaign already sold.
			 *
			 * A billing flag left on by the old "Billing UI" switch is
			 * switched off here: an upgrade fires no switch, so it would
			 * otherwise take effect without grandfathering.
			 */
			39 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Commercial_Eligibility_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Workflow\Commercial_Eligibility::class )->clear_stale_switch();
			},

			/*
			 * When each campaign first went live, for campaigns that can still
			 * end or be cancelled. From then on the lifecycle stamps it; before,
			 * only the audit log knew. A campaign the log shows entering live at
			 * an unrecorded time (rows older than `created_at_ts`), or one live
			 * now whose row was pruned, ran all the same, so it is stamped with
			 * now: at the latest, never "never". Without this, an unpaid
			 * campaign that ran under a release would have its order voided as
			 * never run.
			 */
			40 => static function () use ( $c ): void {
				$campaigns = $c->get( \Aggressive\Ads\Repository\Campaign_Repository::class );
				$unstamped = $c->get( \Aggressive\Ads\Repository\Campaign_Lifecycle_Repository::class )->unstamped_in(
					array( \Aggressive\Ads\Core\Post_Statuses::APPROVED, \Aggressive\Ads\Core\Post_Statuses::SCHEDULED, \Aggressive\Ads\Core\Post_Statuses::LIVE, \Aggressive\Ads\Core\Post_Statuses::PAUSED )
				);

				foreach ( array_chunk( array_keys( $unstamped ), 500 ) as $ids ) {
					$entered = $c->get( \Aggressive\Ads\Repository\Audit_Repository::class )->first_entered( 'campaign', $ids, \Aggressive\Ads\Core\Post_Statuses::LIVE );

					foreach ( $ids as $id ) {
						if ( isset( $entered[ $id ] ) ) {
							$campaigns->stamp_first_live( $id, $entered[ $id ] > 0 ? $entered[ $id ] : time() );
						} elseif ( \Aggressive\Ads\Core\Post_Statuses::LIVE === $unstamped[ $id ] ) {
							$campaigns->stamp_first_live( $id, time() );
						}
					}
				}
			},

			/*
			 * Invoices issued in Stripe (P19). Orders recorded before invoices
			 * existed are queued too: without one, a prepay campaign would wait
			 * for a payment nobody was asked for.
			 */
			41 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class )->install_table();

				$invoices = $c->get( \Aggressive\Ads\Workflow\Invoices::class );

				foreach ( $c->get( \Aggressive\Ads\Repository\Order_Repository::class )->ids_in_state( \Aggressive\Ads\Repository\Order_Repository::OPEN ) as $order_id ) {
					$invoices->queue( $order_id );
				}
			},

			// The Stripe event inbox (P19).
			42 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Provider_Event_Repository::class )->install_table();
			},

			/*
			 * Credits and refunds (P19): the movements table, and each
			 * invoice's total kept apart from what is left to pay, which
			 * account credit can now make smaller.
			 */
			43 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Money_Movement_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class )->backfill_totals();
			},

			/*
			 * Package changes billed (P19): an order's kind and the sale it
			 * belongs to. Every order so far is a sale of its own.
			 */
			44 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Order_Repository::class )->install_table();
			},

		);
	}
}
