// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpEvalPhp } from '../utils/helpers';

// @title ゲストのメール確認設定は受付方法と予約ステータスに応じて切り替わる
test( 'guest tentative settings controls', async ( { page } ) => {
	// @step 管理画面のシステム設定を開き、ゲスト予約を選ぶ
	const originalExists =
		wpEvalPhp(
			'echo false === get_option( "vkbm_provider_settings", false ) ? "0" : "1";'
		) === '1';
	const original = wpEvalPhp(
		'echo base64_encode( maybe_serialize( get_option( "vkbm_provider_settings", array() ) ) );'
	);
	try {
		await loginAsAdmin( page );
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
		);
		const customerMode = page.locator(
			'[name="vkbm_provider_settings[booking_customer_mode]"]'
		);
		const verificationRow = page.locator(
			'#vkbm-guest-email-verification-row'
		);
		await customerMode.selectOption( 'guest' );
		await page
			.locator( '#vkbm-provider-booking-status-mode' )
			.selectOption( 'pending' );
		await expect( verificationRow ).toBeVisible();
		await expect(
			verificationRow.locator( 'input[value="0"]' )
		).toBeEnabled();

		// @step 予約ステータスを即時確定へ切り替える
		await page
			.locator( '#vkbm-provider-booking-status-mode' )
			.selectOption( 'confirmed' );
		// @check リンク不要の選択肢が選べず、理由が見える
		await expect(
			verificationRow.locator( 'input[value="0"]' )
		).toBeDisabled();
		await expect(
			page.locator( '#vkbm-guest-email-verification-disabled' )
		).toBeVisible();

		// @step 予約の受付方法を会員のみへ切り替える
		await customerMode.selectOption( 'member' );
		// @check ゲスト向け設定の行全体が隠れる
		await expect( verificationRow ).toBeHidden();
	} finally {
		const encoded = JSON.stringify( original );
		wpEvalPhp(
			originalExists
				? `update_option( "vkbm_provider_settings", maybe_unserialize( base64_decode( ${ encoded } ) ) );`
				: 'delete_option( "vkbm_provider_settings" );'
		);
	}
} );
