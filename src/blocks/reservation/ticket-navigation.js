/**
 * 現在の予約ページを保ち、選択と認証の引き継ぎだけを除く。
 * @param {string} href 現在のURL。
 * @return {string} メニュー選択先。
 */
export function ticketMenuUrl( href = window.location.href ) {
	const url = new URL( href );
	for ( const key of [ 'menu_id', 'date', 'vkbm_auth', 'draft' ] ) {
		url.searchParams.delete( key );
	}
	return url.href;
}
