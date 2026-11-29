<?php
/**
 * 料金非表示メニューの編集画面と一覧のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Admin\Service_Menu_Editor;
use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Blocks\Menu_Loop_Block;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * 料金表示の設定と描画を検証する。
 */
class Service_Menu_Price_Hidden_UI_Test extends WP_UnitTestCase {
	/**
	 * テスト後にログイン状態と送信値を元へ戻す。
	 */
	protected function tearDown(): void {
		wp_set_current_user( 0 );
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * カードと管理画面の料金列が設定に従うことを検証する。
	 */
	public function test_menu_price_rendering(): void {
		$menu_id = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $menu_id, '_vkbm_base_price', 5000 );
		$block = new Menu_Loop_Block();
		$this->assertStringContainsString( '5,000', $block->render_menu_card( $menu_id ) );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, '1' );
		$this->assertStringNotContainsString( '5,000', $block->render_menu_card( $menu_id ) );
		ob_start();
		( new Service_Menu_Post_Type() )->render_admin_columns( 'vkbm_price', $menu_id );
		$this->assertStringContainsString( __( 'Hidden', 'vk-booking-manager' ), (string) ob_get_clean() );
	}

	/**
	 * チェックのオンとオフでも基本料金の保存値を保つことを検証する。
	 */
	public function test_editor_preserves_price(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$menu_id = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$post    = get_post( $menu_id );
		$_POST   = array(
			'_vkbm_service_menu_nonce' => wp_create_nonce( 'vkbm_service_menu_meta' ),
			'vkbm_service_menu'        => array(
				'base_price' => '5000',
				'hide_price' => '1',
			),
		);
		( new Service_Menu_Editor() )->save_post( $menu_id, $post );
		$this->assertSame( '1', get_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, true ) );
		$this->assertSame( '5000', get_post_meta( $menu_id, '_vkbm_base_price', true ) );
		unset( $_POST['vkbm_service_menu']['hide_price'] );
		( new Service_Menu_Editor() )->save_post( $menu_id, $post );
		$this->assertSame( '0', get_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, true ) );
		$this->assertSame( '5000', get_post_meta( $menu_id, '_vkbm_base_price', true ) );
		$_POST = array();
	}
	/**
	 * 宿泊プランと権限の無い保存で非表示設定を有効にしない。
	 */
	public function test_night_and_permission_gates(): void {
		$menu_id = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$post    = get_post( $menu_id );
		$_POST   = array(
			'_vkbm_service_menu_nonce' => wp_create_nonce( 'vkbm_service_menu_meta' ),
			'vkbm_service_menu'        => array(
				'base_price'   => '5000',
				'hide_price'   => '1',
				'booking_unit' => Service_Menu_Post_Type::BOOKING_UNIT_NIGHT,
			),
		);
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['_vkbm_service_menu_nonce'] = wp_create_nonce( 'vkbm_service_menu_meta' );
		( new Service_Menu_Editor() )->save_post( $menu_id, $post );
		$this->assertSame( '0', get_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, true ) );
		$_POST['vkbm_service_menu']['booking_unit'] = '';
		wp_set_current_user( 0 );
		( new Service_Menu_Editor() )->save_post( $menu_id, $post );
		$this->assertSame( '0', get_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, true ) );
	}

	/**
	 * 泊単位では料金非表示チェックを出さない。
	 */
	public function test_night_field_hides_price_control(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '宿泊機能は Pro 版のみ' );
		}
		$original_settings           = get_option( Settings_Repository::OPTION_KEY );
		$settings                    = ( new Settings_Repository() )->get_default_settings();
		$settings['industry_preset'] = 'lodging';
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Industry_Presets::clear_cache();
		try {
			if ( ! Industry_Presets::supports( 'lodging' ) ) {
				$this->markTestSkipped( '宿泊機能は Pro 版のみ' );
			}
			$menu_id = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
			$method  = new ReflectionMethod( Service_Menu_Editor::class, 'render_base_price_field' );
			$method->setAccessible( true );
			update_post_meta( $menu_id, Service_Menu_Post_Type::META_BOOKING_UNIT, Service_Menu_Post_Type::BOOKING_UNIT_NIGHT );
			ob_start();
			$method->invoke( new Service_Menu_Editor(), get_post( $menu_id ), false );
			$html = (string) ob_get_clean();
			$this->assertMatchesRegularExpression( '/id="vkbm-hide-price-control" hidden/', $html );
			$this->assertStringContainsString( 'aria-describedby="vkbm-hide-price-description vkbm-hide-price-fees"', $html );
			$this->assertStringContainsString( 'id="vkbm-hide-price-editing" hidden', $html );
		} finally {
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
			Industry_Presets::clear_cache();
		}
	}

	/**
	 * 基本料金の説明は入力欄とチェックの間に置く。
	 */
	public function test_base_price_description_precedes_hide_price_control(): void {
		$menu_id = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$method  = new ReflectionMethod( Service_Menu_Editor::class, 'render_base_price_field' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( new Service_Menu_Editor(), get_post( $menu_id ), true );
		$html = (string) ob_get_clean();
		$this->assertLessThan( strpos( $html, 'id="vkbm-hide-price-control"' ), strpos( $html, 'id="vkbm-base-price-overridden-description"' ) );
		$this->assertStringNotContainsString( '。 チェックすると', $html );
	}
}
