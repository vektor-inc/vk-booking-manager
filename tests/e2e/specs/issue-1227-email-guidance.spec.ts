/** issue #1227: お客様メールの案内をメール設定で管理する。 */
// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpEvalPhp } from '../utils/helpers';

const URL = '/wp-admin/admin.php?page=vkbm-provider-settings&tab=email';

// @title メール案内の追加・並べ替え・削除・保存
test( '案内と載せるメールの順序を保存する', async ( { page } ) => {
	const original = wpEvalPhp(
		"echo base64_encode( wp_json_encode( get_option( 'vkbm_provider_settings', false ) ) );"
	).trim();
	try {
		wpEvalPhp(
			"$settings = get_option( 'vkbm_provider_settings', array() ); $settings['email_guidance_items'] = array(); update_option( 'vkbm_provider_settings', $settings );"
		);
		await loginAsAdmin( page );
		await page.goto( URL );
		// @step 案内を二つ追加して文章とメールを選ぶ。
		await page.locator( '.vkbm-email-guidance-add' ).click();
		await page.locator( '.vkbm-email-guidance-add' ).click();
		const items = page.locator( '.vkbm-email-guidance-item' );
		// @check 四つの選択肢は WordPress 標準 CSS の下でも縦に揃う。
		const checkRows = await items
			.first()
			.locator( '.vkbm-email-guidance-check' )
			.evaluateAll( ( labels ) =>
				labels.map( ( label ) => label.getBoundingClientRect().top )
			);
		expect( new Set( checkRows ).size ).toBe( 4 );
		await items.nth( 0 ).locator( 'textarea' ).fill( '駐車場' );
		await items.nth( 1 ).locator( 'textarea' ).fill( '持ち物' );
		// @check 並べ替えボタンの読み上げ名は、表示される語で始まる。
		await expect(
			items.nth( 0 ).locator( '.vkbm-email-guidance-up' )
		).toHaveAttribute( 'aria-label', /^上へ: 案内 1$/ );
		await expect(
			items.nth( 0 ).locator( '.vkbm-email-guidance-down' )
		).toHaveAttribute( 'aria-label', /^下へ: 案内 1$/ );
		await items
			.nth( 1 )
			.locator( '[data-target="cancelled_customer"]' )
			.check();
		await items
			.nth( 1 )
			.locator( '[data-target="pending_customer"]' )
			.uncheck();
		// @step 二番目を上へ動かし、別の案内を追加して削除する。
		await items.nth( 1 ).locator( '.vkbm-email-guidance-up' ).click();
		await expect( items.nth( 0 ).locator( 'textarea' ) ).toHaveValue(
			'持ち物'
		);
		await expect(
			items.nth( 0 ).locator( '.vkbm-email-guidance-up' )
		).toBeFocused();
		await page.locator( '.vkbm-email-guidance-add' ).click();
		await items.nth( 2 ).locator( '.vkbm-email-guidance-remove' ).click();
		// @check 保存後も並びと選択したメールが保たれる。
		await page.locator( '#submit' ).click();
		await page.goto( URL );
		await expect( items ).toHaveCount( 2 );
		await expect( items.nth( 0 ).locator( 'textarea' ) ).toHaveValue(
			'持ち物'
		);
		await expect( items.nth( 1 ).locator( 'textarea' ) ).toHaveValue(
			'駐車場'
		);
		await expect(
			items.nth( 0 ).locator( '[data-target="cancelled_customer"]' )
		).toBeChecked();
		await expect(
			items.nth( 0 ).locator( '[data-target="pending_customer"]' )
		).not.toBeChecked();
	} finally {
		wpEvalPhp(
			`$original = json_decode( base64_decode( '${ original }' ), true ); if ( false === $original ) { delete_option( 'vkbm_provider_settings' ); } else { update_option( 'vkbm_provider_settings', $original ); }`
		);
	}
} );

// @title 言語追加後もメール設定で編集した案内が残る
test( '言語を追加した状態で案内の編集を保存する', async ( { page } ) => {
	const originalSettings = wpEvalPhp(
		"echo base64_encode( wp_json_encode( get_option( 'vkbm_provider_settings', false ) ) );"
	).trim();
	const originalLabels = wpEvalPhp(
		"echo base64_encode( wp_json_encode( get_option( 'vkbm_multilingual_labels', false ) ) );"
	).trim();
	try {
		wpEvalPhp(
			"$settings = get_option( 'vkbm_provider_settings', array() ); $settings['email_guidance_items'] = array(); update_option( 'vkbm_provider_settings', $settings ); delete_option( 'vkbm_multilingual_labels' );"
		);
		await loginAsAdmin( page );
		await page.goto( URL );
		await page.locator( '.vkbm-email-guidance-add' ).click();
		await page
			.locator( '.vkbm-email-guidance-item textarea' )
			.fill( '元の案内' );
		await page.locator( '#submit' ).click();
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-provider-settings&tab=multilingual'
		);
		await page
			.locator( '#vkbm-multilingual-add-locale' )
			.selectOption( 'en_US' );
		await page.locator( '#vkbm-multilingual-add' ).click();
		await page.locator( '#submit' ).click();
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-provider-settings&tab=multilingual'
		);
		// @check 案内の入力欄は、同じ言語の既存の入力欄と左端を揃える。
		const inputEdges = await page.evaluate( () => ( {
			guidance: document
				.querySelector( '.vkbm-multilingual__guidance-item textarea' )
				?.getBoundingClientRect().left,
			existing: document
				.querySelector( '.vkbm-multilingual__terms-table input' )
				?.getBoundingClientRect().left,
		} ) );
		expect( inputEdges.guidance ).toBe( inputEdges.existing );
		await page.goto( URL );
		const items = page.locator( '.vkbm-email-guidance-item' );
		await items.first().locator( 'textarea' ).fill( '編集した案内' );
		await page.locator( '.vkbm-email-guidance-add' ).click();
		await items.nth( 1 ).locator( 'textarea' ).fill( '追加した案内' );
		await page.locator( '#submit' ).click();
		await page.goto( URL );
		await expect( items ).toHaveCount( 2 );
		await expect( items.first().locator( 'textarea' ) ).toHaveValue(
			'編集した案内'
		);
		await expect( items.nth( 1 ).locator( 'textarea' ) ).toHaveValue(
			'追加した案内'
		);
		// @step 言語の訳欄があるまま案内をすべて削除して保存する。
		await items.first().locator( '.vkbm-email-guidance-remove' ).click();
		await items.first().locator( '.vkbm-email-guidance-remove' ).click();
		await expect( items ).toHaveCount( 0 );
		await page.locator( '#submit' ).click();
		await page.goto( URL );
		// @check 保存後も案内は 0 件で、設定画面を開ける。
		await expect( items ).toHaveCount( 0 );
		expect(
			wpEvalPhp(
				"echo count( get_option( 'vkbm_provider_settings', array() )['email_guidance_items'] ?? array() );"
			).trim()
		).toBe( '0' );
	} finally {
		wpEvalPhp(
			`$settings = json_decode( base64_decode( '${ originalSettings }' ), true ); if ( false === $settings ) { delete_option( 'vkbm_provider_settings' ); } else { update_option( 'vkbm_provider_settings', $settings ); } $labels = json_decode( base64_decode( '${ originalLabels }' ), true ); if ( false === $labels ) { delete_option( 'vkbm_multilingual_labels' ); } else { update_option( 'vkbm_multilingual_labels', $labels ); }`
		);
	}
} );
