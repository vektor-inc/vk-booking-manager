<?php
/**
 * 予約ページの会員登録フォームに、SiteGuard WP Plugin の新規ユーザー登録の画像認証欄を出す。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Integrations\SiteGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SiteGuard の「新規ユーザー登録」の画像認証欄を、予約ページの会員登録フォーム用に組み立てるクラス（#1215）。
 *
 * ログインフォーム用の `SiteGuard_Login_Captcha` と同じ考え方で、欄の HTML は SiteGuard 自身の出力処理で作り、
 * 照合は SiteGuard が `registration_errors` フィルタで行う（当プラグインでは照合を外さない）。
 * 設定キー・出力メソッド・照合の登録先だけがログインと異なる。
 */
class SiteGuard_Register_Captcha extends SiteGuard_Login_Captcha {

	/**
	 * SiteGuard が新規ユーザー登録画面の画像認証欄を出力するメソッドの名前。
	 */
	public const REGISTER_RENDER_METHOD = 'handler_register_form';

	/**
	 * SiteGuard が新規ユーザー登録時に画像認証を照合するメソッドの名前（`registration_errors` に登録される）。
	 */
	public const REGISTER_VERIFY_METHOD = 'handler_registration_errors';

	/**
	 * SiteGuard の設定値が、新規ユーザー登録の画像認証を有効にしているかを返す。
	 *
	 * SiteGuard（1.8.11）と同じく、`captcha_enable` が `'1'` で、`captcha_registuser` が `'0'`（無効）以外のときに有効とみなす。
	 *
	 * @param mixed $config option `siteguard_config` の値。
	 * @return bool 有効なら true。
	 */
	public static function is_register_captcha_config( $config ): bool {
		return self::is_captcha_config_enabled( $config, 'captcha_registuser' );
	}

	/**
	 * この画面の画像認証が、設定値で有効かを返す。
	 *
	 * @param mixed $config option `siteguard_config` の値。
	 * @return bool 有効なら true。
	 */
	protected function is_config_enabled( $config ): bool {
		return self::is_register_captcha_config( $config );
	}

	/**
	 * 新規ユーザー登録画面の画像認証欄を出力するメソッドの名前を返す。
	 *
	 * @return string メソッド名。
	 */
	protected function get_render_method(): string {
		return self::REGISTER_RENDER_METHOD;
	}

	/**
	 * 画像認証を照合するフィルタの名前を返す。
	 *
	 * @return string フィルタ名。
	 */
	protected function get_verify_hook(): string {
		return 'registration_errors';
	}

	/**
	 * 画像認証を照合するメソッドの名前を返す。
	 *
	 * @return string メソッド名。
	 */
	protected function get_verify_method(): string {
		return self::REGISTER_VERIFY_METHOD;
	}
}
