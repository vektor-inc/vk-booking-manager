<?php
/**
 * メニューと予約の数量表記のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\PostTypes;

use VKBookingManager\Admin\Service_Menu_Editor;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/** 数量表記の優先順と予約への固定を確認する。 */
class Service_Menu_Guests_Labels_Test extends WP_UnitTestCase {
	/**
	 * メニューの個別表記と共通設定へのフォールバックを確認する。
	 *
	 * @return void
	 */
	public function test_resolve_menu_guests_labels(): void {
		$menu_id = (int) $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$shared  = Service_Menu_Post_Type::resolve_menu_guests_labels( $menu_id );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_COUNT_LABEL, '参加組数' );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
		$actual = Service_Menu_Post_Type::resolve_menu_guests_labels( $menu_id );
		if ( Staff_Editor::is_multi_guest_available_for_menu( $menu_id ) ) {
			$this->assertSame( '参加組数', $actual['guests_count_label'] );
			$this->assertSame( '組', $actual['guests_unit_label'] );
		} else {
			$this->assertSame( $shared, $actual );
		}
	}

	/**
	 * 泊単位では個別指定を無視する。
	 *
	 * @return void
	 */
	public function test_resolve_menu_guests_labels_for_night(): void {
		$original = get_option( Settings_Repository::OPTION_KEY, false );
		try {
			update_option( Settings_Repository::OPTION_KEY, array_merge( ( new Settings_Repository() )->get_default_settings(), array( 'industry_preset' => 'lodging' ) ) );
			Industry_Presets::clear_cache();
			$menu_id = (int) $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
			update_post_meta( $menu_id, Service_Menu_Post_Type::META_BOOKING_UNIT, Service_Menu_Post_Type::BOOKING_UNIT_NIGHT );
			update_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
			$this->assertSame( vkbm_get_guests_unit_label(), Service_Menu_Post_Type::resolve_menu_guests_labels( $menu_id )['guests_unit_label'] );
		} finally {
			if ( false === $original ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original );
			}
			Industry_Presets::clear_cache();
		}
	}

	/**
	 * 編集画面の空欄・空白・欄なし送信を確認する。
	 *
	 * @return void
	 */
	public function test_save_post(): void {
		if ( ! Staff_Editor::is_enabled() ) {
			$this->markTestSkipped( 'Pro 版の入力欄を確認するテスト。' );
		}
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$menu_id = (int) $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$cases   = array(
			array(
				'test_condition_name' => '前後の空白を除いて保存',
				'input'    => '  組  ',
				'expected' => '組',
				'exists'   => true,
			),
			array(
				'test_condition_name' => '空白だけの入力は削除',
				'input'    => '   ',
				'expected' => '',
				'exists'   => false,
			),
			array(
				'test_condition_name' => '空欄は削除',
				'input'    => '',
				'expected' => '',
				'exists'   => false,
			),
		);
		foreach ( $cases as $case ) {
			$_POST = array(
				'_vkbm_service_menu_nonce' => wp_create_nonce( 'vkbm_service_menu_meta' ),
				'vkbm_service_menu'        => array( 'guests_unit_label' => $case['input'] ),
			);
			( new Service_Menu_Editor() )->save_post( $menu_id, get_post( $menu_id ) );
			$this->assertSame( $case['exists'], metadata_exists( 'post', $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL ), $case['test_condition_name'] );
			$this->assertSame( $case['expected'], get_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, true ), $case['test_condition_name'] );
		}
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '保持' );
		$_POST['vkbm_service_menu'] = array( 'catch_copy' => '変更' );
		( new Service_Menu_Editor() )->save_post( $menu_id, get_post( $menu_id ) );
		$this->assertSame( '保持', get_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, true ) );
		$_POST = array();
	}

	/**
	 * 予約に個別値だけを保存し、メニュー変更時に削除する。
	 *
	 * @return void
	 */
	public function test_save_booking_guests_labels(): void {
		$menu_id    = (int) $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$booking_id = (int) $this->factory()->post->create( array( 'post_type' => 'vkbm_booking' ) );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
		Service_Menu_Post_Type::save_booking_guests_labels( $booking_id, $menu_id );
		if ( Staff_Editor::is_multi_guest_available_for_menu( $menu_id ) ) {
			$this->assertTrue( metadata_exists( 'post', $booking_id, Service_Menu_Post_Type::META_BOOKING_GUESTS_UNIT_LABEL ) );
			$this->assertSame( '組', Service_Menu_Post_Type::resolve_booking_guests_labels( $booking_id )['guests_unit_label'] );
		} else {
			$this->assertFalse( metadata_exists( 'post', $booking_id, Service_Menu_Post_Type::META_BOOKING_GUESTS_UNIT_LABEL ) );
		}
		$this->assertFalse( metadata_exists( 'post', $booking_id, Service_Menu_Post_Type::META_BOOKING_GUESTS_COUNT_LABEL ) );
		Service_Menu_Post_Type::save_booking_guests_labels( $booking_id, 0 );
		$this->assertFalse( metadata_exists( 'post', $booking_id, Service_Menu_Post_Type::META_BOOKING_GUESTS_UNIT_LABEL ) );
	}
}
