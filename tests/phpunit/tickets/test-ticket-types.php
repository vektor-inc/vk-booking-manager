<?php
/**
 * チケットの条件と保存経路のテスト。
 *
 * @package VKBookingManager
 */

use VKBookingManager\Tickets\Ticket_Types;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;

/**
 * チケットの種類の検証。
 *
 * @group tickets
 */
class Ticket_Types_Test extends WP_UnitTestCase {
	/**
	 * 対象メニュー。
	 *
	 * @var int
	 */
	private $menu;

	/** テストの利用者とメニューを用意する。 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->menu = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
			)
		);
	}

	/** リクエストを片付ける。 */
	public function tear_down(): void {
		$_POST = array();
		$_GET  = array();
		if ( is_locale_switched() ) {
			restore_current_locale();
		}
		Industry_Presets::clear_cache();
		set_current_screen( 'front' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * 有効な基本条件を返す。
	 *
	 * @return array 条件。
	 */
	private function rules(): array {
		return array(
			'grant_mode'     => 'monthly',
			'uses'           => 2,
			'validity_value' => 3,
			'validity_unit'  => 'months',
			'menu_ids'       => array( $this->menu ),
		);
	}

	/** 正常例と不正な型・境界・泊プランを検証する。 */
	public function test_validate(): void {
		update_option( Settings_Repository::OPTION_KEY, array( 'industry_preset' => 'lodging' ) );
		Industry_Presets::clear_cache();
		$night = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $night, Service_Menu_Post_Type::META_BOOKING_UNIT, 'night' );
		$cases = array(
			array( array(), true ),
			array( array( 'uses' => null ), true ),
			array(
				array(
					'grant_mode' => 'once',
					'uses'       => 10,
				),
				true,
			),
			array(
				array(
					'grant_mode'    => 'once',
					'uses'          => null,
					'validity_unit' => 'days',
				),
				true,
			),
			array( array( 'uses' => 0 ), false ),
			array( array( 'uses' => 10000 ), false ),
			array( array( 'uses' => '2.5' ), false ),
			array( array( 'uses' => array() ), false ),
			array( array( 'grant_mode' => 'invalid' ), false ),
			array(
				array(
					'grant_mode'    => 'once',
					'validity_unit' => 'years',
				),
				false,
			),
			array(
				array(
					'grant_mode'     => 'once',
					'validity_value' => 0,
				),
				false,
			),
			array( array( 'menu_ids' => array() ), false ),
			array( array( 'menu_ids' => array( $night ) ), \VKBookingManager\Admin\Pro_Upsell::is_free_edition() ),
			array( array( 'menu_ids' => array( -1 ) ), false ),
			array( array( 'menu_ids' => array( 999999 ) ), false ),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case[1], ! is_wp_error( Ticket_Types::validate( array_merge( $this->rules(), $case[0] ) ) ), wp_json_encode( $case[0] ) );
		}
		// 非公開になった選択は保持するが、新たに選ぶことはできない。
		wp_update_post(
			array(
				'ID'          => $this->menu,
				'post_status' => 'draft',
			)
		);
		$this->assertWPError( Ticket_Types::validate( $this->rules() ) );
		$this->assertIsArray( Ticket_Types::validate( $this->rules(), $this->rules() ) );
	}

	/** サーバーのエラーとフォーム・一覧の案内に店舗の呼び方を反映する。 */
	public function test_validate_and_render_and_column_menu_labels(): void {
		switch_to_locale( 'ja' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
		$id = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE ) );
		// 未設定・空欄・既定値は従来の日本語を保ち、変更時だけ呼び方を差し込む。
		$cases = array(
			array(
				'test_condition_name' => '呼び方が未設定なら従来のサービスメニューを表示する',
				'settings'            => array(),
				'expected'            => array( 'サービスメニューを1つ以上選んでください。', '泊単位ではない公開中のサービスメニューを選んでください。', 'サービスメニューを選び直してください。', 'サービスメニューを追加' ),
			),
			array(
				'test_condition_name' => '呼び方が空欄なら従来のサービスメニューを表示する',
				'settings'            => array( 'menu_label' => '' ),
				'expected'            => array( 'サービスメニューを1つ以上選んでください。', '泊単位ではない公開中のサービスメニューを選んでください。', 'サービスメニューを選び直してください。', 'サービスメニューを追加' ),
			),
			array(
				'test_condition_name' => '呼び方が既定値なら従来のサービスメニューを表示する',
				'settings'            => array( 'menu_label' => 'サービスメニュー' ),
				'expected'            => array( 'サービスメニューを1つ以上選んでください。', '泊単位ではない公開中のサービスメニューを選んでください。', 'サービスメニューを選び直してください。', 'サービスメニューを追加' ),
			),
			array(
				'test_condition_name' => '呼び方をプランに変えたらエラーと案内にもプランを表示する',
				'settings'            => array( 'menu_label' => 'プラン' ),
				'expected'            => array( 'プランを1つ以上選んでください。', '泊単位ではない公開中のプランを選んでください。', 'プランを選び直してください。', 'プランを追加' ),
			),
		);
		foreach ( $cases as $case ) {
			update_option( Settings_Repository::OPTION_KEY, $case['settings'] );
			Industry_Presets::clear_cache();
			wp_update_post(
				array(
					'ID'          => $this->menu,
					'post_status' => 'publish',
				)
			);
			$this->assertIsArray( Ticket_Types::validate( $this->rules() ), $case['test_condition_name'] );
			// 対象なし・不正なID・新規の利用不可IDの3つの拒否経路を確かめる。
			foreach ( array( array(), array( -1 ), array( 2147483647 ) ) as $index => $menu_ids ) {
				$result = Ticket_Types::validate( array_merge( $this->rules(), array( 'menu_ids' => $menu_ids ) ) );
				$this->assertWPError( $result, $case['test_condition_name'] );
				$this->assertSame( $case['expected'][ 2 === $index ? 1 : 0 ], $result->get_error_message( 'menu_ids' ), $case['test_condition_name'] );
			}
			// 保存済みの対象が使えなくなったときのフォームと一覧、追加リンクを確かめる。
			wp_update_post(
				array(
					'ID'          => $this->menu,
					'post_status' => 'draft',
				)
			);
			update_post_meta( $id, Ticket_Types::META_KEY, $this->rules() );
			$handler = new Ticket_Types();
			ob_start();
			$handler->render( get_post( $id ), array( 'args' => array( 'section' => 'menus' ) ) );
			$html = ob_get_clean();
			$this->assertStringContainsString( $case['expected'][0], $html, $case['test_condition_name'] );
			$this->assertStringContainsString( $case['expected'][2], $html, $case['test_condition_name'] );
			$this->assertStringContainsString( '>' . $case['expected'][3] . '</a>', $html, $case['test_condition_name'] );
			ob_start();
			$handler->column( 'menus', $id );
			$this->assertSame( $case['expected'][2], ob_get_clean(), $case['test_condition_name'] );
		}
	}

	/** 保存し直し、不正更新、復元、フォームなしの経路で条件を守る。 */
	public function test_filter_post_data_and_save(): void {
		foreach ( array(
			array( 'uses' => 2 ),
			array( 'uses' => null ),
			array(
				'grant_mode' => 'once',
				'uses'       => 10,
			),
		) as $example ) {
			$rules = array_merge( $this->rules(), $example );
			$_POST = array(
				'vkbm_ticket_nonce' => wp_create_nonce( 'vkbm_ticket' ),
				'vkbm_ticket'       => $rules,
			);
			if ( null === $rules['uses'] ) {
				$_POST['vkbm_ticket']['unlimited'] = '1';
			}
			$id    = wp_insert_post(
				array(
					'post_type'   => Ticket_Types::POST_TYPE,
					'post_title'  => 'Ticket',
					'post_status' => 'publish',
				)
			);
			$saved = get_post_meta( $id, Ticket_Types::META_KEY, true );
			$this->assertSame( $rules['uses'], $saved['uses'] );
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Updated',
				)
			);
			$this->assertSame( $saved, get_post_meta( $id, Ticket_Types::META_KEY, true ) );
			// 無効な更新はタイトルも条件も以前の値を残す。
			$_POST['vkbm_ticket']['menu_ids'] = array();
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => '',
				)
			);
			$this->assertSame( 'Updated', get_the_title( $id ) );
			$this->assertSame( $saved, get_post_meta( $id, Ticket_Types::META_KEY, true ) );
			$_POST = array();
			wp_trash_post( $id );
			wp_untrash_post( $id );
			$this->assertSame( $saved, get_post_meta( $id, Ticket_Types::META_KEY, true ) );
		}
		// フォームなしの作成と不備のあるフォームはいずれも登録済みにしない。
		foreach ( array(
			array(),
			array(
				'vkbm_ticket_nonce' => wp_create_nonce( 'vkbm_ticket' ),
				'vkbm_ticket'       => array(),
			),
		) as $request ) {
			$_POST = $request;
			$id    = wp_insert_post(
				array(
					'post_type'   => Ticket_Types::POST_TYPE,
					'post_title'  => 'Invalid',
					'post_status' => 'publish',
				)
			);
			$this->assertSame( 'draft', get_post_status( $id ) );
			$this->assertSame( '', get_post_meta( $id, Ticket_Types::META_KEY, true ) );
		}
	}

	/** 投稿権限を持たない事業者と権限のない利用者を確認する。 */
	public function test_register_post_type(): void {
		$type = get_post_type_object( Ticket_Types::POST_TYPE );
		$this->assertFalse( $type->public );
		$this->assertFalse( $type->show_in_rest );
		foreach ( array(
			'administrator'       => true,
			'provider_site_owner' => true,
			'provider_owner'      => true,
			'subscriber'          => false,
		) as $role => $expected ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			foreach ( array( 'create_posts', 'edit_posts', 'delete_posts', 'publish_posts' ) as $cap ) {
				$this->assertSame( $expected, current_user_can( $type->cap->$cap ), $role . ':' . $cap );
			}
		}
		$this->assertContains( Ticket_Types::POST_TYPE, \VKBookingManager\Uninstall\Uninstaller::POST_TYPES );
	}
	/** 権限のない送信と表示用の不正な型を安全に扱う。 */
	public function test_render_and_denied_save(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_POST = array(
			'vkbm_ticket_nonce' => wp_create_nonce( 'vkbm_ticket' ),
			'vkbm_ticket'       => $this->rules(),
		);
		$id    = wp_insert_post(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Denied',
			)
		);
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( '', get_post_meta( $id, Ticket_Types::META_KEY, true ) );
		set_transient(
			'vkbm_ticket_errors_' . get_current_user_id() . '_' . $id,
			array(
				'token'  => 'render-token',
				'input'  => array(
					'uses'     => array(),
					'menu_ids' => 'invalid',
				),
				'errors' => array( 'uses' => array( 'invalid' ) ),
				'title'  => 'Retry',
			),
			30
		);
		set_current_screen( Ticket_Types::POST_TYPE );
		$_GET    = array(
			'post'              => $id,
			'vkbm_ticket_error' => 'render-token',
		);
		$handler = new Ticket_Types();
		ob_start();
		$handler->render( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'vkbm-ticket-form', $html );
		$this->assertStringContainsString( 'data-server-error="uses"', $html );
		$this->assertArrayNotHasKey( 'date', $handler->columns( array( 'cb' => 'checkbox' ) ) );
		$this->assertArrayNotHasKey(
			'edit',
			$handler->bulk_actions(
				array(
					'edit'  => 'edit',
					'trash' => 'trash',
				)
			)
		);
		$this->assertArrayNotHasKey( 'inline hide-if-no-js', $handler->row_actions( array( 'inline hide-if-no-js' => 'edit' ), get_post( $id ) ) );
		$this->assertFalse( post_type_supports( Ticket_Types::POST_TYPE, 'editor' ) );
		$this->assertFalse( post_type_supports( Ticket_Types::POST_TYPE, 'revisions' ) );
		delete_transient( 'vkbm_ticket_errors_' . get_current_user_id() . '_' . $id );
	}
	/** アーカイブ・公開状態・業種別の泊判定を候補と保持と表示で揃える。 */
	public function test_available_menu(): void {
		$handler = new Ticket_Types();
		$is_free = \VKBookingManager\Admin\Pro_Upsell::is_free_edition();
		$cases   = array(
			array( '通常の公開メニュー', 'custom', 'publish', '', '', true, true ),
			array( 'アーカイブ済み', 'custom', 'publish', '1', '', false, true ),
			array( '非公開', 'custom', 'draft', '', '', false, true ),
			array( '宿泊の泊プラン（無料版では時間枠）', 'lodging', 'publish', '', 'night', $is_free, $is_free ),
			array( '別業種に残る泊メタ', 'custom', 'publish', '', 'night', true, true ),
		);
		foreach ( $cases as $case ) {
			update_option( Settings_Repository::OPTION_KEY, array( 'industry_preset' => $case[1] ) );
			Industry_Presets::clear_cache();
			wp_update_post(
				array(
					'ID'          => $this->menu,
					'post_status' => $case[2],
				)
			);
			update_post_meta( $this->menu, '_vkbm_is_archived', $case[3] );
			update_post_meta( $this->menu, Service_Menu_Post_Type::META_BOOKING_UNIT, $case[4] );
			$this->assertSame( $case[5], Ticket_Types::available_menu( $this->menu ), $case[0] );
			$this->assertSame( $case[5], ! is_wp_error( Ticket_Types::validate( $this->rules() ) ), $case[0] );
			$this->assertSame( $case[6], ! is_wp_error( Ticket_Types::validate( $this->rules(), $this->rules() ) ), $case[0] );
			$id = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE ) );
			update_post_meta( $id, Ticket_Types::META_KEY, $this->rules() );
			ob_start();
			$handler->column( 'menus', $id );
			$html = ob_get_clean();
			$this->assertSame( ! $case[5], str_contains( $html, __( 'Please select service menus again.', 'vk-booking-manager' ) ), $case[0] );
			ob_start();
			$handler->render( get_post( $id ), array( 'args' => array( 'section' => 'menus' ) ) );
			$html = ob_get_clean();
			$this->assertSame( $case[5], str_contains( $html, 'class="vkbm-ticket-menu-group"' ), $case[0] );
			$this->assertStringContainsString( 'value="' . $this->menu . '"', $html, $case[0] );
		}
	}

	/** 対象メニューの投稿タイプと状態に応じた名前を表示する。 */
	public function test_render_menu_titles(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'provider_owner' ) ) );
		$id    = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE ) );
		$cases = array(
			array( '一般投稿', 'post', 'draft', '', false ),
			array( '非公開メニュー', Service_Menu_Post_Type::POST_TYPE, 'private', '', true ),
			array( '下書きメニュー', Service_Menu_Post_Type::POST_TYPE, 'draft', '', true ),
			array( 'アーカイブ済みメニュー', Service_Menu_Post_Type::POST_TYPE, 'publish', '1', true ),
		);
		set_current_screen( Ticket_Types::POST_TYPE );
		foreach ( $cases as $case ) {
			$menu_id = self::factory()->post->create(
				array(
					'post_type'   => $case[1],
					'post_status' => $case[2],
					'post_title'  => 'Menu title ' . $case[0],
				)
			);
			update_post_meta( $menu_id, '_vkbm_is_archived', $case[3] );
			$rules             = $this->rules();
			$rules['menu_ids'] = array( $menu_id );
			$this->assertWPError( Ticket_Types::validate( $rules ), $case[0] );

			// 保存済みの条件と入力の再表示をそれぞれ確かめる。
			foreach ( array( false, true ) as $failed ) {
				update_post_meta( $id, Ticket_Types::META_KEY, $rules );
				$_GET = array();
				if ( $failed ) {
					set_transient(
						'vkbm_ticket_errors_' . get_current_user_id() . '_' . $id,
						array(
							'token'  => 'menu-title-token',
							'input'  => $rules,
							'errors' => array( 'menu_ids' => array( 'Select again' ) ),
							'title'  => 'Ticket',
						),
						30
					);
					$_GET = array(
						'post'              => $id,
						'vkbm_ticket_error' => 'menu-title-token',
					);
				}
				$handler = new Ticket_Types();
				ob_start();
				$handler->render( get_post( $id ), array( 'args' => array( 'section' => 'menus' ) ) );
				$html = ob_get_clean();
				$this->assertSame( $failed, str_contains( $html, 'data-server-error="menu_ids"' ), $case[0] );
				$this->assertSame( $case[4], str_contains( $html, 'Menu title ' . $case[0] ), $case[0] );
				if ( ! $case[4] ) {
					$this->assertStringContainsString( '#' . $menu_id, $html, $case[0] );
				}
				$this->assertStringContainsString( __( 'Unavailable', 'vk-booking-manager' ), $html, $case[0] );
				delete_transient( 'vkbm_ticket_errors_' . get_current_user_id() . '_' . $id );
			}
		}
	}

	/** 外から渡された状態・パスワード・未来日時と復元を正規化する。 */
	public function test_filter_post_data_status(): void {
		foreach ( array( 'draft', 'private', 'future', 'pending', 'publish' ) as $status ) {
			$_POST = array(
				'vkbm_ticket_nonce' => wp_create_nonce( 'vkbm_ticket' ),
				'vkbm_ticket'       => $this->rules(),
			);
			$id    = wp_insert_post(
				array(
					'post_type'     => Ticket_Types::POST_TYPE,
					'post_title'    => 'Valid',
					'post_status'   => $status,
					'post_password' => 'secret',
					'post_date'     => '2099-01-01 00:00:00',
					'post_date_gmt' => '2099-01-01 00:00:00',
				)
			);
			$this->assertSame( 'publish', get_post_status( $id ), $status );
			$this->assertSame( '', get_post( $id )->post_password, $status );
			$_POST = array();
			wp_update_post(
				array(
					'ID'            => $id,
					'post_status'   => $status,
					'post_password' => 'secret',
				)
			);
			$this->assertSame( 'publish', get_post_status( $id ), $status );
			$this->assertSame( '', get_post( $id )->post_password, $status );
			wp_trash_post( $id );
			$this->assertSame( 'trash', get_post_status( $id ) );
			wp_untrash_post( $id );
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
		// 不備のある新規は下書きに留まり、復元時も登録済みにはしない。
		$_POST = array(
			'vkbm_ticket_nonce' => wp_create_nonce( 'vkbm_ticket' ),
			'vkbm_ticket'       => array(),
		);
		$id    = wp_insert_post(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'post_title'  => 'Invalid',
				'post_status' => 'private',
			)
		);
		$this->assertSame( 'draft', get_post_status( $id ) );
		$_POST = array();
		wp_trash_post( $id );
		wp_untrash_post( $id );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	/** 2件の失敗を分離し、目印が一致する直後の画面で一度だけ復元する。 */
	public function test_redirect_and_notice(): void {
		$ids = array();
		foreach ( array( '失敗A', '失敗B' ) as $title ) {
			$_POST    = array(
				'vkbm_ticket_nonce' => wp_create_nonce( 'vkbm_ticket' ),
				'vkbm_ticket'       => array( 'uses' => '0' ),
			);
			$id       = wp_insert_post(
				array(
					'post_type'   => Ticket_Types::POST_TYPE,
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			);
			$location = apply_filters( 'redirect_post_location', admin_url( 'post.php?post=' . $id . '&action=edit&message=6' ), $id );
			parse_str( wp_parse_url( $location, PHP_URL_QUERY ), $query );
			$this->assertArrayNotHasKey( 'message', $query );
			$this->assertArrayHasKey( 'vkbm_ticket_error', $query );
			$ids[ $id ] = $query;
		}
		$other_user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$owner      = get_current_user_id();
		foreach ( $ids as $id => $query ) {
			foreach ( array(
				array( '一覧には出さない', 'edit-' . Ticket_Types::POST_TYPE, $query, $owner, false ),
				array( '目印なしでは出さない', Ticket_Types::POST_TYPE, array( 'post' => $id ), $owner, false ),
				array( '別の種類には出さない', Ticket_Types::POST_TYPE, array_merge( $query, array( 'post' => $id + 999 ) ), $owner, false ),
				array( '別の利用者には出さない', Ticket_Types::POST_TYPE, $query, $other_user, false ),
				array( '直後の画面だけ表示', Ticket_Types::POST_TYPE, $query, $owner, true ),
			) as $case ) {
				set_current_screen( $case[1] );
				$_GET = $case[2];
				wp_set_current_user( $case[3] );
				$handler = new Ticket_Types();
				ob_start();
				$handler->notice();
				$html = ob_get_clean();
				$this->assertSame( $case[4], str_contains( $html, 'notice-error' ), $case[0] );
			}
			ob_start();
			$handler->render_name( get_post( $id ) );
			$handler->render( get_post( $id ) );
			$handler->render( get_post( $id ), array( 'args' => array( 'section' => 'menus' ) ) );
			$html = ob_get_clean();
			$this->assertStringContainsString( 'value="0"', $html );
			$this->assertFalse( get_transient( 'vkbm_ticket_errors_' . $owner . '_' . $id ) );
			ob_start();
			( new Ticket_Types() )->notice();
			$this->assertStringNotContainsString( 'notice-error', ob_get_clean() );
		}
	}

	/** 空一覧の判定は下書き・検索・ゴミ箱を区別する。 */
	public function test_is_empty_list(): void {
		$handler = new Ticket_Types();
		set_current_screen( 'edit-' . Ticket_Types::POST_TYPE );
		foreach ( array(
			array( '通常の0件', array(), true ),
			array( 'ゴミ箱の0件', array( 'post_status' => 'trash' ), false ),
			array( '検索の0件', array( 's' => 'missing' ), false ),
			array( '数字の0の検索', array( 's' => '0' ), false ),
			array( '下書きだけの表示', array( 'post_status' => 'draft' ), false ),
		) as $case ) {
			$_GET = $case[1];
			$this->assertSame( $case[2], $handler->is_empty_list(), $case[0] );
		}
		$_GET    = array();
		$trashed = self::factory()->post->create(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'post_status' => 'trash',
			)
		);
		$this->assertTrue( $handler->is_empty_list(), 'ゴミ箱に1件だけでも通常一覧は空' );
		$_GET = array( 'post_status' => 'trash' );
		$this->assertFalse( $handler->is_empty_list(), 'ゴミ箱の一覧は案内で置き換えない' );
		wp_delete_post( $trashed, true );
		$_GET = array();
		self::factory()->post->create(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$this->assertFalse( $handler->is_empty_list(), '下書きがあるときは空一覧ではない' );
	}

	/** 一覧の回数と期間、保存箱と通知を確認する。 */
	public function test_column_and_messages(): void {
		switch_to_locale( 'ja' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
		$handler = new Ticket_Types();
		$id      = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE ) );
		foreach ( array(
			array( 'uses', array( 'uses' => 4 ), '毎月 4回' ),
			array(
				'uses',
				array(
					'grant_mode' => 'once',
					'uses'       => 10,
				),
				'まとめて 10回',
			),
			array( 'uses', array( 'uses' => null ), '無制限' ),
			array(
				'validity',
				array(
					'grant_mode'     => 'once',
					'validity_value' => 3,
					'validity_unit'  => 'months',
				),
				'付与した日から 3ヶ月',
			),
			array(
				'validity',
				array(
					'grant_mode'     => 'once',
					'validity_value' => 30,
					'validity_unit'  => 'days',
				),
				'付与した日から 30日',
			),
		) as $case ) {
			update_post_meta( $id, Ticket_Types::META_KEY, array_merge( $this->rules(), $case[1] ) );
			ob_start();
			$handler->column( $case[0], $id );
			$this->assertSame( $case[2], ob_get_clean() );
		}
		$handler->add_meta_boxes();
		$this->assertFalse( $GLOBALS['wp_meta_boxes'][ Ticket_Types::POST_TYPE ]['side']['core']['submitdiv'] ?? false );
		ob_start();
		$handler->render_save( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'vkbm-ticket-save-button', $html );
		$this->assertStringNotContainsString( 'post_password', $html );
		foreach ( $handler->messages( array() )[ Ticket_Types::POST_TYPE ] as $message ) {
			$this->assertStringNotContainsString( '投稿', $message );
		}
		foreach ( $handler->bulk_messages( array(), array() )[ Ticket_Types::POST_TYPE ] as $message ) {
			$this->assertStringContainsString( 'チケットの種類', $message );
		}
	}
	/** 保存箱の削除操作は標準のURL・文言・権限に従う。 */
	public function test_render_save(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$handler = new Ticket_Types();
		$id      = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE ) );
		ob_start();
		$handler->render_save( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( esc_url( get_delete_post_link( $id ) ), $html );
		$this->assertStringContainsString( EMPTY_TRASH_DAYS ? __( 'Move to Trash', 'vk-booking-manager' ) : __( 'Delete permanently', 'vk-booking-manager' ), $html );
		wp_set_current_user( 0 );
		ob_start();
		$handler->render_save( get_post( $id ) );
		$this->assertStringNotContainsString( 'delete-action', ob_get_clean() );
	}
}
