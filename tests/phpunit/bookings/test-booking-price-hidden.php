<?php
/**
 * 料金非表示メニューと予約時点の印を検証する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use ReflectionMethod;
use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Bookings\Booking_Admin;
use VKBookingManager\Common\Booking_Price;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/**
 * 料金非表示の判定と予約への保存値を検証する。
 *
 * @group bookings
 */
class Booking_Price_Hidden_Test extends WP_UnitTestCase {
	/**
	 * メニュー初期値・オン・泊単位の優先順位を検証する。
	 */
	public function test_is_price_hidden(): void {
		// @pro-gate-ignore supports: markTestSkipped ではなく、無料版では泊の分岐を通らず・Pro 版では泊のメニューをオフとして扱う、を分岐して両方で検証しているため対象外とする。
		$original_settings = get_option( Settings_Repository::OPTION_KEY );
		$menu_id = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$this->assertFalse( Service_Menu_Post_Type::is_price_hidden( $menu_id ) );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, '1' );
		$this->assertTrue( Service_Menu_Post_Type::is_price_hidden( $menu_id ) );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_BOOKING_UNIT, Service_Menu_Post_Type::BOOKING_UNIT_NIGHT );
		try {
			$settings = ( new Settings_Repository() )->get_default_settings();
			$settings['industry_preset'] = 'lodging';
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Industry_Presets::clear_cache();
			if ( Industry_Presets::supports( 'lodging' ) ) {
				$this->assertFalse( Service_Menu_Post_Type::is_price_hidden( $menu_id ) );
			}
			$settings['industry_preset'] = 'custom';
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Industry_Presets::clear_cache();
			$this->assertTrue( Service_Menu_Post_Type::is_price_hidden( $menu_id ) );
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
	 * REST の料金非表示フラグは泊単位では false を返す。
	 */
	public function test_rest_price_hidden_for_night_menu(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '宿泊機能は Pro 版のみ' );
		}
		$original_settings = get_option( Settings_Repository::OPTION_KEY );
		$menu_id           = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, '1' );
		$settings                    = ( new Settings_Repository() )->get_default_settings();
		$settings['industry_preset'] = 'lodging';
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Industry_Presets::clear_cache();
		try {
			if ( ! Industry_Presets::supports( 'lodging' ) ) {
				$this->markTestSkipped( '宿泊機能は Pro 版のみ' );
			}
			( new Service_Menu_Post_Type() )->register_rest_fields();
			$request  = new \WP_REST_Request( 'GET', '/wp/v2/' . Service_Menu_Post_Type::POST_TYPE . '/' . $menu_id );
			$response = rest_do_request( $request );
			$this->assertTrue( $response->get_data()['price_hidden'] );
			update_post_meta( $menu_id, Service_Menu_Post_Type::META_BOOKING_UNIT, Service_Menu_Post_Type::BOOKING_UNIT_NIGHT );
			$response = rest_do_request( $request );
			$this->assertFalse( $response->get_data()['price_hidden'] );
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
	 * 予約時の印を優先し、印がない予約だけ現在のメニューを見る。
	 */
	public function test_is_booking_price_hidden(): void {
		$menu_id    = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$booking_id = $this->factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE ) );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
		$this->assertFalse( Booking_Price::is_booking_price_hidden( $booking_id ) );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, '1' );
		$this->assertTrue( Booking_Price::is_booking_price_hidden( $booking_id ) );
		update_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN, '0' );
		$this->assertFalse( Booking_Price::is_booking_price_hidden( $booking_id ) );
		update_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN, '1' );
		$this->assertTrue( Booking_Price::is_booking_price_hidden( $booking_id ) );
	}
	/**
	 * 未入力の請求金額は、料金非表示の予約だけダッシュで示す。
	 */
	public function test_render_column(): void {
		$booking_id = $this->factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE ) );
		update_post_meta( $booking_id, '_vkbm_booking_base_total_price', 5000 );
		$admin = new Booking_Admin();
		ob_start();
		$admin->render_column( 'vkbm_booking_billed_total', $booking_id );
		$this->assertStringContainsString( '5,000', ob_get_clean() );
		update_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN, '1' );
		ob_start();
		$admin->render_column( 'vkbm_booking_billed_total', $booking_id );
		$this->assertSame( '—', ob_get_clean() );
		update_post_meta( $booking_id, '_vkbm_booking_billed_total_price', 7000 );
		ob_start();
		$admin->render_column( 'vkbm_booking_billed_total', $booking_id );
		$this->assertStringContainsString( '7,000', ob_get_clean() );
	}

	/**
	 * 料金非表示の予約は通知メールの料金行を出さない。
	 */
	public function test_get_reservation_information_lines(): void {
		$menu_id    = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$booking_id = $this->factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE ) );
		update_post_meta( $menu_id, '_vkbm_base_price', 5000 );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
		update_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN, '1' );
		$service        = new Booking_Notification_Service( new Settings_Repository() );
		$payload_method = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$payload_method->setAccessible( true );
		$lines_method = new ReflectionMethod( Booking_Notification_Service::class, 'get_reservation_information_lines' );
		$lines_method->setAccessible( true );
		$payload = $payload_method->invoke( $service, $booking_id );
		$lines   = $lines_method->invoke( $service, $payload );
		$this->assertTrue( $payload['price_hidden'] );
		$this->assertNotEmpty( $payload['price_label'] );
		$this->assertStringNotContainsString( sprintf( /* translators: %s: Price label. */ __( 'Price: %s', 'vk-booking-manager' ), $payload['price_label'] ), implode( "\n", $lines ) );
	}

	/**
	 * 編集画面の基本料金と合計は非表示の注記付きで示す。
	 */
	public function test_render_meta_box(): void {
		$menu_id    = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$booking_id = $this->factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE ) );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
		update_post_meta( $booking_id, '_vkbm_booking_service_base_price', 5000 );
		update_post_meta( $booking_id, '_vkbm_booking_base_total_price', 5000 );
		update_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN, '1' );
		ob_start();
		( new Booking_Admin() )->render_meta_box( get_post( $booking_id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( __( 'Prices are not shown to customers for this menu.', 'vk-booking-manager' ), $html );
		$this->assertStringContainsString( 'name="vkbm_booking[billed_total_price]"', $html );
		$this->assertStringNotContainsString( '¥5,000', $html );
		$this->assertStringContainsString( 'placeholder=""', $html );
		$this->assertStringNotContainsString( 'Current applicable amount (reference)', $html );
		$this->assertStringNotContainsString( 'If not entered, the total basic fee will be applied.', $html );
	}

	/**
	 * 予約時の印と旧予約のメニュー設定に応じて、指名料と追加人数料金を表示する。
	 */
	public function test_render_meta_box_fee_rows(): void {
		$original_settings = get_option( Settings_Repository::OPTION_KEY );
		$settings = ( new Settings_Repository() )->get_default_settings();
		$settings['staff_enabled'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();
		$menu_id = $this->factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) );
		$booking_id = $this->factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE ) );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
		update_post_meta( $booking_id, '_vkbm_booking_nomination_fee', 1234 );
		update_post_meta( $booking_id, Booking_Price::META_BOOKING_EXTRA_GUESTS, array(
			'included_guests' => 2,
			'tiers' => array( array( 'label' => 'Child', 'price' => 2345, 'count' => 1 ) ),
		) );

		$cases = array(
			array( 'name' => '予約時の印あり', 'menu_hidden' => false, 'booking_hidden' => '1', 'hidden' => true ),
			array( 'name' => '印なしの旧予約', 'menu_hidden' => true, 'booking_hidden' => null, 'hidden' => true ),
			array( 'name' => '非表示なし', 'menu_hidden' => false, 'booking_hidden' => null, 'hidden' => false ),
		);
		try {
		foreach ( $cases as $case ) {
				// メニュー設定と予約時の印を切り替えて編集画面を描画する。
				update_post_meta( $menu_id, Service_Menu_Post_Type::META_HIDE_PRICE, $case['menu_hidden'] ? '1' : '0' );
				if ( null === $case['booking_hidden'] ) {
					delete_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN );
				} else {
					update_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_HIDDEN, $case['booking_hidden'] );
				}
				ob_start();
				( new Booking_Admin() )->render_meta_box( get_post( $booking_id ) );
				$html = ob_get_clean();
				preg_match( '/<th scope="row">' . preg_quote( esc_html( vkbm_get_nomination_fee_label() ), '/' ) . '<\/th>\s*<td>(.*?)<\/td>/s', $html, $nomination_row );
				preg_match( '/<th scope="row">' . preg_quote( esc_html__( 'Extra guest fee', 'vk-booking-manager' ), '/' ) . '<\/th>\s*<td>(.*?)<\/td>/s', $html, $extra_row );
				$this->assertNotEmpty( $nomination_row, $case['name'] );
				$this->assertNotEmpty( $extra_row, $case['name'] );
				$this->assertStringContainsString( 'Child', $extra_row[1], $case['name'] );
				$this->assertStringContainsString( '1', $extra_row[1], $case['name'] );
				$this->assertStringContainsString( '2', $extra_row[1], $case['name'] );
				if ( $case['hidden'] ) {
					$this->assertStringContainsString( '—', $nomination_row[1], $case['name'] );
					$this->assertStringContainsString( '—', $extra_row[1], $case['name'] );
					$this->assertStringNotContainsString( '1,234', $nomination_row[1], $case['name'] );
					$this->assertStringNotContainsString( '2,345', $extra_row[1], $case['name'] );
				} else {
					$this->assertStringContainsString( Staff_Editor::is_nomination_enabled_for_menu( $menu_id ) ? '1,234' : '0', $nomination_row[1], $case['name'] );
					$this->assertStringContainsString( '2,345', $extra_row[1], $case['name'] );
				}
			}
		} finally {
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
			Staff_Editor::clear_nomination_enabled_cache();
		}
	}
}
