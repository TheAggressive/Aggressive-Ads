<?php
/**
 * One navigation icon.
 *
 * The rail uses the existing inline SVG set without another asset request.
 *
 * Every icon is aria-hidden. The label beside it is the accessible name; a
 * decorative shape announcing itself twice is worse than not announcing at all.
 *
 * @package Aggressive\Ads
 *
 * @var string $aggr_icon Icon name.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aggr_icon = isset( $aggr_icon ) && is_string( $aggr_icon ) ? $aggr_icon : '';

?>
<svg class="aggr-icon" viewBox="0 0 24 24" width="18" height="18" fill="none"
	stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"
	aria-hidden="true" focusable="false">
	<?php
	switch ( $aggr_icon ) {
		case 'dashboard':
			?>
			<rect x="3" y="3" width="7" height="9" rx="1.5" />
			<rect x="14" y="3" width="7" height="5" rx="1.5" />
			<rect x="14" y="12" width="7" height="9" rx="1.5" />
			<rect x="3" y="16" width="7" height="5" rx="1.5" />
			<?php
			break;

		case 'campaigns':
			?>
			<path d="M4 9v6h3l6 4V5L7 9H4z" />
			<path d="M17.5 8.5a5 5 0 0 1 0 7" />
			<?php
			break;

		case 'organization':
			?>
			<path d="M3 21h18" />
			<path d="M5 21V6a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v15" />
			<path d="M13 10h5a1 1 0 0 1 1 1v10" />
			<path d="M8 9h2M8 13h2M8 17h2M16 14h1M16 18h1" />
			<?php
			break;

		case 'billing':
			?>
			<rect x="3" y="5" width="18" height="14" rx="2" />
			<path d="M3 10h18" />
			<path d="M7 15h4" />
			<?php
			break;

		case 'proposals':
			?>
			<path d="M7 3h7l5 5v12a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" />
			<path d="M14 3v5h5" />
			<path d="M9 13l2 2 4-4" />
			<?php
			break;

		case 'account':
			?>
			<circle cx="12" cy="8" r="3.5" />
			<path d="M4.5 20a7.5 7.5 0 0 1 15 0" />
			<?php
			break;

		case 'help':
			?>
			<circle cx="12" cy="12" r="9" />
			<path d="M9.5 9.5a2.5 2.5 0 1 1 3.2 2.4c-.6.2-.7.6-.7 1.1v.5" />
			<path d="M12 17h.01" />
			<?php
			break;

		/*
		 * The two inventory kinds, for the staff Reports tiles. Kept in this
		 * one set so a shape means the same thing on both surfaces;
		 * `src/admin/shared/icon.tsx` draws the React screens' icons to the
		 * same geometry.
		 */
		case 'inventory':
		case 'page':
			?>
			<rect x="4" y="3" width="16" height="18" rx="2" />
			<path d="M8 8h8M8 12h8M8 16h5" />
			<?php
			break;

		case 'refresh':
			?>
			<path d="M20 11a8 8 0 0 0-14.7-4.3L4 8" />
			<path d="M4 4v4h4" />
			<path d="M4 13a8 8 0 0 0 14.7 4.3L20 16" />
			<path d="M20 20v-4h-4" />
			<?php
			break;

		case 'close':
			?>
			<path d="M6 6l12 12" />
			<path d="M18 6L6 18" />
			<?php
			break;
	}
	?>
</svg>
