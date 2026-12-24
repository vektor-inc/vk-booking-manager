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

	/**
	 * #1271: 共通・個別・予約時点の単位と計算の互換性を確認する。
	 *
	 * @return void
	 */
	public function test_resolve_menu_guests_labels_snapshot(): void {
		if ( ! Staff_Editor::is_enabled() ) {
			$this->markTestSkipped( 'Pro 版の個別単位を確認する。' );
		}
		global $l10n;
		$original_translation = $l10n['vk-booking-manager'] ?? null;
		$switched             = switch_to_locale( 'ja' );
		$translation          = new \MO();
		$this->assertTrue( $translation->import_from_file( dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo' ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- このテストだけ実物の翻訳を使い、終了時に復元する。
		$l10n['vk-booking-manager'] = $translation;
		$old                        = get_option( 'vkbm_provider_settings', false );
		try {
			$settings                          = ( new \VKBookingManager\ProviderSettings\Settings_Repository() )->get_default_settings();
			$settings['industry_preset']       = 'lodging';
			$settings['guests_unit_label']     = '名';
			$settings['slot_capacity_enabled'] = true;
			update_option( 'vkbm_provider_settings', $settings );
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
			$menu = wp_insert_post(
				array(
					'post_type'   => \VKBookingManager\PostTypes\Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => '体験',
				)
			);
			$stay = wp_insert_post(
				array(
					'post_type'   => \VKBookingManager\PostTypes\Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => '宿泊',
				)
			);
			update_post_meta( $menu, \VKBookingManager\PostTypes\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
			update_post_meta( $stay, \VKBookingManager\PostTypes\Service_Menu_Post_Type::META_BOOKING_UNIT, 'night' );
			update_post_meta( $stay, \VKBookingManager\PostTypes\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
			$before      = \VKBookingManager\PostTypes\Service_Menu_Post_Type::resolve_menu_guests_labels( $menu );
			$stay_labels = \VKBookingManager\PostTypes\Service_Menu_Post_Type::resolve_menu_guests_labels( $stay );
			$booking     = wp_insert_post(
				array(
					'post_type'   => \VKBookingManager\PostTypes\Booking_Post_Type::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => '旧予約',
				)
			);
			update_post_meta( $booking, '_vkbm_booking_service_id', $menu );
			update_post_meta( $booking, '_vkbm_booking_guests', 4 );
			update_post_meta( $booking, '_vkbm_booking_service_start', '2027-01-10 10:00:00' );
			update_post_meta( $booking, '_vkbm_booking_service_end', '2027-01-10 11:00:00' );
			update_post_meta( $booking, \VKBookingManager\PostTypes\Service_Menu_Post_Type::META_BOOKING_GUESTS_UNIT_LABEL, '組' );
			update_post_meta( $menu, \VKBookingManager\PostTypes\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '台' );
			$after      = \VKBookingManager\PostTypes\Service_Menu_Post_Type::resolve_menu_guests_labels( $menu );
			$menu_rest  = rest_do_request( new \WP_REST_Request( 'GET', '/vkbm/v1/service-menus/' . $menu ) )->get_data();
			$snapshot   = \VKBookingManager\PostTypes\Service_Menu_Post_Type::resolve_booking_guests_labels( $booking );
			$mail       = new \VKBookingManager\Notifications\Booking_Notification_Service( new \VKBookingManager\ProviderSettings\Settings_Repository() );
			$build      = new \ReflectionMethod( \VKBookingManager\Notifications\Booking_Notification_Service::class, 'build_booking_payload' );
			$lines      = new \ReflectionMethod( \VKBookingManager\Notifications\Booking_Notification_Service::class, 'get_reservation_information_lines' );
			$mail_lines = $lines->invoke( $mail, $build->invoke( $mail, $booking ) );
			$provider   = rest_do_request( new \WP_REST_Request( 'GET', '/vkbm/v1/provider-settings' ) )->get_data();
			$this->assertSame( '組', $before['guests_unit_label'] );
			$this->assertSame( '名', $stay_labels['guests_unit_label'] );
			$this->assertSame( '台', $after['guests_unit_label'] );
			$this->assertSame( '台', $menu_rest['vkbm_guests_unit_label'] );
			$this->assertSame( '組', $snapshot['guests_unit_label'] );
			$this->assertStringContainsString( '4組', implode( "\n", $mail_lines ) );
			$this->assertSame( '名', $provider['guests_unit_label'] );
			wp_delete_post( $booking, true );
			wp_delete_post( $menu, true );
			wp_delete_post( $stay, true );
		} finally {
			if ( $switched ) {
				restore_previous_locale(); }
			if ( null === $original_translation ) {
				unset( $l10n['vk-booking-manager'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- このテストだけ実物の翻訳を使い、終了時に復元する。
				$l10n['vk-booking-manager'] = $original_translation;
			}
			if ( false === $old ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $old ); }
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
		}
	}

	/**
	 * #1271: 共通・個別・予約時点の単位と計算の互換性を確認する。
	 *
	 * @return void
	 */
	public function test_resolve_menu_guests_labels_shared_units(): void {
		if ( ! Staff_Editor::is_enabled() ) {
			$this->markTestSkipped( 'Pro 版の個別単位を確認する。' );
		}
		$old = get_option( 'vkbm_provider_settings', false );
		try {
			$settings                          = ( new \VKBookingManager\ProviderSettings\Settings_Repository() )->get_default_settings();
			$settings['industry_preset']       = 'custom';
			$settings['slot_capacity_enabled'] = true;
			update_option( 'vkbm_provider_settings', $settings );
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
			$menu = wp_insert_post(
				array(
					'post_type'   => \VKBookingManager\PostTypes\Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => '数量テスト',
				)
			);
			update_post_meta( $menu, '_vkbm_max_capacity', 6 );
			$labels = array();
			foreach ( array( '名', '組', '' ) as $unit ) {
				$settings['guests_unit_label'] = $unit;
				update_option( 'vkbm_provider_settings', $settings );
				\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
				$labels[] = \VKBookingManager\PostTypes\Service_Menu_Post_Type::resolve_menu_guests_labels( $menu )['guests_unit_label'];
			}
			$before_capacity = ( new \VKBookingManager\Availability\Availability_Service() )->get_menu_max_capacity( get_post( $menu ) );
			$before_price    = \VKBookingManager\Common\Booking_Price::calculate_total(
				array(
					'base_price' => 2000,
					'guests'     => 4,
				)
			);
			update_post_meta( $menu, \VKBookingManager\PostTypes\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '台' );
			$after_capacity = ( new \VKBookingManager\Availability\Availability_Service() )->get_menu_max_capacity( get_post( $menu ) );
			$after_price    = \VKBookingManager\Common\Booking_Price::calculate_total(
				array(
					'base_price' => 2000,
					'guests'     => 4,
				)
			);
			$this->assertSame( array( '名', '組', '' ), $labels );
			$this->assertSame( $before_price, $after_price );
			$this->assertSame( $before_capacity, $after_capacity );
			wp_delete_post( $menu, true );
		} finally {
			if ( false === $old ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $old ); }
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
		}
	}
}
