import { wpEvalPhp } from './helpers';
import { snapshotProviderSettings } from './provider-settings-snapshot';

/**
 * 予約テストが変更する設定と投稿を控え、復元する関数を返す。
 * 隔離されたテスト環境で、既存のメニュー・スタッフ・シフト・予約を戻す。
 *
 * @return 復元関数。
 */
export function snapshotBookingFixtures(): () => void {
	const restoreSettings = snapshotProviderSettings();
	const snapshot = wpEvalPhp( `
		global $wpdb;
		$posts = $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE post_type IN ('vkbm_booking', 'vkbm_service_menu', 'vkbm_resource', 'vkbm_shift')", ARRAY_A );
		$ids = array_map( 'intval', array_column( $posts, 'ID' ) );
		$meta = $ids ? $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', $ids ) . ")", ARRAY_A ) : array();
		$terms = $ids ? $wpdb->get_results( "SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN (" . implode( ',', $ids ) . ")", ARRAY_A ) : array();
        if ( $wpdb->last_error ) { throw new RuntimeException( '投稿を退避できませんでした。' ); }
        echo base64_encode( serialize( array( $posts, $meta, $terms ) ) );
	` ).trim();
	if ( ! /^[A-Za-z0-9+/]+={0,2}$/.test( snapshot ) ) {
		throw new Error( '予約テストの投稿を退避できませんでした。' );
	}
	return () => {
		try {
			wpEvalPhp( `
				global $wpdb;
				list( $posts, $meta, $terms ) = unserialize( base64_decode( '${ snapshot }' ) );
				$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('vkbm_booking', 'vkbm_service_menu', 'vkbm_resource', 'vkbm_shift')" );
				$ids = array_unique( array_merge( array_map( 'intval', $ids ), array_map( 'intval', array_column( $posts, 'ID' ) ) ) );
				$wpdb->query( 'START TRANSACTION' );
                if ( $ids ) {
					$list = implode( ',', $ids );
					$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ($list)" );
					$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($list)" );
					$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($list)" );
				}
				foreach ( $posts as $row ) { if ( false === $wpdb->insert( $wpdb->posts, $row ) ) { throw new RuntimeException( '投稿を復元できませんでした。' ); } }
				foreach ( $meta as $row ) { if ( false === $wpdb->insert( $wpdb->postmeta, $row ) ) { throw new RuntimeException( '投稿メタを復元できませんでした。' ); } }
				foreach ( $terms as $row ) { if ( false === $wpdb->insert( $wpdb->term_relationships, $row ) ) { throw new RuntimeException( '分類を復元できませんでした。' ); } }
                $wpdb->query( 'COMMIT' );
                foreach ( $ids as $id ) { clean_post_cache( $id ); }
				$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name REGEXP '^(_site)?_transient_'" );
                wp_cache_flush();
			` );
		} finally {
			restoreSettings();
		}
	};
}
