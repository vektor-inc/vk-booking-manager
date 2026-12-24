// @category 予約画面・カレンダー
import { test, expect } from '@playwright/test';
import { configureProviderSettings } from '../utils/setup';
import { loginAsAdmin } from '../utils/helpers';

// 共通設定を各テスト前後に無制限へ戻す。
test.beforeEach( async () => {
	// @step 共通設定の「予約可能な最大日数」を 0（無制限）にする
	await configureProviderSettings( {
		provider_max_advance_booking_days: 0,
	} );
} );

test.afterEach( async () => {
	await configureProviderSettings( {
		provider_max_advance_booking_days: 0,
	} );
} );

test.describe( '予約可能期間（Max advance booking period）の設定機能', () => {
	test( '共通設定画面に Max advance booking period フィールドが表示され、保存できること', async ( {
		page,
	} ) => {
		// @step 管理者でログインする
		// 管理画面にログイン
		await loginAsAdmin( page );

		// @step 共通設定画面の「システム」タブを開く
		// プロバイダー設定画面の「システム」タブに直接移動（tab=system クエリパラメータ指定）
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
		);
		await page.waitForLoadState( 'networkidle' );

		// @check 「予約可能な最大日数」の入力欄が表示される
		// Max advance booking period の入力フィールドが存在することを確認
		const maxAdvanceInput = page.locator(
			'#vkbm-provider-max-advance-booking-days'
		);
		await expect( maxAdvanceInput ).toBeVisible( { timeout: 15000 } );

		// @step 「予約可能な最大日数」に 14 を入れて保存する
		// 14 を入力
		await maxAdvanceInput.fill( '14' );

		// フォームを保存
		const submitButton = page.locator( 'input[type="submit"]' ).last();
		await submitButton.click();
		await page.waitForLoadState( 'networkidle' );

		// @step 「システム」タブを開き直す
		// 保存後、システムタブに再アクセスして値を確認
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
		);
		await page.waitForLoadState( 'networkidle' );

		// @check 「予約可能な最大日数」が 14 のまま残っている
		// 保存された値を確認
		const savedValue = await page
			.locator( '#vkbm-provider-max-advance-booking-days' )
			.inputValue();
		expect( savedValue ).toBe( '14' );
	} );
} );
