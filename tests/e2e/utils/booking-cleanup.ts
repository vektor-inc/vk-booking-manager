import { wpEvalPhp } from './helpers';

/**
 * テスト専用のメニュー・スタッフに紐づく予約を先に消し、投稿の削除を確認する。
 *
 * @param menuIds     テストが作成したメニュー ID。準備前の空文字・0 は無視する。
 * @param resourceIds テストが作成したスタッフ・客室 ID。共有スタッフは渡さない。
 */
export function deleteBookingLinkedFixtures(
	menuIds: Array< string | number >,
	resourceIds: Array< string | number > = []
): void {
	const menus = menuIds.map( Number ).filter( ( id ) => id > 0 );
	const resources = resourceIds.map( Number ).filter( ( id ) => id > 0 );
	if (
		[ ...menus, ...resources ].some(
			( id ) => ! Number.isSafeInteger( id )
		)
	) {
		throw new Error( '後片付けの投稿 ID が不正です。' );
	}
	if ( ! menus.length && ! resources.length ) {
		return;
	}
	wpEvalPhp( `
		$menus = array( ${ menus.join( ',' ) } );
		$resources = array( ${ resources.join( ',' ) } );
		$links = array( 'relation' => 'OR' );
		if ( $menus ) { $links[] = array( 'key' => '_vkbm_booking_service_id', 'value' => $menus, 'compare' => 'IN' ); }
		if ( $resources ) { $links[] = array( 'key' => '_vkbm_booking_resource_id', 'value' => $resources, 'compare' => 'IN' ); }
		$bookings = get_posts( array(
			'post_type' => 'vkbm_booking', 'post_status' => array_keys( get_post_stati() ),
			'numberposts' => -1, 'fields' => 'ids', 'meta_query' => $links,
		) );
		// 予約が残るとメニュー・スタッフの完全削除が拒否されるため、順序を固定する。
		$remaining = array();
		foreach ( array_unique( array_merge( $bookings, $menus, $resources ) ) as $id ) {
			wp_delete_post( $id, true );
			if ( get_post( $id ) ) { $remaining[] = $id; }
		}
		if ( $remaining ) { throw new RuntimeException( 'テスト投稿を削除できませんでした: ' . implode( ',', $remaining ) ); }
	` );
}
