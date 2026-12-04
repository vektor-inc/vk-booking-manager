<?php
/**
 * 会員登録とプロフィール編集の姓名必須設定のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Auth;

use VKBookingManager\Auth\Auth_Shortcodes;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- リダイレクトを抑えるテスト用クラスを同じファイルに置く。

/**
 * リダイレクトで処理を止めないテスト用ショートコード。
 */
class Name_Required_Auth_Shortcodes extends Auth_Shortcodes {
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
	 * @param string      $name Cookie 名。
	 * @param string      $message 内容。
	 * @param string|null $path パス。
	 */
	protected function set_notice_cookie( string $name, string $message, ?string $path = null ): void {
		unset( $name, $message, $path );
	}
}

/**
 * 姓名の表示と入力チェックを検証する。
 *
 * @group auth
 */
class Auth_Shortcodes_Name_Required_Test extends WP_UnitTestCase {
	/**
	 * 元の POST。
	 *
	 * @var array<string,mixed>
	 */
	private $previous_post;
	/**
	 * 元の SERVER。
	 *
	 * @var array<string,mixed>
	 */
	private $previous_server;
	/**
	 * 元の会員登録設定。
	 *
	 * @var mixed
	 */
	private $previous_registration;

	/**
	 * 入力状態を退避して会員登録を有効にする。
	 */
	public function set_up(): void {
		parent::set_up();
		$this->previous_post         = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- テスト後に戻す。
		$this->previous_server       = $_SERVER;
		$this->previous_registration = get_option( 'users_can_register' );
		update_option( 'users_can_register', 1 );
	}

	/**
	 * 入力状態を戻す。
	 */
	public function tear_down(): void {
		$_POST   = $this->previous_post;
		$_SERVER = $this->previous_server;
		update_option( 'users_can_register', $this->previous_registration );
		delete_option( Settings_Repository::OPTION_KEY );
		parent::tear_down();
	}

	/**
	 * 設定に応じてフォーム処理を作る。
	 *
	 * @param bool|null $required 必須設定。null ならキーを保存しない。
	 * @return Name_Required_Auth_Shortcodes ショートコード。
	 */
	private function build_shortcodes( ?bool $required ): Name_Required_Auth_Shortcodes {
		delete_option( Settings_Repository::OPTION_KEY );
		if ( null !== $required ) {
			update_option( Settings_Repository::OPTION_KEY, array( 'customer_name_required' => $required ) );
		}
		return new Name_Required_Auth_Shortcodes( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
	}

	/**
	 * 表示時の姓名両方の必須印と required 属性を検証する。
	 */
	public function test_render_name_fields(): void {
		wp_set_current_user( $this->factory()->user->create() );
		foreach ( array( null, false, true ) as $required ) {
			$shortcodes = $this->build_shortcodes( $required );
			foreach ( array(
				'register' => $shortcodes->render_registration_form(),
				'profile'  => $shortcodes->render_profile_form(),
			) as $prefix => $html ) {
				foreach ( array( 'last', 'first' ) as $field ) {
					$this->assertSame( 1, preg_match( '/<input[^>]*id="vkbm-' . $prefix . '-' . $field . '"[^>]*>/s', $html, $input ) );
					$this->assertSame( (bool) $required, (bool) preg_match( '/\srequired[\s>]/', $input[0] ) );
					$this->assertSame( 1, preg_match( '/<label[^>]*for="vkbm-' . $prefix . '-' . $field . '"[^>]*>(.*?)<\/label>/s', $html, $label ) );
					$this->assertSame( (bool) $required, false !== strpos( $label[1], 'vkbm-auth-form__required' ) );
				}
			}
		}
	}

	/**
	 * 姓名が空の会員登録を、設定と空欄の組み合わせごとに検証する。
	 */
	public function test_registration_name_validation(): void {
		$cases = array(
			array( null, '', '', false, false ),
			array( true, '', '太郎', true, false ),
			array( true, '山田', '', false, true ),
			array( false, '', '', false, false ),
			array( true, '　', '太郎', true, false ),
			array( true, '山田', ' 　', false, true ),
		);
		foreach ( $cases as $index => $case ) {
			list( $required, $last, $first, $last_error, $first_error ) = $case;
			$_SERVER['REQUEST_METHOD']                                  = 'POST';
			$_POST      = array(
				'vkbm_registration_form'      => '1',
				'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
				'user_login'                  => 'namereq' . $index,
				'user_email'                  => 'namereq' . $index . '@example.com',
				'user_pass'                   => 'password123',
				'user_pass_confirm'           => 'password123',
				'last_name'                   => $last,
				'first_name'                  => $first,
				'kana_name'                   => 'やまだたろう',
				'phone_number'                => '09000000000',
				'vkbm_agree_terms_of_service' => '1',
				'vkbm_agree_privacy_policy'   => '1',
			);
			$shortcodes = $this->build_shortcodes( $required );
			$shortcodes->handle_form_submission();
			$user     = get_user_by( 'login', 'namereq' . $index );
			$property = new \ReflectionProperty( Auth_Shortcodes::class, 'registration_errors' );
			$property->setAccessible( true );
			$errors = $property->getValue( $shortcodes );
			$this->assertSame( ! $last_error && ! $first_error, $user instanceof \WP_User, 'ケース ' . $index . ': ' . implode( ',', $errors->get_error_codes() ) );
			$this->assertSame( $last_error, in_array( 'missing_last_name', $errors->get_error_codes(), true ) );
			$this->assertSame( $first_error, in_array( 'missing_first_name', $errors->get_error_codes(), true ) );
		}
	}

	/**
	 * 既存会員は次のプロフィール保存時だけ姓名を求められることを検証する。
	 */
	public function test_profile_name_validation(): void {
		foreach ( array( array( null, '', '', false, false ), array( true, '', '太郎', true, false ), array( true, '山田', '', false, true ) ) as $index => $case ) {
			list( $required, $last, $first, $last_error, $first_error ) = $case;
			$user_id = $this->factory()->user->create( array( 'user_email' => 'nameprofile' . $index . '@example.com' ) );
			update_user_meta( $user_id, 'last_name', '旧姓' );
			update_user_meta( $user_id, 'first_name', '旧名' );
			wp_set_current_user( $user_id );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'vkbm_profile_form'  => '1',
				'vkbm_profile_nonce' => wp_create_nonce( 'vkbm_profile_form' ),
				'user_email'         => 'nameprofile' . $index . '@example.com',
				'last_name'          => $last,
				'first_name'         => $first,
				'kana_name'          => 'やまだたろう',
				'phone_number'       => '09000000000',
			);
			$shortcodes                = $this->build_shortcodes( $required );
			$shortcodes->handle_form_submission();
			$property = new \ReflectionProperty( Auth_Shortcodes::class, 'profile_errors' );
			$property->setAccessible( true );
			$errors = $property->getValue( $shortcodes );
			$codes  = $errors instanceof \WP_Error ? $errors->get_error_codes() : array();
			$this->assertSame( $last_error, in_array( 'missing_last_name', $codes, true ) );
			$this->assertSame( $first_error, in_array( 'missing_first_name', $codes, true ) );
			if ( null === $required ) {
				$this->assertSame( '', (string) get_user_meta( $user_id, 'last_name', true ) );
				$this->assertSame( '', (string) get_user_meta( $user_id, 'first_name', true ) );
			} else {
				$this->assertSame( '旧姓', (string) get_user_meta( $user_id, 'last_name', true ) );
				$this->assertSame( '旧名', (string) get_user_meta( $user_id, 'first_name', true ) );
			}
		}
	}

	/**
	 * 全角スペースだけのふりがなは、設定にかかわらず未入力として断ることを検証する。
	 */
	public function test_registration_rejects_full_width_space_kana(): void {
		// 姓名を任意にしたまま、ふりがなに全角スペースだけを入れて登録する.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'vkbm_registration_form'      => '1',
			'vkbm_registration_nonce'     => wp_create_nonce( 'vkbm_registration_form' ),
			'user_login'                  => 'kanablank',
			'user_email'                  => 'kanablank@example.com',
			'user_pass'                   => 'password123',
			'user_pass_confirm'           => 'password123',
			'last_name'                   => '山田',
			'first_name'                  => '太郎',
			'kana_name'                   => '　　',
			'phone_number'                => '09000000000',
			'vkbm_agree_terms_of_service' => '1',
			'vkbm_agree_privacy_policy'   => '1',
		);
		$shortcodes                = $this->build_shortcodes( false );
		$shortcodes->handle_form_submission();

		// ふりがなのエラーが出て、会員が作られないこと.
		$property = new \ReflectionProperty( Auth_Shortcodes::class, 'registration_errors' );
		$property->setAccessible( true );
		$errors = $property->getValue( $shortcodes );
		$this->assertContains( 'missing_kana_name', $errors->get_error_codes() );
		$this->assertFalse( get_user_by( 'login', 'kanablank' ) );
	}
}
