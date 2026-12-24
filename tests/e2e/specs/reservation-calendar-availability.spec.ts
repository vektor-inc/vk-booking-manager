// @category 予約画面・カレンダー
import { test, expect, type Browser, type Page } from '@playwright/test';
import { selectAvailableCalendarDay } from '../utils/calendar-helpers';

import {
	wpCliArgs,
	wpEvalPhp,
	getStaffId,
	getServiceMenuId,
} from '../utils/helpers';

const calendarUrl = /\/vkbm\/v1\/calendar-meta[?]/;
const dailyUrl = /\/vkbm\/v1\/availabilities[?]/;

/**
 * 共通メニューの予約画面へ進む。
 * @param page
 */
async function openReservationCalendar( page: Page ): Promise< void > {
	await page.goto( '/booking/' );
	await page
		.locator(
			`.vkbm-menu-loop__item[data-menu-id="${ getServiceMenuId() }"] .vkbm-menu-loop__button--reserve`
		)
		.first()
		.click();
}

test( '#1018: PC幅で受付案内と429の表示を切り替えても左右の列を保つ', async ( {
	page,
} ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	let limited = false;
	let lastDate = '';
	// @step 翌月を受付最終月にし、月移動で案内を表示・非表示にする
	await page.route( calendarUrl, async ( route ) => {
		if ( limited ) {
			await route.fulfill( {
				status: 429,
				json: { code: 'rate_limited', data: { status: 429 } },
			} );
			return;
		}
		const response = await route.fetch();
		const body = await response.json();
		if ( ! lastDate ) {
			const url = new URL( route.request().url() );
			const next = new Date(
				Number( url.searchParams.get( 'year' ) ),
				Number( url.searchParams.get( 'month' ) ),
				1
			);
			lastDate = `${ next.getFullYear() }-${ String(
				next.getMonth() + 1
			).padStart( 2, '0' ) }-28`;
		}
		body.booking_range = {
			first_date: '2000-01-01',
			last_date: lastDate,
			in_range: true,
		};
		await route.fulfill( { response, json: body } );
	} );
	await openReservationCalendar( page );
	const calendar = page.locator( '.vkbm-calendar' );
	const slots = page.locator( '.vkbm-reservation-content__slots' );
	const notice = page.locator( '.vkbm-availability-notice' );
	await expect( calendar ).toBeVisible();
	await expect( page.locator( '.vkbm-calendar__spinner' ) ).toHaveCount( 0 );
	await expect( notice ).toHaveCount( 0 );
	const initialCalendar = ( await calendar.boundingBox() )!;
	const initialSlots = ( await slots.boundingBox() )!;
	const body = page.locator( '.vkbm-reservation-content__body' );
	expect( initialSlots.x ).toBeGreaterThan(
		initialCalendar.x + initialCalendar.width
	);
	const assertColumns = async () => {
		const left = ( await calendar.boundingBox() )!;
		const right = ( await slots.boundingBox() )!;
		expect( left.x ).toBeCloseTo( initialCalendar.x, 0 );
		expect( right.x ).toBeCloseTo( initialSlots.x, 0 );
		expect( left.y ).toBeCloseTo( right.y, 0 );
		if ( await notice.count() ) {
			const box = ( await notice.boundingBox() )!;
			expect( box.x ).toBeCloseTo( left.x, 0 );
			expect( box.x + box.width ).toBeCloseTo( right.x + right.width, 0 );
			expect( box.height ).toBeLessThan( left.height / 2 );
			expect( left.y - box.y - box.height ).toBeCloseTo( 24, 0 );
		} else {
			// @check 空の案内による余分な行やgapが残らない
			const offset = await body.evaluate( ( element ) => {
				const calendarElement =
					element.querySelector( '.vkbm-calendar' )!;
				return (
					calendarElement.getBoundingClientRect().top -
					element.getBoundingClientRect().top
				);
			} );
			expect( offset ).toBeCloseTo( 0, 0 );
		}
	};
	await calendar.locator( '.vkbm-calendar__nav' ).last().click();
	await expect( notice ).toContainText( '予約できる月はここまでです' );
	await assertColumns();
	await calendar.locator( '.vkbm-calendar__nav' ).first().click();
	await expect( notice ).toHaveCount( 0 );
	await assertColumns();
	// @step 月次APIを429にしてから回復させ、同じ列位置と内容に合う高さを確かめる
	limited = true;
	await calendar.locator( '.vkbm-calendar__nav' ).last().click();
	await expect( notice.getByRole( 'button' ) ).toBeVisible();
	await assertColumns();
	// 通信中に制限を解除すると案内が切り替わるため、完了してから再試行する。
	await expect( notice.getByRole( 'button' ) ).toHaveAttribute(
		'aria-busy',
		'false'
	);
	limited = false;
	await notice.getByRole( 'button' ).click();
	await expect( notice ).toContainText( '予約できる月はここまでです' );
	await expect( notice.getByRole( 'button' ) ).toHaveCount( 0 );
	await assertColumns();
	await calendar.locator( '.vkbm-calendar__nav' ).first().click();
	await expect( notice ).toHaveCount( 0 );
	await assertColumns();
	await page.unrouteAll( { behavior: 'wait' } );
} );

test( '#1018: 429でも選択日を保ち、手動で再試行できる', async ( { page } ) => {
	// @step カレンダーで日を選ぶ直前に、日別APIだけ一度429を返す
	await openReservationCalendar( page );
	await expect( page.locator( '.vkbm-calendar' ) ).toBeVisible();
	let limited = true;
	let hold = false;
	const pending: Array< () => void > = [];
	await page.route( dailyUrl, async ( route ) => {
		if ( hold ) {
			await new Promise< void >( ( resolve ) => pending.push( resolve ) );
		}
		if ( limited ) {
			await route.fulfill( {
				status: 429,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'rate_limited',
					data: { status: 429 },
				} ),
			} );
		} else {
			await route.continue();
		}
	} );
	await selectAvailableCalendarDay( page );
	const notice = page
		.getByRole( 'alert' )
		.filter( { hasText: '選んだ内容はそのままです' } );
	await expect( notice ).toHaveCount( 1 );
	await page.setViewportSize( { width: 375, height: 812 } );
	await notice.screenshot( { path: '/tmp/1018-notice-mobile.png' } );
	expect(
		await page.evaluate(
			() => document.documentElement.scrollWidth <= window.innerWidth
		)
	).toBe( true );
	const spacing = await notice.evaluate( ( element ) => {
		const text = element.querySelector( 'p' )!;
		const button = element.querySelector( 'button' )!;
		const style = getComputedStyle( text );
		const halfLeading =
			( parseFloat( style.lineHeight ) - parseFloat( style.fontSize ) ) /
			2;
		return {
			gap:
				button.getBoundingClientRect().top -
				text.getBoundingClientRect().bottom +
				halfLeading,
			padding: parseFloat( getComputedStyle( element ).paddingTop ),
		};
	} );
	const size = await notice.getByRole( 'button' ).boundingBox();
	expect( size?.height ).toBeGreaterThanOrEqual( 44 );
	expect( size?.width ).toBeGreaterThanOrEqual( 44 );

	expect( spacing.gap ).toBeLessThanOrEqual( spacing.padding );
	console.log(
		`ISSUE1018_LAYOUT text_button_gap=${ spacing.gap } padding=${ spacing.padding }`
	);

	const selected = await page
		.locator( '.vkbm-calendar__day--selected' )
		.textContent();
	// @check 制限中に古い枠や空きなしを表示せず、選択日は残る
	await expect( page.locator( '.vkbm-calendar__day--selected' ) ).toHaveCount(
		1
	);
	await expect( page.locator( '.vkbm-slot-list__item' ) ).toHaveCount( 0 );
	await expect( page.locator( '.vkbm-plan-summary__action' ) ).toBeDisabled();
	// @step 同じ再試行で月次・日次の両方が429になっても通知を重ねない
	await page.route( calendarUrl, async ( route ) => {
		if ( hold ) {
			await new Promise< void >( ( resolve ) => pending.push( resolve ) );
		}
		if ( limited ) {
			await route.fulfill( {
				status: 429,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'rate_limited',
					data: { status: 429 },
				} ),
			} );
		} else {
			await route.continue();
		}
	} );
	hold = true;
	const blocked = Promise.all( [
		page.waitForResponse( calendarUrl ),
		page.waitForResponse( dailyUrl ),
	] );
	await notice.getByRole( 'button', { name: '再試行' } ).click();
	const waiting = notice.getByRole( 'button' );
	await expect( waiting ).toHaveAttribute( 'aria-busy', 'true' );
	await expect( waiting ).toBeFocused();
	await waiting.press( 'Enter' );
	await expect.poll( () => pending.length ).toBe( 2 );
	hold = false;
	pending.forEach( ( resolve ) => resolve() );
	await blocked;
	await expect( notice.getByRole( 'button' ) ).toBeFocused();
	await expect( notice ).toHaveCount( 1 );
	limited = false;
	// @step 再試行ボタンをキーボードで押す
	const retry = notice.getByRole( 'button', { name: '再試行' } );
	await retry.focus();
	await page.keyboard.press( 'Enter' );
	// @check 同じ選択日の枠を読み直せる
	await expect( notice ).toHaveCount( 0 );
	expect(
		await page.evaluate( () =>
			Boolean( document.activeElement?.closest( '.vkbm-calendar' ) )
		)
	).toBe( true );
	await expect(
		page.locator( '.vkbm-slot-list__item' ).first()
	).toBeVisible();
	expect(
		await page.locator( '.vkbm-calendar__day--selected' ).textContent()
	).toBe( selected );
} );

test( '#1018: 同一月の全日無効カレンダーで再試行成功後に月見出しへ戻る', async ( {
	page,
} ) => {
	let limited = true;
	// @step 最初は429、再試行は同一月内の受付期間と全日無効を返す
	await page.route( calendarUrl, async ( route ) => {
		if ( limited ) {
			await route.fulfill( {
				status: 429,
				json: { code: 'rate_limited', data: { status: 429 } },
			} );
			return;
		}
		const response = await route.fetch();
		const body = await response.json();
		const url = new URL( route.request().url() );
		const month = `${ url.searchParams.get( 'year' ) }-${ String(
			url.searchParams.get( 'month' )
		).padStart( 2, '0' ) }`;
		body.days = body.days.map( ( day: Record< string, unknown > ) => ( {
			...day,
			is_disabled: true,
		} ) );
		body.booking_range = {
			first_date: `${ month }-01`,
			last_date: `${ month }-28`,
			in_range: true,
		};
		await route.fulfill( { response, json: body } );
	} );
	await openReservationCalendar( page );
	const retry = page.getByRole( 'button', { name: '再試行' } );
	await expect( retry ).toBeVisible();
	limited = false;
	await retry.focus();
	await retry.press( 'Enter' );
	// @check 操作可能な日付も月送りもなく、月見出しがフォーカスを保持する
	await expect( retry ).toHaveCount( 0 );
	await expect(
		page.locator( '.vkbm-calendar__day:not(:disabled)' )
	).toHaveCount( 0 );
	await expect( page.locator( '.vkbm-calendar__current' ) ).toBeFocused();
} );

test( '#1018: サーバーが返した最後の月で次の月を止める', async ( { page } ) => {
	let lastDate = '';
	let limited = true;
	// @step 応答の境界を翌月の末日にして、画面がサーバー情報を使うことを確かめる
	await page.route( calendarUrl, async ( route ) => {
		const url = new URL( route.request().url() );
		if ( ! lastDate ) {
			const next = new Date(
				Number( url.searchParams.get( 'year' ) ),
				Number( url.searchParams.get( 'month' ) ),
				1
			);
			lastDate = `${ next.getFullYear() }-${ String(
				next.getMonth() + 1
			).padStart( 2, '0' ) }-28`;
		}
		if ( limited ) {
			await route.fulfill( {
				status: 429,
				json: { code: 'rate_limited', data: { status: 429 } },
			} );
			return;
		}
		const response = await route.fetch();
		const body = await response.json();

		body.booking_range = {
			first_date: '2000-01-01',
			last_date: lastDate,
			in_range: true,
		};
		await route.fulfill( { response, json: body } );
	} );
	await openReservationCalendar( page );
	await expect(
		page.getByRole( 'button', { name: '再試行' } )
	).toBeVisible();
	limited = false;
	await page.locator( '.vkbm-calendar__nav' ).last().click();
	// @check 最後の月の理由が読み上げ領域に表示され、次ボタンが操作不可になる
	await expect(
		page
			.getByRole( 'status' )
			.filter( { hasText: '予約できる月はここまでです' } )
	).toBeVisible();
	await expect( page.locator( '.vkbm-calendar__nav' ).last() ).toBeDisabled();
	await expect
		.poll( () =>
			page.locator( '.vkbm-calendar' ).evaluate( ( calendar ) => {
				const target =
					calendar.querySelector(
						'button.vkbm-calendar__day:not(:disabled):not([aria-disabled="true"])'
					) ||
					calendar.querySelector(
						'.vkbm-calendar__nav:not(:disabled)'
					) ||
					calendar.querySelector( '.vkbm-calendar__current' );
				return document.activeElement === target;
			} )
		)
		.toBe( true );
	await expect( page.locator( '.vkbm-calendar__spinner' ) ).toHaveCount( 0 );
	await page.unrouteAll( { behavior: 'wait' } );
	await expect( page.getByRole( 'button', { name: '再試行' } ) ).toHaveCount(
		0
	);
} );

test( '#1018: 通常操作の空き状況API呼び出し回数を測る', async ( { page } ) => {
	const calls: string[] = [];
	page.on( 'request', ( request ) => {
		if (
			calendarUrl.test( request.url() ) ||
			dailyUrl.test( request.url() )
		) {
			calls.push( request.url() );
		}
	} );
	// @step カレンダーを開き、5か月先へ進んでから5か月戻る
	await openReservationCalendar( page );
	await expect(
		page.locator( '.vkbm-calendar__day:not(:disabled)' ).first()
	).toBeVisible();
	for ( const direction of [ 1, -1 ] ) {
		for ( let i = 0; i < 5; i++ ) {
			const response = page.waitForResponse( calendarUrl );
			await page
				.locator( '.vkbm-calendar__nav' )
				.nth( direction > 0 ? 1 : 0 )
				.click();
			await response;
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );
		}
	}
	// @step 同じ月で日付を10回切り替える
	const days = page.locator(
		'button.vkbm-calendar__day--available:not(:disabled)'
	);
	await expect( days.first() ).toBeVisible();
	// 月末日は今月の空き日が今日だけになり 2 日を交互に選べないため、
	// 空き日が 2 日未満なら翌月（global-setup でシフト登録済み）へ送る。
	if ( ( await days.count() ) < 2 ) {
		const response = page.waitForResponse( calendarUrl );
		await page.locator( '.vkbm-calendar__nav' ).nth( 1 ).click();
		await response;
		await expect( page.locator( '.vkbm-calendar__spinner' ) ).toHaveCount(
			0
		);
	}
	await expect( days.nth( 1 ) ).toBeVisible();
	for ( let i = 0; i < 10; i++ ) {
		const response = page.waitForResponse( dailyUrl );
		await days.nth( i % 2 ).click();
		await response;
	}
	// @check 通常操作が共通上限の範囲に収まる（実測をログに記録する）
	console.log(
		`ISSUE1018_MEASURE calendar=${
			calls.filter( ( url ) => calendarUrl.test( url ) ).length
		} daily=${
			calls.filter( ( url ) => dailyUrl.test( url ) ).length
		} total=${ calls.length }`
	);
	expect( calls.length ).toBeLessThan( 120 );
} );

test( '#1018: 受付範囲外の月には再試行と選べる日を出さない', async ( {
	page,
} ) => {
	// @step 範囲外の空の成功応答を表示する
	await page.route( calendarUrl, async ( route ) => {
		const response = await route.fetch();
		const body = await response.json();
		body.days = [];
		body.booking_range = {
			first_date: '2000-01-01',
			last_date: '2000-01-31',
			in_range: false,
		};
		await route.fulfill( { response, json: body } );
	} );
	await openReservationCalendar( page );
	// @check 範囲外の案内があり、日付と再試行から取得を繰り返せない
	await expect(
		page
			.getByRole( 'status' )
			.filter( { hasText: 'この月は予約受付期間外です' } )
	).toBeVisible();
	await expect( page.getByRole( 'button', { name: '再試行' } ) ).toHaveCount(
		0
	);
	await expect(
		page.locator( 'button.vkbm-calendar__day:not(:disabled)' )
	).toHaveCount( 0 );
} );

test( '#1018: 月次の成功後に遅れた日次が429でも再試行のフォーカスを保つ', async ( {
	page,
} ) => {
	// @step 最初は月次だけ429にし、選択済みの日次は成功させる。
	await openReservationCalendar( page );
	await selectAvailableCalendarDay( page );
	let monthLimited = true;
	let releaseDaily: () => void = () => {};
	let holdDaily = false;
	let dailyPending = false;
	await page.route( calendarUrl, async ( route ) => {
		if ( monthLimited ) {
			await route.fulfill( {
				status: 429,
				json: { code: 'rate_limited', data: { status: 429 } },
			} );
		} else {
			await route.continue();
		}
	} );
	await page.locator( '.vkbm-calendar__nav' ).last().click();
	const notice = page.locator( '.vkbm-availability-notice' );
	const retry = notice.getByRole( 'button' );
	await expect( retry ).toBeVisible();
	await expect( retry ).toHaveAttribute( 'aria-busy', 'false' );
	await page.route( dailyUrl, async ( route ) => {
		if ( holdDaily ) {
			dailyPending = true;
			await new Promise< void >( ( resolve ) => {
				releaseDaily = resolve;
			} );
			await route.fulfill( {
				status: 429,
				json: { code: 'rate_limited', data: { status: 429 } },
			} );
		} else {
			await route.continue();
		}
	} );
	monthLimited = false;
	holdDaily = true;
	const original = await retry.elementHandle();
	await Promise.all( [ page.waitForResponse( calendarUrl ), retry.click() ] );
	// @check 月次成功・日次待機の間も同じDOMとフォーカスを保つ。
	await expect( retry ).toHaveAttribute( 'aria-busy', 'true' );
	await expect( retry ).toBeFocused();
	expect(
		await original?.evaluate(
			( element ) => element === document.activeElement
		)
	).toBe( true );
	await expect.poll( () => dailyPending ).toBe( true );
	releaseDaily();
	await expect( retry ).toHaveAttribute( 'aria-busy', 'false' );
	await expect( retry ).toBeFocused();
	holdDaily = false;
	await retry.click();
	await expect( notice ).toHaveCount( 0 );
	expect(
		await page.evaluate( () =>
			Boolean( document.activeElement?.closest( '.vkbm-calendar' ) )
		)
	).toBe( true );
} );

test.describe( '#921: 無効日の表示と選択抑止', () => {
	test( '押せない日は薄く表示され、押しても選択日と枠一覧が変わらない', async ( {
		page,
	} ) => {
		// @step 予約ページを開き、サービスメニュー一覧の「予約する」ボタンを押してカレンダーを表示する
		await page.goto( '/booking/' );
		const calendarMetaResponse = page.waitForResponse( ( response ) =>
			response.url().includes( '/vkbm/v1/calendar-meta' )
		);
		await page
			.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ getServiceMenuId() }"] .vkbm-menu-loop__button--reserve`
			)
			.first()
			.click();
		await calendarMetaResponse;
		// 初期日付の自動選択と日別の読み込みが終わってから、変更前の状態を記録する。
		await expect( page.locator( '.vkbm-calendar__spinner' ) ).toHaveCount(
			0
		);
		await page.waitForLoadState( 'networkidle' );

		// @step カレンダーで押せない日を探す（今月に無ければ翌月へ進む）
		let disabledDay = page
			.locator(
				'.vkbm-calendar__day--disabled:not(.vkbm-calendar__day--muted)'
			)
			.first();
		if ( ( await disabledDay.count() ) === 0 ) {
			await page.locator( '.vkbm-calendar__nav' ).first().click();
			disabledDay = page
				.locator(
					'.vkbm-calendar__day--disabled:not(.vkbm-calendar__day--muted)'
				)
				.first();
		}
		// @check 押せない日は押せない状態で、薄く表示されている
		await expect( disabledDay ).toBeVisible();
		await expect( disabledDay ).toBeDisabled();
		await expect( disabledDay ).toHaveCSS( 'opacity', '0.4' );

		// disabled の状態を保ったまま通常のクリック操作を強制し、アプリ側の選択状態が変わらないことを確かめる。
		// @step 押せない日をクリックする
		const selectedBefore = await page
			.locator( '.vkbm-calendar__day--selected' )
			.count();
		const slotsBefore = await page
			.locator( '.vkbm-slot-list' )
			.textContent();
		await disabledDay.click( { force: true } );
		// @check 選択中の日と予約枠の一覧が変わらない
		expect(
			await page.locator( '.vkbm-calendar__day--selected' ).count()
		).toBe( selectedBefore );
		expect( await page.locator( '.vkbm-slot-list' ).textContent() ).toBe(
			slotsBefore
		);

		// 既存の予約フロー用ヘルパーでも、押せる日を選択できることを回帰確認する。
		// @step 押せる日を選ぶ
		await selectAvailableCalendarDay( page );
		// @check 選択中の日が1日だけになる
		await expect(
			page.locator( '.vkbm-calendar__day--selected' )
		).toHaveCount( 1 );
	} );
} );

/**
 * issue #324 の月境界回帰テスト。通常の CI スイートで実行する。
 *
 * JST 月初（UTC は前月末）にブラウザ時計とサイト日付を固定し、対象月だけに
 * シフトを投入する。メニュー選択時の表示月は provider-settings の site_today で
 * 決まるため、ブラウザ時計だけを変えて旧来の RED を期待すると実際の今月になる（#766）。
 * UTC・Asia/Tokyo のどちらでもサイト日付の月を表示し、空き日を選べることを検証する。
 */

const PROOF_MENU_TITLE = `Issue324 Proof Menu A3 ${ Date.now() }`;
let shiftSnapshot = '';
let proofPrepared = false;

/**
 * 対象月（Asia/Tokyo）の「1日 00:30 JST」に相当する UTC の瞬間と、年・月を算出する。
 * UTC=+0、JST=+9 なので「JST 1日 00:30」= 「前日 15:30 UTC」。
 * この瞬間、UTC の日付は前月の月末、Tokyo の日付は対象月の1日になる。
 *
 * 実行時の実時刻に依存しないよう、現在の Tokyo 月の「2か月後」を対象月に採用する
 * （globalSetup が当月・翌月を埋めても、対象月とその前月の状態を本スペックが
 *  完全に制御できるようにするため）。
 */
function computeBoundaryFixture(): {
	targetYear: number;
	targetMonth: number;
	prevYear: number;
	prevMonth: number;
	fixedInstantISO: string;
} {
	// 現在の Tokyo 年月を取得。
	const now = new Date();
	const tokyoParts = new Intl.DateTimeFormat( 'en', {
		timeZone: 'Asia/Tokyo',
		year: 'numeric',
		month: '2-digit',
	} ).formatToParts( now );
	const curYear = Number.parseInt(
		tokyoParts.find( ( p ) => p.type === 'year' )?.value ?? '0',
		10
	);
	const curMonth = Number.parseInt(
		tokyoParts.find( ( p ) => p.type === 'month' )?.value ?? '0',
		10
	);

	// 対象月 = 現在の Tokyo 月の2か月後（年跨ぎを繰り上げる）。
	let targetMonth = curMonth + 2;
	let targetYear = curYear;
	while ( targetMonth > 12 ) {
		targetMonth -= 12;
		targetYear += 1;
	}

	// 対象月の前月（UTC のブラウザ時計が示す、シフト無しの月）。
	let prevMonth = targetMonth - 1;
	let prevYear = targetYear;
	if ( prevMonth < 1 ) {
		prevMonth = 12;
		prevYear -= 1;
	}

	// 固定する瞬間: 「対象月 1日 00:30 JST」= 「前月末日 15:30 UTC」。
	// 前月末日を求めるため Date.UTC で prevMonth の翌月0日を使う。
	const lastDayOfPrevMonth = new Date(
		Date.UTC( prevYear, prevMonth, 0 )
	).getUTCDate();
	// 15:30 UTC = 翌日（Tokyo）00:30 JST。
	const fixedInstant = new Date(
		Date.UTC( prevYear, prevMonth - 1, lastDayOfPrevMonth, 15, 30, 0 )
	);

	return {
		targetYear,
		targetMonth,
		prevYear,
		prevMonth,
		fixedInstantISO: fixedInstant.toISOString(),
	};
}

const fixture = computeBoundaryFixture();

/**
 * 既存シフトを下書きに退避し、対象月だけに専用シフトを投入する。
 * これにより「対象月にはシフトあり／その前月にはシフト無し」を保証する。
 *
 * @param staffId スタッフ（リソース）の post ID（数値）
 * @param year    シフトを投入する年（整数）
 * @param month   シフトを投入する月（1-12）
 */
function seedOnlyTargetMonth( staffId: number, year: number, month: number ) {
	const phpCode = `
		// 既存シフトの公開を一時停止する。
		$shifts = get_posts([
			'post_type' => 'vkbm_shift',
			'post_status' => 'publish',
			'numberposts' => -1,
			'fields' => 'ids',
		]);
		foreach ( $shifts as $sid ) { wp_update_post( ['ID'=>$sid,'post_status'=>'draft'] ); }

		// 対象月のシフトのみ投入。
		$days_in_month = (int) date('t', mktime(0, 0, 0, ${ month }, 1, ${ year }));
		$days = [];
		for ($d = 1; $d <= $days_in_month; $d++) {
			$days[$d] = [ 'status' => 'open', 'slots' => [['start' => '09:00', 'end' => '18:00']] ];
		}
		$post_id = wp_insert_post([
			'post_type'   => 'vkbm_shift',
			'post_status' => 'publish',
			'post_title'  => sprintf('Proof %d-%02d', ${ year }, ${ month }),
		]);
		update_post_meta($post_id, '_vkbm_shift_resource_id', ${ staffId });
		update_post_meta($post_id, '_vkbm_shift_year', ${ year });
		update_post_meta($post_id, '_vkbm_shift_month', ${ month });
		update_post_meta($post_id, '_vkbm_shift_days', $days);
		echo $post_id;
	`;
	const result = wpEvalPhp( phpCode ).trim();
	if ( ! /^\d+$/.test( result ) ) {
		throw new Error( `Proof shift seeding failed: "${ result }"` );
	}
}

/** 退避したシフトの公開状態を戻し、専用シフトを削除する。 */
function restoreOriginalShifts(): void {
	if ( ! shiftSnapshot ) {
		return;
	}
	wpEvalPhp(
		`$original = unserialize(base64_decode('${ shiftSnapshot }')); $ids=get_posts(['post_type'=>'vkbm_shift','post_status'=>'publish','numberposts'=>-1,'fields'=>'ids']); foreach($ids as $id) { if(!array_key_exists($id,$original)) wp_delete_post($id,true); } foreach($original as $id=>$status) wp_update_post(['ID'=>$id,'post_status'=>$status]);`
	);
}

/**
 * 専用メニューを作成し、共有スタッフを割り当てる（冪等）。
 *
 * @param staffId スタッフ（リソース）の post ID（数値）
 */
function seedProofMenu( staffId: number ): void {
	const phpCode = `
		$existing = get_posts([
			'post_type' => 'vkbm_service_menu',
			'post_status' => 'any',
			'title' => '${ PROOF_MENU_TITLE }',
			'fields' => 'ids',
			'numberposts' => -1,
		]);
		foreach ( $existing as $eid ) { wp_delete_post( $eid, true ); }
		$menu_id = wp_insert_post([
			'post_type' => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title' => '${ PROOF_MENU_TITLE }',
		]);
		update_post_meta($menu_id, '_vkbm_staff_ids', array((int)${ staffId }));
		update_post_meta($menu_id, '_vkbm_base_price', 3000);
		echo $menu_id;
	`;
	const result = wpEvalPhp( phpCode ).trim();
	if ( ! /^\d+$/.test( result ) ) {
		throw new Error( `Proof menu seeding failed: "${ result }"` );
	}
}

/**
 * 指定 TZ・固定時刻のコンテキストで予約カレンダーを開き、
 * 初期表示月ラベルと空き枠のある日数を返す。
 *
 * 空き枠のある日だけを数え、月が合っていてもシフトが表示されない退行を検出する。
 *
 * @param browser    Playwright の Browser（newContext で TZ を切り替える）
 * @param timezoneId 適用するタイムゾーン（'UTC' / 'Asia/Tokyo'）
 * @return 初期表示月ラベルと空き枠のある日数
 */
async function openCalendar(
	browser: Browser,
	timezoneId: string
): Promise< { monthLabel: string; availableDayCount: number } > {
	const context = await browser.newContext( {
		timezoneId,
		locale: 'ja-JP',
		baseURL: process.env.WP_BASE_URL || test.info().project.use.baseURL!,
	} );
	const page = await context.newPage();
	// ブラウザ時計を JST 月初の瞬間に固定（React 初期描画の new Date() を制御）。
	await page.clock.setFixedTime( new Date( fixture.fixedInstantISO ) );

	// 設定全体は実レスポンスを使い、サイト日付だけを固定時計に合わせる。
	await page.route( '**/vkbm/v1/provider-settings*', async ( route ) => {
		const response = await route.fetch();
		expect( response.ok() ).toBe( true );
		const settings = await response.json();
		await route.fulfill( {
			response,
			json: {
				...settings,
				site_today: `${ fixture.targetYear }-${ String(
					fixture.targetMonth
				).padStart( 2, '0' ) }-01`,
			},
		} );
	} );
	// 時計の月が UTC では前月、東京では対象月であることも確認する。
	const browserMonth = await page.evaluate( () => ( {
		year: new Date().getFullYear(),
		month: new Date().getMonth() + 1,
	} ) );
	expect( browserMonth ).toEqual(
		timezoneId === 'UTC'
			? { year: fixture.prevYear, month: fixture.prevMonth }
			: { year: fixture.targetYear, month: fixture.targetMonth }
	);

	// 差し替え済みのサイト日付を受信してからメニューを選ぶ（遷移前に待機を登録）。
	const providerSettingsResponse = page.waitForResponse(
		'**/vkbm/v1/provider-settings*'
	);
	await page.goto( '/booking/' );
	await providerSettingsResponse;
	await page.waitForLoadState( 'networkidle' );

	// 専用メニューの予約ボタンを押してカレンダーを開く。
	const menuCard = page
		.locator( '.vkbm-menu-loop__item', { hasText: PROOF_MENU_TITLE } )
		.first();
	await menuCard
		.locator( '.vkbm-menu-loop__button--reserve' )
		.first()
		.click();

	// カレンダー表示とローディング収束を待つ。
	await page.waitForSelector( '.vkbm-calendar', {
		state: 'visible',
		timeout: 15000,
	} );
	await page
		.locator( '.vkbm-calendar__spinner' )
		.waitFor( { state: 'detached', timeout: 15000 } )
		.catch( () => {} );

	// 初期表示月ラベル（例: "2026/7"）。
	const monthLabel = (
		await page.locator( '.vkbm-calendar__current' ).first().innerText()
	).trim();

	// 空き枠のある日が描画されるまで待ち、単なる有効日の数で代用しない。
	const availableDays = page.locator(
		'.vkbm-calendar__day--available:not(:disabled):not([aria-disabled="true"]):not(.vkbm-calendar__day--disabled)'
	);
	await expect( availableDays.first() ).toBeVisible();
	const availableDayCount = await availableDays.count();

	await context.close();
	return { monthLabel, availableDayCount };
}

test.describe( 'issue #324 月境界: ブラウザTZとサイト日付', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		shiftSnapshot = wpEvalPhp(
			`$snapshot=[]; foreach(get_posts(['post_type'=>'vkbm_shift','post_status'=>'any','numberposts'=>-1]) as $post) $snapshot[$post->ID]=$post->post_status; echo base64_encode(serialize($snapshot));`
		).trim();
		proofPrepared = true;
		const staffId = Number.parseInt( getStaffId(), 10 );
		// @step 管理画面で既存のシフトをすべて削除し、2か月後の月だけに毎日 9:00〜18:00 のシフトを登録しておく
		seedOnlyTargetMonth( staffId, fixture.targetYear, fixture.targetMonth );
		// @step 基本料金 3,000円の「Issue324 Proof Menu」を作成し、スタッフを割り当てておく
		seedProofMenu( staffId );
	} );

	test.afterAll( () => {
		if ( ! proofPrepared ) {
			return;
		}
		try {
			// 専用メニューを削除（共有スタッフはそのまま）。
			const ids = wpCliArgs(
				[
					'post',
					'list',
					'--post_type=vkbm_service_menu',
					`--title=${ PROOF_MENU_TITLE }`,
					'--post_status=any',
					'--format=ids',
				],
				{ stdio: 'pipe' }
			);
			if ( ids ) {
				for ( const id of ids.split( /\s+/ ).filter( Boolean ) ) {
					wpCliArgs( [ 'post', 'delete', id, '--force' ], {
						stdio: 'ignore',
					} );
				}
			}
		} finally {
			// 準備途中の失敗でも、開始前のシフトを復元する。
			restoreOriginalShifts();
		}
	} );

	for ( const timezoneId of [ 'UTC', 'Asia/Tokyo' ] ) {
		test( `ブラウザTZ=${ timezoneId } でもサイト日付の対象月と空き日を表示する`, async ( {
			browser,
		} ) => {
			// @step パソコンの時計を「2か月後の月の1日 0:30（日本時間）」に合わせ、タイムゾーンを UTC または日本にしてブラウザで予約ページを開き、「Issue324 Proof Menu」の「予約する」ボタンを押す
			const { monthLabel, availableDayCount } = await openCalendar(
				browser,
				timezoneId
			);
			// ブラウザの月が前月でも、サイト日付の対象月を表示する。
			// @check カレンダーにはブラウザの月ではなくサイトの日付の月（2か月後の月）が表示され、空きのある日が1日以上ある
			expect( monthLabel ).toBe(
				`${ fixture.targetYear }/${ fixture.targetMonth }`
			);
			expect( availableDayCount ).toBeGreaterThan( 0 );
		} );
	}
} );
