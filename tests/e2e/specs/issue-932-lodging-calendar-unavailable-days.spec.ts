/**
 * issue #932: 宿泊カレンダーの予約できない日とチェックアウト境界を検証する。
 */
// @category 宿泊予約
import { test, expect, Page } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	createShiftForMonth,
	getTokyoDateParts,
} from '../utils/helpers';
import { deleteBookingLinkedFixtures } from '../utils/booking-cleanup';
import { configureProviderSettings } from '../utils/setup';

const PREFIX = 'E2E932';
const OPTION_NAME = 'vkbm_provider_settings';
// 予約画面で選べる最大泊数。
const MAX_NIGHTS = 30;
let originalSettingsJson: string | null = null;
let roomId = '';
let menuId = '';

function dateAfter( offset: number ) {
	const date = new Date( Date.now() + offset * 24 * 60 * 60 * 1000 );
	const { year, month, day } = getTokyoDateParts( date );
	return {
		year: Number( year ),
		month: Number( month ),
		day: Number( day ),
		iso: `${ year }-${ month }-${ day }`,
	};
}

/**
 * 満室日より後のチェックイン日を、今日からの日数（4 か 5）で返す。
 *
 * カレンダーは最大泊数の日がある月までしか進めない。その日が月末だと、上限を超える翌日を表示できず、
 * 月末・月初に実行したときだけ失敗するため、チェックイン日を 1 日後ろへずらす。
 */
function getLaterCheckInOffset(): number {
	const offset = 4;
	const isLimitEndOfMonth =
		dateAfter( offset + MAX_NIGHTS ).month !==
		dateAfter( offset + MAX_NIGHTS + 1 ).month;
	return isLimitEndOfMonth ? offset + 1 : offset;
}

/**
 * 受付上限の最終日にするチェックイン日を、今日からの日数（1 か 4）で返す。
 *
 * チェックイン前のカレンダーは受付上限の日がある月までしか進めない。翌日が上限の日だと、月末の前日に
 * 実行したときだけ翌々日が翌月になって表示できないため、同じ月に収まる空室の 4・5 日後を使う。
 */
function getAdvanceLimitOffset(): number {
	return dateAfter( 1 ).month === dateAfter( 2 ).month ? 1 : 4;
}

function insertAndGetId( php: string, label: string ): string {
	const result = wpEvalPhp( php ).trim();
	if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
		throw new Error( `${ label } seeding failed: "${ result }"` );
	}
	return result;
}

async function dayButton( page: Page, offset: number ) {
	const target = dateAfter( offset );
	const calendar = page.locator( '.vkbm-stay-calendar' );
	const targetMonthIndex = target.year * 12 + target.month;
	// 表示中の年月と対象の年月の差に応じて、前月・翌月へ移動する（例: 見出しは「2026年10月」）。
	for ( let i = 0; i < 6; i++ ) {
		const heading = await calendar
			.locator( '.vkbm-calendar__current' )
			.innerText();
		const matched = heading.match( /(\d{4})\D+(\d{1,2})/ );
		if ( ! matched ) {
			throw new Error( `Unexpected calendar heading: "${ heading }"` );
		}
		const difference =
			targetMonthIndex -
			( Number( matched[ 1 ] ) * 12 + Number( matched[ 2 ] ) );
		if ( difference === 0 ) {
			break;
		}
		const nav = calendar.locator( '.vkbm-calendar__nav' );
		await ( difference < 0 ? nav.first() : nav.last() ).click();
	}
	return calendar.locator( 'button.vkbm-calendar__day' ).filter( {
		has: page.locator( '.vkbm-calendar__day-label', {
			hasText: new RegExp( `^${ target.day }$` ),
		} ),
	} );
}

function restoreSettings(): void {
	if ( originalSettingsJson ) {
		wpCliArgs( [
			'option',
			'update',
			OPTION_NAME,
			originalSettingsJson,
			'--format=json',
		] );
		return;
	}
	try {
		wpCliArgs( [ 'option', 'delete', OPTION_NAME ] );
	} catch {
		// 元から無ければ何もしない。
	}
}

function cleanup(): void {
	deleteBookingLinkedFixtures( [ menuId ], [ roomId ] );
	wpEvalPhp( `
		foreach ( get_posts( array( 'post_type' => 'vkbm_shift', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_vkbm_shift_resource_id', 'meta_value' => ${ Number(
			roomId
		) } ) ) as $id ) { wp_delete_post( $id, true ); }
	` );
}

test.describe.serial( 'issue #932: 宿泊カレンダーの予約不可日', () => {
	test.beforeAll( async () => {
		try {
			originalSettingsJson = wpCliArgs( [
				'option',
				'get',
				OPTION_NAME,
				'--format=json',
			] );
		} catch {
			originalSettingsJson = null;
		}
		// @step 客室「E2E932 Room」を作成し、1〜5 日後を含む月のシフトを登録しておく
		roomId = insertAndGetId(
			`
			$id = wp_insert_post( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish', 'post_title' => '${ PREFIX } Room' ) );
			echo $id;
		`,
			'room'
		);
		for ( const offset of [ 1, 2, 3, 4, 5 ] ) {
			const { year, month } = dateAfter( offset );
			createShiftForMonth( roomId, year, month );
		}
		// @step 予約の単位が「泊」・基本料金 10,000円のプラン「E2E932 Plan」を作成し、その客室を割り当てておく
		menuId = insertAndGetId(
			`
			$id = wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => '${ PREFIX } Plan' ) );
			update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( roomId ) } ) );
			update_post_meta( $id, '_vkbm_base_price', 10000 );
			update_post_meta( $id, '_vkbm_booking_unit', 'night' );
			echo $id;
		`,
			'menu'
		);
		// @step 2 日後チェックイン・3 日後チェックアウトの確定済み予約と、3 日後チェックイン・4 日後チェックアウトの確定済み予約を登録しておく
		const booked = dateAfter( 2 );
		insertAndGetId(
			`
			$id = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_title' => '${ PREFIX } Booking' ) );
			update_post_meta( $id, '_vkbm_booking_service_start', '${
				booked.iso
			} 15:00:00' );
			update_post_meta( $id, '_vkbm_booking_service_end', '${
				dateAfter( 3 ).iso
			} 10:00:00' );
			update_post_meta( $id, '_vkbm_booking_total_end', '${
				dateAfter( 3 ).iso
			} 10:00:00' );
			update_post_meta( $id, '_vkbm_booking_resource_id', ${ Number( roomId ) } );
			update_post_meta( $id, '_vkbm_booking_service_id', ${ Number( menuId ) } );
			update_post_meta( $id, '_vkbm_booking_status', 'confirmed' );
			echo $id;
		`,
			'booking'
		);
		const laterBooked = dateAfter( 3 );
		insertAndGetId(
			`
			$id = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_title' => '${ PREFIX } Later Booking' ) );
			update_post_meta( $id, '_vkbm_booking_service_start', '${
				laterBooked.iso
			} 15:00:00' );
			update_post_meta( $id, '_vkbm_booking_service_end', '${
				dateAfter( 4 ).iso
			} 10:00:00' );
			update_post_meta( $id, '_vkbm_booking_total_end', '${
				dateAfter( 4 ).iso
			} 10:00:00' );
			update_post_meta( $id, '_vkbm_booking_resource_id', ${ Number( roomId ) } );
			update_post_meta( $id, '_vkbm_booking_service_id', ${ Number( menuId ) } );
			update_post_meta( $id, '_vkbm_booking_status', 'confirmed' );
			echo $id;
			`,
			'later booking'
		);
		// @step 管理画面で業種を宿泊にしておく
		await configureProviderSettings( { industry_preset: 'lodging' } );
		wpCliArgs( [ 'transient', 'delete', '--all' ] );
	} );

	test.afterAll( () => {
		try {
			cleanup();
		} finally {
			restoreSettings();
		}
	} );

	test( '満室日は × と読み上げ状態が出て選べず、最初の満室日はチェックアウトに選べる', async ( {
		page,
	} ) => {
		// @step プランの予約ページを開く
		await page.goto( `/booking/?menu_id=${ menuId }` );
		await expect( page.locator( '.vkbm-stay-calendar' ) ).toBeVisible();

		// @check 2 日後（満室）の日に × が付き、「選べません（満室）」と読み上げられる押せない状態になっている
		const fullDay = await dayButton( page, 2 );
		await expect(
			fullDay.locator( '.vkbm-calendar__day-unavailable-mark' )
		).toHaveText( '×' );
		await expect( fullDay ).toHaveAttribute( 'aria-disabled', 'true' );
		await expect( fullDay ).toHaveAttribute(
			'aria-label',
			/選べません（満室）/
		);
		// aria-disabled の要素は Playwright が通常クリックを止めるため、実際のポインターイベントを強制して防御処理を確かめる。
		// @step 2 日後の日をクリックする
		await fullDay.click( { force: true } );
		// @check 2 日後は選ばれず、「予約できません」の案内が出る
		await expect( await dayButton( page, 2 ) ).toHaveAttribute(
			'aria-pressed',
			'false'
		);
		await expect( page.locator( '.vkbm-lodging__guide' ) ).toContainText(
			'予約できません'
		);

		// @step 1 日後をチェックイン日に選ぶ
		const checkIn = await dayButton( page, 1 );
		const checkoutMetaResponse = page.waitForResponse(
			( response ) =>
				response.url().includes( '/lodging-calendar-meta' ) &&
				response.url().includes( 'check_in_date=' ) &&
				response.ok()
		);
		await checkIn.click();
		await checkoutMetaResponse;
		// @check 1 日後が選択中になる
		await expect( await dayButton( page, 1 ) ).toHaveAttribute(
			'aria-pressed',
			'true'
		);
		// チェックアウトに選べる日は、× を ○ に置き換える（#1131）。
		// @check 2 日後は × が ○ に変わり、「チェックアウト日に選べます」と読み上げられる押せる状態になる
		const checkoutBoundary = await dayButton( page, 2 );
		await expect( checkoutBoundary ).toHaveAttribute(
			'aria-disabled',
			'false'
		);
		await expect( checkoutBoundary ).toHaveAttribute(
			'aria-label',
			/チェックアウト日に選べます/
		);
		await expect(
			checkoutBoundary.locator( '.vkbm-calendar__day-available-mark' )
		).toHaveText( '○' );
		await expect(
			checkoutBoundary.locator( '.vkbm-calendar__day-unavailable-mark' )
		).toHaveCount( 0 );

		// @check 3 日後は「途中に予約できない日があります」と読み上げられる押せない状態で、× も ○ も付かない
		const blocked = await dayButton( page, 3 );
		await expect( blocked ).toHaveAttribute( 'aria-disabled', 'true' );
		await expect( blocked ).toHaveAttribute(
			'aria-label',
			/途中に予約できない日があります/
		);
		await expect(
			blocked.locator( '.vkbm-calendar__day-unavailable-mark' )
		).toHaveText( '' );
		await expect(
			blocked.locator( '.vkbm-calendar__day-available-mark' )
		).toHaveCount( 0 );

		// 日程を選び直して満室日より後をチェックインにしても、前の満室日の × と選択不可状態は残る。
		// @step 「日程を選び直す」ボタンを押し、4 日後（30 泊後が月末になる日は 5 日後）をチェックイン日に選ぶ
		await page.getByRole( 'button', { name: '日程を選び直す' } ).click();
		const laterCheckInOffset = getLaterCheckInOffset();
		const laterCheckIn = await dayButton( page, laterCheckInOffset );
		const laterCheckoutMetaResponse = page.waitForResponse(
			( response ) =>
				response.url().includes( '/lodging-calendar-meta' ) &&
				response.url().includes( 'check_in_date=' ) &&
				response.ok()
		);
		await laterCheckIn.click();
		await laterCheckoutMetaResponse;
		// @check 2 日後の × と押せない状態はそのまま残る
		const fullDayAfterReselect = await dayButton( page, 2 );
		await expect(
			fullDayAfterReselect.locator(
				'.vkbm-calendar__day-unavailable-mark'
			)
		).toHaveText( '×' );
		await expect( fullDayAfterReselect ).toHaveAttribute(
			'aria-disabled',
			'true'
		);

		// 最大30泊を超えるチェックアウト日は、月をまたいでも選べない。
		// @check チェックイン日の 31 日後は「泊数の上限を超えています」と読み上げられる押せない状態で、× は付かない
		const beyondMaximum = await dayButton(
			page,
			laterCheckInOffset + MAX_NIGHTS + 1
		);
		await expect( beyondMaximum ).toHaveAttribute(
			'aria-disabled',
			'true'
		);
		await expect( beyondMaximum ).toHaveAttribute(
			'aria-label',
			/泊数の上限を超えています/
		);
		await expect(
			beyondMaximum.locator( '.vkbm-calendar__day-unavailable-mark' )
		).toHaveText( '' );
	} );

	test( '受付上限外の × の日もチェックイン後はチェックアウトに選べ、○ に変わる', async ( {
		page,
	} ) => {
		const checkInOffset = getAdvanceLimitOffset();
		const checkoutOffset = checkInOffset + 1;
		try {
			// チェックイン日までを受付可能にし、その翌日を受付上限外の × にする。
			// 通常は 1 日後と 2 日後、月末の前日に実行したときだけ 4 日後と 5 日後を使う。
			// @step 管理画面でプランの予約受付期限を「1 日先まで」にしておく
			wpEvalPhp( `
				update_post_meta( ${ Number(
					menuId
				) }, '_vkbm_max_advance_booking_days', ${ checkInOffset } );
			` );
			wpCliArgs( [ 'transient', 'delete', '--all' ] );

			// @step プランの予約ページを開く
			await page.goto( `/booking/?menu_id=${ menuId }` );
			await expect( page.locator( '.vkbm-stay-calendar' ) ).toBeVisible();
			// @check 2 日後は受付期限外として × が付き、押せない状態になっている
			const checkout = await dayButton( page, checkoutOffset );
			await expect(
				checkout.locator( '.vkbm-calendar__day-unavailable-mark' )
			).toHaveText( '×' );
			await expect( checkout ).toHaveAttribute( 'aria-disabled', 'true' );

			// @step 1 日後をチェックイン日に選ぶ
			const checkoutMetaResponse = page.waitForResponse(
				( response ) =>
					response.url().includes( '/lodging-calendar-meta' ) &&
					response.url().includes( 'check_in_date=' ) &&
					response.ok()
			);
			await ( await dayButton( page, checkInOffset ) ).click();
			await checkoutMetaResponse;
			// @check 2 日後は × が ○ に変わり、「チェックアウト日に選べます」と読み上げられる押せる状態になる
			const selectableCheckout = await dayButton( page, checkoutOffset );
			await expect( selectableCheckout ).toHaveAttribute(
				'aria-disabled',
				'false'
			);
			await expect( selectableCheckout ).toHaveAttribute(
				'aria-label',
				/チェックアウト日に選べます/
			);
			await expect(
				selectableCheckout.locator(
					'.vkbm-calendar__day-available-mark'
				)
			).toHaveText( '○' );
			await expect(
				selectableCheckout.locator(
					'.vkbm-calendar__day-unavailable-mark'
				)
			).toHaveCount( 0 );
			// @step 2 日後をチェックアウト日に選ぶ
			await selectableCheckout.click();
			// @check 2 日後が選択中になる
			await expect(
				await dayButton( page, checkoutOffset )
			).toHaveAttribute( 'aria-pressed', 'true' );
		} finally {
			wpEvalPhp( `
				delete_post_meta( ${ Number( menuId ) }, '_vkbm_max_advance_booking_days' );
			` );
			wpCliArgs( [ 'transient', 'delete', '--all' ] );
		}
	} );
} );
