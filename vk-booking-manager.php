<?php
/**
 * Plugin Name: VK Booking Manager
 * Plugin URI:  https://vk-booking-manager.com/
 * Description: This is a booking plugin that supports complex service formats such as beauty, chiropractic, and private lessons. It can be used not only on websites but also as a standalone booking system.
 * Version:     3.29.0
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Author:      Vektor,Inc.
 * Author URI:  https://vektor-inc.co.jp/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: vk-booking-manager
 * Domain Path: /languages
 *
 * @package VKBookingManager
 * @copyright Copyright (C) 2026 Vektor,Inc.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


if ( defined( 'VKBM_VERSION' ) ) {
	return;
}

if ( ! defined( 'VKBM_VERSION' ) ) {
	$vkbm_plugin_data = get_file_data( __FILE__, array( 'version' => 'Version' ) );
	define( 'VKBM_VERSION', $vkbm_plugin_data['version'] );
}

if ( ! defined( 'VKBM_PLUGIN_FILE' ) ) {
	define( 'VKBM_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'VKBM_PLUGIN_DIR_PATH' ) ) {
	define( 'VKBM_PLUGIN_DIR_PATH', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'VKBM_PLUGIN_DIR_URL' ) ) {
	define( 'VKBM_PLUGIN_DIR_URL', plugin_dir_url( __FILE__ ) );
}

if ( file_exists( __DIR__ . '/vendor/autoload_packages.php' ) ) {
	require __DIR__ . '/vendor/autoload_packages.php';
} elseif ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require __DIR__ . '/vendor/autoload.php';
}

require_once __DIR__ . '/src/common/trait-rate-limit.php';
require_once __DIR__ . '/src/post-types/class-booking-post-type.php';
require_once __DIR__ . '/src/admin/class-post-duplicator.php';
require_once __DIR__ . '/src/bookings/class-booking-overlap.php';
require_once __DIR__ . '/src/bookings/class-customer-booking-limit.php';
require_once __DIR__ . '/src/bookings/class-booking-source.php';
require_once __DIR__ . '/src/bookings/class-reserver-search.php';
require_once __DIR__ . '/src/bookings/class-booking-anonymizer.php';
require_once __DIR__ . '/src/bookings/class-booking-user-deletion.php';
require_once __DIR__ . '/src/bookings/class-booking-privacy-eraser.php';
require_once __DIR__ . '/src/bookings/class-booking-privacy-exporter.php';
require_once __DIR__ . '/src/bookings/class-guest-request-record.php';
require_once __DIR__ . '/src/admin/class-guest-request-page.php';
require_once __DIR__ . '/src/bookings/class-booking-anonymize-bulk-action.php';
require_once __DIR__ . '/src/bookings/class-booking-admin.php';
require_once __DIR__ . '/src/bookings/class-booking-cancellation-policy.php';
require_once __DIR__ . '/src/bookings/class-booking-customer-cancellation.php';
require_once __DIR__ . '/src/bookings/class-booking-draft-controller.php';
require_once __DIR__ . '/src/bookings/class-my-bookings-controller.php';
require_once __DIR__ . '/src/bookings/class-user-favorites-controller.php';
require_once __DIR__ . '/src/common/class-vkbm-helpers.php';
require_once __DIR__ . '/src/common/class-public-price-display.php';
require_once __DIR__ . '/src/common/class-attendee-name.php';
require_once __DIR__ . '/src/common/class-mail-from.php';
require_once __DIR__ . '/src/common/class-site-url.php';
require_once __DIR__ . '/src/common/class-reservation-page-url.php';
require_once __DIR__ . '/src/common/class-scheduled-events.php';
require_once __DIR__ . '/src/uninstall/class-uninstaller.php';
require_once __DIR__ . '/src/common/class-price-tiers.php';
require_once __DIR__ . '/src/common/class-exclusive-fee.php';
require_once __DIR__ . '/src/common/class-lodging-rate.php';
require_once __DIR__ . '/src/common/class-lodging-price.php';
require_once __DIR__ . '/src/common/class-lodging-price-display.php';
require_once __DIR__ . '/src/common/class-nomination-min-guests-message.php';
require_once __DIR__ . '/src/common/class-staff-load-calculator.php';
require_once __DIR__ . '/src/common/class-staff-conflict-detector.php';
require_once __DIR__ . '/src/assets/class-common-styles.php';
require_once __DIR__ . '/src/term-order/class-term-order-manager.php';
require_once __DIR__ . '/src/blocks/class-block-category.php';
require_once __DIR__ . '/src/blocks/class-block-asset-version.php';
require_once __DIR__ . '/src/blocks/shared/class-reservation-button-renderer.php';
require_once __DIR__ . '/src/blocks/shared/class-inner-blocks-template.php';
require_once __DIR__ . '/src/blocks/class-menu-search-block.php';
require_once __DIR__ . '/src/blocks/class-menu-loop-block.php';
require_once __DIR__ . '/src/blocks/class-menu-card-block.php';
require_once __DIR__ . '/src/blocks/class-policy-links-block.php';
require_once __DIR__ . '/src/blocks/class-reservation-block.php';
require_once __DIR__ . '/src/blocks/class-block-view-visibility.php';
require_once __DIR__ . '/src/blocks/class-reservation-button-block.php';
require_once __DIR__ . '/src/availability/interface-slot-strategy.php';
require_once __DIR__ . '/src/availability/class-time-slot-strategy.php';
require_once __DIR__ . '/src/availability/class-availability-service.php';
require_once __DIR__ . '/src/availability/class-availability-cache-generation.php';
require_once __DIR__ . '/src/availability/class-availability-booking-cache-generation.php';
require_once __DIR__ . '/src/availability/class-menu-date-filter.php';
require_once __DIR__ . '/src/rest/class-availability-controller.php';
require_once __DIR__ . '/src/rest/class-menu-preview-controller.php';
require_once __DIR__ . '/src/rest/class-auth-form-controller.php';
require_once __DIR__ . '/src/rest/class-provider-settings-controller.php';
require_once __DIR__ . '/src/rest/class-current-user-controller.php';
require_once __DIR__ . '/src/rest/class-reservation-content-routes.php';
require_once __DIR__ . '/src/bookings/class-booking-confirmation-controller.php';
require_once __DIR__ . '/src/bookings/booking-total-functions.php';
require_once __DIR__ . '/src/bookings/class-guest-booking-controller.php';
require_once __DIR__ . '/src/bookings/class-guest-cancel-controller.php';
require_once __DIR__ . '/src/staff/class-staff-editor.php';
require_once __DIR__ . '/src/post-types/class-resource-post-type.php';
require_once __DIR__ . '/src/resources/class-resource-tag-taxonomy.php';
require_once __DIR__ . '/src/notifications/class-booking-notification-service.php';
require_once __DIR__ . '/src/integrations/class-booking-event-dispatcher.php';
require_once __DIR__ . '/src/integrations/siteguard/class-siteguard-rest-api-check.php';
require_once __DIR__ . '/src/integrations/siteguard/class-siteguard-login-captcha.php';
require_once __DIR__ . '/src/resources/class-booking-linked-post-delete-guard.php';
require_once __DIR__ . '/src/resources/class-service-menu-delete-guard.php';
// Pro 版専用のファイル。無料版のビルドでは下のマーカーの間を行ごと削除する
// （除外対象の一覧は docs/specification-distribution.md を参照。ここに足したファイルは
// 無料版のビルド時の除外処理にも足すこと）。

require_once __DIR__ . '/src/auth/class-email-verification.php';
require_once __DIR__ . '/src/auth/class-auth-shortcodes.php';
require_once __DIR__ . '/src/attendees/class-attendee-roster.php';
require_once __DIR__ . '/src/attendees/class-same-time-attendee-policy.php';
require_once __DIR__ . '/src/attendees/class-attendee-roster-user-profile.php';
require_once __DIR__ . '/src/post-order/class-post-order-manager.php';
require_once __DIR__ . '/src/admin/class-owner-admin-menu-filter.php';
require_once __DIR__ . '/src/admin/class-pro-upsell.php';
require_once __DIR__ . '/src/admin/class-style-guide-page.php';
require_once __DIR__ . '/src/admin/class-setup-notices.php';
require_once __DIR__ . '/src/admin/class-user-profile-fields.php';
require_once __DIR__ . '/src/admin/class-email-log-repository.php';
require_once __DIR__ . '/src/admin/class-email-log-page.php';
require_once __DIR__ . '/src/oembed/class-oembed-override.php';
require_once __DIR__ . '/src/multilingual/class-multilingual-labels.php';
require_once __DIR__ . '/src/multilingual/class-multilingual-settings-panel.php';
require_once __DIR__ . '/src/multilingual/class-rest-locale.php';
require_once __DIR__ . '/src/multilingual/class-service-menu-texts.php';
require_once __DIR__ . '/src/multilingual/class-service-menu-multilingual-meta-box.php';
require_once __DIR__ . '/src/multilingual/class-resource-texts.php';
require_once __DIR__ . '/src/multilingual/class-resource-multilingual-meta-box.php';
require_once __DIR__ . '/src/resources/resource-labels.php';
require_once __DIR__ . '/src/patterns/class-block-patterns.php';
require_once __DIR__ . '/src/provider-settings/class-industry-presets.php';
require_once __DIR__ . '/src/provider-settings/class-provider-display-name.php';
require_once __DIR__ . '/src/provider-settings/class-settings-repository.php';
require_once __DIR__ . '/src/provider-settings/class-settings-sanitizer.php';
require_once __DIR__ . '/src/provider-settings/class-settings-service.php';
require_once __DIR__ . '/src/customers/class-customer-flag-repository.php';
require_once __DIR__ . '/src/customers/class-customer-flag-service.php';
require_once __DIR__ . '/src/customers/class-customer-flag-settings-page.php';
require_once __DIR__ . '/src/customers/class-customer-flag-meta-box.php';
require_once __DIR__ . '/src/customers/class-customer-flag-user-profile.php';
require_once __DIR__ . '/src/customers/class-customer-flag-booking-guard.php';
require_once __DIR__ . '/src/customers/class-customer-flag-privacy-eraser.php';

use VKBookingManager\Admin\Email_Log_Page;
use VKBookingManager\Admin\Provider_Settings_Page;
use VKBookingManager\Admin\Owner_Admin_Menu_Filter;
use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Admin\Service_Menu_Editor;
use VKBookingManager\Admin\Shift_Dashboard_Page;
use VKBookingManager\Admin\Style_Guide_Page;
use VKBookingManager\Admin\Setup_Notices;
use VKBookingManager\Admin\User_Profile_Fields;
use VKBookingManager\Assets\Common_Styles;
use VKBookingManager\Auth\Auth_Shortcodes;
use VKBookingManager\Attendees\Attendee_Roster;
use VKBookingManager\Attendees\Attendee_Roster_User_Profile;
use VKBookingManager\Availability\Availability_Booking_Cache_Generation;
use VKBookingManager\Availability\Availability_Cache_Generation;
use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\REST\Auth_Form_Controller;
use VKBookingManager\REST\Current_User_Controller;
use VKBookingManager\Bookings\Booking_Admin;
use VKBookingManager\Bookings\Booking_Anonymize_Bulk_Action;
use VKBookingManager\Bookings\Booking_Anonymizer;
use VKBookingManager\Bookings\Booking_Privacy_Eraser;
use VKBookingManager\Bookings\Booking_Privacy_Exporter;
use VKBookingManager\Bookings\Booking_Draft_Controller;
use VKBookingManager\Bookings\Booking_Confirmation_Controller;
use VKBookingManager\Bookings\Booking_Customer_Cancellation;
use VKBookingManager\Bookings\Guest_Booking_Controller;
use VKBookingManager\Bookings\Guest_Cancel_Controller;
use VKBookingManager\Bookings\My_Bookings_Controller;
use VKBookingManager\Bookings\User_Favorites_Controller;
use VKBookingManager\Blocks\Block_Asset_Version;
use VKBookingManager\Blocks\Block_Category;
use VKBookingManager\Blocks\Menu_Loop_Block;
use VKBookingManager\Blocks\Menu_Card_Block;
use VKBookingManager\Blocks\Menu_Search_Block;
use VKBookingManager\Blocks\Reservation_Block;
use VKBookingManager\Blocks\Service_Menu_Detail_Renderer;
use VKBookingManager\Blocks\Reservation_Button_Block;
use VKBookingManager\Blocks\Reservation_Button_Renderer;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Capabilities\Roles_Manager;
use VKBookingManager\Customers\Customer_Flag_Service;
use VKBookingManager\Customers\Customer_Flag_Settings_Page;
use VKBookingManager\Customers\Customer_Flag_Meta_Box;
use VKBookingManager\Customers\Customer_Flag_Privacy_Eraser;
use VKBookingManager\Customers\Customer_Flag_User_Profile;
use VKBookingManager\Customers\Customer_Flag_Booking_Guard;
use VKBookingManager\Integrations\Booking_Event_Dispatcher;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Api_Client;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Connect_Controller;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Connection;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Event_Sync;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Event_Sync_Settings;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Relay_Client;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Settings_Panel;
use VKBookingManager\Integrations\ICalImport\External_Booking_Display;
use VKBookingManager\Integrations\ICalImport\External_Calendar_Admin;
use VKBookingManager\Integrations\ICalImport\External_Calendar_Cron;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\OEmbed\OEmbed_Override;
use VKBookingManager\PostOrder\Post_Order_Manager;
use VKBookingManager\TermOrder\Term_Order_Manager;
use VKBookingManager\Plugin;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Detail_Link;
use VKBookingManager\PostTypes\Service_Menu_Front_Redirect;
use VKBookingManager\PostTypes\Shift_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Privacy_Policy_Page_Migration;
use VKBookingManager\ProviderSettings\Reservation_Page_Migration;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use VKBookingManager\REST\Availability_Controller;
use VKBookingManager\REST\Menu_Preview_Controller;
use VKBookingManager\REST\Reservation_Content_Routes;
use VKBookingManager\REST\Provider_Settings_Controller;
use VKBookingManager\Resources\Resource_Schedule_Meta_Box;
use VKBookingManager\Resources\Resource_Schedule_Template_Repository;
use VKBookingManager\Shifts\Shift_Editor;
use VKBookingManager\Staff\Staff_Editor;
use VKBookingManager\Resources\Resource_Tag_Taxonomy;
use VKBookingManager\Resources\Resource_Delete_Guard;
use VKBookingManager\Bookings\Booking_Auto_Anonymizer;

if ( ! function_exists( 'vkbm_plugin' ) ) {
	/**
	 * Builds the plugin instance.
	 *
	 * @return Plugin|null
	 */
	function vkbm_plugin(): ?Plugin {
		static $plugin = null;

		if ( null !== $plugin ) {
			return $plugin;
		}

		if ( ! class_exists( Plugin::class ) ) {
			return null;
		}

		$settings_repository = new Settings_Repository();
		$settings_sanitizer  = new Settings_Sanitizer();
		$settings_service    = new Settings_Service( $settings_repository, $settings_sanitizer );
		if ( class_exists( Booking_Auto_Anonymizer::class ) ) {
			( new Booking_Auto_Anonymizer() )->register();
		}

		$common_styles = new Common_Styles();
		$roles_manager = new Roles_Manager();
		// $shift_editor は Provider_Settings_Page にも注入するため、先に生成しておく
		// （設定保存成功時にその場でシフトの自動登録を実行するため。安藤レビュー指摘T1対応）。
		$shift_editor = new Shift_Editor();

		// Google カレンダー連携（issue #475）。Pro 版限定のため、無料版では画面もフックも作らない。
		// 中継サーバーとの通信・Google の API 呼び出し・接続状態の保存を、それぞれ別のクラスに分けている。
		// Pro 版でも、中継サーバーの接続先が決まっていない間は「連携」タブを出さず、連携の受け口も
		// 登録しない（判定は Google_Calendar_Connect_Controller::is_available()）。つながらない
		// 連携ボタンがオーナーに見えるのを避けるため。
		$google_calendar_connect_controller = null;
		$google_calendar_settings_panel     = null;
		$google_calendar_event_sync         = null;
		// 無料版の配布物には Google カレンダー連携のファイルが無いため、クラスの有無も確認する。
		if ( class_exists( Google_Calendar_Connect_Controller::class ) && Google_Calendar_Connect_Controller::is_integration_enabled() ) {
			$google_calendar_connection   = new Google_Calendar_Connection();
			$google_calendar_relay_client = new Google_Calendar_Relay_Client();
			$google_calendar_api_client   = new Google_Calendar_Api_Client( $google_calendar_connection, $google_calendar_relay_client );
			// 予定に載せる情報（チェックボックス）の設定（issue #476）。接続・カレンダー選択の
			// コントローラーと、実際に予定を作成・更新・削除する同期処理の両方が参照する。
			$google_calendar_event_sync_settings = new Google_Calendar_Event_Sync_Settings();
			$google_calendar_connect_controller  = new Google_Calendar_Connect_Controller(
				$google_calendar_connection,
				$google_calendar_relay_client,
				$google_calendar_api_client,
				Capabilities::MANAGE_PROVIDER_SETTINGS,
				$google_calendar_event_sync_settings
			);
			$google_calendar_settings_panel      = new Google_Calendar_Settings_Panel(
				$google_calendar_connection,
				$google_calendar_api_client,
				$google_calendar_connect_controller,
				$google_calendar_event_sync_settings
			);
			// 予約の作成・確定・変更・キャンセル・削除を Google カレンダーの予定へ反映する
			// 同期処理（issue #476）。「今すぐ再試行」ボタンは予約編集権限（MANAGE_RESERVATIONS）
			// で操作できるようにする（「連携」タブの操作権限とは別）。
			$google_calendar_event_sync = new Google_Calendar_Event_Sync(
				$google_calendar_connection,
				$google_calendar_api_client,
				$google_calendar_connect_controller,
				$google_calendar_event_sync_settings,
				Capabilities::MANAGE_RESERVATIONS
			);
		}

		$provider_settings_page = new Provider_Settings_Page( $settings_service, Capabilities::MANAGE_PROVIDER_SETTINGS, '', $shift_editor, $google_calendar_settings_panel );
		$email_log_page         = new Email_Log_Page( 'vkbm-provider-settings', Capabilities::MANAGE_PROVIDER_SETTINGS );
		// 開発用スタイルガイド画面は、BM設定と同じ権限を持つユーザーだけに見せる。
		$style_guide_page             = new Style_Guide_Page( Capabilities::MANAGE_PROVIDER_SETTINGS );
		$setup_notices                = new Setup_Notices();
		$user_profile_fields          = new User_Profile_Fields();
		$attendee_roster              = new Attendee_Roster();
		$attendee_roster_profile      = new Attendee_Roster_User_Profile( $attendee_roster );
		$resource_schedule_repository = new Resource_Schedule_Template_Repository();
		$resource_schedule_meta_box   = new Resource_Schedule_Meta_Box( $resource_schedule_repository );
		$staff_editor                 = new Staff_Editor();
		$resource_tag_taxonomy        = new Resource_Tag_Taxonomy();
		$service_menu_editor          = new Service_Menu_Editor();
		$resource_post_type           = new Resource_Post_Type();
		$owner_admin_menu_filter      = new Owner_Admin_Menu_Filter();
		$shift_post_type              = new Shift_Post_Type();
		$service_menu_post_type       = new Service_Menu_Post_Type();
		$service_menu_detail_link     = new Service_Menu_Detail_Link( $settings_repository );
		$service_menu_front_redirect  = new Service_Menu_Front_Redirect( $settings_repository, $service_menu_detail_link );
		$booking_post_type            = new Booking_Post_Type();
		$booking_notification_service = new Booking_Notification_Service( $settings_repository );
		// 予約の状態変化（作成・確定・変更・キャンセル・ゴミ箱・復元・完全削除）を外部連携
		// （後続の #475・#476）へ橋渡しするディスパッチャー。通知サービスと同様に単一インスタンスを
		// 各呼び出し元へ共有し、同一リクエスト内の重複排除（入れ子の保存対策）が機能するようにする
		// （Booking_Event_Dispatcher クラス doc コメント参照）。
		$booking_event_dispatcher = new Booking_Event_Dispatcher();
		// #474: 従来は ajax_confirm_booking() のたびに Booking_Notification_Service を都度生成しており
		// 他クラスと書き方が揃っていなかった（司の decision record 参照）。他クラスと同じ任意引数の
		// 注入に揃え、ここでは通知サービス・イベントディスパッチャーとも共有インスタンスを渡す
		// （未注入の場合は Shift_Dashboard_Page 側で従来どおり都度生成する。既存挙動は変えない）。
		// 顧客フラグサービスは、シフト表の予約カードと顧客フラグ機能（下で登録）で共有する。
		$customer_flag_service           = new Customer_Flag_Service();
		$shift_dashboard_page            = new Shift_Dashboard_Page( Capabilities::MANAGE_PROVIDER_SETTINGS, $booking_notification_service, $booking_event_dispatcher, $customer_flag_service );
		$oembed_override                 = new OEmbed_Override();
		$booking_admin                   = new Booking_Admin( $booking_notification_service, $booking_event_dispatcher, $google_calendar_event_sync );
		$availability_service            = new Availability_Service( $settings_repository );
		$booking_draft_controller        = new Booking_Draft_Controller( $settings_repository, $availability_service );
		$booking_confirmation_controller = new Booking_Confirmation_Controller( $booking_notification_service, $settings_repository, $availability_service, $booking_event_dispatcher );
		$my_bookings_controller          = new My_Bookings_Controller( $settings_repository, $booking_notification_service, $booking_event_dispatcher );
		$user_favorites_controller       = new User_Favorites_Controller();
		$reservation_button_renderer     = new Reservation_Button_Renderer( $settings_repository );
		$menu_search_block               = new Menu_Search_Block();
		$menu_loop_block                 = new Menu_Loop_Block( $settings_repository, $reservation_button_renderer, $service_menu_detail_link );
		$menu_card_block                 = new Menu_Card_Block( $menu_loop_block );
		( new \VKBookingManager\Blocks\Policy_Links_Block( $settings_repository ) )->register();
		// issue #512: render_block フィルタ（ログイン失敗フォールバック描画）から、同一
		// リクエスト内のログイン失敗コード・予約ページURLを参照するために先に生成する。
		$auth_shortcodes              = new Auth_Shortcodes( $settings_service );
		$reservation_block            = new Reservation_Block( $auth_shortcodes, new Service_Menu_Detail_Renderer( $service_menu_detail_link, $menu_loop_block ) );
		$reservation_button_block     = new Reservation_Button_Block( $reservation_button_renderer );
		$availability_controller      = new Availability_Controller( $availability_service );
		$current_user_controller      = new Current_User_Controller( $settings_service );
		$menu_preview_controller      = new Menu_Preview_Controller( $menu_loop_block );
		$provider_settings_controller = new Provider_Settings_Controller( $settings_repository );
		$auth_form_controller         = new Auth_Form_Controller( $auth_shortcodes );
		$post_order_manager           = new Post_Order_Manager(
			array(
				Resource_Post_Type::POST_TYPE,
				Service_Menu_Post_Type::POST_TYPE,
			)
		);
		$term_order_manager           = new Term_Order_Manager(
			array(
				Service_Menu_Post_Type::TAXONOMY,
				Service_Menu_Post_Type::TAXONOMY_GROUP,
				Resource_Tag_Taxonomy::TAXONOMY,
			)
		);

		// リソースタグタクソノミーを登録（Pro版のみの機能）
		// Register the resource tag taxonomy (Pro edition only).
		$resource_tag_taxonomy->register();

		// Google カレンダー連携の接続・解除の受け口を登録する（Pro 版限定。issue #475）。
		// Resource_Delete_Guard と同様、Plugin へ注入せずここで直接登録する。
		if ( null !== $google_calendar_connect_controller ) {
			$google_calendar_connect_controller->register();
		}

		// 予約の状態変化を Google カレンダーの予定へ反映する同期処理を登録する
		// （Pro 版限定。中継サーバーの接続先が決まっていない間は register() 内部で何もしない。issue #476）。
		if ( null !== $google_calendar_event_sync ) {
			$google_calendar_event_sync->register();
		}

		// 予約一覧の一括操作「個人情報を匿名化」を登録する（無料版・Pro 版とも。issue #870）。
		// 匿名化の処理本体は共有のディスパッチャーを渡し、Google カレンダーの予定も匿名化した値で上書きさせる。
		Booking_Anonymizer::register();
		( new \VKBookingManager\Bookings\Booking_User_Deletion( new Booking_Anonymizer( $booking_event_dispatcher ) ) )->register();
		\VKBookingManager\Bookings\Booking_Source::register();
		( new Booking_Anonymize_Bulk_Action( new Booking_Anonymizer( $booking_event_dispatcher ) ) )->register();
		( new Booking_Privacy_Eraser( new Booking_Anonymizer( $booking_event_dispatcher ) ) )->register();
		( new Booking_Privacy_Exporter() )->register();

		// 外部カレンダー（iCal）の取り込み（issue #947。Pro 版の宿泊限定）。30 分ごとの自動取得、
		// 客室の編集画面・客室一覧の画面、取り込み予約の見せ方を登録する。宿泊が有効でないサイトでは、
		// 各クラスの内部で何もしない。無料版の配布物にはこれらのクラスのファイルが無いため、クラスの有無も確認する。
		if ( class_exists( External_Calendar_Cron::class ) ) {
			( new External_Calendar_Cron() )->register();
			( new External_Calendar_Admin() )->register();
			( new External_Booking_Display() )->register();
		}

		// サービスメニュー削除ガードを登録（無料版・Pro 版共通）。
		// Register the service menu delete guard (shared by Free and Pro editions).
		( new \VKBookingManager\Resources\Service_Menu_Delete_Guard() )->register();

		// リソース（スタッフ）削除ガードを登録（実質 Pro 版限定機能。register() 内部で判定する）。
		// Register the resource (staff) delete guard (effectively Pro edition only; gated inside register()).
		// 無料版の配布物にはこのクラスのファイルが無いため、クラスの有無も確認する。
		if ( class_exists( Resource_Delete_Guard::class ) ) {
			( new Resource_Delete_Guard() )->register();
		}

		// 予約画面が読み込むメニュー・リソース・リソースタグの読み取り用ルートを vkbm/v1 に登録する（#1153）。
		// Resource_Delete_Guard と同様、Plugin へ注入せずここで直接登録する。
		( new Reservation_Content_Routes() )->register();

		// 予約画面の REST を、予約画面が添えたページの言語で処理する（#1186）。
		( new \VKBookingManager\Multilingual\Rest_Locale() )->register();

		// プランのタイトル・抜粋・その他条件を言語ごとに入力する欄と、予約画面の REST での出し分け（#1187）。
		( new \VKBookingManager\Multilingual\Service_Menu_Texts() )->register();
		( new \VKBookingManager\Multilingual\Service_Menu_Multilingual_Meta_Box() )->register();
		( new \VKBookingManager\Multilingual\Resource_Texts() )->register();
		( new \VKBookingManager\Multilingual\Resource_Multilingual_Meta_Box() )->register();

		// シフト・サービスメニュー・スタッフ・システム設定の保存/削除で
		// 空き状況キャッシュ（transient）の世代番号を進める（#410 / #412）。
		Availability_Cache_Generation::register();

		// 予約（Booking_Post_Type）の保存/キャンセル/削除では、サイト全体の世代番号ではなく
		// その予約が関係する日付・月だけの世代番号を進める（#417。予約は他の投稿タイプより
		// 保存頻度が桁違いに高く、サイト全体の世代番号へ混ぜると一時保存がほとんど効かなくなるため）。
		Availability_Booking_Cache_Generation::register();

		// Register development-only style guide page (menu appears only when docs/ui/style-guide.html exists).
		$style_guide_page->register();
		$setup_notices->register();
		// 更新前に URL で保存されていた予約ページを、固定ページの選択へ一度だけ切り替える（#1050）。
		( new Reservation_Page_Migration() )->register();
		// 更新前に URL で保存されていたプライバシーポリシーのページを、固定ページの選択へ一度だけ切り替える（#1168）。
		( new Privacy_Policy_Page_Migration() )->register();
		$email_log_page->register();
		( new \VKBookingManager\Bookings\Guest_Request_Record() )->register();
		( new \VKBookingManager\Admin\Guest_Request_Page() )->register();
		$attendee_roster_profile->register();

		// 顧客フラグ機能（種別定義ページ・予約編集メタボックス・ユーザー編集画面の編集欄・予約ブロック連携）を登録する。
		$customer_flag_settings_page = new Customer_Flag_Settings_Page( $customer_flag_service );
		$customer_flag_meta_box      = new Customer_Flag_Meta_Box( $customer_flag_service );
		$customer_flag_user_profile  = new Customer_Flag_User_Profile( $customer_flag_service );
		$customer_flag_booking_guard = new Customer_Flag_Booking_Guard( $customer_flag_service );
		$customer_flag_settings_page->register();
		$customer_flag_meta_box->register();
		$customer_flag_user_profile->register();
		$customer_flag_booking_guard->register();
		// ゲストに付けた顧客フラグは、WordPress 本体の個人データ消去で消す（予約の消去より先に動かす）。
		( new Customer_Flag_Privacy_Eraser( $customer_flag_service ) )->register();

		// ゲスト予約（会員登録なしの予約）の申し込み受付と確認リンクの処理を登録する。受付方法が「会員のみ」（初期値）の間は申し込みを受け付けない。
		( new Guest_Booking_Controller( $booking_confirmation_controller, $booking_notification_service, $settings_repository ) )->register();

		// ゲスト予約のキャンセル用リンク（メールのリンクを開く→確認画面→ボタンでキャンセル）を登録する。キャンセル後の処理はマイページと共通。
		( new Guest_Cancel_Controller( $settings_repository, new Booking_Customer_Cancellation( $settings_repository, $booking_notification_service, $booking_event_dispatcher ) ) )->register();

		// 無料版でプロ版への誘導リンク（プラグイン一覧）を登録する。Pro 版では no-op。
		( new Pro_Upsell() )->register();

		// ブロックインサーターに専用カテゴリーを追加（プラグインのブロックを見つけやすくするため）.
		// Register the block inserter category (so plugin blocks are easy to find).
		( new Block_Category() )->register();

		// ブロックの CSS の ?ver= をプラグインのバージョンに揃える（issue #854）。ブロック登録（init）より前に張る。
		( new Block_Asset_Version() )->register();
		$plugin = new Plugin(
			$common_styles,
			$provider_settings_page,
			$roles_manager,
			$resource_schedule_meta_box,
			$shift_editor,
			$staff_editor,
			$service_menu_editor,
			$shift_dashboard_page,
			$owner_admin_menu_filter,
			$resource_post_type,
			$shift_post_type,
			$service_menu_post_type,
			$service_menu_front_redirect,
			$booking_post_type,
			$booking_admin,
			$booking_draft_controller,
			$my_bookings_controller,
			$menu_search_block,
			$menu_loop_block,
			$menu_card_block,
			$reservation_block,
			$reservation_button_block,
			$availability_controller,
			$current_user_controller,
			$booking_confirmation_controller,
			$menu_preview_controller,
			$provider_settings_controller,
			$booking_notification_service,
			$booking_event_dispatcher,
			$oembed_override,
			$auth_shortcodes,
			$auth_form_controller,
			$post_order_manager,
			$term_order_manager,
			$user_profile_fields,
			$user_favorites_controller
		);

		return $plugin;
	}
}

if ( ! function_exists( 'vkbm_init_plugin' ) ) {
	/**
	 * Bootstraps the plugin.
	 *
	 * @return void
	 */
	function vkbm_init_plugin(): void {
		$plugin = vkbm_plugin();

		if ( ! $plugin instanceof Plugin ) {
			return;
		}

		// 翻訳ファイルを読み込む（無料版・Pro 版のどちらでも必要。file_exists は念のためのガード）。
		$textdomain_file = __DIR__ . '/load-plugin-textdomain.php';
		if ( file_exists( $textdomain_file ) ) {
			require_once $textdomain_file;
		}

		// Load updater per edition.
		$is_pro = class_exists( 'Free_Version_Deactivator' )
			&& Free_Version_Deactivator::is_pro_edition( __FILE__ );

		if ( $is_pro ) {
			$pro_updater_file = __DIR__ . '/class-vkbm-pro-updater.php';
			if ( file_exists( $pro_updater_file ) ) {
				require_once $pro_updater_file;
				if ( class_exists( 'VKBM_Pro_Updater' ) ) {
					VKBM_Pro_Updater::register( __FILE__ );
				}
			}
		} else {
			$free_updater_file = __DIR__ . '/class-vkbm-github-updater.php';
			if ( file_exists( $free_updater_file ) ) {
				require_once $free_updater_file;
				if ( class_exists( 'VKBM_GitHub_Updater' ) ) {
					new VKBM_GitHub_Updater( __FILE__ );
				}
			}
		}

		$plugin->register();

		add_action(
			'after_setup_theme',
			function () {
				if ( is_admin() ) {
					return;
				}

				if ( current_user_can( Capabilities::MANAGE_RESERVATIONS ) ) {
					return;
				}

				show_admin_bar( false );
			}
		);
	}
}

add_action( 'plugins_loaded', 'vkbm_init_plugin' );

if ( ! function_exists( 'vkbm_activate_plugin' ) ) {
	/**
	 * Activation callback.
	 *
	 * @return void
	 */
	function vkbm_activate_plugin(): void {
		$plugin = vkbm_plugin();

		if ( ! $plugin instanceof Plugin ) {
			return;
		}

		$plugin->activate();
	}
}


register_activation_hook( __FILE__, 'vkbm_activate_plugin' );

if ( ! function_exists( 'vkbm_deactivate_plugin' ) ) {
	/**
	 * 無効化時のコールバック。
	 *
	 * シフトの自動登録用の WP-Cron イベントなど、プラグイン無効化時に解除すべき予約処理をまとめて解除する。
	 *
	 * @return void
	 */
	function vkbm_deactivate_plugin(): void {
		$plugin = vkbm_plugin();

		if ( ! $plugin instanceof Plugin ) {
			return;
		}

		$plugin->deactivate();
	}
}

register_deactivation_hook( __FILE__, 'vkbm_deactivate_plugin' );


if ( ! function_exists( 'vkbm_normalize_reservation_page_url' ) ) {
	/**
	 * Normalize reservation page URL against the current site.
	 *
	 * @param string $url Raw URL from settings.
	 * @return string
	 */
	function vkbm_normalize_reservation_page_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		if ( str_starts_with( $url, 'http://' ) || str_starts_with( $url, 'https://' ) ) {
			return esc_url_raw( $url );
		}

		if ( str_starts_with( $url, '//' ) ) {
			$scheme = is_ssl() ? 'https:' : 'http:';

			return esc_url_raw( $scheme . $url );
		}

		if ( ! str_starts_with( $url, '/' ) ) {
			$url = '/' . $url;
		}

		return esc_url_raw( home_url( $url ) );
	}
}

if ( ! function_exists( 'vkbm_get_reservation_page_logout_url' ) ) {
	/**
	 * Retrieve and cache the reservation page URL for logout redirects.
	 *
	 * @return string
	 */
	function vkbm_get_reservation_page_logout_url(): string {
		static $cached = null;

		if ( null !== $cached ) {
			return $cached;
		}

		$cached = \VKBookingManager\Common\Reservation_Page_Url::get_url( ( new Settings_Repository() )->get_settings() );

		return $cached;
	}
}

if ( ! function_exists( 'vkbm_resolve_logout_redirect' ) ) {
	/**
	 * wp_logout で転送する先を決める。
	 * 戻り先の指定（redirect_to）があれば、WordPress 標準の処理に任せるため空文字を返す。
	 *
	 * @param string $requested_redirect リクエストの redirect_to の値。
	 * @param string $reservation_page_url 正規化済みの予約ページ URL。
	 * @return string 転送先 URL。転送しない場合は空文字。
	 */
	function vkbm_resolve_logout_redirect( string $requested_redirect, string $reservation_page_url ): string {
		if ( '' !== trim( $requested_redirect ) ) {
			return '';
		}

		return $reservation_page_url;
	}
}

if ( ! function_exists( 'vkbm_get_requested_logout_redirect' ) ) {
	/**
	 * リクエストから redirect_to を文字列で取り出す。無い・文字列以外（配列など）の場合は空文字を返す。
	 *
	 * @param array<string, mixed> $request $_REQUEST 相当の配列。
	 * @return string サニタイズ済みの redirect_to。
	 */
	function vkbm_get_requested_logout_redirect( array $request ): string {
		if ( ! isset( $request['redirect_to'] ) || ! is_string( $request['redirect_to'] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $request['redirect_to'] ) );
	}
}

if ( ! function_exists( 'vkbm_should_redirect_on_logout' ) ) {
	/**
	 * ログアウト時に予約ページへ転送してよい種類のリクエストかを返す。
	 *
	 * AJAX・REST API・WP-CLI・WP-Cron は画面遷移を伴わない処理のため、転送して処理を終了すると
	 * 他のプラグインがプログラムからログアウトさせる処理など、呼び出し元の処理が途中で止まる。
	 *
	 * @param bool $is_ajax AJAX（admin-ajax.php）の処理中か。
	 * @param bool $is_rest REST API の処理中か。
	 * @param bool $is_cli  WP-CLI の処理中か。
	 * @param bool $is_cron WP-Cron の処理中か。
	 * @return bool 転送してよければ true。
	 */
	function vkbm_should_redirect_on_logout( bool $is_ajax, bool $is_rest, bool $is_cli, bool $is_cron ): bool {
		return ! ( $is_ajax || $is_rest || $is_cli || $is_cron );
	}
}

// ログアウト時、戻り先の指定が無ければ予約ページ URL へ転送する（指定があれば WordPress 標準の処理に任せる）。
add_action(
	'wp_logout',
	static function (): void {
		// 画面遷移を伴わない処理（AJAX・REST API・WP-CLI・WP-Cron）の中では転送も exit もしない。
		$can_redirect = vkbm_should_redirect_on_logout(
			wp_doing_ajax(),
			defined( 'REST_REQUEST' ) && REST_REQUEST,
			defined( 'WP_CLI' ) && WP_CLI,
			wp_doing_cron()
		);

		if ( ! $can_redirect ) {
			return;
		}

		// wp-login.php?action=logout 側で nonce（check_admin_referer）検証済みのため、ここでは redirect_to の有無だけを見る。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested = vkbm_get_requested_logout_redirect( $_REQUEST );
		$redirect  = vkbm_resolve_logout_redirect( $requested, vkbm_get_reservation_page_logout_url() );

		if ( '' === $redirect ) {
			return;
		}

		wp_safe_redirect( $redirect );
		exit;
	},
	0
);
