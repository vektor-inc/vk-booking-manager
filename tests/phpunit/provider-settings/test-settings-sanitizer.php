<?php
/**
 * プロバイダー設定のサニタイズを検証する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\ProviderSettings;

use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

/**
 * プロバイダー設定のサニタイズを検証する。
 *
 * @group provider-settings
 */
class Settings_Sanitizer_Test extends WP_UnitTestCase {
	/** 終了済みプランの予約一覧表示は既定オフで、別タブ保存でも値を維持する。 */
	public function test_reservation_show_ended_menus_preserves_value_when_absent(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();
		$this->assertFalse( $defaults['reservation_show_ended_menus'] );
		$enabled = $sanitizer->sanitize( array( 'reservation_show_ended_menus' => '1' ), $defaults );
		$this->assertTrue( $enabled['reservation_show_ended_menus'] );
		$this->assertTrue( $sanitizer->sanitize( array( 'provider_name' => '別タブ' ), $enabled )['reservation_show_ended_menus'] );
		$this->assertFalse( $sanitizer->sanitize( array( 'reservation_show_ended_menus' => '0' ), $enabled )['reservation_show_ended_menus'] );
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$this->assertTrue( $service->save_settings( array( 'reservation_show_ended_menus' => '1' ) ) );
		$this->assertTrue( $service->save_settings( array( 'provider_name' => '別タブ' ) ) );
		$this->assertTrue( $service->get_settings()['reservation_show_ended_menus'] );
	}

	/** 表記設定はサニタイズし、他タブの送信では保存済み値を保つ。 */
	public function test_menu_loop_ended_label(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();
		$result    = $sanitizer->sanitize( array( 'menu_loop_ended_label' => '<b>受付終了</b>' ), $defaults );
		$this->assertSame( '受付終了', $result['menu_loop_ended_label'] );
		$this->assertSame( '受付終了', $sanitizer->sanitize( array(), $result )['menu_loop_ended_label'] );
	}
	/** 予約一覧の画像比率は許可した5値だけを保存する。 */
	public function test_reservation_menu_list_image_aspect_ratio(): void {
		$defaults = ( new Settings_Repository() )->get_default_settings();
		$this->assertSame( 'content', $defaults['reservation_menu_list_image_aspect_ratio'] );
		$test_cases = array(
			array(
				'test_condition_name' => '未送信は本文の高さ',
				'input'               => array(),
				'expected'            => 'content',
			),
			array(
				'test_condition_name' => '本文の高さを保存',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => 'content' ),
				'expected'            => 'content',
			),
			array(
				'test_condition_name' => '元のサイズを保存',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => 'original' ),
				'expected'            => 'original',
			),
			array(
				'test_condition_name' => '正方形を保存',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => '1-1' ),
				'expected'            => '1-1',
			),
			array(
				'test_condition_name' => '標準を保存',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => '4-3' ),
				'expected'            => '4-3',
			),
			array(
				'test_condition_name' => 'ワイドを保存',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => '16-9' ),
				'expected'            => '16-9',
			),
			array(
				'test_condition_name' => '不正文字列は本文の高さ',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => 'invalid' ),
				'expected'            => 'content',
			),
			array(
				'test_condition_name' => '配列は本文の高さ',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => array( '1-1' ) ),
				'expected'            => 'content',
			),
			array(
				'test_condition_name' => '空文字は本文の高さ',
				'input'               => array( 'reservation_menu_list_image_aspect_ratio' => '' ),
				'expected'            => 'content',
			),
		);
		foreach ( $test_cases as $case ) {
			$result = ( new Settings_Sanitizer() )->sanitize( $case['input'], $defaults );
			$this->assertSame( $case['expected'], $result['reservation_menu_list_image_aspect_ratio'], $case['test_condition_name'] );
		}
	}

	/** カード背景の許可値・不正値・未送信時の初期値を検証する。 */
	public function test_design_menu_card_background(): void {
		$defaults = ( new Settings_Repository() )->get_default_settings();
		$this->assertSame( 'transparent', $defaults['design_menu_card_background'], 'カード背景の初期値は透明' );
		$this->assertSame( array( 'transparent', 'white' ), array_keys( Settings_Sanitizer::get_design_menu_card_background_choices() ), '透明・白を選択できる' );
		$test_cases = array(
			array(
				'test_condition_name' => '透明を指定すると透明',
				'conditions'          => array( 'design_menu_card_background' => 'transparent' ),
				'expected'            => 'transparent',
			),
			array(
				'test_condition_name' => '白を指定すると白',
				'conditions'          => array( 'design_menu_card_background' => 'white' ),
				'expected'            => 'white',
			),
			array(
				'test_condition_name' => '空文字は透明',
				'conditions'          => array( 'design_menu_card_background' => '' ),
				'expected'            => 'transparent',
			),
			array(
				'test_condition_name' => '不正文字列は透明',
				'conditions'          => array( 'design_menu_card_background' => 'invalid' ),
				'expected'            => 'transparent',
			),
			array(
				'test_condition_name' => '配列は透明',
				'conditions'          => array( 'design_menu_card_background' => array( 'white' ) ),
				'expected'            => 'transparent',
			),
			array(
				'test_condition_name' => '数値は透明',
				'conditions'          => array( 'design_menu_card_background' => 1 ),
				'expected'            => 'transparent',
			),
			array(
				'test_condition_name' => '未送信は透明',
				'conditions'          => array(),
				'expected'            => 'transparent',
			),
		);
		foreach ( $test_cases as $case ) {
			$result = ( new Settings_Sanitizer() )->sanitize( $case['conditions'], $defaults );
			$this->assertSame( $case['expected'], $result['design_menu_card_background'], $case['test_condition_name'] );
			$this->assertSame( $case['expected'], Settings_Sanitizer::resolve_menu_card_background( $case['conditions'] ), $case['test_condition_name'] );
		}
	}

	/** 透明・不正値には背景を付けず、白には背景を付ける。 */
	public function test_has_menu_card_surface(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '白は背景あり',
				'conditions'          => array( 'design_menu_card_background' => 'white' ),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '透明は背景なし',
				'conditions'          => array( 'design_menu_card_background' => 'transparent' ),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '不正値は背景なし',
				'conditions'          => array( 'design_menu_card_background' => 'invalid' ),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '未設定は背景なし',
				'conditions'          => array(),
				'expected'            => false,
			),
		);
		foreach ( $test_cases as $case ) {
			$this->assertSame( $case['expected'], Settings_Sanitizer::has_menu_card_surface( $case['conditions'] ), $case['test_condition_name'] );
		}
	}

	/** 名簿設定のチェックを外した送信値を false として保存できる。 */
	public function test_sanitize_attendee_roster_checkboxes_off(): void {
		$defaults = ( new Settings_Repository() )->get_default_settings();
		$input    = array(
			'attendee_roster_enabled'      => '0',
			'attendee_roster_show_self'    => '0',
			'attendee_roster_kana_enabled' => '0',
			'attendee_number_enabled'      => '0',
		);
		$result   = ( new Settings_Sanitizer() )->sanitize( $input, $defaults );
		foreach ( array_keys( $input ) as $key ) {
			$this->assertFalse( $result[ $key ], $key . ' はチェックを外すと false になる' );
		}
	}

	/** 実際の保存経路で、名簿をオフにしても未送信の配下設定を保持する。 */
	public function test_save_settings_preserves_attendee_roster_children_when_disabled(): void {
		$stored                                 = ( new Settings_Repository() )->get_default_settings();
		$stored['attendee_roster_label']        = '登録済み名簿';
		$stored['attendee_roster_show_self']    = true;
		$stored['attendee_roster_kana_enabled'] = true;
		$stored['attendee_roster_kana_label']   = 'ふりがな';
		$stored['attendee_number_enabled']      = true;
		$stored['attendee_number_label']        = '会員番号';
		update_option( Settings_Repository::OPTION_KEY, $stored );
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$this->assertTrue( $service->save_settings( array( 'attendee_roster_enabled' => '0' ) ) );
		$result = $service->get_settings();

		$this->assertFalse( $result['attendee_roster_enabled'], '名簿機能自体はオフにできる' );
		foreach ( array( 'attendee_roster_label', 'attendee_roster_show_self', 'attendee_roster_kana_enabled', 'attendee_roster_kana_label', 'attendee_number_enabled', 'attendee_number_label' ) as $key ) {
			$this->assertSame( $stored[ $key ], $result[ $key ], $key . ' は未送信なら保存済み値を保持する' );
		}
	}

	/** 利用者名設定のモードと見出しを正規化する。 */
	public function test_sanitize_booking_attendee_name_settings(): void {
		$defaults  = ( new Settings_Repository() )->get_default_settings();
		$sanitizer = new Settings_Sanitizer();

		$valid = $sanitizer->sanitize(
			array(
				'booking_attendee_name_mode'  => 'required',
				'booking_attendee_name_label' => '<b>ペットのお名前</b>',
			),
			$defaults
		);
		$this->assertSame( 'required', $valid['booking_attendee_name_mode'] );
		$this->assertSame( 'ペットのお名前', $valid['booking_attendee_name_label'] );

		$stored                                = $defaults;
		$stored['booking_attendee_name_mode']  = 'optional';
		$stored['booking_attendee_name_label'] = '保存済みの見出し';
		$missing                               = $sanitizer->sanitize( array(), $stored );
		$this->assertSame( 'optional', $missing['booking_attendee_name_mode'] );
		$this->assertSame( '保存済みの見出し', $missing['booking_attendee_name_label'] );

		$long_label = str_repeat( '名', Settings_Sanitizer::BOOKING_ATTENDEE_NAME_LABEL_MAX_LENGTH + 1 );
		$limited    = $sanitizer->sanitize( array( 'booking_attendee_name_label' => $long_label ), $defaults );
		$this->assertSame( Settings_Sanitizer::BOOKING_ATTENDEE_NAME_LABEL_MAX_LENGTH, mb_strlen( $limited['booking_attendee_name_label'] ) );

		$invalid = $sanitizer->sanitize( array( 'booking_attendee_name_mode' => 'invalid' ), $defaults );
		$this->assertSame( 'disabled', $invalid['booking_attendee_name_mode'] );
	}

	/**
	 * 無料版では自動匿名化の保存値を 0 に固定する。
	 */
	public function test_sanitize_forces_booking_auto_anonymize_months_to_zero_in_free_edition(): void {
		if ( ! Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '無料版成果物で検証する。' );
		}

		$defaults = ( new Settings_Repository() )->get_default_settings();
		$result   = ( new Settings_Sanitizer() )->sanitize( array( 'booking_auto_anonymize_months' => 12 ), $defaults );

		$this->assertSame( 0, $result['booking_auto_anonymize_months'] );
	}

	/** 基本設定の値を正規化する。 */
	public function test_sanitize_normalizes_values(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$raw = array(
			'provider_name'                  => '  Foo <script>alert(1)</script> ',
			'provider_address'               => " 東京都新宿区1-2-3 サンプルビル<script>\n別館",
			'provider_phone'                 => '03-1234-5678<script>',
			'provider_business_hours'        => "10:00-19:00\n<script>alert(1)</script>",
			'provider_website_url'           => 'https://example.com/<script>',
			'provider_email'                 => 'info+alias@example.com ',
			'provider_logo_id'               => '42foo',
			'provider_regular_holidays'      => array(
				array(
					'frequency' => 'nth-2',
					'weekday'   => 'tue',
				),
				array(
					'frequency' => 'invalid',
					'weekday'   => 'fri',
				),
				array(
					'frequency' => 'weekly',
					'weekday'   => 'sun',
				),
			),
			'provider_business_hours_basic'  => array(
				array(
					'start_hour'   => '09',
					'start_minute' => '00',
					'end_hour'     => '12',
					'end_minute'   => '00',
				),
				array(
					'start_hour'   => '13',
					'start_minute' => '00',
					'end_hour'     => '18',
					'end_minute'   => '00',
				),
			),
			'provider_business_hours_weekly' => array(
				'mon' => array(
					'use_custom' => '',
				),
				'sun' => array(
					'use_custom' => '1',
					'time_slots' => array(
						array(
							'start_hour'   => '11',
							'start_minute' => '00',
							'end_hour'     => '16',
							'end_minute'   => '00',
						),
					),
				),
				'wed' => array(
					'use_custom' => '1',
					'time_slots' => array(
						array(
							'start_hour'   => '10',
							'start_minute' => '00',
							'end_hour'     => '12',
							'end_minute'   => '30',
						),
						array(
							'start_hour'   => '14',
							'start_minute' => '00',
							'end_hour'     => '19',
							'end_minute'   => '00',
						),
					),
				),
			),
		);

		$result = $sanitizer->sanitize( $raw, $defaults );

		$this->assertSame( sanitize_text_field( $raw['provider_name'] ), $result['provider_name'] );
		$this->assertSame(
			sanitize_textarea_field( $raw['provider_address'] ),
			$result['provider_address']
		);
		$this->assertSame( sanitize_text_field( $raw['provider_phone'] ), $result['provider_phone'] );
		$this->assertSame(
			sanitize_textarea_field( $raw['provider_business_hours'] ),
			$result['provider_business_hours']
		);
		$this->assertSame( esc_url_raw( $raw['provider_website_url'] ), $result['provider_website_url'] );
		$this->assertSame( sanitize_email( $raw['provider_email'] ), $result['provider_email'] );
		$this->assertSame( 42, $result['provider_logo_id'] );
		$this->assertSame(
			array(
				array(
					'frequency' => 'nth-2',
					'weekday'   => 'tue',
				),
				array(
					'frequency' => 'weekly',
					'weekday'   => 'sun',
				),
			),
			$result['provider_regular_holidays']
		);
		$this->assertSame(
			array(
				array(
					'start' => '09:00',
					'end'   => '12:00',
				),
				array(
					'start' => '13:00',
					'end'   => '18:00',
				),
			),
			$result['provider_business_hours_basic']
		);
		$this->assertSame(
			array(
				'use_custom' => false,
				'time_slots' => array(),
			),
			$result['provider_business_hours_weekly']['mon']
		);
		$this->assertSame(
			array(
				'use_custom' => false,
				'time_slots' => array(),
			),
			$result['provider_business_hours_weekly']['sun']
		);
		$this->assertSame(
			array(
				'use_custom' => true,
				'time_slots' => array(
					array(
						'start' => '10:00',
						'end'   => '12:30',
					),
					array(
						'start' => '14:00',
						'end'   => '19:00',
					),
				),
			),
			$result['provider_business_hours_weekly']['wed']
		);
		$this->assertSame( array(), $sanitizer->get_errors() );
	}

	/** 未送信の値へ既定値を適用する。 */
	public function test_sanitize_handles_missing_values_with_defaults(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => 'empty_payload_uses_expected_fallbacks',
				'conditions'          => array(
					'options' => array(),
				),
				'expected'            => array(
					'provider_email'                  => (string) get_option( 'admin_email' ),
					'reservation_show_menu_list'      => false,
					'registration_email_verification_enabled' => false,
					'membership_redirect_wp_register' => false,
					'auth_rate_limit_enabled'         => false,
					'design_primary_color'            => $defaults['design_primary_color'],
					'design_menu_card_catch_color'    => $defaults['design_menu_card_catch_color'],
					'design_reservation_button_color' => $defaults['design_reservation_button_color'],
					'design_menu_card_price_color'    => '',
					'design_header_logo_width'        => '',
					'design_menu_search_style'        => 'plain',
					'design_radius_md'                => $defaults['design_radius_md'],
				),
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( array(), $defaults );

			foreach ( $case['expected'] as $key => $value ) {
				$this->assertSame( $value, $result[ $key ], $case['test_condition_name'] );
			}
		}
	}

	/**
	 * 送信元メールアドレスは空欄と単一の有効値だけを受け付けることを検証する。
	 */
	public function test_sanitize_mail_from_email(): void {
		$defaults = ( new Settings_Repository() )->get_default_settings();
		$cases    = array(
			array(
				'input'     => '',
				'expected'  => '',
				'has_error' => false,
			),
			array(
				'input'     => 'sender@example.com',
				'expected'  => 'sender@example.com',
				'has_error' => false,
			),
			array(
				'input'     => '  sender@example.com  ',
				'expected'  => 'sender@example.com',
				'has_error' => false,
			),
			array(
				'input'     => 'invalid',
				'expected'  => '',
				'has_error' => true,
			),
			array(
				'input'     => "sender@example.com\nBcc:bad@example.com",
				'expected'  => '',
				'has_error' => true,
			),
			array(
				'input'     => array( 'sender@example.com' ),
				'expected'  => '',
				'has_error' => true,
			),
		);

		foreach ( $cases as $case ) {
			$sanitizer = new Settings_Sanitizer();
			$result    = $sanitizer->sanitize( array( 'mail_from_email' => $case['input'] ), $defaults );
			$this->assertSame( $case['expected'], $result['mail_from_email'] );
			$this->assertSame( $case['has_error'], ! empty( $sanitizer->get_errors() ) );
		}
	}

	/**
	 * design_menu_card_catch_color（サービスメニューのカードのキャッチコピーの文字色）が
	 * 16 進数カラーのみ保存され、不正値・空は空文字になることを検証する。
	 */
	public function test_sanitize_design_menu_card_catch_color(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => '正しい 16 進数カラーはそのまま保持される',
				'input'               => '#112233',
				'expected'            => '#112233',
			),
			array(
				'test_condition_name' => '不正な値は空文字になる',
				'input'               => 'red',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '空文字は未指定として空文字のまま保持される',
				'input'               => '',
				'expected'            => '',
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( array( 'design_menu_card_catch_color' => $case['input'] ), $defaults );
			$this->assertSame( $case['expected'], $result['design_menu_card_catch_color'], $case['test_condition_name'] );
		}
	}

	/**
	 * design_menu_card_price_color（サービスメニューカードの料金の色）が
	 * 16 進数カラーのみ保存され、不正値・空は空文字になることを検証する。
	 */
	public function test_sanitize_design_menu_card_price_color(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => '正しい 16 進数カラーはそのまま保持される',
				'input'               => '#aa3300',
				'expected'            => '#aa3300',
			),
			array(
				'test_condition_name' => '3 桁の 16 進数カラーもそのまま保持される',
				'input'               => '#a30',
				'expected'            => '#a30',
			),
			array(
				'test_condition_name' => '不正な値は空文字になる',
				'input'               => 'red',
				'expected'            => '',
			),
			array(
				'test_condition_name' => 'CSS を閉じて別の規則を埋め込む値は空文字になる',
				'input'               => '#fff;}body{display:none}',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '空文字は未指定として空文字のまま保持される',
				'input'               => '',
				'expected'            => '',
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( array( 'design_menu_card_price_color' => $case['input'] ), $defaults );
			$this->assertSame( $case['expected'], $result['design_menu_card_price_color'], $case['test_condition_name'] );
		}
	}

	/**
	 * design_header_logo_width（ヘッダーのロゴ画像の横幅）が、正の整数のみ保存され、
	 * 未入力・0・数値でない値は空文字（指定なし）、上限超過は上限に丸められることを検証する。
	 */
	public function test_sanitize_design_header_logo_width(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => '正の整数はそのまま保存される',
				'input'               => '180',
				'expected'            => 180,
			),
			array(
				'test_condition_name' => '数値文字列の小数は整数に丸められる',
				'input'               => '120.8',
				'expected'            => 120,
			),
			array(
				'test_condition_name' => '空文字は指定なしとして空文字になる',
				'input'               => '',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '0 は指定なしとして空文字になる',
				'input'               => '0',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '負の値は指定なしとして空文字になる',
				'input'               => '-50',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '数値でない値は指定なしとして空文字になる',
				'input'               => 'abc',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '上限ちょうどはそのまま保存される',
				'input'               => (string) Settings_Sanitizer::DESIGN_HEADER_LOGO_WIDTH_MAX,
				'expected'            => Settings_Sanitizer::DESIGN_HEADER_LOGO_WIDTH_MAX,
			),
			array(
				'test_condition_name' => '上限を超える値は上限に丸められる',
				'input'               => '99999',
				'expected'            => Settings_Sanitizer::DESIGN_HEADER_LOGO_WIDTH_MAX,
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( array( 'design_header_logo_width' => $case['input'] ), $defaults );
			$this->assertSame( $case['expected'], $result['design_header_logo_width'], $case['test_condition_name'] );
		}
	}

	/**
	 * design_menu_search_style（絞り込み検索のデザイン）が、選択肢（plain / framed）の値だけを受け付け、
	 * 未送信・空文字・選択肢外・文字列以外は plain になることを検証する。
	 */
	public function test_sanitize_design_menu_search_style(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => 'framed はそのまま保存される',
				'input'               => array( 'design_menu_search_style' => 'framed' ),
				'expected'            => 'framed',
			),
			array(
				'test_condition_name' => 'plain はそのまま保存される',
				'input'               => array( 'design_menu_search_style' => 'plain' ),
				'expected'            => 'plain',
			),
			array(
				'test_condition_name' => '未送信は plain になる',
				'input'               => array(),
				'expected'            => 'plain',
			),
			array(
				'test_condition_name' => '空文字は plain になる',
				'input'               => array( 'design_menu_search_style' => '' ),
				'expected'            => 'plain',
			),
			array(
				'test_condition_name' => '選択肢外の値は plain になる',
				'input'               => array( 'design_menu_search_style' => 'unknown' ),
				'expected'            => 'plain',
			),
			array(
				'test_condition_name' => '文字列以外（配列）は plain になる',
				'input'               => array( 'design_menu_search_style' => array( 'framed' ) ),
				'expected'            => 'plain',
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );
			$this->assertSame( $case['expected'], $result['design_menu_search_style'], $case['test_condition_name'] );
		}
	}

	/**
	 * 選択肢の定義が、初期値（plain）と枠で囲う（framed）を含み、初期値が選択肢に入っていることを検証する。
	 */
	public function test_design_menu_search_style_choices(): void {
		$choices = Settings_Sanitizer::get_design_menu_search_style_choices();

		$this->assertArrayHasKey( 'plain', $choices );
		$this->assertArrayHasKey( 'framed', $choices );
		$this->assertArrayHasKey( Settings_Sanitizer::DESIGN_MENU_SEARCH_STYLE_DEFAULT, $choices );
	}

	/**
	 * design_radius_md（角丸の基本サイズ）が Settings_Sanitizer::DESIGN_RADIUS_MD_MAX を
	 * 上限にクランプされることを検証する。
	 *
	 * 上限を超える値を保存できると、時間枠カード（.vkbm-slot-list__item）のような
	 * 内側余白の小さい要素で角丸が内容領域へ食い込み、四隅が破綻して見える
	 * （差し戻し #420 の植草指摘）。
	 */
	public function test_sanitize_clamps_design_radius_md_to_maximum(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => '上限値ちょうどの場合はそのまま保持される',
				'input'               => Settings_Sanitizer::DESIGN_RADIUS_MD_MAX,
				'expected'            => Settings_Sanitizer::DESIGN_RADIUS_MD_MAX,
			),
			array(
				'test_condition_name' => '上限値を超える場合は上限値にクランプされる',
				'input'               => Settings_Sanitizer::DESIGN_RADIUS_MD_MAX + 100,
				'expected'            => Settings_Sanitizer::DESIGN_RADIUS_MD_MAX,
			),
			array(
				'test_condition_name' => '0 の場合は下限クランプ（既存仕様）によりそのまま 0 になる',
				'input'               => 0,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '空文字の場合は未指定として空文字のまま保持される（既存仕様）',
				'input'               => '',
				'expected'            => '',
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( array( 'design_radius_md' => $case['input'] ), $defaults );
			$this->assertSame( $case['expected'], $result['design_radius_md'], $case['test_condition_name'] );
		}
	}

	/** 不正なメールアドレスを破棄する。 */
	public function test_sanitize_discards_invalid_email(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$result = $sanitizer->sanitize(
			array(
				'provider_email' => 'invalid-email',
			),
			$defaults
		);

		$this->assertSame( (string) get_option( 'admin_email' ), $result['provider_email'] );
	}

	/** 不正な営業時間のエラーを記録する。 */
	public function test_sanitize_records_errors_for_invalid_business_hours(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$result = $sanitizer->sanitize(
			array(
				'provider_business_hours_weekly' => array(
					'mon' => array(
						'use_custom' => '1',
						'time_slots' => array(
							array(
								'start_hour'   => '09',
								'start_minute' => '15', // invalid minute.
								'end_hour'     => '08',
								'end_minute'   => '50',
							),
						),
					),
				),
			),
			$defaults
		);

		$errors = $sanitizer->get_errors();

		$this->assertNotEmpty( $errors );
		$this->assertTrue( $result['provider_business_hours_weekly']['mon']['use_custom'] );
		$this->assertSame( array(), $result['provider_business_hours_weekly']['mon']['time_slots'] );
	}

	/**
	 * closed_day_label がサニタイズされて保存されることを確認するテスト。
	 */
	public function test_sanitize_closed_day_label(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		// デフォルト値が空文字であることを確認する。
		$this->assertSame( '', $defaults['closed_day_label'] );

		// カスタムラベルが正しくサニタイズされることを確認する。
		$result = $sanitizer->sanitize(
			array( 'closed_day_label' => '  定休日 <script>alert(1)</script> ' ),
			$defaults
		);
		$this->assertSame( sanitize_text_field( '  定休日 <script>alert(1)</script> ' ), $result['closed_day_label'] );

		// 空文字のまま保存できることを確認する。
		$result_empty = $sanitizer->sanitize(
			array( 'closed_day_label' => '' ),
			$defaults
		);
		$this->assertSame( '', $result_empty['closed_day_label'] );

		// 未送信の場合はデフォルト値（空文字）になることを確認する。
		$result_missing = $sanitizer->sanitize(
			array(),
			$defaults
		);
		$this->assertSame( '', $result_missing['closed_day_label'] );
	}

	/**
	 * staff_enabled の有効・無効がサニタイズで正しく処理されることを確認するテスト。
	 */
	public function test_sanitize_staff_enabled(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		// デフォルト設定で staff_enabled が true であることを確認する。
		$this->assertTrue( $defaults['staff_enabled'] );

		// staff_enabled を有効（truthy）で送信した場合。
		// 無料版では指名機能が常に無効のため、送信値に関わらず false へ強制される。
		// Pro 版では送信値どおり true が保存される。
		$result_enabled = $sanitizer->sanitize(
			array( 'staff_enabled' => '1' ),
			$defaults
		);
		if ( Pro_Upsell::is_free_edition() ) {
			$this->assertFalse( $result_enabled['staff_enabled'], '無料版では staff_enabled が強制的に無効になること' );
		} else {
			$this->assertTrue( $result_enabled['staff_enabled'], 'Pro 版では送信値どおり有効が保存されること' );
		}

		// staff_enabled を無効（空文字）で送信した場合。
		$result_disabled = $sanitizer->sanitize(
			array( 'staff_enabled' => '' ),
			$defaults
		);
		$this->assertFalse( $result_disabled['staff_enabled'] );

		// staff_enabled が送信されない場合（チェックボックス未チェック相当）。
		$result_missing = $sanitizer->sanitize(
			array(),
			$defaults
		);
		$this->assertFalse( $result_missing['staff_enabled'] );
	}

	/**
	 * slot_capacity_enabled のサニタイズと後方互換フォールバックを検証するテスト（issue #281 / 呼称統一 #326）。
	 *
	 * 後方互換の核心：フォーム未送信時に false で焼き付けず、既定（true）を維持する事。
	 * staff_enabled と異なり、未送信時に無効化してはならない（既存サイトの挙動を変えないため）。
	 * 呼称統一（#326）でキー名を multiple_guests_enabled → slot_capacity_enabled に改名したため、
	 * 新キーでの送信・旧キー送信のフォールバック・未送信時の既定維持の3系統を検証する。
	 */
	public function test_sanitize_slot_capacity_enabled(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		// デフォルト設定で slot_capacity_enabled が true（有効）であることを確認する。
		$this->assertTrue( $defaults['slot_capacity_enabled'], '既定値は有効であること（未保存サイト相当）' );

		$is_free = Pro_Upsell::is_free_edition();

		// 条件と期待値の配列。無料版では常に false へ強制される。
		$test_cases = array(
			array(
				'test_condition_name' => '新キー 有効（"1"）を送信 → Pro:true / Free:false',
				'input'               => array( 'slot_capacity_enabled' => '1' ),
				'expected_pro'        => true,
			),
			array(
				'test_condition_name' => '新キー 無効（"0"）を送信 → 明示OFFで false',
				'input'               => array( 'slot_capacity_enabled' => '0' ),
				'expected_pro'        => false,
			),
			array(
				'test_condition_name' => '新キー 無効（空文字）を送信 → false',
				'input'               => array( 'slot_capacity_enabled' => '' ),
				'expected_pro'        => false,
			),
			array(
				// 旧キー送信のフォールバック（未リリース段階の開発DB互換）。
				'test_condition_name' => '旧キーのみ 無効（"0"）を送信 → false（旧キーへフォールバック）',
				'input'               => array( 'multiple_guests_enabled' => '0' ),
				'expected_pro'        => false,
			),
			array(
				'test_condition_name' => '旧キーのみ 有効（"1"）を送信 → true（旧キーへフォールバック）',
				'input'               => array( 'multiple_guests_enabled' => '1' ),
				'expected_pro'        => true,
			),
			array(
				// 後方互換の核心ケース：未送信時に false で焼き付けないこと。
				'test_condition_name' => 'キー未送信（指名ON時の disabled select 相当） → 既定の true を維持（後方互換）',
				'input'               => array(),
				'expected_pro'        => true,
			),
		);

		foreach ( $test_cases as $case ) {
			$result   = $sanitizer->sanitize( $case['input'], $defaults );
			$expected = $is_free ? false : $case['expected_pro'];
			$this->assertSame(
				$expected,
				$result['slot_capacity_enabled'],
				$case['test_condition_name']
			);
			// 旧キーは新キーへ集約され、保存データには残らない事を確認する。
			$this->assertArrayNotHasKey(
				'multiple_guests_enabled',
				$result,
				'旧キー multiple_guests_enabled は保存データから除去されること: ' . $case['test_condition_name']
			);
		}
	}

	/**
	 * 指名機能を無効にして保存する際に、ラベルの保存値が維持されることを確認するテスト。
	 * Issue #174: 指名機能を無効にすると「指名なしラベル」「指名料ラベル」がリセットされる不具合の修正検証。
	 */
	public function test_sanitize_nomination_labels_preserved_when_disabled(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => '指名無効時にラベルが hidden フィールドで送信された場合 => カスタムラベルが保持される',
				'conditions'          => array(
					'input' => array(
						'staff_enabled'        => '',
						'no_nomination_label'  => '指名なし',
						'nomination_fee_label' => '指名料',
					),
				),
				'expected'            => array(
					'no_nomination_label'  => '指名なし',
					'nomination_fee_label' => '指名料',
					'staff_enabled'        => false,
				),
			),
			array(
				'test_condition_name' => '指名有効時にラベルがテキストフィールドで送信された場合 => カスタムラベルが保持される',
				'conditions'          => array(
					'input' => array(
						'staff_enabled'        => '1',
						'no_nomination_label'  => 'お任せ',
						'nomination_fee_label' => '指名手数料',
					),
				),
				'expected'            => array(
					'no_nomination_label'  => 'お任せ',
					'nomination_fee_label' => '指名手数料',
					// 無料版では指名機能が常に無効へ強制されるため false、Pro 版は送信値どおり true。
					'staff_enabled'        => ! Pro_Upsell::is_free_edition(),
				),
			),
			array(
				'test_condition_name' => '指名無効時にラベルが送信されない場合 => デフォルト値になる（フォールバック）',
				'conditions'          => array(
					'input' => array(
						'staff_enabled' => '',
					),
				),
				'expected'            => array(
					'no_nomination_label'  => $defaults['no_nomination_label'],
					'nomination_fee_label' => $defaults['nomination_fee_label'],
					'staff_enabled'        => false,
				),
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['conditions']['input'], $defaults );

			foreach ( $case['expected'] as $key => $value ) {
				$this->assertSame( $value, $result[ $key ], $case['test_condition_name'] . " (key: {$key})" );
			}
		}
	}

	/**
	 * #427: 「予約ページの表示要素」の「絞り込み検索」「サービスメニュー一覧」は、それぞれ
	 * 独立したチェックボックスとして送信値どおりに保存されることを検証する
	 * （どちらか一方が未送信でも、もう一方の値に引きずられて変わらないこと）。
	 */
	public function test_sanitize_reservation_show_menu_search_and_list_are_independent(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$test_cases = array(
			array(
				'test_condition_name' => '両方チェックなし（未送信）=> 両方 false',
				'input'               => array(),
				'expected'            => array(
					'reservation_show_menu_search' => false,
					'reservation_show_menu_list'   => false,
				),
			),
			array(
				'test_condition_name' => '絞り込み検索のみチェック => search=true / list=false',
				'input'               => array(
					'reservation_show_menu_search' => '1',
				),
				'expected'            => array(
					'reservation_show_menu_search' => true,
					'reservation_show_menu_list'   => false,
				),
			),
			array(
				'test_condition_name' => 'サービスメニュー一覧のみチェック => search=false / list=true',
				'input'               => array(
					'reservation_show_menu_list' => '1',
				),
				'expected'            => array(
					'reservation_show_menu_search' => false,
					'reservation_show_menu_list'   => true,
				),
			),
			array(
				'test_condition_name' => '両方チェック => 両方 true',
				'input'               => array(
					'reservation_show_menu_search' => '1',
					'reservation_show_menu_list'   => '1',
				),
				'expected'            => array(
					'reservation_show_menu_search' => true,
					'reservation_show_menu_list'   => true,
				),
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );

			foreach ( $case['expected'] as $key => $value ) {
				$this->assertSame( $value, $result[ $key ], $case['test_condition_name'] . " (key: {$key})" );
			}
		}
	}

	/**
	 * #633: 「予約ページの表示要素」の「フッター」は、既定値が OFF で、
	 * 送信値どおりに保存される（未送信なら OFF）ことを検証する。
	 */
	public function test_sanitize_reservation_show_footer(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		// 既定値は非表示（更新しただけで既存サイトの予約ページへ突然フッターが出ないようにする）。
		$this->assertFalse( $defaults['reservation_show_footer'] );

		$test_cases = array(
			array(
				'test_condition_name' => '未送信 => false',
				'input'               => array(),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'チェックあり（1）=> true',
				'input'               => array( 'reservation_show_footer' => '1' ),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '他の表示要素だけチェック => フッターは false',
				'input'               => array( 'reservation_show_provider_name' => '1' ),
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );

			$this->assertSame( $case['expected'], $result['reservation_show_footer'], $case['test_condition_name'] );
		}
	}

	/**
	 * #825: フッターの背景色・文字色は、既定値が空文字で、16 進数カラーだけが保存され、
	 * 不正な値は空文字になることを検証する。
	 */
	public function test_sanitize_design_footer_colors(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		// 既定値は空（指定なし。既存サイトのフッターの見た目を変えない）。
		$this->assertSame( '', $defaults['design_footer_background_color'] );
		$this->assertSame( '', $defaults['design_footer_text_color'] );

		$test_cases = array(
			array(
				'test_condition_name' => '正しい 6 桁の色 => そのまま保存される',
				'input'               => array(
					'design_footer_background_color' => '#1e3a8a',
					'design_footer_text_color'       => '#ffffff',
				),
				'expected'            => array(
					'design_footer_background_color' => '#1e3a8a',
					'design_footer_text_color'       => '#ffffff',
				),
			),
			array(
				'test_condition_name' => '3 桁の色 => そのまま保存される',
				'input'               => array(
					'design_footer_background_color' => '#abc',
					'design_footer_text_color'       => '#FFF',
				),
				'expected'            => array(
					'design_footer_background_color' => '#abc',
					'design_footer_text_color'       => '#FFF',
				),
			),
			array(
				'test_condition_name' => '# の無い値・CSS を埋め込む値 => 空文字になる',
				'input'               => array(
					'design_footer_background_color' => '1e3a8a',
					'design_footer_text_color'       => '#fff;}body{display:none}',
				),
				'expected'            => array(
					'design_footer_background_color' => '',
					'design_footer_text_color'       => '',
				),
			),
			array(
				'test_condition_name' => '空文字 => 未指定として空文字のまま',
				'input'               => array(
					'design_footer_background_color' => '',
					'design_footer_text_color'       => '',
				),
				'expected'            => array(
					'design_footer_background_color' => '',
					'design_footer_text_color'       => '',
				),
			),
			array(
				'test_condition_name' => '未送信 => 既定値（空文字）のまま',
				'input'               => array(),
				'expected'            => array(
					'design_footer_background_color' => '',
					'design_footer_text_color'       => '',
				),
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );

			$actual = array(
				'design_footer_background_color' => $result['design_footer_background_color'],
				'design_footer_text_color'       => $result['design_footer_text_color'],
			);
			$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
		}
	}

	/**
	 * #864: 「見出しをフッターと同じ色にする」は既定がオフで、フォームの hidden（'0'）とチェックボックス（'1'）の
	 * 送信値を真偽値で保存することを検証する。
	 */
	public function test_sanitize_design_menu_heading_use_footer_color(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		// 既定値はオフ（既存サイトの見出しの見た目を変えない）。
		$this->assertFalse( $defaults['design_menu_heading_use_footer_color'] );

		$test_cases = array(
			array(
				'test_condition_name' => 'チェックあり（\'1\'） => オン',
				'input'               => array( 'design_menu_heading_use_footer_color' => '1' ),
				'expected'            => true,
			),
			array(
				'test_condition_name' => 'チェックなし（hidden の \'0\'） => オフ',
				'input'               => array( 'design_menu_heading_use_footer_color' => '0' ),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '未送信 => 既定値（オフ）',
				'input'               => array(),
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );

			$this->assertSame( $case['expected'], $result['design_menu_heading_use_footer_color'], $case['test_condition_name'] );
		}
	}

	/**
	 * #431: 「リソースタグ検索」（resource_tag_search_enabled）は「絞り込み検索」
	 * （reservation_show_menu_search）の子項目のため、親がOFFなら送信値に関わらず
	 * 強制的にOFFになることを検証する。また、リソースタグ機能自体が Pro 版限定のため、
	 * 無料版では親がONでも常に false へ強制されることを確認する。
	 */
	public function test_sanitize_resource_tag_search_enabled_requires_parent_checkbox(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();
		$is_free   = Pro_Upsell::is_free_edition();

		$test_cases = array(
			array(
				'test_condition_name' => '親（絞り込み検索）ON・子（リソースタグ検索）ON送信 => Pro版はON、無料版は強制OFF',
				'input'               => array(
					'reservation_show_menu_search' => '1',
					'resource_tag_search_enabled'  => '1',
				),
				'expected_pro'        => true,
			),
			array(
				'test_condition_name' => '親（絞り込み検索）OFF・子（リソースタグ検索）ON送信 => 親がOFFのため強制OFF（正常系）',
				'input'               => array(
					'reservation_show_menu_search' => '',
					'resource_tag_search_enabled'  => '1',
				),
				'expected_pro'        => false,
			),
			array(
				'test_condition_name' => '親・子ともに未送信（両方未チェック相当） => OFF（境界値）',
				'input'               => array(),
				'expected_pro'        => false,
			),
			array(
				'test_condition_name' => '親ON・子未送信（子だけ未チェック） => OFF（正常系）',
				'input'               => array(
					'reservation_show_menu_search' => '1',
				),
				'expected_pro'        => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$result   = $sanitizer->sanitize( $case['input'], $defaults );
			$expected = $is_free ? false : $case['expected_pro'];
			$this->assertSame( $expected, $result['resource_tag_search_enabled'], $case['test_condition_name'] );
		}
	}

	/**
	 * 「日付で絞り込む」（reservation_date_search_enabled）は「絞り込み検索」
	 * （reservation_show_menu_search）の子項目のため、親がOFFなら送信値に関わらず
	 * 強制的にOFFになることを検証する。無料版・Pro 版のどちらでも同じ結果になる。
	 */
	public function test_sanitize_reservation_date_search_enabled_requires_parent_checkbox(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$this->assertFalse( $defaults['reservation_date_search_enabled'], '既定値は OFF。' );

		$test_cases = array(
			array(
				'test_condition_name' => '親（絞り込み検索）ON・子（日付で絞り込む）ON送信 => ON',
				'input'               => array(
					'reservation_show_menu_search'    => '1',
					'reservation_date_search_enabled' => '1',
				),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '親（絞り込み検索）OFF・子（日付で絞り込む）ON送信 => 親がOFFのため強制OFF',
				'input'               => array(
					'reservation_show_menu_search'    => '',
					'reservation_date_search_enabled' => '1',
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '親・子ともに未送信 => OFF（境界値）',
				'input'               => array(),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '親ON・子未送信（子だけ未チェック） => OFF',
				'input'               => array(
					'reservation_show_menu_search' => '1',
				),
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );
			$this->assertSame( $case['expected'], $result['reservation_date_search_enabled'], $case['test_condition_name'] );
		}
	}
	/**
	 * 予約ページの固定ページ ID と URL の組み合わせが、保存時に正しく整えられることを検証する（issue #1050）。
	 */
	public function test_sanitize_reservation_page_id(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$published_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$trash_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
			)
		);
		$deleted_id   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_delete_post( $deleted_id, true );
		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );

		$test_cases = array(
			array(
				'test_condition_name' => '公開中の固定ページの ID（文字列） => 整数の ID。URL はそのまま残す',
				'input'               => array(
					'reservation_page_id'  => (string) $published_id,
					'reservation_page_url' => 'https://example.com/booking/',
				),
				'expected_id'         => $published_id,
				'expected_url'        => 'https://example.com/booking/',
			),
			array(
				'test_condition_name' => 'ゴミ箱の固定ページの ID => そのまま（ゴミ箱から戻して公開し直せば、同じ選択のまま使える）',
				'input'               => array( 'reservation_page_id' => $trash_id ),
				'expected_id'         => $trash_id,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => '完全に削除された ID => 0',
				'input'               => array( 'reservation_page_id' => $deleted_id ),
				'expected_id'         => 0,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => '固定ページ以外（投稿）の ID => 0',
				'input'               => array( 'reservation_page_id' => $post_id ),
				'expected_id'         => 0,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => '「その他（URL を入力）」（other）と URL => ID は 0、URL を保存',
				'input'               => array(
					'reservation_page_id'  => 'other',
					'reservation_page_url' => 'https://example.com/booking/',
				),
				'expected_id'         => 0,
				'expected_url'        => 'https://example.com/booking/',
			),
			array(
				'test_condition_name' => '「選択してください」（空文字）と残っていた URL => ID は 0、URL も空にする（未設定に戻す）',
				'input'               => array(
					'reservation_page_id'  => '',
					'reservation_page_url' => 'https://example.com/booking/',
				),
				'expected_id'         => 0,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => 'ID に 0 と URL（プログラムからの保存） => ID は 0、URL は残す',
				'input'               => array(
					'reservation_page_id'  => 0,
					'reservation_page_url' => 'https://example.com/booking/',
				),
				'expected_id'         => 0,
				'expected_url'        => 'https://example.com/booking/',
			),
			array(
				'test_condition_name' => 'ID のキーが無く URL だけ（旧バージョンの保存形式） => ID は 0、URL は残す',
				'input'               => array( 'reservation_page_url' => 'https://example.com/booking/' ),
				'expected_id'         => 0,
				'expected_url'        => 'https://example.com/booking/',
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );

			$this->assertSame( $case['expected_id'], $result['reservation_page_id'], $case['test_condition_name'] . '（ID）' );
			$this->assertSame( $case['expected_url'], $result['reservation_page_url'], $case['test_condition_name'] . '（URL）' );
		}
	}

	/**
	 * プライバシーポリシーの固定ページ ID と URL の組み合わせが、保存時に正しく整えられることを検証する（issue #1168）。
	 */
	public function test_sanitize_provider_privacy_policy_page_id(): void {
		$sanitizer = new Settings_Sanitizer();
		$defaults  = ( new Settings_Repository() )->get_default_settings();

		$published_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$trash_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
			)
		);
		$deleted_id   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_delete_post( $deleted_id, true );
		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );

		$test_cases = array(
			array(
				'test_condition_name' => '公開中の固定ページの ID（文字列） => 整数の ID。URL はそのまま残す',
				'input'               => array(
					'provider_privacy_policy_page_id' => (string) $published_id,
					'provider_privacy_policy_url'     => 'https://example.com/privacy/',
				),
				'expected_id'         => $published_id,
				'expected_url'        => 'https://example.com/privacy/',
			),
			array(
				'test_condition_name' => 'ゴミ箱の固定ページの ID => そのまま（ゴミ箱から戻して公開し直せば、同じ選択のまま使える）',
				'input'               => array( 'provider_privacy_policy_page_id' => $trash_id ),
				'expected_id'         => $trash_id,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => '完全に削除された ID => 0',
				'input'               => array( 'provider_privacy_policy_page_id' => $deleted_id ),
				'expected_id'         => 0,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => '固定ページ以外（投稿）の ID => 0',
				'input'               => array( 'provider_privacy_policy_page_id' => $post_id ),
				'expected_id'         => 0,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => '「その他（URL を入力）」（other）と外部サイトの URL => ID は 0、URL を保存',
				'input'               => array(
					'provider_privacy_policy_page_id' => 'other',
					'provider_privacy_policy_url'     => 'https://external.example.com/privacy/',
				),
				'expected_id'         => 0,
				'expected_url'        => 'https://external.example.com/privacy/',
			),
			array(
				'test_condition_name' => '「選択してください」（空文字）と残っていた URL => ID は 0、URL も空にする（未設定に戻す）',
				'input'               => array(
					'provider_privacy_policy_page_id' => '',
					'provider_privacy_policy_url'     => 'https://example.com/privacy/',
				),
				'expected_id'         => 0,
				'expected_url'        => '',
			),
			array(
				'test_condition_name' => 'ID に 0 と URL（プログラムからの保存） => ID は 0、URL は残す',
				'input'               => array(
					'provider_privacy_policy_page_id' => 0,
					'provider_privacy_policy_url'     => 'https://example.com/privacy/',
				),
				'expected_id'         => 0,
				'expected_url'        => 'https://example.com/privacy/',
			),
			array(
				'test_condition_name' => 'ID のキーが無く URL だけ（旧バージョンの保存形式） => ID は 0、URL は残す',
				'input'               => array( 'provider_privacy_policy_url' => 'https://example.com/privacy/' ),
				'expected_id'         => 0,
				'expected_url'        => 'https://example.com/privacy/',
			),
		);

		foreach ( $test_cases as $case ) {
			$result = $sanitizer->sanitize( $case['input'], $defaults );

			$this->assertSame( $case['expected_id'], $result['provider_privacy_policy_page_id'], $case['test_condition_name'] . '（ID）' );
			$this->assertSame( $case['expected_url'], $result['provider_privacy_policy_url'], $case['test_condition_name'] . '（URL）' );
		}
	}
}
