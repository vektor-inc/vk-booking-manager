<?php
/**
 * お客様の姓名を必須にする設定のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\ProviderSettings;

use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use VKBookingManager\REST\Provider_Settings_Controller;
use WP_UnitTestCase;

/**
 * 姓名の必須設定の既定値・保存・公開値を検証する。
 *
 * @group provider-settings
 */
class Settings_Customer_Name_Required_Test extends WP_UnitTestCase {

	/**
	 * 設定値をテスト後に戻す。
	 */
	public function tear_down(): void {
		delete_option( Settings_Repository::OPTION_KEY );
		parent::tear_down();
	}

	/**
	 * 未設定は任意で、明示した値だけが反映されることを検証する。
	 */
	public function test_defaults_and_sanitize(): void {
		$defaults = ( new Settings_Repository() )->get_default_settings();
		$this->assertFalse( $defaults['customer_name_required'] );
		$this->assertFalse( Settings_Repository::is_customer_name_required( array() ) );
		$this->assertTrue( Settings_Repository::is_customer_name_required( array( 'customer_name_required' => true ) ) );
		foreach ( array(
			'1' => true,
			'0' => false,
		) as $input => $expected ) {
			$this->assertSame( $expected, ( new Settings_Sanitizer() )->sanitize( array( 'customer_name_required' => $input ), $defaults )['customer_name_required'] );
		}
		$this->assertFalse( ( new Settings_Sanitizer() )->sanitize( array(), $defaults )['customer_name_required'] );
	}

	/**
	 * 設定欄が無い保存では現在の値を維持することを検証する。
	 */
	public function test_save_settings_preserves_value(): void {
		foreach ( array( true, false ) as $required ) {
			delete_option( Settings_Repository::OPTION_KEY );
			update_option( Settings_Repository::OPTION_KEY, array( 'customer_name_required' => $required ) );
			$repository = new Settings_Repository();
			$service    = new Settings_Service( $repository, new Settings_Sanitizer() );
			$result     = $service->save_settings( array( 'provider_name' => '更新後の店舗' ) );
			// 保存そのものが成功し、送った項目が書き込まれたことを確かめる（失敗して元の値が残っただけのケースと区別する）.
			$this->assertTrue( $result );
			$this->assertSame( '更新後の店舗', $repository->get_settings()['provider_name'] );
			$this->assertSame( $required, $repository->get_settings()['customer_name_required'] );
		}
	}

	/**
	 * REST 応答に保存値と任意の既定値が出ることを検証する。
	 */
	public function test_rest_response(): void {
		foreach ( array( array( null, false ), array( '1', true ), array( '0', false ) ) as $case ) {
			list( $stored, $expected ) = $case;
			delete_option( Settings_Repository::OPTION_KEY );
			if ( null !== $stored ) {
				update_option( Settings_Repository::OPTION_KEY, array( 'customer_name_required' => '1' === $stored ) );
			}
			$data = ( new Provider_Settings_Controller( new Settings_Repository() ) )->get_settings()->get_data();
			$this->assertSame( $expected, $data['customer_name_required'] );
		}
	}
}
