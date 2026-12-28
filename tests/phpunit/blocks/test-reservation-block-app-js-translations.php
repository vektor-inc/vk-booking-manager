<?php
/**
 * 予約ブロックの app.js 用の翻訳 JSON に、reservation/ 直下のファイルの文言が統合されていることのテスト。
 *
 * 画面では app.js 用の JSON だけが読み込まれる。bin/merge-json-translations.js の
 * reservationBundledFiles に書き漏らすと、その文言だけ英語のまま表示される。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Blocks;

use WP_UnitTestCase;

/**
 * 予約ブロックの app.js 用の翻訳 JSON のテスト。
 *
 * @group blocks
 */
class Reservation_Block_App_Js_Translations_Test extends WP_UnitTestCase {
	private const APP_JS_JSON = 'vk-booking-manager-ja-5a65dc19bd83bf90afeedaaf518e966b.json';

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_bundled_messages(): array {
		return array(
			'pricing.js の無料表示'              => array( 'Free' ),
			'guest-booking.js の名前の入力チェック'   => array( 'Please enter your name.' ),
			'guest-booking.js のメールの入力チェック'  => array( 'Please enter your email address.' ),
			'guest-booking.js の電話番号の入力チェック' => array( 'Please enter your phone number.' ),
			'view-visibility.js の設定欄' => array( 'Visibility on booking screens' ),
			'view-visibility.js の最後の画面' => array( 'To hide this block on this screen, select another screen first.' ),
		);
	}

	/**
	 * 実際に予約編集スクリプトへ返す JSON に設定欄の日本語訳がある。
	 *
	 * @return void
	 */
	public function test_reservation_editor_translation_file_contains_visibility_labels(): void {
		$path = vkbm_plugin()->filter_script_translation_file(
			VKBM_PLUGIN_DIR_PATH . 'languages/' . self::APP_JS_JSON,
			'vk-booking-manager-reservation-editor-script',
			'vk-booking-manager'
		);
		$this->assertIsString( $path );
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( '予約画面での表示' ), $data['locale_data']['messages']['Visibility on booking screens'] ?? null );
		$this->assertSame( array( 'この画面で隠すには、先にほかの画面を選んでください。' ), $data['locale_data']['messages']['To hide this block on this screen, select another screen first.'] ?? null );
		$this->assertArrayNotHasKey( 'At least one screen must remain visible.', $data['locale_data']['messages'] );
	}

	/**
	 * @dataProvider provide_bundled_messages
	 */
	public function test_app_js_json_contains_message( string $message ): void {
		$path = dirname( __DIR__, 3 ) . '/languages/' . self::APP_JS_JSON;
		$this->assertFileExists( $path );

		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsArray( $data );

		$messages = $data['locale_data']['messages'] ?? array();
		$this->assertArrayHasKey( $message, $messages );
		if ( 'Free' === $message ) {
			$this->assertSame( array( '無料' ), $messages[ $message ] );
		}
	}

	/**
	 * PHP 用の日本語カタログにも Free の翻訳がある。
	 */
	public function test_php_translation_catalog_contains_free(): void {
		$catalog = require dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.l10n.php';
		$this->assertSame( '無料', $catalog['messages']['Free'] ?? null );
	}
	/** 空の訳が原文へのフォールバックや既存メールを消さない。 */
	public function test_php_translation_catalog_has_no_empty_translations(): void {
		$catalog = require dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.l10n.php';
		$this->assertNotEmpty( $catalog['messages'] );
		foreach ( $catalog['messages'] as $original => $translation ) {
			$this->assertNotSame( '', $translation, $original );
		}
		foreach ( array(
			'Other'                   => 'その他',
			'Select at least one %s.' => '%sを1つ以上選んでください。',
			'Select the starting month when granting the ticket to a member.' => '使い始める月は、会員に付与するときに選びます。',
		) as $original => $translation ) {
			$this->assertSame( $translation, $catalog['messages'][ $original ] );
		}
		$this->assertSame( '+ 指名料 ¥500', sprintf( $catalog['messages']['+ %1$s %2$s'] ?? '+ %1$s %2$s', '指名料', '¥500' ) );
	}
}
