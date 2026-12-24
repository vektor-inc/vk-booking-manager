// @category 予約画面・カレンダー
import { snapshotServicePeriodState } from '../utils/service-period-state';
import { test, expect } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	loginAsAdmin,
	getStaffId,
	setAdminBlockEditorPreferences,
} from '../utils/helpers';
test.describe.serial( '提供期間の編集画面（#972）', () => {
	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E972-service-period-editor';

	let summerMenuId = '';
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

		// @step 提供期間が未設定の編集用プランを作成しておく
		const staffId = getStaffId();
		summerMenuId = createMenu( `${ PREFIX } Summer Plan`, staffId, '' );
	} );

	test.afterAll( () => {
		try {
			cleanupSeededData();
		} finally {
			restoreState?.();
		}
	} );

	// @title #972 提供期間の保存と390pxで開き直した配置
	test( '#972 提供期間の保存と390pxで開き直した配置', async ( { page } ) => {
		test.setTimeout( 120000 );
		await test.step( '#972 逆転エラー・終了案内・保存', async () => {
			setAdminBlockEditorPreferences();
			// @step 管理者でログインし、「E2E972 Summer Plan」の編集画面を開く
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ summerMenuId }&action=edit`
			);

			const field = page.locator( '#vkbm-service-period-field' );
			const startInput = page.locator(
				'#vkbm_service_menu_service_period_start'
			);
			const endInput = page.locator(
				'#vkbm_service_menu_service_period_end'
			);
			const error = page.locator( '#vkbm-service-period-error' );
			await field.waitFor( { state: 'attached', timeout: 15000 } );

			// @check 「提供期間」の欄が「予約可能日」の欄のすぐ上にある
			await expect( field ).toBeVisible();
			await expect(
				field.locator( 'xpath=following-sibling::tr[1]' )
			).toContainText( '予約可能日' );

			// @step 開始日に来月 20 日、終了日に来月 10 日（開始日より前）を入力する
			await startInput.fill( periodEndIso );
			await endInput.fill( periodStartIso );
			// @check 「終了日は開始日と同じか、それより後の日を選んでください。」が表示され、終了日が入力エラーの状態になる
			await expect( error ).toBeVisible();
			await expect( error ).toHaveText(
				'終了日は開始日と同じか、それより後の日を選んでください。'
			);
			await expect( endInput ).toHaveAttribute( 'aria-invalid', 'true' );
			await expect( endInput ).toHaveAttribute( 'min', periodEndIso );

			// @step 開始日を来月 10 日、終了日を来月 20 日に直す
			await startInput.fill( periodStartIso );
			await endInput.fill( periodEndIso );
			// @check エラーの文が消える
			await expect( error ).toBeHidden();
			await expect( endInput ).not.toHaveAttribute(
				'aria-invalid',
				'true'
			);

			// @step 終了日を昨日の日付にする
			await endInput.fill( endedIso );
			// @check 「この期間は終了しています。」の案内が出る
			await expect(
				page.locator( '#vkbm-service-period-ended' )
			).toBeVisible();
			await expect(
				page.locator( '#vkbm-service-period-ended' )
			).toContainText( 'この期間は終了しています。' );

			// @step 終了日を来月 20 日に戻し、更新ボタンを押して保存する
			await endInput.fill( periodEndIso );
			await page.locator( '.editor-post-publish-button' ).click();
			// @check 開始日・終了日が保存される
			await expect
				.poll(
					() =>
						wpCliArgs(
							[
								'post',
								'meta',
								'get',
								summerMenuId,
								'_vkbm_service_period_start',
							],
							{ stdio: 'pipe' }
						),
					{ timeout: 20000 }
				)
				.toBe( periodStartIso );
			expect(
				wpCliArgs(
					[
						'post',
						'meta',
						'get',
						summerMenuId,
						'_vkbm_service_period_end',
					],
					{ stdio: 'pipe' }
				)
			).toBe( periodEndIso );
		} );
		await test.step( '#972 390pxで開き直し縦積みを確認', async () => {
			// @step 幅 390px のスマートフォン幅で、管理者として「E2E972 Summer Plan」の編集画面を開く
			await page.setViewportSize( { width: 390, height: 844 } );
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ summerMenuId }&action=edit`
			);
			await page
				.locator( '#vkbm-service-period-field' )
				.waitFor( { state: 'attached', timeout: 15000 } );
			const startBox = await page
				.locator( '#vkbm_service_menu_service_period_start' )
				.boundingBox();
			const endBox = await page
				.locator( '#vkbm_service_menu_service_period_end' )
				.boundingBox();
			// @check 開始日と終了日が2段に分かれ、左端の位置が同じ
			expect( startBox ).not.toBeNull();
			expect( endBox ).not.toBeNull();
			expect( endBox!.y ).toBeGreaterThan(
				startBox!.y + startBox!.height - 1
			);
			expect( Math.abs( endBox!.x - startBox!.x ) ).toBeLessThanOrEqual(
				1
			);
			// @check 横にはみ出して横スクロールが出ていない
			const overflow = await page.evaluate(
				() =>
					document.documentElement.scrollWidth -
					document.documentElement.clientWidth
			);
			expect( overflow ).toBeLessThanOrEqual( 0 );
		} );
	} );
} );
test.describe.serial( '単日プランの編集画面（#1083）', () => {
	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E1083-service-period-editor';

	let adminMenuId = '';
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
	 * メタの値を読む。
	 *
	 * @param postId post ID
	 * @param key    メタキー
	 * @return 保存値（無ければ空文字）
	 */
	function getMeta( postId: string, key: string ): string {
		return wpEvalPhp(
			`echo (string) get_post_meta( ${ Number(
				postId
			) }, '${ key }', true );`
		).trim();
	}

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
		// @step 期間のままで「予約可能日」が平日のみのプラン「E2E1083 Admin Plan」（編集画面の確認用）を作る
		adminMenuId = createMenu(
			`${ PREFIX } Admin Plan`,
			staffId,
			`'_vkbm_reservation_day_type' => 'weekday'`
		);
	} );

	test.afterAll( () => {
		try {
			cleanupSeededData();
		} finally {
			restoreState?.();
		}
	} );

	// @title #1083 単日の切り替え・保存と空欄保存時の保持
	test( '#1083 単日の切り替え・保存と空欄保存時の保持', async ( {
		page,
	} ) => {
		test.setTimeout( 120000 );
		await test.step( '#1083 単日の切り替え・保存・再表示', async () => {
			setAdminBlockEditorPreferences();
			// @step 管理者でログインし、「E2E1083 Admin Plan」の編集画面を開く
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ adminMenuId }&action=edit`
			);
			await page
				.locator( '#vkbm-service-period-field' )
				.waitFor( { state: 'attached', timeout: 15000 } );

			const rangeRadio = page.getByRole( 'radio', {
				name: '期間（開始日〜終了日）',
			} );
			const singleRadio = page.getByRole( 'radio', { name: '1日のみ' } );
			const endInput = page.locator(
				'#vkbm_service_menu_service_period_end'
			);
			const rangeHelp = page.locator( '#vkbm-service-period-range-help' );
			const singleHelp = page.locator(
				'#vkbm-service-period-single-help'
			);
			const dayRow = page.locator( '#vkbm-reservation-day-field' );

			// @check 「期間（開始日〜終了日）」が選ばれ、終了日の入力欄・期間の説明文・「予約可能日」の行が見えている
			await expect( rangeRadio ).toBeChecked();
			await expect( endInput ).toBeVisible();
			await expect( rangeHelp ).toBeVisible();
			await expect( dayRow ).toBeVisible();
			await expect( singleHelp ).toBeHidden();

			// @step 「1日のみ」を選ぶ
			await singleRadio.check();
			// @check 終了日の入力欄・期間の説明文・「予約可能日」の行が画面から消え（CSS で打ち消されず実際に非表示）、開催時刻の案内が出る
			await expect( endInput ).toBeHidden();
			await expect(
				page.locator( '.vkbm-service-period-end-group' )
			).toHaveCSS( 'display', 'none' );
			await expect( rangeHelp ).toBeHidden();
			await expect( dayRow ).toBeHidden();
			await expect( singleHelp ).toBeVisible();
			await expect( singleHelp ).toHaveText(
				'開催時刻は「固定開始時刻」で指定してください。'
			);
			// @check 開催日の入力欄の読み上げ名が「開催日」になる
			await expect(
				page.locator( '#vkbm_service_menu_service_period_start' )
			).toHaveAttribute( 'aria-label', '開催日' );

			// @step 開催日に来月の最初の土曜日を入れて、更新ボタンで保存する
			await page
				.locator( '#vkbm_service_menu_service_period_start' )
				.fill( eventIso );
			await page.locator( '.editor-post-publish-button' ).click();
			// @check モードが「1日のみ」、開始日と終了日の両方に開催日が保存される
			await expect
				.poll(
					() => getMeta( adminMenuId, '_vkbm_service_period_mode' ),
					{
						timeout: 20000,
					}
				)
				.toBe( 'single' );
			expect( getMeta( adminMenuId, '_vkbm_service_period_start' ) ).toBe(
				eventIso
			);
			expect( getMeta( adminMenuId, '_vkbm_service_period_end' ) ).toBe(
				eventIso
			);

			// @step 編集画面を開き直す
			await page.reload();
			await page
				.locator( '#vkbm-service-period-field' )
				.waitFor( { state: 'attached', timeout: 15000 } );
			// @check 「1日のみ」が選ばれ、開催日が残り、「予約可能日」の行は出ていない
			await expect( singleRadio ).toBeChecked();
			await expect(
				page.locator( '#vkbm_service_menu_service_period_start' )
			).toHaveValue( eventIso );
			await expect( dayRow ).toBeHidden();
			await expect( endInput ).toBeHidden();

			// @step 「期間（開始日〜終了日）」に切り替える（保存はしない）
			await rangeRadio.check();
			// @check 終了日の入力欄（開催日と同じ日付）と「予約可能日」の行が、また表示される
			await expect( endInput ).toBeVisible();
			await expect( endInput ).toHaveValue( eventIso );
			await expect( dayRow ).toBeVisible();
			await expect( singleHelp ).toBeHidden();
		} );
		await test.step( '#1083 開催日を空にして保存', async () => {
			// @step 保存しなかった期間への切り替えを破棄し、保存済みの単日設定を開き直す
			await page.reload();
			const startInput = page.locator(
				'#vkbm_service_menu_service_period_start'
			);
			await startInput.waitFor( { state: 'attached', timeout: 15000 } );
			// @step 開催日を空にして、更新ボタンで保存する
			await startInput.fill( '' );
			await page.locator( '.editor-post-publish-button' ).click();
			// @check 保存後、エディターの上部に「有効な開催日を入力して、もう一度保存してください。提供期間は前回の設定のままです。」と出る
			await expect(
				page
					.getByText(
						'有効な開催日を入力して、もう一度保存してください。提供期間は前回の設定のままです。'
					)
					.first()
			).toBeVisible( { timeout: 20000 } );
			// @check 開始日・終了日・モードは前回の値のまま
			expect( getMeta( adminMenuId, '_vkbm_service_period_start' ) ).toBe(
				eventIso
			);
			expect( getMeta( adminMenuId, '_vkbm_service_period_end' ) ).toBe(
				eventIso
			);
			expect( getMeta( adminMenuId, '_vkbm_service_period_mode' ) ).toBe(
				'single'
			);
			// @step 編集画面を開き直す
			await page.reload();
			// @check 開催日の入力欄に前回の開催日が残っている
			await expect(
				page.locator( '#vkbm_service_menu_service_period_start' )
			).toHaveValue( eventIso, { timeout: 15000 } );
		} );
	} );
} );
