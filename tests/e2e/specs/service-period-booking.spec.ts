// @category 予約画面・カレンダー
import { snapshotServicePeriodState } from '../utils/service-period-state';
import { test, expect, type Page } from '@playwright/test';
import { wpEvalPhp, getStaffId } from '../utils/helpers';
test.describe.serial( '提供期間の予約画面（#972）', () => {
	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E972-service-period-booking';

	let summerMenuId = '';
	let endedMenuId = '';
	// 来月の 10 日・20 日（サイトのタイムゾーン。Y-m-d）と、来月の年月の表示用。
	let periodStartIso = '';
	let periodEndIso = '';
	let endedIso = '';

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
	 * このspecで作ったプランを接頭辞を手がかりに削除する。
	 */
	function cleanupSeededData(): void {
		wpEvalPhp( `
		$prefix = '${ PREFIX }';
		foreach ( get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'numberposts' => -1,
			's'           => $prefix,
		) ) as $p ) {
			if ( 0 === strpos( $p->post_title, $prefix ) ) { wp_delete_post( $p->ID, true ); }
		}
		echo 'ok';
	` );
	}

	/**
	 * プランを作る。
	 *
	 * @param title   プラン名
	 * @param staffId 担当スタッフの post ID
	 * @param meta    追加で保存する提供期間のメタ（PHP の配列リテラルの中身）
	 * @return 作成した post ID
	 */
	function createMenu(
		title: string,
		staffId: string,
		meta: string
	): string {
		return insertAndGetId(
			`
		$id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ title }',
		) );
		if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
		update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( staffId ) } ) );
		update_post_meta( $id, '_vkbm_base_price', 5000 );
		update_post_meta( $id, '_vkbm_duration_minutes', 60 );
		foreach ( array( ${ meta } ) as $key => $value ) { update_post_meta( $id, $key, $value ); }
		echo $id;
	`,
			title
		);
	}

	let restoreState: ( () => void ) | undefined;
	test.beforeAll( () => {
		restoreState = snapshotServicePeriodState();
		// 来月の 10 日・20 日と、昨日の日付（サイトのタイムゾーン）を求める。
		const dates = wpEvalPhp( `
			$tz   = wp_timezone();
			$next = new DateTimeImmutable( 'first day of next month', $tz );
			$yest = ( new DateTimeImmutable( 'today', $tz ) )->modify( '-1 day' );
			echo $next->format( 'Y-m-' ) . '10,' . $next->format( 'Y-m-' ) . '20,' . $yest->format( 'Y-m-d' );
		` )
			.trim()
			.split( ',' );
		[ periodStartIso, periodEndIso, endedIso ] = dates;

		// @step 来月10日〜20日の提供期間があるプランと、昨日で終了したプランを作成しておく
		const staffId = getStaffId();
		summerMenuId = createMenu(
			`${ PREFIX } Summer Plan`,
			staffId,
			`'_vkbm_service_period_start' => '${ periodStartIso }', '_vkbm_service_period_end' => '${ periodEndIso }'`
		);
		endedMenuId = createMenu(
			`${ PREFIX } Ended Plan`,
			staffId,
			`'_vkbm_service_period_end' => '${ endedIso }'`
		);
	} );

	test.afterAll( () => {
		try {
			cleanupSeededData();
		} finally {
			restoreState?.();
		}
	} );

	// @title #972 期間境界と終了済みメニューの選択肢除外
	test( '#972 期間境界と終了済みメニューの選択肢除外', async ( { page } ) => {
		test.setTimeout( 120000 );
		await test.step( '#972 開始月・期間境界・枠表示', async () => {
			// @step 予約ページを「E2E972 Summer Plan」を選んだ状態で開く
			await page.goto( `/booking/?menu_id=${ summerMenuId }` );
			await page.waitForSelector( '.vkbm-calendar', {
				state: 'visible',
				timeout: 15000,
			} );
			await page
				.locator( '.vkbm-calendar__spinner' )
				.waitFor( { state: 'detached', timeout: 15000 } )
				.catch( () => undefined );

			// 来月の n 日のボタン（前後の月の日は除く）。
			const dayButton = ( day: number ) =>
				page
					.locator(
						'.vkbm-calendar__day:not(.vkbm-calendar__day--muted)'
					)
					.filter( {
						has: page.locator( '.vkbm-calendar__day-label', {
							hasText: new RegExp( `^${ day }$` ),
						} ),
					} );

			// @check カレンダーが来月（提供期間の開始日の月）で開いている
			const [ yearText, monthText ] = periodStartIso.split( '-' );
			await expect(
				page.locator( '.vkbm-calendar__current' )
			).toContainText(
				new RegExp(
					`${ yearText }.*${ Number( monthText ) }|${ Number(
						monthText
					) }.*${ yearText }`
				)
			);

			// @check 開始日の前日（9 日）は選べず、開始日（10 日）と終了日（20 日）は選べ、終了日の翌日（21 日）は選べない
			await expect( dayButton( 10 ) ).toBeEnabled( { timeout: 15000 } );
			await expect( dayButton( 20 ) ).toBeEnabled();
			await expect( dayButton( 9 ) ).toBeDisabled();
			await expect( dayButton( 21 ) ).toBeDisabled();

			// @step 開始日（10 日）を押す
			await dayButton( 10 ).click();
			// @check 時間枠の一覧が表示される
			await expect(
				page.locator( '.vkbm-slot-list button' ).first()
			).toBeVisible( { timeout: 15000 } );
		} );
		await test.step( '#972 選択中メニューを残し終了メニューを除外', async () => {
			const menuSelect = page.locator( 'select' ).filter( {
				has: page.locator( 'option', {
					hasText: `${ PREFIX } Summer Plan`,
				} ),
			} );
			await expect( menuSelect.first() ).toBeVisible( {
				timeout: 15000,
			} );
			// @check 選択中のメニューは選択肢に残り、昨日で提供期間が終わった「E2E972 Ended Plan」は選択肢に出ない
			await expect(
				menuSelect.first().locator( 'option', {
					hasText: `${ PREFIX } Summer Plan`,
				} )
			).toHaveCount( 1 );
			await expect(
				menuSelect.first().locator( 'option', {
					hasText: `${ PREFIX } Ended Plan`,
				} )
			).toHaveCount( 0 );
		} );
	} );
	// @title メニュー一覧の提供期間表示と終了済みメニューの除外
	test( '期間を設定したメニューには「提供期間」が出て、終了済みのメニューは一覧に出ない', async ( {
		page,
	} ) => {
		// @step 予約ページを開く
		await page.goto( '/booking/' );
		// @check 「E2E972 Summer Plan」が一覧に出て、カードに「提供期間」の項目がある
		const summerCard = page
			.locator( '.vkbm-menu-loop__item' )
			.filter( { hasText: `${ PREFIX } Summer Plan` } );
		await expect( summerCard.first() ).toBeVisible( { timeout: 15000 } );
		await expect( summerCard.first() ).toContainText( '提供期間' );
		// @step 幅 390px のスマートフォン幅にする
		await page.setViewportSize( { width: 390, height: 844 } );
		// @check カードの「提供期間」の日付は、日付の途中で改行されない（各日付が1行のまま収まる）
		const dateParts = summerCard
			.first()
			.locator( '.vkbm-service-period__date' );
		await expect( dateParts ).toHaveCount( 2 );
		for ( let i = 0; i < 2; i++ ) {
			const lineCount = await dateParts.nth( i ).evaluate( ( el ) => {
				const lineHeight = parseFloat(
					getComputedStyle( el ).lineHeight
				);
				const rects = Array.from( el.getClientRects() );
				return Math.max(
					rects.length,
					Math.round( el.getBoundingClientRect().height / lineHeight )
				);
			} );
			expect( lineCount ).toBe( 1 );
		}
		await page.setViewportSize( { width: 1280, height: 720 } );
		// @check 昨日で提供期間が終わった「E2E972 Ended Plan」は一覧に出ない
		await expect(
			page
				.locator( '.vkbm-menu-loop__item' )
				.filter( { hasText: `${ PREFIX } Ended Plan` } )
		).toHaveCount( 0 );

		// @step 終了済みの「E2E972 Ended Plan」を指定したリンクで予約ページを開く
		await page.goto( `/booking/?menu_id=${ endedMenuId }` );
		// @check 「このメニューの提供期間は終了しています。別のメニューを選んでください。」の案内が出て、選べる日がない
		await expect(
			page.getByText(
				'このメニューの提供期間は終了しています。別のメニューを選んでください。'
			)
		).toBeVisible( { timeout: 15000 } );
		await expect(
			page.locator( '.vkbm-calendar__day--available' )
		).toHaveCount( 0 );
	} );
} );
test.describe.serial( '単日プランの予約画面（#1083）', () => {
	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E1083-service-period-booking';

	let singleMenuId = '';
	let twoSlotMenuId = '';
	let rangeMenuId = '';
	// 来月の最初の土曜日（Y-m-d）と、表示用の文字列（年あり・年なし）。
	let eventIso = '';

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
	 * この spec で作ったプランを接頭辞を手がかりに削除する。
	 */
	function cleanupSeededData(): void {
		wpEvalPhp( `
		$prefix = '${ PREFIX }';
		foreach ( get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'numberposts' => -1,
			's'           => $prefix,
		) ) as $p ) {
			if ( 0 === strpos( $p->post_title, $prefix ) ) { wp_delete_post( $p->ID, true ); }
		}
		echo 'ok';
	` );
	}

	/**
	 * 時間枠で予約するプランを作る。
	 *
	 * @param title   プラン名
	 * @param staffId 担当スタッフの post ID
	 * @param meta    追加で保存するメタ（PHP の配列リテラルの中身）
	 * @return 作成した post ID
	 */
	function createMenu(
		title: string,
		staffId: string,
		meta: string
	): string {
		return insertAndGetId(
			`
		$id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ title }',
		) );
		if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
		update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( staffId ) } ) );
		update_post_meta( $id, '_vkbm_base_price', 5000 );
		update_post_meta( $id, '_vkbm_duration_minutes', 60 );
		foreach ( array( ${ meta } ) as $key => $value ) { update_post_meta( $id, $key, $value ); }
		echo $id;
	`,
			title
		);
	}

	/**
	 * 予約ページを、指定したメニューを選んだ状態で開き、カレンダーの読み込みを待つ。
	 *
	 * @param page   Playwright のページ
	 * @param menuId 選ぶメニューの post ID
	 */
	async function openBookingWithMenu( page: Page, menuId: string ) {
		await page.goto( `/booking/?menu_id=${ menuId }` );
		await page.waitForSelector( '.vkbm-calendar', {
			state: 'visible',
			timeout: 15000,
		} );
		await page
			.locator( '.vkbm-calendar__spinner' )
			.waitFor( { state: 'detached', timeout: 15000 } )
			.catch( () => undefined );
	}

	/**
	 * 表示中の月の n 日のボタン（前後の月の日は除く）。
	 *
	 * @param page Playwright のページ
	 * @param day  日
	 */
	const dayButton = ( page: Page, day: number ) =>
		page
			.locator( '.vkbm-calendar__day:not(.vkbm-calendar__day--muted)' )
			.filter( {
				has: page.locator( '.vkbm-calendar__day-label', {
					hasText: new RegExp( `^${ day }$` ),
				} ),
			} );

	let restoreState: ( () => void ) | undefined;
	test.beforeAll( () => {
		restoreState = snapshotServicePeriodState();
		// 来月の最初の土曜日と、その表示用の文字列（サイトのタイムゾーン・日本語）を求める。
		const values = wpEvalPhp( `
			$tz  = wp_timezone();
			$sat = ( new DateTimeImmutable( 'first day of next month', $tz ) )->modify( '-1 day' )->modify( 'next saturday' );
			echo $sat->format( 'Y-m-d' ) . '|' . wp_date( 'Y年n月j日（D）', $sat->getTimestamp() ) . '|' . wp_date( 'n月j日（D）', $sat->getTimestamp() );
		` )
			.trim()
			.split( '|' );
		[ eventIso ] = values;

		cleanupSeededData();
		const staffId = getStaffId();
		// @step 1日のみ（開催日は来月の最初の土曜日）・固定開始時刻 13:00 の1件・「予約可能日」は平日のみのプラン「E2E1083 Single Plan」を作る
		singleMenuId = createMenu(
			`${ PREFIX } Single Plan`,
			staffId,
			`'_vkbm_service_period_mode' => 'single', '_vkbm_service_period_start' => '${ eventIso }', '_vkbm_service_period_end' => '${ eventIso }', '_vkbm_reservation_day_type' => 'weekday', '_vkbm_fixed_start_times' => array( '13:00' )`
		);
		// @step 同じ条件で固定開始時刻が 13:00 と 15:00 の2件のプラン「E2E1083 Two Slot Plan」を作る
		twoSlotMenuId = createMenu(
			`${ PREFIX } Two Slot Plan`,
			staffId,
			`'_vkbm_service_period_mode' => 'single', '_vkbm_service_period_start' => '${ eventIso }', '_vkbm_service_period_end' => '${ eventIso }', '_vkbm_reservation_day_type' => 'weekday', '_vkbm_fixed_start_times' => array( '13:00', '15:00' )`
		);
		// @step 対照として、期間（開始日＝終了日＝開催日）・「予約可能日」が平日のみのプラン「E2E1083 Range Plan」を作る
		rangeMenuId = createMenu(
			`${ PREFIX } Range Plan`,
			staffId,
			`'_vkbm_service_period_mode' => 'range', '_vkbm_service_period_start' => '${ eventIso }', '_vkbm_service_period_end' => '${ eventIso }', '_vkbm_reservation_day_type' => 'weekday', '_vkbm_fixed_start_times' => array( '13:00' )`
		);
	} );

	test.afterAll( () => {
		try {
			cleanupSeededData();
		} finally {
			restoreState?.();
		}
	} );

	// @title 予約画面での開催日と時間枠の自動選択
	test( '1日のみのメニューを選ぶと開催日が選ばれ、時間枠が1つならその枠も選ばれ、平日のみの「予約可能日」は効かない', async ( {
		page,
	} ) => {
		const eventDay = Number( eventIso.split( '-' )[ 2 ] );
		const [ yearText, monthText ] = eventIso.split( '-' );

		// @step 予約ページを「E2E1083 Single Plan」を選んだ状態で開く
		await openBookingWithMenu( page, singleMenuId );
		// @check カレンダーが開催日の月で開き、開催日（土曜日）が選ばれている
		await expect( page.locator( '.vkbm-calendar__current' ) ).toContainText(
			new RegExp(
				`${ yearText }.*${ Number( monthText ) }|${ Number(
					monthText
				) }.*${ yearText }`
			)
		);
		await expect( dayButton( page, eventDay ) ).toHaveClass(
			/vkbm-calendar__day--selected/,
			{ timeout: 15000 }
		);
		await expect( dayButton( page, eventDay ) ).toBeEnabled();
		// @check 13:00 の時間枠だけが出て、選ばれた状態（aria-pressed="true"）になっている
		const slots = page.locator( '.vkbm-slot-list__item' );
		await expect( slots ).toHaveCount( 1, { timeout: 15000 } );
		await expect( slots.first() ).toContainText( '13:00' );
		await expect( slots.first() ).toHaveAttribute( 'aria-pressed', 'true' );
		await expect( slots.first() ).toHaveClass( /is-selected/ );

		// @step 固定開始時刻が 13:00 と 15:00 の2件の「E2E1083 Two Slot Plan」で予約ページを開く
		await openBookingWithMenu( page, twoSlotMenuId );
		// @check 開催日は選ばれているが、時間枠は2つとも選ばれていない
		await expect( dayButton( page, eventDay ) ).toHaveClass(
			/vkbm-calendar__day--selected/,
			{ timeout: 15000 }
		);
		await expect( slots ).toHaveCount( 2, { timeout: 15000 } );
		await expect(
			page.locator( '.vkbm-slot-list__item[aria-pressed="true"]' )
		).toHaveCount( 0 );

		// @step 対照として、期間（開始日＝終了日＝開催日）の「E2E1083 Range Plan」で予約ページを開く
		await openBookingWithMenu( page, rangeMenuId );
		// @check 「予約可能日」が平日のみのため、土曜日の開催日は選べない（従来どおり）
		await expect( page.locator( '.vkbm-calendar__current' ) ).toContainText(
			new RegExp(
				`${ yearText }.*${ Number( monthText ) }|${ Number(
					monthText
				) }.*${ yearText }`
			),
			{ timeout: 15000 }
		);
		await expect( dayButton( page, eventDay ) ).toBeDisabled( {
			timeout: 15000,
		} );
	} );

	// @title 予約画面でメニューのカードから選んだときの自動選択
	test( 'メニュー一覧のカードから1日のみのメニューを選んでも、開催日と1つだけの時間枠が選ばれる', async ( {
		page,
	} ) => {
		const eventDay = Number( eventIso.split( '-' )[ 2 ] );
		// @step 予約ページを開き、「E2E1083 Single Plan」のカードの予約ボタンを押す
		await page.goto( '/booking/' );
		const singleCard = page
			.locator( '.vkbm-menu-loop__item' )
			.filter( { hasText: `${ PREFIX } Single Plan` } )
			.first();
		await expect( singleCard ).toBeVisible( { timeout: 15000 } );
		await singleCard
			.locator( 'a, button' )
			.filter( { hasText: /予約/ } )
			.first()
			.click();
		await page.waitForSelector( '.vkbm-calendar', {
			state: 'visible',
			timeout: 15000,
		} );
		// @check 開催日が選ばれ、13:00 の時間枠が選ばれている
		await expect( dayButton( page, eventDay ) ).toHaveClass(
			/vkbm-calendar__day--selected/,
			{ timeout: 15000 }
		);
		await expect(
			page.locator( '.vkbm-slot-list__item[aria-pressed="true"]' )
		).toContainText( '13:00', { timeout: 15000 } );
	} );
} );
