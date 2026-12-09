/**
 * 宿泊の月表示で泊予約を帯として表示する。
 */
// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpEvalPhp, wpCliArgs } from '../utils/helpers';
import { configureProviderSettings } from '../utils/setup';

// @title 宿泊の月表示に週ごとの予約帯と空室を表示する
// @step 泊予約を作成して月表示を開き、帯から編集画面へ移動する
// @check 帯の日時とリンク先、および空室表示が正しい
test( '宿泊の帯と空室表示から予約編集へ進める', async ( { page } ) => {
	let originalSettings = '';
	try {
		originalSettings = wpCliArgs( [
			'option',
			'get',
			'vkbm_provider_settings',
			'--format=json',
		] );
	} catch {
		// 設定が無い状態もテスト後に復元する。
	}
	await configureProviderSettings( { industry_preset: 'lodging' } );
	const resourceId = Number(
		wpEvalPhp(
			`echo wp_insert_post( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish', 'post_title' => 'Test Room' ) );`
		).trim()
	);
	const bookingId = wpEvalPhp( `
		$id = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_title' => 'Issue 944 stay' ) );
		update_post_meta( $id, '_vkbm_booking_resource_id', ${ resourceId } );
		update_post_meta( $id, '_vkbm_booking_service_start', '2026-10-03 15:00:00' );
		update_post_meta( $id, '_vkbm_booking_service_end', '2026-10-06 10:00:00' );
		update_post_meta( $id, '_vkbm_booking_total_end', '2026-10-06 10:00:00' );
		update_post_meta( $id, '_vkbm_booking_nights', 3 );
		update_post_meta( $id, '_vkbm_booking_status', 'confirmed' );
		update_post_meta( $id, '_vkbm_booking_customer_name', 'Test Guest' );
		echo $id;
	` ).trim();
	try {
		const bookingRows = wpEvalPhp( `
			$page = new \\VKBookingManager\\Admin\\Shift_Dashboard_Page();
			$method = new ReflectionMethod( $page, 'get_bookings_for_month' );
			$method->setAccessible( true );
			echo json_encode( $method->invoke( $page, 2026, 10 ) );
		` );
		expect( bookingRows ).toContain( bookingId );
		await loginAsAdmin( page );
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-shift-dashboard&vkbm_view=month&vkbm_date=2026-10-01'
		);
		const bar = page
			.locator( `.vkbm-month-calendar__bar[href*="post=${ bookingId }"]` )
			.first();
		await expect( bar ).toBeVisible();
		await expect( bar ).toHaveAttribute( 'aria-label', /2026-10-03 15:00/ );
		const availability = page
			.locator( '.vkbm-month-calendar__availability' )
			.first();
		await expect( availability ).toContainText( '空室' );
		const dayBox = await page
			.locator( '.vkbm-month-calendar__day-link' )
			.first()
			.boundingBox();
		const availabilityBox = await availability.boundingBox();
		expect(
			dayBox &&
				availabilityBox &&
				availabilityBox.x > dayBox.x &&
				Math.abs( availabilityBox.y - dayBox.y ) < 12
		).toBeTruthy();
		await bar.click();
		await expect( page ).toHaveURL( new RegExp( `post=${ bookingId }` ) );
	} finally {
		wpEvalPhp(
			`wp_delete_post( ${ Number(
				bookingId
			) }, true ); wp_delete_post( ${ resourceId }, true );`
		);
		if ( originalSettings ) {
			wpCliArgs( [
				'option',
				'update',
				'vkbm_provider_settings',
				originalSettings,
				'--format=json',
			] );
		} else {
			wpCliArgs( [ 'option', 'delete', 'vkbm_provider_settings' ] );
		}
	}
} );
