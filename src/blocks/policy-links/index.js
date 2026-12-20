import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';
import './style.scss';

registerBlockType( metadata, {
	edit: function Edit( { attributes, setAttributes } ) {
		const items = [
			[
				'showCancellationPolicy',
				__( 'Cancellation policy', 'vk-booking-manager' ),
			],
			[
				'showTermsOfService',
				__( 'System Terms of Use', 'vk-booking-manager' ),
			],
			[
				'showPrivacyPolicy',
				__( 'Privacy policy', 'vk-booking-manager' ),
			],
		];
		return (
			<>
				<InspectorControls>
					<PanelBody
						title={ __( 'Display policies', 'vk-booking-manager' ) }
					>
						{ items.map( ( [ key, label ] ) => (
							<ToggleControl
								key={ key }
								label={ label }
								checked={ attributes[ key ] }
								onChange={ ( value ) =>
									setAttributes( { [ key ]: value } )
								}
							/>
						) ) }
					</PanelBody>
				</InspectorControls>
				<div { ...useBlockProps() }>
					<ServerSideRender
						block={ metadata.name }
						attributes={ attributes }
						skipBlockSupportAttributes
					/>
				</div>
			</>
		);
	},
	save: () => null,
} );
