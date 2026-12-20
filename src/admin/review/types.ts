/**
 * Shapes the review screens receive from PHP.
 *
 * These mirror `Admin\Review_Data` exactly. They are hand-written rather than
 * generated, so when that class grows a field this file is the second edit —
 * and TypeScript will not tell you, because an unread field is not an error.
 */

export type Tab = {
	key: string;
	label: string;
	count: number;
};

export type QueueRow = {
	id: number;
	title: string;
	org_name: string;
	placements: string[];
	status: string;
	status_text: string;
	pill: string;
	submitted_at: number;
	submitted_text: string;
	reviewer: string;
	/** The account owner who answers the advertiser; 0 and empty when none. */
	owner_id: number;
	owner: string;
	pending_updates: number;
};

export type Queue = {
	rows: QueueRow[];
	total: number;
	pages: number;
	page: number;
};

export type CreativeDecision = {
	decision: string;
	reason: string;
	at: number;
	at_text: string;
	actor: string;
};

export type Creative = {
	id: number;
	placement: string;
	size: string;
	dimensions: string;
	alt_text: string;
	click_url: string;
	preview: string;
	/**
	 * What the device-preview frame loads: a document holding the artwork,
	 * not the artwork itself. A browser handed bare bytes writes its own
	 * viewer around them, and the policy on those bytes refuses it.
	 */
	preview_frame: string;
	/**
	 * No artwork to publish: no Media Library copy and no private file that
	 * resolves. The same check approval's publication runs
	 * (`Creative_Promoter::has_artwork()`).
	 */
	file_missing: boolean;
	/**
	 * Still waiting to be published.
	 *
	 * Server-derived from "has no Media Library attachment", which is what
	 * published actually means — promotion creates one, and `_aggr_review_state`
	 * is maintained only on the replacement path, so it reads `pending` for
	 * creatives that have been serving for weeks.
	 */
	awaiting?: boolean;
	/**
	 * What reviewers decided about this revision, newest first.
	 *
	 * Absent on a pending replacement: that revision has no decisions yet.
	 * The actor is staff-only; the advertiser card never receives it.
	 */
	decisions?: CreativeDecision[];
};

export type CreativeUpdate = Creative & {
	current_url: string;
	/** Server-derived: the artwork is byte-identical to the current revision. */
	text_only: boolean;
	current_alt: string;
};

export type ChangeRow = {
	field: string;
	label: string;
	from: string;
	to: string;
};

export type ActionRequest = {
	action: string;
	action_label: string;
	reason: string;
};

export type ReviewAction = {
	to: string;
	label: string;
	needs_notes: boolean;
	destructive: boolean;
	positive: boolean;
	/** Nobody has claimed it yet: the server claims and decides in one step. */
	direct: boolean;
};

/** The next campaign nobody has claimed, and how many are waiting. */
export type NextWaiting = { id: number; title: string; waiting: number };

export type AuditEvent = {
	message: string;
	actor: string;
	/** The scheduler or another automated path, not a person. */
	system: boolean;
	created_at: number;
	created_text: string;
	/** The date alone and the time alone, in the site's timezone. */
	day_text: string;
	time_text: string;
	outcome: string;
	/** Translated, and empty for an ordinary success. */
	outcome_label: string;
	/** A status change's two ends, labelled and toned; empty otherwise. */
	from_label: string;
	from_pill: string;
	to_label: string;
	to_pill: string;
};

export type ReadinessCheck = {
	key: string;
	label: string;
	ok: boolean;
	/** The validator's own sentences; empty when the check passes. */
	problems: string[];
};

export type Payment = {
	held: boolean;
	summary: string;
	/** When the release ends, formatted; empty while held. */
	until: string;
	reason: string;
	can_release: boolean;
	durations: Array< { value: number; label: string } >;
	/** Where the Stripe invoice has got to, and its page once issued. */
	invoice: { summary: string; url: string } | null;
};

export type Readiness = {
	ready: boolean;
	checks: ReadinessCheck[];
};

export type LineItem = {
	id: number;
	name: string;
	status: string;
	pricing_model: string;
	goal_type: string;
	/** The three above, translated for reading. */
	status_label: string;
	pricing_label: string;
	goal_label: string;
	pacing_mode: string;
	priority: number;
	weight: number;
	revision: number;
	daily_cap: number;
	lifetime_cap: number;
	/* Decoded server-side. The panel edits the common shapes as fields. */
	targeting_rules: Record< string, unknown >;
	frequency_policy: Record< string, unknown >;
	delivery_settings: Record< string, unknown >;
};

export type Campaign = {
	id: number;
	title: string;
	org_id: number;
	org_name: string;
	edit_url: string;
	status: string;
	status_text: string;
	pill: string;
	placements: string[];
	schedule_text: string;
	submitted_text: string;
	revision: number;
	reviewer: string;
	owner_id: number;
	owner: string;
	/** The title of the campaign this one renews; empty when it is not a renewal. */
	renewal_of: string;
	/** The discount code and what it did to the price, or empty. */
	code: string;
	review_notes: string;
	advertiser_notes: string;
	/** A third-party tracker clicks go through first; empty when there is none. */
	click_tracker: string;
	/** The newest page of the conversation, oldest first. */
	messages: MessageThread;
	creatives: Creative[];
	creative_updates: CreativeUpdate[];
	pending_edits: ChangeRow[];
	/** Whether approving the change alters the ad sizes: a package change does. */
	pending_sizes: boolean;
	/** For a package change, the price moving, in words; otherwise empty. */
	pending_price: string;
	action_request: ActionRequest | [];
	actions: ReviewAction[];
	next: NextWaiting | null;
	can_view_audit: boolean;
	audit: AuditEvent[];
	/**
	 * What blocks approval, from the approval guard's own check; null outside
	 * the statuses where a decision is waiting.
	 */
	readiness: Readiness | null;
	/** Why billing holds the campaign or released it; null when it does neither. */
	payment: Payment | null;
	/** Whether a delivery-policy save would be accepted in this status. */
	delivery_editable: boolean;
	/** Schedule bounds as Unix time; 0 when unscheduled. */
	start_ts: number;
	end_ts: number;
	line_items: LineItem[];
};

export type Advertiser = {
	id: number;
	name: string;
};

/** Someone on the staff who can own a campaign. */
export type Owner = {
	id: number;
	name: string;
};

/** What a bulk action did to each campaign. */
export type BulkResult = {
	results: Array< {
		id: number;
		outcome: 'done' | 'refused' | 'failed';
		code: string;
		message: string;
	} >;
	done: number;
	refused: number;
	failed: number;
};

export type Bootstrap = {
	filter: string;
	search: string;
	paged: number;
	campaignId: number;
	queueUrl: string;
	restPath: string;
	tabs: Tab[];
	queue: Queue;
	campaign: Campaign | null;
	advertisers: Advertiser[];
	/** Staff who can own a campaign. */
	owners: Owner[];
	/** Whether this user may create an advertiser (`aggr_manage_orgs`). */
	canCreateAdvertiser: boolean;
	canBook: boolean;
	/** `POST` here creates an advertiser. */
	organizationsPath: string;
	portalBase: string;

	/**
	 * How a creative is previewed: the widths, and the sandbox the frame
	 * carries. From `Domain\Preview_Frame`, because the advertiser's portal
	 * draws the same frame from PHP and two copies of "a phone is 390 pixels"
	 * are two answers to one question.
	 */
	preview: {
		widths: Record< string, number >;
		sandbox: string;
	};
	i18n: Record< string, string >;
};

/** The action request, when there is one. */
export function requestOf( campaign: Campaign ): ActionRequest | null {
	const request = campaign.action_request;

	return Array.isArray( request ) ? null : request;
}

/** One message in a campaign's conversation. */
export type Message = {
	id: number;
	/** `internal` (staff only) or `advertiser`. */
	visibility: string;
	/** `message`, or `feedback` for the reason behind a review decision. */
	kind: string;
	author: string;
	author_kind: string;
	body: string;
	at: number;
	at_text: string;
	redacted: boolean;
	/** Who removed it and why; empty unless redacted. */
	redaction: string;
};

/** One page of a conversation, oldest first. */
export type MessageThread = {
	items: Message[];
	has_older: boolean;
};
