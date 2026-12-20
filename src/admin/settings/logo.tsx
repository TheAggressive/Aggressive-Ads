/**
 * The portal's logo, in Settings.
 */

import type { ReactElement } from 'react';
import { useState } from '@wordpress/element';
import {
	Button,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { MediaPicker, type MediaItem } from '../shared/media-picker';
import { t } from '../shared/save';

/**
 * Chosen from the media library, or given as an address.
 *
 * It was the address alone, so setting a logo meant uploading it on another
 * screen and copying its address back. The field stays for a logo kept
 * somewhere else, such as a content network.
 */
export function Logo( {
	url,
	canUpload,
	onChange,
}: {
	url: string;
	canUpload: boolean;
	onChange: ( logoUrl: string ) => void;
} ): ReactElement {
	// What the picture shows, which is not what is being typed: following every
	// keystroke would ask a string of half-written hosts for an image.
	const [ shown, setShown ] = useState( url );

	const set = ( next: string ): void => {
		onChange( next );
		setShown( next );
	};

	return (
		<VStack spacing={ 3 }>
			<TextControl
				label={ t( 'logoUrl' ) }
				help={ t( 'logoUrlHelp' ) }
				type="url"
				value={ url }
				onChange={ onChange }
				onBlur={ () => setShown( url ) }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ shown && url ? (
				<img
					className="aggr-settings-logo"
					src={ shown }
					alt={ t( 'logoPreview' ) }
				/>
			) : null }
			{ canUpload || url ? (
				<HStack justify="flex-start" spacing={ 3 } wrap>
					{ canUpload ? (
						<MediaPicker
							allowedTypes={ [ 'image' ] }
							onSelect={ ( media: MediaItem ) => {
								if ( media?.url ) {
									set( media.url );
								}
							} }
							render={ ( { open } ) => (
								<Button
									variant="secondary"
									__next40pxDefaultSize
									onClick={ open }
								>
									{ t( 'logoChoose' ) }
								</Button>
							) }
						/>
					) : (
						<></>
					) }
					{ url ? (
						<Button
							variant="tertiary"
							isDestructive
							__next40pxDefaultSize
							onClick={ () => set( '' ) }
						>
							{ t( 'logoRemove' ) }
						</Button>
					) : (
						<></>
					) }
				</HStack>
			) : null }
		</VStack>
	);
}
