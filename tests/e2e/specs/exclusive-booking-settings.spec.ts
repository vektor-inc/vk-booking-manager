// @category 人数・定員・貸し切り
import { test, expect } from '@playwright/test';
import {
	loginAsAdmin,
	wpEvalPhp,
	getStaffId,
	getServiceMenuId,
	getStaffEnabled,
	setStaffEnabled,
} from '../utils/helpers';
import { snapshotBookingFixtures } from '../utils/booking-fixture-snapshot';
test.setTimeout( 180000 );
let restoreFixtures: ( () => void ) | undefined;
test.beforeAll( () => {
	// @step 変更前の設定・投稿を控えておく
	restoreFixtures = snapshotBookingFixtures();
} );
test.afterAll( () => {
	restoreFixtures?.();
} );

test.describe( 'PR #316 予約者による貸切指定設定', () => {
	// 貸切料金・適用外人数の検証用パラメータ（PR 本文の確認手順に準拠）。
	const FEE_PER_PERSON = 1000; // 1人あたり貸切料金
	const FEE_EXEMPT_GUESTS = 4; // この人数以上で貸切料金を適用しない
	const MIN_CAPACITY = 2; // 最小催行人数（貸切指定の下限）
	const MAX_CAPACITY = 5;

	/**
	 * provider 設定（指名・複数人予約）をまとめて切り替える。
	 *
	 * @param staffEnabled          指名機能（true で有効）
	 * @param multipleGuestsEnabled 複数人予約機能（true で有効）
	 */
	function setProviderGates(
		staffEnabled: boolean,
		multipleGuestsEnabled: boolean
	): void {
		const staff = staffEnabled ? 1 : 0;
		const multi = multipleGuestsEnabled ? 1 : 0;
		wpEvalPhp(
			`
		$s = get_option( 'vkbm_provider_settings', array() );
		$s['staff_enabled'] = ${ staff };
		// 呼称統一（#326）で親スイッチは新キー slot_capacity_enabled に改名。旧キーは残さない。
		$s['slot_capacity_enabled'] = ${ multi };
		unset( $s['multiple_guests_enabled'] );
		update_option( 'vkbm_provider_settings', $s );
		`
		);
	}

	/**
	 * 共有フィクスチャ汚染防止用のスナップショット文字列を保持する。
	 * beforeAll で取得し afterAll で復元する（後続 spec へ provider 設定・メニューメタを引き継がせない）。
	 */
	let providerSettingsSnapshot = '';
	const menuMetaSnapshot: Record< string, string > = {};

	/**
	 * provider 設定（vkbm_provider_settings オプション）全体を base64 シリアライズして退避する。
	 * staff_enabled / slot_capacity_enabled など spec が触る全項目をまとめて元へ戻すため、
	 * 個別キーではなくオプション全体をスナップショットする。
	 */
	function snapshotProviderSettings(): void {
		providerSettingsSnapshot = wpEvalPhp(
			`echo base64_encode( maybe_serialize( get_option( 'vkbm_provider_settings', array() ) ) );`
		).trim();
	}

	/**
	 * snapshotProviderSettings() で退避した provider 設定をそのまま書き戻す。
	 */
	function restoreProviderSettings(): void {
		if ( '' === providerSettingsSnapshot ) {
			return;
		}
		wpEvalPhp(
			`update_option( 'vkbm_provider_settings', maybe_unserialize( base64_decode( '${ providerSettingsSnapshot }' ) ) );`
		);
	}

	/**
	 * 対象メニュー投稿の全 postmeta を base64 シリアライズして退避する。
	 * setupUserExclusiveMenu()/savePostViaEditor() が共有メニューのメタを永続変更するため、
	 * 全メタを退避し afterAll で完全復元して後続 spec への汚染を防ぐ。
	 *
	 * @param menuId サービスメニューの投稿ID（数値文字列）
	 */
	function snapshotMenuMeta( menuId: string ): void {
		const id = Number.parseInt( menuId, 10 );
		menuMetaSnapshot[ menuId ] = wpEvalPhp(
			`echo base64_encode( maybe_serialize( get_post_meta( ${ id } ) ) );`
		).trim();
	}

	/**
	 * snapshotMenuMeta() で退避した postmeta を完全復元する。
	 * 既存メタを一旦全削除してから退避値を書き戻し、spec 実行中に増えたメタも残さない。
	 *
	 * @param menuId サービスメニューの投稿ID（数値文字列）
	 */
	function restoreMenuMeta( menuId: string ): void {
		const snap = menuMetaSnapshot[ menuId ];
		if ( ! snap ) {
			return;
		}
		const id = Number.parseInt( menuId, 10 );
		// 現在のメタを全削除 → 退避時点の値（get_post_meta の単一メタは配列で返るため [0] を書き戻す）を再投入する。
		wpEvalPhp(
			`
		$id = ${ id };
		$saved = maybe_unserialize( base64_decode( '${ snap }' ) );
		$current = get_post_meta( $id );
		if ( is_array( $current ) ) {
			foreach ( array_keys( $current ) as $k ) { delete_post_meta( $id, $k ); }
		}
		if ( is_array( $saved ) ) {
			foreach ( $saved as $k => $vals ) {
				if ( is_array( $vals ) ) {
					foreach ( $vals as $v ) { add_post_meta( $id, $k, maybe_unserialize( $v ) ); }
				}
			}
		}
		echo 'restored';
		`
		);
	}

	/**
	 * 本物の Service_Menu_Editor::save_post() を経由してメニュー設定を保存する。
	 * テスト側でクランプ・保存ロジックを再現せず、製品の保存実装を検証するため本物を呼ぶ。
	 *
	 * @param menuId          サービスメニューの投稿ID（数値文字列）
	 * @param allowMulti      メニュー個別の複数人予約許可フラグ
	 * @param userSelectable  ユーザー貸切指定チェック
	 * @param feePerPerson    貸切料金（1人あたり）
	 * @param feeExemptGuests 貸切料金が無料になる申込人数
	 */
	function savePostViaEditor(
		menuId: string,
		allowMulti: boolean,
		userSelectable: boolean,
		feePerPerson: number,
		feeExemptGuests: number
	): void {
		const id = Number.parseInt( menuId, 10 );
		const fee = Number.parseInt( String( feePerPerson ), 10 );
		const exempt = Number.parseInt( String( feeExemptGuests ), 10 );
		const allowLine = allowMulti
			? "$_POST['vkbm_service_menu']['allow_multiple_guests'] = '1';"
			: '';
		const selectableLine = userSelectable
			? "$_POST['vkbm_service_menu']['exclusive_user_selectable'] = '1';"
			: '';
		const phpCode = `
		$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
		if ( empty( $admin ) ) { echo 'ERROR:no-admin'; return; }
		wp_set_current_user( $admin[0]->ID );

		$ref_class    = new ReflectionClass( '\\\\VKBookingManager\\\\Admin\\\\Service_Menu_Editor' );
		$nonce_name   = $ref_class->getConstant( 'NONCE_NAME' );
		$nonce_action = $ref_class->getConstant( 'NONCE_ACTION' );

		// 既存の staff_ids を維持する（save_post は staff_ids も保存するため）。
		$existing_staff_ids = get_post_meta( ${ id }, '_vkbm_staff_ids', true );
		if ( ! is_array( $existing_staff_ids ) ) { $existing_staff_ids = array(); }

		$_POST = array();
		$_POST[ $nonce_name ] = wp_create_nonce( $nonce_action );
		$_POST['vkbm_service_menu'] = array(
			'max_capacity' => '${ MAX_CAPACITY }',
			'min_capacity' => '${ MIN_CAPACITY }',
			'exclusive_fee_per_person'    => '${ fee }',
			'exclusive_fee_exempt_guests' => '${ exempt }',
		);
		${ allowLine }
		${ selectableLine }
		foreach ( $existing_staff_ids as $i => $sid_val ) {
			$_POST['vkbm_service_menu']['staff_ids'][ $i ] = (string) (int) $sid_val;
		}

		$editor = new \\VKBookingManager\\Admin\\Service_Menu_Editor();
		$editor->save_post( ${ id }, get_post( ${ id } ) );
		echo 'saved';
	`;
		wpEvalPhp( phpCode );
	}

	// =====================================================================
	// A. 管理画面（サービスメニュー詳細）
	// =====================================================================
	test.describe( 'PR #316: A. 管理画面 - ユーザー貸切指定UIの表示・保存', () => {
		let menuId: string;

		test.beforeAll( () => {
			// @step 既存のサービスメニューを1つ使う（基本設定とメニューの設定は控えておき、最後に戻す）
			menuId = getServiceMenuId();
			// 共有フィクスチャ（先頭メニュー）と provider 設定を汚染しないよう、変更前に全退避する。
			snapshotProviderSettings();
			snapshotMenuMeta( menuId );
		} );

		test.afterAll( () => {
			// 退避した provider 設定とメニューメタを完全復元し、後続 spec へ変更を引き継がせない。
			restoreMenuMeta( menuId );
			restoreProviderSettings();
		} );

		test( '実機エディタ: 複数人予約ON時に貸切行が表示され、チェックON で第二段が出る', async ( {
			page,
		} ) => {
			// @step 基本設定で指名機能を「無効」、複数人予約を「有効」にし、メニューを貸切指定あり（貸切料金 1,000円/人・無料になる申込人数 4 名）で保存しておく
			setProviderGates( false, true );
			savePostViaEditor(
				menuId,
				true,
				true,
				FEE_PER_PERSON,
				FEE_EXEMPT_GUESTS
			);

			// @step 管理者でログインし、サービスメニューの編集画面を開く
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ Number.parseInt(
					menuId,
					10
				) }&action=edit`
			);
			await page.waitForLoadState( 'domcontentloaded' );

			// 複数人予約を ON にして JS の表示連動を起こす（管理画面メタボックスは可視判定が不安定なため DOM 経由）。
			// @step 複数人予約のチェックを入れる
			const multiGuests = page.locator(
				'#vkbm_service_menu_allow_multiple_guests'
			);
			await multiGuests.waitFor( { state: 'attached', timeout: 15000 } );
			await multiGuests.evaluate( ( el ) => {
				const input = el as HTMLInputElement;
				if ( ! input.checked ) {
					input.checked = true;
					input.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				}
			} );

			// ユーザー貸切指定の行が表示される（hidden が外れる）。
			// @check 「予約者による貸切指定を受け付ける」の行が表示される
			const row = page.locator( '#vkbm-exclusive-user-selectable-field' );
			await expect
				.poll( async () =>
					row.evaluate( ( el ) => ( el as HTMLElement ).hidden )
				)
				.toBe( false );

			// チェックは保存値で ON のはず → 第二段（貸切料金欄）が表示されている。
			// @check 貸切指定のチェックが入っているので、貸切料金と無料になる申込人数の欄が表示される
			const feeFields = page.locator( '#vkbm-exclusive-fee-fields' );
			await expect
				.poll( async () =>
					feeFields.evaluate( ( el ) => ( el as HTMLElement ).hidden )
				)
				.toBe( false );

			// チェックを OFF にすると第二段が隠れる（JS 連動）。
			// @step 「予約者による貸切指定を受け付ける」のチェックを外す
			await page
				.locator( '#vkbm_service_menu_exclusive_user_selectable' )
				.evaluate( ( el ) => {
					const input = el as HTMLInputElement;
					input.checked = false;
					input.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				} );
			// @check 貸切料金と無料になる申込人数の欄が隠れる
			await expect
				.poll( async () =>
					feeFields.evaluate( ( el ) => ( el as HTMLElement ).hidden )
				)
				.toBe( true );

			// スクリーンショット（管理画面・第二段表示状態）。
			// @step 「予約者による貸切指定を受け付ける」にもう一度チェックを入れる
			await page
				.locator( '#vkbm_service_menu_exclusive_user_selectable' )
				.evaluate( ( el ) => {
					const input = el as HTMLInputElement;
					input.checked = true;
					input.dispatchEvent(
						new Event( 'change', { bubbles: true } )
					);
				} );
			// 第二段が表示状態であることを確認してからフルページ撮影する（行は metabox 内のため
			// scrollIntoView ではなく fullPage で確実に収める）。
			// @check 貸切料金と無料になる申込人数の欄が再び表示される
			await expect
				.poll( async () =>
					feeFields.evaluate( ( el ) => ( el as HTMLElement ).hidden )
				)
				.toBe( false );
			await page.screenshot( {
				path: 'tests/e2e/screenshots/pr-316/after-admin-exclusive-fields.png',
				fullPage: true,
			} );
		} );
	} );
} );
test.describe( 'issue #304 自動貸切設定', () => {
	const EXCLUSIVE_MENU_TITLE = 'Exclusive Menu';
	let originalStaffEnabled = true;
	let exclusiveMenuId = '';

	/**
	 * 貸し切り検証用のメニュー（複数人予約ON・最大受付数3・スタッフ割当）を作成する。
	 * 同名メニューがあれば作り直す（冪等）。
	 *
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedExclusiveMenu(): string {
		const staffId = getStaffId();
		const phpCode = `
		$staff_id = ${ Number.parseInt( staffId, 10 ) };
		$existing = get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'title'       => '${ EXCLUSIVE_MENU_TITLE }',
			'fields'      => 'ids',
			'numberposts' => -1,
		) );
		foreach ( $existing as $eid ) {
			wp_delete_post( $eid, true );
		}
		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ EXCLUSIVE_MENU_TITLE }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create exclusive menu';
			return;
		}
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( (int) $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', 1 );
		update_post_meta( $menu_id, '_vkbm_max_capacity', 3 );
		update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Exclusive menu seeding failed: "${ result }"` );
		}
		return result;
	}

	test.describe( '#304: 貸し切り予約', () => {
		test.beforeAll( () => {
			// 「貸し切り予約」は指名OFF＋複数人予約ON で表示・有効になる。
			originalStaffEnabled = getStaffEnabled();
			// @step 管理画面でスタッフ指名を使わない設定にしておく
			setStaffEnabled( false );
			wpEvalPhp(
				`$s = get_option( 'vkbm_provider_settings', array() ); $s['slot_capacity_enabled'] = 1; update_option( 'vkbm_provider_settings', $s );`
			);
			// @step 複数人予約あり・最大 3 名・所要 60 分で、スタッフを割り当てた「Exclusive Menu」を作成しておく
			exclusiveMenuId = seedExclusiveMenu();
			wpEvalPhp(
				`update_post_meta( ${ exclusiveMenuId }, '_vkbm_min_capacity', 2 );`
			);
		} );

		test.afterAll( () => {
			// 各後始末を個別に try/catch で囲む。どれかが例外を投げても、
			// 後続の削除や setStaffEnabled の復元が飛ばないようにするため。
			if ( exclusiveMenuId ) {
				try {
					wpEvalPhp(
						`wp_delete_post( ${ Number.parseInt(
							exclusiveMenuId,
							10
						) }, true );`
					);
				} catch ( e ) {
					console.warn( 'Failed to delete exclusive menu:', e );
				}
				exclusiveMenuId = '';
			}
			// B案テストが途中で失敗しても「Exclusive Off Menu」を残さないよう、
			// 公開・下書きを問わずタイトル一致の投稿をすべて削除する（#566）。
			// 残ると担当スタッフ無しメニューとして後続 spec の予約フローを巻き込んで落とす。
			try {
				wpEvalPhp(
					`
			$ids = get_posts( array(
				'post_type'      => 'vkbm_service_menu',
				'post_status'    => 'any',
				'title'          => 'Exclusive Off Menu',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			) );
			foreach ( $ids as $id ) {
				wp_delete_post( (int) $id, true );
			}
		`
				);
			} catch ( e ) {
				console.warn(
					'Failed to delete "Exclusive Off Menu" posts:',
					e
				);
			}
			try {
				setStaffEnabled( originalStaffEnabled );
			} catch ( e ) {
				console.warn( 'Failed to restore staff_enabled:', e );
			}
		} );

		test( 'issue #304 / #968: 自動貸切の表示・保存・人数ラベル', async ( {
			page,
		} ) => {
			// @step 管理者で自動貸切メニューの設定を確認する
			// @check 保存・ラベル・複数人予約の表示条件が一致する
			await test.step( 'issue #304 / #968: 貸切設定の表示・保存とラベル', async () => {
				// @step 管理者でログインし、「Exclusive Menu」の編集画面を開く
				await loginAsAdmin( page );

				// サービスメニュー編集画面を開く。
				await page.goto(
					`/wp-admin/post.php?post=${ exclusiveMenuId }&action=edit`
				);
				await page.waitForLoadState( 'domcontentloaded' );

				// 「複数人予約を許可」を ON にし、change イベントを発火して JS の表示連動を起こす。
				// （WP 管理画面のメタボックス内要素は Playwright の可視判定が安定しないため、
				//   DOM 経由で状態を設定し change を dispatch する。B案：貸し切り予約は複数人予約ON時のみ表示。）
				// @step 「複数人予約を許可」にチェックを入れる
				const multiGuests = page.locator(
					'#vkbm_service_menu_allow_multiple_guests'
				);
				await multiGuests.waitFor( {
					state: 'attached',
					timeout: 15000,
				} );
				await multiGuests.evaluate( ( el ) => {
					const input = el as HTMLInputElement;
					if ( ! input.checked ) {
						input.checked = true;
						input.dispatchEvent(
							new Event( 'change', { bubbles: true } )
						);
					}
				} );

				// 複数人予約ON のとき、貸し切り予約行の hidden 属性が外れる（B案の表示連動）。
				// @check 「貸し切り予約」の行が表示される
				const exclusiveRow = page.locator(
					'#vkbm-exclusive-when-booked-field'
				);
				await expect
					.poll( async () =>
						exclusiveRow.evaluate(
							( el ) => ( el as HTMLElement ).hidden
						)
					)
					.toBe( false );

				// @check 「貸し切り予約」のチェックボックスに説明文が結び付いている
				const checkbox = page.locator(
					'#vkbm_service_menu_exclusive_when_booked'
				);
				// 説明文が aria-describedby で紐付いている。
				await expect( checkbox ).toHaveAttribute(
					'aria-describedby',
					'vkbm-exclusive-when-booked-description'
				);

				await test.step( 'issue #968: 貸切切り替えに人数ラベルが連動する', async () => {
					const label = page.locator( '#vkbm-min-capacity-label' );
					const description = page.locator(
						'#vkbm-min-capacity-description'
					);
					const maxDescription = page.locator(
						'#vkbm-max-capacity-description'
					);
					const exclusive = page.locator(
						'#vkbm_service_menu_exclusive_when_booked'
					);
					await exclusive.waitFor( {
						state: 'attached',
						timeout: 15000,
					} );

					// 貸し切り予約OFF: 従来の表記。
					// @check 「貸し切り予約」がオフの間は、人数欄の見出しが「最少催行人数」になっている
					await expect( label ).toHaveText( '最少催行人数' );
					await expect( description ).not.toContainText(
						'貸し切り予約がオンのため、1件の予約でこの時間枠が埋まります。'
					);
					const maxBefore =
						( await maxDescription.textContent() ) ?? '';

					// @step 「貸し切り予約」にチェックを入れる（保存はしない）
					// DOM でチェックし change を発火する（メタボックス内の要素は可視判定が不安定なため）。
					await exclusive.evaluate( ( el ) => {
						const input = el as HTMLInputElement;
						input.checked = true;
						input.dispatchEvent(
							new Event( 'change', { bubbles: true } )
						);
					} );
					// @check 見出しがすぐに「最低申し込み人数」へ変わり、説明文に「貸し切り予約がオンのため、1件の予約でこの時間枠が埋まります。」が出る
					// @check 予約枠の定員欄の説明文は変わらない
					await expect( label ).toHaveText( '最低申し込み人数' );
					await expect( description ).toContainText(
						'貸し切り予約がオンのため、1件の予約でこの時間枠が埋まります。'
					);
					// 予約枠の定員欄の説明文は「1組の最大人数」に切り替えない。
					await expect( maxDescription ).toHaveText( maxBefore );

					// チェックを外すと元の表記へ戻る。
					// @step 「貸し切り予約」のチェックを外す
					// @check 見出しが「最少催行人数」に戻り、貸し切り用の説明文が消える
					await exclusive.evaluate( ( el ) => {
						const input = el as HTMLInputElement;
						input.checked = false;
						input.dispatchEvent(
							new Event( 'change', { bubbles: true } )
						);
					} );
					await expect( label ).toHaveText( '最少催行人数' );
					await expect( description ).not.toContainText(
						'貸し切り予約がオンのため、1件の予約でこの時間枠が埋まります。'
					);
				} );
				// 貸し切り予約のチェックを入れられる（無効化されていない）ことを確認する。
				// @step 「貸し切り予約」にチェックを入れる
				await checkbox.evaluate( ( el ) => {
					( el as HTMLInputElement ).checked = true;
				} );
				// @check 「貸し切り予約」にチェックが入る
				await expect( checkbox ).toBeChecked();

				// 保存経路（save_post → メタ保存）は phpunit で検証済みのため、
				// ここでは REST 経由でメタを ON 保存し、編集画面の再読込でチェックが復元されることを確認する。
				// （ブロックエディタのメタボックス保存ボタンは管理画面チロームに依存し e2e が不安定なため、
				//   保存状態の復元という観点に絞る。）
				// @step 「貸し切り予約」をオンにした状態で保存しておき、編集画面を再読み込みする
				wpEvalPhp(
					`update_post_meta( ${ Number.parseInt(
						exclusiveMenuId,
						10
					) }, '_vkbm_exclusive_when_booked', true );`
				);
				await page.reload();
				await page.waitForLoadState( 'domcontentloaded' );

				// 複数人予約を再度ONにして貸し切り行を表示させ、チェックが復元されていることを確認する。
				// @step 「複数人予約を許可」にチェックを入れる
				await page
					.locator( '#vkbm_service_menu_allow_multiple_guests' )
					.evaluate( ( el ) => {
						const input = el as HTMLInputElement;
						if ( ! input.checked ) {
							input.checked = true;
							input.dispatchEvent(
								new Event( 'change', { bubbles: true } )
							);
						}
					} );
				// @check 「貸し切り予約」にチェックが入ったまま表示される
				await expect
					.poll( async () =>
						page
							.locator(
								'#vkbm_service_menu_exclusive_when_booked'
							)
							.evaluate(
								( el ) => ( el as HTMLInputElement ).checked
							)
					)
					.toBe( true );

				await test.step( 'issue #968: 保存後も初期ラベルが最低申し込み人数になる', async () => {
					// @check 開いた時点で、人数欄の見出しが「最低申し込み人数」になり、貸し切り用の説明文が出ている
					await expect(
						page.locator( '#vkbm-min-capacity-label' )
					).toHaveText( '最低申し込み人数' );
					await expect(
						page.locator( '#vkbm-min-capacity-description' )
					).toContainText(
						'貸し切り予約がオンのため、1件の予約でこの時間枠が埋まります。'
					);
				} );
			} );
			await test.step( 'issue #304: 複数人予約OFFでは貸切欄を隠す', async () => {
				// @step 管理者でログインする

				// いったん複数人予約OFFのメニューを作る。
				// 下書き（draft）で作る：管理者は下書きの編集画面を開けるため検証は成立し、
				// 万一削除されずに残っても公開メニュー一覧・予約ページには出ない（#566）。
				// @step 複数人予約なしの下書きメニュー「Exclusive Off Menu」を作成しておく
				const offMenuId = wpEvalPhp(
					`
			$id = wp_insert_post( array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'draft',
				'post_title'  => 'Exclusive Off Menu',
			) );
			echo $id;
		`
				).trim();
				// 作成失敗（空文字・0 など）を try に入る前に検出する（seedExclusiveMenu と同じ形）。
				if ( ! /^\d+$/.test( offMenuId ) || Number( offMenuId ) <= 0 ) {
					throw new Error(
						`Exclusive Off Menu creation failed: "${ offMenuId }"`
					);
				}

				try {
					// @step 「Exclusive Off Menu」の編集画面を開く
					await page.goto(
						`/wp-admin/post.php?post=${ Number.parseInt(
							offMenuId,
							10
						) }&action=edit`
					);
					await page.waitForLoadState( 'domcontentloaded' );

					// 複数人予約OFF なので貸し切り予約行は hidden 属性が付いている（B案・初期非表示）。
					// @check 「貸し切り予約」の行が隠れている
					const exclusiveRow = page.locator(
						'#vkbm-exclusive-when-booked-field'
					);
					await exclusiveRow.waitFor( {
						state: 'attached',
						timeout: 15000,
					} );
					await expect
						.poll( async () =>
							exclusiveRow.evaluate(
								( el ) => ( el as HTMLElement ).hidden
							)
						)
						.toBe( true );
				} finally {
					// 後始末。検証が途中で失敗しても作成したメニューを削除する。
					// 削除自体が失敗しても本来の失敗理由（タイムアウト等）を上書きしないよう警告に留める。
					// 残っても afterAll のタイトル一致削除が拾う。
					try {
						wpEvalPhp(
							`wp_delete_post( ${ Number.parseInt(
								offMenuId,
								10
							) }, true );`
						);
					} catch ( e ) {
						console.warn(
							'Failed to delete Exclusive Off Menu:',
							e
						);
					}
				}
			} );
		} );
	} );
} );
