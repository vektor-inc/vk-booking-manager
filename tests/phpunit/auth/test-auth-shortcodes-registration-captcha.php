<?php
/**
 * 会員登録の registration_errors フィルターと、SiteGuard WP Plugin の新規ユーザー登録の画像認証欄（#1215）のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Auth;

use VKBookingManager\Auth\Auth_Shortcodes;
use VKBookingManager\Integrations\SiteGuard\SiteGuard_Login_Captcha;
use VKBookingManager\Integrations\SiteGuard\SiteGuard_Register_Captcha;
use VKBookingManager\Integrations\SiteGuard\SiteGuard_Rest_Api_Check;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use VKBookingManager\Tests\Integrations\SiteGuard\SiteGuard_Register_Captcha_Test;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- リダイレクトとページキャッシュを抑えるテスト用クラスを同じファイルに置く。

/**
 * リダイレクトで処理を止めず、ページキャッシュから外す処理を呼んだ回数を記録するテスト用ショートコード。
 */
class Register_Captcha_Auth_Shortcodes extends Auth_Shortcodes {
	/**
	 * ページキャッシュから外す処理を呼んだ回数。
	 *
	 * @var int
	 */
	public $page_cache_disabled_count = 0;

	/**
	 * 定数とヘッダーの代わりに、呼ばれた回数を数える。
	 */
	protected function disable_page_cache(): void {
		++$this->page_cache_disabled_count;
	}

	/**
	 * テストではリダイレクトしない。
	 *
	 * @param string $url リダイレクト先。
	 */
	protected function redirect_and_exit( string $url ): void {
		unset( $url );
	}

	/**
	 * テストでは Cookie を設定しない。
	 *
	 * @param string      $name    Cookie 名。
	 * @param string      $message 内容。
	 * @param string|null $path    パス。
	 */
	protected function set_notice_cookie( string $name, string $message, ?string $path = null ): void {
		unset( $name, $message, $path );
	}
}

/**
 * 会員登録でユーザーを作る前に registration_errors を通すこと、画像認証欄の出し分け・位置・ページキャッシュの扱いを検証する。
 *
 * @group auth
 */
class Auth_Shortcodes_Registration_Captcha_Test extends WP_UnitTestCase {

	/**
	 * テスト前のスーパーグローバル。
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $previous_globals = array();

	/**
	 * 元の会員登録設定。
	 *
	 * @var mixed
	 */
	private $previous_registration;

	/**
	 * テスト中に registration_errors へ登録した処理。
	 *
	 * @var array<int, array{0: object, 1: string}>
	 */
	private array $registered_filters = array();

	/**
	 * スーパーグローバルを退避し、会員登録を有効にする。
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
		$this->previous_globals      = array(
			'post'    => $_POST, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- テスト後に戻す。
			'server'  => $_SERVER,
			'request' => $_REQUEST,
		);
		$this->previous_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );
	}

	/**
	 * スーパーグローバル・SiteGuard の状態・フィルタを戻す。
	 */
	public function tear_down(): void {
		$_POST    = $this->previous_globals['post'];
		$_SERVER  = $this->previous_globals['server'];
		$_REQUEST = $this->previous_globals['request'];
		update_option( 'users_can_register', $this->previous_registration );
		foreach ( $this->registered_filters as $callback ) {
			remove_filter( 'registration_errors', $callback, 10 );
		}
		$this->registered_filters = array();
		remove_all_filters( 'registration_errors' );
		unset( $GLOBALS[ SiteGuard_Login_Captcha::HANDLER_GLOBAL_NAME ] );
		delete_option( SiteGuard_Rest_Api_Check::OPTION_NAME );
		delete_option( Settings_Repository::OPTION_KEY );
		parent::tear_down();
	}

	/**
	 * 画像認証の状態に応じてショートコードの処理を作る。
	 *
	 * @param bool $captcha 画像認証欄を出せる状態にするか。
	 * @return Register_Captcha_Auth_Shortcodes ショートコードの処理。
	 */
	private function make_shortcodes( bool $captcha = false ): Register_Captcha_Auth_Shortcodes {
		delete_option( Settings_Repository::OPTION_KEY );

		if ( $captcha ) {
			update_option(
				SiteGuard_Rest_Api_Check::OPTION_NAME,
				array(
					'captcha_enable'     => '1',
					'captcha_registuser' => '1',
				)
			);
			$handler = SiteGuard_Register_Captcha_Test::make_handler();
			$GLOBALS[ SiteGuard_Login_Captcha::HANDLER_GLOBAL_NAME ] = $handler;
			$callback = array( $handler, SiteGuard_Register_Captcha::REGISTER_VERIFY_METHOD );
			add_filter( 'registration_errors', $callback, 10, 3 );
			$this->registered_filters[] = $callback;
		}

		return new Register_Captcha_Auth_Shortcodes(
			new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ),
			null,
			new SiteGuard_Register_Captcha( $captcha )
		);
	}

	/**
	 * 会員登録の POST を再現して送信処理を実行する。
	 *
	 * @param Register_Captcha_Auth_Shortcodes $shortcodes ショートコードの処理。
	 * @param string                           $login      ユーザー名。
	 * @param array<string, string>            $extra      追加で POST する値。
	 */
	private function submit_registration( Register_Captcha_Auth_Shortcodes $shortcodes, string $login, array $extra = array() ): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge(
			array(
				'vkbm_registration_form'      => '1',
				'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
				'user_login'                  => $login,
				'user_email'                  => $login . '@example.com',
				'user_pass'                   => 'password123',
				'user_pass_confirm'           => 'password123',
				'last_name'                   => '山田',
				'first_name'                  => '太郎',
				'kana_name'                   => 'やまだたろう',
				'phone_number'                => '09000000000',
				'vkbm_agree_terms_of_service' => '1',
				'vkbm_agree_privacy_policy'   => '1',
			),
			$extra
		);
		$shortcodes->handle_form_submission();
	}

	/**
	 * 送信処理が保持している会員登録のエラーを返す。
	 *
	 * @param Auth_Shortcodes $shortcodes ショートコードの処理。
	 * @return WP_Error エラー。
	 */
	private function get_registration_errors( Auth_Shortcodes $shortcodes ): WP_Error {
		$property = new \ReflectionProperty( Auth_Shortcodes::class, 'registration_errors' );
		$property->setAccessible( true );
		$errors = $property->getValue( $shortcodes );
		$this->assertInstanceOf( WP_Error::class, $errors );
		return $errors;
	}

	/**
	 * Registration_errors の結果で、登録できる・できないが決まる。
	 */
	public function test_registration_runs_registration_errors_filter(): void {
		$test_cases = array(
			array(
				'test_condition_name' => 'フィルターが無い => 従来どおり登録できる',
				'error_code'          => '',
				'expected_user'       => true,
				'expected_error_code' => '',
			),
			array(
				'test_condition_name' => 'フィルターがエラーを足さない => 従来どおり登録できる',
				'error_code'          => 'noop',
				'expected_user'       => true,
				'expected_error_code' => '',
			),
			array(
				'test_condition_name' => 'フィルターがエラーを足す => 登録されずエラーが残る',
				'error_code'          => 'spam_detected',
				'expected_user'       => false,
				'expected_error_code' => 'spam_detected',
			),
		);

		foreach ( $test_cases as $index => $case ) {
			remove_all_filters( 'registration_errors' );
			$received = array();
			if ( '' !== $case['error_code'] ) {
				add_filter(
					'registration_errors',
					static function ( $errors, $login, $email ) use ( $case, &$received ) {
						$received = array( $login, $email );
						if ( 'noop' !== $case['error_code'] ) {
							$errors->add( $case['error_code'], 'blocked' );
						}
						return $errors;
					},
					10,
					3
				);
			}

			$login      = 'regerr' . $index;
			$shortcodes = $this->make_shortcodes();
			$this->submit_registration( $shortcodes, $login );

			$name = $case['test_condition_name'];
			$this->assertSame( $case['expected_user'], get_user_by( 'login', $login ) instanceof \WP_User, $name . '（ユーザー作成）' );
			$codes = $this->get_registration_errors( $shortcodes )->get_error_codes();
			if ( '' === $case['expected_error_code'] ) {
				$this->assertSame( array(), $codes, $name . '（エラー）' );
			} else {
				$this->assertSame( array( $case['expected_error_code'] ), $codes, $name . '（エラー）' );
			}
			if ( '' !== $case['error_code'] ) {
				$this->assertSame( array( $login, $login . '@example.com' ), $received, $name . '（フィルターへ渡す引数）' );
			}
		}
	}

	/**
	 * SiteGuard の照合（registration_errors）が、画像認証の答えが無いと登録を止める。
	 */
	public function test_registration_is_blocked_by_siteguard_captcha_verification(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '画像認証の答えが合う => 登録できる',
				'captcha_answer'      => 'ok',
				'expected_user'       => true,
			),
			array(
				'test_condition_name' => '画像認証の答えが無い => 登録されない',
				'captcha_answer'      => '',
				'expected_user'       => false,
			),
		);

		foreach ( $test_cases as $index => $case ) {
			$post_extra = '' === $case['captcha_answer'] ? array() : array(
				'siteguard_captcha'        => $case['captcha_answer'],
				'siteguard_captcha_prefix' => '123456',
			);
			$login       = 'regcap' . $index;
			$shortcodes  = $this->make_shortcodes( true );
			$this->submit_registration( $shortcodes, $login, $post_extra );

			$this->assertSame( $case['expected_user'], get_user_by( 'login', $login ) instanceof \WP_User, $case['test_condition_name'] );
			$codes = $this->get_registration_errors( $shortcodes )->get_error_codes();
			$this->assertSame( $case['expected_user'] ? array() : array( 'siteguard-captcha-error' ), $codes, $case['test_condition_name'] . '（エラー）' );
		}
	}

	/**
	 * 画像認証欄の出し分けと位置。
	 */
	public function test_render_registration_form_captcha_field(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '画像認証が使えない => 欄を出さない・ページキャッシュに触れない',
				'captcha'             => false,
				'expected_field'      => false,
				'expected_cache'      => 0,
			),
			array(
				'test_condition_name' => '画像認証が使える => 欄を出す・ページキャッシュから外す',
				'captcha'             => true,
				'expected_field'      => true,
				'expected_cache'      => 1,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->reset_siteguard();
			$shortcodes = $this->make_shortcodes( $case['captcha'] );
			$html       = $shortcodes->render_registration_form();

			$name = $case['test_condition_name'];
			$pos  = strpos( $html, 'vkbm-auth-form__captcha' );
			$this->assertSame( $case['expected_field'], false !== $pos, $name . '（欄）' );
			$this->assertSame( $case['expected_cache'], $shortcodes->page_cache_disabled_count, $name . '（ページキャッシュ）' );
			// 画像認証以外の欄は今までどおり出る。
			$this->assertStringContainsString( 'name="vkbm_hp_email"', $html, $name . '（honeypot）' );
			$this->assertStringContainsString( 'name="user_pass_confirm"', $html, $name . '（確認パスワード）' );
			if ( $case['expected_field'] ) {
				$this->assertStringContainsString( 'name="siteguard_captcha"', $html, $name . '（入力欄）' );
				$this->assertGreaterThan( strpos( $html, 'name="user_pass_confirm"' ), $pos, $name . '（パスワード欄の後）' );
				$this->assertLessThan( strpos( $html, 'vkbm-auth-form__honeypot' ), $pos, $name . '（送信ボタンの前）' );
				$this->assertLessThan( strpos( $html, 'vkbm-auth-button' ), $pos, $name . '（送信ボタンの前）' );
			}
		}
	}

	/**
	 * Maybe_disable_page_cache_for_register_captcha(): 会員登録フォームのショートコードを置いたページで、画像認証欄を出すときだけ外す。
	 */
	public function test_maybe_disable_page_cache_for_register_captcha(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '登録フォームのページ・画像認証が使える・未ログイン => 外す',
				'content'             => '[vkbm_register_form]',
				'captcha'             => true,
				'logged_in'           => false,
				'can_register'        => true,
				'expected'            => 1,
			),
			array(
				'test_condition_name' => '画像認証が使えない => 外さない',
				'content'             => '[vkbm_register_form]',
				'captcha'             => false,
				'logged_in'           => false,
				'can_register'        => true,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '登録フォームが無いページ => 外さない',
				'content'             => 'plain',
				'captcha'             => true,
				'logged_in'           => false,
				'can_register'        => true,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => 'ログイン中 => 外さない',
				'content'             => '[vkbm_register_form]',
				'captcha'             => true,
				'logged_in'           => true,
				'can_register'        => true,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '会員登録を受け付けていない => 外さない',
				'content'             => '[vkbm_register_form]',
				'captcha'             => true,
				'logged_in'           => false,
				'can_register'        => false,
				'expected'            => 0,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->reset_siteguard();
			update_option( 'users_can_register', $case['can_register'] ? 1 : 0 );
			wp_set_current_user( $case['logged_in'] ? self::factory()->user->create() : 0 );
			$page_id = self::factory()->post->create(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_content' => $case['content'],
				)
			);
			$this->go_to( get_permalink( $page_id ) );

			$shortcodes = $this->make_shortcodes( $case['captcha'] );
			$shortcodes->maybe_disable_page_cache_for_register_captcha();

			$this->assertSame( $case['expected'], $shortcodes->page_cache_disabled_count, $case['test_condition_name'] );
		}
	}

	/**
	 * SiteGuard の状態を初期化する。
	 */
	private function reset_siteguard(): void {
		foreach ( $this->registered_filters as $callback ) {
			remove_filter( 'registration_errors', $callback, 10 );
		}
		$this->registered_filters = array();
		unset( $GLOBALS[ SiteGuard_Login_Captcha::HANDLER_GLOBAL_NAME ] );
		delete_option( SiteGuard_Rest_Api_Check::OPTION_NAME );
	}
}
