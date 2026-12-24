/**
 * @file 予約ブロックの終了済みプラン表示を BM 設定で切り替える（#1324）。
 */
// @category サービスメニュー・ブロック表示
import { test, expect } from '@playwright/test';
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { wpEvalPhp, getStaffId, loginAsAdmin } from '../utils/helpers';

let pageId = 0;
let activeId = 0;
let endedId = 0;
let restoreSettings: ( () => void ) | undefined;

test.describe.serial( '終了済みプランの予約ブロック表示（#1324）', () => {
	test.beforeAll( () => {
		restoreSettings = snapshotProviderSettings();
		const ids = wpEvalPhp( `
			$staff_id = ${ Number( getStaffId() ) };
			$today = new DateTimeImmutable( 'today', wp_timezone() );
			$ids = array();
			foreach ( array( 'Experience' => '+10 days', 'Lodging' => '-1 day' ) as $name => $offset ) {
				$id = wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => 'E2E1324 ' . $name ) );
				update_post_meta( $id, '_vkbm_service_period_end', $today->modify( $offset )->format( 'Y-m-d' ) );
				update_post_meta( $id, '_vkbm_staff_ids', array( $staff_id ) );
				update_post_meta( $id, '_vkbm_base_price', 5000 );
				$ids[] = $id;
			}
			update_post_meta( $ids[1], '_vkbm_keep_ended_in_list', '1' );
			update_post_meta( $ids[1], '_vkbm_booking_unit', 'night' );
			$ids[] = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'E2E1324 Reservation', 'post_content' => '<!-- wp:vk-booking-manager/reservation --><div class="wp-block-vk-booking-manager-reservation vkbm-reservation-block"></div><!-- /wp:vk-booking-manager/reservation -->' ) );
			echo implode( ',', $ids );
		` )
			.trim()
			.split( ',' )
			.map( Number );
		[ activeId, endedId, pageId ] = ids;
	} );

	test.afterAll( () => {
		try {
			wpEvalPhp( `
				foreach ( get_posts( array( 'post_type' => array( 'page', 'vkbm_service_menu' ), 'post_status' => 'any', 'numberposts' => -1, 's' => 'E2E1324' ) ) as $post ) {
					if ( 0 === strpos( $post->post_title, 'E2E1324 ' ) ) { wp_delete_post( $post->ID, true ); }
				}
			` );
		} finally {
			restoreSettings?.();
		}
	} );

	test.use( { storageState: { cookies: [], origins: [] } } );

	// @title プラン一覧オフでは終了済みプラン設定を隠し、オンでは表示する
	test( 'BM 設定でプラン一覧と終了済みプラン設定が連動する', async ( {
		page,
	} ) => {
		// @step 終了済みプランの表示をオン・プラン一覧をオフにして、BM設定のシステム画面を開く
		wpEvalPhp( `
			$settings = get_option( 'vkbm_provider_settings', array() );
			$settings['reservation_show_menu_list'] = false;
			$settings['reservation_show_ended_menus'] = true;
			update_option( 'vkbm_provider_settings', $settings );
		` );
		await loginAsAdmin( page );
		await page.goto(
			'/wp-admin/admin.php?page=vkbm-provider-settings&tab=system'
		);
		const menuList = page.locator( '#vkbm-reservation-show-menu-list' );
		const endedRow = page.locator(
			'#vkbm-reservation-show-ended-menus-row'
		);
		await expect( menuList ).not.toBeChecked();
		await expect( endedRow ).toBeHidden();
		await expect(
			endedRow.locator( 'input[type="checkbox"]' )
		).toBeChecked();

		// @step プラン一覧をオンにすると設定と投稿一覧への導線が表示される。
		await menuList.check();
		await expect( endedRow ).toBeVisible();
		await expect(
			endedRow.locator(
				'a[href*="edit.php?post_type=vkbm_service_menu"]'
			)
		).toHaveCount( 1 );
		await menuList.uncheck();
		await expect( endedRow ).toBeHidden();
		await page.locator( '#submit' ).click();
		await expect( endedRow ).toBeHidden();
		await expect(
			endedRow.locator( 'input[type="checkbox"]' )
		).toBeChecked();
		// @check 非表示のまま保存しても終了済みプランの設定値は消えない。
		expect(
			wpEvalPhp(
				"echo get_option( 'vkbm_provider_settings', array() )['reservation_show_ended_menus'] ? '1' : '0';"
			).trim()
		).toBe( '1' );
	} );

	// @title BM 設定オンでは終了済みの宿泊プランを一覧に残し、体験プランだけが予約へ進める
	test( '設定オンでは終了済みカードを表示し、予約可能なプランだけが選択できる', async ( {
		page,
	} ) => {
		// @step プラン一覧と終了済みプランの表示を両方オンにして、予約ページを開く
		wpEvalPhp( `
			$settings = get_option( 'vkbm_provider_settings', array() );
			$settings['reservation_show_ended_menus'] = true;
			$settings['reservation_show_menu_list'] = true;
			update_option( 'vkbm_provider_settings', $settings );
		` );
		await page.goto( `/?page_id=${ pageId }` );
		// @check 宿泊は予約終了表示、体験は予約リンクを持つ。
		const ended = page.locator(
			`.vkbm-menu-loop--selection [data-menu-id="${ endedId }"]`
		);
		const active = page.locator(
			`.vkbm-menu-loop--selection [data-menu-id="${ activeId }"]`
		);
		await expect( ended ).toBeVisible();
		await expect(
			ended.locator( '.vkbm-reservation-ended' )
		).toContainText( '予約は終了しました' );
		await expect(
			ended.locator( '.vkbm-reservation-ended' )
		).not.toHaveAttribute( 'href', /./ );
		await expect( active ).toBeVisible();
		await active.locator( '.vkbm-menu-loop__button--reserve' ).click();
		// @check フォームでは宿泊を選択できず、体験の日時選択へ進む。
		await expect(
			page.locator( 'select option', { hasText: 'E2E1324 Lodging' } )
		).toHaveCount( 0 );
		await expect( page.locator( '.vkbm-calendar' ).first() ).toBeVisible();
	} );

	// @title BM 設定オフでは終了済みの宿泊プランを予約ブロックの一覧に表示しない
	test( '設定オフでは終了済みカードを表示しない', async ( { page } ) => {
		// @step プラン一覧をオン・終了済みプランの表示をオフにして、予約ページを開く
		wpEvalPhp( `
			$settings = get_option( 'vkbm_provider_settings', array() );
			$settings['reservation_show_ended_menus'] = false;
			$settings['reservation_show_menu_list'] = true;
			update_option( 'vkbm_provider_settings', $settings );
		` );
		await page.goto( `/?page_id=${ pageId }` );
		// @check 予約可能なカードが出て、終了済みカードは出ない
		await expect(
			page.locator(
				`.vkbm-menu-loop--selection [data-menu-id="${ activeId }"]`
			)
		).toBeVisible();
		await expect(
			page.locator(
				`.vkbm-menu-loop--selection [data-menu-id="${ endedId }"]`
			)
		).toHaveCount( 0 );
	} );
} );
