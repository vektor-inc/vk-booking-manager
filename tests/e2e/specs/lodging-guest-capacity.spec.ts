// @category 宿泊予約
import { test, expect, Page } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	loginAsAdmin,
	createShiftForMonth,
	getCurrentAndNextTokyoMonths,
	setAdminBlockEditorPreferences,
	getTokyoDateParts,
} from '../utils/helpers';
import { configureProviderSettings } from '../utils/setup';
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
let editorPreferencesSnapshot = '';
test.beforeAll( () => {
	editorPreferencesSnapshot = wpEvalPhp(
		`global $wpdb; $user = get_user_by('login', 'admin'); if (!$user) { throw new RuntimeException('管理者が見つかりません'); } $key = $wpdb->get_blog_prefix() . 'persisted_preferences'; echo base64_encode(serialize(get_user_meta($user->ID, $key, false)));`
	).trim();
	if ( ! /^[A-Za-z0-9+/]+={0,2}$/.test( editorPreferencesSnapshot ) ) {
		throw new Error( '編集設定を退避できません' );
	}
} );
test.afterAll( () => {
	if ( editorPreferencesSnapshot ) {
		wpEvalPhp(
			`global $wpdb; $user = get_user_by('login', 'admin'); $key = $wpdb->get_blog_prefix() . 'persisted_preferences'; delete_user_meta($user->ID, $key); foreach (unserialize(base64_decode('${ editorPreferencesSnapshot }')) as $value) { add_user_meta($user->ID, $key, $value); }`
		);
	}
} );
/**
 * 宿泊の人数・料金テストで使う客室を作り、作成失敗時は準備を止める。
 * @param prefix テストデータの接頭辞。
 * @return 客室の投稿ID。
 */
function seedRoom( prefix: string ): string {
	const id = wpEvalPhp(
		`$id = wp_insert_post(array('post_type' => 'vkbm_resource', 'post_status' => 'publish', 'post_title' => '${ prefix } Room')); if (is_wp_error($id) || !$id) { throw new RuntimeException('客室を作成できません'); } echo $id;`
	).trim();
	if ( ! /^\d+$/.test( id ) || Number( id ) <= 0 ) {
		throw new Error( '客室IDを取得できません' );
	}
	return id;
}
test.describe( '最低申し込み人数の表示と受付（#935）', () => {
	/**
	 * 宿泊の「1名1泊あたり」プランの人数の下限の表示と受付（#935）
	 *
	 * 検証内容:
	 * 1. 宿泊の「1名1泊あたり」プランの編集画面で、人数の下限の欄が「最低申し込み人数」と表示され、
	 *    説明文の1行目が「1件の予約は、1組が1室を使う予約です。」になる（「最少催行人数」にならない）。
	 *    予約枠の定員の欄の説明文も「1件の予約で、一度に申し込める最大人数です。」になる。
	 * 2. 料金の単位を「1室1泊あたり」に切り替えると人数の下限の欄が隠れ、「1名1泊あたり」に戻すと同じ文言で再表示される。
	 * 3. 人数の下限に 2 を入れて保存すると、1 名の予約（下書き保存）は断られ、2 名の予約は受け付けられる。
	 *
	 * テストデータと後片付け:
	 * - 客室・プランは固有の接頭辞（E2E935）を付けて作り、afterAll で接頭辞を手がかりに削除する。
	 * - BM 設定（vkbm_provider_settings）は beforeAll で控え、afterAll の finally で必ず元へ戻す
	 *   （業種プリセットが宿泊のまま次の spec へ残ると、他の spec が壊れるため）。
	 */

	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E935';
	const OPTION_NAME = 'vkbm_provider_settings';
	const MAX_CAPACITY = 3;

	let restoreProviderSettings = () => {};
	let roomId = '';
	let menuId = '';
	// チェックイン日・チェックアウト日（Asia/Tokyo。Y-m-d）。
	let checkInIso = '';
	let checkOutIso = '';

	/**
	 * PHP を実行し、出力が正の整数（post ID）であることを確かめて返す。
	 *
	 * @param php   実行する PHP コード（最後に ID を echo すること）
	 * @param label エラーメッセージ用の名前
	 * @return 作成した post ID（数値文字列）
	 */
	function insertAndGetId( php: string, label: string ): string {
		const result = wpEvalPhp( php ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `${ label } seeding failed: "${ result }"` );
		}
		return result;
	}

	/**
	 * このspecで作ったデータを接頭辞を手がかりに削除する（予約 → シフト → プラン → 客室の順）。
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

	test.describe
		.serial( '宿泊の「1名1泊あたり」プランの人数の下限（#935）', () => {
		test.beforeAll( () => {
			// BM 設定を控える（afterAll で必ず戻す）。
			restoreProviderSettings = snapshotProviderSettings();

			// 宿泊のサイトで、指名（客室の指定）と予約枠の定員の機能を有効にする（他の設定は残す）。
			// @step 管理画面で業種を宿泊にし、スタッフ（客室）の指名と予約枠の定員を有効にしておく
			wpEvalPhp( `
			$settings = get_option( '${ OPTION_NAME }', array() );
			$settings = is_array( $settings ) ? $settings : array();
			$settings['industry_preset']       = 'lodging';
			$settings['staff_enabled']         = true;
			$settings['slot_capacity_enabled'] = true;
			update_option( '${ OPTION_NAME }', $settings );
			echo 'ok';
		` );

			// 今日から 3 日後をチェックイン日、その翌日をチェックアウト日にする（1 泊）。
			const dates = wpEvalPhp( `
			$tz  = new DateTimeZone( 'Asia/Tokyo' );
			$day = ( new DateTimeImmutable( 'today', $tz ) )->modify( '+3 days' );
			echo $day->format( 'Y-m-d' ) . ',' . $day->modify( '+1 day' )->format( 'Y-m-d' );
		` )
				.trim()
				.split( ',' );
			[ checkInIso, checkOutIso ] = dates;

			// @step 客室「E2E935 Room」を作成し、今月と来月のシフトを登録しておく
			roomId = seedRoom( PREFIX );
			// 当月＋翌月のシフト（泊の販売日。月境界でも残るよう両方）。
			for ( const { year, month } of getCurrentAndNextTokyoMonths() ) {
				createShiftForMonth( roomId, year, month );
			}

			// 人数の下限（_vkbm_min_capacity）は未設定のまま作り、画面から 2 を入れて保存する。
			// @step 料金の単位「1名1泊あたり」・基本料金 10,000円・最大 3 名・最低申し込み人数は空のプラン「E2E935 Per Guest Plan」を作成しておく
			menuId = insertAndGetId(
				`
			$id = wp_insert_post( array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
				'post_title'  => '${ PREFIX } Per Guest Plan',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( roomId ) } ) );
			update_post_meta( $id, '_vkbm_base_price', 10000 );
			update_post_meta( $id, '_vkbm_booking_unit', 'night' );
			update_post_meta( $id, '_vkbm_night_price_unit', 'per_guest' );
			update_post_meta( $id, '_vkbm_allow_multiple_guests', true );
			update_post_meta( $id, '_vkbm_max_capacity', ${ MAX_CAPACITY } );
			echo $id;
		`,
				'plan'
			);
		} );

		test.afterAll( () => {
			// 片付けが例外で止まっても、BM 設定は必ず元へ戻す（次の spec への状態漏れ防止）。
			try {
				cleanupSeededData();
			} finally {
				restoreProviderSettings();
			}
		} );

		test( '編集画面で「最低申し込み人数」と新しい説明文が表示され、1室1泊あたりでは隠れる', async ( {
			page,
		} ) => {
			setAdminBlockEditorPreferences();
			// @step 管理者でログインし、プランの編集画面を開く
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ menuId }&action=edit`
			);

			const minRow = page.locator( '#vkbm-min-capacity-field' );
			const minLabel = page.locator( '#vkbm-min-capacity-label' );
			const minDescription = page.locator(
				'#vkbm-min-capacity-description'
			);
			const maxDescription = page.locator(
				'#vkbm-max-capacity-description'
			);
			await minRow.waitFor( { state: 'attached', timeout: 15000 } );

			// 1名1泊あたり: 人数の下限の欄は「最低申し込み人数」。「最少催行人数」にはならない。
			// @check 人数の下限の欄の名前が「最低申し込み人数」で、説明文に「1件の予約は、1組が1室を使う予約です。」が出て、「催行」「時間枠」の語は出ない
			await expect( minRow ).toBeVisible();
			await expect( minLabel ).toHaveText( '最低申し込み人数' );
			await expect( minDescription ).toContainText(
				'1件の予約は、1組が1室を使う予約です。'
			);
			await expect( minDescription ).toContainText(
				'申込人数がこの人数に満たない場合、その予約は受け付けられません'
			);
			await expect( minDescription ).not.toContainText( '催行' );
			await expect( minDescription ).not.toContainText( '時間枠' );

			// 予約枠の定員の欄の説明文も、時間枠を共有する前提の文言にならない。
			// @check 予約枠の定員の欄の説明文が「1件の予約で、一度に申し込める最大人数です。」になる
			await expect( maxDescription ).toContainText(
				'1件の予約で、一度に申し込める最大人数です。'
			);
			await expect( maxDescription ).not.toContainText( '時間枠' );

			// 1室1泊あたりへ切り替えると人数の下限の欄は隠れ、1名1泊あたりへ戻すと同じ文言で再表示される。
			// @step 料金の単位を「1室1泊あたり」に切り替える
			await page
				.locator(
					'input[name="vkbm_service_menu[night_price_unit]"][value="per_room"]'
				)
				.check();
			// @check 人数の下限の欄が隠れる
			await expect( minRow ).toBeHidden();
			// @step 料金の単位を「1名1泊あたり」に戻す
			await page
				.locator(
					'input[name="vkbm_service_menu[night_price_unit]"][value="per_guest"]'
				)
				.check();
			// @check 人数の下限の欄が同じ名前・同じ説明文で再び表示される
			await expect( minRow ).toBeVisible();
			await expect( minLabel ).toHaveText( '最低申し込み人数' );
			await expect( minDescription ).toContainText(
				'1件の予約は、1組が1室を使う予約です。'
			);
			await expect( maxDescription ).toContainText(
				'1件の予約で、一度に申し込める最大人数です。'
			);

			// 予約の単位を時間枠へ戻すと、1組1室の説明文は消え、予約枠の定員の欄は指名向けの文言に戻る。
			// @step 予約の単位を時間枠に切り替える
			await page
				.locator(
					'input[name="vkbm_service_menu[booking_unit]"][value="slot"]'
				)
				.check();
			// @check 1組1室の説明文が消え、予約枠の定員の欄は指名した予約向けの説明文に戻る
			await expect( minDescription ).not.toContainText(
				'1件の予約は、1組が1室を使う予約です。'
			);
			await expect( maxDescription ).toContainText(
				/を(指定|指名)した1件の予約で/
			);
		} );

		test( '最低2名で保存し、1名の予約拒否・2名の受理を確認する', async ( {
			page,
			request,
		} ) => {
			/**
			 * 宿泊の下書き保存（POST /vkbm/v1/drafts）を、人数を指定して呼ぶ。
			 *
			 * @param guests 申込人数
			 * @return ステータスコードとレスポンスボディ
			 */
			const postDraft = async ( guests: number ) => {
				const response = await request.post(
					'/wp-json/vkbm/v1/drafts',
					{
						data: {
							menu_id: Number( menuId ),
							resource_id: Number( roomId ),
							check_in_date: checkInIso,
							check_out_date: checkOutIso,
							guests,
							meta: { timezone: 'Asia/Tokyo' },
						},
					}
				);
				const body = ( await response.json() ) as Record<
					string,
					unknown
				>;
				return { status: response.status(), body };
			};

			// 下限を入れる前は、1 名でも受け付けられる（比較の基準）。
			// @step 3 日後チェックイン・1 泊・1 名で予約を仮登録する
			const before = await postDraft( 1 );
			// @check 1 名の予約が受け付けられる
			expect( before.status, JSON.stringify( before.body ) ).toBe( 200 );

			// 画面から下限に 2 を入れて保存する。
			// @step 管理者でログインし、プランの編集画面で「最低申し込み人数」に 2 を入れて保存する
			setAdminBlockEditorPreferences();
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ menuId }&action=edit`
			);
			const minInput = page.locator( '#vkbm_service_menu_min_capacity' );
			await minInput.waitFor( { state: 'visible', timeout: 15000 } );
			await minInput.fill( '2' );
			// ブロックエディターの保存ボタンで、メタボックスの内容もあわせて保存される。
			await page.locator( '.editor-post-publish-button' ).click();
			// @check 最低申し込み人数が 2 で保存される
			await expect
				.poll(
					() =>
						wpCliArgs(
							[
								'post',
								'meta',
								'get',
								menuId,
								'_vkbm_min_capacity',
							],
							{ stdio: 'pipe' }
						),
					{ timeout: 20000 }
				)
				.toBe( '2' );

			// 1 名は断られ、2 名は受け付けられる。
			// @step 同じ日程で 1 名と 2 名の予約をそれぞれ仮登録する
			const oneGuest = await postDraft( 1 );
			// @check 1 名の予約は最低人数に満たないとして断られ、2 名の予約は受け付けられる
			expect( oneGuest.status ).toBe( 400 );
			expect( oneGuest.body.code ).toBe( 'nomination_min_guests' );

			const twoGuests = await postDraft( 2 );
			expect( twoGuests.status, JSON.stringify( twoGuests.body ) ).toBe(
				200
			);
		} );
	} );
} );
test.describe( '客室の定員（#831）', () => {
	/**
	 * issue #831: 1室1泊あたりの泊のプランでは、複数人一括予約の行を出さず、定員を「1室の最大人数」として扱う。
	 *
	 * 検証内容（宿泊のサイト・Pro 版のみ）:
	 *   1. 編集画面（1室1泊あたり）: 「複数人一括予約」の行は hidden、定員のラベルは「1室の最大人数」。
	 *   2. 「1室の最大人数」に 4 を入れて保存すると、複数人一括予約が未保存（OFF）のままでも、
	 *      予約画面の人数欄が上限 4 で出る。
	 *   3. 料金の単位を「1名1泊あたり」へ切り替えると、複数人一括予約の行が出て、ラベルは「予約枠の定員」に戻る。
	 *
	 * 注: 文言は日本語で確かめる（e2e のサイトは日本語）。
	 * テストデータは接頭辞（E2E831）を付けて作り、afterAll で消す。BM 設定は beforeAll で控えて必ず戻す。
	 */

	const PREFIX = 'E2E831';

	let restoreProviderSettings = () => {};
	let roomId = '';
	let nightMenuId = '';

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
	 * このスペックが作ったデータを接頭辞で探して消す（シフト → プラン → 客室の順）。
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
	 * 今日（Asia/Tokyo）から offset 日後の年・月・日を返す。
	 *
	 * @param offset 日数
	 * @return 年・月・日（数値）
	 */
	function tokyoDateAfter( offset: number ) {
		const date = new Date( Date.now() + offset * 24 * 60 * 60 * 1000 );
		const { year, month, day } = getTokyoDateParts( date );
		return {
			year: Number( year ),
			month: Number( month ),
			day: Number( day ),
		};
	}

	/**
	 * 宿泊のカレンダーで、指定した日を押す（表示月が違えば翌月へ送る）。
	 *
	 * @param page       Playwright の Page
	 * @param date       選ぶ日（Asia/Tokyo の年・月・日）
	 * @param date.year  年
	 * @param date.month 月
	 * @param date.day   日
	 */
	async function clickStayDay(
		page: Page,
		date: { year: number; month: number; day: number }
	) {
		const calendar = page.locator( '.vkbm-stay-calendar' );
		await calendar.waitFor( { state: 'visible', timeout: 15000 } );
		const monthPattern = new RegExp(
			`${ date.year }\\D+0?${ date.month }\\D`
		);
		for ( let i = 0; i < 3; i++ ) {
			const heading =
				( await calendar
					.locator( '.vkbm-calendar__current' )
					.innerText() ) + ' ';
			if ( monthPattern.test( heading ) ) {
				break;
			}
			await calendar.locator( '.vkbm-calendar__nav' ).last().click();
		}
		await calendar
			.locator( 'button.vkbm-calendar__day' )
			.filter( {
				has: page.locator( '.vkbm-calendar__day-label', {
					hasText: new RegExp( `^${ date.day }$` ),
				} ),
			} )
			.click();
	}

	/**
	 * 予約ページで泊のプランを開き、2 泊の日程を選んで予約に進めるまで待つ。
	 *
	 * @param page Playwright の Page
	 */
	async function openAndPickDates( page: Page ) {
		await page.goto( `/booking/?menu_id=${ nightMenuId }` );
		await page.waitForLoadState( 'networkidle' );
		await expect( page.locator( '.vkbm-lodging' ) ).toBeVisible( {
			timeout: 15000,
		} );
		await clickStayDay( page, tokyoDateAfter( 2 ) );
		await clickStayDay( page, tokyoDateAfter( 4 ) );
		await expect(
			page.locator( '.vkbm-plan-summary__action' ).first()
		).toBeEnabled( { timeout: 15000 } );
	}

	test.describe
		.serial( 'issue #831: 1室1泊あたりの定員と複数人一括予約', () => {
		test.beforeAll( async () => {
			restoreProviderSettings = snapshotProviderSettings();

			// 客室1室と、1室1泊あたり・複数人一括予約が未保存・定員が未設定の泊のプランを作る。
			// @step 客室「E2E831 Room」を作成し、今月と来月のシフトを登録しておく
			roomId = seedRoom( PREFIX );
			for ( const { year, month } of getCurrentAndNextTokyoMonths() ) {
				createShiftForMonth( roomId, year, month );
			}
			// @step 予約の単位「泊」・料金の単位「1室1泊あたり」・基本料金 10,000円で、複数人一括予約と定員は未設定のプラン「E2E831 Night Plan」を作成しておく
			nightMenuId = insertAndGetId(
				`
			$id = wp_insert_post( array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
				'post_title'  => '${ PREFIX } Night Plan',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( roomId ) } ) );
			update_post_meta( $id, '_vkbm_base_price', 10000 );
			update_post_meta( $id, '_vkbm_booking_unit', 'night' );
			update_post_meta( $id, '_vkbm_night_price_unit', 'per_room' );
			echo $id;
		`,
				'night menu'
			);
			// 宿泊のサイトにする（予約枠の定員機能も有効になる）。
			// @step 管理画面で業種を宿泊・スタッフの呼び名を「客室」にし、予約締切と予約可能日数の制限を外しておく
			await configureProviderSettings( {
				industry_preset: 'lodging',
				resource_label_singular: '客室',
				resource_label_plural: '客室',
				// 既存の設定値（予約締切・予約可能日数）に左右されず、
				// 2 日後・4 日後のチェックイン／アウトを常に受付内にする。
				provider_reservation_deadline_hours: 0,
				provider_max_advance_booking_days: 0,
			} );
		} );

		test.afterAll( () => {
			try {
				cleanupSeededData();
			} finally {
				restoreProviderSettings();
			}
		} );

		test( '#831: 定員の保存と予約画面の人数上限', async ( {
			page: adminPage,
			browser,
		} ) => {
			test.setTimeout( 120000 );
			await test.step( '#831: 料金単位による欄表示と定員4の保存', async () => {
				const page = adminPage;
				// @step 管理者でログインし、プランの編集画面を開く
				setAdminBlockEditorPreferences();
				await loginAsAdmin( page );
				await page.goto(
					`/wp-admin/post.php?post=${ nightMenuId }&action=edit`
				);

				const multiGuestsRow = page.locator(
					'#vkbm-allow-multiple-guests-field'
				);
				const exclusiveRow = page.locator(
					'#vkbm-exclusive-when-booked-field'
				);
				const capacityLabel = page.locator(
					'#vkbm-max-capacity-label'
				);
				const capacityInput = page.locator(
					'#vkbm_service_menu_max_capacity'
				);
				const resourceSelectionRow = page.locator(
					'#vkbm-use-nomination-field'
				);
				await capacityInput.waitFor( {
					state: 'attached',
					timeout: 15000,
				} );

				// 1室1泊あたり: 複数人一括予約の行は出さず、ラベルは「1室の最大人数」。
				// @check 「複数人一括予約」の行と客室指定の行が隠れ、定員の欄の名前が「1室の最大人数」で、説明文に「予約画面の人数欄では、この人数まで選べます。」が出る
				await expect( multiGuestsRow ).toBeHidden();
				await expect( resourceSelectionRow ).toBeHidden();
				await expect( capacityLabel ).toHaveText( '1室の最大人数' );
				await expect(
					page.locator( '#vkbm-max-capacity-description' )
				).toContainText(
					'予約画面の人数欄では、この人数まで選べます。'
				);

				// 4 を入れても、複数人一括予約に依存する貸し切り予約の行は出ない。
				// @step 「1室の最大人数」に 4 を入れる
				await capacityInput.fill( '4' );
				// @check 貸し切り予約の行は出ない
				await expect( exclusiveRow ).toBeHidden();

				// 保存する。複数人一括予約のチェックは触らない（隠れたまま OFF で保存される）。
				// ブロックエディターの保存ボタンで、メタボックスの内容もあわせて保存される。
				// @step 保存する
				await page.locator( '.editor-post-publish-button' ).click();
				// @check 1室の最大人数が 4 で保存され、複数人一括予約と客室指定の設定は空のまま保存される
				await expect
					.poll(
						() =>
							wpCliArgs(
								[
									'post',
									'meta',
									'get',
									nightMenuId,
									'_vkbm_max_capacity',
								],
								{ stdio: 'pipe' }
							),
						{ timeout: 20000 }
					)
					.toBe( '4' );
				expect(
					wpCliArgs(
						[
							'post',
							'meta',
							'get',
							nightMenuId,
							'_vkbm_allow_multiple_guests',
						],
						{ stdio: 'pipe' }
					)
				).toBe( '' );
				// 指定欄が hidden のまま保存されても、メニュー単位の有効値は OFF に落ちない。
				expect(
					wpCliArgs(
						[
							'post',
							'meta',
							'get',
							nightMenuId,
							'_vkbm_disable_nomination',
						],
						{ stdio: 'pipe' }
					)
				).toBe( '' );

				// 時間枠へ戻すと「客室指定」が表示され、チェック切り替え後も宿泊向け説明文を維持する。
				// @step 予約の単位を時間枠に切り替える
				await page.evaluate( () => {
					const radio = document.querySelector< HTMLInputElement >(
						'input[name="vkbm_service_menu[booking_unit]"][value="slot"]'
					);
					if ( ! radio ) {
						throw new Error(
							'時間枠のラジオボタンが見つかりません。'
						);
					}
					radio.checked = true;
					radio.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				} );
				// @check 「客室指定」の行が表示される
				await expect( resourceSelectionRow ).toBeVisible();
				await expect( resourceSelectionRow.locator( 'th' ) ).toHaveText(
					'客室指定'
				);
				// @step 「客室指定」のチェックを外す
				await resourceSelectionRow
					.locator( 'input[type="checkbox"]' )
					.uncheck();
				// @check 客室が自動で割り当てられる旨の説明が出て、「スタッフ指名」の語は出ず、人数の下限の欄の名前は「最少催行人数」になる
				await expect( resourceSelectionRow ).toContainText(
					'このサービスメニューでは客室が自動で割り当てられ'
				);
				await expect(
					page.getByText( 'スタッフ指名', { exact: true } )
				).toHaveCount( 0 );
				await expect(
					page.locator( '#vkbm-min-capacity-label' )
				).toHaveText( '最少催行人数' );

				// 泊単位へ戻すと指定欄は隠れ、隠れたチェックが OFF でも定員文言は指定なし側に固定される。
				// @step 予約の単位を「泊」に戻す
				await page.evaluate( () => {
					const radio = document.querySelector< HTMLInputElement >(
						'input[name="vkbm_service_menu[booking_unit]"][value="night"]'
					);
					if ( ! radio ) {
						throw new Error(
							'泊単位のラジオボタンが見つかりません。'
						);
					}
					radio.checked = true;
					radio.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				} );
				// @check 「客室指定」の行が隠れる
				await expect( resourceSelectionRow ).toBeHidden();

				// 料金の単位を 1名1泊あたりへ切り替えると、行とラベルが元に戻る。
				// @step 料金の単位を「1名1泊あたり」に切り替える
				await page.evaluate( () => {
					const radio = document.querySelector< HTMLInputElement >(
						'input[name="vkbm_service_menu[night_price_unit]"][value="per_guest"]'
					);
					if ( ! radio ) {
						throw new Error(
							'1名1泊あたりのラジオボタンが見つかりません。'
						);
					}
					radio.checked = true;
					radio.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				} );
				// @check 「複数人一括予約」の行が表示され、定員の欄の名前が「予約枠の定員」に戻り、説明文に「客室が自動で割り当てられる場合」が出る
				await expect( multiGuestsRow ).toBeVisible();
				await expect( capacityLabel ).toHaveText( '予約枠の定員' );
				await expect(
					page.locator( '#vkbm-max-capacity-description' )
				).toContainText( '客室が自動で割り当てられる場合' );
			} );
			await test.step( '#831: 保存した定員が予約画面の上限になる', async () => {
				// 元の独立テストと同じ未ログインのブラウザーで予約画面を確認する。
				const page = await browser.newPage( {
					baseURL: test.info().project.use.baseURL,
					viewport: test.info().project.use.viewport,
				} );
				try {
					// @step プランの予約ページを開き、2 日後をチェックイン日、4 日後をチェックアウト日に選ぶ
					await openAndPickDates( page );

					// @check 人数の入力欄が表示され、上限が 4 になっている
					const guestsInput = page.locator(
						'input.vkbm-plan-summary__guests-select'
					);
					await expect( guestsInput ).toBeVisible( {
						timeout: 15000,
					} );
					await expect( guestsInput ).toHaveAttribute( 'max', '4' );
				} finally {
					await page.close();
				}
			} );
		} );
	} );
} );
test.describe( '料金単位による最低人数の表示（#830）', () => {
	/**
	 * issue #830: 1室1泊あたりでは最低申し込み人数の行を隠す。
	 */

	const TITLE = 'E2E830 Per Room Min Guests';
	let menuId = '';
	let restoreProviderSettings = () => {};

	test.describe( 'issue #830: 料金の単位と最低申し込み人数の表示連動', () => {
		test.beforeAll( async () => {
			restoreProviderSettings = snapshotProviderSettings();
			// @step 管理画面で業種を宿泊にし、予約枠の定員を有効にしておく
			await configureProviderSettings( {
				industry_preset: 'lodging',
				slot_capacity_enabled: true,
			} );
			// @step 「1室1泊あたり」料金・最大人数 3 名・最低申し込み人数 2 名のサービスメニューを作成しておく
			menuId = wpEvalPhp( `
			$id = wp_insert_post( array(
				'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => '${ TITLE }',
			) );
			update_post_meta( $id, '_vkbm_booking_unit', 'night' );
			update_post_meta( $id, '_vkbm_night_price_unit', 'per_room' );
			update_post_meta( $id, '_vkbm_allow_multiple_guests', true );
			update_post_meta( $id, '_vkbm_max_capacity', 3 );
			update_post_meta( $id, '_vkbm_min_capacity', 2 );
			// 担当できるスタッフがいないメニューは一覧に出ず、編集画面でも保存できない（#1144）ため、「すべて」を担当にする。
			update_post_meta( $id, '_vkbm_staff_all', '1' );
			echo $id;
		` ).trim();
		} );

		test.afterAll( () => {
			try {
				if ( menuId ) {
					wpCliArgs( [ 'post', 'delete', menuId, '--force' ], {
						stdio: 'ignore',
					} );
				}
			} finally {
				restoreProviderSettings();
			}
		} );

		test( '1室1泊あたりでは非表示、1名1泊あたりへ切り替えると表示する', async ( {
			page,
		} ) => {
			// @step 管理者でログインし、そのサービスメニューの編集画面を開く
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ menuId }&action=edit`
			);
			const minGuestsRow = page.locator( '#vkbm-min-capacity-field' );
			await minGuestsRow.waitFor( { state: 'attached', timeout: 15000 } );
			// @check 料金の単位が「1室1泊あたり」のとき、最低申し込み人数の行が隠れている
			await expect( minGuestsRow ).toHaveAttribute( 'hidden', '' );

			// @step 料金の単位を「1名1泊あたり」に切り替える
			await page.evaluate( () => {
				const radio = document.querySelector< HTMLInputElement >(
					'input[name="vkbm_service_menu[night_price_unit]"][value="per_guest"]'
				);
				if ( ! radio ) {
					throw new Error(
						'1名1泊あたりのラジオボタンが見つかりません。'
					);
				}
				radio.checked = true;
				radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
			// @check 最低申し込み人数の行が表示される
			await expect( minGuestsRow ).not.toHaveAttribute( 'hidden', '' );
		} );
	} );
} );
test.describe( '宿泊人数の初期値と下限（#1109）', () => {
	/**
	 * issue #1109: 宿泊の人数欄の下限・初期値・説明文を、サーバーが受付で断る最低申し込み人数にそろえる。
	 *
	 * 検証内容（宿泊のサイト・Pro 版のみ。客室指定は ON）:
	 *   1. 「1名1泊あたり」・定員 6・最低 3 名: 人数欄の下限と初期値が 3、説明文が「3名 から 6名」。
	 *   2. 同じ設定で料金区分あり: 最初の区分の初期値が 3。日程を選んだあと合計を 2 にすると警告が出て、
	 *      空室の照会（lodging-availabilities）が送られず「予約へ進む」が押せなくなる。3 に戻すと照会が再開し、押せる状態に戻る。
	 *   3. 「1室1泊あたり」・同じ保存値: 人数で受付を制限しないため、人数欄は従来どおり 1 から。
	 *
	 * テストデータは接頭辞（E2E1109）を付けて作り、afterAll で消す。BM 設定は beforeAll で控えて必ず戻す。
	 */

	const PREFIX = 'E2E1109';

	let restoreProviderSettings = () => {};
	let roomId = '';
	let perGuestMenuId = '';
	let perGuestTierMenuId = '';
	let perRoomMenuId = '';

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
	 * 定員 6・最低 3 名の泊のプランを作る。
	 *
	 * @param title     プラン名（接頭辞を含める）
	 * @param priceUnit 料金の単位（per_guest / per_room）
	 * @param withTiers 料金区分（大人・子供）を付けるか
	 * @return post ID（数値文字列）
	 */
	function createNightMenu(
		title: string,
		priceUnit: 'per_guest' | 'per_room',
		withTiers: boolean
	): string {
		const tierLines = withTiers
			? `update_post_meta( $id, '_vkbm_price_tiers', array(
			array( 'label' => '大人', 'price' => 8000 ),
			array( 'label' => '子供', 'price' => 4000 ),
		) );`
			: '';
		return insertAndGetId(
			`
		$id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ title }',
		) );
		if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
		update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( roomId ) } ) );
		update_post_meta( $id, '_vkbm_base_price', 8000 );
		update_post_meta( $id, '_vkbm_booking_unit', 'night' );
		update_post_meta( $id, '_vkbm_night_price_unit', '${ priceUnit }' );
		update_post_meta( $id, '_vkbm_allow_multiple_guests', true );
		update_post_meta( $id, '_vkbm_max_capacity', 6 );
		update_post_meta( $id, '_vkbm_min_capacity', 3 );
		${ tierLines }
		echo $id;
	`,
			title
		);
	}

	/**
	 * このスペックが作ったデータを接頭辞で探して消す（シフト → プラン → 客室の順）。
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
	 * 予約ページで泊のプランを開き、宿泊の画面が出るまで待つ。
	 *
	 * @param page   Playwright の Page
	 * @param menuId プランの post ID
	 */
	async function openPlan( page: Page, menuId: string ) {
		await page.goto( `/booking/?menu_id=${ menuId }` );
		await page.waitForLoadState( 'networkidle' );
		await expect( page.locator( '.vkbm-lodging' ) ).toBeVisible( {
			timeout: 15000,
		} );
	}

	/**
	 * 今日（Asia/Tokyo）から offset 日後の年・月・日を返す。
	 *
	 * @param offset 日数
	 * @return 年・月・日（数値）
	 */
	function tokyoDateAfter( offset: number ) {
		const date = new Date( Date.now() + offset * 24 * 60 * 60 * 1000 );
		const { year, month, day } = getTokyoDateParts( date );
		return {
			year: Number( year ),
			month: Number( month ),
			day: Number( day ),
		};
	}

	/**
	 * 宿泊のカレンダーで、指定した日を押す（表示月が違えば翌月へ送る）。
	 *
	 * @param page       Playwright の Page
	 * @param date       選ぶ日（Asia/Tokyo の年・月・日）
	 * @param date.year  年
	 * @param date.month 月
	 * @param date.day   日
	 */
	async function clickStayDay(
		page: Page,
		date: { year: number; month: number; day: number }
	) {
		const calendar = page.locator( '.vkbm-stay-calendar' );
		await calendar.waitFor( { state: 'visible', timeout: 15000 } );
		const monthPattern = new RegExp(
			`${ date.year }\\D+0?${ date.month }\\D`
		);
		for ( let i = 0; i < 3; i++ ) {
			const heading =
				( await calendar
					.locator( '.vkbm-calendar__current' )
					.innerText() ) + ' ';
			if ( monthPattern.test( heading ) ) {
				break;
			}
			await calendar.locator( '.vkbm-calendar__nav' ).last().click();
		}
		await calendar
			.locator( 'button.vkbm-calendar__day' )
			.filter( {
				has: page.locator( '.vkbm-calendar__day-label', {
					hasText: new RegExp( `^${ date.day }$` ),
				} ),
			} )
			.click();
	}

	/**
	 * 空室の照会（/vkbm/v1/lodging-availabilities）のリクエストかを返す。
	 * カレンダーの空き状況（lodging-calendar-meta）は数えない。
	 *
	 * @param url リクエストの URL
	 * @return 空室の照会なら true
	 */
	function isAvailabilityRequest( url: string ): boolean {
		return url.includes( 'lodging-availabilities' );
	}

	/**
	 * 空室の照会の URL から、送った人数（guests）を数値で返す。
	 *
	 * @param url リクエストの URL
	 * @return guests パラメータの値（無ければ NaN）
	 */
	function requestedGuests( url: string ): number {
		return Number( new URL( url ).searchParams.get( 'guests' ) );
	}

	test.describe.serial( 'issue #1109: 宿泊の人数欄と最低申し込み人数', () => {
		test.beforeAll( async () => {
			restoreProviderSettings = snapshotProviderSettings();

			// @step 客室「E2E1109 Room」を作成し、今月と来月のシフトを登録しておく
			roomId = seedRoom( PREFIX );
			for ( const { year, month } of getCurrentAndNextTokyoMonths() ) {
				createShiftForMonth( roomId, year, month );
			}

			// @step 定員 6・最低 3 名で、「1名1泊あたり」（料金区分なし・あり）と「1室1泊あたり」の泊のプランを作成しておく
			perGuestMenuId = createNightMenu(
				`${ PREFIX } Per Guest`,
				'per_guest',
				false
			);
			perGuestTierMenuId = createNightMenu(
				`${ PREFIX } Per Guest Tiers`,
				'per_guest',
				true
			);
			perRoomMenuId = createNightMenu(
				`${ PREFIX } Per Room`,
				'per_room',
				false
			);

			// @step 管理画面で業種を宿泊にし、客室指定（指名機能）を ON にしておく
			await configureProviderSettings( {
				industry_preset: 'lodging',
				staff_enabled: 1,
				resource_label_singular: '客室',
				resource_label_plural: '客室',
				provider_reservation_deadline_hours: 0,
				provider_max_advance_booking_days: 0,
			} );
		} );

		test.afterAll( () => {
			try {
				cleanupSeededData();
			} finally {
				restoreProviderSettings();
			}
		} );

		test( '1名1泊あたりでは、人数欄の下限・初期値・説明文が最低申し込み人数にそろう', async ( {
			page,
		} ) => {
			// @step 「1名1泊あたり」のプランの予約ページを開く
			await openPlan( page, perGuestMenuId );

			// @check 人数欄の下限と初期値が 3 で、説明文が「宿泊人数は 3名 から 6名 までです。」になる
			const guestsInput = page.locator(
				'input.vkbm-plan-summary__guests-select'
			);
			await expect( guestsInput ).toBeVisible( { timeout: 15000 } );
			await expect( guestsInput ).toHaveAttribute( 'min', '3' );
			await expect( guestsInput ).toHaveValue( '3' );
			await expect(
				page.locator( '.vkbm-lodging .vkbm-plan-summary__hint' ).first()
			).toHaveText( '宿泊人数は 3名 から 6名 までです。' );

			// @step 人数に 1 を入れて欄を離れる
			await guestsInput.fill( '1' );
			await guestsInput.blur();
			// @check 下限の 3 に戻る
			await expect( guestsInput ).toHaveValue( '3' );
		} );

		test( '料金区分があるときは、最初の区分が下限の人数で始まり、合計が下限未満なら警告を出して空室の照会と予約へ進むのを止める', async ( {
			page,
		} ) => {
			// 空室の照会（lodging-availabilities）の URL を送った順に控える。
			const availabilityUrls: string[] = [];
			page.on( 'request', ( request ) => {
				if ( isAvailabilityRequest( request.url() ) ) {
					availabilityUrls.push( request.url() );
				}
			} );

			// @step 料金区分のある「1名1泊あたり」のプランの予約ページを開く
			await openPlan( page, perGuestTierMenuId );

			const tierInputs = page.locator(
				'.vkbm-plan-summary__guest-tier input'
			);
			await expect( tierInputs.first() ).toBeVisible( {
				timeout: 15000,
			} );
			// @check 大人の初期値が 3、子供が 0 で、警告は出ていない
			await expect( tierInputs.nth( 0 ) ).toHaveValue( '3' );
			await expect( tierInputs.nth( 1 ) ).toHaveValue( '0' );
			const warning = page.locator(
				'.vkbm-plan-summary__guest-tiers .vkbm-plan-summary__hint--warning'
			);
			await expect( warning ).toHaveCount( 0 );

			// @step 2 日後にチェックイン、4 日後にチェックアウトの日程を選ぶ
			await clickStayDay( page, tokyoDateAfter( 2 ) );
			await clickStayDay( page, tokyoDateAfter( 4 ) );
			const proceedButton = page
				.locator( '.vkbm-plan-summary__action' )
				.first();
			// @check 3 名で空室が照会され、「予約へ進む」が押せる
			await expect( proceedButton ).toBeEnabled( { timeout: 15000 } );
			expect( availabilityUrls.map( requestedGuests ) ).toContain( 3 );

			// ここまでに送られた照会の件数を控え、以降に送られた照会だけを見る。
			const sentBeforeChange = availabilityUrls.length;

			// @step 大人を 2 にする（合計 2 名）
			await tierInputs.nth( 0 ).fill( '2' );
			// @check 「人数を 3 名以上にしてください。」の警告が出て、「予約へ進む」が押せなくなる
			await expect( warning ).toHaveText(
				'人数を 3 名以上にしてください。'
			);
			await expect( proceedButton ).toBeDisabled();

			// @step 子供を 1 にする（合計 3 名）
			const resumedRequest = page.waitForRequest(
				( request ) =>
					isAvailabilityRequest( request.url() ) &&
					requestedGuests( request.url() ) === 3,
				{ timeout: 15000 }
			);
			await tierInputs.nth( 1 ).fill( '1' );
			// @check 警告が消え、3 名で空室の照会が再開し、「予約へ進む」が押せる状態に戻る
			await resumedRequest;
			await expect( warning ).toHaveCount( 0 );
			await expect( proceedButton ).toBeEnabled( { timeout: 15000 } );

			// @check 合計 2 名の間は空室の照会が 1 件も送られていない（人数を変えてから送られた照会は、3 名に戻したあとの分だけ）
			// 照会は人数の変更ごとに順に送られるため、3 名に戻したあとの照会を待ってから数えれば、2 名の間の照会の有無を取りこぼさない。
			const sentAfterChange = availabilityUrls
				.slice( sentBeforeChange )
				.map( requestedGuests );
			expect( sentAfterChange.length ).toBeGreaterThan( 0 );
			expect( sentAfterChange.every( ( guests ) => guests === 3 ) ).toBe(
				true
			);
		} );

		test( '1室1泊あたりでは、保存値が残っていても人数欄は 1 から', async ( {
			page,
		} ) => {
			// @step 「1室1泊あたり」のプランの予約ページを開く
			await openPlan( page, perRoomMenuId );

			// @check 人数欄の下限と初期値が 1 で、説明文が「宿泊人数は 1名 から 6名 までです。」になる
			const guestsInput = page.locator(
				'input.vkbm-plan-summary__guests-select'
			);
			await expect( guestsInput ).toBeVisible( { timeout: 15000 } );
			await expect( guestsInput ).toHaveAttribute( 'min', '1' );
			await expect( guestsInput ).toHaveValue( '1' );
			await expect(
				page.locator( '.vkbm-lodging .vkbm-plan-summary__hint' ).first()
			).toHaveText( '宿泊人数は 1名 から 6名 までです。' );
		} );
	} );
} );
