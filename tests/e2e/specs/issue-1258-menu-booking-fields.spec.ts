/**
 * issue #1258: 共通タブから項目の対象サービスメニューを設定する。
 */
// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpEvalPhp } from '../utils/helpers';

const SETTINGS_URL =
	'/wp-admin/admin.php?page=vkbm-provider-settings&tab=booking-fields';

test.describe( 'issue #1258: メニュー別の入力項目', () => {
	let originalSettings: string;
	let addedMenuId = 0;

	test.beforeAll( () => {
		originalSettings = wpEvalPhp(
			"echo base64_encode( wp_json_encode( get_option( 'vkbm_provider_settings', false ) ) );"
		).trim();
	} );

	test.afterAll( () => {
		wpEvalPhp( `
			$original = json_decode( base64_decode( '${ originalSettings }' ), true );
			if ( false === $original ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $original );
			}
		` );
		if ( addedMenuId > 0 ) {
			wpEvalPhp( `wp_delete_post( ${ addedMenuId }, true );` );
		}
	} );

	test( 'メニューを選択して保存すると対象メニューだけに項目が残る', async ( {
		page,
	} ) => {
		test.setTimeout( 120000 );
		addedMenuId = Number(
			wpEvalPhp(
				"echo wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => 'Menu B E2E' ) );"
			)
		);
		const menuIds = JSON.parse(
			wpEvalPhp(
				"echo wp_json_encode( get_posts( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'numberposts' => 2, 'fields' => 'ids' ) ) );"
			)
		) as number[];
		expect( menuIds.length ).toBeGreaterThanOrEqual( 2 );
		wpEvalPhp(
			`update_post_meta( ${ addedMenuId }, '_vkbm_staff_ids', get_post_meta( ${ menuIds[ 1 ] }, '_vkbm_staff_ids', true ) );`
		);
		wpEvalPhp(
			"$settings = get_option( 'vkbm_provider_settings', array() ); $settings['booking_custom_fields'] = array(); update_option( 'vkbm_provider_settings', $settings );"
		);
		await loginAsAdmin( page );
		await page.goto( SETTINGS_URL );
		await page.locator( '#vkbm-booking-custom-field-add' ).click();
		const row = page.locator( '.vkbm-booking-custom-field-row' ).last();
		await row.locator( 'input[name$="[label]"]' ).fill( 'Menu A only' );
		await row
			.locator( 'select[name$="[target]"]' )
			.selectOption( 'selected' );
		await expect(
			row.locator( '.vkbm-booking-custom-field-row__menus' )
		).toBeVisible();
		for ( const width of [ 1100, 782 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			for ( const selected of [ true, false ] ) {
				await row
					.locator( 'select[name$="[target]"]' )
					.selectOption( selected ? 'selected' : 'all' );
				const required = await row
					.locator( '.vkbm-booking-custom-field-row__required' )
					.boundingBox();
				const actions = await row
					.locator( '.vkbm-booking-custom-field-row__actions' )
					.boundingBox();
				const target = await row
					.locator( '.vkbm-booking-custom-field-row__target' )
					.boundingBox();
				expect( required && actions && target ).toBeTruthy();
				expect( actions!.y ).toBeLessThan( target!.y );
				if ( width === 1100 ) {
					expect( Math.abs( actions!.y - required!.y ) ).toBeLessThan(
						2
					);
					expect( actions!.x ).toBeGreaterThan( required!.x );
				}
			}
		}
		await page.setViewportSize( { width: 1100, height: 900 } );
		await row
			.locator( 'select[name$="[target]"]' )
			.selectOption( 'selected' );
		await row
			.locator( `input[name$="[menu_ids][]"][value="${ menuIds[ 0 ] }"]` )
			.check();
		await page.locator( '#vkbm-booking-custom-field-add' ).click();
		const secondRow = page
			.locator( '.vkbm-booking-custom-field-row' )
			.last();
		await secondRow
			.locator( 'input[name$="[label]"]' )
			.fill( 'Menu B only' );
		await secondRow
			.locator( 'select[name$="[target]"]' )
			.selectOption( 'selected' );
		await secondRow
			.locator( `input[name$="[menu_ids][]"][value="${ menuIds[ 1 ] }"]` )
			.check();
		await page.locator( '#submit' ).click();
		await page.goto( SETTINGS_URL );
		const saved = page.locator( '.vkbm-booking-custom-field-row' ).first();
		await expect( saved.locator( 'select[name$="[target]"]' ) ).toHaveValue(
			'selected'
		);
		await expect(
			saved.locator( `input[value="${ menuIds[ 0 ] }"]` )
		).toBeChecked();
		const definitions = JSON.parse(
			wpEvalPhp(
				"echo wp_json_encode( get_option( 'vkbm_provider_settings', array() )['booking_custom_fields'] );"
			)
		) as Array< { label: string; menu_ids: number[] } >;
		expect( definitions[ 0 ].label ).toBe( 'Menu A only' );
		expect( definitions[ 0 ].menu_ids ).toContain( menuIds[ 0 ] );
		expect( definitions[ 0 ].menu_ids ).not.toContain( menuIds[ 1 ] );
		expect( definitions[ 1 ].menu_ids ).toContain( menuIds[ 1 ] );
		expect( definitions[ 1 ].menu_ids ).not.toContain( menuIds[ 0 ] );

		// @step 異なる2メニューの確認画面で、相手側の固有項目が混ざらない。
		for ( const [ menuId, shown, hidden ] of [
			[ menuIds[ 0 ], 'Menu A only', 'Menu B only' ],
			[ menuIds[ 1 ], 'Menu B only', 'Menu A only' ],
		] as const ) {
			await page.goto( '/booking/' );
			await page
				.locator(
					`.vkbm-menu-loop__item[data-menu-id="${ menuId }"] .vkbm-menu-loop__button--reserve`
				)
				.first()
				.click();
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );
			await page.locator( '.vkbm-calendar__nav' ).last().click();
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toHaveCount( 0 );
			await page
				.locator(
					'.vkbm-calendar__day--available:not(.vkbm-calendar__day--muted)'
				)
				.first()
				.click();
			await page.locator( '.vkbm-slot-list__item' ).first().click();
			await page.locator( '.vkbm-plan-summary__action' ).first().click();
			await expect( page.getByLabel( shown ) ).toBeVisible();
			await expect( page.getByLabel( hidden ) ).toHaveCount( 0 );
		}
	} );
} );
