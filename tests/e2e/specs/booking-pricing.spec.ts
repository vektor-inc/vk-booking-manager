// @category 料金表示
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { test, expect, Page } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	getStaffId,
	setStaffEnabled,
	createShiftForMonth,
	getCurrentAndNextTokyoMonths,
} from '../utils/helpers';
import { selectAvailableCalendarDay } from '../utils/calendar-helpers';
test.describe( '料金区分 #279', () => {
	/**
	 * PR #279 (issue #252): 複数人予約の料金区分（大人料金・子供料金など）フロント検証
	 *
	 * 検証内容:
	 * - 予約フォームで区分ごと（一般／子供）の人数セレクトが表示される
	 * - 一般2・子供1 で概算合計 11000 円が表示される
	 * - 合計が残枠を超えると警告メッセージが表示される
	 * - 一般3・子供0（合計1名以上・特定区分0）で「予約へ進む」が押せる
	 * - 全区分0（合計0名）では「予約へ進む」が押せない
	 * - 確認画面で区分内訳＋合計が表示される（count が落ちず人数が正しい＝CodeRabbit 指摘の回帰確認）
	 *
	 * 実行環境:
	 * - playwright.config の baseURL（テスト用 wp-env / ポート 8889）に対して実行する。
	 *   絶対URLはハードコードせず page.goto には相対パスを渡す。
	 * - テストデータ（料金区分メニュー・指名OFF）は beforeAll で WP-CLI / wpEvalPhp により
	 *   セットアップし、afterAll で元の状態へ復元する（グローバルセットアップは指名ON・
	 *   料金区分なしのため、本 spec が自前で用意する）。
	 */

	// 料金区分メニューの想定値（テスト本文の期待値と対応）。
	// Tier menu fixture values (correspond to the expectations in the test bodies).
	const LEGACY_MENU_TITLE = 'Legacy Menu ' + Date.now();
	const LEGACY_BASE_PRICE = 5000;
	const LEGACY_MAX_CAPACITY = 10;

	let legacyMenuId = '';

	/**
	 * 区分なし・複数人予約ON・基本料金 5000 のメニューを作成し、スタッフを割り当てる。
	 * 同名メニューがあれば作り直す（冪等）。
	 *
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedLegacyMenu(): string {
		const staffId = getStaffId();
		const phpCode = `
		$staff_id = ${ Number.parseInt( staffId, 10 ) };

		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ LEGACY_MENU_TITLE }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create legacy menu';
			return;
		}
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( (int) $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', 1 );
		update_post_meta( $menu_id, '_vkbm_max_capacity', ${ LEGACY_MAX_CAPACITY } );
		update_post_meta( $menu_id, '_vkbm_base_price', ${ LEGACY_BASE_PRICE } );
		// 料金区分は定義しない（従来どおり基本料金×人数で計算）。
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Legacy menu seeding failed: "${ result }"` );
		}
		return result;
	}

	const TIER_MENU_TITLE = 'Tier Menu ' + Date.now();
	const TIER_GENERAL_PRICE = 4000; // 一般
	const TIER_CHILD_PRICE = 3000; // 子供
	const TIER_MAX_CAPACITY = 10; // 残枠超過テスト（一般10＋子供1=11>10）の基準

	let restoreSettings: ( () => void ) | undefined;
	let tierMenuId = '';

	/**
	 * 料金区分メニュー（一般 4000 / 子供 3000・容量 10・複数人予約ON）を作成し、
	 * グローバルセットアップ済みのスタッフを割り当てる。同名メニューがあれば作り直す（冪等）。
	 *
	 * Create the price-tier service menu (一般 4000 / 子供 3000, capacity 10, multi-guest ON)
	 * and assign the staff created by global setup. Re-create if a menu with the same title
	 * already exists (idempotent).
	 *
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedTierMenu(): string {
		const staffId = getStaffId();
		const phpCode = `
		$staff_id = ${ Number.parseInt( staffId, 10 ) };

		// 既存の同名メニューを削除して決定的な状態にする。

		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ TIER_MENU_TITLE }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create tier menu';
			return;
		}
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( (int) $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', 1 );
		update_post_meta( $menu_id, '_vkbm_max_capacity', ${ TIER_MAX_CAPACITY } );
		update_post_meta( $menu_id, '_vkbm_price_tiers', array(
			array( 'label' => '一般', 'price' => ${ TIER_GENERAL_PRICE } ),
			array( 'label' => '子供', 'price' => ${ TIER_CHILD_PRICE } ),
		) );
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Tier menu seeding failed: "${ result }"` );
		}
		return result;
	}

	// 予約ページを開き、料金区分メニューを選んで日付・スロットまで進めるヘルパー。
	// Open the booking page, pick the tier menu, then select a date and slot.
	async function gotoTierPlanSummary( page: Page ) {
		// baseURL（playwright.config）に対する相対パスで開く。
		await page.goto( '/booking/' );
		await page.waitForLoadState( 'networkidle' );

		// 料金区分メニュー（Tier Menu）の予約ボタンをクリックする。
		const reserveButtons = page.locator(
			'.vkbm-menu-loop__button--reserve'
		);
		await reserveButtons
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		// Tier Menu のカードを名前で特定してその予約ボタンを押す。
		const tierCard = page
			.locator( '.vkbm-menu-loop__item', { hasText: TIER_MENU_TITLE } )
			.first();
		// 予約ボタンのクリック前に calendar-meta のレスポンス待ちをセットアップする。
		// クリックで発火する Ajax を取りこぼさないよう、クリックより前に promise を仕込むのが肝。
		const calendarMetaResponse = page.waitForResponse(
			( res ) => /calendar-meta/.test( res.url() ),
			{ timeout: 15000 }
		);
		await tierCard
			.locator( '.vkbm-menu-loop__button--reserve' )
			.first()
			.click();

		// カレンダーのロード完了（再レンダリング収束）を待ってから、空き枠のある日を選ぶ。
		// 共有ヘルパーがレスポンス待ち＋スピナー detach＋--available 出現待ちを束ねてフレークを防ぐ。
		await selectAvailableCalendarDay( page, calendarMetaResponse );

		// 押せる最初の時間枠を選ぶ（先に走る spec が残した予約で先頭の枠が満枠のことがあるため）。
		const slots = page.locator( '.vkbm-slot-list__item:not(:disabled)' );
		await slots.first().waitFor( { state: 'visible', timeout: 15000 } );
		await slots.first().click();

		// 区分ごとの人数セレクトが表示されるまで待つ。
		await page.waitForSelector( '#vkbm-reservation-tier-0', {
			state: 'visible',
			timeout: 15000,
		} );
	}

	test.describe( 'PR #279: 料金区分フロント', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		// 料金区分は「指名OFF＋複数人予約ON」でのみ有効。グローバルセットアップは指名ON・
		// 料金区分なしのため、この describe の間だけ指名OFFに切り替え、メニューを用意する。
		// Price tiers are active only when nomination is OFF and multi-guest is ON.
		// Global setup leaves nomination ON with no tier menu, so toggle nomination OFF
		// and seed the menu for the duration of this describe block.
		test.beforeAll( () => {
			// @step 管理画面でスタッフ指名を OFF にし、料金区分（一般 4,000円・子供 3,000円）・定員 10 名の複数人予約のメニュー「Tier Menu」を作っておく
			restoreSettings = snapshotProviderSettings();
			setStaffEnabled( false );
			tierMenuId = seedTierMenu();
			legacyMenuId = seedLegacyMenu();
		} );

		test.afterAll( () => {
			restoreSettings?.();
			// テストデータを削除し、指名設定を元の状態へ復元してテスト間の状態漏れを防ぐ。
			if ( legacyMenuId ) {
				wpCliArgs( [ 'post', 'delete', legacyMenuId, '--force' ] );
			}
			if ( tierMenuId ) {
				wpCliArgs( [ 'post', 'delete', tierMenuId, '--force' ], {
					stdio: 'ignore',
				} );
				tierMenuId = '';
			}
		} );

		test( 'PR #279: 区分別入力の概算と確認画面の内訳', async ( {
			page,
		} ) => {
			await test.step( '#279: 区分ごとの人数セレクトが表示され、一般2・子供1で概算11000円', async () => {
				// @step ログインしていない状態で予約ページを開き、「Tier Menu」の「予約する」を押して、空きのある日と押せる最初の時間枠を選ぶ
				await gotoTierPlanSummary( page );

				// @check 「一般」「子供」の2つの区分の人数欄だけが表示される
				// 区分は2件（一般／子供）→ tier-0, tier-1 が存在する。
				await expect(
					page.locator( '#vkbm-reservation-tier-0' )
				).toBeVisible();
				await expect(
					page.locator( '#vkbm-reservation-tier-1' )
				).toBeVisible();
				// 3件目（tier-2）は存在しない。
				await expect(
					page.locator( '#vkbm-reservation-tier-2' )
				).toHaveCount( 0 );

				// 区分ラベル（一般・子供）と料金（4,000円・3,000円）が表示されている。
				const tierBlock = page.locator(
					'.vkbm-plan-summary__guest-tiers'
				);
				await expect( tierBlock ).toContainText( '一般' );
				await expect( tierBlock ).toContainText( '子供' );

				// @step 一般 2・子供 1 を入れる
				// 一般2・子供1 を入力する。
				await page.locator( '#vkbm-reservation-tier-0' ).fill( '2' );
				await page.locator( '#vkbm-reservation-tier-1' ).fill( '1' );

				// @check 概算の合計に 11,000 円が表示される
				// 概算合計 11,000 が表示される（4000*2 + 3000*1）。
				const total = page.locator(
					'.vkbm-plan-summary__guest-tiers-total'
				);
				await expect( total ).toContainText( '11,000' );

				// スクリーンショット（フロント予約フォーム・区分別人数）。
				await page.screenshot( {
					path: '/tmp/vkbm-shots/after-front-tier-form.png',
					fullPage: true,
				} );

				// @check 「予約へ進む」ボタンが押せる
				// 「予約へ進む」が押せる（合計1名以上・残枠内）。
				const proceed = page
					.locator( '.vkbm-plan-summary__action' )
					.first();
				await expect( proceed ).toBeEnabled();
			} );
			await test.step( '#279: 確認画面に区分内訳と合計が表示される（count 回帰確認）', async () => {
				// @step ログインしていない状態で予約ページを開き、「Tier Menu」の「予約する」を押して、空きのある日と押せる最初の時間枠を選ぶ

				// @step 一般 2・子供 1 を入れて「予約へ進む」ボタンを押す
				// 一般2・子供1 を入力。
				await page.locator( '#vkbm-reservation-tier-0' ).fill( '2' );
				await page.locator( '#vkbm-reservation-tier-1' ).fill( '1' );

				// 予約へ進む → 確認画面へ。
				await page
					.locator( '.vkbm-plan-summary__action' )
					.first()
					.click();
				await page.waitForLoadState( 'networkidle', {
					timeout: 15000,
				} );

				// 確認画面のサマリに区分内訳が表示される。
				const summary = page.locator(
					'.vkbm-confirm__summary, .vkbm-confirm'
				);
				await summary
					.first()
					.waitFor( { state: 'visible', timeout: 15000 } );

				// @check 確認画面に「一般」「子供」の区分が出て、人数がそれぞれ 2 名・1 名になっている
				// 区分名（一般・子供）が確認サマリに出る。
				await expect( page.locator( 'body' ) ).toContainText( '一般' );
				await expect( page.locator( 'body' ) ).toContainText( '子供' );

				// 各区分の人数が 0 に落ちていないこと（一般=2名, 子供=1名）。
				// confirm の summary-item は dt=ラベル, dd=人数。
				const generalItem = page
					.locator( '.vkbm-confirm__summary-item', {
						hasText: '一般',
					} )
					.first();
				const childItem = page
					.locator( '.vkbm-confirm__summary-item', {
						hasText: '子供',
					} )
					.first();
				await expect( generalItem ).toContainText( '2' );
				await expect( childItem ).toContainText( '1' );

				// @check 合計に 11,000 円が表示される
				// 合計（基本料金合計）に 11,000 が出る。
				await expect( page.locator( 'body' ) ).toContainText(
					'11,000'
				);

				await page.screenshot( {
					path: '/tmp/vkbm-shots/after-front-confirm-breakdown.png',
					fullPage: true,
				} );
			} );
		} );

		test( 'PR #279: 定員超過・0名・受付可能人数の境界', async ( {
			page,
		} ) => {
			await test.step( '#279: 残枠超過で警告メッセージが表示される', async () => {
				// @step ログインしていない状態で予約ページを開き、「Tier Menu」の「予約する」を押して、空きのある日と押せる最初の時間枠を選ぶ
				await gotoTierPlanSummary( page );

				// @step 一般 10・子供 1（定員の 10 名を超える）を入れる
				// 容量は 10。一般10・子供1 = 11 で残枠超過させる。
				await page.locator( '#vkbm-reservation-tier-0' ).fill( '10' );
				await page.locator( '#vkbm-reservation-tier-1' ).fill( '1' );

				// @check 残りの枠を超えている旨の警告が表示され、「予約へ進む」ボタンは押せない
				// 残枠超過の警告が表示される（無言で進めない、ではなく理由が出る）。
				const warning = page.locator(
					'.vkbm-plan-summary__hint--warning'
				);
				await expect( warning ).toBeVisible();
				// 「予約へ進む」は押せない。
				const proceed = page
					.locator( '.vkbm-plan-summary__action' )
					.first();
				await expect( proceed ).toBeDisabled();

				await page.screenshot( {
					path: '/tmp/vkbm-shots/after-front-overcapacity-warning.png',
					fullPage: true,
				} );
			} );
			await test.step( '#279: 一般3・子供0で進める／全区分0では進めない', async () => {
				// @step ログインしていない状態で予約ページを開き、「Tier Menu」の「予約する」を押して、空きのある日と押せる最初の時間枠を選ぶ

				const proceed = page
					.locator( '.vkbm-plan-summary__action' )
					.first();

				// @step 一般 0・子供 0 を入れる
				// 初期は全区分0 → 進めない。
				await page.locator( '#vkbm-reservation-tier-0' ).fill( '0' );
				await page.locator( '#vkbm-reservation-tier-1' ).fill( '0' );

				// @check 「予約へ進む」ボタンは押せない
				await expect( proceed ).toBeDisabled();

				// @step 一般を 3 にする
				// 一般3・子供0（合計1名以上・特定区分0）→ 進める。
				await page.locator( '#vkbm-reservation-tier-0' ).fill( '3' );

				// @check 「予約へ進む」ボタンが押せる
				await expect( proceed ).toBeEnabled();

				// @check 概算の合計に 12,000 円が表示される
				// 概算合計 12,000（4000*3）。
				await expect(
					page.locator( '.vkbm-plan-summary__guest-tiers-total' )
				).toContainText( '12,000' );
			} );
		} );

		test( '区分なしメニューは単一人数入力・基本料金×人数', async ( {
			page,
		} ) => {
			// @step ログインせずに予約ページを開き、「Legacy Menu」の「予約する」ボタンを押す
			await page.goto( '/booking/' );
			await page.waitForLoadState( 'networkidle' );
			const legacyCard = page
				.locator( '.vkbm-menu-loop__item', {
					hasText: LEGACY_MENU_TITLE,
				} )
				.first();
			// 予約ボタンのクリック前に calendar-meta のレスポンス待ちをセットアップする。
			// クリックで発火する Ajax を取りこぼさないよう、クリックより前に promise を仕込む。
			const calendarMetaResponse = page.waitForResponse(
				( res ) => /calendar-meta/.test( res.url() ),
				{ timeout: 15000 }
			);
			await legacyCard
				.locator( '.vkbm-menu-loop__button--reserve' )
				.first()
				.click();
			// カレンダーのロード完了を待ってから、空き枠のある日を安定して選ぶ（フレーク対策）。
			// @step 空きのある日と、選べる最初の時間枠を選ぶ
			await selectAvailableCalendarDay( page, calendarMetaResponse );

			// 先に走る spec が残した予約で先頭の枠が満枠（disabled）のことがあるため、押せる最初の枠を選ぶ。
			await page
				.locator( '.vkbm-slot-list__item:not(:disabled)' )
				.first()
				.click();

			// 単一の人数入力（#vkbm-reservation-guests）が出て、区分入力（tier-0）は出ない。
			// @check 人数の入力欄が1つだけ表示され、料金区分ごとの人数欄と区分の合計欄は出ない
			await expect(
				page.locator( '#vkbm-reservation-guests' )
			).toBeVisible();
			await expect(
				page.locator( '#vkbm-reservation-tier-0' )
			).toHaveCount( 0 );
			// 区分の概算合計欄も出ない。
			await expect(
				page.locator( '.vkbm-plan-summary__guest-tiers-total' )
			).toHaveCount( 0 );

			// 2名にして確認画面へ → 基本料金5000×2=10000。
			// @step 人数に 2 を入れて、確認画面へ進む
			await page.locator( '#vkbm-reservation-guests' ).fill( '2' );

			await page.locator( '.vkbm-plan-summary__action' ).first().click();
			await page.waitForLoadState( 'networkidle', { timeout: 15000 } );

			// 確認画面: メニュー名と人数2名が表示される。
			// @check 確認画面にメニュー名「Legacy Menu」と「2名」が表示され、区分の内訳（一般など）は出ない
			await expect(
				page.locator( '.vkbm-confirm__summary-item', {
					hasText: LEGACY_MENU_TITLE,
				} )
			).toBeVisible();
			await expect( page.locator( 'body' ) ).toContainText( '2名' );
			// 区分内訳（一般/子供）は出ない（従来どおり）。
			await expect( page.locator( 'body' ) ).not.toContainText( '一般' );
			// 注: 指名OFF・区分なしメニューの確認画面に基本料金合計を出さないのは main と同じ既存挙動
			//（このPRで追加された区分の合計表示は別経路）。合計金額は通知メール・予約詳細で表示される。
			await page.screenshot( {
				path: '/tmp/vkbm-shots/after-front-legacy-confirm.png',
				fullPage: true,
			} );
		} );
	} );
} );
test.describe( '指名切替 #317', () => {
	/**
	 * PR #317 (issue #247): 予約確認画面の料金表示を指名機能の ON/OFF から分離する修正のフロント検証。
	 *
	 * 修正前の不具合:
	 * - 料金表示ブロック（基本料金・指名料・合計）が丸ごと `staffEnabled`（指名機能 ON/OFF）の
	 *   条件で囲まれていたため、指名機能を OFF（自動割り当て）にすると確認画面に
	 *   基本料金・合計が一切表示されず、ユーザーが金額を確認できなかった。
	 *
	 * 本 spec の検証内容:
	 * - 指名OFF: 確認画面で「サービス基本料金」「基本料金合計」が表示される／「指名料」は表示されない
	 * - 指名ON:  確認画面で「サービス基本料金」「指名料」「基本料金合計」がすべて表示される（デグレ確認）
	 * - 指名OFF: 「基本料金合計」行が二重表示されない（PR #279 由来のフォールバック分岐削除の確認）
	 *
	 * 実行環境:
	 * - playwright.config の baseURL（テスト用 wp-env）に対して実行する。
	 *   絶対URLはハードコードせず page.goto には相対パスを渡す。
	 * - 料金付きの単価メニュー（指名料を持つスタッフ付き）を beforeAll で WP-CLI / wpEvalPhp により
	 *   セットアップし、afterAll で削除・指名設定を元へ復元する。
	 */

	// 料金付き単価メニューの想定値。
	// Fixture values for the priced single menu.
	const PRICED_MENU_TITLE = 'Priced Menu 317 ' + Date.now();
	const BASE_PRICE = 5000; // メニュー基本料金
	const NOMINATION_FEE = 1500; // スタッフ指名料

	// 確認画面の料金行のラベル（ja ロケール）。日本語訳が po で定義済み。
	// Fee row labels on the confirm screen (ja locale, defined in the .po files).
	const LABEL_BASE = 'サービス基本料金'; // Service basic fee
	const LABEL_NOMINATION = '指名料'; // Nomination fee
	const LABEL_TOTAL = '基本料金合計'; // Total basic fee

	let restoreSettings: ( () => void ) | undefined;
	let pricedMenuId = '';
	// 共有スタッフの指名料メタの退避先。afterAll で確実に元へ戻し、他 spec への状態リークを防ぐ。
	// Holds the shared staff's original nomination-fee meta so afterAll can restore it
	// and avoid leaking state into other specs that reuse the same staff.
	let originalNominationFee = '';
	let nominationStaffId = '';

	/**
	 * 共有スタッフの現在の指名料メタ（`_vkbm_nomination_fee`）を読み出して退避し、
	 * テスト用の指名料（NOMINATION_FEE）を書き込む。退避値は afterAll で復元する。
	 * 未設定の場合は空文字を退避し、復元時にメタを削除する。
	 *
	 * Save the shared staff's current nomination-fee meta, then write the test value.
	 * The saved value is restored in afterAll (an empty saved value means the meta was
	 * unset and is deleted on restore).
	 */
	function seedStaffNominationFee(): void {
		nominationStaffId = getStaffId();
		originalNominationFee = wpEvalPhp(
			`echo base64_encode( serialize( get_post_meta( ${ Number(
				nominationStaffId
			) }, '_vkbm_nomination_fee', false ) ) );`
		).trim();
		wpEvalPhp(
			`update_post_meta( ${ Number(
				nominationStaffId
			) }, '_vkbm_nomination_fee', ${ NOMINATION_FEE } );`
		);
	}

	/**
	 * seedStaffNominationFee で退避したスタッフの指名料メタを元の状態へ復元する。
	 * 退避値が空（＝元々未設定）の場合はメタを削除する。
	 *
	 * Restore the staff's nomination-fee meta saved by seedStaffNominationFee.
	 * Delete the meta when the saved value was empty (i.e. it was originally unset).
	 */
	function restoreStaffNominationFee(): void {
		if ( ! nominationStaffId || ! originalNominationFee ) {
			return;
		}
		wpEvalPhp(
			`$values = unserialize( base64_decode( '${ originalNominationFee }' ) ); delete_post_meta( ${ Number(
				nominationStaffId
			) }, '_vkbm_nomination_fee' ); foreach ( $values as $value ) { add_post_meta( ${ Number(
				nominationStaffId
			) }, '_vkbm_nomination_fee', $value ); }`
		);
		nominationStaffId = '';
	}

	/**
	 * 料金付き単価メニュー（基本料金 5000）を作成し、グローバルセットアップ済みのスタッフを
	 * 割り当てる。同名メニューがあれば作り直す（冪等）。
	 * スタッフの指名料は seedStaffNominationFee で別途設定・退避する。
	 *
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedPricedMenu(): string {
		const staffId = getStaffId();
		const phpCode = `
		$staff_id = ${ Number.parseInt( staffId, 10 ) };

		// 既存の同名メニューを削除して決定的な状態にする。

		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ PRICED_MENU_TITLE }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create priced menu';
			return;
		}
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( (int) $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_base_price', ${ BASE_PRICE } );
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Priced menu seeding failed: "${ result }"` );
		}
		return result;
	}

	/**
	 * 予約ページを開き、料金付き単価メニューを選んで日付・スロットまで進め、確認画面を開くヘルパー。
	 * Open the booking page, pick the priced menu, select a date and slot, then open the confirm screen.
	 * @param page
	 */
	async function gotoConfirmScreen( page: Page ) {
		// baseURL（playwright.config）に対する相対パスで開く。
		await page.goto( '/booking/' );
		await page.waitForLoadState( 'networkidle' );

		// 料金付きメニュー（Priced Menu 317）の予約ボタンをクリックする。
		const reserveButtons = page.locator(
			'.vkbm-menu-loop__button--reserve'
		);
		await reserveButtons
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		// 対象メニューのカードを名前で特定してその予約ボタンを押す。
		const menuCard = page
			.locator( '.vkbm-menu-loop__item', { hasText: PRICED_MENU_TITLE } )
			.first();
		// 予約ボタンのクリック前に calendar-meta のレスポンス待ちをセットアップする。
		const calendarMetaResponse = page.waitForResponse(
			( res ) => /calendar-meta/.test( res.url() ),
			{ timeout: 15000 }
		);
		await menuCard
			.locator( '.vkbm-menu-loop__button--reserve' )
			.first()
			.click();

		// 空き枠のある日を選ぶ（共有ヘルパーでフレーク回避）。
		// 直後の slots.waitFor が次ステップを明示的にゲートするため固定 wait は不要。
		await selectAvailableCalendarDay( page, calendarMetaResponse );

		// 最初の時間枠を選ぶ（出現を待ってからクリック）。
		const slots = page.locator( '.vkbm-slot-list__item' );
		await slots.first().waitFor( { state: 'visible', timeout: 15000 } );
		await slots.first().click();

		// スロット選択後にプラン概算が再計算され「予約へ進む」が活性化するのを待つ。
		// 固定 wait の代わりにボタンの enabled 状態を明示的に待ってクリックする。
		const proceed = page.locator( '.vkbm-plan-summary__action' ).first();
		await expect( proceed ).toBeEnabled( { timeout: 15000 } );
		await proceed.click();
		await page.waitForLoadState( 'networkidle', { timeout: 15000 } );

		// 確認サマリの表示を待つ。
		const summary = page.locator( '.vkbm-confirm__summary, .vkbm-confirm' );
		await summary.first().waitFor( { state: 'visible', timeout: 15000 } );
		// サマリ内の料金行（サービス基本料金）が描画されるまで待つ。
		// 固定 wait の代わりに、確認対象である基本料金行の出現を明示的に待つことで
		// React の再レンダリング収束を決定的に待機する。
		await summaryRowByTitle( page, LABEL_BASE )
			.first()
			.waitFor( { state: 'attached', timeout: 15000 } );
	}

	// 指定ラベル（dt のタイトル）を持つ確認サマリ行の数を返す。
	// Count confirm summary rows whose title (dt) equals the given label.
	function summaryRowByTitle( page: Page, title: string ) {
		return page.locator( '.vkbm-confirm__summary-item', {
			has: page.locator( '.vkbm-confirm__summary-item-title', {
				hasText: title,
			} ),
		} );
	}

	test.describe( 'PR #317: 確認画面の料金表示（指名OFFでも基本料金・合計を表示）', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		test.beforeAll( () => {
			restoreSettings = snapshotProviderSettings();
			// 共有スタッフの指名料メタを退避してからテスト値を書き込む。
			// @step 管理画面でスタッフの指名料を 1,500円にしておく
			seedStaffNominationFee();
			// @step そのスタッフを担当にした基本料金 5,000円の「Priced Menu 317」を作成しておく
			pricedMenuId = seedPricedMenu();
		} );

		test.afterAll( () => {
			restoreSettings?.();
			restoreStaffNominationFee();
			// テストデータを削除し、指名料メタ・指名設定を元の状態へ復元してテスト間の状態漏れを防ぐ。
			if ( pricedMenuId ) {
				wpCliArgs( [ 'post', 'delete', pricedMenuId, '--force' ], {
					stdio: 'ignore',
				} );
				pricedMenuId = '';
			}
			// 共有スタッフの指名料メタを元へ戻す（他 spec への状態リーク防止）。
			restoreStaffNominationFee();
		} );

		// @title #317: 指名ONとOFFの確認画面の料金比較
		test( '#317: 指名ONとOFFの確認画面の料金比較', async ( { page } ) => {
			await test.step( '#317: 指名OFF: 確認画面に基本料金・合計が表示され、指名料は表示されない', async () => {
				// 指名機能を OFF（自動割り当て）にする。
				// @step 管理画面でスタッフ指名を使わない設定にしておく
				setStaffEnabled( false );

				// @step ログインせずに予約ページを開き、「Priced Menu 317」の「予約する」ボタンを押して、空きのある日と最初の時間枠を選び、確認画面へ進む
				await gotoConfirmScreen( page );

				// 「サービス基本料金」行が表示される（本不具合の本丸）。
				// @check 確認画面に「サービス基本料金」の行が1行だけ表示され、5,000 と出ている
				const baseRow = summaryRowByTitle( page, LABEL_BASE );
				await expect( baseRow ).toHaveCount( 1 );
				await expect( baseRow ).toBeVisible();
				// 基本料金 5,000 が表示される。
				await expect( baseRow ).toContainText( '5,000' );

				// 「基本料金合計」行が表示される。
				// @check 「基本料金合計」の行が1行だけ（二重にならず）表示され、5,000 と出ている
				const totalRow = summaryRowByTitle( page, LABEL_TOTAL );
				await expect( totalRow ).toHaveCount( 1 ); // ← 二重表示でないこと（厳密に 1 行）
				await expect( totalRow ).toBeVisible();
				await expect( totalRow ).toContainText( '5,000' );

				// 「指名料」行は表示されない（指名OFFのため）。
				// @check 「指名料」の行は表示されない
				await expect(
					summaryRowByTitle( page, LABEL_NOMINATION )
				).toHaveCount( 0 );

				// スクリーンショット（指名OFFの確認画面・料金欄）。
				await page.screenshot( {
					path: '/tmp/vkbm-shots/pr317-after-confirm-staff-off.png',
					fullPage: true,
				} );
			} );
			await test.step( '#317: 指名ON: 確認画面に基本料金・指名料・合計がすべて表示される（デグレ確認）', async () => {
				// 指名機能を ON にする。
				// @step 管理画面でスタッフ指名を使う設定にしておく
				setStaffEnabled( true );

				// @step ログインせずに予約ページを開き、「Priced Menu 317」の「予約する」ボタンを押して、空きのある日と最初の時間枠を選び、確認画面へ進む
				await gotoConfirmScreen( page );

				// 「サービス基本料金」行が表示される。
				// @check 確認画面に「サービス基本料金」の行が1行だけ表示され、5,000 と出ている
				const baseRow = summaryRowByTitle( page, LABEL_BASE );
				await expect( baseRow ).toHaveCount( 1 );
				await expect( baseRow ).toBeVisible();
				await expect( baseRow ).toContainText( '5,000' );

				// 「指名料」行が表示され、指名料 1,500 が出る（価格計算の回帰確認）。
				// @check 「指名料」の行が1行だけ表示され、1,500 と出ている
				const nominationRow = summaryRowByTitle(
					page,
					LABEL_NOMINATION
				);
				await expect( nominationRow ).toHaveCount( 1 );
				await expect( nominationRow ).toBeVisible();
				await expect( nominationRow ).toContainText( '1,500' );

				// 「基本料金合計」行が表示される（1 行のみ＝二重表示でない）。
				// 合計は 基本料金 5,000 ＋ 指名料 1,500 = 6,500（価格計算の回帰確認）。
				// @check 「基本料金合計」の行が1行だけ表示され、6,500 と出ている
				const totalRow = summaryRowByTitle( page, LABEL_TOTAL );
				await expect( totalRow ).toHaveCount( 1 );
				await expect( totalRow ).toBeVisible();
				await expect( totalRow ).toContainText( '6,500' );

				// スクリーンショット（指名ONの確認画面・料金欄）。
				await page.screenshot( {
					path: '/tmp/vkbm-shots/pr317-after-confirm-staff-on.png',
					fullPage: true,
				} );
			} );
		} );
	} );
} );
test.describe( '複数人料金 #503', () => {
	/**
	 * issue #503: 複数人一括予約で、予約画面と確認画面の「基本料金合計」を揃える
	 *
	 * 検証内容:
	 * - 料金区分なし・指名料あり・2名: 予約画面の見出し「サービス基本料金（¥15,000 × 2名）」、
	 *   小計 ¥30,000、合計 ¥36,000 が人数変更でその場で変わり、確認画面と一致する。
	 *   確認画面の内訳（合計以外の行）を足すと合計になる。合計の行に aria-live / aria-atomic が付く。
	 * - 料金区分あり（大人・子供）＋指名: 予約画面の区分ごとの行と合計が確認画面と一致し、
	 *   区分入力欄の下の「合計（Total）」は出ない。
	 * - 複数人一括予約を使わないメニュー: 見出しに「× 1名」が付かず、金額も従来どおり。
	 *
	 * テストデータ:
	 * - 専用スタッフ（指名料 6,000）と当月＋翌月のシフト、メニュー A / B / C を beforeAll で作成し、
	 *   afterAll で予約 → シフト → メニュー → スタッフの順に削除する
	 *   （予約が残るとスタッフ削除ガードで止まる事例 #491 があるため、予約から先に消す）。
	 * - メニューは専用スタッフだけを担当させ、タイトルに固有の接頭辞を付けて他 spec と干渉しないようにする。
	 * - 予約は確定させない（確認画面まで）。
	 */

	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E503';
	const BASE_PRICE = 15000;
	const NOMINATION_FEE = 6000;
	const ADULT_PRICE = 5000;
	const CHILD_PRICE = 3000;

	let restoreSettings: ( () => void ) | undefined;
	let staffId = '';
	let menuA = ''; // 料金区分なし・複数人一括予約あり
	let menuB = ''; // 料金区分あり（大人・子供）・複数人一括予約あり
	let menuC = ''; // 複数人一括予約なし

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
	 * 専用スタッフ（指名料あり）を作成する。
	 *
	 * @return スタッフの post ID
	 */
	function seedStaff(): string {
		return insertAndGetId(
			`
		$id = wp_insert_post( array(
			'post_type'   => 'vkbm_resource',
			'post_status' => 'publish',
			'post_title'  => '${ PREFIX } Staff X',
		) );
		if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
		update_post_meta( $id, '_vkbm_nomination_fee', ${ NOMINATION_FEE } );
		echo $id;
	`,
			'Staff'
		);
	}

	/**
	 * サービスメニューを作成し、専用スタッフを割り当てる。
	 *
	 * @param title      メニュー名
	 * @param multiGuest 複数人一括予約を許可するか
	 * @param withTiers  料金区分（大人・子供）を設定するか
	 * @return メニューの post ID
	 */
	function seedMenu(
		title: string,
		multiGuest: boolean,
		withTiers: boolean
	): string {
		const multiLines = multiGuest
			? `update_post_meta( $id, '_vkbm_allow_multiple_guests', 1 );
		   update_post_meta( $id, '_vkbm_max_capacity', 6 );`
			: '';
		const tierLines = withTiers
			? `update_post_meta( $id, '_vkbm_price_tiers', array(
			array( 'label' => '大人', 'price' => ${ ADULT_PRICE } ),
			array( 'label' => '子供', 'price' => ${ CHILD_PRICE } ),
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
		update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( staffId ) } ) );
		update_post_meta( $id, '_vkbm_base_price', ${ BASE_PRICE } );
		update_post_meta( $id, '_vkbm_duration_minutes', 60 );
		${ multiLines }
		${ tierLines }
		echo $id;
	`,
			title
		);
	}

	/**
	 * このspecで作ったデータを削除する（予約 → シフト → メニュー → スタッフの順）。
	 * 途中で失敗しても残りの削除を続けられるよう、PHP 側で1件ずつ処理する。
	 */
	function cleanupSeededData(): void {
		const staff = Number( staffId ) || 0;
		const menus = [ menuA, menuB, menuC ]
			.map( ( id ) => Number( id ) || 0 )
			.filter( Boolean );
		wpEvalPhp( `
		$staff = ${ staff };
		$menus = array( ${ menus.join( ', ' ) } );
		// 念のため、対象メニュー・スタッフに紐づく予約を先に削除する（スタッフ削除ガード対策）。
		$meta_or = array( 'relation' => 'OR' );
		if ( $menus ) {
			$meta_or[] = array( 'key' => '_vkbm_booking_service_id', 'value' => $menus, 'compare' => 'IN' );
		}
		if ( $staff ) {
			$meta_or[] = array( 'key' => '_vkbm_booking_resource_id', 'value' => $staff );
		}
		if ( count( $meta_or ) > 1 ) {
			$bookings = get_posts( array(
				'post_type'   => 'vkbm_booking',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => $meta_or,
			) );
			foreach ( $bookings as $bid ) { wp_delete_post( $bid, true ); }
		}
		// 専用スタッフのシフトを削除する。
		if ( $staff ) {
			$shifts = get_posts( array(
				'post_type'   => 'vkbm_shift',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => '_vkbm_shift_resource_id',
				'meta_value'  => $staff,
			) );
			foreach ( $shifts as $sid ) { wp_delete_post( $sid, true ); }
		}
		foreach ( $menus as $mid ) { wp_delete_post( $mid, true ); }
		if ( $staff ) { wp_delete_post( $staff, true ); }
		echo 'ok';
	` );
	}

	/**
	 * 予約ページでメニューを開き、空き日と最初の時間枠を選ぶ。
	 * スタッフはメニューの担当が1人だけなので自動で選ばれ、料金欄に指名料が出る。
	 *
	 * @param page   Playwright の Page
	 * @param menuId 対象メニューの post ID
	 */
	async function openMenuAndPickSlot( page: Page, menuId: string ) {
		// カレンダーの読み込み（calendar-meta）はページ表示直後に始まるため、
		// 取りこぼさないよう page.goto() より前に待ち受けを仕込み、後で await する。
		const calendarMetaResponse = page.waitForResponse(
			( res ) => /calendar-meta/.test( res.url() ),
			{ timeout: 15000 }
		);
		await page.goto( `/booking/?menu_id=${ menuId }` );
		await page.waitForLoadState( 'networkidle' );

		await selectAvailableCalendarDay( page, calendarMetaResponse );

		const slots = page.locator( '.vkbm-slot-list__item' );
		await slots.first().waitFor( { state: 'visible', timeout: 15000 } );
		await slots.first().click();

		// 料金欄が出るまで待つ。
		await page
			.locator( '.vkbm-plan-summary__pricing-row' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
	}

	/**
	 * 料金欄の行を「見出し」「金額（数値）」の配列で返す。
	 *
	 * @param page     Playwright の Page
	 * @param rowClass 行のセレクタ
	 * @return 見出しと金額の配列
	 */
	async function readRows(
		page: Page,
		rowClass: string
	): Promise< Array< { label: string; amount: number | null } > > {
		const texts = await page.locator( rowClass ).allInnerTexts();
		return texts.map( ( text ) => {
			const [ label, ...rest ] = text.split( '\n' );
			// 金額欄（2行目以降）の最初の「¥n,nnn」を数値にする。
			const match = rest.join( ' ' ).match( /¥\s*([\d,]+)/ );
			return {
				label: label.trim(),
				amount: match ? Number( match[ 1 ].replace( /,/g, '' ) ) : null,
			};
		} );
	}

	/**
	 * 予約画面から「予約に進む」で確認画面へ進み、サマリの表示を待つ。
	 *
	 * @param page Playwright の Page
	 */
	async function proceedToConfirm( page: Page ) {
		await page.locator( '.vkbm-plan-summary__action' ).first().click();
		await page.waitForLoadState( 'networkidle', { timeout: 15000 } );
		await page
			.locator( '.vkbm-confirm__summary' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
	}

	/**
	 * 確認画面の料金行（見出しに料金・指名料・合計を含む行）だけを取り出す。
	 *
	 * @param page Playwright の Page
	 * @return 料金行の見出しと金額
	 */
	async function readConfirmPriceRows( page: Page ) {
		const rows = await readRows( page, '.vkbm-confirm__summary-item' );
		// 金額を持つ行だけ（メニュー・人数・スタッフの行を除く）。
		return rows.filter( ( row ) => row.amount !== null );
	}

	test.describe( 'issue #503: 複数人一括予約の予約画面と確認画面の料金を揃える', () => {
		// 未ログインのまま確認画面まで進む（予約は確定しない）。
		test.use( { storageState: { cookies: [], origins: [] } } );

		test.beforeAll( () => {
			// サイト全体の指名機能を ON にする（終了時に元へ戻す）。
			restoreSettings = snapshotProviderSettings();
			// @step 管理画面でスタッフ指名を使う設定にしておく
			setStaffEnabled( true );

			// @step 指名料 6,000円のスタッフ「E2E503 Staff X」を作成し、今月と来月のシフトを登録しておく
			staffId = seedStaff();
			// 当月＋翌月のシフト（月境界でも空き枠が残るように両方）。
			for ( const { year, month } of getCurrentAndNextTokyoMonths() ) {
				createShiftForMonth( staffId, year, month );
			}
			// @step そのスタッフだけを担当にした基本料金 15,000円のメニューを3つ作成しておく（A: 複数人予約あり・料金区分なし、B: 複数人予約あり・大人 5,000円／子供 3,000円の区分あり、C: 複数人予約なし）
			menuA = seedMenu( `${ PREFIX } Menu A`, true, false );
			menuB = seedMenu( `${ PREFIX } Menu B`, true, true );
			menuC = seedMenu( `${ PREFIX } Menu C`, false, false );
		} );

		test.afterAll( () => {
			restoreSettings?.();
			// 片付けが例外で止まっても、指名機能の設定は必ず元へ戻す（次の spec への状態漏れ防止）。
			try {
				cleanupSeededData();
			} finally {
				restoreSettings?.();
			}
		} );

		// @title #503: 複数人・料金区分・単一人数の予約と確認の金額
		test( '#503: 複数人・料金区分・単一人数の予約と確認の金額', async ( {
			page,
		} ) => {
			await test.step( '#503: 料金区分なし・2名・指名料あり: 予約画面の小計・合計が人数でその場で変わり、確認画面と一致する', async () => {
				// @step ログインせずにメニュー A の予約ページを開き、空きのある日と最初の時間枠を選ぶ
				await openMenuAndPickSlot( page, menuA );

				const rowSelector = '.vkbm-plan-summary__pricing-row';

				// 1名: 見出しに「× 1名」が付き、合計は 15,000 + 6,000。
				// @check 1 名のとき、料金欄の見出しが「サービス基本料金（¥15,000 × 1名）」で、合計が ¥21,000 になっている
				await expect(
					page.locator( rowSelector ).first()
				).toContainText( 'サービス基本料金（¥15,000 × 1名）' );
				await expect(
					page.locator( rowSelector ).last()
				).toContainText( '¥21,000' );

				// 2名にする → 見出し・小計・合計がその場で変わる。
				// @step 人数を 2 にする
				await page.locator( '#vkbm-reservation-guests' ).fill( '2' );
				// @check その場で見出しが「サービス基本料金（¥15,000 × 2名）」・小計 ¥30,000・合計 ¥36,000 に変わる
				await expect(
					page.locator( rowSelector ).first()
				).toContainText( 'サービス基本料金（¥15,000 × 2名）' );
				await expect(
					page.locator( rowSelector ).first()
				).toContainText( '¥30,000' );
				await expect(
					page.locator( rowSelector ).last()
				).toContainText( '¥36,000' );

				// 合計の行（最後の行）に読み上げ用の属性が付く。
				const totalRow = page.locator( rowSelector ).last();
				// @check 最後の行が「基本料金合計」で、金額の変化が読み上げられる設定になっている
				await expect( totalRow ).toContainText( '基本料金合計' );
				await expect( totalRow ).toHaveAttribute(
					'aria-live',
					'polite'
				);
				await expect( totalRow ).toHaveAttribute(
					'aria-atomic',
					'true'
				);

				const reservationRows = await readRows( page, rowSelector );
				// @check 料金欄は「サービス基本料金（¥15,000 × 2名） ¥30,000」「指名料 ¥6,000」「基本料金合計 ¥36,000」の3行になっている
				expect( reservationRows ).toEqual( [
					{
						label: 'サービス基本料金（¥15,000 × 2名）',
						amount: 30000,
					},
					{ label: '指名料', amount: NOMINATION_FEE },
					{ label: '基本料金合計', amount: 36000 },
				] );

				// 確認画面: 予約画面と同じ行・金額になり、内訳を足すと合計になる。
				// @step 「予約に進む」ボタンを押して確認画面へ進む
				await proceedToConfirm( page );
				const confirmRows = await readConfirmPriceRows( page );
				// @check 確認画面の料金の行と金額が予約画面と同じで、内訳を足すと合計になる
				expect( confirmRows ).toEqual( reservationRows );
				const total = confirmRows[ confirmRows.length - 1 ];
				const sum = confirmRows
					.slice( 0, -1 )
					.reduce( ( acc, row ) => acc + ( row.amount ?? 0 ), 0 );
				expect( sum ).toBe( total.amount );
			} );
			await test.step( '#503: 料金区分あり（大人・子供）＋指名: 区分ごとの行と合計が確認画面と一致し、区分入力欄の下の合計は出ない', async () => {
				// @step ログインせずにメニュー B の予約ページを開き、空きのある日と最初の時間枠を選ぶ
				await openMenuAndPickSlot( page, menuB );

				// 大人2・子供1。
				// @step 大人を 2、子供を 1 にする
				await page.locator( '#vkbm-reservation-tier-0' ).fill( '2' );
				await page.locator( '#vkbm-reservation-tier-1' ).fill( '1' );

				const rowSelector = '.vkbm-plan-summary__pricing-row';
				// @check 料金欄が「大人（¥5,000 × 2名） ¥10,000」「子供（¥3,000 × 1名） ¥3,000」「指名料 ¥6,000」「基本料金合計 ¥19,000」になる
				await expect(
					page.locator( rowSelector ).last()
				).toContainText( '¥19,000' );

				const reservationRows = await readRows( page, rowSelector );
				expect( reservationRows ).toEqual( [
					{ label: '大人（¥5,000 × 2名）', amount: 10000 },
					{ label: '子供（¥3,000 × 1名）', amount: 3000 },
					{ label: '指名料', amount: NOMINATION_FEE },
					{ label: '基本料金合計', amount: 19000 },
				] );

				// 指名を使うメニューでは、区分入力欄の下の合計（指名料を含まない金額）は出ない。
				// @check 区分の入力欄の下に合計欄は出ない
				await expect(
					page.locator( '.vkbm-plan-summary__guest-tiers-total' )
				).toHaveCount( 0 );

				// 確認画面の区分の行・合計が予約画面と一致する。
				// @step 「予約に進む」ボタンを押して確認画面へ進む
				await proceedToConfirm( page );
				const confirmRows = await readConfirmPriceRows( page );
				// @check 確認画面の料金の行と金額が予約画面と同じになっている
				expect( confirmRows ).toEqual( reservationRows );
			} );
			await test.step( '#503: 複数人一括予約を使わないメニュー: 見出しに「× 1名」が付かず、金額も従来どおり', async () => {
				// @step ログインせずにメニュー C の予約ページを開き、空きのある日と最初の時間枠を選ぶ
				await openMenuAndPickSlot( page, menuC );

				const rowSelector = '.vkbm-plan-summary__pricing-row';
				// 人数欄は出ない。
				// @check 人数の入力欄は出ない
				await expect(
					page.locator( '#vkbm-reservation-guests' )
				).toHaveCount( 0 );

				const expected = [
					{ label: 'サービス基本料金', amount: BASE_PRICE },
					{ label: '指名料', amount: NOMINATION_FEE },
					{
						label: '基本料金合計',
						amount: BASE_PRICE + NOMINATION_FEE,
					},
				];
				const reservationRows = await readRows( page, rowSelector );
				// @check 料金欄が「サービス基本料金 ¥15,000」「指名料 ¥6,000」「基本料金合計 ¥21,000」で、見出しに「×」が付かない
				expect( reservationRows ).toEqual( expected );
				await expect(
					page.locator( rowSelector ).first()
				).not.toContainText( '×' );

				// @step 「予約に進む」ボタンを押して確認画面へ進む
				await proceedToConfirm( page );
				const confirmRows = await readConfirmPriceRows( page );
				// @check 確認画面の料金の行と金額が予約画面と同じになっている
				expect( confirmRows ).toEqual( expected );
			} );
		} );
	} );
} );
