// @category 人数・定員・貸し切り
import { expect, test } from '@playwright/test';
import { wpEvalPhp } from '../utils/helpers';

// @title メニューごとの単位と予約時点の単位
test( 'menu and booking quantity labels follow their own sources', () => {
	// @step 宿泊サイトに、単位を「組」にした体験メニューと宿泊メニューを用意する
	const result = JSON.parse(
		wpEvalPhp( `
			$old = get_option( 'vkbm_provider_settings', array() );
			$settings = ( new \\VKBookingManager\\ProviderSettings\\Settings_Repository() )->get_default_settings();
			$settings['industry_preset'] = 'lodging';
			$settings['slot_capacity_enabled'] = true;
			update_option( 'vkbm_provider_settings', $settings );
			\\VKBookingManager\\ProviderSettings\\Industry_Presets::clear_cache();
			$menu = wp_insert_post( array( 'post_type' => \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => '体験' ) );
			$stay = wp_insert_post( array( 'post_type' => \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => '宿泊' ) );
			update_post_meta( $menu, \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
			update_post_meta( $stay, \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::META_BOOKING_UNIT, 'night' );
			update_post_meta( $stay, \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '組' );
			$before = \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::resolve_menu_guests_labels( $menu );
			$stay_labels = \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::resolve_menu_guests_labels( $stay );
			$booking = wp_insert_post( array( 'post_type' => \\VKBookingManager\\PostTypes\\Booking_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => '旧予約' ) );
			update_post_meta( $booking, '_vkbm_booking_service_id', $menu );
			update_post_meta( $booking, '_vkbm_booking_guests', 4 );
			update_post_meta( $booking, '_vkbm_booking_service_start', '2027-01-10 10:00:00' );
			update_post_meta( $booking, '_vkbm_booking_service_end', '2027-01-10 11:00:00' );
			update_post_meta( $booking, \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::META_BOOKING_GUESTS_UNIT_LABEL, '組' );
			update_post_meta( $menu, \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '台' );
			$after = \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::resolve_menu_guests_labels( $menu );
			$menu_rest = rest_do_request( new WP_REST_Request( 'GET', '/vkbm/v1/service-menus/' . $menu ) )->get_data();
			$snapshot = \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::resolve_booking_guests_labels( $booking );
			$mail = new \\VKBookingManager\\Notifications\\Booking_Notification_Service( new \\VKBookingManager\\ProviderSettings\\Settings_Repository() );
			$build = new ReflectionMethod( \\VKBookingManager\\Notifications\\Booking_Notification_Service::class, 'build_booking_payload' );
			$lines = new ReflectionMethod( \\VKBookingManager\\Notifications\\Booking_Notification_Service::class, 'get_reservation_information_lines' );
			$mail_lines = $lines->invoke( $mail, $build->invoke( $mail, $booking ) );
			$provider = rest_do_request( new WP_REST_Request( 'GET', '/vkbm/v1/provider-settings' ) )->get_data();
			echo wp_json_encode( array( 'before' => $before['guests_unit_label'], 'after' => $after['guests_unit_label'], 'menuRest' => $menu_rest['vkbm_guests_unit_label'], 'stay' => $stay_labels['guests_unit_label'], 'snapshot' => $snapshot['guests_unit_label'], 'mail' => implode( "\\n", $mail_lines ), 'shared' => $provider['guests_unit_label'] ) );
			wp_delete_post( $booking, true );
			wp_delete_post( $menu, true );
			wp_delete_post( $stay, true );
			update_option( 'vkbm_provider_settings', $old );
			\\VKBookingManager\\ProviderSettings\\Industry_Presets::clear_cache();
		` )
	);
	// @check 体験は「組」、宿泊は共通の「名」、変更前の予約は「組」のまま表示される
	expect( result.before ).toBe( '組' );
	expect( result.stay ).toBe( '名' );
	expect( result.after ).toBe( '台' );
	expect( result.menuRest ).toBe( '台' );
	expect( result.snapshot ).toBe( '組' );
	// @check 再送に使うメールの予約情報も「4組」のままになる
	expect( result.mail ).toContain( '4組' );
	// @check サイト共通 REST の単位はメニューの変更に影響されない
	expect( result.shared ).toBe( '名' );
} );

// @title 個別設定のないメニューと数量計算の互換性
test( 'shared units remain effective and labels do not change price or capacity', () => {
	// @step 共通単位を「名」「組」「非表示」に変え、個別設定のないメニューの表記を確認する
	const result = JSON.parse(
		wpEvalPhp( `
			$old = get_option( 'vkbm_provider_settings', array() );
			$settings = ( new \\VKBookingManager\\ProviderSettings\\Settings_Repository() )->get_default_settings();
			$settings['industry_preset'] = 'custom';
			$settings['slot_capacity_enabled'] = true;
			update_option( 'vkbm_provider_settings', $settings );
			\\VKBookingManager\\ProviderSettings\\Industry_Presets::clear_cache();
			$menu = wp_insert_post( array( 'post_type' => \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => '数量テスト' ) );
			update_post_meta( $menu, '_vkbm_max_capacity', 6 );
			$labels = array();
			foreach ( array( '名', '組', '' ) as $unit ) {
				$settings['guests_unit_label'] = $unit;
				update_option( 'vkbm_provider_settings', $settings );
				\\VKBookingManager\\ProviderSettings\\Industry_Presets::clear_cache();
				$labels[] = \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::resolve_menu_guests_labels( $menu )['guests_unit_label'];
			}
			$before_capacity = ( new \\VKBookingManager\\Availability\\Availability_Service() )->get_menu_max_capacity( get_post( $menu ) );
			$before_price = \\VKBookingManager\\Common\\Booking_Price::calculate_total( array( 'base_price' => 2000, 'guests' => 4 ) );
			update_post_meta( $menu, \\VKBookingManager\\PostTypes\\Service_Menu_Post_Type::META_GUESTS_UNIT_LABEL, '台' );
			$after_capacity = ( new \\VKBookingManager\\Availability\\Availability_Service() )->get_menu_max_capacity( get_post( $menu ) );
			$after_price = \\VKBookingManager\\Common\\Booking_Price::calculate_total( array( 'base_price' => 2000, 'guests' => 4 ) );
			echo wp_json_encode( array( 'labels' => $labels, 'beforeCapacity' => $before_capacity, 'afterCapacity' => $after_capacity, 'beforePrice' => $before_price, 'afterPrice' => $after_price ) );
			wp_delete_post( $menu, true );
			update_option( 'vkbm_provider_settings', $old );
			\\VKBookingManager\\ProviderSettings\\Industry_Presets::clear_cache();
		` )
	);
	// @check 個別設定がないメニューの単位は、各共通設定の値と一致する
	expect( result.labels ).toEqual( [ '名', '組', '' ] );
	// @step メニューの単位だけを「台」に変える
	// @check 4人分の料金と枠の定員は、単位変更の前後で一致する
	expect( result.afterPrice ).toBe( result.beforePrice );
	expect( result.afterCapacity ).toBe( result.beforeCapacity );
} );
