import { expect, type Page } from '@playwright/test';
import { wpEvalPhp } from './helpers';
/** 東京時刻で翌月1日を求める。 */
export function resolveNextMonthFirstDay(): {
	year: number;
	month: number;
	iso: string;
} {
	// 実行時点の東京時刻の「当月」を取得する（ロケール表記に依存しないよう数値で取る）。
	const parts = new Intl.DateTimeFormat( 'en', {
		timeZone: 'Asia/Tokyo',
		year: 'numeric',
		month: 'numeric',
	} ).formatToParts( new Date() );
	const curYear = Number( parts.find( ( p ) => p.type === 'year' )?.value );
	// month は 1-12。Date.UTC は 0-11 なので、当月の数値（1-12）をそのまま
	// 月インデックスに渡すと「翌月」を指す（例: 当月7 → index 7 = 8月ではなく、
	// 当月7を 0-based に直すと 6、+1 して 7 = 翌月の 0-based index）。
	const curMonth = Number( parts.find( ( p ) => p.type === 'month' )?.value );

	// 当月(1-12)を 0-based(curMonth-1) に直し +1 した index で「翌月1日」を作る。
	// Date.UTC は 12（範囲外）を翌年1月へ正しく繰り上げてくれる。
	const nextFirst = new Date( Date.UTC( curYear, curMonth, 1 ) );
	const year = nextFirst.getUTCFullYear();
	const month = nextFirst.getUTCMonth() + 1; // 1-12 に戻す
	const iso = `${ year }-${ String( month ).padStart( 2, '0' ) }-01`;
	return { year, month, iso };
}
export const NEXT_MONTH_FIRST = resolveNextMonthFirstDay();
export const FRONT_TEST_DATE = NEXT_MONTH_FIRST.iso;
export const FRONT_TEST_YEAR = NEXT_MONTH_FIRST.year;
export const FRONT_TEST_MONTH = NEXT_MONTH_FIRST.month;
export const FRONT_BASE_HOUR_FULFILLED = '09:00';
export const FRONT_BASE_HOUR_PENDING = '11:00';
/**
 * 指名OFF・複数人予約ONで最大5名・最少3名のメニューを準備する。
 * @param menuId
 * @param staffId
 */
export function setupGroupSessionMenu( menuId: string, staffId: string ): void {
	const id = Number.parseInt( menuId, 10 );
	const sid = Number.parseInt( staffId, 10 );
	const phpCode = `
		// provider ゲート: 指名OFF・予約枠の定員ON（#326 で新キー slot_capacity_enabled に改名）
		$s = get_option( 'vkbm_provider_settings', array() );
		$s['staff_enabled'] = 0;
		$s['slot_capacity_enabled'] = 1;
		unset( $s['multiple_guests_enabled'] );
		update_option( 'vkbm_provider_settings', $s );

		// メニュー: 最大5・最小3・複数人予約ON・所要60分・スタッフ割当・締切/事前制限なし
		update_post_meta( ${ id }, '_vkbm_max_capacity', 5 );
		update_post_meta( ${ id }, '_vkbm_min_capacity', 3 );
		update_post_meta( ${ id }, '_vkbm_allow_multiple_guests', '1' );
		update_post_meta( ${ id }, '_vkbm_duration_minutes', 60 );
		update_post_meta( ${ id }, '_vkbm_reservation_deadline_hours', 0 );
		update_post_meta( ${ id }, '_vkbm_max_advance_booking_days', 0 );
		update_post_meta( ${ id }, '_vkbm_staff_ids', array( ${ sid } ) );
		delete_post_meta( ${ id }, '_vkbm_fixed_start_times' );
		echo 'ok';
	`;
	wpEvalPhp( phpCode );
}
/**
 * 対象月の毎日のシフトを用意する。
 * @param staffId
 * @param year
 * @param month
 */
export function ensureShiftForMonth(
	staffId: string,
	year: number,
	month: number
): void {
	const sid = Number.parseInt( staffId, 10 );
	const y = Number.parseInt( String( year ), 10 );
	const m = Number.parseInt( String( month ), 10 );
	const phpCode = `
		$resource_id = ${ sid };
		$year = ${ y };
		$month = ${ m };
		$days_in_month = (int) date( 't', mktime( 0, 0, 0, $month, 1, $year ) );
		$days = array();
		for ( $d = 1; $d <= $days_in_month; $d++ ) {
			$days[ $d ] = array(
				'status' => 'open',
				'slots'  => array( array( 'start' => '09:00', 'end' => '18:00' ) ),
			);
		}
		$existing = get_posts( array(
			'post_type'   => 'vkbm_shift',
			'post_status' => 'any',
			'meta_query'  => array(
				array( 'key' => '_vkbm_shift_resource_id', 'value' => $resource_id ),
				array( 'key' => '_vkbm_shift_year', 'value' => $year ),
				array( 'key' => '_vkbm_shift_month', 'value' => $month ),
			),
			'fields'      => 'ids',
		) );
		if ( ! empty( $existing ) ) {
			$post_id = $existing[0];
			update_post_meta( $post_id, '_vkbm_shift_days', $days );
		} else {
			$post_id = wp_insert_post( array(
				'post_type'   => 'vkbm_shift',
				'post_status' => 'publish',
				'post_title'  => sprintf( '%d-%02d Staff %d', $year, $month, $resource_id ),
			) );
			update_post_meta( $post_id, '_vkbm_shift_resource_id', $resource_id );
			update_post_meta( $post_id, '_vkbm_shift_year', $year );
			update_post_meta( $post_id, '_vkbm_shift_month', $month );
			update_post_meta( $post_id, '_vkbm_shift_days', $days );
		}
		echo $post_id;
	`;
	wpEvalPhp( phpCode );
}
export const CLEAR_TRANSIENTS_PHP = `
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
		wp_cache_flush();
`;
/**
 * 指定枠へ予約を投入し、空き状況のキャッシュを消す。
 * @param serviceId
 * @param staffId
 * @param date
 * @param startTime
 * @param endTime
 * @param guests
 * @param status
 */
export function createBooking(
	serviceId: string,
	staffId: string,
	date: string,
	startTime: string,
	endTime: string,
	guests: number,
	status: string
): string {
	const svc = Number.parseInt( serviceId, 10 );
	const sid = Number.parseInt( staffId, 10 );
	const g = Number.parseInt( String( guests ), 10 );
	// date / time / status はホワイトリスト的に厳格検証してから埋め込む。
	if ( ! /^\d{4}-\d{2}-\d{2}$/.test( date ) ) {
		throw new Error( `Invalid date: ${ date }` );
	}
	if (
		! /^\d{2}:\d{2}$/.test( startTime ) ||
		! /^\d{2}:\d{2}$/.test( endTime )
	) {
		throw new Error( `Invalid time: ${ startTime }-${ endTime }` );
	}
	if (
		! [ 'confirmed', 'pending', 'cancelled', 'no_show' ].includes( status )
	) {
		throw new Error( `Invalid status: ${ status }` );
	}
	const phpCode = `
		$bid = wp_insert_post( array(
			'post_type'   => 'vkbm_booking',
			'post_status' => 'publish',
			'post_title'  => 'E2E PR311 booking',
		) );
		update_post_meta( $bid, '_vkbm_booking_service_start', '${ date } ${ startTime }:00' );
		update_post_meta( $bid, '_vkbm_booking_service_end', '${ date } ${ endTime }:00' );
		update_post_meta( $bid, '_vkbm_booking_total_end', '${ date } ${ endTime }:00' );
		update_post_meta( $bid, '_vkbm_booking_resource_id', ${ sid } );
		update_post_meta( $bid, '_vkbm_booking_service_id', ${ svc } );
		update_post_meta( $bid, '_vkbm_booking_guests', ${ g } );
		update_post_meta( $bid, '_vkbm_booking_status', '${ status }' );
		${ CLEAR_TRANSIENTS_PHP }
		echo $bid;
	`;
	return wpEvalPhp( phpCode );
}
/** 予約を削除し、空き状況のキャッシュを消す。 */
export function deleteAllBookings(): void {
	wpEvalPhp( `
		foreach ( get_posts( array(
			'post_type'   => 'vkbm_booking',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		) ) as $bid ) {
			wp_delete_post( $bid, true );
		}
		${ CLEAR_TRANSIENTS_PHP }
		echo 'ok';
	` );
}
/**
 * 翌月1日を選び、時間枠の表示を待つ。
 * @param page
 * @param menuId
 */
export async function selectNextMonthDayOne(
	page: Page,
	menuId: string
): Promise< void > {
	await page.goto( '/booking/' );
	const reserveLink = page
		.locator(
			`.vkbm-menu-loop__item[data-menu-id="${ menuId }"] .vkbm-menu-loop__button--reserve`
		)
		.first();
	await reserveLink.waitFor( { state: 'visible', timeout: 15000 } );

	const isCalendarMeta = ( res: {
		url: () => string;
		status: () => number;
	} ) => res.url().includes( 'calendar-meta' ) && res.status() === 200;

	// 最初の月の応答を取りこぼさないよう、押す前に待ち受けを作る。
	const initialMeta = page.waitForResponse( isCalendarMeta, {
		timeout: 30000,
	} );
	await reserveLink.click();
	await page
		.locator( '.vkbm-calendar' )
		.first()
		.waitFor( { state: 'visible', timeout: 15000 } );
	await initialMeta;
	await expect( page.locator( '.vkbm-calendar__spinner' ) ).toHaveCount( 0 );

	// 対象日は翌月のため「次の月」へ 1 回進める。
	const heading = page.locator( '.vkbm-calendar__current' );
	const before = await heading.textContent();
	await Promise.all( [
		page.waitForResponse( isCalendarMeta, { timeout: 30000 } ),
		page.locator( '.vkbm-calendar__nav' ).last().click(),
	] );
	await expect( heading ).not.toHaveText( before ?? '' );
	await expect( page.locator( '.vkbm-calendar__spinner' ) ).toHaveCount( 0 );

	// 全日 available のため、ラベルが「1」かつ muted でない（当月内）セルを選ぶ。
	const dayOne = page
		.locator(
			'.vkbm-calendar__day--available:not(.vkbm-calendar__day--muted)'
		)
		.filter( {
			has: page
				.locator( '.vkbm-calendar__day-label' )
				.filter( { hasText: /^1$/ } ),
		} )
		.first();
	await dayOne.waitFor( { state: 'visible', timeout: 15000 } );
	await dayOne.click();
	await page
		.locator( '.vkbm-slot-list__item' )
		.first()
		.waitFor( { state: 'visible', timeout: 15000 } );
}
