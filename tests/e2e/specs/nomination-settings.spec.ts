import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
// @category スタッフ指名
import { test, expect } from '@playwright/test';
import { mkdirSync } from 'fs';
import { loginAsAdmin, setStaffEnabled } from '../utils/helpers';

let restoreSettings: ( () => void ) | undefined;

test.describe( '指名機能の使用 設定トグルテスト（PR #141）', () => {
	test.beforeAll( () => {
		restoreSettings = snapshotProviderSettings();
		// グローバルセットアップでテストデータは作成済み
		// Test data already created by global setup
		// デフォルトで指名機能を有効にしておく
		// @step 基本設定の「指名機能の使用」を「有効」にしておく
		mkdirSync( '/tmp/review-assets/vk-booking-manager-pro/pr-141', {
			recursive: true,
		} );
		setStaffEnabled( true );
	} );

	test.afterAll( () => {
		restoreSettings?.();
	} );

	test( 'PR #141 指名設定の初期表示・無効化・表記・再有効化', async ( {
		page,
	} ) => {
		test.setTimeout( 180000 );

		await test.step( 'PR #141 1. 基本設定画面のシステムタブに「Nomination feature」プルダウンが表示される', async () => {
			await loginAsAdmin( page );
			// 管理画面にログイン
			// @step 管理者でログインし、基本設定画面の「システム」タブを開く

			// 基本設定画面のシステムタブに遷移
			await page.goto(
				'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// 「Nomination feature」または日本語翻訳のラベルが表示されていることを確認
			// @check 「指名機能の使用」のプルダウンが表示される
			const staffEnabledSelect = page.locator( '#vkbm-staff-enabled' );
			await expect( staffEnabledSelect ).toBeVisible();

			// プルダウンに「Enabled」と「Disabled」の選択肢があることを確認
			// @check プルダウンの選択肢が「有効」「無効」の2つである
			const options = staffEnabledSelect.locator( 'option' );
			const optionCount = await options.count();
			expect( optionCount ).toBe( 2 );

			// デフォルトで「Enabled」（値=1）が選択されていることを確認
			// @check 初期状態で「有効」が選ばれている
			const selectedValue = await staffEnabledSelect.inputValue();
			expect( selectedValue ).toBe( '1' );

			await page.screenshot( {
				path: '/tmp/review-assets/vk-booking-manager-pro/pr-141/after-settings-enabled.png',
				fullPage: true,
			} );
		} );

		await test.step( 'PR #141 2. 指名機能を無効にして保存→設定が保持される', async () => {
			// @step 管理者でログインし、基本設定画面の「システム」タブを開く

			// 基本設定画面のシステムタブに遷移
			await page.goto(
				'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// プルダウンを「Disabled」に変更
			// @step 「指名機能の使用」を「無効」に変える
			const staffEnabledSelect = page.locator( '#vkbm-staff-enabled' );
			await staffEnabledSelect.selectOption( '0' );

			// 設定を保存（フォームのsubmitボタンをクリック）
			// @step 「変更を保存」ボタンを押す
			const submitButton = page.locator( 'input[type="submit"]#submit' );
			// submitボタンが見つからない場合は別のセレクタを試す
			const submitBtn =
				( await submitButton.count() ) > 0
					? submitButton
					: page.locator( '.submit input[type="submit"]' ).first();
			await submitBtn.click();
			await page.waitForLoadState( 'domcontentloaded' );

			// リロード後も「Disabled」が選択されていることを確認
			// @check 保存後の画面でも「指名機能の使用」が「無効」のまま選ばれている
			const reloadedSelect = page.locator( '#vkbm-staff-enabled' );
			const savedValue = await reloadedSelect.inputValue();
			expect( savedValue ).toBe( '0' );

			await page.screenshot( {
				path: '/tmp/review-assets/vk-booking-manager-pro/pr-141/after-settings-disabled.png',
				fullPage: true,
			} );
		} );

		await test.step( 'PR #141 3. 指名機能無効時にリソースラベルは表示され、指名関連設定は非表示になる', async () => {
			// 指名機能を無効に設定
			// @step 基本設定の「指名機能の使用」を「無効」にしておく
			setStaffEnabled( false );

			// @step 管理者でログインし、基本設定画面の「システム」タブを開く

			// 基本設定画面のシステムタブに遷移
			await page.goto(
				'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// 「Nomination feature」プルダウン自体は表示される
			// @check 「指名機能の使用」のプルダウンは表示され、「無効」が選ばれている
			const staffEnabledSelect = page.locator( '#vkbm-staff-enabled' );
			await expect( staffEnabledSelect ).toBeVisible();

			// 指名無効時の値が「0」であること
			const selectedValue = await staffEnabledSelect.inputValue();
			expect( selectedValue ).toBe( '0' );

			// @check システム設定ではリソース名称とメニュー表示用の名称の欄は表示されない
			await expect(
				page.locator( '#vkbm-resource-label-singular' )
			).not.toBeVisible();
			await expect(
				page.locator( '#vkbm-resource-label-menu' )
			).not.toBeVisible();

			// @step 「表記設定」タブを開く
			await page.goto(
				'/wp-admin/admin.php?page=vkbm-provider-settings&tab=notation'
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// リソース名称（singular）は指名無効でも表示される（リソース機能は常に有効）
			// @check 表記設定にリソースの名称（単数形）とメニュー表示用の名称の欄は表示される
			const resourceLabelSingular = page.locator(
				'#vkbm-resource-label-singular'
			);
			await expect( resourceLabelSingular ).toBeVisible();

			// リソースラベル（menu）も表示される
			const resourceLabelMenu = page.locator(
				'#vkbm-resource-label-menu'
			);
			await expect( resourceLabelMenu ).toBeVisible();

			// 指名関連の設定は非表示（is_nomination_enabled() === false）
			// @check 「指名なし」の表示名と指名料の表示名の欄は表示されない
			const noNominationLabel = page.locator(
				'#vkbm-no-nomination-label'
			);
			await expect( noNominationLabel ).not.toBeVisible();

			const nominationFeeLabel = page.locator(
				'#vkbm-nomination-fee-label'
			);
			await expect( nominationFeeLabel ).not.toBeVisible();
		} );

		await test.step( 'PR #141 4. 指名機能を再有効化すると設定が「Enabled」に戻る', async () => {
			// @step 管理者でログインし、基本設定画面の「システム」タブを開く

			// 基本設定画面のシステムタブに遷移
			await page.goto(
				'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// プルダウンを「Enabled」に変更
			// @step 「指名機能の使用」を「有効」に変える
			const staffEnabledSelect = page.locator( '#vkbm-staff-enabled' );
			await staffEnabledSelect.selectOption( '1' );

			// 保存
			// @step 「変更を保存」ボタンを押す
			const submitBtn = page
				.locator( '.submit input[type="submit"]' )
				.first();
			await submitBtn.click();
			await page.waitForLoadState( 'domcontentloaded' );

			// 設定が「Enabled」で保存されたことを確認
			// @check 保存後の画面で「指名機能の使用」が「有効」になっている
			const reloadedSelect = page.locator( '#vkbm-staff-enabled' );
			const savedValue = await reloadedSelect.inputValue();
			expect( savedValue ).toBe( '1' );
		} );
	} );
} );
