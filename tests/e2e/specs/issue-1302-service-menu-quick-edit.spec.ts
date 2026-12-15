/**
 * #1302 クイック編集による予約可能日の意図しない解除を防ぐ。
 */
// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpEvalPhp } from '../utils/helpers';

let menuId = '';
const dates = [ { type: 'single', date: '2000-01-01' } ];

test.describe( 'サービスメニューのクイック編集', () => {
	test.beforeAll( () => {
		// 過去の日付だけを指定したメニューを用意する。
		menuId = wpEvalPhp( `
			$id = wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => 'E2E1302 過去の日付指定' ) );
			update_post_meta( $id, '_vkbm_staff_all', '1' );
			update_post_meta( $id, '_vkbm_reservation_day_type', 'custom_date' );
			update_post_meta( $id, '_vkbm_reservation_custom_dates', array( array( 'type' => 'single', 'date' => '2000-01-01' ) ) );
			echo $id;
		` ).trim();
	} );

	test.afterAll( () => {
		// このテストが作ったメニューだけを削除する。
		if ( /^\d+$/.test( menuId ) ) {
			wpEvalPhp( `wp_delete_post( ${ menuId }, true );` );
		}
	} );

	/*
	 * @title 過去日だけの日付指定をクイック編集で保持
	 * @step メニュー一覧でクイック編集を開き、料金だけを変更して更新する。
	 * @check 日付指定の種別と保存済みの日付行が消えない。
	 */
	test( '料金だけを変えても過去の日付指定を保持する', async ( { page } ) => {
		await loginAsAdmin( page );
		await page.goto( '/wp-admin/edit.php?post_type=vkbm_service_menu' );
		const row = page.locator( `#post-${ menuId }` );
		await row.hover();
		await row.locator( '.editinline' ).click();
		const editor = page.locator( `#edit-${ menuId }` );
		await editor
			.locator( 'input[name="vkbm_service_menu_quick[base_price]"]' )
			.fill( '1200' );
		await editor.locator( '.save' ).click();
		await expect( editor ).toBeHidden();

		// 画面の表示だけでなく、保存されたメタを確認する。
		const saved = JSON.parse(
			wpEvalPhp( `echo wp_json_encode( array(
			'type' => get_post_meta( ${ menuId }, '_vkbm_reservation_day_type', true ),
			'dates' => get_post_meta( ${ menuId }, '_vkbm_reservation_custom_dates', true ),
			'price' => get_post_meta( ${ menuId }, '_vkbm_base_price', true ),
		) );` )
		);
		expect( saved ).toEqual( {
			type: 'custom_date',
			dates,
			price: '1200',
		} );
	} );
} );
