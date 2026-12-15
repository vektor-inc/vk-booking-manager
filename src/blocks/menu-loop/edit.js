import {
	buildMenuLabels,
	menuLabelText,
} from '../reservation/components/menu-label';
import { __, _x } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
	CheckboxControl,
	Notice,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import { useEffect, useMemo } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import metadata from './block.json';
import { flattenBlocks, sanitizeIdentifier } from '../shared/utils';

const { menuLabelPlural } = buildMenuLabels(
	window.vkbmAdminMenuLabels?.menuLabel,
	window.vkbmAdminMenuLabels?.menuLabelPlural
);

const ORDER_BY_OPTIONS = [
	{
		label: menuLabelText(
			menuLabelPlural,
			__( 'Menu order', 'vk-booking-manager' ),
			/* translators: %1$s: 設定したメニューの呼び方（複数形）。 */
			__( '%1$s order', 'vk-booking-manager' )
		),
		value: 'menu_order',
	},
	{ label: __( 'title', 'vk-booking-manager' ), value: 'title' },
	{ label: __( 'Release date', 'vk-booking-manager' ), value: 'date' },
	{ label: __( 'Update date', 'vk-booking-manager' ), value: 'modified' },
	{ label: __( 'random', 'vk-booking-manager' ), value: 'rand' },
];

const ORDER_OPTIONS = [
	{ label: __( 'ascending order', 'vk-booking-manager' ), value: 'ASC' },
	{ label: __( 'descending order', 'vk-booking-manager' ), value: 'DESC' },
];

const DISPLAY_MODE_OPTIONS = [
	{ label: __( 'card', 'vk-booking-manager' ), value: 'card' },
	{ label: __( 'text', 'vk-booking-manager' ), value: 'text' },
];

const IMAGE_ASPECT_RATIO_OPTIONS = [
	{
		label: __( 'Match content height', 'vk-booking-manager' ),
		value: 'content',
	},
	{
		label: _x( 'Original', 'image aspect ratio', 'vk-booking-manager' ),
		value: 'original',
	},
	{ label: __( 'Square - 1:1', 'vk-booking-manager' ), value: '1-1' },
	{ label: __( 'Standard - 4:3', 'vk-booking-manager' ), value: '4-3' },
	{ label: __( 'Wide - 16:9', 'vk-booking-manager' ), value: '16-9' },
];

const GROUP_FILTER_MODE_OPTIONS = [
	{ label: __( 'All service groups', 'vk-booking-manager' ), value: 'all' },
	{
		label: __( 'Specified service group', 'vk-booking-manager' ),
		value: 'selected',
	},
];

// サービスグループを読み込めていないときに使う空の一覧
const EMPTY_SERVICE_GROUPS = [];

const generateLoopId = ( takenIds ) => {
	let suffix = 1;
	while ( takenIds.has( `loop-${ suffix }` ) ) {
		suffix += 1;
	}
	return `loop-${ suffix }`;
};

const EditComponent = ( { attributes, setAttributes, clientId } ) => {
	const blockProps = useBlockProps();
	// ページ内のブロック一覧と、サービスグループの一覧を読む。
	// useSelect の中で絞り込んだり空配列を作ったりすると毎回新しい配列になり、エディタで何か変わるたびに
	// 再描画されてコンソールに警告が出るため、ここでは取得した値をそのまま返し、整形は外で行う。
	const { blocks, groups } = useSelect(
		( select ) => ( {
			blocks: select( 'core/block-editor' ).getBlocks(),
			groups: select( 'core' ).getEntityRecords(
				'taxonomy',
				'vkbm_service_menu_group',
				{ per_page: -1, orderby: 'name', order: 'asc' }
			),
		} ),
		[]
	);

	// 入れ子のブロックを平らに並べ、メニューループだけを取り出す。
	const loopBlocks = useMemo(
		() =>
			flattenBlocks( blocks ).filter(
				( block ) => block?.name === metadata.name
			),
		[ blocks ]
	);

	// 読み込み中・取得できないときは空の一覧として扱う。
	const serviceGroups = Array.isArray( groups )
		? groups
		: EMPTY_SERVICE_GROUPS;

	const otherLoopIds = useMemo( () => {
		const ids = new Set();
		loopBlocks
			.filter( ( block ) => block.clientId !== clientId )
			.forEach( ( block ) => {
				if ( block?.attributes?.loopId ) {
					ids.add( block.attributes.loopId );
				}
			} );
		return ids;
	}, [ loopBlocks, clientId ] );

	useEffect( () => {
		if ( attributes.loopId ) {
			return;
		}
		setAttributes( { loopId: generateLoopId( otherLoopIds ) } );
	}, [ attributes.loopId, otherLoopIds, setAttributes ] );

	const duplicateId =
		attributes.loopId &&
		loopBlocks.some(
			( block ) =>
				block.clientId !== clientId &&
				block?.attributes?.loopId === attributes.loopId
		);

	const selectedGroupIds = Array.isArray( attributes.selectedGroupIds )
		? attributes.selectedGroupIds
		: [];

	// 全グループ表示では、グループ設定でテキストからカードに切り替わる場合がある。
	const isCardMode = ( attributes.displayMode || 'card' ) === 'card';
	const isAllGroups = ( attributes.groupFilterMode || 'all' ) === 'all';
	const canDisplayCards = isCardMode || isAllGroups;

	// 設定の対象を先に伝え、固定比率の説明を続ける。
	const imageAspectRatioHelp = [];
	if ( ! isCardMode && isAllGroups ) {
		imageAspectRatioHelp.push(
			__(
				'Sets the image ratio for service groups displayed as cards.',
				'vk-booking-manager'
			)
		);
	}
	if ( [ '1-1', '4-3', '16-9' ].includes( attributes.imageAspectRatio ) ) {
		imageAspectRatioHelp.push(
			__(
				'The selected ratio also applies when images appear above the content, such as on smartphones.',
				'vk-booking-manager'
			)
		);
	}

	const toggleGroupSelection = ( termId, checked ) => {
		const id = Number( termId );
		if ( ! id ) {
			return;
		}
		const next = checked
			? Array.from( new Set( [ ...selectedGroupIds, id ] ) )
			: selectedGroupIds.filter( ( existing ) => existing !== id );
		setAttributes( { selectedGroupIds: next } );
	};

	return (
		<>
			<InspectorControls>
				<PanelBody
					title={ menuLabelText(
						menuLabelPlural,
						__( 'Menu display settings', 'vk-booking-manager' ),
						/* translators: %1$s: 設定したメニューの呼び方（複数形）。 */
						__( '%1$s display settings', 'vk-booking-manager' )
					) }
				>
					<TextControl
						label={ __( 'Menu loop ID', 'vk-booking-manager' ) }
						help={ __(
							'This is an identifier for linking with the search block.',
							'vk-booking-manager'
						) }
						value={ attributes.loopId || '' }
						onChange={ ( value ) =>
							setAttributes( {
								loopId: sanitizeIdentifier( value ),
							} )
						}
					/>
					{ duplicateId && (
						<Notice status="error" isDismissible={ false }>
							{ __(
								'A menu loop with the same ID exists. Please change to another ID.',
								'vk-booking-manager'
							) }
						</Notice>
					) }
					<SelectControl
						label={ __( 'display mode', 'vk-booking-manager' ) }
						value={ attributes.displayMode || 'card' }
						options={ DISPLAY_MODE_OPTIONS }
						onChange={ ( value ) =>
							setAttributes( { displayMode: value } )
						}
					/>
					<ToggleControl
						label={ __(
							'Do not display the proceed to reservation button',
							'vk-booking-manager'
						) }
						checked={ ! attributes.showReserveButton }
						onChange={ ( value ) =>
							setAttributes( { showReserveButton: ! value } )
						}
					/>
					<SelectControl
						label={ __( 'Sort', 'vk-booking-manager' ) }
						value={ attributes.orderBy }
						options={ ORDER_BY_OPTIONS }
						onChange={ ( value ) =>
							setAttributes( { orderBy: value } )
						}
					/>
					<SelectControl
						label={ __( 'sort order', 'vk-booking-manager' ) }
						value={ attributes.order }
						options={ ORDER_OPTIONS }
						onChange={ ( value ) =>
							setAttributes( { order: value } )
						}
					/>
					<SelectControl
						label={ __( 'service group', 'vk-booking-manager' ) }
						value={ attributes.groupFilterMode || 'all' }
						options={ GROUP_FILTER_MODE_OPTIONS }
						onChange={ ( value ) =>
							setAttributes( { groupFilterMode: value } )
						}
					/>
					{ ( attributes.groupFilterMode || 'all' ) ===
						'selected' && (
						<div className="vkbm-menu-loop__group-filter">
							{ serviceGroups.length === 0 ? (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ __(
										'Service group has not been registered yet.',
										'vk-booking-manager'
									) }
								</Notice>
							) : (
								serviceGroups.map( ( group ) => (
									<CheckboxControl
										key={ group.id }
										label={ group.name }
										checked={ selectedGroupIds.includes(
											group.id
										) }
										onChange={ ( checked ) =>
											toggleGroupSelection(
												group.id,
												checked
											)
										}
									/>
								) )
							) }
						</div>
					) }
					<ToggleControl
						label={ __(
							'Do not display service group name',
							'vk-booking-manager'
						) }
						checked={ Boolean( attributes.hideGroupTitle ) }
						onChange={ ( value ) =>
							setAttributes( { hideGroupTitle: value } )
						}
					/>
				</PanelBody>
				<PanelBody
					title={ __( 'Display element', 'vk-booking-manager' ) }
					initialOpen={ false }
				>
					<ToggleControl
						label={ __(
							'Display featured image',
							'vk-booking-manager'
						) }
						checked={ attributes.showImage }
						onChange={ ( value ) =>
							setAttributes( { showImage: value } )
						}
					/>
					{ attributes.showImage && canDisplayCards && (
						<SelectControl
							label={ __(
								'Image aspect ratio',
								'vk-booking-manager'
							) }
							value={ attributes.imageAspectRatio }
							options={ IMAGE_ASPECT_RATIO_OPTIONS }
							onChange={ ( value ) =>
								setAttributes( { imageAspectRatio: value } )
							}
							help={
								imageAspectRatioHelp.length
									? imageAspectRatioHelp.map( ( text ) => (
											<span
												key={ text }
												style={ { display: 'block' } }
											>
												{ text }
											</span>
									  ) )
									: undefined
							}
						/>
					) }
					<ToggleControl
						label={ __( 'View Service Tag', 'vk-booking-manager' ) }
						checked={ attributes.showCategories }
						onChange={ ( value ) =>
							setAttributes( { showCategories: value } )
						}
					/>
					<ToggleControl
						label={ __( 'Show excerpt', 'vk-booking-manager' ) }
						checked={ attributes.showExcerpt }
						onChange={ ( value ) =>
							setAttributes( { showExcerpt: value } )
						}
					/>
					<ToggleControl
						label={ __(
							'Show required time/price',
							'vk-booking-manager'
						) }
						checked={ attributes.showMeta }
						onChange={ ( value ) =>
							setAttributes( { showMeta: value } )
						}
					/>
					<ToggleControl
						label={ __(
							'Show details button',
							'vk-booking-manager'
						) }
						checked={ attributes.showDetailButton }
						onChange={ ( value ) =>
							setAttributes( { showDetailButton: value } )
						}
					/>
					<TextControl
						label={ __( 'Zero messages', 'vk-booking-manager' ) }
						help={ __(
							'If the field is left blank, automatic text will be displayed.',
							'vk-booking-manager'
						) }
						value={ attributes.emptyMessage }
						onChange={ ( value ) =>
							setAttributes( { emptyMessage: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<ServerSideRender
					block={ metadata.name }
					attributes={ attributes }
				/>
			</div>
		</>
	);
};

export default EditComponent;
