import { wpEvalPhp } from './helpers';

/**
 * 指定したオプションの存在と値を控え、復元関数を返す。
 *
 * @param names 退避するオプション名。
 * @return 復元関数。
 */
export function snapshotOptions( names: string[] ): () => void {
	const keys = Buffer.from( JSON.stringify( names ) ).toString( 'base64' );
	const saved = wpEvalPhp( `
 $saved = array();
 foreach ( json_decode( base64_decode( '${ keys }' ), true ) as $name ) {
  $value = get_option( $name, null );
  $saved[$name] = $value;
 }
 echo base64_encode( serialize( $saved ) );
 ` ).trim();
	if ( ! /^[A-Za-z0-9+/]+={0,2}$/.test( saved ) ) {
		throw new Error( 'オプションを退避できませんでした。' );
	}
	return () => {
		wpEvalPhp( `foreach ( unserialize( base64_decode( '${ saved }' ) ) as $name => $value ) {
   if ( null === $value ) { delete_option( $name ); }
   else { update_option( $name, $value ); }
  }` );
	};
}
