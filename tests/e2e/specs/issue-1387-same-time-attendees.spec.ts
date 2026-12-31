// @category 予約の確定・確認・キャンセル
import { test, expect, Page, Request } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	loginAsAdmin,
	getServiceMenuId,
} from '../utils/helpers';
import { checkConfirmConsents } from '../utils/consent-helpers';

const baseUrl = process.env.WP_BASE_URL || 'http://localhost:8889';
const username = `user_same_time_${ Date.now() }`;
const password = 'TestPassword123!';
const brother = '11111111-1111-4111-8111-111111111111';
const sister = '22222222-2222-4222-8222-222222222222';
let userId = 0;
let menuId = 0;
let originalSettings = '';
let originalCapacity = '';

// URL が対象メニューの時間枠カレンダー（calendar-meta）の取得なら、対象の年月を返す。
// REST の URL は /wp-json/ 形式と ?rest_route= 形式の両方があり、宿泊用の lodging-calendar-meta は含めない。
const getCalendarMetaMonth = ( url: string ) => {
	const { pathname, searchParams } = new URL( url );
	const route = searchParams.get( 'rest_route' ) || pathname;
	if (
		! route.replace( /\/$/, '' ).endsWith( '/vkbm/v1/calendar-meta' ) ||
		searchParams.get( 'menu_id' ) !== String( menuId )
	) {
		return null;
	}
	return {
		year: Number( searchParams.get( 'year' ) ),
		month: Number( searchParams.get( 'month' ) ),
	};
};

// 対象メニューの calendar-meta の通信を記録し、月の空き状況が画面に出るまで待てるようにする。
// クリック前の通信も取りこぼさないよう、画面を開く前に呼ぶ。
const watchCalendarMeta = ( page: Page ) => {
	const requests: Request[] = [];
	const finished = new Set< Request >();
	const onRequest = ( request: Request ) => {
		if ( getCalendarMetaMonth( request.url() ) ) {
			requests.push( request );
		}
	};
	const onFinished = ( request: Request ) => finished.add( request );
	page.on( 'request', onRequest );
	page.on( 'requestfinished', onFinished );
	page.on( 'requestfailed', onFinished );

	return {
		// 指定した月（省略時はアプリが最後に取得した月）の取得と描画を待ち、その年月を返す。
		async waitForMonth( expected?: { year: number; month: number } ) {
			let settled: Request | undefined;
			await expect( async () => {
				// 途中で条件が変わって取り直すことがあるため、常に最後の取得を待つ。
				const latest = requests[ requests.length - 1 ];
				expect( latest ).toBeDefined();
				if ( expected ) {
					expect( getCalendarMetaMonth( latest.url() ) ).toEqual(
						expected
					);
				}
				expect( finished.has( latest ) ).toBe( true );
				// 通信の完了後、画面への反映が終わると読み込み中の表示が消える。
				// 表示が出る前の素通りを防ぐため、通信の完了を確かめた後に見る。
				await expect(
					page.locator( '.vkbm-calendar__spinner' )
				).toHaveCount( 0, { timeout: 1000 } );
				expect( requests[ requests.length - 1 ] ).toBe( latest );
				settled = latest;
			} ).toPass( { timeout: 60000 } );
			// 取得に失敗した月を「空きなし」と取り違えない。
			expect( ( await settled!.response() )?.status() ).toBe( 200 );
			return getCalendarMetaMonth( settled!.url() )!;
		},
		stop() {
			page.off( 'request', onRequest );
			page.off( 'requestfinished', onFinished );
			page.off( 'requestfailed', onFinished );
		},
	};
};

const selectSlot = async (
	page: Page,
	expectBrother = false,
	// 空き状況を待ち始める直前に呼ぶ。応答を遅らせるテストが保留を解くために使う。
	onCalendarWait?: () => Promise< void >
) => {
	const calendarMeta = watchCalendarMeta( page );
	await page.goto( `${ baseUrl }/booking/` );
	await page.waitForLoadState( 'networkidle' );
	const reserve = page.locator(
		`.vkbm-menu-loop__item[data-menu-id="${ menuId }"] .vkbm-menu-loop__button--reserve`
	);
	if ( await reserve.count() ) {
		await reserve.first().click();
	} else {
		await page
			.locator( `.vkbm-service-menu-card[data-menu-id="${ menuId }"]` )
			.first()
			.click();
	}
	await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible();
	const days = page.locator(
		'.vkbm-calendar__day--available:not(:disabled)'
	);
	await onCalendarWait?.();
	const shown = await calendarMeta.waitForMonth();
	// 取得と描画が終わっても 0 件のときだけ、今月に空きが無いと判断して翌月へ進む。
	if ( ! ( await days.count() ) ) {
		await page.locator( '.vkbm-calendar__nav' ).nth( 1 ).click();
		await calendarMeta.waitForMonth( {
			year: shown.month === 12 ? shown.year + 1 : shown.year,
			month: ( shown.month % 12 ) + 1,
		} );
	}
	calendarMeta.stop();
	await expect.poll( async () => days.count() ).toBeGreaterThan( 0 );
	await days.first().click();
	const slots = page.locator( '.vkbm-slot-list__item' );
	await expect.poll( async () => slots.count() ).toBeGreaterThan( 0 );
	if ( expectBrother ) {
		await expect( slots.first() ).toContainText( 'Brother' );
		await expect(
			slots.first().locator( '.vkbm-slot-list__attendee' )
		).toBeVisible();
		expect(
			await slots
				.first()
				.evaluate( ( item ) => item.scrollWidth <= item.clientWidth )
		).toBe( true );
	}
	await slots.first().click();
};

// 画面で選んでいる日時を読む。2 つの画面が同じ枠を選んだことの確認に使う。
const readSelectedSlot = async ( page: Page ) => {
	const day = page.locator(
		'.vkbm-calendar__day--selected .vkbm-calendar__day-label'
	);
	const time = page.locator(
		'.vkbm-slot-list__item.is-selected .vkbm-slot-list__time'
	);
	await expect( day ).toHaveCount( 1 );
	await expect( time ).toHaveCount( 1 );
	return {
		month: (
			await page.locator( '.vkbm-calendar__current' ).innerText()
		).trim(),
		day: ( await day.innerText() ).trim(),
		time: ( await time.innerText() ).trim(),
	};
};

// 予約を確定する前に、2 つの画面の日時がそろっていることを確かめる。
const expectSameSlot = (
	first: Awaited< ReturnType< typeof readSelectedSlot > >,
	second: Awaited< ReturnType< typeof readSelectedSlot > >
) => {
	expect(
		second,
		`2 つの画面が別の日時を選びました。1 つ目: ${ JSON.stringify(
			first
		) } / 2 つ目: ${ JSON.stringify( second ) }`
	).toEqual( first );
};

const openConfirm = async ( page: Page, expectBrother = false ) => {
	await selectSlot( page, expectBrother );
	const selected = await readSelectedSlot( page );
	await page.locator( '.vkbm-plan-summary__action' ).first().click();
	await expect(
		page.locator( '.vkbm-confirm__summary' ).first()
	).toBeVisible();
	await expect(
		page.locator( '.vkbm-confirm__attendee-status' )
	).toBeEmpty();
	await checkConfirmConsents( page );
	return selected;
};

// @title Issue #1387: 兄弟は同じ時間帯を予約でき、予約済みの人は選べない
test.describe( 'Issue #1387: same time attendees', () => {
	test.describe.configure( { mode: 'serial' } );
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		menuId = getServiceMenuId();
		originalSettings = wpEvalPhp(
			'echo wp_json_encode( get_option( "vkbm_provider_settings", array() ) );'
		);
		originalCapacity = wpEvalPhp(
			`echo get_post_meta( ${ menuId }, '_vkbm_max_capacity', true );`
		);
		userId = Number(
			wpCliArgs( [
				'user',
				'create',
				username,
				`${ username }@example.com`,
				'--role=subscriber',
				`--user_pass=${ password }`,
				'--porcelain',
			] )
		);
		wpEvalPhp(
			`$s = get_option( 'vkbm_provider_settings', array() ); $s['attendee_roster_enabled'] = 1; $s['attendee_same_time_enabled'] = 1; $s['staff_enabled'] = 0; $s['slot_capacity_enabled'] = 1; $s['provider_customer_booking_limit'] = 0; update_option( 'vkbm_provider_settings', $s ); update_post_meta( ${ menuId }, '_vkbm_max_capacity', 2 ); update_user_meta( ${ userId }, 'vkbm_attendees', array( array( 'id' => 'self', 'name' => '${ username }', 'kana' => '', 'number' => '' ), array( 'id' => '${ brother }', 'name' => 'Brotherとても長い名前でも折り返して表示される', 'kana' => '', 'number' => '' ), array( 'id' => '${ sister }', 'name' => 'Sister', 'kana' => '', 'number' => '' ) ) );`
		);
	} );

	test.afterAll( () => {
		if ( userId ) {
			wpEvalPhp(
				`$ids = get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ); foreach ( $ids as $id ) { wp_delete_post( $id, true ); } require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( ${ userId } );`
			);
		}
		if ( menuId ) {
			wpEvalPhp(
				`update_post_meta( ${ menuId }, '_vkbm_max_capacity', ${
					Number( originalCapacity ) || 0
				} );`
			);
		}
		if ( originalSettings ) {
			wpCliArgs(
				[
					'option',
					'update',
					'vkbm_provider_settings',
					originalSettings,
					'--format=json',
				],
				{ stdio: 'pipe' }
			);
		}
	} );

	// @title 設定の補足と上限リンクは実際のタブ切り替えに追従する
	test( '名簿の切り替えと予約数上限へのリンク', async ( { page } ) => {
		// @step 管理画面で名簿の設定をオフ・オンにし、予約数上限のリンクを開く
		// @check 同時予約の案内と予約数上限の設定画面が切り替わる
		await loginAsAdmin( page );
		await page.goto(
			`${ baseUrl }/wp-admin/admin.php?page=vkbm-provider-settings&tab=attendees`
		);
		const roster = page.locator(
			'input[type="checkbox"][name="vkbm_provider_settings[attendee_roster_enabled]"]'
		);
		const help = page.locator( '#vkbm-attendee-same-time-requires-roster' );
		await expect(
			page.getByText( '予約画面に名前欄が表示されていないため' )
		).toHaveCount( 0 );
		await expect( help ).toBeHidden();
		await roster.uncheck();
		await expect( help ).toBeVisible();
		await roster.check();
		await expect( help ).toBeHidden();
		await page.getByRole( 'link', { name: /予約数の上限を変更/ } ).click();
		await expect( page ).toHaveURL(
			/tab=system#vkbm-provider-customer-booking-limit/
		);
		await expect(
			page.locator( '#vkbm-provider-customer-booking-limit' )
		).toBeVisible();
	} );

	// @title 名前欄を使用しない施設でも、確認画面で利用者を選べる
	test( '名前欄を使用しない設定でも利用者の選択肢が出る', async ( {
		page,
	} ) => {
		// @step 名前欄を使用しない設定にして予約確認画面を開く
		// @check 登録済みの利用者を選べる
		wpEvalPhp(
			"$s = get_option( 'vkbm_provider_settings', array() ); $s['booking_attendee_name_mode'] = 'disabled'; update_option( 'vkbm_provider_settings', $s );"
		);
		try {
			await loginAsAdmin( page, username, password );
			await openConfirm( page );
			await expect(
				page.locator( `#vkbm-confirm-attendee-${ brother }` )
			).toBeVisible();
			await expect(
				page.locator( `#vkbm-confirm-attendee-${ sister }` )
			).toBeVisible();
		} finally {
			wpEvalPhp(
				"$s = get_option( 'vkbm_provider_settings', array() ); unset( $s['booking_attendee_name_mode'] ); update_option( 'vkbm_provider_settings', $s );"
			);
		}
	} );

	for ( const mode of [ 'optional', 'disabled' ] ) {
		// @title 名簿の再取得に失敗しても名前欄のエラーとフォーカスを一度だけ示す
		test( `attendee_not_found 後の名簿取得失敗で案内が一つになる（名前欄 ${ mode }）`, async ( {
			page,
		} ) => {
			// @step 利用者を選んで予約し、名簿の再取得に失敗させる
			// @check エラーを一度だけ表示し、入力できる欄へフォーカスする
			wpEvalPhp(
				`$s = get_option( 'vkbm_provider_settings', array() ); $s['booking_attendee_name_mode'] = '${ mode }'; update_option( 'vkbm_provider_settings', $s );`
			);
			try {
				await loginAsAdmin( page, username, password );
				await openConfirm( page );
				await page
					.locator( `#vkbm-confirm-attendee-${ brother }` )
					.check();
				const draftUrl = page.url();
				let rosterFailures = 0;
				await page.route( '**/*booking-attendees*', async ( route ) => {
					rosterFailures++;
					await route.fulfill( {
						status: 500,
						contentType: 'application/json',
						body: '{}',
					} );
				} );
				let bookingFailures = 0;
				await page.route( '**/*vkbm/v1/bookings*', async ( route ) => {
					bookingFailures++;
					await route.fulfill( {
						status: 400,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'attendee_not_found',
							message: '利用者を確認できません',
							data: { status: 400 },
						} ),
					} );
				} );
				await page.locator( '.vkbm-confirm__button' ).click();
				await expect.poll( () => bookingFailures ).toBe( 1 );
				await expect.poll( () => rosterFailures ).toBe( 1 );
				await expect( page.locator( '[role="alert"]' ) ).toHaveCount(
					1
				);
				const name = page.locator( '#vkbm-confirm-attendee-name' );
				if ( mode === 'disabled' ) {
					await expect( name ).toHaveCount( 0 );
					await expect(
						page.locator( '[role="alert"]' )
					).toContainText( 'ページを再読み込みしてください' );
				} else {
					await expect( name ).toBeVisible();
					await expect(
						page.locator( '#vkbm-confirm-attendee-name-error' )
					).toBeVisible();
					await expect( name ).toBeFocused();
				}
				// 下書きが残ることを確認し、再読み込み後は名簿から選び直す。
				await page.unrouteAll();
				await page.goto( draftUrl );
				await expect(
					page.locator( `#vkbm-confirm-attendee-${ brother }` )
				).toBeVisible();
			} finally {
				wpEvalPhp(
					"$s = get_option( 'vkbm_provider_settings', array() ); unset( $s['booking_attendee_name_mode'] ); update_option( 'vkbm_provider_settings', $s );"
				);
			}
		} );
	}

	// @title 空き状況の読み込みが遅くても、同じ日時を選ぶ
	test( 'calendar-meta の応答が遅くても同じ日時を選ぶ', async ( {
		page,
		browser,
	} ) => {
		// @step 片方の画面だけ、最初の月の空き状況の応答を保留して日時を選ぶ
		// @check 応答を受け取るまで翌月へ進まず、遅らせない画面と同じ日時を選ぶ
		const otherContext = await browser.newContext( {
			baseURL: baseUrl,
			timezoneId: 'Asia/Tokyo',
		} );
		let released = false;
		let release = () => {};
		const gate = new Promise< void >( ( resolve ) => {
			release = () => {
				released = true;
				resolve();
			};
		} );
		try {
			await loginAsAdmin( page, username, password );
			await selectSlot( page );
			const expected = await readSelectedSlot( page );

			const otherPage = await otherContext.newPage();
			await loginAsAdmin( otherPage, username, password );
			let heldMonth = '';
			let heldCount = 0;
			const movedBeforeRelease: string[] = [];
			await otherPage.route(
				( url ) => getCalendarMetaMonth( url.href ) !== null,
				async ( route ) => {
					const month = JSON.stringify(
						getCalendarMetaMonth( route.request().url() )
					);
					heldMonth = heldMonth || month;
					// 最初の月だけを保留する。翌月は通し、待たずに進む処理が別の日を選べる状態にする。
					if ( ! released && month === heldMonth ) {
						heldCount++;
						await gate;
					} else if ( ! released ) {
						movedBeforeRelease.push( month );
					}
					await route.continue();
				}
			);
			// 固定時間ではなく、待つ処理に入ったことを合図に保留を解く。
			// 待たない処理はこの合図を出さないため、最初の月の応答は届かないままになる。
			await selectSlot( otherPage, false, async () => {
				await expect.poll( () => heldCount ).toBeGreaterThan( 0 );
				await expect(
					otherPage.locator( '.vkbm-calendar__spinner' )
				).toBeVisible();
				release();
			} );
			expectSameSlot( expected, await readSelectedSlot( otherPage ) );
			// 今月に空きが無い時期は日時がそろうため、翌月へ進んだ順番でも確かめる。
			expect(
				movedBeforeRelease,
				'最初の月の応答を受け取る前に、別の月へ進みました'
			).toEqual( [] );
		} finally {
			release();
			await otherContext.close();
		}
	} );

	// @title 確認画面を開いた後の重複エラーは、選択肢を取り直しても利用者欄に残る
	test( '確認中に同じ人の予約が入るとエラーとフォーカスが残る', async ( {
		page,
		browser,
	} ) => {
		// @step 別の画面で同じ人の予約を先に確定し、元の画面で予約する
		// @check 選べない理由とエラーを示し、利用者欄へフォーカスする
		await loginAsAdmin( page, username, password );
		const selected = await openConfirm( page );
		await page.locator( `#vkbm-confirm-attendee-${ brother }` ).check();
		const otherContext = await browser.newContext( {
			baseURL: baseUrl,
			timezoneId: 'Asia/Tokyo',
		} );
		const otherPage = await otherContext.newPage();
		try {
			await loginAsAdmin( otherPage, username, password );
			expectSameSlot( selected, await openConfirm( otherPage ) );
			await otherPage
				.locator( `#vkbm-confirm-attendee-${ brother }` )
				.check();
			await otherPage.locator( '.vkbm-confirm__button' ).click();
			await expect
				.poll( () =>
					Number(
						wpEvalPhp(
							`echo count( get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'publish', 'numberposts' => -1 ) ) );`
						)
					)
				)
				.toBe( 1 );
			await page.locator( '.vkbm-confirm__button' ).click();
			const field = page.locator( '.vkbm-confirm__attendee' );
			await expect(
				field.locator( '#vkbm-confirm-attendee-error' )
			).toBeVisible();
			await expect(
				page.locator( `#vkbm-confirm-attendee-${ brother }` )
			).toBeDisabled();
			await expect(
				field.locator( 'input[type="radio"]:checked' )
			).toHaveValue( brother );
			await expect(
				field.locator( 'input[type="radio"]:not(:disabled)' ).first()
			).toBeFocused();
		} finally {
			await otherContext.close();
			wpEvalPhp(
				`$ids = get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ); foreach ( $ids as $id ) { wp_delete_post( $id, true ); }`
			);
		}
	} );

	// @title 本人を表示しない設定でも、再取得で先頭が選べなくなれば次の人へフォーカスする
	test( '本人なしで兄だけが選べなくなった後は妹へフォーカスする', async ( {
		page,
		browser,
	} ) => {
		// @step 本人を表示せず、別の画面で兄の予約を先に確定する
		// @check 元の画面で兄が選べなくなり、妹へフォーカスする
		const originalShowSelf = wpEvalPhp(
			"$s = get_option( 'vkbm_provider_settings', array() ); echo array_key_exists( 'attendee_roster_show_self', $s ) ? (string) $s['attendee_roster_show_self'] : '__missing__';"
		);
		wpEvalPhp(
			"$s = get_option( 'vkbm_provider_settings', array() ); $s['attendee_roster_show_self'] = 0; update_option( 'vkbm_provider_settings', $s );"
		);
		const otherContext = await browser.newContext( {
			baseURL: baseUrl,
			timezoneId: 'Asia/Tokyo',
		} );
		try {
			await loginAsAdmin( page, username, password );
			const selected = await openConfirm( page );
			await expect(
				page.locator( '#vkbm-confirm-attendee-self' )
			).toHaveCount( 0 );
			await page.locator( `#vkbm-confirm-attendee-${ brother }` ).check();
			const otherPage = await otherContext.newPage();
			await loginAsAdmin( otherPage, username, password );
			expectSameSlot( selected, await openConfirm( otherPage ) );
			await otherPage
				.locator( `#vkbm-confirm-attendee-${ brother }` )
				.check();
			await otherPage.locator( '.vkbm-confirm__button' ).click();
			await expect
				.poll( () =>
					Number(
						wpEvalPhp(
							`echo count( get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'publish', 'numberposts' => -1 ) ) );`
						)
					)
				)
				.toBe( 1 );
			await page.locator( '.vkbm-confirm__button' ).click();
			await expect(
				page.locator( `#vkbm-confirm-attendee-${ brother }` )
			).toBeDisabled();
			await expect(
				page.locator( `#vkbm-confirm-attendee-${ sister }` )
			).toBeFocused();
		} finally {
			await otherContext.close();
			wpEvalPhp(
				`$ids = get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ); foreach ( $ids as $id ) { wp_delete_post( $id, true ); }`
			);
			wpEvalPhp(
				originalShowSelf === '__missing__'
					? "$s = get_option( 'vkbm_provider_settings', array() ); unset( $s['attendee_roster_show_self'] ); update_option( 'vkbm_provider_settings', $s );"
					: `$s = get_option( 'vkbm_provider_settings', array() ); $s['attendee_roster_show_self'] = ${ Number(
							originalShowSelf
					  ) }; update_option( 'vkbm_provider_settings', $s );`
			);
		}
	} );

	// @title 兄の予約後も弟が同じ枠を予約できる
	test( '兄を予約したあとも弟が同じ枠を予約できる', async ( { page } ) => {
		// @step 兄を予約し、同じ枠で弟を選んで予約する
		// @check 兄を選べない理由を示し、弟の予約が確定する
		await loginAsAdmin( page, username, password );
		await openConfirm( page );
		await page.locator( `#vkbm-confirm-attendee-${ brother }` ).check();
		await page.locator( '.vkbm-confirm__button' ).click();
		await expect
			.poll( () =>
				Number(
					wpEvalPhp(
						`echo count( get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'publish', 'numberposts' => -1 ) ) );`
					)
				)
			)
			.toBe( 1 );
		await page.setViewportSize( { width: 375, height: 800 } );
		await openConfirm( page, true );
		await expect(
			page.locator( `#vkbm-confirm-attendee-${ brother }` )
		).toBeDisabled();
		await expect(
			page.locator( `#vkbm-attendee-unavailable-${ brother }` )
		).toBeVisible();
		await page.locator( `#vkbm-confirm-attendee-${ sister }` ).check();
		await page.locator( '.vkbm-confirm__button' ).click();
		await expect
			.poll( () =>
				Number(
					wpEvalPhp(
						`echo count( get_posts( array( 'post_type' => 'vkbm_booking', 'author' => ${ userId }, 'post_status' => 'publish', 'numberposts' => -1 ) ) );`
					)
				)
			)
			.toBe( 2 );
	} );
} );
