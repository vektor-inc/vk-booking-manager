/**
 * サービス詳細の配置・リンク・履歴・画面クラスと時間枠の日付引き継ぎ（#635・#767・#1333）。
 * 設定は変更前に退避し、準備が失敗した場合も afterAll で復元する。
 */
// @category 予約画面・カレンダー
import { test, expect, Page } from '@playwright/test';
import {
	wpEvalPhp,
	getServiceMenuId,
	getCurrentAndNextTokyoMonths,
	getTokyoDateParts,
} from '../utils/helpers';
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { configureProviderSettings } from '../utils/setup';

const PREFIX = 'E2E767';

const SLOT_MENU_TITLE = `${ PREFIX } Slot Menu`;

let restoreSettings: ( () => void ) | undefined;
let bookingUrl = '';
let slotMenuId = '';
let slotPermalink = '';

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
 * 個別ページのパーマリンクに、クエリを1つ足した相対パス（パス＋クエリ）を返す。
 * パーマリンクが ?vkbm_service_menu=… 形式でも、パス形式でも使える。
 *
 * @param key   足すクエリのキー
 * @param value 足すクエリの値
 * @return パスとクエリ
 */
function permalinkWith( key: string, value: string ): string {
	const url = new URL( slotPermalink );
	url.searchParams.set( key, value );
	return `${ url.pathname }${ url.search }`;
}

/**
 * 絞り込み検索で日付を選び、表示中の URL に date が付くまで待つ。
 *
 * @param page Playwright の Page
 * @param iso  選ぶ日付（YYYY-MM-DD）
 */
async function pickFilterDate( page: Page, iso: string ) {
	await page.locator( 'input.vkbm-plan-summary__date-input' ).fill( iso );
	await expect( page ).toHaveURL( new RegExp( `[?&]date=${ iso }` ) );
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

const VIEW_CLASSES = [
	'list',
	'detail',
	'booking',
	'account',
	'confirm',
	'auth',
].map( ( view ) => `vkbm-view-${ view }` );

/**
 * 画面クラスが一つだけ付いていることを確認する。
 *
 * @param page     予約ページ。
 * @param expected 期待する画面クラス。
 * @return 確認の完了。
 */
async function expectView( page: Page, expected: string ): Promise< void > {
	await expect
		.poll( async () => page.locator( 'body' ).getAttribute( 'class' ) )
		.toContain( expected );
	const classes = (
		( await page.locator( 'body' ).getAttribute( 'class' ) ) || ''
	).split( /\s+/ );
	expect(
		classes.filter( ( name ) => VIEW_CLASSES.includes( name ) )
	).toEqual( [ expected ] );
}

test.describe.serial( 'サービス詳細の遷移と日付', () => {
	test.beforeAll( async () => {
		restoreSettings = snapshotProviderSettings();
		bookingUrl = wpEvalPhp( `echo home_url( '/booking/' );` ).trim();

		// 時間枠のメニュー（詳細ページ ON）。スタッフは global-setup が作った既存メニューのものを使う。
		// @step 「詳細ページを使う」を有効にした時間枠のサービスメニューを1つ作っておく（スタッフは既存のメニューと同じ）
		slotMenuId = insertAndGetId(
			`
			$staff_ids = get_post_meta( ${ Number(
				getServiceMenuId()
			) }, '_vkbm_staff_ids', true );
			$id = wp_insert_post( array(
				'post_type'    => 'vkbm_service_menu',
				'post_status'  => 'publish',
				'post_title'   => '${ SLOT_MENU_TITLE }',
				'post_content' => '<!-- wp:paragraph --><p>767 detail body</p><!-- /wp:paragraph --><!-- wp:vk-booking-manager/reservation-button /-->',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			update_post_meta( $id, '_vkbm_base_price', 5000 );
			update_post_meta( $id, '_vkbm_duration_minutes', 60 );
			update_post_meta( $id, '_vkbm_use_detail_page', '1' );
			if ( is_array( $staff_ids ) ) {
				update_post_meta( $id, '_vkbm_staff_ids', $staff_ids );
			}
			echo $id;
		`,
			'slot menu'
		);
		slotPermalink = wpEvalPhp(
			`echo get_permalink( ${ Number( slotMenuId ) } );`
		).trim();

		await configureProviderSettings( {
			industry_preset: 'custom',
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

	// @title #767 日付の指定あり・なしを詳細と予約へ引き継ぐ
	test( '#767 日付の指定あり・なしを詳細と予約へ引き継ぐ', async ( {
		page,
	} ) => {
		await test.step( '#767 日付を選ぶと URL に date が付き、詳細 → 予約に進むで日付が選択済みになる。戻る・一覧に戻るでも日付が残る', async () => {
			// @step 予約ページを開き、絞り込み検索の「日付」欄で3日後の日付を選ぶ
			const iso = tokyoIsoAfter( 3 );
			await page.goto( '/booking/' );
			await pickFilterDate( page, iso );

			// 一覧の詳細リンクに日付が付く。
			// @check 一覧のメニューの「詳細を見る」のリンク先に、選んだ日付と詳細表示の指定が付く
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"] a.vkbm-button__primary`
			);
			// 一覧はメニュー取得後に描画される。冷えた環境・重い環境では 5 秒の既定では足りない。
			await expect( detailLink ).toBeVisible( { timeout: 20000 } );
			// 絞り込み後の一覧の再描画を待つ（href に date が付くまで）。再描画前の href を読まない。
			await expect( detailLink ).toHaveAttribute(
				'href',
				new RegExp( `[?&]date=${ iso }` )
			);
			const href = new URL(
				( await detailLink.getAttribute( 'href' ) ) || ''
			);
			expect( href.searchParams.get( 'date' ) ).toBe( iso );
			expect( href.searchParams.get( 'vkbm_view' ) ).toBe( 'detail' );

			// 詳細表示へ。URL に date が付いている。
			// @step 「詳細を見る」を押す
			await detailLink.click();
			// @check 詳細表示に切り替わり、アドレスバーの URL に選んだ日付が付いて、メニュー名の見出しが出る
			await expect( page ).toHaveURL( /vkbm_view=detail/ );
			await expect( page ).toHaveURL( new RegExp( `date=${ iso }` ) );
			await expect(
				page.locator( 'h1.vkbm-reservation-detail__title' )
			).toBeVisible();

			// 「一覧に戻る」は日付が残った一覧へ戻る。
			// @check ヘッダーの「一覧に戻る」のリンク先にも選んだ日付が付いている
			const backLink = page
				.locator( '.vkbm-reservation-header__nav a' )
				.first();
			expect(
				new URL(
					( await backLink.getAttribute( 'href' ) ) || ''
				).searchParams.get( 'date' )
			).toBe( iso );

			// 「予約に進む」: 日付が選択済みのカレンダーが開き、時間枠は未選択。案内は出ない。
			// @step 詳細表示の「予約に進む」を押す
			await clickReserveInDetail( page );
			// @check 予約カレンダーが開き、選んだ日付だけが選択済みで、時間枠は選ばれておらず、日付の案内は出ない
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible( {
				timeout: 15000,
			} );
			const selectedDay = page.locator( '.vkbm-calendar__day--selected' );
			await expect( selectedDay ).toHaveCount( 1 );
			await expect(
				selectedDay.locator( '.vkbm-calendar__day-label' )
			).toHaveText( String( Number( iso.slice( 8 ) ) ) );
			await expect(
				page.locator( '.vkbm-slot-list__item' ).first()
			).toBeVisible( { timeout: 15000 } );
			await expect(
				page.locator( '.vkbm-slot-list__item[aria-pressed="true"]' )
			).toHaveCount( 0 );
			await expect(
				page.locator( '.vkbm-reservation-content__carry-notice p' )
			).toHaveCount( 0 );

			// ブラウザの戻るを2回で、日付が残った一覧へ戻る（絞り込み欄にも日付が入る）。
			// @step ブラウザの戻るを2回押す
			await page.goBack();
			// @check 詳細表示を経て、日付の付いた一覧へ戻り、絞り込みの「日付」欄に選んだ日付が入っている
			await expect( page ).toHaveURL( /vkbm_view=detail/ );
			await page.goBack();
			await expect( page ).toHaveURL( new RegExp( `date=${ iso }` ) );
			await expect(
				page.locator( 'input.vkbm-plan-summary__date-input' )
			).toHaveValue( iso );

			// 「詳細を見る」→「一覧に戻る」でも日付の残った一覧が開く。
			// @step もう一度「詳細を見る」を押し、ヘッダーの「一覧に戻る」を押す
			await detailLink.click();
			await expect( page ).toHaveURL( /vkbm_view=detail/ );
			await page
				.locator( '.vkbm-reservation-header__nav a' )
				.first()
				.click();
			// @check 日付の付いた一覧へ戻り、絞り込みの「日付」欄に選んだ日付が入っている
			await expect( page ).not.toHaveURL( /vkbm_view=detail/ );
			await expect( page ).toHaveURL( new RegExp( `date=${ iso }` ) );
			await expect(
				page.locator( 'input.vkbm-plan-summary__date-input' )
			).toHaveValue( iso );
		} );

		await test.step( '#767 日付を選ばないときは、リンクにも URL にも date が付かず、日付未選択で開く', async () => {
			// @step 日付を選ばずに予約ページを開く
			await page.goto( '/booking/' );
			// @check 一覧の「詳細を見る」のリンク先に日付が付かない
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"] a.vkbm-button__primary`
			);
			await expect( detailLink ).toBeVisible();
			expect(
				new URL(
					( await detailLink.getAttribute( 'href' ) ) || ''
				).searchParams.has( 'date' )
			).toBe( false );

			// @step 「詳細を見る」を押し、詳細表示の「予約に進む」を押す
			await detailLink.click();
			await clickReserveInDetail( page );
			// @check 予約カレンダーが日付未選択で開き、アドレスバーの URL にも日付が付かない
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.locator( '.vkbm-calendar__day--selected' )
			).toHaveCount( 0 );
			await expect( page ).not.toHaveURL( /[?&]date=/ );
		} );
	} );

	// @title 詳細表示の本文に置いた用語と説明のリストは、文字の上下の余白を保つ
	test( '詳細表示の本文に置いた用語と説明のリストは、文字の上下の余白を保つ', async ( {
		page,
	} ) => {
		// 本文の dt / dd に予約ブロックの text-box が当たると、VK Blocks の FAQ の
		// 「Q」「A」の印（位置を固定した疑似要素）に対して文字だけが上へずれる。
		// VK Blocks が無い環境でも確かめられるよう、素の dl で本文を作る。
		// @step 用語と説明のリスト（よくある質問など）を本文に入れたサービスメニューを用意する
		const menuId = insertAndGetId(
			`
			$id = wp_insert_post( array(
				'post_type'    => 'vkbm_service_menu',
				'post_status'  => 'publish',
				'post_title'   => '${ PREFIX } Body List Menu',
				'post_content' => '<!-- wp:html --><dl class="e2e-body-list"><dt>Question</dt><dd>Answer</dd></dl><div class="vkbm-menu-loop e2e-body-loop"><dl class="vkbm-menu-loop__card-meta"><div class="vkbm-menu-loop__card-meta-item"><dt>Time</dt><dd>60</dd></div></dl></div><!-- /wp:html -->',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			update_post_meta( $id, '_vkbm_base_price', 5000 );
			update_post_meta( $id, '_vkbm_duration_minutes', 60 );
			update_post_meta( $id, '_vkbm_use_detail_page', '1' );
			echo $id;
		`,
			'body list menu'
		);

		// @step そのサービスメニューの詳細表示を開く
		await page.goto( `/booking/?menu_id=${ menuId }&vkbm_view=detail` );
		const content = page.locator( '.vkbm-reservation-detail__content' );
		await expect( content.locator( '.e2e-body-list dt' ) ).toBeVisible();

		const textBoxTrim = ( selector: string ) =>
			content
				.locator( selector )
				.evaluate( ( element ) =>
					window
						.getComputedStyle( element )
						.getPropertyValue( 'text-box-trim' )
				);

		// @check 本文のリストの用語と説明は、文字の上下の余白が削られず、行の高さのまま表示される
		expect( await textBoxTrim( '.e2e-body-list dt' ) ).toBe( 'none' );
		expect( await textBoxTrim( '.e2e-body-list dd' ) ).toBe( 'none' );

		// @check 本文に置いたメニュー一覧の中の項目名と値は、これまでどおり文字の上下の余白が削られる
		expect( await textBoxTrim( '.e2e-body-loop dt' ) ).toBe( 'trim-both' );
		expect( await textBoxTrim( '.e2e-body-loop dd' ) ).toBe( 'trim-both' );
	} );

	// @title #767 受付不可日と過去日を解除して案内する
	test( '#767 受付不可日と過去日を解除して案内する', async ( { page } ) => {
		await test.step( '#767 予約できない日付は未選択に戻り、カレンダーの直上に案内が出て、日付を選び直すと消える', async () => {
			// シフトを入れていない遠い日付（予約できない）。
			// @step シフトの入っていない90日後の日付を付けた、時間枠のメニューの詳細表示の URL を開き、「予約に進む」を押す
			const farIso = tokyoIsoAfter( 90 );
			await page.goto(
				`/booking/?menu_id=${ slotMenuId }&vkbm_view=detail&date=${ farIso }`
			);
			await clickReserveInDetail( page );
			// @check 予約カレンダーが開き、カレンダーの直上に「予約できません」と年を含む案内が1行出て、日付は未選択のまま
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible( {
				timeout: 15000,
			} );

			// 案内は role="status" の領域に1行。日付は未選択のまま。
			const notice = page.locator(
				'.vkbm-reservation-content__carry-notice[role="status"]'
			);
			await expect( notice.locator( 'p' ) ).toHaveCount( 1, {
				timeout: 15000,
			} );
			await expect( notice ).toContainText( '予約できません' );
			await expect( notice ).toContainText(
				new RegExp( `${ farIso.slice( 0, 4 ) }年` )
			);
			await expect(
				page.locator( '.vkbm-calendar__day--selected' )
			).toHaveCount( 0 );
			// 案内は、カレンダーの直上（カレンダーより上）にある。
			const noticeBox = await notice.boundingBox();
			const calendarBox = await page
				.locator( '.vkbm-calendar' )
				.boundingBox();
			expect( noticeBox!.y + noticeBox!.height ).toBeLessThanOrEqual(
				calendarBox!.y + 1
			);

			// 日付を選び直すと案内は消える。表示月は引き継いだ日付の月（空きなし）のため、
			// 「空きのある月」まで前の月へ戻して日付を選ぶ。
			// シフトは当月と翌月に入っているため、実行日によらず必ず空きがあるのは翌月。
			// 戻す回数は、引き継いだ日付の月と翌月の差から決める（描画途中の件数を見て戻す回数を決めると、
			// 読み込み前に空と判定して翌月を通り過ぎ、空きの無い過去月まで戻ってしまう）。
			// @step カレンダーの前の月へのボタンで空きのある翌月まで戻し、空いている日を選ぶ
			const nextMonth = getCurrentAndNextTokyoMonths()[ 1 ];
			const monthsBack =
				Number( farIso.slice( 0, 4 ) ) * 12 +
				Number( farIso.slice( 5, 7 ) ) -
				( nextMonth.year * 12 + nextMonth.month );
			expect( monthsBack ).toBeGreaterThan( 0 );
			const available = page.locator(
				'.vkbm-calendar__day--available:not(:disabled):not(.vkbm-calendar__day--muted)'
			);
			for ( let i = 0; i < monthsBack; i++ ) {
				// 表示月の見出しの変化と、その月の calendar-meta の応答完了を待つ（固定待ちはしない）。
				const heading = page.locator( '.vkbm-calendar__current' );
				const before = await heading.textContent();
				await Promise.all( [
					page.waitForResponse(
						( res ) =>
							res.url().includes( 'calendar-meta' ) &&
							res.status() === 200
					),
					page.locator( '.vkbm-calendar__nav' ).first().click(),
				] );
				await expect( heading ).not.toHaveText( before ?? '' );
				// 応答ヘッダー到着時点ではカレンダーへの反映前のため、読み込み表示（取得完了の finally で消える）が消えるまで待つ。
				await expect(
					page.locator( '.vkbm-calendar__spinner' )
				).toHaveCount( 0 );
			}
			// 翌月の空き日が描画されるまで待ってから選ぶ。
			await expect( available.first() ).toBeVisible( { timeout: 15000 } );
			await available.first().click();
			// @check カレンダーの直上の案内が消える
			await expect( notice.locator( 'p' ) ).toHaveCount( 0 );
		} );

		await test.step( '#767 過去日を引き継いだときは未選択に戻り、「過ぎています」の案内が出る', async () => {
			// @step 3日前の日付を付けた、時間枠のメニューの詳細表示の URL を開き、「予約に進む」を押す
			await page.goto(
				`/booking/?menu_id=${ slotMenuId }&vkbm_view=detail&date=${ tokyoIsoAfter(
					-3
				) }`
			);
			await clickReserveInDetail( page );
			// @check 予約カレンダーの直上に「過ぎています」の案内が1行出て、日付は未選択のまま
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible( {
				timeout: 15000,
			} );
			const notice = page.locator(
				'.vkbm-reservation-content__carry-notice[role="status"]'
			);
			await expect( notice.locator( 'p' ) ).toHaveCount( 1, {
				timeout: 15000,
			} );
			await expect( notice ).toContainText( '過ぎています' );
			await expect(
				page.locator( '.vkbm-calendar__day--selected' )
			).toHaveCount( 0 );
		} );
	} );

	// @title #635 #1333 詳細の配置・予約遷移・履歴と画面クラス
	test( '#635 #1333 詳細の配置・予約遷移・履歴と画面クラス', async ( {
		page,
	} ) => {
		await test.step( '#635 #1333 一覧から詳細を開き配置を確認', async () => {
			// @step 予約ページの詳細表示用URLを開く
			await page.goto( '/booking/' );
			await expectView( page, 'vkbm-view-list' );
			const listCard = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"]`
			);
			await expect( listCard ).toBeVisible();
			await listCard.locator( 'a.vkbm-button__primary' ).click();
			await expect(
				page.locator( '.vkbm-reservation-detail' )
			).toBeVisible();
			await expectView( page, 'vkbm-view-detail' );

			// @check 見出しにメニュー名が出てフォーカスがあたり、タブのタイトルが「メニュー名 | 元のタイトル」になる
			const detail = page.locator( '.vkbm-reservation-detail' );
			const heading = detail.locator(
				'h1.vkbm-reservation-detail__title'
			);
			await expect( heading ).toHaveText( SLOT_MENU_TITLE );
			// 表示時のフォーカスはメニュー名の見出しへ移る。
			await expect( heading ).toBeFocused();
			// タブのタイトルは「メニュー名 | 元のタイトル」。
			await expect( page ).toHaveTitle(
				new RegExp( `^${ SLOT_MENU_TITLE } \\| ` )
			);

			// @check 本文、メニューのカードの順に並んでいる
			// 本文（サーバー側で the_content を通したもの）とカードが、この順で表示される。
			await expect(
				detail.locator( '.vkbm-reservation-detail__content' )
			).toContainText( '767 detail body' );
			const card = detail.locator(
				'.vkbm-reservation-detail__card .vkbm-menu-loop__card-item'
			);
			await expect( card ).toBeVisible();
			const contentBox = await detail
				.locator( '.vkbm-reservation-detail__content' )
				.boundingBox();
			const cardBox = await card.boundingBox();
			expect( contentBox!.y ).toBeLessThan( cardBox!.y );

			// @check カードに「詳細を見る」やタイトルのリンクは無く、「予約に進む」ボタンはある
			// カード内には自分自身へのリンク（詳細を見る・タイトルのリンク）が無い。予約に進むボタンはある。
			await expect(
				card.locator( 'a.vkbm-button__primary' )
			).toHaveCount( 0 );
			await expect(
				card.locator( '.vkbm-menu-loop__card-title a' )
			).toHaveCount( 0 );
			await expect(
				card.locator( 'a.vkbm-menu-loop__button--reserve' )
			).toHaveCount( 1 );

			// @check パンくずは無く、ヘッダーのナビの先頭に「一覧に戻る」（予約ページへのリンク）がある
			// パンくずは無く、ヘッダーのナビ先頭に「一覧に戻る」（予約ページURL・パラメーターなし）がある。
			await expect(
				page.locator(
					'nav[aria-label*="readcrumb" i], .vkbm-breadcrumb'
				)
			).toHaveCount( 0 );
			const backLink = page
				.locator(
					'.vkbm-reservation-header__nav a.vkbm-reservation-header__nav-link'
				)
				.first();
			await expect( backLink ).toBeVisible();
			const backUrl = new URL(
				( await backLink.getAttribute( 'href' ) ) || ''
			);
			expect( backUrl.pathname ).toBe( '/booking/' );
			expect( backUrl.search ).toBe( '' );
		} );

		await test.step( '#635 #1333 再読み込みなしで予約し履歴で詳細へ戻る', async () => {
			// @step 予約ページの詳細表示用URLを開く

			const heading = page.locator( 'h1.vkbm-reservation-detail__title' );
			await expect( heading ).toBeVisible();

			// ページが再読み込みされていないことを、window に付けた印で確かめる。
			await page.evaluate( () => {
				( window as any ).__vkbmDetailMarker = 'kept';
			} );

			// @step カードの「予約に進む」を押す
			await page
				.locator(
					'.vkbm-reservation-detail__card a.vkbm-menu-loop__button--reserve'
				)
				.click();

			await expectView( page, 'vkbm-view-booking' );
			// @check ページの再読み込み無しに、そのメニューを選んだ予約画面（カレンダー）へ切り替わり、詳細表示は消える
			// そのメニューを選択済みの予約画面（カレンダー）へ切り替わる。
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.locator( '.vkbm-reservation-detail' )
			).toHaveCount( 0 );
			await expect( page ).toHaveURL(
				new RegExp( `menu_id=${ slotMenuId }` )
			);
			await expect( page ).not.toHaveURL( /vkbm_view=detail/ );
			expect(
				await page.evaluate(
					() => ( window as any ).__vkbmDetailMarker
				)
			).toBe( 'kept' );
			// @check フォーカスが予約画面の内容へ移り、タブのタイトルが元に戻る
			// フォーカスは body に落ちず、予約画面の内容領域へ移る。
			await expect(
				page.locator( '.vkbm-reservation-content' )
			).toBeFocused();
			// 詳細表示をやめたら、タブのタイトルは元に戻る。
			await expect( page ).not.toHaveTitle(
				new RegExp( `^${ SLOT_MENU_TITLE } \\| ` )
			);

			// @step ブラウザの「戻る」を押す
			// ブラウザの戻るで詳細表示へ戻る。
			await page.goBack();
			// @check 詳細表示へ戻り、メニュー名の見出しが表示される
			await expect( heading ).toBeVisible();
			await expect( heading ).toHaveText( SLOT_MENU_TITLE );
			await expect( page ).toHaveURL( /vkbm_view=detail/ );

			await expect(
				page.locator( '.vkbm-reservation-detail' )
			).toBeVisible();
			await expectView( page, 'vkbm-view-detail' );
		} );

		await test.step( '#635 一覧に戻る', async () => {
			// 一覧に戻ると、サービスメニュー一覧が表示される。
			// @step 「一覧に戻る」を押す
			await page
				.locator( '.vkbm-reservation-header__nav a' )
				.first()
				.click();
			// @check 予約ページのサービスメニュー一覧が表示される
			await expect( page ).toHaveURL( /\/booking\/$/ );
			await expect(
				page.locator( '.vkbm-menu-loop__item' ).first()
			).toBeVisible();
		} );

		await test.step( '#1333 一覧から直接予約する', async () => {
			// @step 予約ページの一覧を開く
			await page.goto( '/booking/' );
			// @check 一覧の画面クラスだけが付く
			await expectView( page, 'vkbm-view-list' );
			const before = page.url();
			await page.evaluate( () => {
				( window as any ).__bodyViewMarker = true;
			} );
			// @step 一覧カードの「予約に進む」を押す
			await page
				.locator(
					`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"] a.vkbm-menu-loop__button--reserve`
				)
				.click();
			// @check URL を変えずに予約画面のクラスだけが付く
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible();
			await expectView( page, 'vkbm-view-booking' );
			expect( page.url() ).toBe( before );
			expect(
				await page.evaluate( () => ( window as any ).__bodyViewMarker )
			).toBe( true );
		} );
	} );

	// @title #635 無効な詳細URLを案内する
	test( '#635 無効な詳細URLを案内する', async ( { page } ) => {
		await test.step( '#635 詳細無効と存在しないメニュー', async () => {
			try {
				// @step 管理画面で詳細ページを使わないメニューを作り、その詳細表示用URLを開く
				wpEvalPhp(
					`update_post_meta( ${ Number(
						slotMenuId
					) }, '_vkbm_use_detail_page', '' );`
				);
				const off = { slotMenuId };
				await page.goto(
					`/booking/?menu_id=${ off.slotMenuId }&vkbm_view=detail`
				);

				// @check 詳細表示は出ず、通常のサービスメニュー一覧と案内が1つだけ表示される
				await expect(
					page.locator( '.vkbm-reservation-detail' )
				).toHaveCount( 0 );
				// 通常の予約画面（サービスメニュー一覧）が表示される。
				await expect(
					page.locator( '.vkbm-menu-loop__item' ).first()
				).toBeVisible();
				// 案内は role="status" で1つだけ。
				const notice = page.locator(
					'.vkbm-reservation-content__detail-notice[role="status"]'
				);
				await expect( notice ).toHaveCount( 1 );
				// 空の領域が先に描画され、案内文は後から中身として入る（読み上げられるように）。
				await expect(
					notice.locator( 'p.vkbm-alert__warning' )
				).toBeVisible();

				// @step 存在しないメニューの詳細表示用URLを開く
				// 存在しないIDでも同様に案内する。
				await page.goto(
					'/booking/?menu_id=99999999&vkbm_view=detail'
				);
				// @check 同じく案内が1つだけ表示される
				await expect(
					page.locator( '.vkbm-reservation-content__detail-notice' )
				).toHaveCount( 1 );
			} finally {
				wpEvalPhp(
					`update_post_meta( ${ Number(
						slotMenuId
					) }, '_vkbm_use_detail_page', '1' );`
				);
			}
		} );
	} );

	// @title #635 #767 ブロックと個別投稿のリンク・転送・日付
	test( '#635 #767 ブロックと個別投稿のリンク・転送・日付', async ( {
		page,
		request,
	} ) => {
		await test.step( '#635 ブロックのリンクと302転送', async () => {
			// @step 予約ページを開く
			await page.goto( '/booking/' );

			// @check 「Detail In Block E2E Menu」のカードの「詳細を見る」のリンク先が、予約ページの詳細表示用URL（/booking/?menu_id=…&vkbm_view=detail）になっている
			// 一覧のカードの「詳細を見る」（primary ボタン）が、予約ページ + menu_id + vkbm_view=detail を指す。
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"] a.vkbm-button__primary`
			);
			await expect( detailLink ).toBeVisible();
			const href = new URL(
				( await detailLink.getAttribute( 'href' ) ) || ''
			);
			expect( href.pathname ).toBe( '/booking/' );
			expect( href.searchParams.get( 'menu_id' ) ).toBe(
				String( slotMenuId )
			);
			expect( href.searchParams.get( 'vkbm_view' ) ).toBe( 'detail' );

			// @step メニューの個別ページのURLを直接開く
			// 個別ページへ直接アクセスすると、転送先を変えずに 302 で詳細表示用URLへ移る。
			const response = await request.get( slotPermalink, {
				maxRedirects: 0,
			} );
			// @check 予約ページの詳細表示用URLへ転送（302）される
			expect( response.status() ).toBe( 302 );
			const location = new URL( response.headers().location );
			expect( location.pathname ).toBe( '/booking/' );
			expect( location.searchParams.get( 'menu_id' ) ).toBe(
				String( slotMenuId )
			);
			expect( location.searchParams.get( 'vkbm_view' ) ).toBe( 'detail' );
		} );

		await test.step( '#635 個別投稿のリンクと200応答', async () => {
			// @step 共通設定でサービスメニュー詳細の表示方法を「WordPressの個別投稿として表示」に戻して、予約ページを開く
			await configureProviderSettings( {
				service_menu_detail_display_mode: 'template',
				reservation_page_url: bookingUrl,
			} );

			await page.goto( '/booking/' );
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"] a.vkbm-button__primary`
			);
			// @check 「詳細を見る」のリンク先がメニューの個別ページになっている
			await expect( detailLink ).toBeVisible();
			expect( await detailLink.getAttribute( 'href' ) ).toBe(
				slotPermalink
			);

			// @check メニューの個別ページを開くと、転送されずにそのまま表示される
			// 個別ページは転送されずにそのまま表示される。
			const response = await request.get( slotPermalink, {
				maxRedirects: 0,
			} );
			expect( response.status() ).toBe( 200 );
		} );

		await test.step( '#767 個別投稿の日付引き継ぎ', async () => {
			// @step 基本設定でサービスメニューの詳細の表示方法を「WordPressの個別投稿として表示」にしておく
			await configureProviderSettings( {
				service_menu_detail_display_mode: 'template',
			} );
			const iso = tokyoIsoAfter( 3 );

			// 一覧の詳細リンクは個別ページ（パーマリンク）を指し、date は付かない（docs/specification-service-menu.md）。
			// @step 予約ページを開き、絞り込み検索の「日付」欄で3日後の日付を選ぶ
			await page.goto( '/booking/' );
			await pickFilterDate( page, iso );
			// @check 一覧の「詳細を見る」のリンク先は個別ページのパーマリンクのままで、日付は付かない
			const detailLink = page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ slotMenuId }"] a.vkbm-button__primary`
			);
			await expect( detailLink ).toBeVisible();
			expect( await detailLink.getAttribute( 'href' ) ).toBe(
				slotPermalink
			);

			// URL に date が付いた個別ページ（共有された URL など）の「予約に進む」には menu_id と date が付く。
			// @step 3日後の日付を付けた個別ページの URL を開く
			await page.goto( permalinkWith( 'date', iso ) );
			// @check 「予約に進む」のリンク先に、メニューの指定と同じ日付が付く
			const reserve = page
				.locator( 'a[href*="menu_id="][href*="date="]' )
				.first();
			await expect( reserve ).toBeVisible();
			const reserveUrl = new URL(
				( await reserve.getAttribute( 'href' ) ) || ''
			);
			expect( reserveUrl.searchParams.get( 'menu_id' ) ).toBe(
				slotMenuId
			);
			expect( reserveUrl.searchParams.get( 'date' ) ).toBe( iso );

			// 不正な値は引き継がない。
			// @step 存在しない日付（2026-02-31）を付けた個別ページの URL を開く
			await page.goto( permalinkWith( 'date', '2026-02-31' ) );
			// @check 「予約に進む」のリンク先に日付が付かない
			const plain = page.locator( 'a[href*="menu_id="]' ).first();
			await expect( plain ).toBeVisible();
			expect(
				new URL(
					( await plain.getAttribute( 'href' ) ) || ''
				).searchParams.has( 'date' )
			).toBe( false );

			// 押すと、日付が選択済みの予約カレンダーが開く。
			// @step 3日後の日付を付けた個別ページの URL を開き、「予約に進む」を押す
			await page.goto( permalinkWith( 'date', iso ) );
			await page
				.locator( 'a[href*="menu_id="][href*="date="]' )
				.first()
				.click();
			// @check 予約カレンダーが開き、日付が1つ選択済みになっている
			await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.locator( '.vkbm-calendar__day--selected' )
			).toHaveCount( 1 );
		} );
	} );

	// @title 詳細表示の本文に置いた開閉式の質問が開閉できる
	test( '詳細表示の本文のアコーディオンが開閉できる（予約画面から戻ったあとも）', async ( {
		page,
	} ) => {
		// 直前のテストが表示方法を「個別投稿」に変えたまま終わるため、このテストの前提を設定し直す。
		// @step 共通設定でサービスメニュー詳細の表示方法を「予約ブロック内で表示」にする
		await configureProviderSettings( {
			service_menu_detail_display_mode: 'block',
			reservation_page_url: bookingUrl,
		} );

		// @step 本文にアコーディオンを置いた、詳細ページ ON のサービスメニューを作っておく
		const menuId = insertAndGetId(
			`
			$id = wp_insert_post( array(
				'post_type'    => 'vkbm_service_menu',
				'post_status'  => 'publish',
				'post_title'   => '${ PREFIX } Accordion Menu',
				'post_content' => '<!-- wp:accordion --><div role="group" class="wp-block-accordion"><!-- wp:accordion-item --><div class="wp-block-accordion-item"><!-- wp:accordion-heading --><h3 class="wp-block-accordion-heading"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title">Question</span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h3><!-- /wp:accordion-heading --><!-- wp:accordion-panel --><div role="region" class="wp-block-accordion-panel"><!-- wp:paragraph --><p>Answer</p><!-- /wp:paragraph --></div><!-- /wp:accordion-panel --></div><!-- /wp:accordion-item --></div><!-- /wp:accordion -->',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			update_post_meta( $id, '_vkbm_base_price', 5000 );
			update_post_meta( $id, '_vkbm_duration_minutes', 60 );
			update_post_meta( $id, '_vkbm_use_detail_page', '1' );
			update_post_meta( $id, '_vkbm_staff_all', '1' );
			echo $id;
		`,
			'accordion menu'
		);
		const detail = page.locator( '.vkbm-reservation-detail__content' );
		const toggle = detail.locator( '.wp-block-accordion-heading__toggle' );
		const answer = detail.getByText( 'Answer' );
		const expectOpenAndClose = async () => {
			// @check 最初は閉じていて、クリックで開き、もう一度のクリックで閉じる
			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( answer ).toBeHidden();
			await toggle.click();
			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
			await expect( answer ).toBeVisible();
			await toggle.click();
			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( answer ).toBeHidden();
		};

		// @step メニューの詳細表示を開く
		await page.goto( `/booking/?menu_id=${ menuId }&vkbm_view=detail` );
		await expectOpenAndClose();

		// @step 「予約に進む」で予約画面へ切り替え、ブラウザの「戻る」で詳細表示へ戻る
		await clickReserveInDetail( page );
		await expectView( page, 'vkbm-view-booking' );
		await page.goBack();
		await expectView( page, 'vkbm-view-detail' );
		await expectOpenAndClose();
	} );
} );
