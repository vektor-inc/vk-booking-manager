// @category 宿泊予約
import { test, expect } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	createShiftForMonth,
	getCurrentAndNextTokyoMonths,
	loginAsAdmin,
	setAdminBlockEditorPreferences,
	EDITOR_WARNING_NOTICE_SELECTOR,
} from '../utils/helpers';
import { configureProviderSettings } from '../utils/setup';
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
let editorPreferencesSnapshot = '';
test.beforeAll( () => {
	editorPreferencesSnapshot = wpEvalPhp(
		`global $wpdb; $user = get_user_by('login', 'admin'); if (!$user) { throw new RuntimeException('管理者が見つかりません'); } $key = $wpdb->get_blog_prefix() . 'persisted_preferences'; echo base64_encode(serialize(get_user_meta($user->ID, $key, false)));`
	).trim();
	if ( ! /^[A-Za-z0-9+/]+={0,2}$/.test( editorPreferencesSnapshot ) ) {
		throw new Error( '編集設定を退避できません' );
	}
} );
test.afterAll( () => {
	if ( editorPreferencesSnapshot ) {
		wpEvalPhp(
			`global $wpdb; $user = get_user_by('login', 'admin'); $key = $wpdb->get_blog_prefix() . 'persisted_preferences'; delete_user_meta($user->ID, $key); foreach (unserialize(base64_decode('${ editorPreferencesSnapshot }')) as $value) { add_user_meta($user->ID, $key, $value); }`
		);
	}
} );
test.describe( '追加料金の編集画面（#934）', () => {
	/**
	 * issue #934: 1室1泊あたりのプランで、規定人数を超えた分を1名ごとに加算する。
	 *
	 * 検証内容（宿泊のサイト・Pro 版のみ）:
	 *   1. 編集画面: 「1室1泊あたり」のときだけ追加料金のチェックが出る。チェックを入れると
	 *      「基本料金に含まれる人数」と料金区分の行が出て、区分の見出しが「超過1名・1泊あたりの追加料金」に変わる。
	 *      最大人数を超える人数を入れて保存すると、最大人数に丸めて保存される。
	 *   2. 予約画面: 区分ごとの人数を入れると、規定人数以内は基本料金のみ、超えると高い区分の人から基本料金に含めて
	 *      超過分の追加料金が加算される。確認画面の合計金額が一致する。
	 *      人数欄には追加料金の金額を出さず、全員の人数を入れる指示文と、区分ごとの追加料金を並べた案内を出す
	 *      （390px でも「4名」「大人 ¥3,000」の組の途中で改行しない）。
	 *      泊ごとの内訳に「基本料金（4名まで）」と区分ごとの「追加料金」の行が出る（#1175）。
	 *
	 * 注: 文言は日本語で確かめる（e2e のサイトは日本語）。
	 * テストデータは接頭辞（E2E934）を付けて作り、afterAll で消す。BM 設定は beforeAll で控えて必ず戻す。
	 * 予約は確定させない（確認画面まで）。
	 */

	const PREFIX = 'E2E934';

	// 1室1泊あたり 20,000円、基本料金に含まれる人数 4 名、1室の最大人数 6 名。
	// 追加料金は大人 3,000円・子供 2,000円（1名・1泊あたり）。
	const BASE_PRICE = 20000;
	const INCLUDED_GUESTS = 4;
	const MAX_GUESTS = 6;
	const ADULT_FEE = 3000;
	const CHILD_FEE = 2000;

	let restoreProviderSettings = () => {};
	let roomId = '';
	let adminMenuId = '';

	/**
	 * PHP を実行し、出力が正の整数（post ID）であることを確かめて返す。
	 *
	 * @param php   実行する PHP（最後に ID を echo する）
	 * @param label エラーメッセージ用の名前
	 * @return post ID（数値文字列）
	 */
	function insertAndGetId( php: string, label: string ): string {
		const result = wpEvalPhp( php ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `${ label } seeding failed: "${ result }"` );
		}
		return result;
	}

	/**
	 * 1室1泊あたり・最大 6 名の泊のプランを作る。
	 *
	 * @param title        プラン名
	 * @param room         担当の客室 ID
	 * @param extraEnabled 規定人数を超えた分の追加料金を使うか
	 * @return プランの post ID
	 */
	function seedNightMenu(
		title: string,
		room: string,
		extraEnabled: boolean
	): string {
		const extraLines = extraEnabled
			? `
			update_post_meta( $id, '_vkbm_night_extra_guest_enabled', '1' );
			update_post_meta( $id, '_vkbm_night_included_guests', ${ INCLUDED_GUESTS } );
		`
			: '';
		return insertAndGetId(
			`
		$id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ title }',
		) );
		if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
		update_post_meta( $id, '_vkbm_staff_ids', array( ${ Number( room ) } ) );
		update_post_meta( $id, '_vkbm_base_price', ${ BASE_PRICE } );
		update_post_meta( $id, '_vkbm_booking_unit', 'night' );
		update_post_meta( $id, '_vkbm_night_price_unit', 'per_room' );
		update_post_meta( $id, '_vkbm_max_capacity', ${ MAX_GUESTS } );
		update_post_meta( $id, '_vkbm_price_tiers', array(
			array( 'label' => '大人', 'price' => ${ ADULT_FEE } ),
			array( 'label' => '子供', 'price' => ${ CHILD_FEE } ),
		) );
		${ extraLines }
		echo $id;
	`,
			title
		);
	}

	/**
	 * このスペックが作ったデータを接頭辞で探して消す（シフト → プラン → 客室の順）。
	 */
	function cleanupSeededData(): void {
		wpEvalPhp( `
		$prefix = '${ PREFIX }';
		$find = static function ( $post_type ) use ( $prefix ) {
			$ids = array();
			foreach ( get_posts( array(
				'post_type'   => $post_type,
				'post_status' => 'any',
				'numberposts' => -1,
				's'           => $prefix,
			) ) as $p ) {
				if ( 0 === strpos( $p->post_title, $prefix ) ) { $ids[] = $p->ID; }
			}
			return $ids;
		};
		$rooms = $find( 'vkbm_resource' );
		$menus = $find( 'vkbm_service_menu' );
		if ( $rooms ) {
			foreach ( get_posts( array(
				'post_type'   => 'vkbm_shift',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => array( array( 'key' => '_vkbm_shift_resource_id', 'value' => $rooms, 'compare' => 'IN' ) ),
			) ) as $sid ) { wp_delete_post( $sid, true ); }
		}
		foreach ( $menus as $mid ) { wp_delete_post( $mid, true ); }
		foreach ( $rooms as $rid ) { wp_delete_post( $rid, true ); }
		echo 'ok';
	` );
	}

	test.describe.serial( 'issue #934: 編集画面の追加料金', () => {
		test.beforeAll( async () => {
			restoreProviderSettings = snapshotProviderSettings();

			// 客室1室と、この画面で確認する追加料金プランを作る。
			roomId = insertAndGetId(
				`
			$id = wp_insert_post( array(
				'post_type'   => 'vkbm_resource',
				'post_status' => 'publish',
				'post_title'  => '${ PREFIX } Room',
			) );
			if ( is_wp_error( $id ) || ! $id ) { echo 'Error'; return; }
			echo $id;
		`,
				'room'
			);
			for ( const { year, month } of getCurrentAndNextTokyoMonths() ) {
				createShiftForMonth( roomId, year, month );
			}
			adminMenuId = seedNightMenu(
				`${ PREFIX } Admin Plan`,
				roomId,
				false
			);

			// 宿泊のサイトにする（予約枠の定員機能も有効になる）。
			await configureProviderSettings( {
				industry_preset: 'lodging',
				resource_label_singular: '客室',
				resource_label_plural: '客室',
				// 既存の設定値（予約締切・予約可能日数）に左右されず、
				// 2 日後・4 日後のチェックイン／アウトを常に受付内にする。
				provider_reservation_deadline_hours: 0,
				provider_max_advance_booking_days: 0,
			} );
		} );

		test.afterAll( () => {
			try {
				cleanupSeededData();
			} finally {
				restoreProviderSettings();
			}
		} );

		// @title 追加料金の切り替え・人数丸めと区分なし警告を同じ編集画面で確認する
		test( '追加料金の保存・人数丸めと区分なし警告（#934）', async ( {
			page,
		} ) => {
			test.setTimeout( 120000 );
			await test.step( '#934: 追加料金の切り替え・保存・人数丸め', async () => {
				setAdminBlockEditorPreferences();
				await loginAsAdmin( page );
				// @step サービスメニューの編集画面を開く（料金の単位は「1室1泊あたり」、追加料金のチェックは外れている）
				await page.goto(
					`/wp-admin/post.php?post=${ adminMenuId }&action=edit`
				);

				const checkbox = page.locator(
					'#vkbm_service_menu_night_extra_guest_enabled'
				);
				const includedField = page.locator(
					'#vkbm-night-included-guests-field'
				);
				const tiersRow = page.locator( '#vkbm-price-tiers-field' );
				await checkbox.waitFor( { state: 'attached', timeout: 15000 } );

				// @check 「規定人数を超える場合は人数に応じて追加料金あり」のチェックが出ていて、人数の欄と料金区分の行は隠れている
				await expect( checkbox ).toBeVisible();
				await expect(
					page.locator( '#vkbm-night-extra-guest-fields' )
				).toContainText(
					'規定人数を超える場合は人数に応じて追加料金あり'
				);
				await expect( checkbox ).not.toBeChecked();
				await expect( includedField ).toBeHidden();
				await expect( tiersRow ).toBeHidden();

				// @step チェックを入れて、基本料金に含まれる人数に最大人数（6 名）を超える 9 を入れる
				await checkbox.check();
				// @check 「基本料金に含まれる人数」の欄と料金区分の行が出て、区分の見出しが「超過1名・1泊あたりの追加料金」になる。基本料金は入力できる状態のまま
				await expect( includedField ).toBeVisible();
				await expect( includedField ).toContainText(
					'基本料金に含まれる人数'
				);
				await expect( tiersRow ).toBeVisible();
				await expect(
					tiersRow.locator( '.vkbm-price-tier-head-price' )
				).toHaveText( '超過1名・1泊あたりの追加料金' );
				await expect(
					page.locator( '#vkbm_service_menu_base_price' )
				).not.toHaveAttribute( 'readonly', /.*/ );
				await page
					.locator( '#vkbm_service_menu_night_included_guests' )
					.fill( '9' );

				// @step 保存する
				await page.locator( '.editor-post-publish-button' ).click();

				// @check 追加料金のチェックが保存され、基本料金に含まれる人数は最大人数（6 名）に丸められ、料金区分も残っている
				await expect
					.poll(
						() =>
							wpCliArgs(
								[
									'post',
									'meta',
									'get',
									adminMenuId,
									'_vkbm_night_included_guests',
								],
								{ stdio: 'pipe' }
							),
						{ timeout: 20000 }
					)
					.toBe( String( MAX_GUESTS ) );
				expect(
					wpCliArgs(
						[
							'post',
							'meta',
							'get',
							adminMenuId,
							'_vkbm_night_extra_guest_enabled',
						],
						{ stdio: 'pipe' }
					)
				).toBe( '1' );
				const savedLabels = wpEvalPhp( `
			$tiers = get_post_meta( ${ Number( adminMenuId ) }, '_vkbm_price_tiers', true );
			echo wp_json_encode( array_column( is_array( $tiers ) ? $tiers : array(), 'label' ) );
		` ).trim();
				expect( JSON.parse( savedLabels ) ).toEqual( [
					'大人',
					'子供',
				] );

				// @check 保存後、手動で再読み込みしなくても、人数を最大人数に丸めた警告がエディタの通知に出る
				await expect(
					page.locator( EDITOR_WARNING_NOTICE_SELECTOR )
				).toContainText( `${ MAX_GUESTS }人に変更しました`, {
					timeout: 20000,
				} );

				// @step 料金の単位を「1名1泊あたり」に切り替える
				await page.evaluate( () => {
					const radio = document.querySelector< HTMLInputElement >(
						'input[name="vkbm_service_menu[night_price_unit]"][value="per_guest"]'
					);
					if ( ! radio ) {
						throw new Error(
							'1名1泊あたりのラジオボタンが見つかりません。'
						);
					}
					radio.checked = true;
					radio.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				} );
				// @check 追加料金のチェックと人数の欄は隠れ、区分の見出しは1名1泊あたりの料金に戻る
				await expect(
					page.locator( '#vkbm-night-extra-guest-fields' )
				).toBeHidden();
				await expect(
					tiersRow.locator( '.vkbm-price-tier-head-price' )
				).not.toHaveText( '超過1名・1泊あたりの追加料金' );
			} );
			await test.step( '#934: 区分なし警告と通知の重複防止', async () => {
				// @step 未保存の単位変更を破棄し、追加料金オンで保存済みの編集画面を開き直す
				page.once( 'dialog', ( dialog ) => dialog.accept() );
				await page.goto(
					`/wp-admin/post.php?post=${ adminMenuId }&action=edit`
				);
				// @check 切り替え操作なしで料金区分の行が表示される
				await expect(
					page.locator( '#vkbm-price-tiers-field' )
				).toBeVisible( { timeout: 15000 } );

				// @step 基本料金に含む人数を4名にして料金区分を空にする
				await page
					.locator( '#vkbm_service_menu_night_included_guests' )
					.fill( '4' );

				await page
					.locator( '#vkbm-price-tiers-field' )
					.waitFor( { state: 'visible', timeout: 15000 } );
				await page.evaluate( () => {
					document
						.querySelectorAll< HTMLInputElement >(
							'#vkbm-price-tiers-field input[type="text"], #vkbm-price-tiers-field input[type="number"]'
						)
						.forEach( ( input ) => {
							input.value = '';
							input.dispatchEvent(
								new Event( 'input', { bubbles: true } )
							);
							input.dispatchEvent(
								new Event( 'change', { bubbles: true } )
							);
						} );
				} );

				// @step 保存する
				await page.locator( '.editor-post-publish-button' ).click();

				// @check 保存後、手動で再読み込みしなくても、料金区分が無いため追加料金が加算されない旨の警告がエディタの通知に出る
				await expect(
					page.locator( EDITOR_WARNING_NOTICE_SELECTOR )
				).toContainText(
					'料金区分が入力されていないため、追加料金は加算されません',
					{
						timeout: 20000,
					}
				);

				// @step タイトルを少し変えて、同じ警告が出る保存をもう一度行う
				const secondNoticeResponse = page.waitForResponse(
					async ( response ) => {
						if (
							! response.url().includes( 'service-menu-notice' )
						) {
							return false;
						}
						const body = await response.json().catch( () => null );
						return !! ( body && body.message );
					},
					{ timeout: 30000 }
				);
				await page.evaluate( ( title ) => {
					// eslint-disable-next-line @typescript-eslint/no-explicit-any
					( window as any ).wp.data
						.dispatch( 'core/editor' )
						.editPost( { title } );
				}, `${ PREFIX } NoTier Plan 2` );
				await page.locator( '.editor-post-publish-button' ).click();
				await secondNoticeResponse;

				// @check 同じ警告が2回続けて出ても、通知は積み重ならず1つだけになる
				await expect(
					page.locator( EDITOR_WARNING_NOTICE_SELECTOR )
				).toHaveCount( 1 );
			} );
		} );
	} );
} );
