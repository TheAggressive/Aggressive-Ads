/**
 * What the PHP screen hands the bundle, and the labels every part shares.
 */

import { t } from '../shared/save';
import type { Package, Row } from './proposal';

export type ViewPayload = {
	rows: Row[];
	total: number;
	page: number;
	perPage: number;
};

export type Bootstrap = {
	view: ViewPayload;
	restPath: string;
	orderUrl: string;
	organizations: { id: number; name: string }[];
	packages: Package[];
	canApproveDiscount: boolean;
	maxLines: number;
	maxNote: number;
	maxReason: number;
	minExpiry: number;
	maxExpiry: number;
	defaultExpiry: number;
	currencyExponents: Record< string, number >;
	initialId: number;
	initialOrg: number;
	i18n: Record< string, string >;
};

export const EMPTY: Bootstrap = {
	view: { rows: [], total: 0, page: 1, perPage: 25 },
	restPath: '',
	orderUrl: '',
	organizations: [],
	packages: [],
	canApproveDiscount: false,
	maxLines: 20,
	maxNote: 2000,
	maxReason: 500,
	minExpiry: 1,
	maxExpiry: 90,
	defaultExpiry: 14,
	currencyExponents: {},
	initialId: 0,
	initialOrg: 0,
	i18n: {},
};

export const STATE_LABELS: Record< string, string > = {
	requested: 'stateRequested',
	draft: 'stateDraft',
	sent: 'stateSent',
	changes_requested: 'stateChanges',
	accepted: 'stateAccepted',
	declined: 'stateDeclined',
	expired: 'stateExpired',
	withdrawn: 'stateWithdrawn',
};

export const GOAL_LABELS: Record< string, string > = {
	'': 'goalPackage',
	impressions: 'goalImpressions',
	clicks: 'goalClicks',
};

/** A state's word, as the server translated it. */
export function stateLabel( state: string ): string {
	return t( STATE_LABELS[ state ] ?? '' ) || state;
}
