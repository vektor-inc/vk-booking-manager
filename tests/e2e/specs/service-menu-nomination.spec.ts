import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
// @category スタッフ指名
import { test, expect } from '@playwright/test';
import { wpCli, loginAsAdmin, setStaffEnabled } from '../utils/helpers';

let restoreSettings: ( () => void ) | undefined;

let menuId = '';
test.describe( '指名機能の使用 設定トグルテスト（PR #141）', () => {
	test.beforeAll( () => {
		restoreSettings = snapshotProviderSettings();
		// 検証専用の時間単位メニューを作成する

		// デフォルトで指名機能を有効にしておく
		// @step 基本設定の「指名機能の使用」を「有効」にしておく
		setStaffEnabled( true );
		menuId = wpCli(
			'post create --post_type=vkbm_service_menu --post_status=publish --post_title=Nomination-E2E --porcelain'
		);
	} );

	test.afterAll( () => {
		try {
			if ( menuId ) {
				wpCli( `post delete ${ Number( menuId ) } --force` );
			}
		} finally {
			restoreSettings?.();
		}
	} );

	test( 'PR #141 全体指名設定とメニューの指名料欄の連動', async ( {
		page,
	} ) => {
		test.setTimeout( 180000 );

		await test.step( 'PR #141 5. 指名機能無効時にサービスメニュー編集画面でスタッフ連携は表示、指名料無効チェックボックスは非表示', async () => {
			// 指名機能を無効に設定
			// @step 基本設定の「指名機能の使用」を「無効」にしておく
			setStaffEnabled( false );

			// @step 管理者でログインし、公開中のサービスメニューの編集画面を開く
			await loginAsAdmin( page );

			// 専用メニューの編集画面を開く

			await page.goto(
				`/wp-admin/post.php?post=${ menuId }&action=edit`
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// スタッフ連携メタボックスは指名無効でも表示される（リソース機能は常に有効）
			// @check スタッフを選ぶ欄（スタッフ連携のボックス）は表示される
			const staffMetaBox = page.locator( '#vkbm_service_menu_staff' );
			await expect( staffMetaBox ).toBeVisible();

			// @check 指名が無効でもスタッフ連携は表示され、指名料欄は隠れる
			await expect(
				page.locator( '#vkbm-disable-nomination-fee-field' )
			).toBeHidden();
		} );

		await test.step( 'PR #141 6. 指名機能有効時にサービスメニュー編集画面で指名料無効チェックボックスが表示', async () => {
			// 指名機能を有効に設定
			// @step 基本設定の「指名機能の使用」を「有効」にしておく
			setStaffEnabled( true );

			// @step 管理者でログインし、公開中のサービスメニューの編集画面を開く

			// 専用メニューの編集画面を開く

			await page.goto(
				`/wp-admin/post.php?post=${ menuId }&action=edit`
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// @step メニューの指名をオン・オフ・オンにする
			const toggle = page.locator( '#vkbm_service_menu_use_nomination' );
			const fee = page.locator(
				'input[name="vkbm_service_menu[disable_nomination_fee]"]'
			);
			// @check 指名設定と指名料欄が表示され、指名を使うときだけ指名料を設定できる
			await expect( toggle ).toBeVisible();
			await toggle.check();
			await expect( fee ).toBeVisible();
			await toggle.uncheck();
			await expect( fee ).toBeHidden();
			await toggle.check();
			await expect( fee ).toBeVisible();
		} );
	} );
} );
