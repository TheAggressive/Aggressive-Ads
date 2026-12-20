/**
 * WordPress's media library, opened from a button.
 *
 * The screen must also call `wp_enqueue_media()`: the component renders without
 * it, and its button then does nothing.
 */

import type { ReactElement } from 'react';
import { MediaUpload } from '@wordpress/media-utils';

/** The attachment fields these screens read off a media selection. */
export type MediaItem = {
	id?: number;
	url?: string;
	alt?: string;
};

/**
 * `MediaUpload` with the props it actually takes.
 *
 * The package declares the component's props as `Readonly<{}>`, so every prop
 * below is a type error against types that describe nothing. Stating the
 * contract here is narrower than casting the calls away one at a time, and it
 * fails honestly if a future version changes the shape — an `any` would not.
 */
export const MediaPicker = MediaUpload as unknown as ( props: {
	allowedTypes?: string[];
	value?: number;
	onSelect: ( media: MediaItem ) => void;
	render: ( args: { open: () => void } ) => ReactElement;
} ) => ReactElement;
