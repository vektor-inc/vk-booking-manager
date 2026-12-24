// @category 管理画面
import { snapshotOptions } from '../utils/delete-guard-state';
import { test, expect } from '@playwright/test';
import { wpEvalPhp, wpCliArgs, loginAsAdmin } from '../utils/helpers';

test.describe( 'PR #1295: サービスメニュー削除ガード', () => {
	let menu: number;
	let booking: number;
	let restoreLocale = () => {};

	test.beforeAll( async () => {
		// ダイアログの英語ラベルをそろえ、予約が一件あるメニューを用意する。
		restoreLocale = snapshotOptions( [ 'WPLANG' ] );
		wpCliArgs( [ 'site', 'switch-language', 'en_US' ] );
		const ids = wpEvalPhp( `
			$m = wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => 'E2E Menu Delete Guard' ) );
			$b = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'meta_input' => array( '_vkbm_booking_service_id' => $m, '_vkbm_booking_status' => 'confirmed' ) ) );
			echo "$m,$b";
		` )
			.trim()
			.split( ',' )
			.map( Number );
		[ menu, booking ] = ids;
	} );

	test.afterAll( async () => {
		// 予約から先に削除し、次のテストへデータを残さない。
		try {
			wpEvalPhp(
				`wp_delete_post( ${ booking || 0 }, true ); wp_delete_post( ${
					menu || 0
				}, true );`
			);
		} finally {
			restoreLocale();
		}
	} );

	test( '予約付きメニューのキャンセル・ゴミ箱移動・完全削除のガード', async ( {
		page,
	} ) => {
		test.setTimeout( 600000 );
		const initialViewport = page.viewportSize();
		await loginAsAdmin( page );
		await test.step( 'メニュー削除ガード: 個別ゴミ箱ダイアログに件数と予約一覧・編集リンクがある', async () => {
			if ( initialViewport ) {
				await page.setViewportSize( initialViewport );
			}

			// @step 管理者でメニュー一覧を開き、ゴミ箱へ移動を押す

			await page.goto(
				'/wp-admin/edit.php?post_type=vkbm_service_menu&s=E2E+Menu+Delete+Guard'
			);
			const row = page.locator( `#post-${ menu }` );
			await row.hover();
			await row.locator( '.trash a' ).click();
			// @check 警告アイコン・一件の予約・二つの確認リンクが表示される
			const dialog = page.getByRole( 'alertdialog' );
			await expect(
				dialog.locator( '.dashicons-warning' )
			).toBeVisible();
			await expect( dialog ).toContainText( '1 active booking' );
			await expect(
				dialog.getByRole( 'link', {
					name: 'Check the active bookings',
				} )
			).toHaveAttribute(
				'href',
				new RegExp(
					`vkbm_service_menu_id=${ menu }.*vkbm_booking_active_only=1`
				)
			);
			await expect(
				dialog.getByRole( 'link', { name: 'Open the edit screen' } )
			).toBeVisible();
			await expect(
				dialog.getByRole( 'button', { name: 'Cancel', exact: true } )
			).toBeFocused();
			// @step キャンセルする
			await dialog
				.getByRole( 'button', { name: 'Cancel', exact: true } )
				.click();
			// @check メニューが公開されたまま残る
			await expect( dialog ).toBeHidden();
			expect(
				wpEvalPhp( `echo get_post_status( ${ menu } );` ).trim()
			).toBe( 'publish' );
		} );
		await test.step( 'メニュー削除ガード: 続行するとゴミ箱へ移動し黄色の通知が出る', async () => {
			if ( initialViewport ) {
				await page.setViewportSize( initialViewport );
			}

			// @step 警告ダイアログからゴミ箱移動を続行する

			await page.goto(
				'/wp-admin/edit.php?post_type=vkbm_service_menu&s=E2E+Menu+Delete+Guard'
			);
			const row = page.locator( `#post-${ menu }` );
			await row.hover();
			await row.locator( '.trash a' ).click();
			await page
				.getByRole( 'alertdialog' )
				.getByRole( 'button', { name: 'Move to Trash anyway' } )
				.click();
			// @check 警告通知に件数と日時変更への影響が表示される
			const notice = page.locator(
				'.vkbm-resource-guard-notice.notice-warning'
			);
			await expect( notice ).toBeVisible( { timeout: 15000 } );
			await expect( notice ).toContainText( '1 active booking' );
			await expect( notice ).toContainText( 'reschedule' );
			expect(
				wpEvalPhp( `echo get_post_status( ${ menu } );` ).trim()
			).toBe( 'trash' );
		} );
		await test.step( 'メニュー削除ガード: 完全削除は赤いブロックダイアログで止まる', async () => {
			if ( initialViewport ) {
				await page.setViewportSize( initialViewport );
			}

			// @step メニューをゴミ箱に入れ、一覧から完全削除を押す
			wpEvalPhp( `wp_trash_post( ${ menu } );` );

			await page.goto(
				'/wp-admin/edit.php?post_type=vkbm_service_menu&post_status=trash&s=E2E+Menu+Delete+Guard'
			);
			const row = page.locator( `#post-${ menu }` );
			await row.hover();
			await row.locator( '.delete a' ).click();
			// @check ブロック理由・全予約へのリンク・閉じるボタンだけが表示される
			const dialog = page.getByRole( 'alertdialog' );
			await expect(
				dialog.locator( '.dashicons-dismiss' )
			).toBeVisible();
			await expect( dialog ).toContainText(
				'cannot be permanently deleted'
			);
			await expect( dialog.getByRole( 'button' ) ).toHaveCount( 1 );
			await expect(
				dialog.getByRole( 'link', {
					name: 'Check the linked bookings',
				} )
			).toHaveAttribute(
				'href',
				new RegExp( `vkbm_service_menu_id=${ menu }$` )
			);
			expect(
				wpEvalPhp( `echo get_post_status( ${ menu } );` ).trim()
			).toBe( 'trash' );
		} );
	} );
} );
