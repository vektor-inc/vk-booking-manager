export const BODY_VIEW_CLASSES = [
	'vkbm-view-list',
	'vkbm-view-detail',
	'vkbm-view-booking',
	'vkbm-view-account',
	'vkbm-view-confirm',
	'vkbm-view-auth',
];

/**
 * 予約ブロックが描画する画面に対応する body クラスを返す。
 *
 * @param {Object}  state                 予約ブロックの表示状態。
 * @param {number}  state.menuId          選択中のメニュー ID。
 * @param {boolean} state.isDetailView    詳細画面を表示するか。
 * @param {boolean} state.isConfirmScreen 確認画面を表示するか。
 * @param {string}  state.authMode        認証画面の種類。
 * @param {boolean} state.isLoggedIn      ログインしているか。
 * @param {boolean} state.showMenuList    一覧を表示する設定か。
 * @return {string} 現在の画面のクラス。
 */
export const getBodyViewClass = ( {
	menuId,
	isDetailView,
	isConfirmScreen,
	authMode,
	isLoggedIn,
	showMenuList,
} ) => {
	// 確認画面は認証画面より先に描画される。
	if ( isConfirmScreen ) {
		return 'vkbm-view-confirm';
	}

	if ( ( authMode === 'login' || authMode === 'register' ) && ! isLoggedIn ) {
		return 'vkbm-view-auth';
	}

	// 会員情報・予約履歴は上位のユーザー画面分岐に入り、予約画面の詳細や一覧を描画しない。
	if ( isLoggedIn && ( authMode === 'profile' || authMode === 'bookings' ) ) {
		return 'vkbm-view-account';
	}

	if ( isDetailView ) {
		return 'vkbm-view-detail';
	}

	if ( showMenuList && ! menuId && ! isDetailView ) {
		return 'vkbm-view-list';
	}

	return 'vkbm-view-booking';
};
