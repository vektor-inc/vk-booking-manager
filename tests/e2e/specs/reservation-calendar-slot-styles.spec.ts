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
import { test, expect, type Page } from '@playwright/test';
import { getServiceMenuId, getStaffId } from '../utils/helpers';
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

test.describe( 'issue #844 カレンダーと時間枠の配色', () => {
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

		/**
		 * issue #844: 予約ページを開き、メニューを選んで翌月カレンダーの 1 日を選択済みにする。
		 *
		 * @param page Playwright ページ。
		 */
		const openCalendarWithDayOneSelected = async ( page: Page ) => {
			await selectNextMonthDayOne( page, menuId );
		};

		test( 'issue #844: 選択日のフォーカスと時間枠の配色', async ( {
			page,
		} ) => {
			await test.step( 'issue #844: 選択済みの日へ Tab で移動すると、2 色のフォーカス枠が出る', async () => {
				// @step 予約ページでメニューの「予約する」を押し、カレンダーを翌月へ送って 1 日を選ぶ
				await openCalendarWithDayOneSelected( page );

				// 選択済みの日は aria-pressed="true" で選択状態を伝える。
				const selectedDay = page.locator(
					'.vkbm-calendar__day--selected'
				);
				await expect( selectedDay ).toHaveAttribute(
					'aria-pressed',
					'true'
				);

				// キーボード操作として扱われるよう、「次の月」ボタンから Tab で選択済みの日まで進める。
				// @step 「次の月」ボタンから Tab キーで選択済みの 1 日まで移動する
				await page.locator( '.vkbm-calendar__nav' ).last().focus();
				await page.keyboard.press( 'Shift+Tab' );
				await page.keyboard.press( 'Tab' );
				for ( let i = 0; i < 60; i++ ) {
					await page.keyboard.press( 'Tab' );
					const reached = await page.evaluate(
						() =>
							document.activeElement?.classList.contains(
								'vkbm-calendar__day--selected'
							)
					);
					if ( reached ) {
						break;
					}
				}
				await expect( selectedDay ).toBeFocused();

				// 外側の枠は 2px の実線（outline）、内側の白は box-shadow（内側に描く）で表示される。
				// @check 選択済みの日に、外側の色の枠と内側の帯の 2 色のフォーカス枠が出て、内側の帯は白ではなく選択色になる
				const ring = await selectedDay.evaluate( ( el ) => {
					const style = window.getComputedStyle( el );
					return {
						outlineStyle: style.outlineStyle,
						outlineWidth: style.outlineWidth,
						outlineColor: style.outlineColor,
						outlineOffset: style.outlineOffset,
						boxShadow: style.boxShadow,
					};
				} );
				expect( ring.outlineStyle ).toBe( 'solid' );
				expect( ring.outlineWidth ).toBe( '2px' );
				expect( ring.outlineOffset ).toBe( '-2px' );
				expect( ring.outlineColor ).not.toBe( 'rgba(0, 0, 0, 0)' );
				expect( ring.boxShadow ).toContain( 'inset' );

				// 選択中のマスは、内側の帯が白ではなく選択色になり、選択の 1px 枠を覆われても選択中だと分かる。
				expect( ring.boxShadow ).not.toContain( 'rgb(255, 255, 255)' );

				// 選択していない隣のマスへ Tab で進むと、内側の帯は従来どおり白。選択中のマスと見分けられる。
				// @step もう一度 Tab キーを押して、選択していない隣の日へ移動する
				await page.keyboard.press( 'Tab' );
				const nextDay = page.locator( '.vkbm-calendar__day:focus' );
				await expect( nextDay ).toBeFocused();
				await expect( nextDay ).not.toHaveClass(
					/vkbm-calendar__day--selected/
				);
				// @check 選択していない日のフォーカス枠は内側の帯が白で、選択済みの日と見分けられる
				const nextRing = await nextDay.evaluate(
					( el ) => window.getComputedStyle( el ).boxShadow
				);
				expect( nextRing ).toContain( 'inset' );
				expect( nextRing ).toContain( 'rgb(255, 255, 255)' );
				expect( nextRing ).not.toBe( ring.boxShadow );
			} );
			await test.step( 'issue #844: 残枠数の文字色が --vkbm--color--accent-text になる', async () => {
				// @step 予約ページでメニューの「予約する」を押し、カレンダーを翌月へ送って 1 日を選ぶ

				// 満席・受付終了ではない通常の残枠数表示を対象にする。
				const remaining = page
					.locator(
						'.vkbm-slot-list__remaining:not(.vkbm-slot-list__remaining--full):not(.vkbm-slot-list__remaining--closed)'
					)
					.first();
				await expect( remaining ).toBeVisible();

				// CSS 変数の値は rgb 表記で比べるため、変数を color に指定した要素の計算値と突き合わせる。
				// @check 通常の時間枠の残り枠数の文字が、アクセントの文字色（濃い青）で表示される
				const colors = await remaining.evaluate( ( el ) => {
					const probe = document.createElement( 'span' );
					probe.style.color = 'var(--vkbm--color--accent-text)';
					document.body.appendChild( probe );
					const expected = window.getComputedStyle( probe ).color;
					probe.remove();
					return {
						actual: window.getComputedStyle( el ).color,
						expected,
					};
				} );
				expect( colors.expected ).toBe( 'rgb(23, 114, 162)' );
				expect( colors.actual ).toBe( colors.expected );
			} );
			await test.step( 'issue #844: 時間枠ボタンの背景と文字色はテーマの button の色に左右されない', async () => {
				// @step 予約ページでメニューの「予約する」を押し、カレンダーを翌月へ送って 1 日を選ぶ

				// 満席・受付終了の見た目は CSS だけで決まるため、クラスを付けて確かめる。
				// @step 時間枠の一覧に、通常の枠・満席の枠・受付終了の枠が並んだ状態にする
				await page.evaluate( () => {
					const items = document.querySelectorAll(
						'.vkbm-slot-list__item'
					);
					items[ 1 ].classList.add( 'is-full' );
					items[ 1 ]
						.querySelector( '.vkbm-slot-list__remaining' )
						?.classList.add( 'vkbm-slot-list__remaining--full' );
					items[ 2 ].classList.add( 'is-exclusive-closed' );
					items[ 2 ]
						.querySelector( '.vkbm-slot-list__remaining' )
						?.classList.add( 'vkbm-slot-list__remaining--closed' );
				} );
				await page.mouse.move( 0, 0 );

				// 通常・満席・受付終了の時刻と残枠表示の文字が、背景に対して 4.5:1 以上あること。
				const readContrasts = () =>
					page.evaluate( () => {
						const luminance = ( color: string ) => {
							const [ r, g, b ] = (
								color.match( /[\d.]+/g ) || []
							)
								.slice( 0, 3 )
								.map( ( v ) => {
									const c = Number( v ) / 255;
									return c <= 0.03928
										? c / 12.92
										: Math.pow(
												( c + 0.055 ) / 1.055,
												2.4
										  );
								} );
							return 0.2126 * r + 0.7152 * g + 0.0722 * b;
						};
						const ratio = ( a: string, b: string ) => {
							const x = luminance( a );
							const y = luminance( b );
							return (
								( Math.max( x, y ) + 0.05 ) /
								( Math.min( x, y ) + 0.05 )
							);
						};
						return Array.from(
							document.querySelectorAll( '.vkbm-slot-list__item' )
						)
							.slice( 0, 3 )
							.map( ( item ) => {
								const bg =
									window.getComputedStyle(
										item
									).backgroundColor;
								const time = item.querySelector(
									'.vkbm-slot-list__time'
								);
								const remaining = item.querySelector(
									'.vkbm-slot-list__remaining'
								);
								return {
									bg,
									time: ratio(
										window.getComputedStyle( time! ).color,
										bg
									),
									remaining: ratio(
										window.getComputedStyle( remaining! )
											.color,
										bg
									),
								};
							} );
					} );

				// @check 通常・満席・受付終了のどの枠でも、時刻と残り枠数の文字が背景に対して十分なコントラスト（4.5:1 以上）で読める
				for ( const row of await readContrasts() ) {
					expect( row.time ).toBeGreaterThanOrEqual( 4.5 );
					expect( row.remaining ).toBeGreaterThanOrEqual( 4.5 );
				}

				// ホバー中もテーマのボタン用の色に変わらない。
				const first = page.locator( '.vkbm-slot-list__item' ).first();
				const before = await first.evaluate(
					( el ) => window.getComputedStyle( el ).backgroundColor
				);
				// @step 先頭の時間枠にマウスを乗せる
				await first.hover();
				const after = await first.evaluate(
					( el ) => window.getComputedStyle( el ).backgroundColor
				);
				// @check マウスを乗せても背景は白のまま、テーマのボタンの色に変わらない
				expect( after ).toBe( before );
				expect( after ).toBe( 'rgb(255, 255, 255)' );

				// ホバー中は枠線がアクセント色になる。満席・受付終了はクリックできないため変わらない。
				const borderColor = ( index: number ) =>
					page
						.locator( '.vkbm-slot-list__item' )
						.nth( index )
						.evaluate(
							( el ) =>
								window.getComputedStyle( el ).borderTopColor
						);
				// @check マウスを乗せた枠の枠線はアクセント色（青）になり、満席の枠はマウスを乗せても枠線の色が変わらない
				expect( await borderColor( 0 ) ).toBe( 'rgb(29, 143, 203)' );
				await page.locator( '.vkbm-slot-list__item' ).nth( 1 ).hover();
				expect( await borderColor( 1 ) ).toBe( 'rgb(208, 208, 208)' );
			} );
		} );
	} );
} );
