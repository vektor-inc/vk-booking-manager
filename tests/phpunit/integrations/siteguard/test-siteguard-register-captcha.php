<?php
/**
 * SiteGuard_Register_Captcha（予約ページの会員登録フォームに SiteGuard の新規ユーザー登録の画像認証欄を出す処理、#1215）のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Integrations\SiteGuard;

use VKBookingManager\Integrations\SiteGuard\SiteGuard_Login_Captcha;
use VKBookingManager\Integrations\SiteGuard\SiteGuard_Register_Captcha;
use VKBookingManager\Integrations\SiteGuard\SiteGuard_Rest_Api_Check;
use WP_Error;
use WP_UnitTestCase;

/**
 * 画像認証欄を出す条件（SiteGuard の設定値・SiteGuard の内部の処理の有無）と、出す HTML を検証する。
 *
 * @group integrations
 */
class SiteGuard_Register_Captcha_Test extends WP_UnitTestCase {

	/**
	 * テスト中に registration_errors へ登録した照合処理。
	 *
	 * @var array<int, array{0: object, 1: string}>
	 */
	private array $registered_filters = array();

	/**
	 * テスト後に SiteGuard の設定値・グローバル・フィルタを片付ける。
	 */
	public function tear_down(): void {
		$this->reset_state();
		parent::tear_down();
	}

	/**
	 * SiteGuard の状態を片付ける。
	 */
	private function reset_state(): void {
		foreach ( $this->registered_filters as $callback ) {
			remove_filter( 'registration_errors', $callback, 10 );
		}
		$this->registered_filters = array();
		unset( $GLOBALS[ SiteGuard_Login_Captcha::HANDLER_GLOBAL_NAME ] );
		delete_option( SiteGuard_Rest_Api_Check::OPTION_NAME );
	}

	/**
	 * SiteGuard の画像認証の処理の代わりになるオブジェクトを作る。
	 *
	 * @param string $kind 'normal'（SiteGuard と同じ出力）/ 'no_input'（入力欄の無い出力）/ 'login_only'（ログイン用の出力処理だけ持つ）。
	 * @return object 代わりのオブジェクト。
	 */
	public static function make_handler( string $kind = 'normal' ): object {
		if ( 'login_only' === $kind ) {
			return new class() {
				/**
				 * ログイン画面の出力処理だけを持つ。
				 */
				public function handler_login_form(): void {
					echo SiteGuard_Login_Captcha_Test::SITEGUARD_MARKUP; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- テスト用の固定値。
				}

				/**
				 * 照合処理（そのまま返す）。
				 *
				 * @param mixed $errors エラー。
				 * @return mixed そのまま返す。
				 */
				public function handler_registration_errors( $errors ) {
					return $errors;
				}
			};
		}

		return new class( $kind ) {
			/**
			 * 出力の種類。
			 *
			 * @var string
			 */
			private string $kind;

			/**
			 * コンストラクタ。
			 *
			 * @param string $kind 出力の種類。
			 */
			public function __construct( string $kind ) {
				$this->kind = $kind;
			}

			/**
			 * SiteGuard の新規ユーザー登録の出力処理の代わり。
			 */
			public function handler_register_form(): void {
				echo 'no_input' === $this->kind ? '<p>changed markup</p>' : SiteGuard_Login_Captcha_Test::SITEGUARD_MARKUP; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- テスト用の固定値。
			}

			/**
			 * SiteGuard の照合処理の代わり（画像認証の値が送られていなければエラーを返す）。
			 *
			 * @param WP_Error $errors エラー。
			 * @return WP_Error エラー。
			 */
			public function handler_registration_errors( $errors ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- テスト用の代わりの処理。
				if ( array_key_exists( 'siteguard_captcha', $_POST ) && array_key_exists( 'siteguard_captcha_prefix', $_POST ) ) {
					return $errors;
				}
				$new_errors = new WP_Error();
				$new_errors->add( 'siteguard-captcha-error', 'ERROR: Invalid CAPTCHA.' );
				return $new_errors;
			}
		};
	}

	/**
	 * Is_register_captcha_config(): SiteGuard と同じく、captcha_enable が '1' で captcha_registuser が '0' 以外のときだけ有効。
	 */
	public function test_is_register_captcha_config(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '画像認証が有効・新規ユーザー登録はひらがな（1） => 有効',
				'config'              => array(
					'captcha_enable'     => '1',
					'captcha_registuser' => '1',
				),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '画像認証が有効・新規ユーザー登録は英数字（2） => 有効',
				'config'              => array(
					'captcha_enable'     => '1',
					'captcha_registuser' => '2',
				),
				'expected'            => true,
			),
			array(
				'test_condition_name' => 'captcha_registuser のキーが無い => 有効（SiteGuard と同じ）',
				'config'              => array( 'captcha_enable' => '1' ),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '新規ユーザー登録が無効（0） => 無効',
				'config'              => array(
					'captcha_enable'     => '1',
					'captcha_registuser' => '0',
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'ログインだけ有効で新規ユーザー登録が無効 => 無効',
				'config'              => array(
					'captcha_enable'     => '1',
					'captcha_login'      => '1',
					'captcha_registuser' => '0',
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '画像認証が無効（0） => 無効',
				'config'              => array(
					'captcha_enable'     => '0',
					'captcha_registuser' => '1',
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '値が配列（想定外の型） => 無効',
				'config'              => array(
					'captcha_enable'     => '1',
					'captcha_registuser' => array( '1' ),
				),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '設定値が配列でない（option が無い） => 無効',
				'config'              => false,
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->assertSame( $case['expected'], SiteGuard_Register_Captcha::is_register_captcha_config( $case['config'] ), $case['test_condition_name'] );
		}
	}

	/**
	 * Is_login_captcha_config(): 共通化した後も、ログインの判定は新規ユーザー登録の設定の影響を受けない。
	 */
	public function test_login_config_is_independent_of_register_config(): void {
		$config = array(
			'captcha_enable'     => '1',
			'captcha_login'      => '0',
			'captcha_registuser' => '1',
		);

		$this->assertFalse( SiteGuard_Login_Captcha::is_login_captcha_config( $config ) );
		$this->assertTrue( SiteGuard_Register_Captcha::is_register_captcha_config( $config ) );
	}

	/**
	 * Render_field(): 新規ユーザー登録の画像認証が有効で SiteGuard の内部の処理が動く状態のときだけ欄を出す。
	 */
	public function test_render_field(): void {
		$enabled_config = array(
			'captcha_enable'     => '1',
			'captcha_registuser' => '1',
		);

		$test_cases = array(
			array(
				'test_condition_name' => 'SiteGuard 有効・新規ユーザー登録の画像認証有効・内部の処理あり => 欄を出す',
				'active'              => true,
				'config'              => $enabled_config,
				'handler'             => 'normal',
				'hooked'              => true,
				'expected'            => true,
			),
			array(
				'test_condition_name' => 'ログインだけ有効で新規ユーザー登録は無効 => 出さない',
				'active'              => true,
				'config'              => array(
					'captcha_enable'     => '1',
					'captcha_login'      => '1',
					'captcha_registuser' => '0',
				),
				'handler'             => 'normal',
				'hooked'              => true,
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'SiteGuard が無効化されている（設定値だけ残っている） => 出さない',
				'active'              => false,
				'config'              => $enabled_config,
				'handler'             => 'normal',
				'hooked'              => true,
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'グローバル $siteguard_captcha が無い => 出さない',
				'active'              => true,
				'config'              => $enabled_config,
				'handler'             => null,
				'hooked'              => false,
				'expected'            => false,
			),
			array(
				'test_condition_name' => '新規ユーザー登録の出力処理（handler_register_form）が無い => 出さない',
				'active'              => true,
				'config'              => $enabled_config,
				'handler'             => 'login_only',
				'hooked'              => true,
				'expected'            => false,
			),
			array(
				'test_condition_name' => '照合処理が registration_errors に登録されていない（サーバーが画像を作れない等） => 出さない',
				'active'              => true,
				'config'              => $enabled_config,
				'handler'             => 'normal',
				'hooked'              => false,
				'expected'            => false,
			),
			array(
				'test_condition_name' => '出力に入力欄が無い（出力の形が変わった） => 出さない',
				'active'              => true,
				'config'              => $enabled_config,
				'handler'             => 'no_input',
				'hooked'              => true,
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->reset_state();
			update_option( SiteGuard_Rest_Api_Check::OPTION_NAME, $case['config'] );
			if ( null !== $case['handler'] ) {
				$handler = self::make_handler( $case['handler'] );
				$GLOBALS[ SiteGuard_Login_Captcha::HANDLER_GLOBAL_NAME ] = $handler;
				if ( $case['hooked'] ) {
					$callback = array( $handler, SiteGuard_Register_Captcha::REGISTER_VERIFY_METHOD );
					add_filter( 'registration_errors', $callback, 10, 3 );
					$this->registered_filters[] = $callback;
				}
			}

			$captcha = new SiteGuard_Register_Captcha( $case['active'] );
			$level   = ob_get_level();
			$html    = $captcha->render_field();

			$this->assertSame( $level, ob_get_level(), $case['test_condition_name'] . '（出力バッファ）' );
			// 出力の形が変わったときは、欄を出す条件は満たしていても、render_field() が空文字を返す。
			$this->assertSame( $case['expected'] || 'no_input' === $case['handler'], $captcha->is_available(), $case['test_condition_name'] . '（is_available）' );

			if ( $case['expected'] ) {
				// ログインフォームと同じ枠・クラスで出す。
				$this->assertStringStartsWith( '<div class="vkbm-auth-form__field vkbm-auth-form__captcha">', $html, $case['test_condition_name'] );
				$this->assertMatchesRegularExpression( '/<label[^>]*class="vkbm-auth-form__label"/', $html, $case['test_condition_name'] );
				$this->assertStringContainsString( 'vkbm-auth-form__input', $html, $case['test_condition_name'] );
				$this->assertStringContainsString( 'name="siteguard_captcha_prefix"', $html, $case['test_condition_name'] );
			} else {
				$this->assertSame( '', $html, $case['test_condition_name'] );
			}
		}
	}

	/**
	 * ログイン用の判定は、新規ユーザー登録の照合処理だけが登録されていても欄を出さない（取り違えない）。
	 */
	public function test_login_captcha_is_not_available_with_register_hook_only(): void {
		update_option(
			SiteGuard_Rest_Api_Check::OPTION_NAME,
			array(
				'captcha_enable' => '1',
				'captcha_login'  => '1',
			)
		);
		$handler = self::make_handler();
		$GLOBALS[ SiteGuard_Login_Captcha::HANDLER_GLOBAL_NAME ] = $handler;
		$callback = array( $handler, SiteGuard_Register_Captcha::REGISTER_VERIFY_METHOD );
		add_filter( 'registration_errors', $callback, 10, 3 );
		$this->registered_filters[] = $callback;

		$this->assertFalse( ( new SiteGuard_Login_Captcha( true ) )->is_available() );
	}
}
