/**
 * issue #1258: 共通タブから項目の対象サービスメニューを設定する。
 */
// @category 管理画面
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { test, expect } from '@playwright/test';
import { getServiceMenuId, loginAsAdmin, wpEvalPhp } from '../utils/helpers';

const SETTINGS_URL =
	'/wp-admin/admin.php?page=vkbm-provider-settings&tab=booking-fields';

test.describe( 'issue #1258・#1152: 予約時の入力項目', () => {
	let restoreSettings = () => {};
	let addedMenuId = 0;

	test.beforeAll( () => {
		restoreSettings = snapshotProviderSettings();
	} );

	test.afterAll( () => {
		try {
			if ( addedMenuId > 0 ) {
				wpEvalPhp( `wp_delete_post( ${ addedMenuId }, true );` );
			}
		} finally {
			restoreSettings();
		}
	} );

	test( 'issue #1258・#1152: 対象メニュー・選択肢・数値とエラーの配置', async ( {
		page,
	} ) => {
		test.setTimeout( 600000 );
		const initialViewport = page.viewportSize();
		await loginAsAdmin( page );
		await test.step( '#1258/#1152: メニューを選択して保存すると対象メニューだけに項目が残る', async () => {
			// @check #1258/#1152: メニューを選択して保存すると対象メニューだけに項目が残ることを確認する
			if ( initialViewport ) {
				await page.setViewportSize( initialViewport );
			}

			addedMenuId = Number(
				wpEvalPhp(
					"echo wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => 'Menu B E2E' ) );"
				)
			);
			// 一覧の順序に依存せず、共通メニューから担当者を複製する。
			const sourceMenuId = Number( getServiceMenuId() );
			const menuIds = [ addedMenuId, sourceMenuId ];
			expect( menuIds.length ).toBeGreaterThanOrEqual( 2 );
			wpEvalPhp(
				`update_post_meta( ${ addedMenuId }, '_vkbm_staff_ids', get_post_meta( ${ sourceMenuId }, '_vkbm_staff_ids', true ) );`
			);
			wpEvalPhp(
				"$settings = get_option( 'vkbm_provider_settings', array() ); $settings['booking_custom_fields'] = array(); update_option( 'vkbm_provider_settings', $settings );"
			);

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
						expect(
							Math.abs( actions!.y - required!.y )
						).toBeLessThan( 2 );
						expect( actions!.x ).toBeGreaterThan( required!.x );
					}
				}
			}
			await page.setViewportSize( { width: 1100, height: 900 } );
			await row
				.locator( 'select[name$="[target]"]' )
				.selectOption( 'selected' );
			await row
				.locator(
					`input[name$="[menu_ids][]"][value="${ menuIds[ 0 ] }"]`
				)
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
				.locator(
					`input[name$="[menu_ids][]"][value="${ menuIds[ 1 ] }"]`
				)
				.check();
			await page.locator( '#submit' ).click();
			await page.goto( SETTINGS_URL );
			const saved = page
				.locator( '.vkbm-booking-custom-field-row' )
				.first();
			await expect(
				saved.locator( 'select[name$="[target]"]' )
			).toHaveValue( 'selected' );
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
				await page
					.locator( '.vkbm-plan-summary__action' )
					.first()
					.click();
				await expect( page.getByLabel( shown ) ).toBeVisible();
				await expect( page.getByLabel( hidden ) ).toHaveCount( 0 );
			}
		} );
		await test.step( '#1258/#1152: 選択肢と数値の既定値を保存し、再表示できる', async () => {
			// @check #1258/#1152: 選択肢と数値の既定値を保存し、再表示できることを確認する
			if ( initialViewport ) {
				await page.setViewportSize( initialViewport );
			}

			wpEvalPhp(
				" $settings = get_option( 'vkbm_provider_settings', array() ); $settings['booking_custom_fields'] = array(); update_option( 'vkbm_provider_settings', $settings ); "
			);

			await page.goto( SETTINGS_URL );

			// @step 既存の設定を残したまま、新しい3種類の入力項目を追加する。
			for ( const [ label, type, detail ] of [
				[ 'Dinner course E2E', 'select', 'Pine\nBamboo' ],
				[ 'Breakfast E2E', 'radio', 'Yes\nNo' ],
				[ 'Age E2E', 'number', '0' ],
			] ) {
				await page.locator( '#vkbm-booking-custom-field-add' ).click();
				const row = page
					.locator( '.vkbm-booking-custom-field-row' )
					.last();
				await row.locator( 'input[name$="[label]"]' ).fill( label );
				await row
					.locator( 'select[name$="[type]"]' )
					.selectOption( type );
				if ( type === 'number' ) {
					await row
						.locator( 'input[name$="[default_value]"]' )
						.fill( detail );
				} else {
					await row
						.locator( 'textarea[name$="[choices]"]' )
						.fill( detail );
				}
			}
			await page.locator( '#submit' ).click();
			await page.goto( SETTINGS_URL );

			// @step 保存後も種類、選択肢、明示的な 0 が残ることを確認する。
			const course = page
				.locator( '.vkbm-booking-custom-field-row' )
				.filter( {
					has: page.locator( 'input[value="Dinner course E2E"]' ),
				} );
			const breakfast = page
				.locator( '.vkbm-booking-custom-field-row' )
				.filter( {
					has: page.locator( 'input[value="Breakfast E2E"]' ),
				} );
			const age = page
				.locator( '.vkbm-booking-custom-field-row' )
				.filter( { has: page.locator( 'input[value="Age E2E"]' ) } );
			await expect(
				course.locator( 'select[name$="[type]"]' )
			).toHaveValue( 'select' );
			await expect(
				course.locator( 'textarea[name$="[choices]"]' )
			).toHaveValue( 'Pine\nBamboo' );
			await expect(
				breakfast.locator( 'select[name$="[type]"]' )
			).toHaveValue( 'radio' );
			await expect(
				breakfast.locator( 'textarea[name$="[choices]"]' )
			).toHaveValue( 'Yes\nNo' );
			await expect( age.locator( 'select[name$="[type]"]' ) ).toHaveValue(
				'number'
			);
			await expect(
				age.locator( 'input[name$="[default_value]"]' )
			).toHaveValue( '0' );
			// @step 共通の必須設定、操作ボタン、種類固有の入力の順に置き、最後を子グループに収める。
			await expect(
				age.locator( '.vkbm-booking-custom-field-row__required' )
			).toBeVisible();
			await expect(
				age.locator( 'select[name$="[type]"]' )
			).toHaveAccessibleName( '入力欄の種類' );
			await expect(
				age.locator( '.vkbm-booking-custom-field-row__type-options' )
			).toHaveAccessibleName( '種類別の設定' );
			await expect(
				age.locator(
					'.vkbm-booking-custom-field-row__type-options input[name$="[default_value]"]'
				)
			).toBeVisible();
			expect(
				await age
					.locator( '.vkbm-booking-custom-field-row__required' )
					.evaluate( ( element ) => {
						const actions = element.nextElementSibling;
						return (
							actions?.classList.contains(
								'vkbm-booking-custom-field-row__actions'
							) &&
							actions.nextElementSibling?.tagName === 'FIELDSET'
						);
					} )
			).toBe( true );
		} );
		await test.step( '#1258/#1152: 項目名エラーが増えても種類選択と上端が揃う', async () => {
			// @check #1258/#1152: 項目名エラーが増えても種類選択と上端が揃うことを確認する
			if ( initialViewport ) {
				await page.setViewportSize( initialViewport );
			}

			await page.goto( SETTINGS_URL );
			await page.locator( '#vkbm-booking-custom-field-add' ).click();
			const row = page.locator( '.vkbm-booking-custom-field-row' ).last();
			const labelInput = row.locator(
				'.vkbm-booking-custom-field-row__label input'
			);
			const typeSelect = row.locator( 'select[name$="[type]"]' );

			for ( const width of [ 1280, 390 ] ) {
				await page.setViewportSize( { width, height: 900 } );
				// @step 通常時と入力直下にエラーが増えた状態の両方で配置を測る。
				for ( const showError of [ false, true ] ) {
					await row
						.locator( '.vkbm-booking-custom-field-row__label' )
						.evaluate( ( element, withError ) => {
							element.querySelector( '[role="alert"]' )?.remove();
							if ( withError ) {
								const alert = document.createElement( 'p' );
								alert.className =
									'vkbm-alert vkbm-alert__danger';
								alert.setAttribute( 'role', 'alert' );
								alert.textContent = '項目名を入力してください';
								element.append( alert );
							}
						}, showError );
					const labelBox = ( await labelInput.boundingBox() )!;
					const typeBox = ( await typeSelect.boundingBox() )!;
					if ( width === 1280 ) {
						expect(
							Math.abs( labelBox.y - typeBox.y )
						).toBeLessThanOrEqual( 1 );
					} else {
						expect( typeBox.y ).toBeGreaterThan(
							labelBox.y + labelBox.height
						);
					}
					await expect(
						row.locator(
							'.vkbm-booking-custom-field-row__required'
						)
					).toBeVisible();
					await expect(
						row
							.locator(
								'.vkbm-booking-custom-field-row__actions button'
							)
							.first()
					).toBeVisible();
				}
			}
		} );
	} );
} );
