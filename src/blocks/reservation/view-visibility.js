import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { InspectorControls } from '@wordpress/block-editor';
import {
	PanelBody,
	RadioControl,
	CheckboxControl,
	Notice,
	VisuallyHidden,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { parse } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { useState } from '@wordpress/element';
import { VkPanelIcon } from '../shared/vk-panel-icon';
import {
	VIEWS,
	validHiddenViews,
	hiddenFromVisible,
	containsReservation,
	reservationContextById,
	shouldShowPanel,
	addVisibilityAttribute,
} from './view-visibility-utils';

const ATTRIBUTE = 'vkbmHiddenViews';
const TARGETS = [ 'core/cover', 'core/group' ];
const LAST_VISIBLE_HELP = __(
	'To hide this block on this screen, select another screen first.',
	'vk-booking-manager'
);
const LABELS = {
	list: __( 'Menu list', 'vk-booking-manager' ),
	detail: __( 'Menu details', 'vk-booking-manager' ),
	booking: __( 'Menu and date selection', 'vk-booking-manager' ),
	confirm: __( 'Booking confirmation', 'vk-booking-manager' ),
	auth: __( 'Log in and register', 'vk-booking-manager' ),
	account: __( 'Account and booking history', 'vk-booking-manager' ),
};

const VisibilityPanel = ( { BlockEdit, ...props } ) => {
	const [ choosingAt, setChoosingAt ] = useState( null );
	const { postType, hasReservation, containsBooking } = useSelect(
		( select ) => {
			const editor = select( 'core/block-editor' );
			if ( ! props.isSelected ) {
				return {};
			}
			const core = select( 'core' );
			const blocks = editor?.getBlocks() || [];
			const reservationContext = reservationContextById(
				editor,
				props.clientId
			);
			const getPattern = ( ref ) =>
				core?.getEntityRecord( 'postType', 'wp_block', ref )?.content
					?.raw;
			const find = ( items ) => {
				for ( const item of items ) {
					if ( item.clientId === props.clientId ) {
						return item;
					}
					const child = find( item.innerBlocks || [] );
					if ( child ) {
						return child;
					}
				}
				return null;
			};
			const selected = find( blocks );
			return {
				postType: select( 'core/editor' )?.getCurrentPostType(),
				hasReservation:
					reservationContext.hasReservation ||
					containsReservation( blocks, getPattern, parse ),
				containsBooking:
					reservationContext.containsBooking ||
					containsReservation(
						selected ? [ selected ] : [],
						getPattern,
						parse
					),
			};
		},
		[ props.clientId, props.isSelected ]
	);
	if (
		! shouldShowPanel( {
			hasReservation,
			postType,
			hiddenViews: props.attributes[ ATTRIBUTE ],
		} )
	) {
		return <BlockEdit { ...props } />;
	}
	const hidden = validHiddenViews( props.attributes[ ATTRIBUTE ] );
	const visible = VIEWS.filter( ( view ) => ! hidden.includes( view ) );
	const derivedMode =
		hidden.length === 0
			? 'all'
			: visible.length === 1 && visible[ 0 ] === 'list'
			? 'list'
			: 'custom';
	const selectedMode =
		choosingAt === JSON.stringify( hidden ) ? 'custom' : derivedMode;
	const save = ( next ) =>
		props.setAttributes( {
			[ ATTRIBUTE ]: next.length ? next : undefined,
		} );
	return (
		<>
			<BlockEdit { ...props } />
			<InspectorControls>
				<PanelBody
					className="vkbm-view-visibility-panel"
					title={ __(
						'Visibility on booking screens',
						'vk-booking-manager'
					) }
					icon={
						// 予約ブロックを含む間は隠す設定が効かないため、設定済みの見た目にしない。
						<VkPanelIcon
							isActive={ hidden.length > 0 && ! containsBooking }
						/>
					}
					initialOpen={ false }
				>
					{ containsBooking ? (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'This block contains a reservation block, so it cannot be hidden.',
								'vk-booking-manager'
							) }
						</Notice>
					) : (
						<>
							<RadioControl
								label={ __( 'Show on', 'vk-booking-manager' ) }
								selected={ selectedMode }
								options={ [
									{
										label: __(
											'All screens',
											'vk-booking-manager'
										),
										value: 'all',
									},
									{
										label: __(
											'Menu list only',
											'vk-booking-manager'
										),
										value: 'list',
									},
									{
										label: __(
											'Choose screens',
											'vk-booking-manager'
										),
										value: 'custom',
									},
								] }
								onChange={ ( value ) => {
									setChoosingAt(
										value === 'custom'
											? JSON.stringify( hidden )
											: null
									);
									if ( value === 'list' ) {
										save(
											VIEWS.filter(
												( view ) => view !== 'list'
											)
										);
									} else if ( value === 'all' ) {
										save( [] );
									}
								} }
							/>
							{ selectedMode === 'list' && (
								<p className="vkbm-view-visibility-panel__list-warning">
									{ __(
										'If the menu list is disabled in Booking Manager settings, this block will rarely appear.',
										'vk-booking-manager'
									) }
								</p>
							) }
							{ selectedMode === 'custom' && (
								<fieldset className="vkbm-view-visibility-panel__screens">
									<legend>
										<VisuallyHidden>
											{ __(
												'Visible screens',
												'vk-booking-manager'
											) }
										</VisuallyHidden>
									</legend>
									{ VIEWS.map( ( view ) => (
										<CheckboxControl
											key={ view }
											label={ LABELS[ view ] }
											checked={ visible.includes( view ) }
											aria-disabled={
												visible.length === 1 &&
												visible.includes( view )
													? 'true'
													: undefined
											}
											help={
												visible.length === 1 &&
												visible.includes( view )
													? LAST_VISIBLE_HELP
													: undefined
											}
											onChange={ ( checked ) => {
												// 最後の画面は操作できるまま理由を伝え、保存値は変えない。
												if (
													! checked &&
													visible.length === 1
												) {
													speak( LAST_VISIBLE_HELP );
													return;
												}
												const next = checked
													? [ ...visible, view ]
													: visible.filter(
															( item ) =>
																item !== view
													  );
												if ( next.length ) {
													setChoosingAt(
														JSON.stringify(
															hiddenFromVisible(
																next
															)
														)
													);
													save(
														hiddenFromVisible(
															next
														)
													);
												}
											} }
										/>
									) ) }
								</fieldset>
							) }
						</>
					) }
					<p className="vkbm-view-visibility-panel__editor-note">
						{ __(
							'Blocks are always visible in the editor.',
							'vk-booking-manager'
						) }
					</p>
				</PanelBody>
			</InspectorControls>
		</>
	);
};

const withVisibilityPanel = createHigherOrderComponent(
	( BlockEdit ) => ( props ) =>
		TARGETS.includes( props.name ) ? (
			<VisibilityPanel BlockEdit={ BlockEdit } { ...props } />
		) : (
			<BlockEdit { ...props } />
		),
	'withVisibilityPanel'
);

addFilter(
	'blocks.registerBlockType',
	'vkbm/view-visibility-attribute',
	addVisibilityAttribute
);
addFilter(
	'editor.BlockEdit',
	'vkbm/view-visibility-panel',
	withVisibilityPanel
);
