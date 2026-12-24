// @category 予約画面・カレンダー
import { snapshotServicePeriodState } from '../utils/service-period-state';
import { test, expect } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	loginAsAdmin,
	getStaffId,
} from '../utils/helpers';
test.describe.serial( '提供期間の管理一覧（#972）', () => {
	// テストデータの識別用接頭辞（他 spec のデータと区別する）。
	const PREFIX = 'E2E972-service-period-admin-list';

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

		// @step 昨日で終了した終了日だけのプランを作成しておく
		const staffId = getStaffId();
		createMenu(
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

	// @title 管理画面のメニュー一覧の「提供期間／予約可能日」列（期間と予約可能日を1つの列に出し、指定がなければ出さず、日付が途中で割れない）
	test( '管理画面のサービスメニュー一覧の「提供期間／予約可能日」列は、期間と予約可能日をまとめて出し、指定がなければ出さず、幅 960px・1280px で日付が途中で割れず列からはみ出さない', async ( {
		page,
	} ) => {
		// @step 管理者としてログインする
		await loginAsAdmin( page );

		// @step 期間と予約可能日の両方があるプラン・予約可能日だけのプラン・どちらも無いプランを作る（「Ended Plan」は終了日だけ）
		const staffId = getStaffId();
		createMenu(
			`${ PREFIX } Both Plan`,
			staffId,
			`'_vkbm_service_period_start' => '${ periodStartIso }', '_vkbm_service_period_end' => '${ periodEndIso }', '_vkbm_reservation_day_type' => 'weekday'`
		);
		createMenu(
			`${ PREFIX } DayOnly Plan`,
			staffId,
			`'_vkbm_reservation_day_type' => 'weekend'`
		);
		createMenu( `${ PREFIX } Empty Plan`, staffId, '' );

		// 期待する行: タイトル、日付の数、予約可能日の文言（無ければ null）、ダッシュだけか
		const targets = [
			{
				title: `${ PREFIX } Both Plan`,
				dates: 2,
				dayLabel: '平日限定',
				dash: false,
			},
			{
				title: `${ PREFIX } DayOnly Plan`,
				dates: 0,
				dayLabel: '土日限定',
				dash: false,
			},
			{
				title: `${ PREFIX } Ended Plan`,
				dates: 1,
				dayLabel: null,
				dash: false,
			},
			{
				title: `${ PREFIX } Empty Plan`,
				dates: 0,
				dayLabel: null,
				dash: true,
			},
		];
		for ( const width of [ 960, 1280 ] ) {
			// @step 幅 ${ width }px でサービスメニューの一覧を開く
			await page.setViewportSize( { width, height: 720 } );
			await page.goto( '/wp-admin/edit.php?post_type=vkbm_service_menu' );
			await expect(
				page.locator( 'th#vkbm_reservation_day_type' )
			).toBeVisible( { timeout: 15000 } );
			// @check 「提供期間」の単独の列は無くなり、見出しは「提供期間」「予約可能日」の2行になる
			await expect(
				page.locator( 'th#vkbm_service_period' )
			).toHaveCount( 0 );
			const headerText = await page
				.locator( 'th#vkbm_reservation_day_type' )
				.evaluate( ( th ) =>
					th.innerHTML.replace( /<[^>]*sorted[^>]*>/g, '' )
				);
			expect( headerText ).toContain( '提供期間 <br>予約可能日' );

			for ( const target of targets ) {
				const row = page.locator( 'tbody#the-list tr' ).filter( {
					has: page.locator(
						`a.row-title:text-is("${ target.title }")`
					),
				} );
				const cell = row.locator(
					'td.column-vkbm_reservation_day_type'
				);
				const dateParts = cell.locator( '.vkbm-service-period__date' );
				await expect( dateParts ).toHaveCount( target.dates, {
					timeout: 15000,
				} );
				// @check 統合列に、期間があれば期間・予約可能日があれば予約可能日が出て、指定が無い側は出ない。両方無ければ「—」だけ（${ target.title }）
				if ( target.dayLabel ) {
					await expect( cell ).toContainText( target.dayLabel );
				} else if ( target.dates > 0 ) {
					await expect( cell ).not.toContainText( '平日限定' );
					await expect( cell ).not.toContainText( '土日限定' );
				}
				if ( target.dash ) {
					await expect( cell ).toHaveText( '—' );
				} else {
					await expect( cell ).not.toHaveText( '—' );
				}
				if ( target.title.endsWith( 'Both Plan' ) ) {
					// @check 期間と予約可能日の両方があるときは「開始日〜」「終了日」「予約可能日」の3行で、期間が上・予約可能日が下になる
					const lines = await cell.evaluate( ( td ) =>
						td.innerHTML
							.split( /<br\s*\/?>/ )
							.map( ( l ) => l.replace( /<[^>]*>/g, '' ).trim() )
					);
					expect( lines.length ).toBe( 3 );
					expect( lines[ 0 ] ).toMatch( /〜$/ );
					expect( lines[ 2 ] ).toBe( '平日限定' );
				}
				// @check 統合列の各日付は1行に収まり（日付の途中で改行されない）、列の右端を超えて隣の列に重ならない（${ target.title }）
				for ( let i = 0; i < target.dates; i++ ) {
					const measured = await dateParts
						.nth( i )
						.evaluate( ( el ) => {
							const lineHeight = parseFloat(
								getComputedStyle( el ).lineHeight
							);
							const rect = el.getBoundingClientRect();
							const cellRect = el
								.closest( 'td' )!
								.getBoundingClientRect();
							return {
								lines: Math.max(
									el.getClientRects().length,
									Math.round( rect.height / lineHeight )
								),
								spill: rect.right - cellRect.right,
							};
						} );
					expect( measured.lines, `${ width }px` ).toBe( 1 );
					expect(
						measured.spill,
						`${ width }px`
					).toBeLessThanOrEqual( 0 );
				}
			}
		}
	} );
	// @title 管理画面のメニュー一覧の日付（英語表示でも列からはみ出さない）
	test( '管理者の言語が英語のとき、サービスメニュー一覧の統合列の日付は空白の位置で折り返し、幅 960px・1280px で列からはみ出さず隣の列に重ならない', async ( {
		page,
	} ) => {
		// @step 管理者としてログインする
		await loginAsAdmin( page );

		// @step 一番長い英語の日付（September 30, 2026）になる期間のプランを作り、日付の書式を「F j, Y」にして、管理者の表示言語だけを英語にする（サイトの言語は日本語のまま）
		createMenu(
			`${ PREFIX } English Plan`,
			getStaffId(),
			`'_vkbm_service_period_start' => '2026-09-30', '_vkbm_service_period_end' => '2027-09-30'`
		);
		try {
			wpEvalPhp( `update_option( 'date_format', 'F j, Y' ); echo 'ok';` );
			wpCliArgs( [
				'user',
				'meta',
				'update',
				'admin',
				'locale',
				'en_US',
			] );
			for ( const width of [ 960, 1280 ] ) {
				// @step 幅 ${ width }px でサービスメニューの一覧を開く
				await page.setViewportSize( { width, height: 720 } );
				await page.goto(
					'/wp-admin/edit.php?post_type=vkbm_service_menu'
				);
				const row = page.locator( 'tbody#the-list tr' ).filter( {
					has: page.locator(
						`a.row-title:text-is("${ PREFIX } English Plan")`
					),
				} );
				const cell = row.locator(
					'td.column-vkbm_reservation_day_type'
				);
				await expect(
					cell.locator( '.vkbm-service-period__date' )
				).toHaveCount( 2, { timeout: 15000 } );
				await expect( cell ).toContainText( 'September 30, 2026' );
				// @check 英語の日付は、列の右端を超えず（隣の列に重ならず）、空白の位置で折り返される（${ width }px）
				const spill = await cell
					.locator( '.vkbm-service-period__date' )
					.evaluateAll( ( els ) => {
						const cellRight = els[ 0 ]
							.closest( 'td' )!
							.getBoundingClientRect().right;
						return els.map( ( el ) =>
							Math.max(
								...Array.from( el.getClientRects() ).map(
									( r ) => r.right - cellRight
								)
							)
						);
					} );
				for ( const value of spill ) {
					expect( value, `${ width }px` ).toBeLessThanOrEqual( 0 );
				}
			}
		} finally {
			restoreState?.();
		}
	} );
	// @title 管理画面のメニュー一覧の片側だけの期間（「から」「まで」が途中で割れない）
	test( '開始日だけ・終了日だけの提供期間は、日付の書式が「Y年n月j日」でも「F j, Y」でも、「から」「まで」の語の途中で改行されない（幅 783px・960px・1280px）', async ( {
		page,
	} ) => {
		// @step 管理者としてログインする
		await loginAsAdmin( page );

		// @step 開始日だけのプランと終了日だけのプランを作る
		const staffId = getStaffId();
		createMenu(
			`${ PREFIX } From Plan`,
			staffId,
			`'_vkbm_service_period_start' => '2036-12-10'`
		);
		createMenu(
			`${ PREFIX } Until Plan`,
			staffId,
			`'_vkbm_service_period_end' => '2036-12-20'`
		);
		try {
			for ( const dateFormat of [ 'Y年n月j日', 'F j, Y' ] ) {
				// @step 日付の書式を「${ dateFormat }」にする
				wpEvalPhp(
					`update_option( 'date_format', ${ JSON.stringify(
						dateFormat
					) } ); echo 'ok';`
				);
				for ( const width of [ 783, 960, 1280 ] ) {
					// @step 幅 ${ width }px でサービスメニューの一覧を開く
					await page.setViewportSize( { width, height: 720 } );
					await page.goto(
						'/wp-admin/edit.php?post_type=vkbm_service_menu'
					);
					for ( const [ name, word ] of [
						[ 'From Plan', 'から' ],
						[ 'Until Plan', 'まで' ],
					] ) {
						const cell = page
							.locator( 'tbody#the-list tr' )
							.filter( {
								has: page.locator(
									`a.row-title:text-is("${ PREFIX } ${ name }")`
								),
							} )
							.locator( 'td.column-vkbm_reservation_day_type' );
						await expect(
							cell.locator( '.vkbm-service-period__date' )
						).toHaveCount( 1, { timeout: 15000 } );
						// @check 「${ word }」は1行に収まり、語の途中で改行されない（${ dateFormat }・${ width }px）
						const result = await cell.evaluate( ( td, target ) => {
							const walker = document.createTreeWalker(
								td,
								NodeFilter.SHOW_TEXT
							);
							const tops: number[] = [];
							let found = false;
							let node = walker.nextNode();
							while ( node ) {
								const text = node.textContent || '';
								const at = text.indexOf( target );
								if ( at >= 0 ) {
									found = true;
									for ( let i = 0; i < target.length; i++ ) {
										const range = document.createRange();
										range.setStart( node, at + i );
										range.setEnd( node, at + i + 1 );
										tops.push(
											Math.round(
												range.getBoundingClientRect()
													.top
											)
										);
									}
								}
								node = walker.nextNode();
							}
							return { found, tops };
						}, word );
						expect( result.found ).toBe( true );
						expect(
							new Set( result.tops ).size,
							`${ dateFormat } ${ width }px ${ word }`
						).toBe( 1 );
						// @check 片側だけの期間には強制改行（br）が入らない（${ dateFormat }・${ width }px）。折り返しは日付と「${ word }」の境目だけに任せる
						await expect(
							cell.locator( '.vkbm-service-period-list br' )
						).toHaveCount( 0 );
					}
				}
			}
		} finally {
			restoreState?.();
		}
	} );
} );
