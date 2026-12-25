/**
 * The sales dashboard's payload, as `Sales_Screen` and `Sales_Data` send it.
 */

/** Amounts keyed by ISO 4217 code, in each currency's minor unit. */
export type Amounts = Record< string, number >;

export type Month = {
	key: string;
	currency: string;
	sold: number;
	paid_directly: number;
	invoiced: number;
	collected: number;
	refunded: number;
	credited: number;
	written_off: number;
};

export type Advertiser = {
	id: number;
	name: string;
	url: string;
	currency: string;
	sold: number;
	campaigns: number;
	collected: number;
	owed: number;
};

export type PackageRow = {
	id: number;
	name: string;
	url: string;
	currency: string;
	sold: number;
	campaigns: number;
};

export type RenewalGroup = { campaigns: number; sold: Amounts };

export type Renewals = Record<
	'renewed' | 'offered' | 'declined' | 'none',
	RenewalGroup
>;

export type Shortfalls = {
	behind: number;
	short: number;
	uninvoiced: number;
	credit: Amounts;
};

export type Inventory = {
	window: { from: string; to: string };
	totals: {
		placements: number;
		forecast: number;
		committed: number;
		remaining: number;
		unforecast: number;
		oversold: number;
	};
};

export type SalesView = {
	months: Month[];
	current: string;
	owed: Amounts;
	overdue: number;
	advertisers: Advertiser[];
	packages: PackageRow[];
	renewals: Renewals | null;
	shortfalls: Shortfalls | null;
	inventory: Inventory | null;
};

export type SalesPayload = {
	view: SalesView;
	currencyExponents: Record< string, number >;
	billingUrl: string;
	opportunitiesUrl: string;
	shortfallsUrl: string;
	outlookUrl: string;
	i18n: Record< string, string >;
};
