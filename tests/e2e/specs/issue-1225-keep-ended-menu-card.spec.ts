/**
 * 提供終了後もメニューカードを残す設定（#1225）。
 * 公開一覧と予約ページの境界、非リンク表示、狭い画面を確認する。
 */
// @category メニュー一覧
import { test, expect } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	loginAsAdmin,
	getStaffId,
	setAdminBlockEditorPreferences,
} from '../utils/helpers';

const PREFIX = 'E2E1225';
let pageId = '';
let activeId = '';
let endedId = '';
let originalEndedLabel: { exists: boolean; value: string };

function getMetaOrEmpty( postId: string, key: string ): string {
	try {
		return wpCliArgs( [ 'post', 'meta', 'get', postId, key ], {
			stdio: 'pipe',
		} );
	} catch ( _error ) {
		// 保存前にメタキーが無い場合も、次のポーリングを続ける。
		return '';
	}
}

test.describe.serial( '終了メニューを一覧に残す（#1225）', () => {
	test.beforeAll( () => {
		// 表記設定の有無と値を控え、既定の表示でテストを始める。
		originalEndedLabel = JSON.parse(
			wpEvalPhp( `
				$settings = get_option( 'vkbm_provider_settings', array() );
				echo wp_json_encode( array(
					'exists' => array_key_exists( 'menu_loop_ended_label', $settings ),
					'value' => (string) ( $settings['menu_loop_ended_label'] ?? '' ),
				) );
				unset( $settings['menu_loop_ended_label'] );
				update_option( 'vkbm_provider_settings', $settings );
			` )
		);
		// サイト日付を使い、日付を固定したテストの経年劣化を避ける。
		const staffId = Number( getStaffId() );
		const ids = wpEvalPhp( `
			$today = new DateTimeImmutable( 'today', wp_timezone() );
			$yesterday = $today->modify( '-1 day' )->format( 'Y-m-d' );
			$tomorrow = $today->modify( '+1 day' )->format( 'Y-m-d' );
			$ids = array();
			foreach ( array( 'Active' => $tomorrow, 'Ended' => $yesterday ) as $name => $end ) {
				$id = wp_insert_post( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish', 'post_title' => '${ PREFIX } ' . $name ) );
				update_post_meta( $id, '_vkbm_service_period_end', $end );
				update_post_meta( $id, '_vkbm_staff_ids', array( ${ staffId } ) );
				update_post_meta( $id, '_vkbm_base_price', 5000 );
				$ids[] = $id;
			}
			$ids[] = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => '${ PREFIX } Listing', 'post_content' => '<!-- wp:vk-booking-manager/menu-loop {"loopId":"e2e-1225","showReserveButton":true} /-->' ) );
			echo implode( ',', $ids );
		` )
			.trim()
			.split( ',' );
		[ activeId, endedId, pageId ] = ids;
	} );

	test.afterAll( () => {
		const ids = [ activeId, endedId, pageId ]
			.map( Number )
			.filter( ( id ) => id > 0 );
		const originalValue = Buffer.from(
			originalEndedLabel.value,
			'utf8'
		).toString( 'base64' );
		wpEvalPhp( `
			foreach ( array( ${ ids.join(
				','
			) } ) as $id ) { wp_delete_post( $id, true ); }
			$settings = get_option( 'vkbm_provider_settings', array() );
			if ( ${ originalEndedLabel.exists ? 'true' : 'false' } ) {
				$settings['menu_loop_ended_label'] = base64_decode( '${ originalValue }' );
			} else {
				unset( $settings['menu_loop_ended_label'] );
			}
			update_option( 'vkbm_provider_settings', $settings );
		` );
		setAdminBlockEditorPreferences();
	} );

	test( '既定では終了カードが出ず、残すと押せない案内になり、予約ページには出ない', async ( {
		page,
	} ) => {
		// @step 設定に触れていない一覧で、期間中だけが出ることを確かめる。
		await page.goto( `/?page_id=${ pageId }` );
		await expect(
			page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ activeId }"]`
			)
		).toBeVisible( { timeout: 15000 } );
		await expect(
			page.locator( `.vkbm-menu-loop__item[data-menu-id="${ endedId }"]` )
		).toHaveCount( 0 );

		// @step 編集画面で「残す」を選び、保存する。
		await loginAsAdmin( page );
		await page.goto( `/wp-admin/post.php?post=${ endedId }&action=edit` );
		const checkbox = page.locator( '#vkbm-keep-ended-in-list' );
		await expect( checkbox ).toBeVisible();
		await checkbox.check();
		await expect(
			page.locator( '#vkbm-service-period-ended-kept' )
		).toBeVisible();
		await page.locator( '.editor-post-publish-button' ).click();
		await expect
			.poll(
				() => getMetaOrEmpty( endedId, '_vkbm_keep_ended_in_list' ),
				{ timeout: 20000 }
			)
			.toBe( '1' );

		// @check 終了カードが残り、案内はリンクにならない。
		await page.goto( `/?page_id=${ pageId }` );
		const card = page.locator(
			`.vkbm-menu-loop__item[data-menu-id="${ endedId }"]`
		);
		await expect( card ).toBeVisible();
		await expect( card ).toHaveClass( /is-ended/ );
		await expect( card.locator( '.vkbm-reservation-ended' ) ).toContainText(
			'予約は終了しました'
		);
		await expect( card.locator( '.vkbm-reservation-ended a' ) ).toHaveCount(
			0
		);
		await expect(
			card.locator( '.vkbm-reservation-ended' )
		).not.toHaveAttribute( 'href', /./ );

		// @check 390px 幅でも終了文言がカードからはみ出さない。
		await page.setViewportSize( { width: 390, height: 844 } );
		const fits = await card
			.locator( '.vkbm-reservation-ended' )
			.evaluate(
				( el ) =>
					el.getBoundingClientRect().right <=
					el
						.closest( '.vkbm-menu-loop__item' )!
						.getBoundingClientRect().right +
						1
			);
		expect( fits ).toBe( true );

		// @check 予約ページの一覧と選択肢からは除外し、直リンクは期間終了を案内する。
		await page.context().clearCookies();
		await page.goto( '/booking/' );
		await expect(
			page.locator( `.vkbm-menu-loop__item[data-menu-id="${ endedId }"]` )
		).toHaveCount( 0 );
		await page.goto( `/booking/?menu_id=${ endedId }` );
		await expect(
			page.getByText(
				'このメニューの提供期間は終了しています。別のメニューを選んでください。'
			)
		).toBeVisible( { timeout: 15000 } );
		await expect(
			page.locator( 'option', { hasText: `${ PREFIX } Ended` } )
		).toHaveCount( 0 );
	} );

	test( '単日の開催日を消して保存しても、元の期間と一覧表示設定を保つ', async ( {
		page,
	} ) => {
		// 終了済みの単日メニューに変更し、チェックが付いた状態で編集する。
		const eventDate = wpEvalPhp( `
			$event_date = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-1 day' )->format( 'Y-m-d' );
			update_post_meta( ${ endedId }, '_vkbm_service_period_mode', 'single' );
			update_post_meta( ${ endedId }, '_vkbm_service_period_start', $event_date );
			update_post_meta( ${ endedId }, '_vkbm_service_period_end', $event_date );
			update_post_meta( ${ endedId }, '_vkbm_keep_ended_in_list', '1' );
			echo $event_date;
		` ).trim();
		await loginAsAdmin( page );
		await page.goto( `/wp-admin/post.php?post=${ endedId }&action=edit` );
		await expect(
			page.locator( '#vkbm-keep-ended-in-list' )
		).toBeChecked();
		await page
			.locator( '#vkbm_service_menu_service_period_start' )
			.fill( '' );
		await expect(
			page.locator( '#vkbm-keep-ended-in-list-field' )
		).toBeHidden();
		// 投稿の更新後に別送されるメタボックスの保存応答を待つ。
		const metaBoxSaved = page.waitForResponse(
			( response ) =>
				response.url().includes( 'post.php' ) &&
				response.url().includes( 'meta-box-loader' ) &&
				response.request().method() === 'POST',
			{ timeout: 30000 }
		);
		await page.locator( '.editor-post-publish-button' ).click();
		await metaBoxSaved;

		// 期間保存が見送られても、チェックの送信値は保持される。
		expect( getMetaOrEmpty( endedId, '_vkbm_keep_ended_in_list' ) ).toBe(
			'1'
		);
		expect( getMetaOrEmpty( endedId, '_vkbm_service_period_mode' ) ).toBe(
			'single'
		);
		expect( getMetaOrEmpty( endedId, '_vkbm_service_period_start' ) ).toBe(
			eventDate
		);
		expect( getMetaOrEmpty( endedId, '_vkbm_service_period_end' ) ).toBe(
			eventDate
		);
	} );

	test( '表記設定の文言を変更するとカードに反映される', async ( {
		page,
	} ) => {
		// @step 表記設定と同じ option を更新し、新しいリクエストで表示を読み直す。
		wpEvalPhp( `
			$settings = get_option( 'vkbm_provider_settings', array() );
			$settings['menu_loop_ended_label'] = '受付を締め切りました';
			update_option( 'vkbm_provider_settings', $settings );
		` );
		await page.goto( `/?page_id=${ pageId }` );
		await expect(
			page.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ endedId }"] .vkbm-reservation-ended`
			)
		).toContainText( '受付を締め切りました' );
	} );
} );
