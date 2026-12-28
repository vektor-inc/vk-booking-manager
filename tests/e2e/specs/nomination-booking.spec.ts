// @category 人数・定員・貸し切り
import { test, expect } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	getStaffId,
	getStaffEnabled,
	setStaffEnabled,
	createShiftForMonth,
	getCurrentAndNextTokyoMonths,
} from '../utils/helpers';
import { selectAvailableCalendarDay } from '../utils/calendar-helpers';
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

test.describe( 'issue #392 指名枠の定員', () => {
	const MENU_TITLE = 'Nomination Capacity Menu';
	const STAFF_B_TITLE = 'Nomination Capacity Staff B';
	const MENU_MAX_CAPACITY = 3;
	const MENU_BASE_PRICE = 1000;
	const STAFF_A_NOMINATION_FEE = 500;

	let originalStaffEnabled = true;
	let menuId = '';
	let staffAId = '';
	let staffBId = '';
	// seedBooking() で作成した予約の post ID。afterAll でスタッフより先に削除する。
	// スタッフの完全削除は、紐づく予約が残っているとブロックされるため（#473）。
	const seededBookingIds: string[] = [];

	/**
	 * 検証用の2人目のスタッフ（ガイドB）を作成する。同名スタッフがあれば作り直す（冪等）。
	 *
	 * @return 作成したスタッフの post ID（数値文字列）
	 */
	function seedStaffB(): string {
		const phpCode = `
		$existing = get_posts( array(
			'post_type'   => 'vkbm_resource',
			'post_status' => 'any',
			'title'       => '${ STAFF_B_TITLE }',
			'fields'      => 'ids',
			'numberposts' => -1,
		) );
		foreach ( $existing as $eid ) {
			wp_delete_post( $eid, true );
		}
		$staff_id = wp_insert_post( array(
			'post_type'   => 'vkbm_resource',
			'post_status' => 'publish',
			'post_title'  => '${ STAFF_B_TITLE }',
		) );
		if ( is_wp_error( $staff_id ) || ! $staff_id ) {
			echo 'Error: failed to create staff B';
			return;
		}
		echo $staff_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Staff B seeding failed: "${ result }"` );
		}
		return result;
	}

	/**
	 * 指名を使う検証用メニュー（定員3・複数人一括予約許可・ガイドA/B割当）を作成する。
	 * 同名メニューがあれば作り直す（冪等）。ガイドAに指名料（500）を設定する。
	 *
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedNominationMenu(): string {
		const phpCode = `
		$staff_a = ${ Number.parseInt( staffAId, 10 ) };
		$staff_b = ${ Number.parseInt( staffBId, 10 ) };

		update_post_meta( $staff_a, '_vkbm_nomination_fee', ${ STAFF_A_NOMINATION_FEE } );

		$existing = get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'title'       => '${ MENU_TITLE }',
			'fields'      => 'ids',
			'numberposts' => -1,
		) );
		foreach ( $existing as $eid ) {
			wp_delete_post( $eid, true );
		}
		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ MENU_TITLE }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create nomination menu';
			return;
		}
		// このメニューでは指名を使う（既定＝使う。_vkbm_disable_nomination は保存しない）。
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( (int) $staff_a, (int) $staff_b ) );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', 1 );
		update_post_meta( $menu_id, '_vkbm_max_capacity', ${ MENU_MAX_CAPACITY } );
		update_post_meta( $menu_id, '_vkbm_base_price', ${ MENU_BASE_PRICE } );
		update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Nomination menu seeding failed: "${ result }"` );
		}
		return result;
	}

	/**
	 * 指定スタッフ・日時に予約を1件シードするヘルパー（exclusive-booking.spec.ts と同じ手法）。
	 *
	 * @param staffId 担当スタッフの post ID（数値文字列）
	 * @param dateStr 予約日（YYYY-MM-DD）
	 * @param guests  予約人数
	 * @return 作成した予約の post ID（数値文字列）
	 */
	function seedBooking(
		staffId: string,
		dateStr: string,
		guests: number
	): string {
		const phpCode = `
		$booking_id = wp_insert_post( array(
			'post_type'   => 'vkbm_booking',
			'post_status' => 'publish',
			'post_title'  => 'Nomination Capacity E2E Booking',
		) );
		if ( is_wp_error( $booking_id ) || ! $booking_id ) {
			echo 'Error: failed to create booking';
			return;
		}
		update_post_meta( $booking_id, '_vkbm_booking_service_start', '${ dateStr } 09:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', '${ dateStr } 10:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_total_end', '${ dateStr } 10:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_resource_id', ${ Number.parseInt(
			staffId,
			10
		) } );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', ${ Number.parseInt(
			menuId,
			10
		) } );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		update_post_meta( $booking_id, '_vkbm_booking_guests', ${ guests } );
		echo $booking_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Booking seeding failed: "${ result }"` );
		}
		seededBookingIds.push( result );
		return result;
	}

	test.beforeAll( () => {
		// @step BM 設定で指名機能を有効にしておく
		originalStaffEnabled = getStaffEnabled();
		// サイト全体の指名機能をONにする（メニューは既定で指名を使う）。
		setStaffEnabled( true );

		// @step 管理画面で、既存のスタッフ（ガイドA。指名料 500円）と新しいスタッフ「Nomination Capacity Staff B」（ガイドB）を担当にした、指名を使うサービス「Nomination Capacity Menu」（基本料金 1,000円・所要時間60分・複数人の一括予約を許可・予約枠の定員3名）を作っておく
		staffAId = getStaffId();
		staffBId = seedStaffB();
		menuId = seedNominationMenu();

		// 以降のテストで使う来月分のシフトを、ここで両ガイド分まとめて作成しておく
		// （個別テスト内で作成すると、そのテストが失敗した場合に後続テストの前提が
		// 崩れてしまうため #392）。
		// @step 両ガイドに来月分のシフトを登録しておく
		const nextTokyoMonth = getCurrentAndNextTokyoMonths()[ 1 ];
		createShiftForMonth(
			staffAId,
			nextTokyoMonth.year,
			nextTokyoMonth.month
		);
		createShiftForMonth(
			staffBId,
			nextTokyoMonth.year,
			nextTokyoMonth.month
		);
	} );

	test.afterAll( () => {
		// スタッフより先に予約を削除する。紐づく予約が残っているとスタッフの
		// 完全削除がブロックされ、afterAll が失敗するため（#473）。
		if ( seededBookingIds.length > 0 ) {
			wpCliArgs( [ 'post', 'delete', ...seededBookingIds, '--force' ], {
				stdio: 'ignore',
			} );
			seededBookingIds.length = 0;
		}
		if ( menuId ) {
			wpCliArgs( [ 'post', 'delete', menuId, '--force' ], {
				stdio: 'ignore',
			} );
			menuId = '';
		}
		if ( staffBId ) {
			wpCliArgs( [ 'post', 'delete', staffBId, '--force' ], {
				stdio: 'ignore',
			} );
			staffBId = '';
		}
		if ( staffAId ) {
			wpEvalPhp(
				`delete_post_meta( ${ Number.parseInt(
					staffAId,
					10
				) }, '_vkbm_nomination_fee' );`
			);
		}
		setStaffEnabled( originalStaffEnabled );
	} );

	test( 'issue #392 / #440: 指名予約の人数上限・料金と複数人予約OFF', async ( {
		page,
	} ) => {
		await test.step( 'issue #392: 定員へのクランプと確認画面の料金', async () => {
			// @step ログアウトした状態で予約ページを開き、サービス「Nomination Capacity Menu」のカードの「予約に進む」を押す
			await page.goto( '/booking/' );
			await page.waitForLoadState( 'networkidle' );

			// メニューカードの予約ボタンをクリックする。
			const menuCard = page
				.locator( '.vkbm-menu-loop__item', { hasText: MENU_TITLE } )
				.first();
			await menuCard
				.locator( '.vkbm-menu-loop__button--reserve' )
				.first()
				.waitFor( { state: 'visible', timeout: 15000 } );
			const calendarMetaResponse = page.waitForResponse(
				( res ) => /calendar-meta/.test( res.url() ),
				{ timeout: 15000 }
			);
			await menuCard
				.locator( '.vkbm-menu-loop__button--reserve' )
				.first()
				.click();

			// このメニューは指名を使うため、スタッフ選択欄が表示される。ガイドAを指名する。
			// @check 選択欄がサービスとスタッフの2つ表示される
			const staffSelect = page.locator(
				'.vkbm-plan-summary__selectors select'
			);
			await expect
				.poll( async () => staffSelect.count(), { timeout: 15000 } )
				.toBe( 2 );
			// @step スタッフの選択欄でガイドAを指名し、カレンダーで空きのある日を選んで、最初の時間枠を選ぶ
			await staffSelect.nth( 1 ).selectOption( { value: staffAId } );

			await selectAvailableCalendarDay( page, calendarMetaResponse );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			const slots = page.locator( '.vkbm-slot-list__item' );
			await slots.first().waitFor( { state: 'visible', timeout: 15000 } );
			await slots.first().click();
			await expect( slots.first() ).toHaveClass( /is-selected/ );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			// 人数入力欄が表示され、3名まで入力できる。
			// @step 人数の欄に 3 を入れる
			const guestsInput = page.locator( '#vkbm-reservation-guests' );
			await guestsInput.waitFor( { state: 'visible', timeout: 15000 } );
			await guestsInput.fill( '3' );

			// @check 人数が 3 のまま入り、「予約に進む」ボタンが押せる
			await expect( guestsInput ).toHaveValue( '3' );

			const proceed = page
				.locator( '.vkbm-plan-summary__action' )
				.first();
			await expect( proceed ).toBeEnabled();

			// 4名を入力しても、定員（3）を超えた分は自動的にクランプされる
			// （app.js の onChange が maxSelectableGuests＝選択中スロットの remaining でクランプする）。
			// @step 人数の欄に 4 を入れる
			await guestsInput.fill( '4' );

			// @check 人数は定員の 3 に戻される
			await expect( guestsInput ).toHaveValue( '3' );

			// 予約内容確認へ進む。
			// @step 「予約に進む」を押す
			await proceed.click();
			await page.waitForLoadState( 'networkidle', { timeout: 15000 } );
			await expect(
				page.locator( '.vkbm-confirm__button' ).first()
			).toBeVisible();

			// 合計金額は 基本料金1000×3名 + 指名料500×1回 = 3500。
			// 指名料が人数分（500×3=1500）加算されていれば 4500 になるはずで、3500 と 4500 を
			// 区別することで「指名料は人数によらず1回だけ」を確認する。
			// @check 合計金額が「3,500」円（基本料金 1,000円×3名＋指名料 500円×1回）で、指名料を人数分足した「4,500」円にはなっていない
			await expect( page.locator( 'body' ) ).toContainText( '3,500' );
			await expect( page.locator( 'body' ) ).not.toContainText( '4,500' );
		} );
		await test.step( 'issue #440: 複数人予約OFFの人数入力', async () => {
			// @step ログアウトした状態で、サービス「Nomination No Multi Guests Menu」の予約画面を開く
			await page.goto( `/booking/?menu_id=${ noMultiGuestMenuId }` );
			await page.waitForLoadState( 'networkidle' );

			// このメニューは指名を使うため、スタッフ選択欄が表示される（自動割当＋指名スタッフ分）。
			// @check スタッフの指名欄を含む選択欄が表示される
			const staffSelect = page.locator(
				'.vkbm-plan-summary__selectors select'
			);
			await expect
				.poll( async () => staffSelect.count(), { timeout: 15000 } )
				.toBeGreaterThan( 0 );

			// @step 指名なしのまま、カレンダーで空きのある日を選び、最初の時間枠を選ぶ
			const calendarMetaResponse = page.waitForResponse(
				( res ) => /calendar-meta/.test( res.url() ),
				{ timeout: 15000 }
			);
			// 指名なし（自動割当）のまま進め、空いている日を選ぶ。
			await selectAvailableCalendarDay( page, calendarMetaResponse );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			const slots = page.locator( '.vkbm-slot-list__item' );
			await slots.first().waitFor( { state: 'visible', timeout: 15000 } );
			await slots.first().click();
			await expect( slots.first() ).toHaveClass( /is-selected/ );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			// 複数人一括予約が無効なため、人数入力欄自体が存在しない。
			// @check 人数の欄は表示されない
			await expect(
				page.locator( '#vkbm-reservation-guests' )
			).toHaveCount( 0 );

			// 予約内容確認へ進める（人数=1名固定として扱われる）。
			// @check 「予約に進む」ボタンが押せる
			const proceed = page
				.locator( '.vkbm-plan-summary__action' )
				.first();
			await expect( proceed ).toBeEnabled();
		} );
	} );

	test( 'issue #392: 指名枠の残数・催行状態抑止と満枠の選択不可', async ( {
		page,
	} ) => {
		await test.step( 'issue #392: 満枠の理由と選択不可', async () => {
			const nextTokyoMonth = getCurrentAndNextTokyoMonths()[ 1 ];
			const year = String( nextTokyoMonth.year );
			const month = String( nextTokyoMonth.month ).padStart( 2, '0' );
			// 他のテストと日付が競合しないよう別日（17日）を使う。両ガイドとも占有済みにする。
			const dateStr = `${ year }-${ month }-17`;
			// @step 来月17日の 9:00〜10:00 に、ガイドAへ3名、ガイドBへ1名の確定済みの予約を管理画面で入れておく
			seedBooking( staffAId, dateStr, MENU_MAX_CAPACITY );
			seedBooking( staffBId, dateStr, 1 );

			// @step ログアウトした状態で、サービス「Nomination Capacity Menu」の予約画面を開く
			await page.goto( `/booking/?menu_id=${ menuId }` );
			await page.waitForLoadState( 'networkidle' );

			await page.waitForSelector( '.vkbm-calendar', {
				state: 'visible',
				timeout: 15000,
			} );

			// 対象は翌月のため「次の月」を1回送ってから対象日（17日）を選ぶ。
			// @step カレンダーで「次の月」を押し、17日を選ぶ
			await page.getByRole( 'button', { name: '次の月' } ).click();
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );
			await page
				.locator( '.vkbm-calendar__day', {
					hasText: new RegExp( '^17$' ),
				} )
				.first()
				.click();
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			// #392: 「指名なし」の一覧で、両ガイドとも占有済みの09:00枠は
			// disabled で選択できない（表示文言は翻訳後だと「満枠」になるため、
			// ここでは可視・非活性の二値のみを検証し、文言自体はアサートしない）。
			// @check 両ガイドとも予約済みの時間枠が満枠として表示され、選べない
			const fullSlot = page
				.locator( '.vkbm-slot-list__item.is-full' )
				.first();
			await expect( fullSlot ).toBeVisible();
			await expect( fullSlot ).toBeDisabled();
		} );
		await test.step( 'issue #392: 残数・催行状態を表示しない', async () => {
			// #392: 指名を使うメニューでは「残 X / 満 Y」の数値バッジ・催行状態
			// （「開催決定」「あとN名で開催」）を表示しない。
			// #392: ただし「満枠（Fully booked）」ラベル自体は残数の数値を含まない
			// 二値表示のため、他クラスと区別して「数値バッジ（--full・--closed 修飾子が付かない方）」
			// だけが無いことを確認する（満枠ラベル自体は次のテストで別途確認する）。
			// @check 時間枠の一覧に「残 X / 満 Y」のような残数の表示も、「開催決定」「あとN名で開催」のような催行状態の表示も出ない
			await expect(
				page.locator(
					'.vkbm-slot-list__remaining:not(.vkbm-slot-list__remaining--full):not(.vkbm-slot-list__remaining--closed)'
				)
			).toHaveCount( 0 );
			await expect(
				page.locator( '.vkbm-slot-list__fulfillment' )
			).toHaveCount( 0 );
		} );
		await test.step( 'issue #1378: 定員1名でも満枠を選べない', async () => {
			// 後続のテストが同じメニューを使うため、変えた設定は必ず元に戻す。
			const updateMenu = ( capacity: number, noNomination: boolean ) =>
				wpEvalPhp( `
					update_post_meta( ${ Number( menuId ) }, '_vkbm_max_capacity', ${ capacity } );
					${
						noNomination
							? `update_post_meta( ${ Number(
									menuId
							  ) }, '_vkbm_disable_nomination', 1 );`
							: `delete_post_meta( ${ Number(
									menuId
							  ) }, '_vkbm_disable_nomination' );`
					}
					// 空き枠は5分間キャッシュされるため、メニューを保存し直して作り直させる。
					wp_update_post( array( 'ID' => ${ Number( menuId ) } ) );
				` );
			try {
				// @step サービスの定員を1名に変え、指名を使う場合と使わない場合のそれぞれで、同じ来月17日を選ぶ
				for ( const noNomination of [ false, true ] ) {
					updateMenu( 1, noNomination );
					await page.goto( `/booking/?menu_id=${ menuId }` );
					await page
						.getByRole( 'button', { name: '次の月' } )
						.click();
					await expect(
						page.locator( '.vkbm-calendar__spinner' )
					).toHaveCount( 0 );
					await page
						.locator( '.vkbm-calendar__day', { hasText: /^17$/ } )
						.first()
						.click();

					// @check 予約が入っている 9:00 の枠は「満枠」と表示されて選べず、空いている 10:00 の枠は選べる
					const slotAt = ( time: string ) =>
						page.locator( '.vkbm-slot-list__item', {
							hasText: `${ time } -`,
						} );
					await expect( slotAt( '09:00' ) ).toHaveText( /満枠/ );
					await expect( slotAt( '09:00' ) ).toBeDisabled();
					await expect( slotAt( '10:00' ) ).not.toHaveText( /満枠/ );
					await expect( slotAt( '10:00' ) ).toBeEnabled();
				}
			} finally {
				updateMenu( MENU_MAX_CAPACITY, false );
			}
		} );
	} );

	/**
	 * issue #440 完了条件5：指名を使うメニューでも、複数人一括予約が無効な場合は
	 * 予約画面に人数入力欄（#vkbm-reservation-guests）が表示されない。
	 *
	 * app.js の allowMultipleGuests 判定（currentMenu.meta._vkbm_allow_multiple_guests の
	 * 真偽値のみ）は #392 の時点で指名可否を条件に含めておらず、この完了条件自体は
	 * 本 issue の修正対象ではない（既存の正しい挙動の回帰確認）。
	 */

	let originalStaffEnabledForGuestsInput = true;
	let noMultiGuestMenuId = '';

	/**
	 * 指名を使い、複数人一括予約を許可しない検証用メニューを作成する（冪等）。
	 * グローバルセットアップで用意済みのスタッフ（既にシフトが入っている）を割り当てる。
	 *
	 * @param staffId 割り当てるスタッフの post ID（数値文字列）
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedNominationMenuWithoutMultiGuests( staffId: string ): string {
		const title = 'Nomination No Multi Guests Menu';
		const phpCode = `
			$existing = get_posts( array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'any',
				'title'       => '${ title }',
				'fields'      => 'ids',
				'numberposts' => -1,
			) );
			foreach ( $existing as $eid ) {
				wp_delete_post( $eid, true );
			}
			$menu_id = wp_insert_post( array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
				'post_title'  => '${ title }',
			) );
			if ( is_wp_error( $menu_id ) || ! $menu_id ) {
				echo 'Error: failed to create menu';
				return;
			}
			// このメニューでは指名を使う（既定＝使う。_vkbm_disable_nomination は保存しない）。
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( ${ Number.parseInt(
				staffId,
				10
			) } ) );
			update_post_meta( $menu_id, '_vkbm_base_price', 1000 );
			update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
			// 複数人一括予約は許可しない（メタ自体を保存しない＝既定 false）。
			echo $menu_id;
		`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Menu seeding failed: "${ result }"` );
		}
		return result;
	}

	test.beforeAll( () => {
		// @step BM 設定で指名機能と予約枠の定員を有効にし、複数人の一括予約の設定は外しておく
		originalStaffEnabledForGuestsInput = getStaffEnabled();
		setStaffEnabled( true );
		wpEvalPhp( `
			$s = get_option( 'vkbm_provider_settings', array() );
			$s['slot_capacity_enabled'] = 1;
			unset( $s['multiple_guests_enabled'] );
			update_option( 'vkbm_provider_settings', $s );
		` );
		// グローバルセットアップ済みのスタッフ（当月・翌月分のシフト入り）を再利用する。
		// @step 管理画面で、既存のスタッフを担当にした、指名を使い複数人の一括予約を許可しないサービス「Nomination No Multi Guests Menu」（基本料金 1,000円・所要時間60分）を作っておく
		const staffId = getStaffId();
		noMultiGuestMenuId = seedNominationMenuWithoutMultiGuests( staffId );
	} );

	test.afterAll( () => {
		if ( noMultiGuestMenuId ) {
			wpCliArgs( [ 'post', 'delete', noMultiGuestMenuId, '--force' ], {
				stdio: 'ignore',
			} );
			noMultiGuestMenuId = '';
		}
		setStaffEnabled( originalStaffEnabledForGuestsInput );
	} );
} );
test.describe( 'issue #393 最低申し込み人数', () => {
	const MENU_TITLE = 'Nomination Min Guests Menu';
	const MENU_MAX_CAPACITY = 3;
	const MENU_MIN_GUESTS = 2;
	const MENU_BASE_PRICE = 1000;

	let originalStaffEnabled = true;
	let staffId = '';
	let menuId = '';

	/**
	 * 検証用メニューを作成する。同名メニューがあれば作り直す（冪等）。
	 *
	 * @param title               メニュータイトル
	 * @param useNomination       指名を使うメニューにするか（false なら _vkbm_disable_nomination を立てる）
	 * @param allowMultipleGuests 複数人一括予約を許可するか
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedMenu(
		title: string,
		useNomination: boolean,
		allowMultipleGuests: boolean
	): string {
		const disableNominationLine = useNomination
			? ''
			: `update_post_meta( $menu_id, '_vkbm_disable_nomination', true );`;
		const allowMultiLine = allowMultipleGuests
			? `update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', 1 );`
			: '';
		const phpCode = `
		$staff_id = ${ Number.parseInt( staffId, 10 ) };

		$existing = get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'title'       => '${ title }',
			'fields'      => 'ids',
			'numberposts' => -1,
		) );
		foreach ( $existing as $eid ) {
			wp_delete_post( $eid, true );
		}
		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ title }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create menu';
			return;
		}
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_max_capacity', ${ MENU_MAX_CAPACITY } );
		update_post_meta( $menu_id, '_vkbm_min_capacity', ${ MENU_MIN_GUESTS } );
		update_post_meta( $menu_id, '_vkbm_base_price', ${ MENU_BASE_PRICE } );
		update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
		${ allowMultiLine }
		${ disableNominationLine }
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error(
				`Menu seeding failed ("${ title }"): "${ result }"`
			);
		}
		return result;
	}

	test.describe( 'issue #393: 指名を使うメニューの最低申し込み人数（受付制限）', () => {
		test.beforeAll( () => {
			// @step 管理画面で指名機能を ON にし、予約枠の定員 3・最低申し込み人数 2 の指名メニューを作り、スタッフの来月のシフトを登録しておく
			originalStaffEnabled = getStaffEnabled();
			// サイト全体の指名機能をONにする（メニューは既定で指名を使う）。
			setStaffEnabled( true );
			wpEvalPhp(
				`$s = get_option( 'vkbm_provider_settings', array() ); $s['slot_capacity_enabled'] = 1; update_option( 'vkbm_provider_settings', $s );`
			);

			staffId = getStaffId();
			menuId = seedMenu( MENU_TITLE, true, true );

			// 以降のテストで使う来月分のシフトを作成しておく。
			const nextTokyoMonth = getCurrentAndNextTokyoMonths()[ 1 ];
			createShiftForMonth(
				staffId,
				nextTokyoMonth.year,
				nextTokyoMonth.month
			);
		} );

		test.afterAll( () => {
			[ menuId ].forEach( ( id ) => {
				if ( id ) {
					wpCliArgs( [ 'post', 'delete', id, '--force' ], {
						stdio: 'ignore',
					} );
				}
			} );
			setStaffEnabled( originalStaffEnabled );
		} );

		test( 'フロント: 指名を使う・最低申し込み人数2のメニューで、申込人数の下限・初期値が2になり案内文が出る', async ( {
			page,
		} ) => {
			// @step メニュー「Nomination Min Guests Menu」を選んだ状態の予約ページを開き、空きのある日と最初の時間枠を選ぶ
			await page.goto( `/booking/?menu_id=${ menuId }` );
			await page.waitForLoadState( 'networkidle' );

			const calendarMetaResponse = page.waitForResponse(
				( res ) => /calendar-meta/.test( res.url() ),
				{ timeout: 15000 }
			);
			await selectAvailableCalendarDay( page, calendarMetaResponse );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			const slots = page.locator( '.vkbm-slot-list__item' );
			await slots.first().waitFor( { state: 'visible', timeout: 15000 } );
			await slots.first().click();
			await expect( slots.first() ).toHaveClass( /is-selected/ );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );

			const guestsInput = page.locator( '#vkbm-reservation-guests' );
			await guestsInput.waitFor( { state: 'visible', timeout: 15000 } );

			// @check 人数の入力欄の初期値と下限が 2 になっている
			// #393: 初期値・下限が最低申し込み人数（2）に合わせて補正されるため、
			// 複数人一括予約メニューの既定初期値である1にはならない。
			await expect( guestsInput ).toHaveValue(
				String( MENU_MIN_GUESTS )
			);
			await expect( guestsInput ).toHaveAttribute(
				'min',
				String( MENU_MIN_GUESTS )
			);

			// @step 人数を 1 にしようとする
			// 1名にしようとしても、onChange のクランプにより下限未満へは下がらない。
			await guestsInput.fill( '1' );

			// @check 人数は 2 のまま下がらない
			await expect( guestsInput ).toHaveValue(
				String( MENU_MIN_GUESTS )
			);

			// @check 人数欄の下に「〜からのお申し込みです」の案内が出て、「以上にしてください」の警告は出ていない
			// #393: 常時案内文（buildNominationMinGuestsHint()。状態に依存しない中立の文言。
			// 植草レビュー指摘を受け、命令形のエラー・警告文言（buildNominationMinGuestsMessage()）
			// とは別の文言になっている）。要素を特定して照合し、無関係な箇所に当たって
			// 検証が素通りしないようにする。
			const guestsHint = page.locator( '#vkbm-reservation-guests-hint' );
			await expect( guestsHint ).toBeVisible();
			await expect( guestsHint ).toContainText( 'からのお申し込みです' );
			await expect( guestsHint ).not.toContainText(
				'以上にしてください'
			);

			// @check 「予約へ進む」ボタンが押せる
			// 下限どおり（2名）なら「予約へ進む」が有効になる。
			const proceed = page
				.locator( '.vkbm-plan-summary__action' )
				.first();
			await expect( proceed ).toBeEnabled();
		} );

		// #393: slotBelowNominationMinGuests（選択中スロットの残り人数が最低申し込み人数に満たない枠で
		// 「この時間帯は最低人数を受け付けられません」を表示する分岐）の e2e ケースは、意図的に用意していない。
		//
		// 実装（app.js の slotBelowNominationMinGuests）そのものは、#392 より前に入って枠を部分的に
		// 消費している予約が残っている場合の防御として正しく、サーバー側の判定とも矛盾しない。
		// 削除の理由は「不要な分岐だから」ではなく、e2e で新規データからこの状態を再現できないため
		// （安藤レビュー指摘）。
		//
		// 指名を使うメニューの枠は #392 以降「満席か空きか」の二値になっている
		// （nomination-booking.spec.ts の
		// 「REST: 定員はスタッフ1人あたり。「指名なし」の予約も1組で占有し、定員未達でも相乗りさせない」を参照。
		// 1件でも予約が入った時点でその枠の remaining は 0 になり、「定員3 − 予約2 = 残り1」のような
		// 中間状態は新規シードでは作れない）。そのため e2e で新しく seedBooking() のような予約を
		// シードしても、maxSelectableGuests は 0（満枠）になるだけで、意図した
		// 「残り1名（最低申し込み人数2未満）」の状態には到達しない。
		// この分岐が実際に到達し得るのは、#392 より前に保存され、枠を部分的に消費したまま残っている
		// 旧データに対してのみである。
	} );
} );
