/**
 * 宿泊日程の詳細経由の引き継ぎ、未指定・不完全・受付不可日程と通信遅延（#767）。
 * 設定は変更前に退避し、準備が失敗した場合も afterAll で復元する。
 */
// @category 宿泊予約
import { test, expect, Page } from '@playwright/test';
import {
	wpEvalPhp,
	createShiftForMonth,
	getCurrentAndNextTokyoMonths,
	getTokyoDateParts,
} from '../utils/helpers';
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { configureProviderSettings } from '../utils/setup';

const PREFIX = 'E2E767';

const NIGHT_MENU_TITLE = `${ PREFIX } Night Plan`;

let restoreSettings: ( () => void ) | undefined;
let bookingUrl = '';
let roomId = '';
let nightMenuId = '';

/**
 * 今日（Asia/Tokyo）から offset 日後の日付を YYYY-MM-DD で返す。
 *
 * @param offset 日数（負の値は過去）
 * @return YYYY-MM-DD
 */
function tokyoIsoAfter( offset: number ): string {
	const date = new Date( Date.now() + offset * 24 * 60 * 60 * 1000 );
	const { year, month, day } = getTokyoDateParts( date );
	return `${ year }-${ month }-${ day }`;
}

/**
 * offset 日後以降で、チェックイン日とチェックアウト日が同じ月に収まる最初の日程を返す。
 *
 * 宿泊の日程選択カレンダーは1か月分だけを表示し、表示月の外の日は押せない空のマスになる。
 * 月をまたぐ日程（例: 10/31〜11/2）だとチェックアウト日が画面に出ず、
 * 選択済みの日の数を数えるテストが実行日によって失敗するため、同じ月に収まる日程を使う。
 *
 * @param offset 最初に試すチェックイン日（今日から何日後か）
 * @param nights 泊数
 * @return チェックイン日・チェックアウト日（YYYY-MM-DD）
 */
function tokyoStayInOneMonth(
	offset: number,
	nights: number
): { checkIn: string; checkOut: string } {
	for ( let start = offset; start < offset + 31; start++ ) {
		const checkIn = tokyoIsoAfter( start );
		const checkOut = tokyoIsoAfter( start + nights );
		// YYYY-MM が同じなら同じ月に収まる。
		if ( checkIn.slice( 0, 7 ) === checkOut.slice( 0, 7 ) ) {
			return { checkIn, checkOut };
		}
	}
	throw new Error( '同じ月に収まる日程が見つかりませんでした' );
}

/**
 * PHP を実行し、出力が正の整数（post ID）であることを確かめて返す。
 *
 * @param php   実行する PHP（最後に ID を echo する）
 * @param label エラーメッセージ用の名前
 * @return post ID（数値文字列）
 */
function insertAndGetId( php: string, label: string ): string {
	const result = wpEvalPhp( php ).trim();
	if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
		throw new Error( `${ label } seeding failed: "${ result }"` );
	}
	return result;
}

/**
 * このスペックが作ったデータを接頭辞で探して消す（予約 → シフト → プラン → 客室の順）。
 */
function cleanupSeededData(): void {
	wpEvalPhp( `
		$prefix = '${ PREFIX }';
		$find = static function ( $post_type ) use ( $prefix ) {
			$ids = array();
			foreach ( get_posts( array(
				'post_type'   => $post_type,
				'post_status' => 'any',
				'numberposts' => -1,
				's'           => $prefix,
			) ) as $p ) {
				if ( 0 === strpos( $p->post_title, $prefix ) ) { $ids[] = $p->ID; }
			}
			return $ids;
		};
		$rooms = $find( 'vkbm_resource' );
		$menus = $find( 'vkbm_service_menu' );
		if ( $rooms ) {
			foreach ( get_posts( array(
				'post_type'   => 'vkbm_shift',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => array( array( 'key' => '_vkbm_shift_resource_id', 'value' => $rooms, 'compare' => 'IN' ) ),
			) ) as $sid ) { wp_delete_post( $sid, true ); }
		}
		foreach ( $menus as $mid ) { wp_delete_post( $mid, true ); }
		foreach ( $rooms as $rid ) { wp_delete_post( $rid, true ); }
		echo 'ok';
	` );
}

/**
 * 詳細表示のカードの「予約に進む」を押す。
 *
 * @param page Playwright の Page
 */
async function clickReserveInDetail( page: Page ) {
	await page
		.locator(
			'.vkbm-reservation-detail__card a.vkbm-menu-loop__button--reserve'
		)
		.click();
}

test.describe.serial( '宿泊日程の引き継ぎ', () => {
	test.beforeAll( async () => {
		restoreSettings = snapshotProviderSettings();
		bookingUrl = wpEvalPhp( `echo home_url( '/booking/' );` ).trim();
		// 宿泊用の客室・泊のプラン（詳細ページ ON）。当月＋翌月のシフトを入れる。
		// @step 客室を1つ作って当月と翌月のシフトを入れ、その客室を担当にした「詳細ページを使う」を有効にした泊のプランを作っておく
		roomId = insertAndGetId(
			`
			$id = wp_insert_post( array(
				'post_type'   => 'vkbm_resource',
				'post_status' => 'publish',
				'post_title'  => '${ PREFIX } Room',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			echo $id;
		`,
			'room'
		);
		for ( const { year, month } of getCurrentAndNextTokyoMonths() ) {
			createShiftForMonth( roomId, year, month );
		}
		nightMenuId = insertAndGetId(
			`
			$id = wp_insert_post( array(
				'post_type'    => 'vkbm_service_menu',
				'post_status'  => 'publish',
				'post_title'   => '${ NIGHT_MENU_TITLE }',
				'post_content' => '<!-- wp:paragraph --><p>767 night body</p><!-- /wp:paragraph -->',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( roomId ) } ) );
			update_post_meta( $id, '_vkbm_base_price', 10000 );
			update_post_meta( $id, '_vkbm_booking_unit', 'night' );
			update_post_meta( $id, '_vkbm_use_detail_page', '1' );
			echo $id;
		`,
			'night menu'
		);
		await configureProviderSettings( {
			industry_preset: 'lodging',
			reservation_show_menu_search: 1,
			reservation_date_search_enabled: 1,
			reservation_show_menu_list: 1,
			service_menu_detail_display_mode: 'block',
			reservation_page_url: bookingUrl,
		} );
	} );
	test.afterAll( () => {
		try {
			cleanupSeededData();
		} finally {
			restoreSettings?.();
		}
	} );

	// @title #767 宿泊日程の指定あり・なし・片方だけの引き継ぎ
	test( '#767 宿泊日程の指定あり・なし・片方だけの引き継ぎ', async ( {
		page,
	} ) => {
		await test.step( '#767 チェックイン日・チェックアウト日が詳細経由で日程選択に入力済みで開き、日程を指定しないときは未入力で開く', async () => {
			// @step 予約ページを開き、絞り込み検索でチェックイン日（3日後）とチェックアウト日（その2日後）を入れる
			const { checkIn, checkOut } = tokyoStayInOneMonth( 3, 2 );
			await page.goto( '/booking/' );
			const inputs = page.locator(
				'input.vkbm-plan-summary__date-input'
			);
			await inputs.nth( 0 ).fill( checkIn );
			await inputs.nth( 1 ).fill( checkOut );
			// @check アドレスバーの URL にチェックイン日とチェックアウト日が付く
			await expect( page ).toHaveURL(
				new RegExp(
					`date=${ checkIn }.*check_out_date=${ checkOut }|check_out_date=${ checkOut }.*date=${ checkIn }`
				)
			);

			// @check 泊のプランの「詳細を見る」のリンク先に、チェックイン日とチェックアウト日が付く
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ nightMenuId }"] a.vkbm-button__primary`
			);
			await expect( detailLink ).toBeVisible( { timeout: 15000 } );
			// 絞り込み後の一覧の再描画を待つ（href に日程が付くまで）。再描画前の href を読まない。
			await expect( detailLink ).toHaveAttribute(
				'href',
				new RegExp( `[?&]check_out_date=${ checkOut }` )
			);
			const href = new URL(
				( await detailLink.getAttribute( 'href' ) ) || ''
			);
			expect( href.searchParams.get( 'date' ) ).toBe( checkIn );
			expect( href.searchParams.get( 'check_out_date' ) ).toBe(
				checkOut
			);

			// @step 「詳細を見る」を押し、詳細表示の「予約に進む」を押す
			await detailLink.click();
			await expect( page ).toHaveURL( /vkbm_view=detail/ );
			await clickReserveInDetail( page );

			// 日程選択（範囲カレンダー）が開き、チェックイン日・チェックアウト日が入力済み。
			// @check 日程選択が開き、チェックイン日とチェックアウト日が入力済みで、日程の案内は出ない
			await expect( page.locator( '.vkbm-lodging' ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.locator( '.vkbm-stay-calendar [aria-pressed="true"]' )
			).toHaveCount( 2, { timeout: 15000 } );
			await expect(
				page.locator( '.vkbm-lodging__carry-notice p' )
			).toHaveCount( 0 );
			// @check 客室一覧は出ず、まとめ欄に客室名が表示され、予約に進める
			await expect(
				page.locator( '.vkbm-plan-summary__action' ).first()
			).toBeEnabled( { timeout: 15000 } );
			await expect(
				page.locator( '.vkbm-lodging__rooms-section' )
			).toHaveCount( 0 );
			await expect(
				page.locator( '.vkbm-lodging__summary' )
			).toContainText( `${ PREFIX } Room` );

			// 対照: 日程を指定せずに同じ操作をすると、日程選択は未入力で開く。
			// @step 日程を入れずに予約ページを開き、泊のプランの「詳細を見る」→「予約に進む」を押す
			await page.goto( '/booking/' );
			const plainLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ nightMenuId }"] a.vkbm-button__primary`
			);
			await expect( plainLink ).toBeVisible( { timeout: 15000 } );
			await plainLink.click();
			await clickReserveInDetail( page );
			// @check 日程選択が開き、日程は未入力のまま
			await expect( page.locator( '.vkbm-lodging' ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.locator( '.vkbm-stay-calendar [aria-pressed="true"]' )
			).toHaveCount( 0 );
		} );

		await test.step( '#767 チェックアウト日が無く date だけの URL は、リンクに日付を付けず、日程にも引き継がない', async () => {
			// @step チェックアウト日を付けず、3日後の日付だけを付けた予約ページの URL を開く
			const iso = tokyoIsoAfter( 3 );
			await page.goto( `/booking/?date=${ iso }` );
			// @check 泊のプランの「詳細を見る」のリンク先に日付が付かない
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ nightMenuId }"] a.vkbm-button__primary`
			);
			await expect( detailLink ).toBeVisible( { timeout: 15000 } );
			const href = new URL(
				( await detailLink.getAttribute( 'href' ) ) || ''
			);
			expect( href.searchParams.has( 'date' ) ).toBe( false );

			// 予約ブロックに直接 menu_id と date だけを渡しても、宿泊の日程は入らない。
			// @step 泊のプランの指定と3日後の日付だけを付けた予約ページの URL を開く
			await page.goto(
				`/booking/?menu_id=${ nightMenuId }&date=${ iso }`
			);
			// @check 日程選択が開き、日程は未入力のまま
			await expect( page.locator( '.vkbm-lodging' ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.locator( '.vkbm-stay-calendar [aria-pressed="true"]' )
			).toHaveCount( 0 );
		} );
	} );

	// @title #767 メニュー取得前の宿泊日程の引き継ぎ
	test( '#767 メニュー取得前の宿泊日程の引き継ぎ', async ( { page } ) => {
		await test.step( '#767 メニュー一覧の取得完了を待たずに「予約に進む」を押しても、日程選択に入力済みで開く', async () => {
			// 予約画面がメニュー種別（泊のプランか）を判定する元の REST（/vkbm/v1/service-menus）の応答を、
			// 「予約に進む」を押すまで保留し、種別が未確定の状態で押せるようにする。
			// 種別が未確定のあいだは、引き継いだ日程を捨ててはいけない。
			// @step 通信が遅く、予約画面がメニューの情報をまだ読み込み終えていない状態にする
			let releaseMenus: () => void = () => {};
			const menusGate = new Promise< void >( ( resolve ) => {
				releaseMenus = resolve;
			} );
			await page.route( '**/vkbm/v1/service-menus**', async ( route ) => {
				await menusGate;
				await route.continue();
			} );
			// @step チェックイン日とチェックアウト日を付けた、泊のプランの詳細表示の URL を開く
			const { checkIn, checkOut } = tokyoStayInOneMonth( 3, 2 );
			await page.goto(
				`/booking/?menu_id=${ nightMenuId }&vkbm_view=detail&date=${ checkIn }&check_out_date=${ checkOut }`
			);
			// 詳細表示が出た時点で（メニュー種別の応答が未着のまま）押し、押した直後に応答を返す。
			// @step メニューの情報の読み込みが終わる前に、詳細表示の「予約に進む」を押す
			const reserve = page.locator(
				'.vkbm-reservation-detail__card a.vkbm-menu-loop__button--reserve'
			);
			await reserve.click( { timeout: 15000 } );
			releaseMenus();
			// @check 読み込みが終わると日程選択が開き、チェックイン日とチェックアウト日が入力済みになっている
			await expect( page.locator( '.vkbm-lodging' ) ).toBeVisible( {
				timeout: 20000,
			} );
			await expect(
				page.locator( '.vkbm-stay-calendar [aria-pressed="true"]' )
			).toHaveCount( 2, { timeout: 15000 } );
		} );
	} );

	// @title #767 受付不可と過去の宿泊日程を解除する
	test( '#767 受付不可と過去の宿泊日程を解除する', async ( { page } ) => {
		await test.step( '#767 予約できない日程・過去の日程は未入力に戻り、日程選択の直上に案内が出る', async () => {
			// シフトの無い遠い日程。
			// @step シフトの無い90日後〜92日後の日程を付けた、泊のプランの詳細表示の URL を開き、「予約に進む」を押す
			const farIn = tokyoIsoAfter( 90 );
			const farOut = tokyoIsoAfter( 92 );
			await page.goto(
				`/booking/?menu_id=${ nightMenuId }&vkbm_view=detail&date=${ farIn }&check_out_date=${ farOut }`
			);
			await clickReserveInDetail( page );
			// @check 日程選択の直上に「予約できません」の案内が1行出て、日程は未入力のまま
			const notice = page.locator(
				'.vkbm-lodging__carry-notice[role="status"]'
			);
			await expect( notice.locator( 'p' ) ).toHaveCount( 1, {
				timeout: 15000,
			} );
			await expect( notice ).toContainText( '予約できません' );
			await expect(
				page.locator( '.vkbm-stay-calendar [aria-pressed="true"]' )
			).toHaveCount( 0 );

			// 過去の日程。
			// @step 5日前〜3日前の過去の日程を付けた、泊のプランの詳細表示の URL を開き、「予約に進む」を押す
			await page.goto(
				`/booking/?menu_id=${ nightMenuId }&vkbm_view=detail&date=${ tokyoIsoAfter(
					-5
				) }&check_out_date=${ tokyoIsoAfter( -3 ) }`
			);
			await clickReserveInDetail( page );
			// @check 日程選択の直上に「過ぎています」の案内が1行出る
			await expect( notice.locator( 'p' ) ).toHaveCount( 1, {
				timeout: 15000,
			} );
			await expect( notice ).toContainText( '過ぎています' );
		} );
	} );
} );
