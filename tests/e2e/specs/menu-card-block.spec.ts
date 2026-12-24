/**
 * PR #285: サービス詳細ページの実リクエストを確認する。
 * 属性と権限別の出力・一覧の回帰は tests/phpunit/rendering/ で確認する。
 */
// @category サービスメニュー・ブロック表示
import { test, expect } from '@playwright/test';
import { wpEvalPhp } from '../utils/helpers';

/**
 * トグル検証用のリッチなサービスメニュー（アイキャッチ・抜粋・タグ・料金・所要時間あり）を
 * 1件作成するヘルパー。既存があれば作り直す。作成した投稿IDを返す。
 *
 * Create (or recreate) one rich service menu post with featured image, excerpt,
 * tag, price and duration, so display-item toggles can be asserted.
 *
 * @return 作成したサービスメニューの投稿ID（数値文字列）
 */
function createRichServiceMenu(): string {
	const phpCode = `
		// 既存の検証用サービスを掃除（タイトル一致）。
		$existing = get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'title'       => 'Card Test Service',
			'fields'      => 'ids',
			'numberposts' => -1,
		) );
		foreach ( $existing as $eid ) {
			wp_delete_post( (int) $eid, true );
		}

		$menu_id = wp_insert_post( array(
			'post_type'    => 'vkbm_service_menu',
			'post_status'  => 'publish',
			'post_title'   => 'Card Test Service',
			'post_excerpt' => 'カードテスト用の抜粋テキストです。',
			'post_content' => '本文ダミー。',
		) );

		// 料金・所要時間メタ（render_meta_information が読む）。
		update_post_meta( $menu_id, '_vkbm_base_price', 5000 );
		update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
		// 担当できるスタッフがいないメニューは一覧に出ず、編集画面でも保存できない（#1144）ため、「すべて」を担当にする。
		update_post_meta( $menu_id, '_vkbm_staff_all', '1' );

		// サービスタグ（タクソノミー vkbm_service_menu_tag）。
		wp_set_object_terms( $menu_id, array( 'カードテストタグ' ), 'vkbm_service_menu_tag', false );

		// アイキャッチ画像（ダミー添付を生成して割り当て）。1x1 PNG を base64 から書き出す。
		$png_b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
		$upload = wp_upload_bits( 'card-test-thumb.png', null, base64_decode( $png_b64 ) );
		if ( empty( $upload['error'] ) ) {
			$filetype = wp_check_filetype( $upload['file'], null );
			$attach_id = wp_insert_attachment( array(
				'post_mime_type' => $filetype['type'],
				'post_title'     => 'card-test-thumb',
				'post_status'    => 'inherit',
			), $upload['file'], $menu_id );
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$meta = wp_generate_attachment_metadata( $attach_id, $upload['file'] );
			wp_update_attachment_metadata( $attach_id, $meta );
			set_post_thumbnail( $menu_id, $attach_id );
		}

		echo (int) $menu_id;
	`;
	const id = wpEvalPhp( phpCode ).trim();
	if ( ! /^\d+$/.test( id ) || Number( id ) <= 0 ) {
		throw new Error( `Failed to create rich service menu: "${ id }"` );
	}
	return id;
}

/**
 * 投稿IDからフロントのパーマリンクを「相対URL」で取得するヘルパー。
 * baseURL ルール: 絶対URLをハードコードしない（page.goto には相対パスを渡す）。
 *
 * サービスメニュー CPT は rewrite=false のため、パーマリンクは
 * `/?vkbm_service_menu=<slug>` のようなクエリ文字列形式になる。
 * そのため path だけでなくクエリ文字列も保持して返す。
 *
 * @param postId 投稿ID（数値文字列）
 * @return サイトルートからの相対URL（path + query。例: /?vkbm_service_menu=card-test-service）
 */
function getRelativePermalink( postId: string ): string {
	if ( ! /^\d+$/.test( postId ) ) {
		throw new Error( `Invalid postId: "${ postId }"` );
	}
	const phpCode = `
		$url   = get_permalink( ${ Number.parseInt( postId, 10 ) } );
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		echo $path . $query;
	`;
	const rel = wpEvalPhp( phpCode ).trim();
	if ( ! rel.startsWith( '/' ) ) {
		throw new Error( `Unexpected permalink: "${ rel }"` );
	}
	return rel;
}

/**
 * menu-card ブロックのブロックコメント文字列を生成するヘルパー。
 *
 * @param attrs ブロック属性（JSON シリアライズして埋め込む）
 * @return ブロックコメント文字列
 */
function menuCardBlock( attrs: Record< string, unknown > = {} ): string {
	const json = JSON.stringify( attrs );
	return `<!-- wp:vk-booking-manager/menu-card ${ json } /-->`;
}

test.describe( 'PR #285: サービスカードブロック', () => {
	let richMenuId: string;
	let richMenuPath: string;

	// 検証用のリッチなサービスメニューと、各シナリオ用の投稿を用意する。
	test.beforeAll( () => {
		// @step 管理画面で、アイキャッチ画像・抜粋・サービスタグ・料金・所要時間を設定したサービス「Card Test Service」を作り、その本文にサービスカードブロック（「対象のサービス」は未選択＝表示中のサービス）を置いて公開しておく
		richMenuId = createRichServiceMenu();

		// 1. 自動表示: サービス詳細ページ本文に menu-card（自動モード）を埋め込む。
		const autoContent = Buffer.from(
			menuCardBlock( { selectedMenuId: 0 } )
		).toString( 'base64' );
		// サービスメニュー詳細ページ自体に置く想定なので、richMenu の本文を更新する。
		const autoPhp = `
			wp_update_post( array(
				'ID'           => ${ Number.parseInt( richMenuId, 10 ) },
				'post_content' => base64_decode( '${ autoContent }' ),
			) );
			echo 'OK';
		`;
		expect( wpEvalPhp( autoPhp ) ).toContain( 'OK' );

		richMenuPath = getRelativePermalink( richMenuId );
	} );

	/**
	 * シナリオ1: サービス詳細ページに自動モードで配置 → 表示中サービスのカードが1枚。
	 * 詳細ボタンが出ず・予約ボタンが出る。
	 */
	test( '1. 自動表示: 詳細ページで表示中サービスのカード1枚・詳細ボタンなし・予約ボタンあり', async ( {
		page,
	} ) => {
		// @step ログアウトした状態で、サービス「Card Test Service」の詳細ページを開く
		await page.goto( richMenuPath );
		await page.waitForLoadState( 'domcontentloaded' );

		// カードが1枚表示されている。
		// @check サービスカードが1枚だけ表示され、カードのタイトルが「Card Test Service」になっている
		const card = page.locator( '.vkbm-menu-card .vkbm-menu-loop__item' );
		await expect( card ).toHaveCount( 1 );

		// タイトルが表示中サービスのもの。
		await expect(
			card.locator( '.vkbm-menu-loop__card-title' )
		).toContainText( 'Card Test Service' );

		// 予約ボタンが出る。
		// @check カードに「予約に進む」ボタンがあり、「詳細を見る」ボタンは無い
		await expect(
			card.locator( '.vkbm-menu-loop__button--reserve' )
		).toHaveCount( 1 );

		// 詳細ボタン（primary, reserve でない方）が出ない。
		await expect(
			card.locator( '.vkbm-menu-loop__button.vkbm-button__primary' )
		).toHaveCount( 0 );
	} );
} );
