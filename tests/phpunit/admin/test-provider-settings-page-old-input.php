<?php
/**
 * BM 設定で入力エラーが出たときの送信値の再表示（Provider_Settings_Page::sanitize_old_input()・render_page()）のテスト。
 *
 * 再表示用の値に含まれない項目は、再表示画面で送信値ではなく保存済みの値が表示され、
 * 利用者がエラーを直して保存し直すと、その項目の変更が知らされないまま元に戻る
 * （リソースタグ検索・シフト自動登録の月数などで発生していた）。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Admin;

use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Admin\Provider_Settings_Page;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

/**
 * 入力エラー時の送信値の再表示を検証するテストクラス。
 *
 * @group admin
 */
class Provider_Settings_Page_Old_Input_Test extends WP_UnitTestCase {

	/**
	 * 再表示用の値を受け渡す transient のキー（Provider_Settings_Page と同じ値。末尾にユーザー ID を付ける）。
	 */
	private const OLD_INPUT_TRANSIENT_PREFIX = 'vkbm_provider_settings_previous_input_';

	/**
	 * 管理者でログインし、設定画面を描画できる状態にする。
	 */
	protected function setUp(): void {
		parent::setUp();
		$admin_user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_user_id );
		// 描画するタブはクエリ文字列の tab で決まるため、テストごとにクエリ文字列を初期化する。
		$_GET = array();
	}

	/**
	 * 保存済みの設定と再表示用の値を掃除し、他のテストへ影響しないようにする。
	 */
	protected function tearDown(): void {
		delete_option( Settings_Repository::OPTION_KEY );
		delete_transient( self::OLD_INPUT_TRANSIENT_PREFIX . get_current_user_id() );
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * 送信値から再表示用の値を作るとき、保存時と同じルールで値が決まることを検証する。
	 *
	 * あわせて、フォームにある設定項目がすべて再表示用の値に含まれていることを検証する
	 * （項目を追加したときの入れ忘れを検出するため）。
	 */
	public function test_sanitize_old_input(): void {
		$published_page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$draft_page_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		// リソースタグ検索は Pro 版限定のため、無料版では保存時と同じく常に OFF になる。
		$resource_tag_search_when_checked = ! Pro_Upsell::is_free_edition();

		$test_cases = array(
			array(
				'test_condition_name' => '白いカード背景の送信値を復元する',
				'input' => array( 'design_menu_card_background' => 'white' ),
				'expected' => array( 'design_menu_card_background' => 'white' ),
			),
			array(
				'test_condition_name' => '予約ページに公開中の固定ページの ID（文字列）を送信 => 整数で復元する（#1050）',
				'input'               => array( 'reservation_page_id' => (string) $published_page_id ),
				'expected'            => array( 'reservation_page_id' => $published_page_id ),
			),
			array(
				'test_condition_name' => '予約ページに公開中でない固定ページの ID を送信 => 保存時と同じく 0 で復元する（選べるのは公開中のページだけ）',
				'input'               => array( 'reservation_page_id' => (string) $draft_page_id ),
				'expected'            => array( 'reservation_page_id' => 0 ),
			),
			array(
				'test_condition_name' => '予約ページで「その他（URL を入力）」を送信 => ID は 0 で復元する',
				'input'               => array( 'reservation_page_id' => 'other' ),
				'expected'            => array( 'reservation_page_id' => 0 ),
			),
			array(
				'test_condition_name' => '予約ページで「選択してください」（空文字）と残っていた URL を送信 => 保存時と同じく URL も空で復元する（再表示で「その他」にしない）',
				'input'               => array(
					'reservation_page_id'  => '',
					'reservation_page_url' => 'https://example.com/booking/',
				),
				'expected'            => array(
					'reservation_page_id'  => 0,
					'reservation_page_url' => '',
				),
			),
			array(
				'test_condition_name' => '予約ページで「その他（URL を入力）」と URL を送信 => URL を復元する',
				'input'               => array(
					'reservation_page_id'  => 'other',
					'reservation_page_url' => 'https://example.com/booking/',
				),
				'expected'            => array(
					'reservation_page_id'  => 0,
					'reservation_page_url' => 'https://example.com/booking/',
				),
			),
			array(
				'test_condition_name' => 'プライバシーポリシーに公開中の固定ページの ID（文字列）を送信 => 整数で復元する（#1168）',
				'input'               => array( 'provider_privacy_policy_page_id' => (string) $published_page_id ),
				'expected'            => array( 'provider_privacy_policy_page_id' => $published_page_id ),
			),
			array(
				'test_condition_name' => 'プライバシーポリシーに公開中でない固定ページの ID を送信 => 保存時と同じく 0 で復元する（選べるのは公開中のページだけ）',
				'input'               => array( 'provider_privacy_policy_page_id' => (string) $draft_page_id ),
				'expected'            => array( 'provider_privacy_policy_page_id' => 0 ),
			),
			array(
				'test_condition_name' => 'プライバシーポリシーで「選択してください」（空文字）と残っていた URL を送信 => 保存時と同じく URL も空で復元する（再表示で「その他」にしない）',
				'input'               => array(
					'provider_privacy_policy_page_id' => '',
					'provider_privacy_policy_url'     => 'https://example.com/privacy/',
				),
				'expected'            => array(
					'provider_privacy_policy_page_id' => 0,
					'provider_privacy_policy_url'     => '',
				),
			),
			array(
				'test_condition_name' => 'プライバシーポリシーで「その他（URL を入力）」と外部サイトの URL を送信 => URL を復元する',
				'input'               => array(
					'provider_privacy_policy_page_id' => 'other',
					'provider_privacy_policy_url'     => 'https://external.example.com/privacy/',
				),
				'expected'            => array(
					'provider_privacy_policy_page_id' => 0,
					'provider_privacy_policy_url'     => 'https://external.example.com/privacy/',
				),
			),
			array(
				'test_condition_name' => '絞り込み検索 ON でリソースタグ検索 ON・自動登録 2ヶ月先まで => 送信値が復元される（無料版ではリソースタグ検索は OFF）',
				'input'               => array(
					'reservation_show_menu_search' => '1',
					'resource_tag_search_enabled'  => '1',
					'shift_auto_register_months'   => '2',
				),
				'expected'            => array(
					'resource_tag_search_enabled' => $resource_tag_search_when_checked,
					'shift_auto_register_months'  => 2,
				),
			),
			array(
				'test_condition_name' => 'リソースタグ検索のチェックなし・自動登録 無効 => OFF・0 が復元される',
				'input'               => array(
					'reservation_show_menu_search' => '1',
					'shift_auto_register_months'   => '0',
				),
				'expected'            => array(
					'resource_tag_search_enabled' => false,
					'shift_auto_register_months'  => 0,
				),
			),
			array(
				'test_condition_name' => '絞り込み検索 ON で日付で絞り込む ON => 送信値が復元される（無料版・Pro 版とも）',
				'input'               => array(
					'reservation_show_menu_search'    => '1',
					'reservation_date_search_enabled' => '1',
				),
				'expected'            => array(
					'reservation_date_search_enabled' => true,
				),
			),
			array(
				'test_condition_name' => '絞り込み検索 OFF で日付で絞り込む ON を送信 => 保存時と同じく日付で絞り込むは OFF になる',
				'input'               => array(
					'reservation_date_search_enabled' => '1',
				),
				'expected'            => array(
					'reservation_date_search_enabled' => false,
				),
			),
			array(
				'test_condition_name' => '自動登録の上限の 6ヶ月先まで => 6 が復元される',
				'input'               => array(
					'shift_auto_register_months' => '6',
				),
				'expected'            => array(
					'shift_auto_register_months' => 6,
				),
			),
			array(
				'test_condition_name' => '自動登録に選択肢に無い月数（7） => 保存時と同じく 0（無効）になる',
				'input'               => array(
					'shift_auto_register_months' => '7',
				),
				'expected'            => array(
					'shift_auto_register_months' => 0,
				),
			),
			array(
				'test_condition_name' => '自動登録に数値でない値 => 保存時と同じく 0（無効）になる',
				'input'               => array(
					'shift_auto_register_months' => 'abc',
				),
				'expected'            => array(
					'shift_auto_register_months' => 0,
				),
			),
			array(
				'test_condition_name' => '絞り込み検索 OFF でリソースタグ検索 ON を送信 => 保存時と同じくリソースタグ検索は OFF になる',
				'input'               => array(
					'resource_tag_search_enabled' => '1',
				),
				'expected'            => array(
					'resource_tag_search_enabled' => false,
				),
			),
			array(
				'test_condition_name' => '同じく漏れていた項目の上限・既定値 => 保存時と同じ値に丸められる',
				'input'               => array(
					'shift_alert_months'         => '9',
					'design_radius_md'           => '50',
					'provider_slot_step_minutes' => '7',
					'design_primary_color'       => 'red',
					'tax_label_text'             => ' (税込)',
				),
				'expected'            => array(
					'shift_alert_months'         => 4,
					'design_radius_md'           => Settings_Sanitizer::DESIGN_RADIUS_MD_MAX,
					'provider_slot_step_minutes' => 15,
					'design_primary_color'       => '',
					'tax_label_text'             => ' (税込)',
				),
			),
			array(
				'test_condition_name' => '#825 フッターの色に正しい色と不正な値 => 正しい色は復元され、不正な値は保存時と同じく空になる',
				'input'               => array(
					'design_footer_background_color' => '#1e3a8a',
					'design_footer_text_color'       => 'red',
				),
				'expected'            => array(
					'design_footer_background_color' => '#1e3a8a',
					'design_footer_text_color'       => '',
				),
			),
			array(
				'test_condition_name' => '#864 見出しをフッターと同じ色にするがチェックあり => オンが復元される',
				'input'               => array( 'design_menu_heading_use_footer_color' => '1' ),
				'expected'            => array( 'design_menu_heading_use_footer_color' => true ),
			),
			array(
				'test_condition_name' => '#864 見出しをフッターと同じ色にするがチェックなし（hidden の 0） => オフが復元される',
				'input'               => array( 'design_menu_heading_use_footer_color' => '0' ),
				'expected'            => array( 'design_menu_heading_use_footer_color' => false ),
			),
			array(
				'test_condition_name' => '同じく漏れていたチェックボックスがチェックなし => OFF が復元される',
				'input'               => array(),
				'expected'            => array(
					'resource_tag_display_enabled'       => false,
					'provider_allow_staff_overlap_admin' => false,
					'registration_email_verification_enabled' => false,
					'membership_redirect_wp_register'    => false,
					'auth_rate_limit_enabled'            => false,
				),
			),
			array(
				'test_condition_name' => '利用者名の見出しが未送信 => 保存済みの値を表示するため再表示用の値に含めない',
				'input'               => array( 'booking_attendee_name_mode' => 'disabled' ),
				'expected'            => array( 'booking_attendee_name_label' => '(再表示用の値に含まれない)' ),
			),
			array(
				'test_condition_name' => '利用者名の見出しを送信 => 送信値が復元される',
				'input'               => array(
					'booking_attendee_name_mode'  => 'optional',
					'booking_attendee_name_label' => '施術を受ける方のお名前',
				),
				'expected'            => array( 'booking_attendee_name_label' => '施術を受ける方のお名前' ),
			),
			array(
				'test_condition_name' => '利用者名の見出しに空文字を送信 => 空文字が復元される',
				'input'               => array(
					'booking_attendee_name_mode'  => 'optional',
					'booking_attendee_name_label' => '',
				),
				'expected'            => array( 'booking_attendee_name_label' => '' ),
			),
		);

		$page   = $this->create_page();
		$method = new \ReflectionMethod( Provider_Settings_Page::class, 'sanitize_old_input' );
		$method->setAccessible( true );

		foreach ( $test_cases as $case ) {
			$actual = $method->invoke( $page, $case['input'] );

			// 期待値に挙げた項目だけを取り出して比較する。
			$actual_subset = array();
			foreach ( array_keys( $case['expected'] ) as $key ) {
				$actual_subset[ $key ] = array_key_exists( $key, $actual ) ? $actual[ $key ] : '(再表示用の値に含まれない)';
			}
			$this->assertSame( $case['expected'], $actual_subset, $case['test_condition_name'] );
		}

		// フォームに出力される設定項目（vkbm_provider_settings[項目名]）を実際の描画から集める。
		// タブによって描画される項目が異なる（例: 通貨記号・税表記は「表記設定」タブ、ライセンスキーは
		// 「ライセンス」タブのときだけ描画される）ため、render_page() のタブ定義の全タブで描画して合算する。
		// 「連携」タブは保存フォームの外に描画され、設定項目を持たないため対象外。
		// 「ライセンス」タブは無料版では存在せず、既定の「店舗」タブとして描画される。
		$form_keys = array();
		foreach ( array( 'store', 'system', 'notation', 'email', 'registration', 'consent', 'design', 'advanced', 'faq', 'license' ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			$page->render_page();
			$html = (string) ob_get_clean();
			preg_match_all( '/name="vkbm_provider_settings\[([a-z0-9_]+)\]/', $html, $matches );
			$form_keys = array_merge( $form_keys, $matches[1] );
		}
		$_GET = array();
		// ライセンスキー・条件付きの見出しと、メールタブでだけ送る案内の印・組は対象外。
		$form_keys = array_diff( array_unique( $form_keys ), array( 'license_key', 'delete_license_key', 'booking_attendee_name_label', 'email_guidance_items_submitted', 'email_guidance_items' ) );
		$this->assertNotEmpty( $form_keys, '前提: フォームから設定項目を取得できる' );

		// 何も送信されなかった場合でも、フォームの全項目が再表示用の値に含まれていること。
		$old_input_keys = array_keys( $method->invoke( $page, array() ) );
		$this->assertSame(
			array(),
			array_values( array_diff( $form_keys, $old_input_keys ) ),
			'フォームにあるのに再表示用の値に含まれない項目が無い'
		);
	}

	/**
	 * 入力エラー時は、保存済みの値ではなく送信値で設定画面が表示されることを検証する。
	 */
	public function test_render_page(): void {
		// 保存済み: リソースタグ検索 OFF・自動登録 無効。
		update_option(
			Settings_Repository::OPTION_KEY,
			array(
				'reservation_show_menu_search' => true,
				'resource_tag_search_enabled'  => false,
				'shift_auto_register_months'   => 0,
			)
		);

		$test_cases = array(
			array(
				'test_condition_name' => '入力エラーで自動登録 2ヶ月先まで・リソースタグ検索 ON を送信 => 送信値が選択された状態で表示される',
				'input'               => array(
					'reservation_show_menu_search' => '1',
					'resource_tag_search_enabled'  => '1',
					'shift_auto_register_months'   => '2',
				),
				'expected'            => array(
					'shift_auto_register_months'  => '2',
					'resource_tag_search_checked' => true,
				),
			),
			array(
				'test_condition_name' => '入力エラーで自動登録 6ヶ月先まで・リソースタグ検索 OFF を送信 => 送信値が選択された状態で表示される',
				'input'               => array(
					'reservation_show_menu_search' => '1',
					'shift_auto_register_months'   => '6',
				),
				'expected'            => array(
					'shift_auto_register_months'  => '6',
					'resource_tag_search_checked' => false,
				),
			),
			array(
				'test_condition_name' => '入力エラー時の送信値が無い（通常表示） => 保存済みの値で表示される',
				'input'               => null,
				'expected'            => array(
					'shift_auto_register_months'  => '0',
					'resource_tag_search_checked' => false,
				),
			),
		);

		$page   = $this->create_page();
		$method = new \ReflectionMethod( Provider_Settings_Page::class, 'sanitize_old_input' );
		$method->setAccessible( true );

		foreach ( $test_cases as $case ) {
			// 入力エラー時に handle_form_submission() が行うのと同じく、再表示用の値を transient に置く。
			delete_transient( self::OLD_INPUT_TRANSIENT_PREFIX . get_current_user_id() );
			if ( null !== $case['input'] ) {
				set_transient( self::OLD_INPUT_TRANSIENT_PREFIX . get_current_user_id(), $method->invoke( $page, $case['input'] ), 30 );
			}

			ob_start();
			$page->render_page();
			$html = (string) ob_get_clean();

			// JS が URL に依存せず、復元された入力の有無を判定できる属性を確認する。
			$this->assertStringContainsString(
				'data-has-restored-input="' . ( null !== $case['input'] ? '1' : '0' ) . '"',
				$html,
				$case['test_condition_name'] . '（再表示フラグ）'
			);
			$this->assertStringContainsString( 'class="vkbm-provider-settings__form"', $html );

			// 自動登録の月数: セレクトボックスの範囲だけを切り出し、選択状態の option の value を取り出す。
			preg_match( '/name="vkbm_provider_settings\[shift_auto_register_months\]".*?<\/select>/s', $html, $select_match );
			preg_match( '/<option value="([0-9]+)"\s+selected=\'selected\'/', $select_match[0] ?? '', $selected_match );
			$this->assertSame(
				$case['expected']['shift_auto_register_months'],
				$selected_match[1] ?? '(選択なし)',
				$case['test_condition_name'] . '（自動登録の月数）'
			);

			// リソースタグ検索は Pro 版限定のため、無料版ではチェックボックス自体が表示されない。
			if ( Pro_Upsell::is_free_edition() ) {
				continue;
			}
			// リソースタグ検索: チェックボックスに checked が付いているかを調べる。
			$is_resource_tag_search_checked = (bool) preg_match( '/name="vkbm_provider_settings\[resource_tag_search_enabled\]"\s+value="1"\s+checked=\'checked\'/', $html );
			$this->assertSame(
				$case['expected']['resource_tag_search_checked'],
				$is_resource_tag_search_checked,
				$case['test_condition_name'] . '（リソースタグ検索）'
			);
		}
	}

	/** 未保存の設定でも、入力エラー後は案内の送信値を表示する。 */
	public function test_email_guidance_old_input_is_rendered_without_saved_option(): void {
		delete_option( Settings_Repository::OPTION_KEY );
		$page   = $this->create_page();
		$method = new \ReflectionMethod( Provider_Settings_Page::class, 'sanitize_old_input' );
		set_transient(
			self::OLD_INPUT_TRANSIENT_PREFIX . get_current_user_id(),
			$method->invoke(
				$page,
				array(
					'email_guidance_items' => array(
						array(
							'id'      => 'cf_parking',
							'text'    => '駐車場のご案内',
							'targets' => array( 'confirmed_customer' ),
						),
					),
				)
			),
			30
		);
		$_GET['tab'] = 'email';
		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '駐車場のご案内', $html );
		$this->assertStringContainsString( 'cf_parking', $html );
	}

	/**
	 * 実際の依存関係で設定画面を生成する。
	 *
	 * @return Provider_Settings_Page 設定画面。
	 */
	/** 予約終了の文言は入力エラー時に送信値を復元し、未送信なら保存済み値を保つ。 */
	public function test_sanitize_old_input_preserves_menu_loop_ended_label(): void {
		update_option( Settings_Repository::OPTION_KEY, array( 'menu_loop_ended_label' => '保存済み' ) );
		$method = new \ReflectionMethod( Provider_Settings_Page::class, 'sanitize_old_input' );
		$page   = $this->create_page();
		$this->assertSame( '入力中', $method->invoke( $page, array( 'menu_loop_ended_label' => '<b>入力中</b>' ) )['menu_loop_ended_label'] );
		$this->assertSame( '保存済み', $method->invoke( $page, array() )['menu_loop_ended_label'] );
	}

	private function create_page(): Provider_Settings_Page {
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

		return new Provider_Settings_Page( $service );
	}
}
