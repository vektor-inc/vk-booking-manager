export const VIEWS = [
	'list',
	'detail',
	'booking',
	'confirm',
	'auth',
	'account',
];
const RESERVATION = 'vk-booking-manager/reservation';
const TARGETS = [ 'core/cover', 'core/group' ];
const ATTRIBUTE = 'vkbmHiddenViews';

/**
 * 許可された画面名だけを返す。
 *
 * @param {unknown} value 保存値。
 * @return {string[]} 画面名。
 */
export const validHiddenViews = ( value ) =>
	Array.isArray( value )
		? [ ...new Set( value.filter( ( view ) => VIEWS.includes( view ) ) ) ]
		: [];

/**
 * 表示画面から保存用の非表示画面を作る。
 *
 * @param {string[]} visible 表示画面。
 * @return {string[]|null} 非表示画面。表示先がない場合は null。
 */
export const hiddenFromVisible = ( visible ) => {
	const selected = VIEWS.filter( ( view ) => visible.includes( view ) );
	return selected.length
		? VIEWS.filter( ( view ) => ! selected.includes( view ) )
		: null;
};

/**
 * エディタ中のブロック列に予約ブロックがあるか。
 *
 * @param {Object[]}                      blocks       ブロック列。
 * @param {(ref: number) => string|null}  getPattern   同期パターンの内容を読む関数。
 * @param {(content: string) => Object[]} parsePattern ブロックを解析する関数。
 * @param {Set}                           seen         解析済みの参照 ID。
 * @return {boolean} 予約ブロックがあるか。
 */
export const containsReservation = (
	blocks,
	getPattern = () => null,
	parsePattern = () => [],
	seen = new Set()
) =>
	( blocks || [] ).some( ( block ) => {
		if ( block.name === RESERVATION ) {
			return true;
		}
		const reference = block.name === 'core/block' && block.attributes?.ref;
		if ( reference && ! seen.has( reference ) ) {
			seen.add( reference );
			const content = getPattern( reference );
			if (
				content &&
				containsReservation(
					parsePattern( content ),
					getPattern,
					parsePattern,
					seen
				)
			) {
				return true;
			}
		}
		return containsReservation(
			block.innerBlocks,
			getPattern,
			parsePattern,
			seen
		);
	} );

/**
 * 本文が getBlocks のツリーに無くても予約ブロックの ID と親を照合する。
 *
 * @param {Object} editor   ブロックエディタの selector。
 * @param {string} clientId 選択中ブロックの ID。
 * @return {{hasReservation: boolean, containsBooking: boolean}} 判定結果。
 */
export const reservationContextById = ( editor, clientId ) => {
	const ids = editor?.getBlocksByName( RESERVATION ) || [];
	return {
		hasReservation: ids.length > 0,
		containsBooking: ids.some(
			( id ) =>
				id === clientId ||
				editor.getBlockParents( id ).includes( clientId )
		),
	};
};

/**
 * 設定欄を表示できる編集文脈か。
 *
 * @param {Object}   options                編集文脈。
 * @param {boolean}  options.hasReservation ページ内に予約ブロックがあるか。
 * @param {string}   options.postType       投稿タイプ。
 * @param {string[]} options.hiddenViews    保存済みの非表示画面。
 * @return {boolean} 表示可能か。
 */
export const shouldShowPanel = ( { hasReservation, postType, hiddenViews } ) =>
	hasReservation ||
	[ 'wp_template', 'wp_template_part', 'wp_block' ].includes( postType ) ||
	Array.isArray( hiddenViews );

/**
 * 対象ブロックに属性を登録する。
 *
 * @param {Object} settings ブロック設定。
 * @param {string} name     ブロック名。
 * @return {Object} 更新されたブロック設定。
 */
export const addVisibilityAttribute = ( settings, name ) => {
	if ( ! TARGETS.includes( name ) ) {
		return settings;
	}
	return {
		...settings,
		attributes: {
			...settings.attributes,
			[ ATTRIBUTE ]: { type: 'array', items: { type: 'string' } },
		},
	};
};
