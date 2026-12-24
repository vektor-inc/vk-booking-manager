import { wpEvalPhp } from './helpers';

/**
 * 日付書式と管理者の言語・エディター設定を控え、復元関数を返す。
 *
 * @return 元の状態へ戻す関数。
 */
export function snapshotServicePeriodState(): () => void {
	const snapshot = wpEvalPhp( `
		$user = get_user_by( 'login', 'admin' );
		global $wpdb;
		$keys = array( 'locale', $wpdb->prefix . 'persisted_preferences' );
		$meta = array();
		foreach ( $keys as $key ) { $meta[$key] = get_user_meta( $user->ID, $key, false ); }
		echo base64_encode( serialize( array( $user->ID, get_option( 'date_format', null ), $meta ) ) );
	` ).trim();
	if ( ! /^[A-Za-z0-9+/]+={0,2}$/.test( snapshot ) ) {
		throw new Error( '提供期間テストの設定を退避できませんでした。' );
	}
	return () => {
		wpEvalPhp( `
			list( $id, $format, $meta ) = unserialize( base64_decode( '${ snapshot }' ) );
			if ( null === $format ) { delete_option( 'date_format' ); } else { update_option( 'date_format', $format ); }
			foreach ( $meta as $key => $values ) {
				delete_user_meta( $id, $key );
				foreach ( $values as $value ) { add_user_meta( $id, $key, $value ); }
			}
		` );
	};
}
