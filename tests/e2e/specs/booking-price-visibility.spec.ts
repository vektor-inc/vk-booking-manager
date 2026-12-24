/**
 * 料金非表示メニューのカードから予約管理までを確認する。
 */
// @category 料金表示
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { test, expect } from '@playwright/test';
import { getServiceMenuId, loginAsAdmin, wpEvalPhp } from '../utils/helpers';
import { selectAvailableCalendarDay } from '../utils/calendar-helpers';
import { checkConfirmConsents } from '../utils/consent-helpers';
import { deleteBookingLinkedFixtures } from '../utils/booking-cleanup';

const username = `user_hide_price_${ Date.now() }`;
const password = 'TestPassword123!';
let restoreSettings: ( () => void ) | undefined;
let menuId = 0;
let userId = 0;

test.describe( 'issue #1206 料金非表示', () => {
	test.describe.configure( { timeout: 120000 } );
	test.beforeAll( () => {
		restoreSettings = snapshotProviderSettings();
		const sourceId = Number( getServiceMenuId() );
		// 共用メニューの設定と分類を複製し、各テストの状態変更を隔離する。
		menuId = Number(
			wpEvalPhp(
				`$source = get_post( ${ sourceId } ); $id = wp_insert_post( array( 'post_type' => $source->post_type, 'post_status' => 'publish', 'post_title' => 'Hide price e2e menu', 'post_content' => $source->post_content ) ); foreach ( get_post_meta( ${ sourceId } ) as $key => $values ) { foreach ( $values as $value ) { add_post_meta( $id, $key, maybe_unserialize( $value ) ); } } foreach ( get_object_taxonomies( $source->post_type ) as $taxonomy ) { wp_set_object_terms( $id, wp_get_object_terms( ${ sourceId }, $taxonomy, array( 'fields' => 'ids' ) ), $taxonomy ); } echo $id;`
			).trim()
		);
		userId = Number(
			wpEvalPhp(
				`echo wp_create_user( '${ username }', '${ password }', '${ username }@example.com' );`
			).trim()
		);
	} );

	test.afterAll( () => {
		try {
			deleteBookingLinkedFixtures( [ menuId ] );
		} finally {
			try {
				if ( userId ) {
					wpEvalPhp( `wp_delete_user( ${ userId } );` );
				}
			} finally {
				restoreSettings?.();
			}
		}
	} );

	// @title 料金非表示メニューを予約しても料金を表示せず、通常メニューでは表示する
	test( '#1206: カード、予約、確認、完了、マイページ、管理画面と通常料金', async ( {
		page,
	} ) => {
		await test.step( 'カード、予約、確認、完了、マイページ、管理画面', async () => {
			wpEvalPhp(
				`update_post_meta( ${ menuId }, '_vkbm_base_price', 5000 ); update_post_meta( ${ menuId }, '_vkbm_hide_price', '1' );`
			);
			// @step 会員としてログインし、料金を表示しないメニューのカードを開く
			await loginAsAdmin( page, username, password );
			await page.goto( '/booking/' );
			const card = page
				.locator( `.vkbm-menu-loop__item[data-menu-id="${ menuId }"]` )
				.first();
			await expect( card ).toBeVisible();
			// @check カードに保存済みの 5,000 円を出さない
			await expect( card ).not.toContainText( '5,000' );
			await expect( card ).not.toContainText( '¥' );
			await expect(
				card.locator(
					'.vkbm-menu-loop__card-price, .vkbm-menu-loop__card-prices'
				)
			).toHaveCount( 0 );
			const calendarMetaResponse = page.waitForResponse( ( response ) =>
				/calendar-meta/.test( response.url() )
			);
			await card
				.locator( '.vkbm-menu-loop__button--reserve' )
				.first()
				.click();
			await selectAvailableCalendarDay( page, calendarMetaResponse );
			await page
				.locator( '.vkbm-slot-list__item:not(:disabled)' )
				.first()
				.click();
			// @check 予約画面の料金欄が無い
			await expect(
				page.locator( '.vkbm-plan-summary__pricing-row' )
			).toHaveCount( 0 );
			await page.locator( '.vkbm-plan-summary__action' ).first().click();
			const summary = page.locator( '.vkbm-confirm__summary' ).first();
			await expect( summary ).toBeVisible();
			// @check 確認画面に基本料金合計とカード決済を出さない
			await expect( summary ).not.toContainText( '5,000' );
			await expect( summary ).not.toContainText( '基本料金合計' );
			await expect( summary ).not.toContainText( '¥' );
			await expect(
				page.locator( '#vkbm-payment-method-guest-card' )
			).toHaveCount( 0 );
			await checkConfirmConsents( page );
			await page.locator( '.vkbm-confirm__button' ).click();
			// @check 完了画面も料金を出さない
			await expect(
				page.locator( '.vkbm-confirm__complete' )
			).toBeVisible();
			await expect(
				page.locator( '.vkbm-confirm__summary' ).first()
			).not.toContainText( '5,000' );
			await expect(
				page.locator( '.vkbm-confirm__summary' ).first()
			).not.toContainText( '基本料金合計' );
			await expect(
				page.locator( '.vkbm-confirm__summary' ).first()
			).not.toContainText( '¥' );
			// @step マイページの予約一覧を開く
			await page.goto( '/booking/?vkbm_auth=bookings' );
			await expect(
				page.locator( '.vkbm-confirm__summary' ).first()
			).toBeVisible();
			// @check マイページでも料金行を出さない
			await expect(
				page.locator( '.vkbm-confirm__summary' ).first()
			).not.toContainText( '基本料金合計' );
			// @step 管理者に切り替えて予約編集画面を開く
			const bookingId = Number(
				wpEvalPhp(
					`$ids = get_posts( array( 'post_type' => 'vkbm_booking', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC', 'meta_query' => array( array( 'key' => '_vkbm_booking_service_id', 'value' => ${ menuId } ) ) ) ); echo $ids ? $ids[0] : 0;`
				).trim()
			);
			expect( bookingId ).toBeGreaterThan( 0 );
			await page.context().clearCookies();
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ bookingId }&action=edit`
			);
			// @check 管理画面の予約編集には料金非表示の印による説明がある
			await expect( page.locator( '.vkbm-booking-meta' ) ).toContainText(
				'お客様には料金を表示しないメニュー'
			);
			// @step 同じメニューのチェックを外し、通常料金の表示を対照として確認する
			wpEvalPhp(
				`update_post_meta( ${ menuId }, '_vkbm_hide_price', '0' );`
			);
			await page.goto( '/booking/' );
			await expect(
				page
					.locator(
						`.vkbm-menu-loop__item[data-menu-id="${ menuId }"]`
					)
					.first()
			).toContainText( '5,000' );
		} );
		await test.step( '通常メニューの料金表示', async () => {
			wpEvalPhp(
				`update_post_meta( ${ menuId }, '_vkbm_base_price', 5000 ); update_post_meta( ${ menuId }, '_vkbm_hide_price', '0' );`
			);
			// @step チェックを外した同じメニューを予約画面で開く

			await page.goto( '/booking/' );
			const calendarMetaResponse = page.waitForResponse( ( response ) =>
				/calendar-meta/.test( response.url() )
			);
			await page
				.locator(
					`.vkbm-menu-loop__item[data-menu-id="${ menuId }"] .vkbm-menu-loop__button--reserve`
				)
				.first()
				.click();
			await selectAvailableCalendarDay( page, calendarMetaResponse );
			await page
				.locator( '.vkbm-slot-list__item:not(:disabled)' )
				.first()
				.click();
			// @check 料金非表示がオフなら料金行と通貨記号が出る
			await expect(
				page.locator( '.vkbm-plan-summary__pricing-row' ).first()
			).toBeVisible();
			await expect( page.locator( '.vkbm-plan-summary' ) ).toContainText(
				'¥'
			);
		} );
	} );

	// @title 料金非表示の保存後も料金区分・貸切料金・指名料設定を保持する
	test( '編集画面の入力制限と保存値', async ( { page } ) => {
		// @step 料金区分・貸切料金・指名料を持つメニューを作り、編集画面を開く
		wpEvalPhp(
			`$settings = get_option( 'vkbm_provider_settings', array() ); $settings['slot_capacity_enabled'] = true; update_option( 'vkbm_provider_settings', $settings );`
		);
		const editorMenuId = Number(
			wpEvalPhp(
				`$id = wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => 'Hidden price edit test' ) ); update_post_meta( $id, '_vkbm_staff_all', '1' ); update_post_meta( $id, '_vkbm_allow_multiple_guests', true ); update_post_meta( $id, '_vkbm_max_capacity', 2 ); update_post_meta( $id, '_vkbm_price_tiers', array( array( 'label' => 'Adult', 'price' => 5000 ) ) ); update_post_meta( $id, '_vkbm_exclusive_user_selectable', true ); update_post_meta( $id, '_vkbm_exclusive_fee_per_person', 1000 ); update_post_meta( $id, '_vkbm_exclusive_fee_exempt_guests', 2 ); update_post_meta( $id, '_vkbm_disable_nomination_fee', '1' ); echo $id;`
			).trim()
		);
		try {
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ editorMenuId }&action=edit`
			);
			const hidePrice = page.locator( '#vkbm-hide-price' );
			await hidePrice.check();
			await expect(
				page.locator( '#vkbm-hide-price-editing' )
			).toBeVisible();
			await expect(
				page.locator( '#vkbm-hide-price-editing' )
			).toContainText( 'チェックを外すと編集できます' );
			await expect(
				page.locator( '#vkbm_service_menu_base_price' )
			).toHaveAttribute( 'aria-describedby', /vkbm-hide-price-editing/ );
			await expect(
				page.locator( '#vkbm_service_menu_base_price' )
			).toHaveAttribute( 'readonly', '' );
			// @check 保存値を送る入力欄は readonly、追加・削除操作は disabled
			await expect(
				page.locator( '.vkbm-price-tier-label' ).first()
			).toHaveAttribute( 'readonly', '' );
			await expect(
				page.locator(
					'input[name="vkbm_service_menu[exclusive_fee_exempt_guests]"]'
				)
			).toHaveAttribute( 'readonly', '' );
			await expect(
				page.locator( '#vkbm-price-tier-add' )
			).toBeDisabled();
			await expect(
				page.locator( '.vkbm-price-tier-remove' ).first()
			).toBeDisabled();
			await expect(
				page.locator(
					'input[name="vkbm_service_menu[disable_nomination_fee]"]'
				)
			).toHaveAttribute( 'aria-disabled', 'true' );
			await hidePrice.uncheck();
			await expect(
				page.locator( '#vkbm-hide-price-editing' )
			).toBeHidden();
			await expect(
				page.locator( '#vkbm_service_menu_base_price' )
			).not.toHaveAttribute(
				'aria-describedby',
				/vkbm-hide-price-editing/
			);
			await expect(
				page.locator( '.vkbm-price-tier-label' ).first()
			).not.toHaveAttribute( 'readonly', '' );
			await expect(
				page.locator( '#vkbm-price-tier-add' )
			).toBeEnabled();
			await hidePrice.check();
			const metaBoxSaveResponse = page.waitForResponse(
				( response ) =>
					response.url().includes( 'meta-box-loader=1' ) &&
					response.request().method() === 'POST',
				{ timeout: 20000 }
			);
			await page.locator( '.editor-post-publish-button__button' ).click();
			await metaBoxSaveResponse;
			await page.reload();
			await expect( hidePrice ).toBeChecked();
			await expect(
				page.locator( '.vkbm-price-tier-label' ).first()
			).toHaveValue( 'Adult' );
			await expect(
				page.locator(
					'input[name="vkbm_service_menu[exclusive_fee_per_person]"]'
				)
			).toHaveValue( '1000' );
			await expect(
				page.locator(
					'input[name="vkbm_service_menu[exclusive_fee_exempt_guests]"]'
				)
			).toHaveValue( '2' );
			await expect(
				page.locator(
					'input[name="vkbm_service_menu[disable_nomination_fee]"]'
				)
			).toBeChecked();
		} finally {
			deleteBookingLinkedFixtures( [ editorMenuId ] );
			wpEvalPhp(
				`$settings = get_option( 'vkbm_provider_settings', array() ); unset( $settings['slot_capacity_enabled'] ); update_option( 'vkbm_provider_settings', $settings );`
			);
		}
	} );
} );
