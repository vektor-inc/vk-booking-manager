import { wpEvalPhp } from './helpers';

/**
 * プロバイダー設定の有無と値を控え、元へ戻す関数を返す。
 * 設定を書き換える前に呼び、返された関数を afterAll で実行する。
 *
 * @return 設定を復元する関数。
 */
export function snapshotProviderSettings(): () => void {
	const snapshot = wpEvalPhp( `
		$value = get_option( 'vkbm_provider_settings', null );
		echo base64_encode( serialize( $value ) );
	` ).trim();
	if ( ! /^[A-Za-z0-9+/]+={0,2}$/.test( snapshot ) ) {
		throw new Error( 'プロバイダー設定を退避できませんでした。' );
	}
	return () => {
		wpEvalPhp( `
			$value = unserialize( base64_decode( '${ snapshot }' ) );
			if ( null === $value ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $value );
			}
		` );
	};
}
