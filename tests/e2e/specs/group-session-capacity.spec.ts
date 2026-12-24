import {
	FRONT_TEST_DATE,
	FRONT_TEST_YEAR,
	FRONT_TEST_MONTH,
	FRONT_BASE_HOUR_FULFILLED,
	FRONT_BASE_HOUR_PENDING,
	setupGroupSessionMenu,
	ensureShiftForMonth,
	createBooking,
	deleteAllBookings,
	selectNextMonthDayOne,
} from '../utils/group-session-fixtures';
// @category 人数・定員・貸し切り
import { test, expect } from '@playwright/test';
import {
	wpEvalPhp,
	getServiceMenuId,
	getStaffId,
	loginAsAdmin,
} from '../utils/helpers';
import { snapshotBookingFixtures } from '../utils/booking-fixture-snapshot';
test.setTimeout( 180000 );
let restoreFixtures: ( () => void ) | undefined;
test.beforeAll( () => {
	// @step 変更前の設定・投稿を控えておく
	restoreFixtures = snapshotBookingFixtures();
} );
test.afterAll( () => {
	restoreFixtures?.();
} );

test.describe( 'PR #311 催行人数', () => {
	test.describe( 'PR #311: 最小催行人数 - 実機フロント表示（バッジ＋スクリーンショット）', () => {
		let menuId: string;
		let staffId: string;

		test.beforeAll( () => {
			// @step サービスメニューを「複数人一括予約」オン・「予約枠の定員」5・「最少催行人数」3 にして翌月分のシフトを入れ、翌月 1 日の 9:00 の枠に 3 名、11:00 の枠に 1 名の確定予約を入れておく
			staffId = getStaffId();
			menuId = getServiceMenuId();
			setupGroupSessionMenu( menuId, staffId );
			ensureShiftForMonth( staffId, FRONT_TEST_YEAR, FRONT_TEST_MONTH );
			deleteAllBookings();
			// 09:00 枠 = 充足（合計3名）、11:00 枠 = 未達（1名）にして両方を1画面で見せる。
			createBooking(
				menuId,
				staffId,
				FRONT_TEST_DATE,
				FRONT_BASE_HOUR_FULFILLED,
				'10:00',
				3,
				'confirmed'
			);
			createBooking(
				menuId,
				staffId,
				FRONT_TEST_DATE,
				FRONT_BASE_HOUR_PENDING,
				'12:00',
				1,
				'confirmed'
			);
		} );

		test.afterAll( () => {
			deleteAllBookings();
		} );

		test( '予約ページのスロット一覧に「開催決定」「あと N 名で開催」バッジが表示される', async ( {
			page,
		} ) => {
			// 予約ページ（/booking/）を開き、メニューを選んで翌月 1 日（7/1 相当・予約を投入した日）を選ぶ。
			// @step 予約ページでメニューの「予約する」を押し、カレンダーを翌月へ送って 1 日を選ぶ
			await selectNextMonthDayOne( page, menuId );

			// 催行状態バッジ（開催決定 or あと N 名）のいずれかが少なくとも1件表示される
			// @check 時間枠の一覧で、9:00 の枠に「開催決定」、11:00 の枠に「あと 2 名で開催」の表示が出る
			const fulfillmentBadges = page.locator(
				'.vkbm-slot-list__fulfillment'
			);
			await expect( fulfillmentBadges.first() ).toBeVisible();

			// 「開催決定（confirmed）」バッジが存在する（09:00 枠＝合計3名）
			const confirmedBadge = page.locator(
				'.vkbm-slot-list__fulfillment--confirmed'
			);
			await expect( confirmedBadge.first() ).toBeVisible();
			// i18n 修正の確認: バッジ文言が日本語「開催決定」であること
			await expect( confirmedBadge.first() ).toHaveText( '開催決定' );

			// 「あと N 名（pending）」バッジが存在する（11:00 枠＝1名）
			const pendingBadge = page.locator(
				'.vkbm-slot-list__fulfillment--pending'
			);
			await expect( pendingBadge.first() ).toBeVisible();
			// i18n 修正の確認: バッジ文言が日本語「あと%d名で開催」であること（11:00 枠は1名→あと2名）
			await expect( pendingBadge.first() ).toContainText( 'あと' );
			await expect( pendingBadge.first() ).toContainText( '名で開催' );

			// スクリーンショット（フロントの催行バッジ）
			await page.screenshot( {
				path: 'tests/e2e/screenshots/pr-311/after-front-slot-fulfillment.png',
				fullPage: true,
			} );
		} );
	} );

	test.describe( 'PR #311: 最小催行人数 - 管理ダッシュボードの未達枠可視化（CodeRabbit #1/#2）', () => {
		let menuId: string;
		let staffId: string;

		test.beforeAll( () => {
			// @step サービスメニューを「複数人一括予約」オン・「予約枠の定員」5・「最少催行人数」3 にして翌月分のシフトを入れ、翌月 1 日の 9:00 の枠に 2 名の仮予約、11:00 の枠に 1 名の確定予約を入れておく
			staffId = getStaffId();
			menuId = getServiceMenuId();
			setupGroupSessionMenu( menuId, staffId );
			ensureShiftForMonth( staffId, FRONT_TEST_YEAR, FRONT_TEST_MONTH );
			deleteAllBookings();
			// 09:00 枠 = 未達（2名/最小3）かつ status=pending（既存ステータス色との重なりを見る）。
			// 別開始時刻 11:00 枠 = 1名（09:00 と合算されないこと=CodeRabbit #2 の確認用）。
			createBooking(
				menuId,
				staffId,
				FRONT_TEST_DATE,
				FRONT_BASE_HOUR_FULFILLED,
				'10:00',
				2,
				'pending'
			);
			createBooking(
				menuId,
				staffId,
				FRONT_TEST_DATE,
				FRONT_BASE_HOUR_PENDING,
				'12:00',
				1,
				'confirmed'
			);
		} );

		test.afterAll( () => {
			deleteAllBookings();
		} );

		test( '未達枠に outline クラスと未達ラベルが付与され、既存ステータスクラスも残る（CodeRabbit #1）', async ( {
			page,
		} ) => {
			// 管理画面にログインし、対象日のシフトダッシュボード（日表示）を開く
			// @step 管理者でログインし、シフトダッシュボードで翌月 1 日の日表示を開く
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/admin.php?page=vkbm-shift-dashboard&vkbm_date=${ FRONT_TEST_DATE }`
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// 予約カードが描画されるのを待つ
			await page
				.locator( '.vkbm-booking-card' )
				.first()
				.waitFor( { state: 'visible', timeout: 15000 } );

			// 未達枠（09:00, status=pending, 2名/最小3）のカードに is-min-capacity-pending が付く
			// @check 9:00 の予約カードが点線の枠で囲まれ、「最少催行人数に未達」のラベルが付き、仮予約の色分けもそのまま残っている
			const pendingCard = page.locator(
				'.vkbm-booking-card.is-min-capacity-pending'
			);
			await expect( pendingCard.first() ).toBeVisible();

			// 未達ラベル（色だけに頼らないテキスト併記）が表示される
			const minCapLabel = page.locator(
				'.vkbm-booking-card__min-capacity'
			);
			await expect( minCapLabel.first() ).toBeVisible();
			// i18n 修正の確認: ラベルが日本語「最少催行人数に未達」であること
			await expect( minCapLabel.first() ).toContainText(
				'最少催行人数に未達'
			);

			// CodeRabbit #1 の回帰: 既存ステータス色クラス（pending）が潰れていないこと。
			// 未達枠カードは is-min-capacity-pending を「追加」するだけで、
			// 既存ステータスクラス（vkbm-booking-card--pending 等）を上書きしない。
			const cardClass =
				( await pendingCard.first().getAttribute( 'class' ) ) ?? '';
			// outline 用クラスと既存ステータスクラスが共存している
			expect( cardClass ).toContain( 'is-min-capacity-pending' );
			// 何らかの既存ステータス修飾クラス（vkbm-booking-card--*）が残っている
			expect( cardClass ).toMatch( /vkbm-booking-card--[a-z-]+/ );

			// outline スタイルが実際に当たっていること（CSS で 2px dashed が適用される）
			const outlineStyle = await pendingCard
				.first()
				.evaluate(
					( el ) => window.getComputedStyle( el ).outlineStyle
				);
			expect( outlineStyle ).toBe( 'dashed' );

			// スクリーンショット（管理ダッシュボードの未達枠可視化）
			await page.screenshot( {
				path: 'tests/e2e/screenshots/pr-311/after-admin-dashboard-pending.png',
				fullPage: true,
			} );
		} );
	} );

	test.describe( 'PR #311: 最小催行人数 - 確定画面注記の出し分け（CodeRabbit #3 回帰）', () => {
		// 実機（ログイン〜確定画面まで）のテスト。WP-CLI の呼び出しは 1 回あたり数秒かかり、
		// 重い環境ではテスト本体の制限時間を食うため、メニュー・シフトの準備は beforeAll に出し、
		// ログイン・画面遷移・確認の分だけ制限時間に余裕を持たせる。
		test.describe( '実機の確定画面', () => {
			test.describe.configure( { timeout: 360000 } );

			let menuId: string;
			let staffId: string;

			test.beforeAll( () => {
				// @step サービスメニューを「複数人一括予約」オン・「予約枠の定員」5・「最少催行人数」3 にして、翌月分のシフトを入れておく
				staffId = getStaffId();
				menuId = getServiceMenuId();
				setupGroupSessionMenu( menuId, staffId );
				ensureShiftForMonth(
					staffId,
					FRONT_TEST_YEAR,
					FRONT_TEST_MONTH
				);
			} );

			/**
			 * 実機での確定画面注記の出し分け（CodeRabbit #3 修正の回帰確認）。
			 *
			 * 修正により save_draft / get_draft が slot に min_capacity / booked_guests を伝搬するようになった。
			 * これにより確定画面の showMinCapacityNote が実データで評価され、
			 * - 未達スロット（今回予約を足しても合計 < 最小催行人数）→ 注記が表示される
			 * - 充足スロット（合計 >= 最小催行人数）→ 注記が表示されない
			 * の両方向が実機で正しく動くことを確認する。
			 *
			 * 予約フロントの確定画面はログインが必要なため admin で操作する。
			 * 7/1 の 09:00 枠（予約ゼロ・最小3）を選び、今回1名で合計1<3 → 注記あり。
			 */
			test( 'PR #311: 既存人数・申込人数・最少人数による確認画面注記', async ( {
				page,
			} ) => {
				await loginAsAdmin( page );
				for ( const scenario of [
					{ booked: 0, guests: 1, min: 3, show: true },
					{ booked: 2, guests: 1, min: 4, show: true },
					{ booked: 2, guests: 1, min: 3, show: false },
					{ booked: 3, guests: 1, min: 3, show: false },
					{ booked: 0, guests: 1, min: 0, show: false },
					{ booked: 5, guests: 3, min: 0, show: false },
				] ) {
					await test.step( `PR #311: 既存${
						scenario.booked
					}名 + 今回${ scenario.guests }名 / 最少${
						scenario.min
					}名 → 注記${
						scenario.show ? 'あり' : 'なし'
					}`, async () => {
						// @step 既存人数と最少催行人数を設定し、指定人数で予約確認画面を開く
						deleteAllBookings();
						wpEvalPhp(
							`update_post_meta( ${ menuId }, '_vkbm_min_capacity', ${
								scenario.min
							} ); update_post_meta( ${ menuId }, '_vkbm_max_capacity', ${
								scenario.booked + scenario.guests > 5 ? 8 : 5
							} );`
						);
						if ( scenario.booked ) {
							createBooking(
								menuId,
								staffId,
								FRONT_TEST_DATE,
								FRONT_BASE_HOUR_FULFILLED,
								'10:00',
								scenario.booked,
								'confirmed'
							);
						}
						await gotoConfirmScreenForFirstSlot(
							page,
							menuId,
							scenario.guests
						);
						// @check 未達時だけ日本語の注記と確定ボタンへの関連付けがある
						if ( scenario.show ) {
							const note = page.locator(
								'#vkbm-confirm-min-capacity-note'
							);
							await expect( note ).toBeVisible( {
								timeout: 15000,
							} );
							// 文言が日本語であること（i18n 修正の確認）
							await expect( note ).toContainText(
								'最少催行人数に満たない場合'
							);

							// 確定ボタンに aria-describedby で注記が関連付けられていること（アクセシビリティ）
							const confirmBtn = page
								.locator( '.vkbm-confirm__button' )
								.first();
							await expect( confirmBtn ).toHaveAttribute(
								'aria-describedby',
								'vkbm-confirm-min-capacity-note'
							);

							await page.screenshot( {
								path: 'tests/e2e/screenshots/pr-311/after-confirm-note-pending.png',
								fullPage: true,
							} );
						} else {
							// 充足済みスロットなので注記は表示されない（CodeRabbit #3 の「常時表示しない」回帰）
							// @check 最少催行人数に満たない旨の注記は表示されない
							await expect(
								page.locator(
									'#vkbm-confirm-min-capacity-note'
								)
							).toHaveCount( 0 );

							await page.screenshot( {
								path: 'tests/e2e/screenshots/pr-311/after-confirm-note-fulfilled.png',
								fullPage: true,
							} );
						}
					} );
				}
			} );
		} );
	} );

	/**
	 * 予約フロントで 7/1 の先頭スロット（09:00）を選び、確定画面まで進む共通ヘルパー。
	 * ログイン済みの page を前提とする。確定ボタンが見えるまで待って戻る。
	 *
	 * @param page   ログイン済みの Playwright Page
	 * @param menuId 予約するサービスメニューの投稿 ID
	 * @param guests 今回の申込人数
	 */
	async function gotoConfirmScreenForFirstSlot(
		page: import('@playwright/test').Page,
		menuId: string,
		guests = 1
	): Promise< void > {
		// 先頭カードではなく data-menu-id で「Service Menu 1」を指定する（#566）。
		await selectNextMonthDayOne( page, menuId );
		// 09:00 枠（先頭）を選択
		const firstSlot = page.locator( '.vkbm-slot-list__item' ).first();
		await firstSlot.click();
		// 選択が反映されると「選択中」のクラスが付き、次へ進むボタンが押せるようになる。
		await expect( firstSlot ).toHaveClass( /is-selected/ );
		await page
			.locator( '#vkbm-reservation-guests' )
			.fill( String( guests ) );
		await expect( page.locator( '#vkbm-reservation-guests' ) ).toHaveValue(
			String( guests )
		);
		const proceed = page.locator( '.vkbm-plan-summary__action' ).first();
		await expect( proceed ).toBeEnabled( { timeout: 15000 } );
		await proceed.click();
		await page
			.locator( '.vkbm-confirm__button' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
	}
} );
