/**
 * Placement catalogue types, and the body the REST route allowlists.
 */

export const CUSTOM = 'custom';

/**
 * Most breakpoints one placement may declare.
 *
 * Mirrors `Domain\Size_Map::MAX_BREAKPOINTS`. The server trims past it, so a
 * form that let somebody add a seventh would show them a row that vanishes on
 * save.
 */
export const MAX_BREAKPOINTS = 6;

/**
 * Most groups one placement may be filed under.
 *
 * Mirrors `Domain\Placement_Groups::MAX_GROUPS`. The server trims past it, so
 * a form that let somebody add one more would show them a group that vanishes
 * on save.
 */
export const MAX_GROUPS = 20;

export type Placement = {
	id: number;
	name: string;
	slug: string;
	size: string;
	size_preset: string;
	size_width: number;
	size_height: number;
	active: boolean;
	sort_order: number;
	house_attachment_id: number;
	house_click_url: string;
	house_alt: string;

	/**
	 * Preview URL for the chosen image, supplied by the server.
	 *
	 * Not sent back on save. The attachment id is the record; this is what the
	 * form shows so a publisher can see what they picked, and deriving it in
	 * the browser would mean a second opinion about which size to render.
	 */
	house_image_url: string;

	/**
	 * Keep a click on this placement's house advertisement in the same tab.
	 *
	 * Only a house advertisement offers this. A paid creative always opens a
	 * new tab, because the reader it would carry away is the publisher's.
	 */
	house_same_tab: boolean;
	refresh_enabled: boolean;
	refresh_seconds: number;
	refresh_max_per_view: number;

	/**
	 * The largest creative this placement accepts, in bytes.
	 *
	 * Bytes on the wire because that is what the server enforces in; the form
	 * presents kilobytes, because nobody sizes a banner in bytes. Converting
	 * at the edge keeps one unit in the data and the other in the label.
	 */
	max_bytes: number;

	/**
	 * Minimum viewport width to the size served at or above it.
	 *
	 * Keyed by floor rather than expressed as ranges, matching `Domain\Size_Map`:
	 * two floors cannot both be the largest at or below a width, so the mapping
	 * cannot answer twice. A placement that serves one size everywhere has a
	 * single entry at 0.
	 */
	breakpoints: Record< string, string >;

	/**
	 * The groups this placement is filed under, as slugs.
	 *
	 * Organisational only — nothing in delivery reads one. Sorted by the
	 * server, so two placements filed the same way render identically without
	 * the screen sorting again.
	 */
	groups: string[];
};

export type UploadLimits = {
	default: number;
	floor: number;
	ceiling: number;
};

export type RefreshDefaults = {
	enabled: boolean;
	seconds: number;
	max_per_view: number;
};

export type Catalogue = {
	sizes: Record< string, string >;
	refresh_defaults: RefreshDefaults;
	refresh_ceiling: number;
	upload_limits: UploadLimits;

	/** Every group already in use, offered so labels are reused not retyped. */
	all_groups: string[];
	rows: Placement[];
};

export type Bootstrap = {
	view: Catalogue;
	restPath: string;
	/** The Outlook screen, for the same capability; absent means no link. */
	outlookUrl?: string;

	/** The fill report, or empty when this person has none to open. */
	reportsUrl?: string;
	i18n: Record< string, string >;
};

export const EMPTY: Bootstrap = {
	view: {
		sizes: {},
		refresh_defaults: { enabled: false, seconds: 30, max_per_view: 6 },
		refresh_ceiling: 100,
		upload_limits: { default: 153600, floor: 10240, ceiling: 2097152 },
		all_groups: [],
		rows: [],
	},
	restPath: '',
	i18n: {},
};

export const blankPlacement = (
	defaults: RefreshDefaults,
	uploads: UploadLimits
): Placement => ( {
	id: 0,
	name: '',
	slug: '',
	size: '',
	size_preset: '',
	size_width: 0,
	size_height: 0,
	active: true,
	sort_order: 0,
	house_attachment_id: 0,
	house_click_url: '',
	house_alt: '',
	house_image_url: '',
	house_same_tab: false,
	breakpoints: {},
	groups: [],
	refresh_enabled: defaults.enabled,
	refresh_seconds: defaults.seconds,
	refresh_max_per_view: defaults.max_per_view,
	max_bytes: uploads.default,
} );

/**
 * A copy to start a new placement from: everything but its slot slug, which is
 * its own, and inactive, so nothing is on sale until somebody says so.
 *
 * @param row      The placement copied.
 * @param template How a copy is named, with %s for the name.
 */
export function copyOf( row: Placement, template: string ): Placement {
	return {
		...row,
		id: 0,
		// A function: a name holding "$&" is a name, not a pattern.
		name: template.replace( '%s', () => row.name ),
		slug: '',
		active: false,
	};
}

/** The body the REST route allowlists. */
export function body( draft: Placement ): Record< string, unknown > {
	return {
		name: draft.name,
		slug: draft.slug,
		size_preset: draft.size_preset,
		size_width: draft.size_width,
		size_height: draft.size_height,
		sort_order: draft.sort_order,
		is_active: draft.active,
		house_attachment_id: draft.house_attachment_id,
		house_click_url: draft.house_click_url,
		house_alt: draft.house_alt,
		house_same_tab: draft.house_same_tab,
		refresh_enabled: draft.refresh_enabled,
		refresh_seconds: draft.refresh_seconds,
		refresh_max_per_view: draft.refresh_max_per_view,

		/*
		 * Always sent, like breakpoints and for the same reason: this form
		 * knows the answer. The server's omitted-means-unchanged rule is there
		 * for a client that does not know the key exists.
		 */
		max_bytes: draft.max_bytes,

		/*
		 * Always sent, because the form always knows the answer. The server
		 * treats an *absent* key as "leave them alone" — a rule that protects a
		 * client which does not know about breakpoints, not this one, which
		 * does and would be sending its own emptiness as a decision.
		 */
		breakpoints: draft.breakpoints,

		/* Always sent, for the same reason breakpoints always are. */
		groups: draft.groups,
	};
}
