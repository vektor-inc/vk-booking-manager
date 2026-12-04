<?php
/**
 * 案内の保存とメールへの選択を検証する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\ProviderSettings;

use VKBookingManager\ProviderSettings\Email_Guidance;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

/** 案内のサニタイズと部分更新。 */
class Email_Guidance_Test extends WP_UnitTestCase {
	/** 保存済みの案内を各テスト後に消す。 */
	public function tear_down(): void {
		delete_option( Settings_Repository::OPTION_KEY );
		parent::tear_down();
	}

	/** 不正値・空欄・重複 ID を除き、文章の長さを制限する。 */
	public function test_sanitize_items(): void {
		$rows = Email_Guidance::sanitize(
			array(
				array(
					'id'           => 'cf_abc12345',
					'text'         => '<b>' . str_repeat( 'あ', 1002 ) . '</b>',
					'targets'      => array( 'pending_customer', 'evil' ),
					'translations' => array(
						'en_US' => '<i>English</i>',
						'bad!'  => 'X',
					),
				),
				array(
					'id'   => 'cf_abc12345',
					'text' => '重複',
				),
				array(
					'id'   => '../bad',
					'text' => '不正',
				),
				array(
					'id'      => 'cf_empty',
					'text'    => '',
					'targets' => array( 'confirmed_customer' ),
				),
			)
		);
		$this->assertCount( 1, $rows );
		$this->assertSame( 1000, mb_strlen( $rows[0]['text'] ) );
		$this->assertStringNotContainsString( '<b>', $rows[0]['text'] );
		$this->assertSame( array( 'pending_customer' ), $rows[0]['targets'] );
		$this->assertSame( array( 'en_US' => 'English' ), $rows[0]['translations'] );
	}

	/** 訳、基本文、通知の対象外を確認する。 */
	public function test_texts_for_target_and_locale(): void {
		$rows = Email_Guidance::sanitize(
			array(
				array(
					'id'           => 'cf_first',
					'text'         => '駐車場',
					'targets'      => array( 'confirmed_customer' ),
					'translations' => array( 'en_US' => 'Parking' ),
				),
				array(
					'id'      => 'cf_second',
					'text'    => '持ち物',
					'targets' => array( 'confirmed_customer', 'reminder_customer' ),
				),
			)
		);
		$this->assertSame( array( 'Parking', '持ち物' ), Email_Guidance::texts_for( $rows, 'confirmed_customer', 'en_US' ) );
		$this->assertSame( array( '駐車場', '持ち物' ), Email_Guidance::texts_for( $rows, 'confirmed_customer', 'ja' ) );
		$this->assertSame( array( '持ち物' ), Email_Guidance::texts_for( $rows, 'reminder_customer', 'en_US' ) );
		$this->assertSame( array(), Email_Guidance::texts_for( $rows, 'pending_provider', 'en_US' ) );
	}

	/** 別タブと多言語タブの保存で既存の文と対象が残る。 */
	public function test_partial_save(): void {
		$repository = new Settings_Repository();
		$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
		$initial    = array(
			'id'           => 'cf_keep',
			'text'         => '基本',
			'targets'      => array( 'pending_customer' ),
			'translations' => array( 'en_US' => 'Old' ),
		);
		update_option( Settings_Repository::OPTION_KEY, array( Email_Guidance::KEY => array( $initial ) ) );
		$service->save_settings( array( 'provider_name' => '店' ) );
		$this->assertSame( $initial, get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ][0] );
		$service->save_settings( array( Email_Guidance::TRANSLATIONS_KEY => array( 'en_US' => array( 'cf_keep' => 'New' ) ) ) );
		$changed = get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ][0];
		$this->assertSame( '基本', $changed['text'] );
		$this->assertSame( array( 'pending_customer' ), $changed['targets'] );
		$this->assertSame( 'New', $changed['translations']['en_US'] );
		$service->save_settings(
			array(
				Email_Guidance::SUBMITTED_KEY => '1',
				Email_Guidance::KEY           => array(
					array(
						'id'      => 'cf_keep',
						'text'    => '新しい基本文',
						'targets' => array( 'confirmed_customer' ),
					),
				),
			)
		);
		$changed = get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ][0];
		$this->assertSame( '新しい基本文', $changed['text'] );
		$this->assertSame( array( 'confirmed_customer' ), $changed['targets'] );
		$this->assertSame( 'New', $changed['translations']['en_US'] );
		$service->save_settings( array( Email_Guidance::SUBMITTED_KEY => '1' ) );
		$this->assertSame( array(), get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ] );
	}

	/** 同一フォームから組と訳が届いても、組の編集と ID ごとの訳を保存する。 */
	public function test_save_items_and_translations_together(): void {
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		update_option(
			Settings_Repository::OPTION_KEY,
			array(
				Email_Guidance::KEY => array(
					array( 'id' => 'cf_first', 'text' => '最初', 'targets' => array( 'pending_customer' ), 'translations' => array( 'en_US' => 'First' ) ),
					array( 'id' => 'cf_delete', 'text' => '削除', 'targets' => array( 'pending_customer' ), 'translations' => array( 'en_US' => 'Delete' ) ),
					array( 'id' => 'cf_last', 'text' => '最後', 'targets' => array( 'pending_customer' ), 'translations' => array( 'en_US' => 'Last' ) ),
				),
			)
		);
		$service->save_settings(
			array(
				Email_Guidance::SUBMITTED_KEY    => '1',
				Email_Guidance::KEY              => array(
					array( 'id' => 'cf_last', 'text' => '最後を先頭へ', 'targets' => array( 'confirmed_customer' ) ),
					array( 'id' => 'cf_first', 'text' => '文章を変更', 'targets' => array( 'reminder_customer' ) ),
					array( 'id' => 'cf_new', 'text' => '追加', 'targets' => array( 'pending_customer' ) ),
				),
				Email_Guidance::TRANSLATIONS_KEY => array( 'en_US' => array( 'cf_first' => 'Edited', 'cf_last' => 'Last', 'cf_delete' => 'Delete' ) ),
			)
		);
		$this->assertSame(
			array(
				array( 'id' => 'cf_last', 'text' => '最後を先頭へ', 'targets' => array( 'confirmed_customer' ), 'translations' => array( 'en_US' => 'Last' ) ),
				array( 'id' => 'cf_first', 'text' => '文章を変更', 'targets' => array( 'reminder_customer' ), 'translations' => array( 'en_US' => 'Edited' ) ),
				array( 'id' => 'cf_new', 'text' => '追加', 'targets' => array( 'pending_customer' ), 'translations' => array() ),
			),
			get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ]
		);
	}

	/** 訳が届いても、案内を全削除した保存を空の組として扱う。 */
	public function test_save_all_items_deleted_with_translations(): void {
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		update_option( Settings_Repository::OPTION_KEY, array( Email_Guidance::KEY => array( array( 'id' => 'cf_keep', 'text' => '元の案内', 'targets' => array( 'pending_customer' ) ) ) ) );
		$service->save_settings(
			array(
				Email_Guidance::SUBMITTED_KEY    => '1',
				Email_Guidance::TRANSLATIONS_KEY => array( 'en_US' => array( 'cf_keep' => 'x' ) ),
			)
		);
		$this->assertSame( array(), get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ] );
	}

	/** 不正な案内の型・要素を含む送信でも警告なく保存する。 */
	public function test_save_malformed_items_with_translations(): void {
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		foreach ( array( 'invalid', array( 'invalid', array( 'text' => 'ID なし' ) ) ) as $items ) {
			$service->save_settings(
				array(
					Email_Guidance::SUBMITTED_KEY    => '1',
					Email_Guidance::KEY              => $items,
					Email_Guidance::TRANSLATIONS_KEY => array( 'en_US' => array( 'cf_keep' => 'x' ) ),
				)
			);
			$this->assertSame( array(), get_option( Settings_Repository::OPTION_KEY )[ Email_Guidance::KEY ] );
		}
	}
}
