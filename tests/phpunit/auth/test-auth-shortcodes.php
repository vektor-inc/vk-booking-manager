<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Auth;

use VKBookingManager\Attendees\Attendee_Roster;
use VKBookingManager\Auth\Auth_Shortcodes;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Capabilities\Roles_Manager;
use VKBookingManager\Auth\Email_Verification;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

/**
 * Test subclass that prevents redirect_and_exit from calling exit().
 * テスト用サブクラス。redirect_and_exit で exit() を呼ばないようにする。
 */
class Testable_Auth_Shortcodes extends Auth_Shortcodes {
	/**
	 * テスト中に保存された通知 Cookie。
	 *
	 * @var array<string,string>
	 */
	public $notice_cookies = array();

	/**
	 * Last redirect URL captured during tests.
	 * テスト中にキャプチャされた最後のリダイレクト URL。
	 *
	 * @var string|null
	 */
	public $last_redirect_url = null;

	/**
	 * Override redirect_and_exit to capture the URL without exiting.
	 * リダイレクトURLをキャプチャし、exit を呼ばないようにオーバーライドする。
	 *
	 * @param string $url Redirect URL.
	 */
	protected function redirect_and_exit( string $url ): void {
		$this->last_redirect_url = $url;
	}

	/**
	 * 通知 Cookie をブラウザーからの次回送信として再現する。
	 *
	 * @param string      $name    Cookie キー。
	 * @param string      $message 通知文またはエラーコード。
	 * @param string|null $path    Cookie パス。
	 * @return void
	 */
	protected function set_notice_cookie( string $name, string $message, ?string $path = null ): void {
		$this->notice_cookies[ $name ] = $message;
	}
}

/**
 * @group auth
 */
class Auth_Shortcodes_Test extends WP_UnitTestCase {
	protected function setUp(): void {
		parent::setUp();
		// wp_delete_user() を使うテスト（issue #507 のログイン系テスト等）のために読み込んでおく。
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		if ( function_exists( 'switch_to_locale' ) ) {
			switch_to_locale( 'ja' );
		}
		// Load the .mo file directly without calling unload_textdomain first.
		// unload_textdomain( $domain, true ) sets $l10n_unloaded which prevents
		// subsequent load_textdomain calls from working in WordPress 6.5+.
		$mo_path = dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo';
		if ( file_exists( $mo_path ) && function_exists( 'load_textdomain' ) ) {
			load_textdomain( 'vk-booking-manager', $mo_path );
		}
	}

	protected function tearDown(): void {
		if ( function_exists( 'restore_previous_locale' ) ) {
			restore_previous_locale();
		}
		parent::tearDown();
	}

	public function test_japanese_translations_are_loaded(): void {
		if ( getenv( 'VK_BOOKING_MANAGER_SKIP_I18N_TESTS' ) ) {
			$this->markTestSkipped( 'Skipping i18n tests for free distribution.' );
		}

		$original = 'Please enter the same password twice.';
		$expected = '同じパスワードを2回入力してください。';

		$mo_path  = dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo';
		$php_path = dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.l10n.php';

		$debug = [
			'locale'           => get_locale(),
			'.mo exists'       => file_exists( $mo_path ) ? 'yes' : 'no',
			'.l10n.php exists' => file_exists( $php_path ) ? 'yes' : 'no',
		];
		if ( file_exists( $php_path ) ) {
			$l10n              = include $php_path;
			$debug['l10n key'] = isset( $l10n['messages'][ $original ] ) ? $l10n['messages'][ $original ] : '(not found)';
		}

		// setUp() already switches to locale 'ja' and loads the .mo file directly.
		$translated           = __( $original, 'vk-booking-manager' );
		$debug['__() result'] = $translated;

		$this->assertSame(
			$expected,
			$translated,
			'Debug: ' . wp_json_encode( $debug )
		);
	}

	public function test_registration_password_mismatch_sets_error(): void {
		// Ensure registration is enabled for this test. / テスト用にユーザー登録を有効化。
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		// Snapshot globals so we can restore them after the test. / グローバルの状態を退避。
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		// Simulate a POST registration request with mismatched passwords. / パスワード不一致のPOSTを再現。
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [
			'vkbm_registration_form'  => '1',
			'vkbm_registration_nonce' => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'              => 'newuser',
			'user_email'              => 'newuser@example.com',
			'user_pass'               => 'password123',
			'user_pass_confirm'       => 'password456',
			'kana_name'               => 'たろう',
			'phone_number'            => '090-0000-0000',
			// Provide consent fields to mirror the real registration flow. / 実際の登録フローに合わせて同意フィールドを付与。
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// Run the handler to populate registration errors. / 送信処理でエラーを発生させる。
		$shortcodes->handle_form_submission();

		// Access the internal error bag to confirm the message. / 反射で内部エラーを検証。
		$property = new \ReflectionProperty( $shortcodes, 'registration_errors' );
		$property->setAccessible( true );
		$errors = $property->getValue( $shortcodes );

		$this->assertInstanceOf( \WP_Error::class, $errors );
		$expected = __( 'Please enter the same password twice.', 'vk-booking-manager' );
		$this->assertContains( $expected, $errors->get_error_messages() );

		// Restore globals to avoid side effects. / 退避した状態を復元。
		$_POST = $previous_post;
		$_SERVER = $previous_server;
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #1352・#646: プロフィール送信後の通知を次のリクエストで描画する。
	 */
	public function test_process_profile_request_e2e_notifications(): void {
		$previous_post = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;
		$previous_user = get_current_user_id();
		$settings = ( new Settings_Repository() )->get_settings();
		$test_cases = array(
			'不一致（元E2E 125）' => array( 'current' => 'OldPassword123', 'password' => 'NewPassword123', 'confirm' => 'DifferentPassword456', 'email' => 'profile_e2e@example.com', 'error' => 'New passwords do not match.' ),
			'短すぎる（元E2E 180）' => array( 'current' => 'OldPassword123', 'password' => 'short', 'confirm' => 'short', 'email' => 'profile_e2e@example.com', 'error' => 'Please enter a password of 8 characters or more.' ),
			'空欄のまま保存（元E2E 235）' => array( 'current' => '', 'password' => '', 'confirm' => '', 'email' => 'profile_e2e@example.com', 'error' => '' ),
			'現在のパスワードが誤り（元E2E 372・#646）' => array( 'current' => 'WrongPassword999', 'password' => '', 'confirm' => '', 'email' => 'profile_e2e_changed@example.com', 'error' => 'The current password is incorrect.' ),
		);
		try {
			$this->set_email_verification_required( false );
			foreach ( $test_cases as $name => $case ) {
				// 必須項目のある利用者を用意し、元E2Eと同じ入力を送る。
				$user_id = self::factory()->user->create( array( 'user_email' => 'profile_e2e@example.com', 'user_pass' => 'OldPassword123', 'first_name' => 'テスト', 'last_name' => '利用者' ) );
				update_user_meta( $user_id, 'vkbm_kana_name', 'テストユーザー' );
				update_user_meta( $user_id, 'phone_number', '09012345678' );
				update_user_meta( $user_id, 'vkbm_birth_date', '1990-01-01' );
				update_user_meta( $user_id, 'gender', 'male' );
				wp_set_current_user( $user_id );
				$_COOKIE = array();
				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_SERVER['REQUEST_URI'] = '/booking/?vkbm_auth=profile';
				$_POST = array(
					'vkbm_profile_form' => '1',
					'vkbm_profile_nonce' => wp_create_nonce( 'vkbm_profile_form' ),
					'first_name' => 'テスト', 'last_name' => '利用者', 'kana_name' => 'テストユーザー',
					'phone_number' => '09012345678', 'gender' => 'male',
					'birth_year' => '1990', 'birth_month' => '01', 'birth_day' => '01',
					'user_email' => $case['email'], 'current_password' => $case['current'],
					'new_password' => $case['password'], 'new_password_confirm' => $case['confirm'],
				);
				$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
				$shortcodes = new Testable_Auth_Shortcodes( $service );
				$shortcodes->handle_form_submission();
				$this->assertNotNull( $shortcodes->last_redirect_url, $name );

				// リダイレクト後のCookieを使い、新しいインスタンスで通知を描画する。
				foreach ( $shortcodes->notice_cookies as $key => $value ) {
					$_COOKIE[ $key ] = rawurlencode( $value );
				}
				$_POST = array();
				$_SERVER['REQUEST_METHOD'] = 'GET';
				$html = ( new Testable_Auth_Shortcodes( $service ) )->render_profile_form();
				if ( '' === $case['error'] ) {
					$this->assertStringContainsString( 'vkbm-alert__success', $html, $name );
					$this->assertStringContainsString( __( 'User information has been updated.', 'vk-booking-manager' ), $html, $name );
					$this->assertStringNotContainsString( 'vkbm-alert__danger', $html, $name );
				} else {
					$this->assertStringContainsString( 'vkbm-alert__danger', $html, $name );
					$this->assertStringContainsString( __( $case['error'], 'vk-booking-manager' ), $html, $name );
				}
				$this->assertSame( 'profile_e2e@example.com', get_userdata( $user_id )->user_email, $name );
				wp_delete_user( $user_id );
			}
		} finally {
			$_POST = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
			wp_set_current_user( $previous_user );
			( new Settings_Repository() )->update_settings( $settings );
		}
	}

	public function test_profile_password_mismatch_sets_error(): void {
		// Prepare a logged-in user. / ログイン済みユーザーを用意。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'profile_user',
				'user_email' => 'profile_user@example.com',
			]
		);
		wp_set_current_user( $user_id );

		// Snapshot globals so we can restore them after the test. / グローバルの状態を退避。
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		// Simulate a POST profile update with mismatched passwords. / パスワード不一致のプロフィール更新を再現。
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [
			'vkbm_profile_form'  => '1',
			'vkbm_profile_nonce' => wp_create_nonce( 'vkbm_profile_form' ),
			'user_email'         => 'profile_user@example.com',
			'kana_name'          => 'たろう',
			'phone_number'       => '090-0000-0000',
			'new_password'       => 'password123',
			'new_password_confirm' => 'password456',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		// Use testable subclass to prevent exit() on redirect.
		// テスト用サブクラスを使い、リダイレクト時の exit() を回避する。
		$shortcodes = new Testable_Auth_Shortcodes( $service );

		// Run the handler to populate profile errors. / 送信処理でエラーを発生させる。
		$shortcodes->handle_form_submission();

		// Access the internal error bag to confirm the message. / 反射で内部エラーを検証。
		$property = new \ReflectionProperty( Auth_Shortcodes::class, 'profile_errors' );
		$property->setAccessible( true );
		$errors = $property->getValue( $shortcodes );

		$this->assertInstanceOf( \WP_Error::class, $errors );
		$expected = __( 'New passwords do not match.', 'vk-booking-manager' );
		$this->assertContains( $expected, $errors->get_error_messages() );

		// Verify that a redirect was attempted. / リダイレクトが試行されたことを確認。
		$this->assertNotNull( $shortcodes->last_redirect_url, 'Redirect should have been triggered on profile validation error.' );

		// Restore globals to avoid side effects. / 退避した状態を復元。
		$_POST = $previous_post;
		$_SERVER = $previous_server;
	}

	public function test_profile_password_too_short_sets_error(): void {
		// Prepare a logged-in user. / ログイン済みユーザーを用意。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'profile_short',
				'user_email' => 'profile_short@example.com',
			]
		);
		wp_set_current_user( $user_id );

		// Snapshot globals so we can restore them after the test. / グローバルの状態を退避。
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		// Simulate a POST profile update with short password. / 短すぎるパスワードで更新を再現。
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [
			'vkbm_profile_form'  => '1',
			'vkbm_profile_nonce' => wp_create_nonce( 'vkbm_profile_form' ),
			'user_email'         => 'profile_short@example.com',
			'kana_name'          => 'たろう',
			'phone_number'       => '090-0000-0000',
			'new_password'       => 'short',
			'new_password_confirm' => 'short',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		// Use testable subclass to prevent exit() on redirect.
		// テスト用サブクラスを使い、リダイレクト時の exit() を回避する。
		$shortcodes = new Testable_Auth_Shortcodes( $service );

		// Run the handler to populate profile errors. / 送信処理でエラーを発生させる。
		$shortcodes->handle_form_submission();

		// Access the internal error bag to confirm the message. / 反射で内部エラーを検証。
		$property = new \ReflectionProperty( Auth_Shortcodes::class, 'profile_errors' );
		$property->setAccessible( true );
		$errors = $property->getValue( $shortcodes );

		$this->assertInstanceOf( \WP_Error::class, $errors );
		$expected = __( 'Please enter a password of 8 characters or more.', 'vk-booking-manager' );
		$this->assertContains( $expected, $errors->get_error_messages() );

		// Verify that a redirect was attempted. / リダイレクトが試行されたことを確認。
		$this->assertNotNull( $shortcodes->last_redirect_url, 'Redirect should have been triggered on profile validation error.' );

		// Restore globals to avoid side effects. / 退避した状態を復元。
		$_POST = $previous_post;
		$_SERVER = $previous_server;
	}

	/**
	 * プロフィールのパスワード・メール変更通知で送信元アドレスだけを差し替えることを検証する。
	 */
	public function test_profile_change_email_from_address(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$captured_mails  = array();
		$mail_filter     = static function ( $return, array $mail ) use ( &$captured_mails ) {
			$captured_mails[] = $mail;
			return true;
		};
		add_filter( 'pre_wp_mail', $mail_filter, 10, 2 );
		update_option( Settings_Repository::OPTION_KEY, array( 'mail_from_email' => 'sender@example.com' ) );

		$test_cases = array(
			array(
				'test_condition_name' => 'パスワード変更通知の送信元アドレスを差し替える',
				'user_login'          => 'profile_password_notice',
				'old_email'           => 'password-old@example.com',
				'new_email'           => 'password-old@example.com',
				'new_password'        => 'new-password-123',
			),
			array(
				'test_condition_name' => 'メール変更通知の送信元アドレスを差し替える',
				'user_login'          => 'profile_email_notice',
				'old_email'           => 'email-old@example.com',
				'new_email'           => 'email-new@example.com',
				'new_password'        => '',
			),
		);

		try {
			foreach ( $test_cases as $case ) {
				$captured_mails = array();
				$user_id        = $this->factory()->user->create(
					array(
						'user_login' => $case['user_login'],
						'user_email' => $case['old_email'],
						'user_pass'  => 'current-password-123',
					)
				);
				wp_set_current_user( $user_id );

				// メール・パスワードの変更には現在のパスワードが要る（#646）。
				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_POST                     = array(
					'vkbm_profile_form'       => '1',
					'vkbm_profile_nonce'      => wp_create_nonce( 'vkbm_profile_form' ),
					'user_email'              => $case['new_email'],
					'kana_name'               => 'わだ',
					'phone_number'            => '090-0000-0000',
					'current_password'        => 'current-password-123',
					'new_password'            => $case['new_password'],
					'new_password_confirm'    => $case['new_password'],
				);

				$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
				$shortcodes = new Testable_Auth_Shortcodes( $service );
				$shortcodes->handle_form_submission();

				$this->assertNotEmpty( $captured_mails, $case['test_condition_name'] );
				$headers = $captured_mails[0]['headers'] ?? array();
				$headers = is_array( $headers ) ? $headers : preg_split( "/\r\n|\n|\r/", (string) $headers );
				$this->assertContains( 'From: <sender@example.com>', $headers, $case['test_condition_name'] );
			}
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter, 10 );
			delete_option( Settings_Repository::OPTION_KEY );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
		}
	}

	/**
	 * #646: プロフィールの保存で、メールアドレス・パスワードを変えるときだけ現在のパスワードを照合すること、
	 * メールアドレスを変えたら（メール認証が必須の設定で、予約顧客のとき）メール認証をやり直すことを検証する。
	 *
	 * @return void
	 */
	public function test_process_profile_request(): void {
		$previous_post     = $_POST;
		$previous_server   = $_SERVER;
		$original_settings = ( new Settings_Repository() )->get_settings();
		$current_password  = 'CurrentPass123!';
		$new_password      = 'NewPass456!';
		$captured_mails    = array();
		$mail_result       = true;
		/**
		 * 送ったメールを記録し、送信結果はケースごとに切り替える。
		 *
		 * @param null|bool $return 送信を止めるかどうかの値（使わない）。
		 * @param array     $atts   wp_mail() に渡された宛先・件名・本文など。
		 * @return bool 送信結果として返す値。
		 */
		$mail_filter = static function ( $return, array $atts ) use ( &$captured_mails, &$mail_result ) {
			$captured_mails[] = $atts;
			return $mail_result;
		};

		$test_cases = array(
			array(
				'test_condition_name' => 'メールを変え、現在のパスワードが未入力の場合 => 何も保存せず、現在のパスワードを求める',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => '',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array( 'missing_current_password' ),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => false,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'メールを変え、現在のパスワードが誤りの場合 => 何も保存せず、パスワードが違うと伝える',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => 'WrongPass789!',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array( 'incorrect_current_password' ),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => false,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'パスワードだけを変え、現在のパスワードが未入力の場合 => パスワードを変えず、新しいパスワードの入れ直しも促す',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => false,
					'new_password'          => $new_password,
					'current_password'      => '',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array( 'missing_current_password', 'reenter_new_password' ),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => false,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'パスワードだけを変え、現在のパスワードが誤りの場合 => パスワードを変えず、新しいパスワードの入れ直しも促す',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => false,
					'new_password'          => $new_password,
					'current_password'      => 'WrongPass789!',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array( 'incorrect_current_password', 'reenter_new_password' ),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => false,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'パスワードだけを変え、現在のパスワードが正しい場合 => パスワードを変え、認証状態はそのまま',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => false,
					'new_password'          => $new_password,
					'current_password'      => $current_password,
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => false,
					'password_changed'  => true,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'メールを変え、現在のパスワードが正しく、認証必須の場合 => メールを変え、未認証に戻して新しいアドレスへ確認メールを送る',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => $current_password,
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_UNVERIFIED,
					'verification_mail' => true,
				),
			),
			array(
				'test_condition_name' => '認証状態の保存値が無い（機能導入前の）利用者がメールを変え、認証必須の場合 => 未認証にして確認メールを送る',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => null,
					'verification_required' => true,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => $current_password,
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_UNVERIFIED,
					'verification_mail' => true,
				),
			),
			array(
				'test_condition_name' => 'メールを変え、現在のパスワードが正しく、認証不要の場合 => メールを変え、認証状態はそのまま',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => $current_password,
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'メールもパスワードも変えない場合 => 現在のパスワード無しで他の項目を保存する',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => false,
					'new_password'          => '',
					'current_password'      => '',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => '予約顧客ではない利用者（編集者）がメールを変え、認証必須の場合 => メールを変え、認証状態はそのまま',
				'conditions'          => array(
					'role'                  => 'editor',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => $current_password,
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'メールを変え、認証必須で確認メールの送信に失敗した場合 => メールは変え、未認証のまま送信失敗を伝える',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => true,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => $current_password,
					'mail_result'           => false,
				),
				'expected'            => array(
					'error_codes'       => array( 'verification_email_failed' ),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_UNVERIFIED,
					'verification_mail' => true,
				),
			),
			array(
				'test_condition_name' => '標準のパスワード再設定（スラッシュ付き）で設定した引用符入りのパスワードを、現在のパスワードに正しく入れた場合 => メールを変える',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'stored_password'       => "it's-me123",
					'stored_by_core'        => true,
					'current_password'      => "it's-me123",
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => '会員登録・このフォーム（スラッシュなし）で設定した引用符入りのパスワードを、現在のパスワードに正しく入れた場合 => メールを変える',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'stored_password'       => 'say "hi" \\ 123',
					'stored_by_core'        => false,
					'current_password'      => 'say "hi" \\ 123',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => '標準のパスワード再設定で設定した引用符入りのパスワードに対し、引用符の無い値を入れた場合 => 何も保存しない',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'stored_password'       => "it's-me123",
					'stored_by_core'        => true,
					'current_password'      => 'its-me123',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array( 'incorrect_current_password' ),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => false,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => '現在のパスワードを前後に空白を付けて正しく入れた場合 => ログインと同じく空白を除いて照合し、メールを変える',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => ' ' . $current_password . '  ',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => '標準のパスワード再設定で設定した引用符入りのパスワードを、前後に空白を付けて入れた場合 => 空白を除きスラッシュを付けた値で照合し、メールを変える',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'stored_password'       => "it's-me123",
					'stored_by_core'        => true,
					'current_password'      => " it's-me123 ",
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array(),
					'email_changed'     => true,
					'password_changed'  => false,
					'kana_saved'        => true,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
			array(
				'test_condition_name' => 'メールを変え、現在のパスワードが空白だけの場合 => 未入力として扱い、何も保存しない',
				'conditions'          => array(
					'role'                  => 'subscriber',
					'initial_status'        => Email_Verification::STATUS_VERIFIED,
					'verification_required' => false,
					'change_email'          => true,
					'new_password'          => '',
					'current_password'      => '   ',
					'mail_result'           => true,
				),
				'expected'            => array(
					'error_codes'       => array( 'missing_current_password' ),
					'email_changed'     => false,
					'password_changed'  => false,
					'kana_saved'        => false,
					'status'            => Email_Verification::STATUS_VERIFIED,
					'verification_mail' => false,
				),
			),
		);

		add_filter( 'pre_wp_mail', $mail_filter, 10, 2 );
		try {
			foreach ( $test_cases as $index => $case ) {
				$conditions = $case['conditions'];
				$expected   = $case['expected'];
				$name       = $case['test_condition_name'];
				$old_email  = 'profile646-old-' . $index . '@example.com';
				$new_email  = $conditions['change_email'] ? 'profile646-new-' . $index . '@example.com' : $old_email;
				// 保存済みのパスワード。指定が無いケースは $current_password。標準の画面はスラッシュ付きの値で保存する。
				$stored_password = $conditions['stored_password'] ?? $current_password;
				$stored_value    = ! empty( $conditions['stored_by_core'] ) ? wp_slash( $stored_password ) : $stored_password;

				// 利用者・認証状態・設定・メール送信結果をケースに合わせて用意する。
				$user_id = $this->factory()->user->create(
					array(
						'user_login' => 'profile646_' . $index,
						'user_email' => $old_email,
						'user_pass'  => $stored_value,
						'role'       => $conditions['role'],
					)
				);
				if ( null !== $conditions['initial_status'] ) {
					update_user_meta( $user_id, Email_Verification::META_STATUS, $conditions['initial_status'] );
				}
				$this->set_email_verification_required( $conditions['verification_required'] );
				$mail_result    = $conditions['mail_result'];
				$captured_mails = array();
				wp_set_current_user( $user_id );

				// フリガナも一緒に変え、エラー時に他の項目まで保存されないことを見る。
				// 実際のリクエストと同じく、WordPress がスラッシュを付けた形で $_POST に入れる。
				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_POST                     = wp_slash(
					array(
						'vkbm_profile_form'    => '1',
						'vkbm_profile_nonce'   => wp_create_nonce( 'vkbm_profile_form' ),
						'user_email'           => $new_email,
						'kana_name'            => 'へんこうご',
						'phone_number'         => '090-0000-0000',
						'current_password'     => $conditions['current_password'],
						'new_password'         => $conditions['new_password'],
						'new_password_confirm' => $conditions['new_password'],
					)
				);

				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->handle_form_submission();

				// エラーの種類を確認する（成功時はエラーなし）。
				$property = new \ReflectionProperty( Auth_Shortcodes::class, 'profile_errors' );
				$property->setAccessible( true );
				$errors      = $property->getValue( $shortcodes );
				$error_codes = $errors instanceof \WP_Error ? $errors->get_error_codes() : array();
				$this->assertSame( $expected['error_codes'], $error_codes, $name );
				$this->assertNotNull( $shortcodes->last_redirect_url, $name );

				// メールアドレス・パスワード・他の項目が保存されたかを確認する。
				clean_user_cache( $user_id );
				$user = get_userdata( $user_id );
				$this->assertSame( $expected['email_changed'] ? $new_email : $old_email, $user->user_email, $name );
				$this->assertSame( $expected['password_changed'], wp_check_password( $new_password, $user->user_pass, $user_id ), $name );
				$this->assertSame( ! $expected['password_changed'], wp_check_password( $stored_value, $user->user_pass, $user_id ), $name );
				$this->assertSame( $expected['kana_saved'] ? 'へんこうご' : '', get_user_meta( $user_id, 'vkbm_kana_name', true ), $name );

				// メール認証の状態と、新しいアドレスへの確認メールを確認する。
				$this->assertSame( $expected['status'], Email_Verification::get_status( $user_id ), $name );
				$verification_tokens = array();
				foreach ( $captured_mails as $mail ) {
					if ( $new_email === $mail['to'] && preg_match( '/vkbm_verify_email=([A-Za-z0-9]+)/', (string) $mail['message'], $matches ) ) {
						$verification_tokens[] = $matches[1];
					}
				}
				$this->assertCount( $expected['verification_mail'] ? 1 : 0, $verification_tokens, $name );
				if ( $expected['verification_mail'] ) {
					// 保存するのはメールで送ったトークンのハッシュだけ。
					$this->assertSame( hash( 'sha256', $verification_tokens[0] ), get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true ), $name );
					$this->assertGreaterThan( time(), (int) get_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, true ), $name );
				} else {
					$this->assertSame( '', get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true ), $name );
				}

				// 保存できたときは更新の通知を出し、確認メールを送れたときはその旨を添える。
				$notice = $shortcodes->notice_cookies['vkbm_profile_notice'] ?? '';
				$this->assertSame( $expected['kana_saved'], '' !== $notice, $name );
				$sent_message = __( 'A confirmation email has been sent to your new email address.', 'vk-booking-manager' );
				$this->assertSame( $expected['verification_mail'] && empty( $expected['error_codes'] ), false !== strpos( $notice, $sent_message ), $name );
				$password_message = __( 'Your password has been changed.', 'vk-booking-manager' );
				$this->assertSame( $expected['password_changed'], false !== strpos( $notice, $password_message ), $name );

				// 再表示用に一時保存する入力値に、パスワードを含めない。
				$posted = get_transient( 'vkbm_profile_input_' . $user_id );
				$this->assertStringNotContainsString( $stored_password, (string) maybe_serialize( $posted ), $name );
				if ( '' !== $conditions['current_password'] ) {
					$this->assertStringNotContainsString( $conditions['current_password'], (string) maybe_serialize( $posted ), $name );
				}
				$this->assertStringNotContainsString( $new_password, (string) maybe_serialize( $posted ), $name );
				delete_transient( 'vkbm_profile_input_' . $user_id );
			}
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter, 10 );
			( new Settings_Repository() )->update_settings( $original_settings );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
		}
	}

	public function test_registration_errors_persist_after_post_for_existing_email(): void {
		// Ensure registration is enabled for this test. / テスト用にユーザー登録を有効化。
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		// Create an existing user to trigger the "email exists" validation. / 既存メールでエラーを発生させる。
		$this->factory()->user->create(
			[
				'user_login' => 'existing_user',
				'user_email' => 'existing@example.com',
			]
		);

		// Snapshot globals so we can restore them after the test. / グローバルの状態を退避。
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		// Simulate a POST registration request. / 登録フォームのPOSTを擬似的に実行。
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [
			'vkbm_registration_form'  => '1',
			'vkbm_registration_nonce' => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'              => 'newuser',
			'user_email'              => 'existing@example.com',
			'user_pass'               => 'password123',
			'user_pass_confirm'       => 'password123',
			'kana_name'               => 'たろう',
			'phone_number'            => '090-0000-0000',
			// Provide consent fields to mirror the real registration flow. / 実際の登録フローに合わせて同意フィールドを付与。
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// Run the handler to fill registration_errors internally. / 送信処理でエラーを発生させる。
		$shortcodes->handle_form_submission();

		// Access the internal error bag to confirm the expected message. / 反射で内部エラーを検証。
		$property = new \ReflectionProperty( $shortcodes, 'registration_errors' );
		$property->setAccessible( true );
		$errors = $property->getValue( $shortcodes );

		$this->assertInstanceOf( \WP_Error::class, $errors );
		$expected = __( 'This email address is already registered.', 'vk-booking-manager' );
		$this->assertContains( $expected, $errors->get_error_messages() );

		// Restore globals to avoid side effects. / 退避した状態を復元。
		$_POST = $previous_post;
		$_SERVER = $previous_server;
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #544: エラーが無い登録フォームでも、パスワード欄に条件の注記と minlength が出ること。
	 * 確認用パスワード欄には注記・minlength を付けないこと。
	 */
	public function test_registration_form_shows_password_hint_and_minlength(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );
		$html       = $shortcodes->render_registration_form();

		$this->assertMatchesRegularExpression( '/<input[^>]*id="vkbm-register-password"[^>]*minlength="8"/', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*id="vkbm-register-password"[^>]*aria-describedby="vkbm-register-password-note"/', $html );
		$this->assertStringContainsString( 'id="vkbm-register-password-note"', $html );
		$this->assertStringContainsString( __( 'Please use at least 8 characters.', 'vk-booking-manager' ), $html );
		$this->assertStringNotContainsString( 'vkbm-register-password-error', $html );
		$this->assertStringNotContainsString( 'aria-invalid', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*id="vkbm-register-password-confirm"[^>]*minlength/', $html );

		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #544: 登録 POST を流し込んで、同一リクエスト内で描画したフォームの HTML を返す。
	 *
	 * @param string $password Password.
	 * @param string $confirm  Password confirmation.
	 * @return string
	 */
	private function render_registration_form_after_post( string $password, string $confirm ): string {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'vkbm_registration_form'      => '1',
			'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'                  => 'newuser_pwhint',
			'user_email'                  => 'newuser_pwhint@example.com',
			'user_pass'                   => $password,
			'user_pass_confirm'           => $confirm,
			'kana_name'                   => 'テスト',
			'phone_number'                => '090-1111-2222',
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );
		$shortcodes->handle_form_submission();
		$html = $shortcodes->render_registration_form();

		$_POST   = $previous_post;
		$_SERVER = $previous_server;

		return $html;
	}

	/**
	 * issue #544: 8文字未満エラー時は、欄付近にエラーが出て aria-invalid と aria-describedby が付くこと。
	 */
	public function test_registration_form_shows_field_error_when_password_too_short(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$html = $this->render_registration_form_after_post( 'short', 'short' );

		$this->assertMatchesRegularExpression( '/<p class="vkbm-auth-form__note vkbm-auth-form__note--error" id="vkbm-register-password-error">' . preg_quote( __( 'Please enter a password of 8 characters or more.', 'vk-booking-manager' ), '/' ) . '<\/p>/', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*id="vkbm-register-password"[^>]*aria-describedby="vkbm-register-password-note vkbm-register-password-error"[^>]*aria-invalid="true"/', $html );
		$this->assertStringNotContainsString( 'id="vkbm-register-password-error" role', $html );
		// 上部のエラー一覧は残る。
		$this->assertStringContainsString( 'vkbm-alert__danger', $html );

		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #544: 空欄・不一致のエラーでは欄付近のエラーと aria-invalid を出さないこと。
	 */
	public function test_registration_form_hides_field_error_for_empty_or_mismatched_password(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		foreach ( [ [ '', '' ], [ 'password123', 'different123' ] ] as $pair ) {
			$html = $this->render_registration_form_after_post( $pair[0], $pair[1] );

			$this->assertStringContainsString( 'vkbm-alert__danger', $html, '前提: 上部のエラー一覧は出ること。' );
			$this->assertStringNotContainsString( 'vkbm-register-password-error', $html );
			$this->assertStringNotContainsString( 'aria-invalid', $html );
			$this->assertMatchesRegularExpression( '/<input[^>]*id="vkbm-register-password"[^>]*aria-describedby="vkbm-register-password-note"/', $html );
		}

		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516 植草さん確認事項: 予約ブロックを使わず `[vkbm_register_form]` だけを
	 * 置いたページ（＝トークン・transient の仕組みを一切経由しない、同一リクエスト内で
	 * POST → 直後に render_registration_form() が呼ばれる従来どおりの経路）でも、
	 * エラー文・入力値（パスワード以外）が引き続きフォームに復元されることを確認する。
	 * MEDIUM対応（transient書き込みの遅延化）・LOW対応（error_keyの公開att廃止）の
	 * 後もこの経路が壊れていないことの回帰確認を兼ねる。
	 */
	public function test_registration_form_shows_errors_in_same_request_without_block(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$this->factory()->user->create(
			[
				'user_login' => 'existing_user_plainpage',
				'user_email' => 'existing_plainpage@example.com',
			]
		);

		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'vkbm_registration_form'      => '1',
			'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'                  => 'newuser_plainpage',
			'user_email'                  => 'existing_plainpage@example.com',
			'user_pass'                   => 'password123',
			'user_pass_confirm'           => 'password123',
			'kana_name'                   => 'プレーン',
			'phone_number'                => '090-1111-2222',
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// init フックでの処理（実運用の順序どおり）。
		$shortcodes->handle_form_submission();

		// 同一リクエスト内で、[vkbm_register_form] ショートコードがそのまま描画される
		// （REST 経由でも set_registration_error_restore_key() 経由でもない）。
		$html = $shortcodes->render_registration_form();

		$this->assertStringContainsString(
			__( 'This email address is already registered.', 'vk-booking-manager' ),
			$html
		);
		$this->assertStringContainsString( 'newuser_plainpage', $html );
		$this->assertStringContainsString( 'プレーン', $html );
		// VKBM_Helper::normalize_phone_number() がハイフンを除去するため、
		// 保存・表示される値は数字だけになる。
		$this->assertStringContainsString( '09011112222', $html );
		$this->assertStringNotContainsString( 'password123', $html );

		// この経路では鍵・transient の仕組みを一切使っていないこと。
		$token = $shortcodes->get_current_registration_error_token();
		$this->assertNotSame( '', $token, '前提: registration_errors 自体はこのインスタンスに保持されていること。' );
		$this->assertFalse(
			get_transient( 'vkbm_registration_error_' . hash( 'sha256', $token ) ),
			'同一リクエスト内の直接描画では transient を書き込まないこと。'
		);

		$_POST   = $previous_post;
		$_SERVER = $previous_server;
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516: 会員登録エラー時に、入力値・エラー文を含む Cookie
	 * （`vkbm_registration_errors`）が発行されないことを確認する。エラー文・入力値は
	 * サーバー側の transient に保存され、同一リクエスト内で発行されたトークン経由でのみ
	 * 読み戻せる。
	 */
	public function test_registration_errors_do_not_set_cookie(): void {
		// Ensure registration is enabled for this test. / テスト用にユーザー登録を有効化。
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		// Create an existing user to trigger the "email exists" validation. / 既存メールでエラーを発生させる。
		$this->factory()->user->create(
			[
				'user_login' => 'existing_user_516',
				'user_email' => 'existing516@example.com',
			]
		);

		// Snapshot globals so we can restore them after the test. / グローバルの状態を退避。
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		unset( $_COOKIE['vkbm_registration_errors'] );

		// Simulate a POST registration request. / 登録フォームのPOSTを擬似的に実行。
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'vkbm_registration_form'      => '1',
			'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'                  => 'newuser516',
			'user_email'                  => 'existing516@example.com',
			'user_pass'                   => 'password123',
			'user_pass_confirm'           => 'password123',
			'kana_name'                   => 'たろう',
			'phone_number'                => '090-0000-0000',
			// Provide consent fields to mirror the real registration flow. / 実際の登録フローに合わせて同意フィールドを付与。
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$shortcodes->handle_form_submission();

		// 完了条件1: vkbm_registration_errors Cookie が発行されないこと。
		$this->assertArrayNotHasKey(
			'vkbm_registration_errors',
			$_COOKIE,
			'登録エラー時に vkbm_registration_errors Cookie が発行されないこと。'
		);

		// 代わりに、同一リクエスト内でランダムトークンが発行されていること
		// （この時点ではまだ DB へ書き込まれていない。issue #516 安藤さんレビュー
		// 指摘・MEDIUM。下記 test_registration_error_transient_is_not_written_until_issued()
		// で「誰も呼ばなければ transient は作られない」ことを別途確認する）。
		$token = $shortcodes->get_current_registration_error_token();
		$this->assertNotSame( '', $token, '登録エラー時にトークンが発行されていること。' );

		$transient_key = 'vkbm_registration_error_' . hash( 'sha256', $token );

		// 予約ブロックの render_block フィルタが鍵を必要とした場面を模して
		// issue_registration_error_token() を呼ぶと、この時点で初めて transient に
		// エラー文・入力値（パスワード以外）が書き込まれること。
		$issued_token = $shortcodes->issue_registration_error_token();
		$this->assertSame( $token, $issued_token, 'issue_registration_error_token() は同じトークンを返すこと。' );

		$transient = get_transient( $transient_key );

		$this->assertIsArray( $transient );
		$this->assertContains(
			__( 'This email address is already registered.', 'vk-booking-manager' ),
			$transient['messages']
		);
		$this->assertSame( 'existing516@example.com', $transient['posted']['user_email'] );
		$this->assertArrayNotHasKey( 'user_pass', $transient['posted'], 'パスワードは posted に保存しないこと。' );
		$this->assertArrayNotHasKey( 'user_pass', $transient['raw'], 'パスワードは raw にも保存しないこと。' );
		$this->assertArrayNotHasKey( 'user_pass_confirm', $transient['raw'], 'パスワード確認欄も raw に保存しないこと。' );

		// Cleanup to keep global state isolated. / グローバル状態の後始末。
		delete_transient( $transient_key );
		$_POST   = $previous_post;
		$_SERVER = $previous_server;
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516 安藤さんレビュー指摘（MEDIUM）: 予約ブロックが無いページ・タブを閉じた・
	 * bot の大量 POST 等、誰も issue_registration_error_token() を呼ばない状況では、
	 * 個人情報を含む transient が DB へ一切書き込まれないことを確認する。
	 */
	public function test_registration_error_transient_is_not_written_until_issued(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$this->factory()->user->create(
			[
				'user_login' => 'existing_user_516b',
				'user_email' => 'existing516b@example.com',
			]
		);

		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'vkbm_registration_form'      => '1',
			'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'                  => 'newuser516b',
			'user_email'                  => 'existing516b@example.com',
			'user_pass'                   => 'password123',
			'user_pass_confirm'           => 'password123',
			'kana_name'                   => 'たろう',
			'phone_number'                => '090-0000-0000',
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// 予約ブロックの render_block フィルタ（＝issue_registration_error_token()の
		// 呼び出し元）を一切経由しない、素の handle_form_submission() だけを実行する。
		$shortcodes->handle_form_submission();

		$token = $shortcodes->get_current_registration_error_token();
		$this->assertNotSame( '', $token, '前提: 登録エラー時にトークンは発行されていること。' );

		$transient_key = 'vkbm_registration_error_' . hash( 'sha256', $token );

		$this->assertFalse(
			get_transient( $transient_key ),
			'issue_registration_error_token() を誰も呼ばない限り、個人情報を含む transient は DB へ書き込まれないこと。'
		);

		$_POST   = $previous_post;
		$_SERVER = $previous_server;
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516 安藤さんレビュー指摘（MEDIUM・検討事項）: invalid_nonce・honeypot 等の
	 * 早期リターンでは、そもそも posted/raw が設定される前にエラー登録されるため、
	 * issue_registration_error_token() で書き込まれる transient にも入力値が
	 * 含まれないことを確認する（対応不要である根拠を実測で担保する）。
	 */
	public function test_registration_error_transient_has_no_posted_data_for_invalid_nonce(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'vkbm_registration_form'  => '1',
			'vkbm_registration_nonce' => 'invalid-nonce-value',
			'user_login'              => 'should_not_be_saved',
			'user_email'              => 'should_not_be_saved@example.com',
		];

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$shortcodes->handle_form_submission();

		$token = $shortcodes->issue_registration_error_token();
		$this->assertNotSame( '', $token, '前提: nonce 不正でもトークンは発行されること。' );

		$transient = get_transient( 'vkbm_registration_error_' . hash( 'sha256', $token ) );

		$this->assertIsArray( $transient );
		$this->assertSame( [], $transient['posted'], 'invalid_nonce では入力値が保存されないこと。' );
		$this->assertSame( [], $transient['raw'], 'invalid_nonce では raw 入力値も保存されないこと。' );

		delete_transient( 'vkbm_registration_error_' . hash( 'sha256', $token ) );
		$_POST   = $previous_post;
		$_SERVER = $previous_server;
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516: 発行されたトークンを渡せば、transient に保存したエラー文・入力値が
	 * 従来のCookie実装と同じようにフォームへ復元されることを確認する。
	 */
	public function test_registration_errors_are_rendered_from_transient_token(): void {
		// Ensure registration is enabled for this test. / テスト用にユーザー登録を有効化。
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		// Seed a transient to emulate a previous failed submission. / 失敗後のtransient状態を再現。
		$token         = 'test-registration-token-restore-0001';
		$transient_key = 'vkbm_registration_error_' . hash( 'sha256', $token );
		$payload       = [
			'messages' => [ 'このメールアドレスは既に登録済みです。' ],
			'posted'   => [
				'user_email' => 'sample@example.com',
			],
			'raw'      => [],
		];

		set_transient( $transient_key, $payload, 120 );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// Rendering with the matching token should restore the transient's contents.
		// 一致するトークンを渡すと、transientの内容がHTMLに出ることを確認。
		// issue #516 安藤さんレビュー指摘（LOW）: `error_key` はショートコードの公開 att
		// ではなく専用セッター経由で渡す。
		$shortcodes->set_registration_error_restore_key( $token );
		$html = $shortcodes->render_registration_form();

		$this->assertStringContainsString( 'このメールアドレスは既に登録済みです。', $html );
		$this->assertStringContainsString( 'sample@example.com', $html );

		// Cleanup (should already be consumed, but stay defensive). / 後始末（既に消費済みのはずだが念のため）。
		delete_transient( $transient_key );
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516 完了条件3: 他人のブラウザ（=推測したキー）からは他人の入力値を
	 * 読み出せないことを確認する。
	 */
	public function test_registration_errors_are_not_restored_with_wrong_key(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$token         = 'correct-registration-token-0002';
		$transient_key = 'vkbm_registration_error_' . hash( 'sha256', $token );
		$payload       = [
			'messages' => [ '他人には見えないはずのエラーメッセージ' ],
			'posted'   => [
				'user_email' => 'victim@example.com',
			],
			'raw'      => [],
		];

		set_transient( $transient_key, $payload, 120 );

		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

		// 推測した（=一致しない）キーでは復元できない。
		$guessing_shortcodes = new Auth_Shortcodes( $service );
		$guessing_shortcodes->set_registration_error_restore_key( 'guessed-wrong-token' );
		$html = $guessing_shortcodes->render_registration_form();

		$this->assertStringNotContainsString( '他人には見えないはずのエラーメッセージ', $html );
		$this->assertStringNotContainsString( 'victim@example.com', $html );

		// 誤ったキーを渡しても、正しいトークンに対応する transient 自体は消えていない
		// （キー不一致時に無関係の transient を巻き込んで削除していないこと）。
		$owner_shortcodes = new Auth_Shortcodes( $service );
		$owner_shortcodes->set_registration_error_restore_key( $token );
		$owner_html = $owner_shortcodes->render_registration_form();

		$this->assertStringContainsString( '他人には見えないはずのエラーメッセージ', $owner_html );

		delete_transient( $transient_key );
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * issue #516 完了条件3: 一度読んだトークンは transient ごと削除され、使い回せない
	 * ことを確認する（同じトークンでの2回目の復元は失敗する）。
	 */
	public function test_registration_error_token_is_single_use(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		$token         = 'single-use-registration-token-0003';
		$transient_key = 'vkbm_registration_error_' . hash( 'sha256', $token );
		$payload       = [
			'messages' => [ '使い回し禁止のエラーメッセージ' ],
			'posted'   => [
				'user_email' => 'reuse@example.com',
			],
			'raw'      => [],
		];

		set_transient( $transient_key, $payload, 120 );

		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

		// 1回目: 正しいトークンで復元できる。
		$first_shortcodes = new Auth_Shortcodes( $service );
		$first_shortcodes->set_registration_error_restore_key( $token );
		$first_html = $first_shortcodes->render_registration_form();
		$this->assertStringContainsString( '使い回し禁止のエラーメッセージ', $first_html );

		// 2回目: 同じトークンを渡しても、1回目の復元時に transient ごと削除済みのため
		// 復元できない（新しいリクエスト＝新しいインスタンスを模して検証）。
		$second_shortcodes = new Auth_Shortcodes( $service );
		$second_shortcodes->set_registration_error_restore_key( $token );
		$second_html = $second_shortcodes->render_registration_form();
		$this->assertStringNotContainsString( '使い回し禁止のエラーメッセージ', $second_html );

		update_option( 'users_can_register', $original_registration );
	}

	public function test_reservation_page_has_block(): void {
		// Create test pages. / テスト用のページを作成。
		$page_without_block_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Test Page Without Block',
				'post_content' => '<!-- wp:paragraph --><p>Some content</p><!-- /wp:paragraph -->',
			)
		);

		$page_with_block_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Test Page With Block',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			)
		);

		$test_cases = array(
			array(
				'test_condition_name' => '空URLの場合 => false',
				'url'                 => '',
				'expected'            => false,
			),
			array(
				'test_condition_name' => '無効なURLの場合 => false',
				'url'                 => 'https://example.com/nonexistent-page',
				'expected'            => false,
			),
			array(
				'test_condition_name' => '予約ブロックがないページのURLの場合 => false',
				'url'                 => get_permalink( $page_without_block_id ),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '予約ブロックがあるページのURLの場合 => true',
				'url'                 => get_permalink( $page_with_block_id ),
				'expected'            => true,
			),
		);

		foreach ( $test_cases as $case ) {
			$actual = Auth_Shortcodes::reservation_page_has_block( $case['url'] );
			$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
		}
	}

	public function test_redirect_wp_login_to_vkbm(): void {
		// リダイレクトするケース（リダイレクトON・予約ブロックあり）は未テスト。リダイレクト時に wp_safe_redirect() の直後で exit が呼ばれテストプロセスが終了するため、アサートまで到達できない。
		// Ensure user is not logged in. / ユーザーがログインしていないことを確認。
		wp_set_current_user( 0 );

		// Create test pages. / テスト用のページを作成。
		$page_without_block_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Reservation Page Without Block',
				'post_content' => '<!-- wp:paragraph --><p>Some content</p><!-- /wp:paragraph -->',
			)
		);

		$page_with_block_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Reservation Page With Block',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			)
		);

		$test_cases = array(
			array(
				'test_condition_name' => 'リダイレクトON・予約ブロックなしのページURL => リダイレクトしない',
				'conditions'          => array(
					'redirect_enabled'  => true,
					'reservation_url'   => get_permalink( $page_without_block_id ),
					'action'            => 'login',
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'リダイレクトOFF・予約ブロックありのページURL => リダイレクトしない',
				'conditions'          => array(
					'redirect_enabled'  => false,
					'reservation_url'   => get_permalink( $page_with_block_id ),
					'action'            => 'login',
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'リダイレクトON・予約ページURLが空 => リダイレクトしない',
				'conditions'          => array(
					'redirect_enabled'  => true,
					'reservation_url'   => '',
					'action'            => 'login',
				),
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			// Set up settings. / 設定をセットアップ。
			$repository = new Settings_Repository();
			$settings   = $repository->get_settings();
			$settings['membership_redirect_wp_login'] = $case['conditions']['redirect_enabled'];
			$settings['reservation_page_url']           = $case['conditions']['reservation_url'];
			$repository->update_settings( $settings );

			// Mock $_REQUEST to simulate login action. / ログインアクションをシミュレート。
			$previous_request = $_REQUEST;
			$_REQUEST['action'] = $case['conditions']['action'];

			$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
			$shortcodes = new Auth_Shortcodes( $service );

			// Capture output to verify redirect is not called. / リダイレクトが呼ばれないことを確認するため出力をキャプチャ。
			ob_start();
			$shortcodes->redirect_wp_login_to_vkbm();
			$output = ob_get_clean();

			$this->assertEmpty( $output, $case['test_condition_name'] );

			// Restore globals. / グローバルを復元。
			$_REQUEST = $previous_request;
		}
	}

	public function test_redirect_wp_register_to_vkbm(): void {
		// リダイレクトするケース（リダイレクトON・予約ブロックあり）は未テスト。リダイレクト時に wp_safe_redirect() の直後で exit が呼ばれテストプロセスが終了するため、アサートまで到達できない。
		// Ensure registration is enabled. / ユーザー登録を有効化。
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );

		// Create test pages. / テスト用のページを作成。
		$page_without_block_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Reservation Page Without Block',
				'post_content' => '<!-- wp:paragraph --><p>Some content</p><!-- /wp:paragraph -->',
			)
		);

		$page_with_block_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Reservation Page With Block',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			)
		);

		$test_cases = array(
			array(
				'test_condition_name' => 'リダイレクトON・予約ブロックなしのページURL => リダイレクトしない',
				'conditions'          => array(
					'redirect_enabled'  => true,
					'reservation_url'   => get_permalink( $page_without_block_id ),
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'リダイレクトOFF・予約ブロックありのページURL => リダイレクトしない',
				'conditions'          => array(
					'redirect_enabled'  => false,
					'reservation_url'   => get_permalink( $page_with_block_id ),
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'リダイレクトON・予約ページURLが空 => リダイレクトしない',
				'conditions'          => array(
					'redirect_enabled'  => true,
					'reservation_url'   => '',
				),
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			// Set up settings. / 設定をセットアップ。
			$repository = new Settings_Repository();
			$settings   = $repository->get_settings();
			$settings['membership_redirect_wp_register'] = $case['conditions']['redirect_enabled'];
			$settings['reservation_page_url']              = $case['conditions']['reservation_url'];
			$repository->update_settings( $settings );

			$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
			$shortcodes = new Auth_Shortcodes( $service );

			// Capture output to verify redirect is not called. / リダイレクトが呼ばれないことを確認するため出力をキャプチャ。
			ob_start();
			$shortcodes->redirect_wp_register_to_vkbm();
			$output = ob_get_clean();

			$this->assertEmpty( $output, $case['test_condition_name'] );
		}

		// Restore settings. / 設定を復元。
		update_option( 'users_can_register', $original_registration );
	}

	/**
	 * is_booking_customer() のテスト。
	 * 予約顧客判定が正しく動作することを確認します。
	 */
	public function test_is_booking_customer(): void {
		$repository = new Settings_Repository();
		$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// テスト用のユーザーを作成する。
		$subscriber_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$editor_id     = $this->factory()->user->create( array( 'role' => 'editor' ) );
		$admin_id      = $this->factory()->user->create( array( 'role' => 'administrator' ) );

		// VKBM スタッフ権限を持つユーザーを作成する。
		$vkbm_staff_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$vkbm_staff    = get_user_by( 'id', $vkbm_staff_id );
		$vkbm_staff->add_cap( \VKBookingManager\Capabilities\Capabilities::VIEW_RESERVATIONS );

		$test_cases = array(
			array(
				'test_condition_name' => 'subscriber ロールのユーザー => 予約顧客',
				'user_id'             => $subscriber_id,
				'expected'            => true,
			),
			array(
				'test_condition_name' => 'editor ロールのユーザー（edit_posts あり） => 予約顧客ではない',
				'user_id'             => $editor_id,
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'administrator ロールのユーザー（edit_posts あり） => 予約顧客ではない',
				'user_id'             => $admin_id,
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'VKBM 予約閲覧権限を持つユーザー => 予約顧客ではない',
				'user_id'             => $vkbm_staff_id,
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$user   = get_user_by( 'id', $case['user_id'] );
			$actual = $shortcodes->is_booking_customer( $user );
			$this->assertEquals( $case['expected'], $actual, $case['test_condition_name'] );
		}
	}

	/**
	 * redirect_free_user_from_admin() のテスト。
	 * リダイレクトが行われない（早期リターンする）ケースを確認します。
	 * ※リダイレクトが実行されるケースは exit() が呼ばれるためテスト不可。
	 */
	public function test_redirect_free_user_from_admin(): void {
		// テスト前のカレントユーザーを記録する。
		$original_user_id = get_current_user_id();

		// テスト用のページを作成する。
		$page_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Reservation Page',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
				'post_status'  => 'publish',
			)
		);

		// テスト用のユーザーを作成する。
		$subscriber_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin_id      = $this->factory()->user->create( array( 'role' => 'administrator' ) );

		$test_cases = array(
			array(
				'test_condition_name' => 'ログインなし => リダイレクトしない',
				'current_user_id'     => 0,
				'reservation_url'     => get_permalink( $page_id ),
			),
			array(
				'test_condition_name' => '管理者ログイン => リダイレクトしない',
				'current_user_id'     => $admin_id,
				'reservation_url'     => get_permalink( $page_id ),
			),
			array(
				'test_condition_name' => 'subscriber ログイン・予約ページURLが空 => リダイレクトしない',
				'current_user_id'     => $subscriber_id,
				'reservation_url'     => '',
			),
		);

		foreach ( $test_cases as $case ) {
			// カレントユーザーを設定する。
			wp_set_current_user( $case['current_user_id'] );

			// 設定をセットアップする。
			$repository = new Settings_Repository();
			$settings   = $repository->get_settings();
			$settings['reservation_page_url'] = $case['reservation_url'];
			$repository->update_settings( $settings );

			$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
			$shortcodes = new Auth_Shortcodes( $service );

			// リダイレクトが呼ばれないことを確認するため出力をキャプチャする。
			ob_start();
			$shortcodes->redirect_free_user_from_admin();
			$output = ob_get_clean();

			$this->assertEmpty( $output, $case['test_condition_name'] );
		}

		// カレントユーザーを復元する。
		wp_set_current_user( $original_user_id );
	}

	/**
	 * Test that profile errors stored in a cookie are displayed in the profile form.
	 * Cookie に保存されたプロフィールエラーがフォーム表示時に復元されることを確認する。
	 */
	public function test_profile_errors_are_rendered_from_cookie(): void {
		// Prepare a logged-in user. / ログイン済みユーザーを用意。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'cookie_error_user',
				'user_email' => 'cookie_error_user@example.com',
			]
		);
		wp_set_current_user( $user_id );

		// Seed a profile error cookie to emulate a previous failed submission.
		// 失敗後の Cookie 状態を再現する。
		$error_messages = [ 'New passwords do not match.' ];
		$_COOKIE['vkbm_profile_errors'] = rawurlencode( wp_json_encode( $error_messages ) );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// Rendering should include the error message from the cookie.
		// Cookie の内容が HTML に出力されることを確認する。
		$html = $shortcodes->render_profile_form();

		$this->assertStringContainsString( 'New passwords do not match.', $html );
		$this->assertStringContainsString( 'vkbm-alert vkbm-alert__danger', $html );

		// Cleanup to keep global state isolated. / グローバル状態の後始末。
		unset( $_COOKIE['vkbm_profile_errors'] );
	}

	/**
	 * Test that profile form renders without errors when no cookie is set.
	 * Cookie がない場合にプロフィールフォームがエラーなしで描画されることを確認する。
	 */
	public function test_profile_form_renders_without_errors_when_no_cookie(): void {
		// Prepare a logged-in user. / ログイン済みユーザーを用意。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'no_error_user',
				'user_email' => 'no_error_user@example.com',
			]
		);
		wp_set_current_user( $user_id );

		// Make sure there is no error cookie. / エラー Cookie がないことを確認。
		unset( $_COOKIE['vkbm_profile_errors'] );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$html = $shortcodes->render_profile_form();

		// The form should render but without the danger alert.
		// フォームは描画されるがエラーアラートは含まない。
		$this->assertStringContainsString( 'vkbm-auth-card--profile', $html );
		$this->assertStringNotContainsString( 'vkbm-alert__danger', $html );
	}

	/**
	 * Test that set_profile_errors_cookie stores errors and consume_profile_errors_cookie restores them.
	 * set_profile_errors_cookie でエラーを保存し consume_profile_errors_cookie で復元できることを確認する。
	 */
	public function test_profile_errors_cookie_round_trip(): void {
		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		// Use reflection to access private methods.
		// リフレクションでプライベートメソッドにアクセスする。
		$set_method = new \ReflectionMethod( $shortcodes, 'set_profile_errors_cookie' );
		$set_method->setAccessible( true );

		$consume_method = new \ReflectionMethod( $shortcodes, 'consume_profile_errors_cookie' );
		$consume_method->setAccessible( true );

		// Create an error and store it. / エラーを作成して保存する。
		$errors = new \WP_Error();
		$errors->add( 'password_mismatch', 'New passwords do not match.' );
		$errors->add( 'password_short', 'Please enter a password of 8 characters or more.' );

		// In PHPUnit, setcookie does not actually set $_COOKIE, so we simulate
		// the cookie read by setting $_COOKIE manually after calling the setter.
		// PHPUnit では setcookie が $_COOKIE を設定しないため、手動でシミュレートする。
		$set_method->invoke( $shortcodes, $errors );

		// Simulate the browser sending the cookie back.
		// ブラウザが Cookie を送り返す状態をシミュレートする。
		$messages = [ 'New passwords do not match.', 'Please enter a password of 8 characters or more.' ];
		$_COOKIE['vkbm_profile_errors'] = rawurlencode( wp_json_encode( $messages ) );

		// Consume the cookie and verify. / Cookie を消費して検証する。
		$restored = $consume_method->invoke( $shortcodes );

		$this->assertInstanceOf( \WP_Error::class, $restored );
		$restored_messages = $restored->get_error_messages();
		$this->assertContains( 'New passwords do not match.', $restored_messages );
		$this->assertContains( 'Please enter a password of 8 characters or more.', $restored_messages );

		// Cleanup. / 後始末。
		unset( $_COOKIE['vkbm_profile_errors'] );
	}

	/**
	 * Test that consume_profile_errors_cookie returns null when no cookie is present.
	 * Cookie がない場合に consume_profile_errors_cookie が null を返すことを確認する。
	 */
	public function test_consume_profile_errors_cookie_returns_null_when_empty(): void {
		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$consume_method = new \ReflectionMethod( $shortcodes, 'consume_profile_errors_cookie' );
		$consume_method->setAccessible( true );

		// Ensure no cookie exists. / Cookie が存在しないことを確認。
		unset( $_COOKIE['vkbm_profile_errors'] );

		$result = $consume_method->invoke( $shortcodes );
		$this->assertNull( $result );
	}

	/**
	 * 送信直後だけ警告色と一度きりの送信先を表示し、認証完了は緑のままにする。
	 *
	 * @return void
	 */
	public function test_registration_sent_notice_uses_one_time_email_and_other_notices_stay_green(): void {
		$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
		$set_notice = new \ReflectionMethod( Auth_Shortcodes::class, 'set_verification_notice' );
		$previous_cookies = $_COOKIE;

		try {
			// 送信直後の通知はランダムな鍵だけを Cookie に持たせる。
			$set_notice->invoke( $shortcodes, 'Email sent', 'sent', 'recipient@example.com' );
			$token = $shortcodes->notice_cookies['vkbm_registration_sent_key'];
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', $token );
			$this->assertStringNotContainsString( 'recipient@example.com', implode( '', $shortcodes->notice_cookies ) );
			$_COOKIE = array_map( 'rawurlencode', $shortcodes->notice_cookies );
			$html = $shortcodes->render_login_form();
			$this->assertStringContainsString( 'vkbm-alert__warning', $html );
			$this->assertStringContainsString( 'vkbm-alert__warning vkbm-registration-sent', $html );
			$this->assertStringContainsString( 'role="status" aria-live="off"', $html );
			$this->assertStringContainsString( 'class="vkbm-registration-sent__email" id="vkbm-registration-sent-email"', $html );
			$this->assertStringContainsString( 'recipient@example.com', $html );
			$this->assertStringContainsString( 'id="vkbm-registration-sent" tabindex="-1" aria-describedby=', $html );
			$this->assertStringContainsString( 'メール認証を完了してください', $html );
			$this->assertStringContainsString( 'メール認証後にログインしてください', $html );
			$this->assertStringNotContainsString( '予約はまだ確定していません', $html );
			$this->assertStringContainsString( '<details', $html );
			// 「メールが届かない場合」の案内は問い合わせ案内の1行だけにし、見出しの説明の参照先もその行に付ける。
			$this->assertSame( 1, substr_count( $html, '迷惑メールフォルダ' ) );
			$this->assertSame( 1, substr_count( $html, 'id="vkbm-registration-sent-help"' ) );
			$this->assertMatchesRegularExpression( '/<div class="vkbm-registration-sent__contact">\s*<p id="vkbm-registration-sent-help">[^<]*迷惑メールフォルダ[^<]*<\/p>/u', $html );
			$this->assertFalse( get_transient( 'vkbm_registration_sent_' . hash( 'sha256', $token ) ) );

			// 同じ鍵を戻してもメールは再表示できない。
			$_COOKIE = array_map( 'rawurlencode', $shortcodes->notice_cookies );
			$this->assertStringNotContainsString( 'recipient@example.com', $shortcodes->render_login_form() );

			// 予約ドラフトを引き継ぐ経路だけ予約の手順を表示する。
			$shortcodes->notice_cookies = array();
			$set_notice->invoke( $shortcodes, 'Email sent', 'sent', 'recipient@example.com' );
			$_COOKIE    = array_map( 'rawurlencode', $shortcodes->notice_cookies );
			$booking_html = $shortcodes->render_login_form( array( 'redirect' => home_url( '/reserve/?draft=abc123' ) ) );
			$this->assertStringContainsString( '予約はまだ確定していません', $booking_html );
			$this->assertStringContainsString( 'ログインして予約を確定してください', $booking_html );
			$this->assertStringNotContainsString( 'メール認証を完了してください', $booking_html );

			// 認証完了など既存の通知色は変えない。
			$shortcodes->notice_cookies = array();
			$set_notice->invoke( $shortcodes, 'Email verified' );
			$_COOKIE = array_map( 'rawurlencode', $shortcodes->notice_cookies );
			$verified_html = $shortcodes->render_login_form();
			$this->assertStringContainsString( 'vkbm-alert__success', $verified_html );
			$this->assertStringNotContainsString( 'id="vkbm-registration-sent"', $verified_html );
		} finally {
			$_COOKIE = $previous_cookies;
		}
	}

	/**
	 * 認証後は同じブラウザでも別ブラウザの許可でも再送案内を表示しない。
	 *
	 * @return void
	 */
	public function test_verified_user_does_not_see_resend_grant(): void {
		$previous_get     = $_GET;
		$previous_cookie  = $_COOKIE;
		$previous_server  = $_SERVER;
		$user_id          = $this->factory()->user->create();
		$token            = 'verification-grant-token';
		$grant_token      = 'verification-resend-grant';
		$grant_key        = 'vkbm_resend_grant_' . hash( 'sha256', $grant_token );
		$shortcodes       = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );

		try {
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, hash( 'sha256', $token ) );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, time() + HOUR_IN_SECONDS );
			set_transient( $grant_key, $user_id, 600 );
			$_COOKIE['vkbm_resend_grant'] = $grant_token;
			$this->assertTrue( $shortcodes->has_resend_grant() );

			// 別ブラウザで認証した場合は、残る許可を状態判定で隠す。
			Email_Verification::mark_verified( $user_id );
			$this->assertFalse( $shortcodes->has_resend_grant() );
			$this->assertStringNotContainsString( 'vkbm-auth-form__resend', $shortcodes->render_login_form() );

			// 元の状態に戻し、同じブラウザの認証リンクで許可を破棄する。
			Email_Verification::mark_unverified( $user_id );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, hash( 'sha256', $token ) );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, time() + HOUR_IN_SECONDS );
			$_GET['vkbm_verify_email'] = $token;
			$_SERVER['REQUEST_URI']    = '/?vkbm_verify_email=' . $token;
			$shortcodes->handle_email_verification();
			$this->assertFalse( get_transient( $grant_key ) );
			$this->assertArrayNotHasKey( 'vkbm_resend_grant', $_COOKIE );
			$this->assertFalse( $shortcodes->has_resend_grant() );
			$_COOKIE = array_map( 'rawurlencode', $shortcodes->notice_cookies );
			$html = $shortcodes->render_login_form();
			$this->assertStringContainsString( 'vkbm-alert__success', $html );
			$this->assertStringNotContainsString( 'vkbm-auth-form__resend', $html );
			$this->assertStringNotContainsString( 'メール認証がまだ完了していません', $html );
		} finally {
			delete_transient( $grant_key );
			$_GET    = $previous_get;
			$_COOKIE = $previous_cookie;
			$_SERVER = $previous_server;
		}
	}

	/**
	 * Test that the registration flow stores the email verification token as a SHA-256 hash and never in plain text.
	 * 登録フロー経由でメール認証トークンが SHA-256 ハッシュとして保存され、平文では保存されないことを確認する。
	 */
	public function test_registration_flow_stores_email_verify_token_as_sha256_hash(): void {
		// Snapshot all mutable state up-front so the finally block can restore everything,
		// even if an assertion fails mid-way. / 失敗しても finally で完全復元できるよう状態を先に退避する。
		$original_registration = get_option( 'users_can_register' );
		$repository            = new Settings_Repository();
		$original_settings     = $repository->get_settings();
		$previous_post         = $_POST;
		$previous_server       = $_SERVER;

		// Short-circuit wp_mail so send_verification_email() succeeds without an SMTP server.
		// SMTP サーバなしでも send_verification_email() を成功させるため wp_mail をショートサーキットする。
		$mail_filter = static function () {
			return true;
		};

		try {
			// Ensure registration is enabled for this test. / テスト用にユーザー登録を有効化。
			update_option( 'users_can_register', 1 );

			// Ensure email verification is required so the token is generated.
			// メール認証を必須化し、トークン生成パスを通す。
			$settings = $original_settings;
			$settings['registration_email_verification_enabled'] = true;
			$repository->update_settings( $settings );

			add_filter( 'pre_wp_mail', $mail_filter );

			// Simulate a POST registration request with valid data. / 正しい登録 POST を再現する。
			$user_login                = 'verify_hash_flow_user';
			$user_email                = 'verify_hash_flow_user@example.com';
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [
				'vkbm_registration_form'  => '1',
				'vkbm_registration_nonce' => wp_create_nonce( 'vkbm_registration_form' ),
				'user_login'              => $user_login,
				'user_email'              => $user_email,
				'user_pass'               => 'password123',
				'user_pass_confirm'       => 'password123',
				'kana_name'               => 'たろう',
				'redirect_to'             => home_url( '/reserve/?draft=abc123#old-place' ),
				'phone_number'            => '090-0000-0000',
				// Default settings ship with a non-empty terms of service, so the
				// registration handler requires explicit agreement to succeed.
				// デフォルト設定には利用規約が含まれるため、登録成功には同意が必須。
				'vkbm_agree_terms_of_service' => '1',
				'vkbm_agree_privacy_policy'   => '1',
			];

			$service = new Settings_Service( $repository, new Settings_Sanitizer() );
			// Use the testable subclass so the trailing redirect_and_exit() does not terminate the test.
			// 末尾の redirect_and_exit() でテストプロセスを終了させないよう testable サブクラスを使う。
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			// Run the actual registration handler (handle_form_submission -> process_registration_request).
			// 実際の登録ハンドラを走らせる。
			$shortcodes->handle_form_submission();

			// The user must have been created. / ユーザーが実際に作成されていることを確認する。
			$user = get_user_by( 'email', $user_email );
			$this->assertInstanceOf( \WP_User::class, $user, 'Registration flow should have created the user.' );

			// A redirect to the login page should have been requested. / ログインページへのリダイレクトが要求されているはず。
			$this->assertNotNull( $shortcodes->last_redirect_url );
			$this->assertStringEndsWith( '#vkbm-registration-sent', $shortcodes->last_redirect_url );
			$this->assertStringContainsString( 'draft=abc123', $shortcodes->last_redirect_url );
			$this->assertStringNotContainsString( '#old-place', $shortcodes->last_redirect_url );
			$this->assertStringNotContainsString( $user_email, $shortcodes->last_redirect_url );
			$this->assertSame( 'sent', $shortcodes->notice_cookies['vkbm_verification_notice_type'] );
			$this->assertStringNotContainsString( $user_email, implode( '', $shortcodes->notice_cookies ) );
			$this->assertTrue( $shortcodes->has_resend_grant() );

			// The hash meta must be a 64-char lowercase hex SHA-256 digest.
			// ハッシュメタが 64 文字の小文字 hex で保存されていることを確認する。
			$stored_hash = get_user_meta( $user->ID, 'vkbm_email_verify_token_hash', true );
			$this->assertIsString( $stored_hash );
			$this->assertSame(
				1,
				preg_match( '/^[0-9a-f]{64}$/', (string) $stored_hash ),
				'Stored token meta must be a SHA-256 hex digest.'
			);

			// The legacy plain-text meta key must not be present after registration.
			// 登録後、旧仕様の平文メタキーが残っていないことを確認する。
			$this->assertSame( '', (string) get_user_meta( $user->ID, 'vkbm_email_verify_token', true ) );

			// The email verification flag must be 0 (waiting for verification).
			// メール認証フラグが 0（未認証）になっていることを確認する。
			$this->assertSame( '0', (string) get_user_meta( $user->ID, 'vkbm_email_verified', true ) );
		} finally {
			// Restore every mutated piece of state regardless of assertion success or failure.
			// アサート成功・失敗にかかわらず、変更した状態を全て元に戻す。
			remove_filter( 'pre_wp_mail', $mail_filter );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			update_option( 'users_can_register', $original_registration );
			$repository->update_settings( $original_settings );
		}
	}

	/**
	 * #510: send_verification_email() がメールログへ種類「registration_confirmation」を
	 * 付けて記録すること、メールログ無効時は記録しないことを確認する。
	 */
	public function test_send_verification_email_records_type_in_email_log(): void {
		$repository        = new Settings_Repository();
		$original_settings = $repository->get_settings();

		$test_cases = array(
			array(
				'test_condition_name' => 'メールログ有効・送信成功 => type=registration_confirmation で記録される（正常系）',
				'email_log_enabled'   => true,
				'mail_result'         => true,
				'expected_log_count'  => 1,
				'expected_status'     => \VKBookingManager\Admin\Email_Log_Repository::STATUS_SENT,
			),
			array(
				'test_condition_name' => 'メールログ有効・送信失敗 => failed で記録される（異常系）',
				'email_log_enabled'   => true,
				'mail_result'         => false,
				'expected_log_count'  => 1,
				'expected_status'     => \VKBookingManager\Admin\Email_Log_Repository::STATUS_FAILED,
			),
			array(
				'test_condition_name' => 'メールログ無効 => 記録されない（境界値）',
				'email_log_enabled'   => false,
				'mail_result'         => true,
				'expected_log_count'  => 0,
				'expected_status'     => null,
			),
		);

		try {
			$log_repository = new \VKBookingManager\Admin\Email_Log_Repository();

			foreach ( $test_cases as $case ) {
				$log_repository->clear_logs();

				$settings                       = $original_settings;
				$settings['email_log_enabled']  = $case['email_log_enabled'];
				$repository->update_settings( $settings );

				$mail_result = $case['mail_result'];
				$mail_filter = static function () use ( $mail_result ) {
					if ( $mail_result ) {
						return true;
					}
					do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'Simulated SMTP failure' ) );
					return false;
				};
				add_filter( 'pre_wp_mail', $mail_filter );

				$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
				$shortcodes = new Auth_Shortcodes( $service );
				$method     = new \ReflectionMethod( $shortcodes, 'send_verification_email' );
				$method->setAccessible( true );
				$method->invoke( $shortcodes, 'verify_type_user@example.com', '', 'dummy-token' );

				remove_filter( 'pre_wp_mail', $mail_filter );

				$logs = $log_repository->get_logs();
				$this->assertCount( $case['expected_log_count'], $logs, $case['test_condition_name'] );

				if ( $case['expected_log_count'] > 0 ) {
					$this->assertSame( 'registration_confirmation', $logs[0]['type'], $case['test_condition_name'] );
					$this->assertSame( $case['expected_status'], $logs[0]['status'], $case['test_condition_name'] );
				}
			}
		} finally {
			$repository->update_settings( $original_settings );
			( new \VKBookingManager\Admin\Email_Log_Repository() )->clear_logs();
		}
	}

	/**
	 * #646: ログイン中の本人が確認リンクを開いたときは、結果をプロフィール画面で伝えること。
	 * ログインしていないとき・他人のリンクのときは、従来どおりログイン画面へ転送すること。
	 *
	 * @return void
	 */
	public function test_handle_email_verification(): void {
		$previous_cookie   = $_COOKIE;
		$previous_user     = get_current_user_id();
		$previous_get      = $_GET;
		$previous_server   = $_SERVER;
		$original_settings = ( new Settings_Repository() )->get_settings();

		$test_cases = array(
			array(
				'test_condition_name' => 'issue #1352・#646: 認証不要設定でログイン中の本人が有効なリンクを開いた場合 => 認証済みにし、プロフィール画面で完了を伝える',
				'conditions'          => array(
					'logged_in_as'          => 'owner',
					'link'                  => 'valid',
					'verification_required' => false,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_VERIFIED,
					'auth_mode'           => 'profile',
					'profile_notice'      => 'Email address verification has been completed.',
					'profile_errors'      => array(),
					'verification_notice' => false,
				),
			),
			array(
				'test_condition_name' => 'ログイン中の本人が有効なリンクを開いた場合 => 認証済みにし、プロフィール画面で完了を伝える',
				'conditions'          => array(
					'logged_in_as'          => 'owner',
					'link'                  => 'valid',
					'verification_required' => true,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_VERIFIED,
					'auth_mode'           => 'profile',
					'profile_notice'      => 'Email address verification has been completed.',
					'profile_errors'      => array(),
					'verification_notice' => false,
				),
			),
			array(
				'test_condition_name' => 'ログイン中の本人が期限切れのリンクを開いた場合 => 未認証のまま、プロフィール画面で期限切れと再送方法を伝える',
				'conditions'          => array(
					'logged_in_as'          => 'owner',
					'link'                  => 'expired',
					'verification_required' => true,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_UNVERIFIED,
					'auth_mode'           => 'profile',
					'profile_notice'      => '',
					'profile_errors'      => array( 'The confirmation link has expired.', 'The next time you log in, you can resend it from the login screen.' ),
					'verification_notice' => false,
				),
			),
			array(
				'test_condition_name' => 'ログイン中の本人が期限切れのリンクを開き、メール認証が不要の設定の場合 => 再送方法は伝えない',
				'conditions'          => array(
					'logged_in_as'          => 'owner',
					'link'                  => 'expired',
					'verification_required' => false,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_UNVERIFIED,
					'auth_mode'           => 'profile',
					'profile_notice'      => '',
					'profile_errors'      => array( 'The confirmation link has expired.' ),
					'verification_notice' => false,
				),
			),
			array(
				'test_condition_name' => 'ログイン中に無効なリンクを開いた場合 => プロフィール画面で無効なリンクだと伝える',
				'conditions'          => array(
					'logged_in_as'          => 'owner',
					'link'                  => 'unknown',
					'verification_required' => true,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_UNVERIFIED,
					'auth_mode'           => 'profile',
					'profile_notice'      => '',
					'profile_errors'      => array( 'Invalid verification link.', 'The next time you log in, you can resend it from the login screen.' ),
					'verification_notice' => false,
				),
			),
			array(
				'test_condition_name' => 'ログインしていない人が有効なリンクを開いた場合 => 従来どおり認証済みにしてログイン画面へ転送する',
				'conditions'          => array(
					'logged_in_as'          => 'nobody',
					'link'                  => 'valid',
					'verification_required' => true,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_VERIFIED,
					'auth_mode'           => 'login',
					'profile_notice'      => '',
					'profile_errors'      => array(),
					'verification_notice' => true,
				),
			),
			array(
				'test_condition_name' => '別の利用者がログイン中に有効なリンクを開いた場合 => 従来どおりリンクの持ち主を認証済みにしてログイン画面へ転送する',
				'conditions'          => array(
					'logged_in_as'          => 'other',
					'link'                  => 'valid',
					'verification_required' => true,
				),
				'expected'            => array(
					'status'              => Email_Verification::STATUS_VERIFIED,
					'auth_mode'           => 'login',
					'profile_notice'      => '',
					'profile_errors'      => array(),
					'verification_notice' => true,
				),
			),
		);

		try {
			foreach ( $test_cases as $index => $case ) {
				$conditions = $case['conditions'];
				$expected   = $case['expected'];
				$name       = $case['test_condition_name'];

				// メールアドレスを変えて確認待ちになった利用者と、確認リンクを用意する。
				$owner_id = $this->factory()->user->create( array( 'user_login' => 'verify646_owner_' . $index ) );
				$other_id = $this->factory()->user->create( array( 'user_login' => 'verify646_other_' . $index ) );
				$token    = 'verify646-token-' . $index . '-' . wp_generate_password( 12, false );
				update_user_meta( $owner_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
				update_user_meta( $owner_id, Email_Verification::META_TOKEN_HASH, hash( 'sha256', $token ) );
				update_user_meta( $owner_id, Email_Verification::META_TOKEN_EXPIRES, 'expired' === $conditions['link'] ? time() - 60 : time() + HOUR_IN_SECONDS );
				$this->set_email_verification_required( $conditions['verification_required'] );

				$logged_in_ids = array(
					'owner'  => $owner_id,
					'other'  => $other_id,
					'nobody' => 0,
				);
				wp_set_current_user( $logged_in_ids[ $conditions['logged_in_as'] ] );

				// 確認メールのリンクを開いたリクエストを再現する。
				$opened_token           = 'unknown' === $conditions['link'] ? 'unknown-token-' . $index : $token;
				$_GET                   = array( 'vkbm_verify_email' => $opened_token );
				$_SERVER['REQUEST_URI'] = '/booking/?vkbm_verify_email=' . rawurlencode( $opened_token );

				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->handle_email_verification();

				// 認証状態と転送先を確認する。
				$this->assertSame( $expected['status'], Email_Verification::get_status( $owner_id ), $name );
				$this->assertNotNull( $shortcodes->last_redirect_url, $name );
				$query = array();
				wp_parse_str( (string) wp_parse_url( (string) $shortcodes->last_redirect_url, PHP_URL_QUERY ), $query );
				$this->assertSame( $expected['auth_mode'], $query['vkbm_auth'] ?? '', $name );
				$this->assertArrayNotHasKey( 'vkbm_verify_email', $query, $name );

				// プロフィール画面の通知・エラーと、ログイン画面向けの通知を確認する。
				// 期待値は英文で持ち、読み込んだ翻訳に通してから比べる。
				$expected_notice = '' === $expected['profile_notice'] ? '' : __( $expected['profile_notice'], 'vk-booking-manager' );
				$this->assertSame( $expected_notice, $shortcodes->notice_cookies['vkbm_profile_notice'] ?? '', $name );
				$error_json      = $shortcodes->notice_cookies['vkbm_profile_errors'] ?? '';
				$expected_errors = array();
				if ( ! empty( $expected['profile_errors'] ) ) {
					$parts = array();
					foreach ( $expected['profile_errors'] as $text ) {
						$parts[] = __( $text, 'vk-booking-manager' );
					}
					$expected_errors = array( implode( ' ', $parts ) );
				}
				$this->assertSame( $expected_errors, '' === $error_json ? array() : json_decode( $error_json, true ), $name );
				$this->assertSame( $expected['verification_notice'], isset( $shortcodes->notice_cookies['vkbm_verification_notice'] ), $name );
				if ( '' !== $expected['profile_notice'] ) {
					// #1352: 確認完了の通知をプロフィール画面にも描画する。
					$_COOKIE = array( 'vkbm_profile_notice' => rawurlencode( $shortcodes->notice_cookies['vkbm_profile_notice'] ) );
					$html = ( new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) ) )->render_profile_form();
					$this->assertStringContainsString( 'vkbm-alert__success', $html, $name );
					$this->assertStringContainsString( $expected_notice, $html, $name );
					$_COOKIE = $previous_cookie;
				}

			}
		} finally {
			( new Settings_Repository() )->update_settings( $original_settings );
			$_COOKIE = $previous_cookie;
			wp_set_current_user( $previous_user );
			$_GET    = $previous_get;
			$_SERVER = $previous_server;
		}
	}

	/**
	 * Test that handle_email_verification cleans up the legacy plain-text token meta as well.
	 * 認証完了時に旧仕様の平文トークンメタも一緒に掃除されることを確認する。
	 */
	public function test_handle_email_verification_purges_legacy_plain_token_meta(): void {
		// Create a user with both the new hash meta and the legacy plain-text meta.
		// 新ハッシュメタと旧平文メタの両方を持つユーザーを作成する。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'verify_purge_user',
				'user_email' => 'verify_purge_user@example.com',
			]
		);

		$raw_token = 'purge-token-' . wp_generate_password( 16, false );
		update_user_meta( $user_id, 'vkbm_email_verified', '0' );
		update_user_meta( $user_id, 'vkbm_email_verify_token_hash', hash( 'sha256', $raw_token ) );
		update_user_meta( $user_id, 'vkbm_email_verify_expires', time() + DAY_IN_SECONDS );
		// Simulate a leftover plain-text token from before the migration.
		// ハッシュ化前の旧仕様で残った平文トークンを再現する。
		update_user_meta( $user_id, 'vkbm_email_verify_token', $raw_token );

		// Snapshot globals so we can restore them after the test. / グローバルの状態を退避。
		$previous_get    = $_GET;
		$previous_server = $_SERVER;

		// Simulate the email verification request carrying the raw token.
		// 生トークンを持ったメール認証リクエストを再現する。
		$_GET                   = [ 'vkbm_verify_email' => $raw_token ];
		$_SERVER['REQUEST_URI'] = '/?vkbm_verify_email=' . rawurlencode( $raw_token );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Testable_Auth_Shortcodes( $service );

		$shortcodes->handle_email_verification();

		// Both meta keys must be removed after successful verification.
		// 認証完了後、新旧両方のメタキーが削除されていること。
		$this->assertSame( '1', (string) get_user_meta( $user_id, 'vkbm_email_verified', true ) );
		$this->assertSame( '', (string) get_user_meta( $user_id, 'vkbm_email_verify_token_hash', true ) );
		$this->assertSame( '', (string) get_user_meta( $user_id, 'vkbm_email_verify_token', true ) );
		$this->assertSame( '', (string) get_user_meta( $user_id, 'vkbm_email_verify_expires', true ) );

		// Restore globals. / グローバルを復元する。
		$_GET    = $previous_get;
		$_SERVER = $previous_server;
	}

	/**
	 * Test that handle_email_verification accepts a raw token whose SHA-256 hash matches user meta.
	 * 生トークンの SHA-256 ハッシュとユーザーメタが一致した場合に認証が成功することを確認する。
	 */
	public function test_handle_email_verification_succeeds_with_hashed_token_lookup(): void {
		// Create a user that is awaiting email verification.
		// メール認証待ちのユーザーを作成する。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'verify_lookup_user',
				'user_email' => 'verify_lookup_user@example.com',
			]
		);

		// Seed verification metadata with a hash stored under the new key.
		// 新キーにハッシュとして認証メタデータを保存する。
		$raw_token = 'lookup-token-' . wp_generate_password( 16, false );
		update_user_meta( $user_id, 'vkbm_email_verified', '0' );
		update_user_meta( $user_id, 'vkbm_email_verify_token_hash', hash( 'sha256', $raw_token ) );
		update_user_meta( $user_id, 'vkbm_email_verify_expires', time() + DAY_IN_SECONDS );

		// Snapshot globals so we can restore them after the test.
		// テスト後に復元できるようにグローバルを退避する。
		$previous_get    = $_GET;
		$previous_server = $_SERVER;

		// Simulate the email verification request carrying the raw token.
		// 生トークンを持ったメール認証リクエストを再現する。
		$_GET                  = [ 'vkbm_verify_email' => $raw_token ];
		$_SERVER['REQUEST_URI'] = '/?vkbm_verify_email=' . rawurlencode( $raw_token );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Testable_Auth_Shortcodes( $service );

		// Run the verification handler. / 認証ハンドラを実行する。
		$shortcodes->handle_email_verification();

		// The user should now be marked as verified, and the hash meta should be removed.
		// ユーザーが認証済みになり、ハッシュメタは削除される。
		$this->assertSame( '1', (string) get_user_meta( $user_id, 'vkbm_email_verified', true ) );
		$this->assertSame( '', (string) get_user_meta( $user_id, 'vkbm_email_verify_token_hash', true ) );
		$this->assertSame( '', (string) get_user_meta( $user_id, 'vkbm_email_verify_expires', true ) );

		// A redirect should have been triggered. / リダイレクトが試行されたことを確認する。
		$this->assertNotNull( $shortcodes->last_redirect_url );

		// Restore globals. / グローバルを復元する。
		$_GET    = $previous_get;
		$_SERVER = $previous_server;
	}

	/**
	 * 固定ページでメール認証した後も、予約の一時データへの参照を保持する。
	 *
	 * @return void
	 */
	public function test_handle_email_verification_keeps_draft_on_page(): void {
		$previous_get    = $_GET;
		$previous_server = $_SERVER;
		$previous_post   = $GLOBALS['post'] ?? null;

		try {
			$page_id = $this->factory()->post->create(
				array(
					'post_type' => 'page',
					'post_name' => 'reserve',
				)
			);
			$this->go_to( get_permalink( $page_id ) );
			$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

			$test_cases = array(
				array(
					'name'     => '予約の一時データあり',
					'draft'    => 'abc123',
					'expected' => 'abc123',
				),
				array(
					'name'     => '予約の一時データなし',
					'draft'    => null,
					'expected' => null,
				),
				array(
					'name'     => '不正な予約トークン',
					'draft'    => 'abc/123',
					'expected' => null,
				),
				array(
					'name'     => '末尾改行のある予約トークン',
					'draft'    => "abc123\n",
					'expected' => null,
				),
			);

			foreach ( $test_cases as $index => $case ) {
				// 認証待ちの利用者と有効なリンクを用意する。
				$user_id = $this->factory()->user->create( array( 'user_login' => 'draft_verify_' . $index ) );
				$token   = 'draft-verify-' . $index;
				update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
				update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, hash( 'sha256', $token ) );
				update_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, time() + DAY_IN_SECONDS );

				$_GET = array(
					'vkbm_verify_email' => $token,
					'unrelated'         => 'discard',
				);
				if ( null !== $case['draft'] ) {
					$_GET['draft'] = $case['draft'];
				}
				$_SERVER['REQUEST_URI'] = '/reserve/?' . http_build_query( $_GET );

				// 認証後の移動先に必要な値だけが残ることを確認する。
				$shortcodes = new Testable_Auth_Shortcodes( $service );
				$shortcodes->handle_email_verification();
				$query = array();
				parse_str( (string) wp_parse_url( $shortcodes->last_redirect_url, PHP_URL_QUERY ), $query );
				$this->assertSame( '1', (string) get_user_meta( $user_id, Email_Verification::META_STATUS, true ), $case['name'] );
				$this->assertSame( $case['expected'], $query['draft'] ?? null, $case['name'] );
				$this->assertSame( 'login', $query['vkbm_auth'] ?? null, $case['name'] );
				$this->assertArrayNotHasKey( 'unrelated', $query, $case['name'] );
				if ( null === $case['draft'] ) {
					$this->assertSame( add_query_arg( 'vkbm_auth', 'login', get_permalink( $page_id ) ), $shortcodes->last_redirect_url, $case['name'] );
				}
			}
		} finally {
			$_GET            = $previous_get;
			$_SERVER         = $previous_server;
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の固定ページに戻す。
		}
	}

	/**
	 * 固定ページのログイン・再送フォームの送信先に予約トークンを残す。
	 *
	 * @return void
	 */
	public function test_render_login_form_keeps_draft_in_action(): void {
		$previous_get    = $_GET;
		$previous_post   = $GLOBALS['post'] ?? null;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		try {
			$page_id = $this->factory()->post->create(
				array(
					'post_type' => 'page',
					'post_name' => 'reserve',
				)
			);
			$this->go_to( get_permalink( $page_id ) );
			$_GET                   = array( 'draft' => 'abc123' );
			$_SERVER['REQUEST_URI'] = '/reserve/?draft=abc123';
			$_COOKIE['vkbm_resend_grant'] = 'form-action-grant';
			$user_id = $this->factory()->user->create();
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', 'form-action-grant' ), $user_id, 600 );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );
			$html       = html_entity_decode( $shortcodes->render_login_form(), ENT_QUOTES );

			// 両フォームが同じ送信先を使い、予約トークンを落とさないことを確認する。
			$this->assertMatchesRegularExpression( '#class="vkbm-auth-form__resend"[^>]*action="[^"]*draft=abc123#', $html );
			$this->assertMatchesRegularExpression( '#class="vkbm-auth-form"[^>]*action="[^"]*draft=abc123#', $html );
		} finally {
			$_GET            = $previous_get;
			$_SERVER         = $previous_server;
			$_COOKIE         = $previous_cookie;
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の固定ページに戻す。
		}
	}

	/**
	 * 固定ページのログインフォームで、既定の移動先に有効な予約トークンだけを残す。
	 *
	 * @return void
	 */
	public function test_render_login_form_keeps_draft_in_default_redirect(): void {
		$previous_get    = $_GET;
		$previous_post   = $GLOBALS['post'] ?? null;
		$previous_server = $_SERVER;

		try {
			$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
			$this->go_to( get_permalink( $page_id ) );
			$page_url = get_permalink( $page_id );
			$service  = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

			$test_cases = array(
				array(
					'name'     => '既定値と有効な予約トークン',
					'draft'    => 'abc123',
					'atts'     => array(),
					'expected' => add_query_arg( 'draft', 'abc123', $page_url ),
				),
				array(
					'name'     => '明示した移動先',
					'draft'    => 'abc123',
					'atts'     => array( 'redirect' => home_url( '/chosen/' ) ),
					'expected' => home_url( '/chosen/' ),
				),
				array(
					'name'     => '予約トークンなし',
					'draft'    => null,
					'atts'     => array(),
					'expected' => $page_url,
				),
				array(
					'name'     => '不正な予約トークン',
					'draft'    => 'abc/123',
					'atts'     => array(),
					'expected' => $page_url,
				),
				array(
					'name'     => '末尾改行のある予約トークン',
					'draft'    => "abc123\n",
					'atts'     => array(),
					'expected' => $page_url,
				),
			);

			foreach ( $test_cases as $case ) {
				// 固定ページのパーマリンクにクエリがない状態でフォームを描画する。
				$_GET                   = null === $case['draft'] ? array() : array( 'draft' => $case['draft'] );
				$_SERVER['REQUEST_URI'] = '/reserve/?' . http_build_query( $_GET );
				$shortcodes             = new Testable_Auth_Shortcodes( $service );
				$html                   = html_entity_decode( $shortcodes->render_login_form( $case['atts'] ), ENT_QUOTES );

				$this->assertStringContainsString( 'name="redirect_to" value="' . $case['expected'] . '"', $html, $case['name'] );
			}
		} finally {
			$_GET            = $previous_get;
			$_SERVER         = $previous_server;
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の固定ページに戻す。
		}
	}

	/**
	 * 固定ページの登録フォームで、既定の移動先に有効な予約トークンだけを残す。
	 *
	 * @return void
	 */
	public function test_render_registration_form_keeps_draft_in_default_redirect(): void {
		$previous_get    = $_GET;
		$previous_post   = $GLOBALS['post'] ?? null;
		$previous_server = $_SERVER;

		try {
			update_option( 'users_can_register', 1 );
			$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
			$this->go_to( get_permalink( $page_id ) );
			$page_url = get_permalink( $page_id );
			$service  = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

			$test_cases = array(
				array(
					'name'     => '既定値と有効な予約トークン',
					'draft'    => 'abc123',
					'atts'     => array(),
					'expected' => add_query_arg( 'draft', 'abc123', $page_url ),
				),
				array(
					'name'     => '明示した移動先',
					'draft'    => 'abc123',
					'atts'     => array( 'redirect' => home_url( '/chosen/' ) ),
					'expected' => home_url( '/chosen/' ),
				),
				array(
					'name'     => '予約トークンなし',
					'draft'    => null,
					'atts'     => array(),
					'expected' => $page_url,
				),
				array(
					'name'     => '不正な予約トークン',
					'draft'    => 'abc/123',
					'atts'     => array(),
					'expected' => $page_url,
				),
			);

			foreach ( $test_cases as $case ) {
				// 固定ページのパーマリンクにクエリがない状態でフォームを描画する。
				$_GET                   = null === $case['draft'] ? array() : array( 'draft' => $case['draft'] );
				$_SERVER['REQUEST_URI'] = '/reserve/?' . http_build_query( $_GET );
				$shortcodes             = new Testable_Auth_Shortcodes( $service );
				$html                   = html_entity_decode( $shortcodes->render_registration_form( $case['atts'] ), ENT_QUOTES );

				$this->assertStringContainsString( 'name="redirect_to" value="' . $case['expected'] . '"', $html, $case['name'] );
			}
		} finally {
			$_GET            = $previous_get;
			$_SERVER         = $previous_server;
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の固定ページに戻す。
		}
	}

	/**
	 * 固定ページの登録フォームで、有効な予約トークンだけを送信先に残す。
	 *
	 * @return void
	 */
	public function test_render_registration_form_keeps_draft_in_action(): void {
		$previous_get    = $_GET;
		$previous_post   = $GLOBALS['post'] ?? null;
		$previous_server = $_SERVER;

		try {
			update_option( 'users_can_register', 1 );
			$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
			$this->go_to( get_permalink( $page_id ) );
			$page_url = get_permalink( $page_id );
			$service  = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );

			$test_cases = array(
				array(
					'name'     => '有効な予約トークン',
					'draft'    => 'abc123',
					'expected' => add_query_arg( 'draft', 'abc123', add_query_arg( 'vkbm_auth', 'register', $page_url ) ),
				),
				array(
					'name'     => '予約トークンなし',
					'draft'    => null,
					'expected' => add_query_arg( 'vkbm_auth', 'register', $page_url ),
				),
				array(
					'name'     => '不正な予約トークン',
					'draft'    => 'abc/123',
					'expected' => add_query_arg( 'vkbm_auth', 'register', $page_url ),
				),
			);

			foreach ( $test_cases as $case ) {
				// POST 後の再描画で参照する送信先を、リクエストの予約トークンごとに検証する。
				$_GET                   = null === $case['draft'] ? array() : array( 'draft' => $case['draft'] );
				$_SERVER['REQUEST_URI'] = '/reserve/?' . http_build_query( $_GET );
				$shortcodes             = new Testable_Auth_Shortcodes( $service );
				$html                   = html_entity_decode( $shortcodes->render_registration_form(), ENT_QUOTES );

				$this->assertStringContainsString( 'id="vkbm-provider-register-form" class="vkbm-auth-form" method="post" action="' . $case['expected'] . '"', $html, $case['name'] );
			}
		} finally {
			$_GET            = $previous_get;
			$_SERVER         = $previous_server;
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の固定ページに戻す。
		}
	}

	/**
	 * REST 描画時はリクエストの GET に予約トークンがなくても、渡された送信先から保持する。
	 *
	 * @return void
	 */
	public function test_render_login_form_keeps_action_url_draft_without_request_draft(): void {
		$previous_get    = $_GET;
		$previous_cookie = $_COOKIE;

		try {
			$_GET = array();
			$_COOKIE['vkbm_resend_grant'] = 'rest-form-grant';
			$user_id = $this->factory()->user->create();
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', 'rest-form-grant' ), $user_id, 600 );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );
			$html       = html_entity_decode(
				$shortcodes->render_login_form( array( 'action_url' => home_url( '/reserve/?draft=abc123' ) ) ),
				ENT_QUOTES
			);

			// ログインと再送が同じ予約ページへ戻ることを確かめる。
			$this->assertMatchesRegularExpression( '#class="vkbm-auth-form__resend"[^>]*action="[^"]*draft=abc123#', $html );
			$this->assertMatchesRegularExpression( '#class="vkbm-auth-form"[^>]*action="[^"]*draft=abc123#', $html );
		} finally {
			$_GET    = $previous_get;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * Test that handle_email_verification rejects a token whose hash is not stored anywhere.
	 * ハッシュが保存されていないトークンでは認証が成立しないことを確認する。
	 */
	public function test_handle_email_verification_rejects_unknown_token(): void {
		// Create a user that is awaiting email verification with a known hash.
		// 既知のハッシュを持つメール認証待ちユーザーを作成する。
		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'verify_reject_user',
				'user_email' => 'verify_reject_user@example.com',
			]
		);

		$stored_raw = 'stored-token-value';
		update_user_meta( $user_id, 'vkbm_email_verified', '0' );
		update_user_meta( $user_id, 'vkbm_email_verify_token_hash', hash( 'sha256', $stored_raw ) );
		update_user_meta( $user_id, 'vkbm_email_verify_expires', time() + DAY_IN_SECONDS );

		// Snapshot globals so we can restore them after the test.
		// テスト後に復元できるようにグローバルを退避する。
		$previous_get    = $_GET;
		$previous_server = $_SERVER;

		// Simulate the email verification request with an unrelated token value.
		// 関係のないトークンでメール認証リクエストを再現する。
		$bogus_token            = 'bogus-token-value';
		$_GET                   = [ 'vkbm_verify_email' => $bogus_token ];
		$_SERVER['REQUEST_URI'] = '/?vkbm_verify_email=' . rawurlencode( $bogus_token );

		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Testable_Auth_Shortcodes( $service );

		// Run the verification handler. / 認証ハンドラを実行する。
		$shortcodes->handle_email_verification();

		// The user must remain unverified and the hash meta must be retained.
		// ユーザーは未認証のままで、ハッシュメタも保持されているはず。
		$this->assertSame( '0', (string) get_user_meta( $user_id, 'vkbm_email_verified', true ) );
		$this->assertSame( hash( 'sha256', $stored_raw ), get_user_meta( $user_id, 'vkbm_email_verify_token_hash', true ) );

		// No redirect should have been triggered. / リダイレクトは行われない。
		$this->assertNull( $shortcodes->last_redirect_url );

		// Restore globals. / グローバルを復元する。
		$_GET    = $previous_get;
		$_SERVER = $previous_server;
	}

	/**
	 * ログイン判定（issue #507）: 4つの保存状態 × メール認証必須設定のオン/オフ。
	 * 正しいパスワードでログインを試み、Email_Verification::is_login_allowed() の
	 * 結果どおりに許可・拒否されることを、リダイレクトの有無で検証する。
	 */
	public function test_process_login_request_respects_email_verification_status(): void {
		$repository         = new Settings_Repository();
		$original_settings  = $repository->get_settings();
		$previous_post      = $_POST;
		$previous_server    = $_SERVER;
		$previous_cookie    = $_COOKIE;
		$password           = 'CorrectPass123!';

		$test_cases = [
			[
				'test_condition_name'    => '状態が保存されていない（旧ユーザー）かつ設定オンの場合 => ログイン許可',
				'status'                 => null,
				'verification_required'  => true,
				'expect_login'           => true,
				'expect_resend_grant'    => false,
			],
			[
				'test_condition_name'    => '状態 "1"（メールで認証済み）かつ設定オンの場合 => ログイン許可',
				'status'                 => Email_Verification::STATUS_VERIFIED,
				'verification_required'  => true,
				'expect_login'           => true,
				'expect_resend_grant'    => false,
			],
			[
				'test_condition_name'    => '状態 "manual"（手動承認）かつ設定オンの場合 => ログイン許可',
				'status'                 => Email_Verification::STATUS_MANUAL,
				'verification_required'  => true,
				'expect_login'           => true,
				'expect_resend_grant'    => false,
			],
			[
				'test_condition_name'    => '状態 "0"（未認証）かつ設定オンの場合 => ログイン拒否・再送許可を発行',
				'status'                 => Email_Verification::STATUS_UNVERIFIED,
				'verification_required'  => true,
				'expect_login'           => false,
				'expect_resend_grant'    => true,
			],
			[
				'test_condition_name'    => '状態 "0"（未認証）かつ設定オフの場合（論点1） => ログイン許可',
				'status'                 => Email_Verification::STATUS_UNVERIFIED,
				'verification_required'  => false,
				'expect_login'           => true,
				'expect_resend_grant'    => false,
			],
		];

		try {
			foreach ( $test_cases as $index => $case ) {
				$settings                                             = $original_settings;
				$settings['registration_email_verification_enabled'] = $case['verification_required'];
				$repository->update_settings( $settings );

				$user_login = 'login_state_user_' . $index;
				$user_id    = wp_insert_user(
					[
						'user_login' => $user_login,
						'user_email' => $user_login . '@example.com',
						'user_pass'  => $password,
					]
				);
				$this->assertIsInt( $user_id, $case['test_condition_name'] );

				if ( null !== $case['status'] ) {
					update_user_meta( $user_id, Email_Verification::META_STATUS, $case['status'] );
				}

				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_COOKIE                   = [];
				$_POST                     = [
					'vkbm_login_form'  => '1',
					'vkbm_login_nonce' => wp_create_nonce( 'vkbm_login_form' ),
					'log'              => $user_login,
					'pwd'              => $password,
				];

				$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
				$shortcodes = new Testable_Auth_Shortcodes( $service );
				// issue #519: 未認証の判定は authenticate フィルタで行うため、フィルタを登録する。
				$shortcodes->register();
				$shortcodes->handle_form_submission();

				if ( $case['expect_login'] ) {
					$this->assertNotNull( $shortcodes->last_redirect_url, $case['test_condition_name'] );
				} else {
					$this->assertNull( $shortcodes->last_redirect_url, $case['test_condition_name'] );
				}

				$this->assertSame(
					$case['expect_resend_grant'],
					$shortcodes->has_resend_grant(),
					$case['test_condition_name']
				);

				wp_delete_user( $user_id );
			}
		} finally {
			$repository->update_settings( $original_settings );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 再送許可の発行条件（issue #507）: パスワードを間違えた場合は再送許可を発行しないこと
	 * （#194 と同じ観点。存在確認に使われないようにする）。
	 */
	public function test_resend_grant_is_not_issued_on_wrong_password(): void {
		$repository        = new Settings_Repository();
		$original_settings = $repository->get_settings();
		$previous_post     = $_POST;
		$previous_server   = $_SERVER;
		$previous_cookie   = $_COOKIE;

		try {
			$settings                                             = $original_settings;
			$settings['registration_email_verification_enabled'] = true;
			$repository->update_settings( $settings );

			$user_login = 'wrong_password_user';
			$user_id    = wp_insert_user(
				[
					'user_login' => $user_login,
					'user_email' => $user_login . '@example.com',
					'user_pass'  => 'CorrectPass123!',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_COOKIE                   = [];
			$_POST                     = [
				'vkbm_login_form'  => '1',
				'vkbm_login_nonce' => wp_create_nonce( 'vkbm_login_form' ),
				'log'              => $user_login,
				'pwd'              => 'WrongPassword!',
			];

			$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );
			$shortcodes->register();
			$shortcodes->handle_form_submission();

			$this->assertNull( $shortcodes->last_redirect_url );
			$this->assertFalse( $shortcodes->has_resend_grant(), 'パスワードを間違えた場合は再送許可を発行しない' );

			wp_delete_user( $user_id );
		} finally {
			$repository->update_settings( $original_settings );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 再送処理（issue #507）: 使い捨て許可で再送すると、新しいトークンに置き換わり
	 * （古いリンクが無効化され）、許可は消費されて再度は使えなくなること。
	 */
	public function test_process_resend_verification_request_rotates_token_and_consumes_grant(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		$mail_filter = static function () {
			return true;
		};

		try {
			add_filter( 'pre_wp_mail', $mail_filter );

			$user_id = $this->factory()->user->create(
				[
					'user_login' => 'resend_rotate_user',
					'user_email' => 'resend_rotate_user@example.com',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
			$old_hash = hash( 'sha256', 'old-token' );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, $old_hash );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, time() + DAY_IN_SECONDS );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			// issue_resend_grant() 相当を、ログイン失敗経由と同じ transient + クッキーの
			// 形で再現する（private メソッドのため、公開 API 経由の同等の状態を用意する）。
			$grant_token = 'grant-token-value';
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', $grant_token ), $user_id, 600 );

			$_SERVER['REQUEST_METHOD']            = 'POST';
			$_COOKIE['vkbm_resend_grant']          = $grant_token;
			$_POST                                = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			$shortcodes->handle_form_submission();

			// 新しいトークンに置き換わり、古いハッシュはもう保存されていないこと。
			$new_hash = (string) get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true );
			$this->assertNotSame( $old_hash, $new_hash, '再送で新しいトークンハッシュに置き換わること' );
			$this->assertSame( 1, preg_match( '/^[0-9a-f]{64}$/', $new_hash ), 'ハッシュがSHA-256形式であること' );

			// 植草さんレビュー指摘（issue #507 PR）: 成功後も「もう一度お試しください」の
			// 手段を残すため、新しい許可が発行し直されて再送ボタンが出続けること。
			$this->assertTrue( $shortcodes->has_resend_grant(), '再送成功後も新しい許可が発行し直されること' );

			// リダイレクトが行われていること（成功フィードバック用の通知クッキー経由）。
			$this->assertNotNull( $shortcodes->last_redirect_url );

			wp_delete_user( $user_id );
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 再送処理: サブディレクトリ設置・ドメイン直下のどちらでも、再送メールの認証リンクと
	 * 再送後の戻り先にサイトのパスが1回だけ入ること（パス二重で 404 になった不具合の再発防止）。
	 */
	public function test_process_resend_verification_request(): void {
		global $wp;

		$test_cases = array(
			array(
				'test_condition_name'  => 'サブディレクトリ設置 => パスが1回だけのURL',
				'home'                 => 'https://example.com/sub',
				'request_uri'          => '/sub/?draft=abc&vkbm_auth=login',
				'expected_link_prefix' => 'https://example.com/sub/?draft=abc&vkbm_auth=login&vkbm_verify_email=',
				'expected_redirect'    => 'https://example.com/sub/?draft=abc&vkbm_auth=login',
			),
			array(
				'test_condition_name'  => 'ドメイン直下設置 => これまでと同じURL',
				'home'                 => 'https://example.com',
				'request_uri'          => '/?draft=abc&vkbm_auth=login',
				'expected_link_prefix' => 'https://example.com/?draft=abc&vkbm_auth=login&vkbm_verify_email=',
				'expected_redirect'    => 'https://example.com/?draft=abc&vkbm_auth=login',
			),
			array(
				'test_condition_name'  => 'サブディレクトリ設置でクエリなし => パスが1回だけのURL',
				'home'                 => 'https://example.com/sub',
				'request_uri'          => '/sub/reserve/',
				'expected_link_prefix' => 'https://example.com/sub/reserve/?vkbm_verify_email=',
				'expected_redirect'    => 'https://example.com/sub/reserve/?vkbm_auth=login',
			),
			array(
				'test_condition_name' => '固定ページで予約の一時データあり',
				'home'                => 'https://example.com',
				'request_uri'         => '/reserve/?draft=abc123&vkbm_auth=login',
				'page'                => true,
			),
		);

		$previous_post_data = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- テスト後に元へ戻すための退避。
		$previous_get       = $_GET;
		$previous_server    = $_SERVER;
		$previous_cookie    = $_COOKIE;
		$previous_post      = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$previous_request   = isset( $wp->request ) ? $wp->request : '';

		// 送信されたメール本文を記録し、実際には送らない。
		$sent_message = '';
		$mail_filter  = static function ( $return, $atts ) use ( &$sent_message ) {
			$sent_message = (string) $atts['message'];
			return true;
		};

		$home_filter = null;

		try {
			add_filter( 'pre_wp_mail', $mail_filter, 10, 2 );

			// 再送は init で処理されるため、投稿・リクエストパスがまだ決まっていない状態を再現する。
			$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- init 時点（投稿が未決定）を再現するため。
			$wp->request     = '';

			$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$page_id = $this->factory()->post->create(
				array(
					'post_type' => 'page',
					'post_name' => 'reserve',
				)
			);

			foreach ( $test_cases as $index => $case ) {
				// サイトアドレスを差し替える。
				$home_filter = static function () use ( $case ) {
					return $case['home'];
				};
				add_filter( 'pre_option_home', $home_filter );
				$GLOBALS['post'] = ! empty( $case['page'] ) ? get_post( $page_id ) : null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 固定ページと init 時点を切り替える。

				// 未認証の利用者と、再送の使い捨て許可を用意する。
				$user_id = $this->factory()->user->create(
					array(
						'user_login' => 'resend_url_user_' . $index,
						'user_email' => 'resend_url_user_' . $index . '@example.com',
					)
				);
				update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
				$grant_token = 'resend-url-grant-' . $index;
				set_transient( 'vkbm_resend_grant_' . hash( 'sha256', $grant_token ), $user_id, 600 );

				$_SERVER['REQUEST_METHOD']    = 'POST';
				$_SERVER['REQUEST_URI']       = $case['request_uri'];
				$_GET                         = array();
				parse_str( (string) wp_parse_url( $case['request_uri'], PHP_URL_QUERY ), $_GET );
				$_COOKIE['vkbm_resend_grant'] = $grant_token;
				$_POST                        = array(
					'vkbm_resend_verification_form'  => '1',
					'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
				);

				// 再送を実行する。
				$sent_message = '';
				$shortcodes   = new Testable_Auth_Shortcodes( $service );
				$shortcodes->handle_form_submission();
				$expected_link_prefix = ! empty( $case['page'] )
					? add_query_arg( 'draft', 'abc123', get_permalink( $page_id ) ) . '&vkbm_verify_email='
					: $case['expected_link_prefix'];
				$expected_redirect = ! empty( $case['page'] )
					? add_query_arg(
						array(
							'vkbm_auth' => 'login',
							'draft'     => 'abc123',
						),
						get_permalink( $page_id )
					)
					: $case['expected_redirect'];

				// メール本文から認証リンクを取り出して確認する。
				$this->assertSame( 1, preg_match( '#https?://\S+vkbm_verify_email=\S+#', $sent_message, $matches ), $case['test_condition_name'] . '（認証リンクが本文にあること）' );
				$this->assertStringStartsWith( $expected_link_prefix, $matches[0], $case['test_condition_name'] . '（認証リンク）' );

				// 再送後の戻り先を確認する。
				$this->assertSame( $expected_redirect, $shortcodes->last_redirect_url, $case['test_condition_name'] . '（再送後の戻り先）' );

				remove_filter( 'pre_option_home', $home_filter );
				$home_filter = null;
				wp_delete_user( $user_id );
			}
		} finally {
			if ( null !== $home_filter ) {
				remove_filter( 'pre_option_home', $home_filter );
			}
			remove_filter( 'pre_wp_mail', $mail_filter, 10 );
			$_POST           = $previous_post_data;
			$_GET            = $previous_get;
			$_SERVER         = $previous_server;
			$_COOKIE         = $previous_cookie;
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の値に戻す。
			$wp->request     = $previous_request;
		}
	}

	/**
	 * 安藤さんレビュー指摘（issue #507 PR）: 再送許可を再発行する際、直前の許可の
	 * transient は無効化されること（古い許可の使い回し防止）。
	 */
	public function test_issue_resend_grant_invalidates_previous_grant(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		$mail_filter = static function () {
			return true;
		};

		try {
			add_filter( 'pre_wp_mail', $mail_filter );

			$user_id = $this->factory()->user->create(
				[
					'user_login' => 'resend_invalidate_prev_user',
					'user_email' => 'resend_invalidate_prev_user@example.com',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			$old_grant_token = 'old-grant-token';
			$old_transient_key = 'vkbm_resend_grant_' . hash( 'sha256', $old_grant_token );
			set_transient( $old_transient_key, $user_id, 600 );

			$_SERVER['REQUEST_METHOD']    = 'POST';
			$_COOKIE['vkbm_resend_grant'] = $old_grant_token;
			$_POST                        = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			// この呼び出しで古い許可が消費され、成功後に新しい許可が発行し直される。
			$shortcodes->handle_form_submission();

			$this->assertTrue( $shortcodes->has_resend_grant(), '新しい許可が発行し直されること' );
			$this->assertFalse(
				get_transient( $old_transient_key ),
				'古い許可の transient は再発行時に無効化されていること'
			);

			wp_delete_user( $user_id );
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 再送処理（issue #507）: 同一利用者への再送は60秒に1回まで（論点4）。
	 */
	public function test_process_resend_verification_request_enforces_per_user_cooldown(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		$mail_filter = static function () {
			return true;
		};

		try {
			add_filter( 'pre_wp_mail', $mail_filter );

			$user_id = $this->factory()->user->create(
				[
					'user_login' => 'resend_cooldown_user',
					'user_email' => 'resend_cooldown_user@example.com',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
			// 30秒前に再送済みという状態を再現する（60秒未満。59秒だと実行中に秒の境目を
			// またいだ場合に経過60秒と判定されクールダウンを通り抜けてしまうため、
			// 境界から十分離す）。
			update_user_meta( $user_id, Email_Verification::META_RESEND_LAST_SENT, time() - 30 );
			$old_hash = hash( 'sha256', 'old-token-cooldown' );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, $old_hash );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			$grant_token = 'grant-token-cooldown';
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', $grant_token ), $user_id, 600 );

			$_SERVER['REQUEST_METHOD']   = 'POST';
			$_COOKIE['vkbm_resend_grant'] = $grant_token;
			$_POST                       = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			$shortcodes->handle_form_submission();

			// 60秒以内の再送は拒否され、トークンハッシュは変わらないこと。
			$this->assertSame(
				$old_hash,
				(string) get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true ),
				'60秒以内の再送はトークンを発行し直さないこと'
			);

			// 植草さんレビュー指摘（issue #507 PR）: 上限到達（クールダウン中）でも
			// 「もう一度お試しください」の手段を残すため、許可が発行し直されること。
			$this->assertTrue( $shortcodes->has_resend_grant(), 'クールダウン中でも新しい許可が発行し直されること' );

			wp_delete_user( $user_id );
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 安藤さんレビュー指摘（issue #507 PR）: 利用者単位の1日上限（24時間で5回まで）。
	 * 上限到達時は rate_limited 表示になり、上限未満なら再送できること。
	 */
	public function test_process_resend_verification_request_enforces_daily_limit(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		$mail_filter = static function () {
			return true;
		};

		try {
			add_filter( 'pre_wp_mail', $mail_filter );

			$user_id = $this->factory()->user->create(
				[
					'user_login' => 'resend_daily_limit_user',
					'user_email' => 'resend_daily_limit_user@example.com',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );
			// 1日上限（5回）に既に達している状態を再現する。60秒クールダウンに
			// 引っかからないよう、最終送信は61秒以上前にしておく。
			update_user_meta( $user_id, Email_Verification::META_RESEND_COUNT, 5 );
			update_user_meta( $user_id, Email_Verification::META_RESEND_WINDOW_START, time() - 3600 );
			update_user_meta( $user_id, Email_Verification::META_RESEND_LAST_SENT, time() - 61 );
			$old_hash = hash( 'sha256', 'old-token-daily-limit' );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, $old_hash );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			$grant_token = 'grant-token-daily-limit';
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', $grant_token ), $user_id, 600 );

			$_SERVER['REQUEST_METHOD']    = 'POST';
			$_COOKIE['vkbm_resend_grant'] = $grant_token;
			$_POST                        = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			$shortcodes->handle_form_submission();

			// 1日上限に達している場合はメールを再送せず、トークンハッシュは変わらないこと。
			$this->assertSame(
				$old_hash,
				(string) get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true ),
				'1日上限に達している場合はトークンを発行し直さないこと'
			);
			$this->assertTrue( $shortcodes->has_resend_grant(), '1日上限到達でも新しい許可が発行し直されること' );

			wp_delete_user( $user_id );
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 安藤さんレビュー指摘（issue #507 PR）: メール送信に失敗した場合も、再挑戦の
	 * 手段を残すため新しい許可が発行し直されること。
	 */
	public function test_process_resend_verification_request_reissues_grant_on_send_failure(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		$mail_filter = static function () {
			return false;
		};

		try {
			add_filter( 'pre_wp_mail', $mail_filter );

			$user_id = $this->factory()->user->create(
				[
					'user_login' => 'resend_send_failure_user',
					'user_email' => 'resend_send_failure_user@example.com',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			$grant_token = 'grant-token-send-failure';
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', $grant_token ), $user_id, 600 );

			$_SERVER['REQUEST_METHOD']    = 'POST';
			$_COOKIE['vkbm_resend_grant'] = $grant_token;
			$_POST                        = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			$shortcodes->handle_form_submission();

			$this->assertTrue( $shortcodes->has_resend_grant(), '送信失敗でも新しい許可が発行し直されること' );

			wp_delete_user( $user_id );
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 安藤さんレビュー指摘（issue #507 PR）: 許可が無効・期限切れの場合はサイレントに
	 * 何もしないのではなく、共通文言（状態を推測されない）でリダイレクトすること。
	 * この場合は新しい許可を発行し直さない（有効な未認証ユーザーと確認できていないため）。
	 */
	public function test_process_resend_verification_request_shows_expired_notice_for_invalid_grant(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;
		$previous_cookie = $_COOKIE;

		try {
			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			// 存在しないトークン（transient が無い）。
			$_SERVER['REQUEST_METHOD']    = 'POST';
			$_COOKIE['vkbm_resend_grant'] = 'never-issued-token';
			$_POST                        = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			$shortcodes->handle_form_submission();

			// サイレントに終わらず、リダイレクト（＝案内表示）が行われること。
			$this->assertNotNull( $shortcodes->last_redirect_url, '無効な許可でもサイレントに終わらずリダイレクトされること' );
			// 有効な未認証ユーザーと確認できていないため、許可は発行し直さないこと。
			$this->assertFalse( $shortcodes->has_resend_grant(), '無効な許可では新しい許可を発行し直さないこと' );
		} finally {
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * 安藤さんレビュー指摘（issue #507 PR）: 再送の IP レート制限は会員登録用の
	 * 'register' 枠と別バケットにする。再送で上限に達しても、新規登録は別枠のため
	 * 影響を受けないこと。
	 */
	public function test_resend_rate_limit_does_not_share_bucket_with_registration(): void {
		$repository          = new Settings_Repository();
		$original_settings   = $repository->get_settings();
		$original_can_register = get_option( 'users_can_register' );
		$previous_post       = $_POST;
		$previous_server     = $_SERVER;
		$previous_cookie     = $_COOKIE;

		$mail_filter = static function () {
			return true;
		};

		try {
			add_filter( 'pre_wp_mail', $mail_filter );

			// テスト用にユーザー登録を有効化する（既定は無効のため）。
			update_option( 'users_can_register', 1 );

			// IP単位のレート制限を検証可能にするため、固定のクライアントIPを与える。
			$_SERVER['REMOTE_ADDR'] = '203.0.113.77';

			$settings                                             = $original_settings;
			$settings['auth_rate_limit_enabled']                  = true;
			// 再送用の上限を1にして、1回で使い切れるようにする（登録用の設定値を流用する仕様）。
			$settings['auth_rate_limit_register_max']             = 1;
			$settings['registration_email_verification_enabled']  = true;
			$repository->update_settings( $settings );

			$user_id = $this->factory()->user->create(
				[
					'user_login' => 'resend_bucket_user',
					'user_email' => 'resend_bucket_user@example.com',
				]
			);
			update_user_meta( $user_id, Email_Verification::META_STATUS, Email_Verification::STATUS_UNVERIFIED );

			$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );

			$grant_token = 'grant-token-bucket';
			set_transient( 'vkbm_resend_grant_' . hash( 'sha256', $grant_token ), $user_id, 600 );

			$_SERVER['REQUEST_METHOD']    = 'POST';
			$_COOKIE['vkbm_resend_grant'] = $grant_token;
			$_POST                        = [
				'vkbm_resend_verification_form'  => '1',
				'vkbm_resend_verification_nonce' => wp_create_nonce( 'vkbm_resend_verification_form' ),
			];

			// 再送用IPレート制限（上限1）を使い切る。
			$shortcodes->handle_form_submission();

			$new_hash = (string) get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true );
			$this->assertSame( 1, preg_match( '/^[0-9a-f]{64}$/', $new_hash ), '再送1回目は成功しトークンが発行されること' );

			// 同じIPからの新規登録が、再送のレート制限に巻き添えにされず成功すること
			// （'register' と 'resend_verification' が別バケットである証明）。
			$register_user_login = 'resend_bucket_register_user';
			$_POST = [
				'vkbm_registration_form'  => '1',
				'vkbm_registration_nonce' => wp_create_nonce( 'vkbm_registration_form' ),
				'user_login'              => $register_user_login,
				'user_email'              => 'resend_bucket_register_user@example.com',
				'user_pass'               => 'password123',
				'user_pass_confirm'       => 'password123',
				'kana_name'               => 'たろう',
				'phone_number'            => '090-0000-0000',
				'vkbm_agree_terms_of_service' => '1',
				'vkbm_agree_privacy_policy'   => '1',
			];

			$shortcodes->handle_form_submission();

			$registered_user = get_user_by( 'login', $register_user_login );
			$this->assertInstanceOf(
				\WP_User::class,
				$registered_user,
				'再送のレート制限を使い切っていても、別バケットの新規登録は成功すること'
			);

			wp_delete_user( $user_id );
			if ( $registered_user instanceof \WP_User ) {
				wp_delete_user( $registered_user->ID );
			}
		} finally {
			remove_filter( 'pre_wp_mail', $mail_filter );
			$repository->update_settings( $original_settings );
			update_option( 'users_can_register', $original_can_register );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			$_COOKIE = $previous_cookie;
		}
	}

	/**
	 * after_password_reset（issue #507 やること3）: '0' / 'manual' のユーザーが
	 * パスワード再設定を完了すると '1' に切り替わり、トークン系メタが削除されること。
	 */
	public function test_handle_after_password_reset_marks_verified(): void {
		$test_cases = [
			[
				'test_condition_name' => '状態 "0"（未認証）の場合 => "1" に切り替わる',
				'status'               => Email_Verification::STATUS_UNVERIFIED,
			],
			[
				'test_condition_name' => '状態 "manual"（手動承認）の場合 => "1" に切り替わる',
				'status'               => Email_Verification::STATUS_MANUAL,
			],
		];

		foreach ( $test_cases as $case ) {
			$user_id = $this->factory()->user->create();
			update_user_meta( $user_id, Email_Verification::META_STATUS, $case['status'] );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, hash( 'sha256', 'token' ) );
			update_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, time() + DAY_IN_SECONDS );

			$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
			$shortcodes = new Testable_Auth_Shortcodes( $service );
			$user       = get_userdata( $user_id );

			$shortcodes->handle_after_password_reset( $user, 'new-password' );

			$this->assertSame(
				Email_Verification::STATUS_VERIFIED,
				Email_Verification::get_status( $user_id ),
				$case['test_condition_name']
			);
			$this->assertSame(
				'',
				(string) get_user_meta( $user_id, Email_Verification::META_TOKEN_HASH, true ),
				$case['test_condition_name']
			);
		}
	}

	/**
	 * issue #512: get_login_error_message() は固定のホワイトリストに載っているコードだけ
	 * 文言を返し、それ以外（`<script>` 等の任意文字列を含む）は空文字を返して
	 * 「何も表示しない」を呼び出し側に伝えること。
	 */
	public function test_get_login_error_message_only_returns_whitelisted_codes(): void {
		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$test_cases = [
			[
				'test_condition_name' => 'auth_failed => 統一文言',
				'code'                => 'auth_failed',
				'expect_empty'        => false,
			],
			[
				'test_condition_name' => 'invalid_nonce => セキュリティチェック失敗の文言',
				'code'                => 'invalid_nonce',
				'expect_empty'        => false,
			],
			[
				'test_condition_name' => 'rate_limited => 試行回数超過の文言',
				'code'                => 'rate_limited',
				'expect_empty'        => false,
			],
			[
				'test_condition_name' => 'unverified_email => メール認証未完了の文言',
				'code'                => 'unverified_email',
				'expect_empty'        => false,
			],
			[
				'test_condition_name' => 'empty_username => ユーザー名未入力の文言',
				'code'                => 'empty_username',
				'expect_empty'        => false,
			],
			[
				'test_condition_name' => 'empty_password => パスワード未入力の文言',
				'code'                => 'empty_password',
				'expect_empty'        => false,
			],
			[
				'test_condition_name' => '一覧に無いコード（script混入）=> 空文字（何も表示しない）',
				'code'                => '<script>alert(1)</script>',
				'expect_empty'        => true,
			],
			[
				'test_condition_name' => '一覧に無いコード（未知の英数字）=> 空文字（何も表示しない）',
				'code'                => 'some_unknown_code',
				'expect_empty'        => true,
			],
		];

		foreach ( $test_cases as $case ) {
			$message = $shortcodes->get_login_error_message( $case['code'] );

			if ( $case['expect_empty'] ) {
				$this->assertSame( '', $message, $case['test_condition_name'] );
			} else {
				$this->assertNotSame( '', $message, $case['test_condition_name'] );
			}
		}
	}

	/**
	 * 名簿の件数によらず、プロフィールと独立したカード内で各フォームを操作できる。
	 * あわせて「現在のパスワード」欄の再設定リンクが戻り先なしの標準 URL であることを確認する（#646）。
	 *
	 * @return void
	 */
	public function test_render_profile_form(): void {
		$user_id = $this->factory()->user->create( array( 'display_name' => '申込者' ) );
		wp_set_current_user( $user_id );
		$repository                               = new Settings_Repository();
		$settings                                 = $repository->get_settings();
		$settings['attendee_roster_enabled']      = true;
		$settings['attendee_roster_label']        = 'ペット';
		$settings['attendee_roster_kana_enabled'] = true;
		$settings['attendee_number_enabled']      = true;
		$settings['attendee_number_label']        = '診察券番号';
		$repository->update_settings( $settings );
		$shortcodes = new Auth_Shortcodes( new Settings_Service( $repository, new Settings_Sanitizer() ) );
		$roster     = new Attendee_Roster();
		$cases      = array(
			array(
				'test_condition_name' => '登録0件',
				'count'               => 0,
				'forms'               => 2,
				'add'                 => 1,
				'disabled'            => 0,
				'unregistered'        => 1,
			),
			array(
				'test_condition_name' => '登録1件',
				'count'               => 1,
				'forms'               => 3,
				'add'                 => 1,
				'disabled'            => 0,
				'unregistered'        => 1,
			),
			array(
				'test_condition_name' => '登録複数件',
				'count'               => 3,
				'forms'               => 5,
				'add'                 => 1,
				'disabled'            => 0,
				'unregistered'        => 3,
			),
			array(
				'test_condition_name' => '登録上限20件',
				'count'               => 20,
				'forms'               => 21,
				'add'                 => 0,
				'disabled'            => 1,
				'unregistered'        => 20,
			),
		);

		foreach ( $cases as $case ) {
			// 保存済み番号と未登録番号を混ぜ、件数ごとの表示を再現する。
			$rows = array(
				array(
					'id'     => 'self',
					'name'   => '申込者',
					'kana'   => '',
					'number' => '',
				),
			);
			for ( $index = 0; $index < $case['count']; ++$index ) {
				$rows[] = array(
					'id'     => wp_generate_uuid4(),
					'name'   => 'ペット' . $index,
					'kana'   => '',
					'number' => 0 === $index ? 'A-001' : '',
				);
			}
			$this->assertTrue( $roster->save( $user_id, $rows ), $case['test_condition_name'] );
			$html = $shortcodes->render_profile_form();
			$dom  = new \DOMDocument();
			$dom->loadHTML( '<?xml encoding="UTF-8"><main>' . $html . '</main>', LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $dom );
			$card  = '//div[contains(@class,"vkbm-attendee-roster")]';

			// カードが兄弟として隣接し、タイトル・フォーム・nonce が独立していることを確認する。
			$this->assertSame( 1, $xpath->query( '//div[contains(@class,"vkbm-auth-card--profile")]/following-sibling::*[1][contains(@class,"vkbm-auth-card") and contains(@class,"vkbm-attendee-roster")]' )->length, $case['test_condition_name'] );
			$this->assertSame( 'ペット', $xpath->query( $card . '/h2[@class="vkbm-auth-card__title"]' )->item( 0 )->textContent, $case['test_condition_name'] );
			$this->assertSame( $case['forms'], $xpath->query( $card . '/form' )->length, $case['test_condition_name'] );
			$this->assertSame( 0, $xpath->query( '//form//form' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['forms'], $xpath->query( $card . '//input[@name="vkbm_attendee_roster_nonce"]' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['count'], $xpath->query( $card . '//button[@value="save" and contains(@class,"vkbm-button__md") and contains(@class,"vkbm-button__primary")]' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['add'], $xpath->query( $card . '//button[@value="add" and contains(@class,"vkbm-button__md") and contains(@class,"vkbm-button__primary")]' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['disabled'], $xpath->query( $card . '//button[@disabled and contains(@class,"vkbm-button__md") and contains(@class,"vkbm-button__primary")]' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['count'], $xpath->query( $card . '//button[@value="delete" and contains(@class,"vkbm-button__link")]' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['forms'], $xpath->query( $card . '//div[@class="vkbm-attendee-roster__fields"]/label/input[@name="attendee_kana"]' )->length, $case['test_condition_name'] );
			$this->assertSame( $case['unregistered'], $xpath->query( $card . '//label/span[@class="vkbm-attendee-roster__unregistered"]' )->length, $case['test_condition_name'] );
			$this->assertSame( min( 1, $case['count'] ), $xpath->query( $card . '//input[@value="A-001" and @readonly]' )->length, $case['test_condition_name'] );

			// 再設定リンクに戻り先が付くと、送信後に WordPress 標準の送信完了画面が出ないため、引数なしの URL であることを確認する。
			$lost_password_links = $xpath->query( '//p[@id="vkbm-profile-current-password-help"]/following-sibling::p[1]/a' );
			$this->assertSame( 1, $lost_password_links->length, $case['test_condition_name'] );
			$this->assertSame( wp_lostpassword_url(), $lost_password_links->item( 0 )->getAttribute( 'href' ), $case['test_condition_name'] );
		}
	}

	/**
	 * 名簿保存エラーを原因別の案内へ変換することを確認する。
	 *
	 * @return void
	 */
	public function test_get_attendee_roster_error_message(): void {
		$shortcodes = new Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
		$cases      = array(
			array(
				'code'                => 'vkbm_attendee_name_required',
				'expected'            => __( 'Please enter a name for every person.', 'vk-booking-manager' ),
				'test_condition_name' => '名前未入力は名前の案内を返す',
			),
			array(
				'code'                => 'vkbm_attendee_limit',
				'expected'            => sprintf( __( 'You can register up to %d other people.', 'vk-booking-manager' ), Attendee_Roster::MAX_ATTENDEES ),
				'test_condition_name' => '上限超過は上限の案内を返す',
			),
			array(
				'code'                => 'vkbm_attendee_roster_conflict',
				'expected'            => __( 'The list could not be saved. Please wait a moment and try again.', 'vk-booking-manager' ),
				'test_condition_name' => '競合は再試行の案内を返す',
			),
			array(
				'code'                => '<script>',
				'expected'            => __( 'The list could not be saved. Please wait a moment and try again.', 'vk-booking-manager' ),
				'test_condition_name' => '許可リスト外も安全な汎用文を返す',
			),
			array(
				'code'                => '',
				'expected'            => '',
				'test_condition_name' => 'エラー無しは空文字を返す',
			),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case['expected'], $shortcodes->get_attendee_roster_error_message( $case['code'] ), $case['test_condition_name'] );
		}
	}

	/**
	 * マイページの名簿保存で、ふりがなの送信状態を区別することを確認する。
	 *
	 * @return void
	 */
	public function test_process_attendee_roster_request(): void {
		$user_id = $this->factory()->user->create( array( 'display_name' => '申込者' ) );
		wp_set_current_user( $user_id );
		$repository                               = new Settings_Repository();
		$settings                                 = $repository->get_settings();
		$settings['attendee_roster_enabled']      = true;
		$settings['attendee_roster_kana_enabled'] = false;
		$repository->update_settings( $settings );
		$shortcodes      = new Testable_Auth_Shortcodes( new Settings_Service( $repository, new Settings_Sanitizer() ) );
		$roster          = new Attendee_Roster();
		$previous_post   = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- テスト前のグローバルを退避する。
		$previous_server = $_SERVER;
		$cases           = array(
			array(
				'test_condition_name' => 'ふりがな未送信の保存では既存値を維持する',
				'action'              => 'save',
				'kana_is_sent'        => false,
				'kana'                => '',
				'expected_kana'       => 'ほぞんずみ',
				'expected_number'     => '会員-01',
			),
			array(
				'test_condition_name' => '空のふりがなを送信した保存では既存値を消す',
				'action'              => 'save',
				'kana_is_sent'        => true,
				'kana'                => '',
				'expected_kana'       => '',
				'expected_number'     => '会員-01',
			),
			array(
				'test_condition_name' => 'ふりがな未送信の追加では空で保存する',
				'action'              => 'add',
				'kana_is_sent'        => false,
				'kana'                => '',
				'expected_kana'       => '',
				'expected_number'     => '',
			),
		);

		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			foreach ( $cases as $case ) {
				// 各ケースを同じ保存済み名簿から開始する。
				$roster->save(
					$user_id,
					array(
						array(
							'id'     => 'self',
							'name'   => '申込者',
							'kana'   => '',
							'number' => '',
						),
						array(
							'id'     => 'attendee-1',
							'name'   => '保存済み氏名',
							'kana'   => 'ほぞんずみ',
							'number' => '会員-01',
						),
					)
				);
				$_POST = array(
					'vkbm_attendee_roster_form'  => '1',
					'vkbm_attendee_roster_nonce' => wp_create_nonce( 'vkbm_attendee_roster' ),
					'attendee_id'                => 'attendee-1',
					'attendee_action'            => $case['action'],
					'attendee_name'              => '更新後氏名',
					'redirect_to'                => home_url( '/mypage/' ),
				);
				if ( $case['kana_is_sent'] ) {
					$_POST['attendee_kana'] = $case['kana'];
				}

				// 公開ハンドラー経由で名簿保存処理を実行する。
				$shortcodes->handle_form_submission();
				$saved = $roster->get( $user_id );
				if ( 'add' === $case['action'] ) {
					$target = end( $saved );
				} else {
					$matching_rows = array_values(
						array_filter(
							$saved,
							static function ( array $row ): bool {
								return 'attendee-1' === $row['id'];
							}
						)
					);
					$target        = $matching_rows[0];
				}
				$this->assertSame( $case['expected_kana'], $target['kana'], $case['test_condition_name'] );
				$this->assertSame( $case['expected_number'], $target['number'], $case['test_condition_name'] . '（番号）' );
				$this->assertSame(
					__( 'The list has been updated.', 'vk-booking-manager' ),
					$shortcodes->notice_cookies['vkbm_attendee_roster_notice'] ?? '',
					$case['test_condition_name'] . '（成功通知 Cookie）'
				);
				$this->assertStringNotContainsString( 'vkbm_roster_updated', (string) $shortcodes->last_redirect_url, $case['test_condition_name'] );
			}
		} finally {
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
		}
	}

	/**
	 * マイページからの保存で、本人を先頭に置き、並行追加を残す。
	 *
	 * @return void
	 */
	public function test_process_attendee_roster_request_keeps_self_first_and_concurrent_person(): void {
		$user_id = $this->factory()->user->create( array( 'display_name' => '申込者' ) );
		wp_set_current_user( $user_id );
		$repository = new Settings_Repository();
		$settings = $repository->get_settings();
		$settings['attendee_roster_enabled'] = true;
		$repository->update_settings( $settings );
		$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( $repository, new Settings_Sanitizer() ) );
		$roster = new Attendee_Roster();
		$previous_post = $_POST;
		$previous_server = $_SERVER;
		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST = array( 'vkbm_attendee_roster_form' => '1', 'vkbm_attendee_roster_nonce' => wp_create_nonce( 'vkbm_attendee_roster' ), 'attendee_action' => 'add', 'attendee_name' => '初めての家族', 'redirect_to' => home_url( '/mypage/' ) );
			$shortcodes->handle_form_submission();
			$first = $roster->get( $user_id );
			$this->assertSame( 'self', $first[0]['id'], '初回保存は本人が先頭' );
			$this->assertSame( '初めての家族', $first[1]['name'] );
			$concurrent = array( 'id' => wp_generate_uuid4(), 'name' => '同時追加', 'kana' => '', 'number' => '' );
			$injected = false;
			$inject = static function ( $value, $metadata_user_id, $meta_key ) use ( $user_id, $roster, $concurrent, &$injected ) {
				if ( $metadata_user_id !== $user_id || Attendee_Roster::get_roster_meta_key() !== $meta_key || $injected ) {
					return $value;
				}
				$injected = true;
				$rows = $roster->get( $user_id );
				global $wpdb;
				$wpdb->update( $wpdb->usermeta, array( 'meta_value' => maybe_serialize( array_merge( $rows, array( $concurrent ) ) ) ), array( 'user_id' => $user_id, 'meta_key' => $meta_key ) );
				return array( $rows );
			};
			$_POST['attendee_name'] = '次の家族';
			add_filter( 'get_user_metadata', $inject, 10, 3 );
			try {
				$shortcodes->handle_form_submission();
			} finally {
				remove_filter( 'get_user_metadata', $inject, 10 );
			}
			$this->assertTrue( $injected );
			$names = array_column( $roster->get( $user_id ), 'name' );
			$this->assertContains( '同時追加', $names );
			$this->assertContains( '次の家族', $names );
		} finally {
			$_POST = $previous_post;
			$_SERVER = $previous_server;
		}
	}

	/**
	 * issue #512: process_login_request() が確定させたログイン失敗コードを
	 * get_current_login_error_code() 経由で取得できること（Cookie を使わず
	 * render_block フィルタへ橋渡しするための入口）。
	 */
	public function test_get_current_login_error_code_reflects_process_login_request_result(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'login_error_code_user',
				'user_pass'  => 'CorrectPass123!',
			]
		);

		$test_cases = [
			[
				'test_condition_name' => 'nonce不正 => invalid_nonce',
				'post'                => [
					'vkbm_login_form'  => '1',
					'vkbm_login_nonce' => 'invalid-nonce',
					'log'              => 'login_error_code_user',
					'pwd'              => 'CorrectPass123!',
				],
				'expected_code'       => 'invalid_nonce',
			],
			[
				'test_condition_name' => 'ユーザー名未入力 => empty_username',
				'post'                => [
					'vkbm_login_form'  => '1',
					'vkbm_login_nonce' => null, // 実行時に発行する。
					'log'              => '',
					'pwd'              => 'CorrectPass123!',
				],
				'expected_code'       => 'empty_username',
			],
			[
				'test_condition_name' => 'パスワード不一致 => auth_failed（統一文言に丸める）',
				'post'                => [
					'vkbm_login_form'  => '1',
					'vkbm_login_nonce' => null,
					'log'              => 'login_error_code_user',
					'pwd'              => 'WrongPassword!!',
				],
				'expected_code'       => 'auth_failed',
			],
			[
				// issue #512 レビュー対応（安藤さん指摘）: 存在しないユーザー名でも
				// invalid_username のままではなく auth_failed に丸まること
				// （#194 のユーザー列挙対策を、コード経由でも崩さないことの確認）。
				'test_condition_name' => '存在しないユーザー名 => auth_failed（統一文言に丸める）',
				'post'                => [
					'vkbm_login_form'  => '1',
					'vkbm_login_nonce' => null,
					'log'              => 'no_such_user_xyz_512',
					'pwd'              => 'WhateverPass123!',
				],
				'expected_code'       => 'auth_failed',
			],
		];

		try {
			foreach ( $test_cases as $case ) {
				$post = $case['post'];
				if ( null === $post['vkbm_login_nonce'] ) {
					$post['vkbm_login_nonce'] = wp_create_nonce( 'vkbm_login_form' );
				}

				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_POST                     = $post;

				$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
				$shortcodes = new Auth_Shortcodes( $service );
				$shortcodes->handle_form_submission();

				$this->assertSame(
					$case['expected_code'],
					$shortcodes->get_current_login_error_code(),
					$case['test_condition_name']
				);
			}
		} finally {
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			wp_delete_user( $user_id );
		}
	}

	/**
	 * issue #512: 未実行・未失敗の Auth_Shortcodes インスタンスでは
	 * get_current_login_error_code() が空文字を返すこと（render_block フィルタが
	 * ログイン導線以外のリクエストで誤って何かを埋め込まないようにするための前提）。
	 */
	public function test_get_current_login_error_code_returns_empty_when_no_attempt_made(): void {
		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$this->assertSame( '', $shortcodes->get_current_login_error_code() );
	}

	/**
	 * issue #512: render_login_form() の error_code att が、ホワイトリストのコードなら
	 * 既存の文言をエラー欄に出し、ホワイトリスト外のコードでは何も出さないこと
	 * （REST コントローラー・render_block フィルタが同じ経路を通る）。
	 */
	public function test_render_login_form_error_code_attribute(): void {
		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );

		$test_cases = [
			[
				'test_condition_name' => 'ホワイトリストのコード => 統一文言がエラー欄に出る',
				'error_code'          => 'auth_failed',
				'expect_error_box'    => true,
			],
			[
				'test_condition_name' => 'ホワイトリスト外のコード => 何も出ない',
				'error_code'          => '<script>alert(1)</script>',
				'expect_error_box'    => false,
			],
			[
				'test_condition_name' => '空文字 => 何も出ない（従来どおり）',
				'error_code'          => '',
				'expect_error_box'    => false,
			],
		];

		foreach ( $test_cases as $case ) {
			$html = $shortcodes->render_login_form( [ 'error_code' => $case['error_code'] ] );

			if ( $case['expect_error_box'] ) {
				$this->assertStringContainsString( 'vkbm-alert__danger', $html, $case['test_condition_name'] );
				$this->assertStringContainsString(
					__( 'Username or password is incorrect.', 'vk-booking-manager' ),
					$html,
					$case['test_condition_name']
				);
			} else {
				$this->assertStringNotContainsString( 'vkbm-alert__danger', $html, $case['test_condition_name'] );
				$this->assertStringNotContainsString( '<script>', $html, $case['test_condition_name'] );
			}
		}
	}

	/**
	 * issue #512 レビュー対応（安藤さん指摘）: 他プラグイン等が `authenticate` フィルタで
	 * 独自コード・文言の WP_Error を返しても、process_login_request() は
	 * 確認2（承認済み仕様）どおり統一文言（auth_failed）に丸めること。ユーザー名の
	 * 存在を推測させない（#194）方針が、想定外のエラー種別でも崩れないことの確認。
	 */
	public function test_process_login_request_unifies_custom_authenticate_filter_errors_to_auth_failed(): void {
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		$user_id = $this->factory()->user->create(
			[
				'user_login' => 'custom_authenticate_filter_user',
				'user_pass'  => 'CorrectPass123!',
			]
		);

		// wp_signon() の内部で呼ばれる authenticate フィルタへ、コア認証より後ろの
		// 優先度で割り込み、正しい認証情報でも独自コード・文言の WP_Error を返す
		// 「他プラグインが認証結果を上書きする」状況を再現する。
		$inject_custom_error = static function () {
			return new \WP_Error( 'some_third_party_plugin_error', 'このプラグイン独自のエラー文言です。' );
		};
		add_filter( 'authenticate', $inject_custom_error, 30 );

		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [
				'vkbm_login_form'  => '1',
				'vkbm_login_nonce' => wp_create_nonce( 'vkbm_login_form' ),
				'log'              => 'custom_authenticate_filter_user',
				'pwd'              => 'CorrectPass123!',
			];

			$shortcodes = new Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
			$shortcodes->handle_form_submission();

			$this->assertSame( 'auth_failed', $shortcodes->get_current_login_error_code() );
			$this->assertStringNotContainsString(
				'このプラグイン独自のエラー文言です。',
				$shortcodes->get_login_error_message( $shortcodes->get_current_login_error_code() )
			);
		} finally {
			remove_filter( 'authenticate', $inject_custom_error, 30 );
			$_POST   = $previous_post;
			$_SERVER = $previous_server;
			wp_delete_user( $user_id );
		}
	}

	/**
	 * issue #512 レビュー対応（安藤さん指摘）: フォールバック案内リンク
	 * （wp-login.php + vkbm_native_login=1）経由のアクセスは、他の条件が
	 * すべて「転送する」を満たしていても redirect_wp_login_to_vkbm() が
	 * 転送しないこと（堂々巡り防止）。
	 *
	 * 実際に転送するケースは wp_safe_redirect() 直後に exit() が呼ばれ
	 * テストプロセスごと終了してしまうため検証できない（既存の
	 * test_redirect_wp_login_to_vkbm() と同じ制約）。このテストは
	 * 「転送条件を満たしていても、バイパスクエリがあれば転送されない
	 * （＝テストが正常に完了する）」ことを確認する。
	 */
	public function test_redirect_wp_login_to_vkbm_does_not_redirect_with_native_login_bypass(): void {
		wp_set_current_user( 0 );

		$page_with_block_id = $this->factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			]
		);

		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$settings['membership_redirect_wp_login'] = true;
		$settings['reservation_page_url']           = get_permalink( $page_with_block_id );
		$repository->update_settings( $settings );

		$previous_request = $_REQUEST;
		// バイパスクエリ以外は、転送されるべき条件を満たしている。
		$_REQUEST['action']            = 'login';
		$_REQUEST['vkbm_native_login'] = '1';

		try {
			$shortcodes = new Auth_Shortcodes( new Settings_Service( $repository, new Settings_Sanitizer() ) );

			ob_start();
			$shortcodes->redirect_wp_login_to_vkbm();
			$output = ob_get_clean();

			// ここに到達できた時点で exit() が呼ばれなかった（＝転送しなかった）ことの証明になる。
			$this->assertEmpty( $output );
		} finally {
			$_REQUEST = $previous_request;
		}
	}

	/**
	 * issue #512 レビュー対応（安藤さん指摘）: render_native_login_bypass_field() は
	 * バイパスクエリがある時だけ隠しフィールドを出力し、無い時は何も出さないこと。
	 */
	public function test_render_native_login_bypass_field_only_outputs_when_flag_present(): void {
		$previous_request = $_REQUEST;

		$test_cases = [
			[
				'test_condition_name' => 'バイパスクエリあり => 隠しフィールドを出力する',
				'flag'                => '1',
				'expect_output'       => true,
			],
			[
				'test_condition_name' => 'バイパスクエリ無し => 何も出力しない',
				'flag'                => null,
				'expect_output'       => false,
			],
		];

		try {
			foreach ( $test_cases as $case ) {
				$_REQUEST = [];
				if ( null !== $case['flag'] ) {
					$_REQUEST['vkbm_native_login'] = $case['flag'];
				}

				$shortcodes = new Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );

				ob_start();
				$shortcodes->render_native_login_bypass_field();
				$output = ob_get_clean();

				if ( $case['expect_output'] ) {
					$this->assertStringContainsString( 'name="vkbm_native_login"', $output, $case['test_condition_name'] );
					$this->assertStringContainsString( 'type="hidden"', $output, $case['test_condition_name'] );
				} else {
					$this->assertSame( '', $output, $case['test_condition_name'] );
				}
			}
		} finally {
			$_REQUEST = $previous_request;
		}
	}

	/**
	 * issue #519 用: 顧客ユーザーを作り、メール認証状態を設定して返す。
	 *
	 * @param string      $login  ログイン名。
	 * @param string|null $status 認証状態（null なら meta を保存しない）。
	 * @param string      $role   ロール。
	 * @return int ユーザー ID。
	 */
	private function create_user_with_verification_status( string $login, ?string $status, string $role = 'subscriber' ): int {
		$user_id = $this->factory()->user->create(
			[
				'user_login' => $login,
				'user_pass'  => 'CorrectPass123!',
				'role'       => $role,
			]
		);
		if ( null !== $status ) {
			update_user_meta( $user_id, Email_Verification::META_STATUS, $status );
		}

		return $user_id;
	}

	/**
	 * issue #519 用: メール認証の必須設定を切り替える。
	 *
	 * @param bool $required 必須にするか。
	 */
	private function set_email_verification_required( bool $required ): void {
		$repository                                           = new Settings_Repository();
		$settings                                             = $repository->get_settings();
		$settings['registration_email_verification_enabled'] = $required;
		$repository->update_settings( $settings );
	}

	/**
	 * issue #519: 標準ログイン画面と同じ wp_authenticate() の経路で、パスワードが正しく
	 * 未認証のときだけ vkbm_unverified_email で止まること。パスワード誤りではこのコードが
	 * 含まれないこと（#194）。管理者・認証状態 meta 無し・設定オフは従来どおり通ること。
	 */
	public function test_block_unverified_email_login(): void {
		$original_settings = ( new Settings_Repository() )->get_settings();

		$test_cases = [
			[
				'test_condition_name' => '未認証・パスワード正・設定オンの顧客の場合 => vkbm_unverified_email で止まる',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'subscriber',
				'required'            => true,
				'password'            => 'CorrectPass123!',
				'expected'            => 'error:vkbm_unverified_email',
			],
			[
				'test_condition_name' => '未認証・パスワード誤りの顧客の場合 => 未認証のコードを含まない',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'subscriber',
				'required'            => true,
				'password'            => 'WrongPassword!',
				'expected'            => 'error:incorrect_password',
			],
			[
				'test_condition_name' => '未認証の管理者の場合 => 通る',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'administrator',
				'required'            => true,
				'password'            => 'CorrectPass123!',
				'expected'            => 'user',
			],
			[
				'test_condition_name' => '未認証で予約閲覧権限を持つスタッフの場合 => 通る',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'subscriber',
				'cap'                 => Capabilities::VIEW_RESERVATIONS,
				'required'            => true,
				'password'            => 'CorrectPass123!',
				'expected'            => 'user',
			],
			[
				'test_condition_name' => '未認証で自分の予約管理権限を持つスタッフの場合 => 通る',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'subscriber',
				'cap'                 => Capabilities::MANAGE_OWN_RESERVATIONS,
				'required'            => true,
				'password'            => 'CorrectPass123!',
				'expected'            => 'user',
			],
			[
				'test_condition_name' => '認証状態 meta 無しの顧客の場合 => 通る',
				'status'              => null,
				'role'                => 'subscriber',
				'required'            => true,
				'password'            => 'CorrectPass123!',
				'expected'            => 'user',
			],
			[
				'test_condition_name' => '未認証でも BM 設定でメール認証オフの顧客の場合 => 通る',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'subscriber',
				'required'            => false,
				'password'            => 'CorrectPass123!',
				'expected'            => 'user',
			],
			[
				'test_condition_name' => '認証済みの顧客の場合 => 通る',
				'status'              => Email_Verification::STATUS_VERIFIED,
				'role'                => 'subscriber',
				'required'            => true,
				'password'            => 'CorrectPass123!',
				'expected'            => 'user',
			],
		];

		try {
			foreach ( $test_cases as $index => $case ) {
				$this->set_email_verification_required( $case['required'] );
				$login = 'block_unverified_' . $index;
				$staff_user_id = $this->create_user_with_verification_status( $login, $case['status'], $case['role'] );
				if ( ! empty( $case['cap'] ) ) {
					get_userdata( $staff_user_id )->add_cap( $case['cap'] );
				}

				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->register();

				$result = wp_authenticate( $login, $case['password'] );

				if ( is_wp_error( $result ) ) {
					$actual = 'error:' . $result->get_error_code();
					if ( 'error:vkbm_unverified_email' !== $actual ) {
						$this->assertNotContains( 'vkbm_unverified_email', $result->get_error_codes(), $case['test_condition_name'] );
					}
				} else {
					$actual = 'user';
				}

				$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
			}
		} finally {
			( new Settings_Repository() )->update_settings( $original_settings );
		}
	}

	/**
	 * issue #519: 止めたエラーのデータに user_id と状態が入り、未認証のときは wp_login が発火しないこと。
	 */
	public function test_block_unverified_email_login_data_and_wp_login_action(): void {
		$original_settings = ( new Settings_Repository() )->get_settings();
		$this->set_email_verification_required( true );

		$user_id    = $this->create_user_with_verification_status( 'block_unverified_data', Email_Verification::STATUS_UNVERIFIED );
		$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
		$shortcodes->register();

		$fired = 0;
		$count = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wp_login', $count );

		try {
			$result = wp_signon(
				[
					'user_login'    => 'block_unverified_data',
					'user_password' => 'CorrectPass123!',
				]
			);

			$this->assertWPError( $result );
			$this->assertSame(
				[
					'user_id' => $user_id,
					Email_Verification::ERROR_DATA_STATUS_KEY => Email_Verification::STATUS_UNVERIFIED,
				],
				$result->get_error_data( 'vkbm_unverified_email' ),
				'エラーデータに user_id と状態が入る'
			);
			$this->assertSame( 0, $fired, '未認証のときは wp_login が発火しない' );
			$this->assertSame( 0, get_current_user_id(), '未認証のときはログイン状態にならない' );
		} finally {
			remove_action( 'wp_login', $count );
			( new Settings_Repository() )->update_settings( $original_settings );
		}
	}

	/**
	 * issue #519: 標準ログイン画面（wp-login.php）で止めたときだけ再送許可を発行し、
	 * パスワード誤り・標準ログイン画面以外では発行しないこと。
	 */
	public function test_issue_resend_grant_on_native_login_failure(): void {
		global $pagenow;
		$previous_pagenow  = $pagenow;
		$original_settings = ( new Settings_Repository() )->get_settings();
		$this->set_email_verification_required( true );

		$test_cases = [
			[
				'test_condition_name' => 'wp-login.php・未認証・パスワード正の場合 => 再送許可を発行する',
				'pagenow'             => 'wp-login.php',
				'password'            => 'CorrectPass123!',
				'expected'            => true,
			],
			[
				'test_condition_name' => 'wp-login.php・未認証・パスワード誤りの場合 => 発行しない',
				'pagenow'             => 'wp-login.php',
				'password'            => 'WrongPassword!',
				'expected'            => false,
			],
			[
				'test_condition_name' => 'wp-login.php 以外（独自フォームなど）の場合 => この経路では発行しない',
				'pagenow'             => 'index.php',
				'password'            => 'CorrectPass123!',
				'expected'            => false,
			],
		];

		try {
			foreach ( $test_cases as $index => $case ) {
				$login = 'native_login_grant_' . $index;
				$this->create_user_with_verification_status( $login, Email_Verification::STATUS_UNVERIFIED );

				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->register();

				$pagenow = $case['pagenow'];
				wp_authenticate( $login, $case['password'] );

				$this->assertSame( $case['expected'], $shortcodes->has_resend_grant(), $case['test_condition_name'] );
			}
		} finally {
			$pagenow = $previous_pagenow;
			( new Settings_Repository() )->update_settings( $original_settings );
		}
	}

	/**
	 * issue #519: wp-login.php に出す案内文。予約ページのログイン画面へのリンクは、予約ページ URL が
	 * あり予約ブロックがあるときだけ出す。ユーザー名は URL に入れず、他のエラーは残すこと。
	 */
	public function test_render_unverified_email_login_error(): void {
		$repository         = new Settings_Repository();
		$original_settings  = $repository->get_settings();
		$page_with_block    = $this->factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			]
		);
		$page_without_block = $this->factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->',
			]
		);

		$test_cases = [
			[
				'test_condition_name' => '予約ページ URL あり・予約ブロックあり => リンクを出す',
				'url'                 => get_permalink( $page_with_block ),
				'expected_link'       => true,
			],
			[
				'test_condition_name' => '予約ページ URL 未設定 => リンクを出さない',
				'url'                 => '',
				'expected_link'       => false,
			],
			[
				'test_condition_name' => '予約ブロックが無いページ => リンクを出さない',
				'url'                 => get_permalink( $page_without_block ),
				'expected_link'       => false,
			],
		];

		try {
			foreach ( $test_cases as $case ) {
				$settings                         = $original_settings;
				$settings['reservation_page_url'] = $case['url'];
				$repository->update_settings( $settings );

				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );

				$errors = new \WP_Error( 'other_error', 'その他のエラー' );
				$errors->add(
					'vkbm_unverified_email',
					'元の文言',
					[
						'user_id' => 1,
						Email_Verification::ERROR_DATA_STATUS_KEY => '0',
					]
				);

				$result  = $shortcodes->render_unverified_email_login_error( $errors );
				$message = $result->get_error_message( 'vkbm_unverified_email' );

				$this->assertSame( 'その他のエラー', $result->get_error_message( 'other_error' ), $case['test_condition_name'] );
				$this->assertStringStartsWith( '<strong>', $message, $case['test_condition_name'] );
				$this->assertStringContainsString( 'メール認証がまだ完了していません', $message, $case['test_condition_name'] );
				$this->assertStringNotContainsString( 'log=', $message, $case['test_condition_name'] );
				$this->assertSame( $case['expected_link'], false !== strpos( $message, 'vkbm_auth=login' ), $case['test_condition_name'] );
				if ( $case['expected_link'] ) {
					$this->assertStringContainsString( '予約ページのログイン画面</a>', $message, $case['test_condition_name'] );
				}
			}

			// 未認証エラーが無ければ何も変えない。
			$untouched = new \WP_Error( 'other_error', 'その他のエラー' );
			$this->assertSame( $untouched, $shortcodes->render_unverified_email_login_error( $untouched ) );
			$this->assertSame( [ 'other_error' ], $untouched->get_error_codes() );
		} finally {
			$repository->update_settings( $original_settings );
		}
	}

	/**
	 * issue #519: アプリケーションパスワードでの認証も、未認証の顧客は止め、管理者・認証済みは通すこと。
	 *
	 * 予約顧客は issue #1199 の判定で先に止まるため、その判定を外して #519 の判定だけを確かめる
	 * （他のプラグインが予約顧客にアプリケーションパスワードを使えるように戻した場合の保険）。
	 */
	public function test_block_unverified_email_application_password(): void {
		$original_settings = ( new Settings_Repository() )->get_settings();
		$this->set_email_verification_required( true );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );

		$test_cases = [
			[
				'test_condition_name' => '未認証の顧客の場合 => vkbm_unverified_email で止まる',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'subscriber',
				'expected'            => 'error:vkbm_unverified_email',
			],
			[
				'test_condition_name' => '未認証の管理者の場合 => 通る',
				'status'              => Email_Verification::STATUS_UNVERIFIED,
				'role'                => 'administrator',
				'expected'            => 'user',
			],
			[
				'test_condition_name' => '認証済みの顧客の場合 => 通る',
				'status'              => Email_Verification::STATUS_VERIFIED,
				'role'                => 'subscriber',
				'expected'            => 'user',
			],
		];

		try {
			foreach ( $test_cases as $index => $case ) {
				$login   = 'app_password_user_' . $index;
				$user_id = $this->create_user_with_verification_status( $login, $case['status'], $case['role'] );

				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->register();
				// issue #1199 の判定（プラグイン読み込み時に登録された分も含む）を外し、#519 の判定だけが働く状態にする。
				remove_all_filters( 'wp_is_application_passwords_available_for_user' );

				$created = \WP_Application_Passwords::create_new_application_password( $user_id, [ 'name' => 'test' ] );
				$this->assertNotWPError( $created, $case['test_condition_name'] );

				$result = wp_authenticate_application_password( null, $login, $created[0] );
				$actual = is_wp_error( $result ) ? 'error:' . $result->get_error_code() : 'user';

				$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
				if ( is_wp_error( $result ) ) {
					// REST API は data['status'] を HTTP ステータスとして使うため 401 であること。
					$data = $result->get_error_data( 'vkbm_unverified_email' );
					$this->assertSame( 401, $data['status'], $case['test_condition_name'] );
					$this->assertSame( '0', $data[ Email_Verification::ERROR_DATA_STATUS_KEY ], $case['test_condition_name'] );
				}
			}
		} finally {
			remove_filter( 'wp_is_application_passwords_available', '__return_true' );
			remove_filter( 'application_password_is_api_request', '__return_true' );
			( new Settings_Repository() )->update_settings( $original_settings );
		}
	}

	/**
	 * issue #1199: 予約顧客が承認画面（authorize-application.php）で承認の POST を送っても、
	 * 本体がアプリケーションパスワードを作成する前に止まること。管理者などと、他のプラグインが
	 * 優先度 11 以上で true に戻した場合は止まらず、作成できること。
	 */
	public function test_block_application_password_approval_for_booking_customer(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );

		$test_cases = [
			[
				'test_condition_name' => '購読者（予約顧客）の承認 POST の場合 => 止まり、作成されない',
				'role'                => 'subscriber',
				'post'                => [
					'action'  => 'authorize_application_password',
					'approve' => 'Yes, I approve of this connection',
				],
				'restore_priority'    => null,
				'expected'            => [ 'died' => true, 'count' => 0 ],
			],
			[
				'test_condition_name' => '購読者（予約顧客）が拒否（reject）を送った場合 => 止まらない',
				'role'                => 'subscriber',
				'post'                => [
					'action' => 'authorize_application_password',
					'reject' => 'No, I do not approve of this connection',
				],
				'restore_priority'    => null,
				'expected'            => [ 'died' => false, 'count' => 1 ],
			],
			[
				'test_condition_name' => '管理者の承認 POST の場合 => 止まらず、作成できる',
				'role'                => 'administrator',
				'post'                => [
					'action'  => 'authorize_application_password',
					'approve' => 'Yes, I approve of this connection',
				],
				'restore_priority'    => null,
				'expected'            => [ 'died' => false, 'count' => 1 ],
			],
			[
				'test_condition_name' => '予約顧客でも、他のプラグインが優先度 20 で true に戻した場合 => 止まらず、作成できる',
				'role'                => 'subscriber',
				'post'                => [
					'action'  => 'authorize_application_password',
					'approve' => 'Yes, I approve of this connection',
				],
				'restore_priority'    => 20,
				'expected'            => [ 'died' => false, 'count' => 1 ],
			],
			[
				'test_condition_name' => '予約顧客の承認画面の表示（POST ではない）の場合 => 止まらない',
				'role'                => 'subscriber',
				'post'                => [],
				'restore_priority'    => null,
				'expected'            => [ 'died' => false, 'count' => 1 ],
			],
		];

		$original_post = $_POST;
		try {
			foreach ( $test_cases as $index => $case ) {
				$user_id = $this->factory()->user->create( [ 'role' => $case['role'] ] );
				wp_set_current_user( $user_id );

				// プラグイン読み込み時に登録された分を外してからテスト対象のフックを登録する.
				remove_all_filters( 'wp_is_application_passwords_available_for_user' );
				remove_all_actions( 'load-authorize-application.php' );
				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->register();
				if ( null !== $case['restore_priority'] ) {
					add_filter( 'wp_is_application_passwords_available_for_user', '__return_true', $case['restore_priority'] );
				}

				// 本体の承認画面と同じ順序: load アクション → 承認なら作成.
				$_POST = $case['post'];
				$died  = false;
				try {
					do_action( 'load-authorize-application.php' );
					if ( isset( $_POST['approve'] ) ) {
						\WP_Application_Passwords::create_new_application_password( $user_id, [ 'name' => 'approved-app' ] );
					} else {
						// 作成されない経路の比較用に 1 件ある状態にそろえる.
						\WP_Application_Passwords::create_new_application_password( $user_id, [ 'name' => 'existing-app' ] );
					}
				} catch ( \WPDieException $e ) {
					$died = true;
				}

				$this->assertSame(
					$case['expected'],
					[
						'died'  => $died,
						'count' => count( \WP_Application_Passwords::get_user_application_passwords( $user_id ) ),
					],
					$case['test_condition_name']
				);
			}
		} finally {
			$_POST = $original_post;
			wp_set_current_user( 0 );
			remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		}
	}

	/**
	 * issue #1199: 予約顧客はアプリケーションパスワードを作成・使用できず、管理者・サイトオーナー・
	 * 事業者・スタッフ・編集者は本体の既定のまま使えること。他のプラグインが遅い優先度で
	 * true に戻した場合は、予約顧客でも使えること。
	 */
	public function test_disable_application_passwords_for_booking_customer(): void {
		// 本体の条件（HTTPS か開発用の local 環境）を満たし、REST の認証として扱わせる.
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );

		// WooCommerce の customer のような、投稿編集の権限を持たない他プラグインの会員ロール.
		add_role( 'vkbm_test_other_plugin_customer', 'Other plugin customer', array( 'read' => true ) );

		$test_cases = [
			[
				'test_condition_name' => '購読者（予約顧客）の場合 => 使えず、作成済みのパスワードでの認証も拒否される',
				'role'                => 'subscriber',
				'add_caps'            => [],
				'restore_priority'    => null,
				'expected'            => [
					'available' => false,
					'auth'      => 'error:application_passwords_disabled_for_user',
					'rest'      => 'error:application_passwords_disabled_for_user',
				],
			],
			[
				'test_condition_name' => '他プラグインの会員ロール（予約顧客）の場合 => 使えない',
				'role'                => 'vkbm_test_other_plugin_customer',
				'add_caps'            => [],
				'restore_priority'    => null,
				'expected'            => [
					'available' => false,
					'auth'      => 'error:application_passwords_disabled_for_user',
					'rest'      => 'error:application_passwords_disabled_for_user',
				],
			],
			[
				'test_condition_name' => '管理者の場合 => 本体の既定どおり使える',
				'role'                => 'administrator',
				'add_caps'            => [],
				'restore_priority'    => null,
				'expected'            => [
					'available' => true,
					'auth'      => 'user',
					'rest'      => 'created',
				],
			],
			[
				'test_condition_name' => 'サイトオーナーの場合 => 本体の既定どおり使える',
				'role'                => Roles_Manager::ROLE_PROVIDER_SITE_OWNER,
				'add_caps'            => [],
				'restore_priority'    => null,
				'expected'            => [
					'available' => true,
					'auth'      => 'user',
					'rest'      => 'created',
				],
			],
			[
				'test_condition_name' => '事業者の場合 => 本体の既定どおり使える',
				'role'                => Roles_Manager::ROLE_PROVIDER_OWNER,
				'add_caps'            => [],
				'restore_priority'    => null,
				'expected'            => [
					'available' => true,
					'auth'      => 'user',
					'rest'      => 'created',
				],
			],
			[
				'test_condition_name' => '編集者の場合 => 本体の既定どおり使える',
				'role'                => 'editor',
				'add_caps'            => [],
				'restore_priority'    => null,
				'expected'            => [
					'available' => true,
					'auth'      => 'user',
					'rest'      => 'created',
				],
			],
			[
				'test_condition_name' => 'スタッフ（自分の予約の管理権限を持つ購読者）の場合 => 本体の既定どおり使える',
				'role'                => 'subscriber',
				'add_caps'            => [ Capabilities::MANAGE_OWN_RESERVATIONS ],
				'restore_priority'    => null,
				'expected'            => [
					'available' => true,
					'auth'      => 'user',
					'rest'      => 'created',
				],
			],
			[
				'test_condition_name' => '予約顧客でも、他のプラグインが優先度 20 で true に戻した場合 => 使える',
				'role'                => 'subscriber',
				'add_caps'            => [],
				'restore_priority'    => 20,
				'expected'            => [
					'available' => true,
					'auth'      => 'user',
					'rest'      => 'created',
				],
			],
		];

		try {
			foreach ( $test_cases as $index => $case ) {
				// テスト用ユーザーを作り、必要な権限を足す.
				$login   = 'app_password_1199_user_' . $index;
				$user_id = $this->factory()->user->create(
					[
						'user_login' => $login,
						'user_pass'  => 'CorrectPass123!',
						'role'       => $case['role'],
					]
				);
				$user    = get_userdata( $user_id );
				foreach ( $case['add_caps'] as $cap ) {
					$user->add_cap( $cap );
				}

				// プラグイン読み込み時に登録された分を外してからテスト対象のフックを登録し、
				// 必要なら他のプラグインが true に戻す状況を再現する.
				remove_all_filters( 'wp_is_application_passwords_available_for_user' );
				$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
				$shortcodes->register();
				if ( null !== $case['restore_priority'] ) {
					add_filter( 'wp_is_application_passwords_available_for_user', '__return_true', $case['restore_priority'] );
				}

				// 使えるかの判定.
				$available = wp_is_application_passwords_available_for_user( $user );

				// 作成済みのパスワードでの認証.
				$created = \WP_Application_Passwords::create_new_application_password( $user_id, [ 'name' => 'test' ] );
				$this->assertNotWPError( $created, $case['test_condition_name'] );
				$auth_result = wp_authenticate_application_password( null, $login, $created[0] );
				$auth        = is_wp_error( $auth_result ) ? 'error:' . $auth_result->get_error_code() : 'user';

				// 本人による REST からの作成.
				wp_set_current_user( $user_id );
				$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me/application-passwords' );
				$request->set_param( 'name', 'rest-test' );
				$response = rest_do_request( $request );
				$rest     = $response->is_error() ? 'error:' . $response->as_error()->get_error_code() : 'created';
				wp_set_current_user( 0 );

				$this->assertSame(
					$case['expected'],
					[
						'available' => $available,
						'auth'      => $auth,
						'rest'      => $rest,
					],
					$case['test_condition_name']
				);
			}
		} finally {
			wp_set_current_user( 0 );
			remove_role( 'vkbm_test_other_plugin_customer' );
			remove_filter( 'wp_is_application_passwords_available', '__return_true' );
			remove_filter( 'application_password_is_api_request', '__return_true' );
		}
	}

	/**
	 * issue #519: パスワード再設定を完了した後は、未認証だった顧客も標準ログインの経路でログインできること。
	 */
	public function test_block_unverified_email_login_allows_login_after_password_reset(): void {
		$original_settings = ( new Settings_Repository() )->get_settings();
		$this->set_email_verification_required( true );

		$user_id    = $this->create_user_with_verification_status( 'reset_then_login', Email_Verification::STATUS_UNVERIFIED );
		$shortcodes = new Testable_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
		$shortcodes->register();

		try {
			$before = wp_authenticate( 'reset_then_login', 'CorrectPass123!' );
			$this->assertWPError( $before, '再設定前は止まる' );

			$shortcodes->handle_after_password_reset( get_userdata( $user_id ), 'CorrectPass123!' );

			$after = wp_authenticate( 'reset_then_login', 'CorrectPass123!' );
			$this->assertInstanceOf( \WP_User::class, $after, '再設定後はログインできる' );
		} finally {
			( new Settings_Repository() )->update_settings( $original_settings );
		}
	}

	/**
	 * メール認証リンクの有効期限（#650）: 期限が保存されていない・0・過去の場合は認証済みにならず、未来の場合だけ認証済みになること。
	 */
	public function test_handle_email_verification_treats_missing_expiry_as_expired(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '有効期限が保存されていない => 期限切れとして扱い認証しない',
				'expires'             => null,
				'expected_verified'   => false,
			),
			array(
				'test_condition_name' => '有効期限が 0 => 期限切れとして扱い認証しない',
				'expires'             => 0,
				'expected_verified'   => false,
			),
			array(
				'test_condition_name' => '有効期限が過去 => 認証しない',
				'expires'             => time() - HOUR_IN_SECONDS,
				'expected_verified'   => false,
			),
			array(
				'test_condition_name' => '有効期限が未来 => 認証済みになる',
				'expires'             => time() + HOUR_IN_SECONDS,
				'expected_verified'   => true,
			),
		);

		$repository   = new Settings_Repository();
		$previous_get = $_GET;

		try {
			$service = new Settings_Service( $repository, new Settings_Sanitizer() );

			foreach ( $test_cases as $index => $case ) {
				$user_id = self::factory()->user->create( array( 'user_login' => 'verify_expiry_user_' . $index ) );
				$token   = 'token-' . $index;

				// 認証前の状態（未認証・トークンのハッシュ・有効期限）を用意する。
				update_user_meta( $user_id, Email_Verification::META_STATUS, '0' );
				update_user_meta( $user_id, 'vkbm_email_verify_token_hash', hash( 'sha256', $token ) );
				if ( null !== $case['expires'] ) {
					update_user_meta( $user_id, Email_Verification::META_TOKEN_EXPIRES, $case['expires'] );
				}

				$_GET = array( 'vkbm_verify_email' => $token );

				// リダイレクトで exit しないテスト用サブクラスで、メール内のリンクを開いた処理を走らせる。
				$shortcodes = new Testable_Auth_Shortcodes( $service );
				$shortcodes->handle_email_verification();

				$status = get_user_meta( $user_id, Email_Verification::META_STATUS, true );
				$this->assertSame( $case['expected_verified'], Email_Verification::STATUS_VERIFIED === $status, $case['test_condition_name'] );
			}
		} finally {
			$_GET = $previous_get;
		}
	}

	/**
	 * #1121: render_login_form() の「新規登録はこちら」のリンクを、ユーザー登録の設定と
	 * 渡されたリンク先に応じて出し分けること（登録を受け付けていなければ、指定があっても出さない）。
	 */
	public function test_render_login_form(): void {
		$service    = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$shortcodes = new Auth_Shortcodes( $service );
		$original   = get_option( 'users_can_register' );

		$test_cases = [
			[
				'test_condition_name' => '登録あり・リンク先の指定あり => 指定したリンク先を出す',
				'users_can_register'  => '1',
				'register_url'        => 'https://example.com/booking/?vkbm_auth=register',
				'expected_href'       => 'https://example.com/booking/?vkbm_auth=register',
			],
			[
				'test_condition_name' => '登録あり・リンク先の指定なし => コアの登録画面へのリンクを出す',
				'users_can_register'  => '1',
				'register_url'        => '',
				'expected_href'       => wp_registration_url(),
			],
			[
				'test_condition_name' => '登録なし・リンク先の指定あり => リンクを出さない',
				'users_can_register'  => '0',
				'register_url'        => 'https://example.com/booking/?vkbm_auth=register',
				'expected_href'       => null,
			],
			[
				'test_condition_name' => '登録なし・リンク先の指定なし => リンクを出さない',
				'users_can_register'  => '0',
				'register_url'        => '',
				'expected_href'       => null,
			],
		];

		foreach ( $test_cases as $case ) {
			// ユーザー登録の設定を切り替えてからフォームを描画する。
			update_option( 'users_can_register', $case['users_can_register'] );
			$html = $shortcodes->render_login_form( [ 'register_url' => $case['register_url'] ] );

			if ( null === $case['expected_href'] ) {
				$this->assertStringNotContainsString( 'vkbm-auth-form__footer--register-link', $html, $case['test_condition_name'] );
			} else {
				$this->assertStringContainsString( 'vkbm-auth-form__footer--register-link', $html, $case['test_condition_name'] );
				$this->assertStringContainsString( 'href="' . esc_url( $case['expected_href'] ) . '"', $html, $case['test_condition_name'] );
			}
		}

		update_option( 'users_can_register', $original );
	}

	/**
	 * プライバシーポリシーの設定（表示方法・固定ページ・URL）ごとの、同意欄の出し分けを用意する（#1168）。
	 *
	 * 既存の設定（URL だけ・外部サイトの URL・旧ドメインの URL・空）と、固定ページを選ぶ新しい設定の組み合わせ。
	 *
	 * @return array<int,array<string,mixed>> テストケース。
	 */
	private function get_privacy_policy_cases(): array {
		$this->set_permalink_structure( '/%postname%/' );
		$published_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'privacy',
				'post_status' => 'publish',
			)
		);
		$draft_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'draft-privacy',
				'post_status' => 'draft',
			)
		);
		$trash_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'trashed-privacy',
				'post_status' => 'trash',
			)
		);

		return array(
			array(
				'test_condition_name' => 'ページ指定・公開中の固定ページを選択（URL 無し） => そのページへのリンクで同意を求める（変更前は同意欄が出なかった）',
				'settings'            => array(
					'provider_privacy_policy_mode'    => 'url',
					'provider_privacy_policy_page_id' => $published_id,
					'provider_privacy_policy_url'     => '',
				),
				'expected_required'   => true,
				'expected_href'       => home_url( '/privacy/' ),
			),
			array(
				'test_condition_name' => 'ページ指定・公開中の固定ページと旧ドメインの URL（自動切り替え後） => 固定ページへのリンク',
				'settings'            => array(
					'provider_privacy_policy_mode'    => 'url',
					'provider_privacy_policy_page_id' => $published_id,
					'provider_privacy_policy_url'     => 'https://old.example.com/privacy/',
				),
				'expected_required'   => true,
				'expected_href'       => home_url( '/privacy/' ),
			),
			array(
				'test_condition_name' => 'ページ指定・下書きの固定ページだけ => リンクを出さないので、同意も求めない',
				'settings'            => array(
					'provider_privacy_policy_mode'    => 'url',
					'provider_privacy_policy_page_id' => $draft_id,
				),
				'expected_required'   => false,
				'expected_href'       => null,
			),
			array(
				'test_condition_name' => 'ページ指定・ゴミ箱の固定ページと残っている URL => 残っている URL へは戻さず、同意も求めない',
				'settings'            => array(
					'provider_privacy_policy_mode'    => 'url',
					'provider_privacy_policy_page_id' => $trash_id,
					'provider_privacy_policy_url'     => home_url( '/trashed-privacy/' ),
				),
				'expected_required'   => false,
				'expected_href'       => null,
			),
			array(
				'test_condition_name' => '既存の設定: ページ指定・外部サイトの URL だけ => その URL へのリンクで同意を求める（更新前と同じ）',
				'settings'            => array(
					'provider_privacy_policy_mode' => 'url',
					'provider_privacy_policy_url'  => 'https://external.example.com/privacy/',
				),
				'expected_required'   => true,
				'expected_href'       => 'https://external.example.com/privacy/',
			),
			array(
				'test_condition_name' => '既存の設定: ページ指定・旧ドメインの URL だけ => その URL へのリンク（外部サイトと区別できないため、更新前と同じ）',
				'settings'            => array(
					'provider_privacy_policy_mode' => 'url',
					'provider_privacy_policy_url'  => 'https://old.example.com/privacy/',
				),
				'expected_required'   => true,
				'expected_href'       => 'https://old.example.com/privacy/',
			),
			array(
				'test_condition_name' => '既存の設定: ページ指定で固定ページも URL も空 => 同意を求めない（更新前と同じ）',
				'settings'            => array(
					'provider_privacy_policy_mode' => 'url',
					'provider_privacy_policy_url'  => '',
				),
				'expected_required'   => false,
				'expected_href'       => null,
			),
			array(
				'test_condition_name' => '既存の設定: 本文を入力する方式 => 本文で同意を求める（リンクは無い）',
				'settings'            => array(
					'provider_privacy_policy_mode'    => 'content',
					'provider_privacy_policy_page_id' => $published_id,
					'provider_privacy_policy_content' => 'プライバシーポリシー本文',
				),
				'expected_required'   => true,
				'expected_href'       => null,
			),
			array(
				'test_condition_name' => '既存の設定: 表示しない（none）で URL が残っている => 同意を求めない',
				'settings'            => array(
					'provider_privacy_policy_mode' => 'none',
					'provider_privacy_policy_url'  => 'https://external.example.com/privacy/',
				),
				'expected_required'   => false,
				'expected_href'       => null,
			),
		);
	}

	/**
	 * render_registration_form() のプライバシーポリシーの同意欄が、リンク先を出せるときだけ出ることを検証する（#1168）。
	 */
	public function test_render_registration_form(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );
		$repository = new Settings_Repository();
		$service    = new Settings_Service( $repository, new Settings_Sanitizer() );

		foreach ( $this->get_privacy_policy_cases() as $case ) {
			// 利用規約は空にして、同意欄をプライバシーポリシーだけにする。
			update_option( Settings_Repository::OPTION_KEY, array_merge( array( 'provider_terms_of_service' => '' ), $case['settings'] ) );

			$html = ( new Testable_Auth_Shortcodes( $service ) )->render_registration_form();

			$this->assertSame(
				$case['expected_required'],
				false !== strpos( $html, 'name="vkbm_agree_privacy_policy"' ),
				$case['test_condition_name'] . '（同意欄）'
			);
			if ( null === $case['expected_href'] ) {
				$this->assertStringNotContainsString( 'target="_blank" rel="noopener noreferrer"', $html, $case['test_condition_name'] . '（リンクなし）' );
			} else {
				$this->assertStringContainsString( 'href="' . esc_url( $case['expected_href'] ) . '"', $html, $case['test_condition_name'] . '（リンク先）' );
			}
		}

		delete_option( Settings_Repository::OPTION_KEY );
		update_option( 'users_can_register', $original_registration );
		$this->set_permalink_structure( '' );
	}

	/**
	 * process_registration_request() が、フォームにプライバシーポリシーを出しているときだけ同意を必須にすることを検証する（#1168）。
	 *
	 * 表示（render_registration_form()）と同じ判定になっていることを、同じテストケースで確かめる。
	 */
	public function test_process_registration_request(): void {
		$original_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );
		$previous_post   = $_POST;
		$previous_server = $_SERVER;

		foreach ( $this->get_privacy_policy_cases() as $case ) {
			// 短時間の連続送信で止まらないよう回数制限を切り、利用規約は空にして同意の判定をプライバシーポリシーだけにする。
			update_option(
				Settings_Repository::OPTION_KEY,
				array_merge(
					array(
						'auth_rate_limit_enabled'   => false,
						'provider_terms_of_service' => '',
					),
					$case['settings']
				)
			);

			// 同意せずに送信する。ユーザーが作られないよう、パスワードは食い違わせる。
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'vkbm_registration_form'  => '1',
				'vkbm_registration_nonce' => wp_create_nonce( 'vkbm_registration_form' ),
				'user_login'              => 'privacyuser',
				'user_email'              => 'privacyuser@example.com',
				'user_pass'               => 'password123',
				'user_pass_confirm'       => 'password456',
				'kana_name'               => 'たろう',
				'phone_number'            => '090-0000-0000',
			);

			$shortcodes = new Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
			$shortcodes->handle_form_submission();

			$property = new \ReflectionProperty( $shortcodes, 'registration_errors' );
			$property->setAccessible( true );
			$errors = $property->getValue( $shortcodes );

			$this->assertInstanceOf( \WP_Error::class, $errors, $case['test_condition_name'] );
			$this->assertSame(
				$case['expected_required'],
				in_array( 'privacy_required', $errors->get_error_codes(), true ),
				$case['test_condition_name']
			);
		}

		$_POST   = $previous_post;
		$_SERVER = $previous_server;
		delete_option( Settings_Repository::OPTION_KEY );
		update_option( 'users_can_register', $original_registration );
		$this->set_permalink_structure( '' );
	}
}
