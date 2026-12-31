<?php
/**
 * REST controller for current user bookings.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Common\Booking_Price;
use VKBookingManager\Common\Price_Tiers;
use VKBookingManager\Integrations\Booking_Event_Dispatcher;
use VKBookingManager\Multilingual\Service_Menu_Texts;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use function __;
use function absint;
use function add_action;
use function current_time;
use function get_current_user_id;
use function get_post;
use function get_post_meta;
use function get_the_title;
use function is_user_logged_in;
use function register_rest_route;
use function rest_ensure_response;
use function sanitize_text_field;
use function sanitize_textarea_field;

/**
 * Provides current user's booking list.
 */
class My_Bookings_Controller {
	private const REST_NAMESPACE = 'vkbm/v1';

	private const META_SERVICE_ID         = '_vkbm_booking_service_id';
	private const META_RESOURCE_ID        = '_vkbm_booking_resource_id';
	private const META_SERVICE_START      = '_vkbm_booking_service_start';
	private const META_SERVICE_END        = '_vkbm_booking_service_end';
	private const META_IS_STAFF_PREFERRED = '_vkbm_booking_is_staff_preferred';
	private const META_NOMINATION_FEE     = '_vkbm_booking_nomination_fee';
	private const META_BASE_PRICE         = '_vkbm_booking_service_base_price';
	private const META_BASE_TOTAL_PRICE   = '_vkbm_booking_base_total_price';
	private const META_GUESTS             = '_vkbm_booking_guests';
	private const META_GUEST_TIERS        = '_vkbm_booking_guest_tiers';
	private const META_STATUS             = '_vkbm_booking_status';

	/**
	 * Settings repository.
	 *
	 * @var Settings_Repository
	 */
	private Settings_Repository $settings_repository;

	/**
	 * キャンセルの可否の判定と実行（ゲスト予約のキャンセル用リンクと共通）。
	 *
	 * @var Booking_Customer_Cancellation
	 */
	private Booking_Customer_Cancellation $customer_cancellation;

	/**
	 * Constructor.
	 *
	 * @param Settings_Repository|null           $settings_repository Provider settings repository.
	 * @param Booking_Notification_Service|null  $notification_service Notification handler.
	 * @param Booking_Event_Dispatcher|null      $event_dispatcher 予約の状態変化を外部連携へ橋渡しするディスパッチャー。
	 * @param Booking_Customer_Cancellation|null $customer_cancellation キャンセルの可否の判定と実行。省略時は、上の 3 つから作る。
	 */
	public function __construct(
		?Settings_Repository $settings_repository = null,
		?Booking_Notification_Service $notification_service = null,
		?Booking_Event_Dispatcher $event_dispatcher = null,
		?Booking_Customer_Cancellation $customer_cancellation = null
	) {
		$this->settings_repository   = $settings_repository ?? new Settings_Repository();
		$this->customer_cancellation = $customer_cancellation ?? new Booking_Customer_Cancellation( $this->settings_repository, $notification_service, $event_dispatcher );
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/my-bookings',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_bookings' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'future_only' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/my-bookings/(?P<id>\\d+)/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_booking' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
			)
		);
	}

	/**
	 * Return current user's bookings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_bookings( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return rest_ensure_response( array() );
		}

		$settings     = $this->settings_repository->get_settings();
		$cancel_mode  = isset( $settings['provider_booking_cancel_mode'] ) ? (string) $settings['provider_booking_cancel_mode'] : 'hours';
		$cancel_hours = isset( $settings['provider_booking_cancel_deadline_hours'] ) ? (int) $settings['provider_booking_cancel_deadline_hours'] : 24;

		$future_only = (bool) $request->get_param( 'future_only' );
		// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- Intentional site-local timestamp used consistently for comparisons.
		$now = (int) current_time( 'timestamp' );

		$query = new \WP_Query(
			array(
				'post_type'              => Booking_Post_Type::POST_TYPE,
				'post_status'            => 'any',
				'author'                 => $user_id,
				'posts_per_page'         => 100,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				// ループ内で予約ごとに多数の post meta を読むため、一括先読みを有効にして問い合わせ回数を抑える。
				'update_post_meta_cache' => true,
			)
		);

		// ループ内で参照するメニューの meta（_vkbm_other_conditions / _vkbm_base_price ほか）を一括先読みする。
		// 予約の meta は上の WP_Query で先読み済みのため、ここでのメニューID収集では追加の問い合わせは発生しない。
		$menu_ids = array();
		foreach ( $query->posts as $booking_post ) {
			$menu_id = (int) get_post_meta( (int) $booking_post->ID, self::META_SERVICE_ID, true );
			if ( $menu_id > 0 ) {
				$menu_ids[ $menu_id ] = $menu_id;
			}
		}
		if ( ! empty( $menu_ids ) ) {
			$menu_ids = array_values( $menu_ids );
			update_meta_cache( 'post', $menu_ids );
			// メニュー名（get_the_title）・メニュー判定（get_post）用の投稿本体も一括先読みする（meta は直前で先読み済み。メニューのタームはここでは使わないため読まない）。
			_prime_post_caches( $menu_ids, false, false );
		}

		$items = array();
		foreach ( $query->posts as $booking_post ) {
			$booking_id = (int) $booking_post->ID;
			if ( $booking_id <= 0 ) {
				continue;
			}

			$start_at = sanitize_text_field( (string) get_post_meta( $booking_id, self::META_SERVICE_START, true ) );
			if ( '' === $start_at ) {
				continue;
			}

			$start_timestamp = strtotime( $start_at );
			if ( false === $start_timestamp ) {
				continue;
			}

			if ( $future_only && $start_timestamp < $now ) {
				continue;
			}

			$menu_id      = (int) get_post_meta( $booking_id, self::META_SERVICE_ID, true );
			$price_hidden = Booking_Price::is_booking_price_hidden( $booking_id );
			$resource_id  = (int) get_post_meta( $booking_id, self::META_RESOURCE_ID, true );

			$menu_name     = $menu_id > 0 ? Service_Menu_Texts::get_title( $menu_id ) : '';
			$resource_name = $resource_id > 0 ? vkbm_get_resource_display_name( $resource_id, true ) : vkbm_get_no_nomination_label();

			$other_conditions = '';
			if ( $menu_id > 0 ) {
				$other_conditions = trim(
					sanitize_textarea_field(
						Service_Menu_Texts::get_other_conditions( $menu_id )
					)
				);
			}

			$end_at             = sanitize_text_field( (string) get_post_meta( $booking_id, self::META_SERVICE_END, true ) );
			$is_staff_preferred = '1' === (string) get_post_meta( $booking_id, self::META_IS_STAFF_PREFERRED, true );
			$nomination_fee     = (int) get_post_meta( $booking_id, self::META_NOMINATION_FEE, true );
			// 基本料金スナップショット。未保存の旧予約はメニューの _vkbm_base_price をフォールバックに使う
			// （管理画面 render_meta_box と同じ挙動。¥0 表示・合計の過小計算を防ぐ）。
			$base_price = metadata_exists( 'post', $booking_id, self::META_BASE_PRICE )
				? (int) get_post_meta( $booking_id, self::META_BASE_PRICE, true )
				: ( $menu_id > 0 ? max( 0, (int) get_post_meta( $menu_id, '_vkbm_base_price', true ) ) : 0 );
			// 予約人数（複数人予約）。未設定の既存予約は1名として扱う。
			$guests        = max( 1, (int) get_post_meta( $booking_id, self::META_GUESTS, true ) );
			$guests_labels = Service_Menu_Post_Type::resolve_booking_guests_labels( $booking_id );
			// 料金区分の人数内訳スナップショット。未設定の既存予約は空配列（従来表示）。
			$guest_tiers    = Price_Tiers::normalize_guest_tiers( get_post_meta( $booking_id, self::META_GUEST_TIERS, true ) );
			$has_base_total = metadata_exists( 'post', $booking_id, self::META_BASE_TOTAL_PRICE );
			// 予約時点の料金の単位（1ツアーあたりの予約だけ保存されている）。合計未保存の旧データの再計算に使う。
			$price_unit = Booking_Price::normalize_unit( get_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_UNIT, true ) );
			$base_total = $has_base_total
				? (int) get_post_meta( $booking_id, self::META_BASE_TOTAL_PRICE, true )
				: Booking_Price::calculate_total(
					array(
						'price_unit'     => $price_unit,
						'base_price'     => $base_price,
						'guests'         => $guests,
						'nomination_fee' => $nomination_fee,
					)
				);

			// #391: サイト全体の判定からメニュー単位の判定へ置き換え。既存メニュー（新メタ未設定＝指名を使う）は
			// サイト全体の設定と等価な結果になるため、この置き換えで既存メニューの挙動は変わらない。
			if ( ! Staff_Editor::is_nomination_enabled_for_menu( $menu_id ) ) {
				$nomination_fee = 0;
				// 保存済みの基本料金合計があるときは、予約時に確定した（実際に請求した）金額を保持する。
				// 指名ON時に作成され後で指名OFFになった予約で、合計が書き換わるのを防ぐ。
				// 保存値が無い場合のみ「基本料金 × 人数」で再計算する。
				if ( ! $has_base_total ) {
					$base_total = Booking_Price::calculate_service_total(
						array(
							'price_unit' => $price_unit,
							'base_price' => $base_price,
							'guests'     => $guests,
						)
					);
				}
			}
			$status = sanitize_text_field( (string) get_post_meta( $booking_id, self::META_STATUS, true ) );

			$can_cancel = Booking_Cancellation_Policy::can_cancel( $start_timestamp, $now, $status, $cancel_mode, $cancel_hours );

			$items[] = array(
				'id'                      => $booking_id,
				'start_at'                => $start_at,
				'end_at'                  => $end_at,
				// 泊の予約の泊数（予約に保存した値。泊の予約でなければ 0）。画面はこの値でチェックイン／チェックアウト表示に切り替える。
				'nights'                  => Lodging_Booking::get_booking_nights( $booking_id ),
				'estimated_check_in_time' => Lodging_Booking::get_booking_estimated_check_in_time( $booking_id ),
				// 過去の予約かどうか（開始日時が現在より前）。タイムゾーン依存の判定を
				// サーバ側に寄せ、フロントの誤判定を防ぐ。「同じ内容で予約する」での
				// 過去／今後セクションの振り分けに使う。
				'is_past'                 => ( $start_timestamp < $now ),
				'can_cancel'              => $can_cancel && ! ( 'no_show' === $status && \VKBookingManager\Tickets\Ticket_Booking::usage( $booking_id ) ),
				'same_time_enabled'       => \VKBookingManager\Attendees\Same_Time_Attendee_Policy::is_enabled( $settings ),
				'ticket_return_message'   => \VKBookingManager\Tickets\Ticket_Booking::return_message( $booking_id ),
				'is_staff_preferred'      => $is_staff_preferred,
				'other_conditions'        => $other_conditions,
				'menu_id'                 => $menu_id,
				'menu_name'               => $menu_name,
				'resource_id'             => $resource_id,
				'resource_name'           => $resource_name,
				'attendee_name'           => ( 'disabled' !== \VKBookingManager\Common\Attendee_Name::get_mode( $settings ) || \VKBookingManager\Attendees\Same_Time_Attendee_Policy::is_enabled( $settings ) ) ? \VKBookingManager\Common\Attendee_Name::sanitize( get_post_meta( $booking_id, \VKBookingManager\Common\Attendee_Name::META_KEY, true ) ) : '',
				'attendee_name_label'     => \VKBookingManager\Common\Attendee_Name::get_label( $settings ),
				'base_price'              => $price_hidden ? 0 : $base_price,
				'price_hidden'            => $price_hidden,
				'guests'                  => $guests,
				'guests_count_label'      => $guests_labels['guests_count_label'],
				'guests_unit_label'       => $guests_labels['guests_unit_label'],
				'guest_tiers'             => $price_hidden ? array() : $guest_tiers,
				// 予約時点の料金の単位。1ツアーあたりの予約は、区分ごとの人数を人数の行の構成として出す（#1003）。
				'price_unit'              => $price_unit,
				// 1ツアーあたりで規定人数を超えた分の追加料金の内訳（超過した人がいない予約は空配列。#1003）。画面はツアー料金（base_price）と分けて出す。
				'extra_guests'            => $price_hidden ? array() : Booking_Price::normalize_extra_guests( get_post_meta( $booking_id, Booking_Price::META_BOOKING_EXTRA_GUESTS, true ) ),
				'nomination_fee'          => $price_hidden ? 0 : $nomination_fee,
				'total_price'             => $price_hidden ? 0 : max( 0, $base_total ),
				'status'                  => $status,
				// キャンセル済みの予約だけ、決済プラグインが返す返金の内容（status と amount。無ければ null）を載せる。
				'refund'                  => 'cancelled' === $status ? Booking_Refund_Summary::get_for_my_bookings( $booking_id ) : null,
				'start_ts'                => $start_timestamp,
			);
		}

		usort(
			$items,
			static function ( array $a, array $b ): int {
				return (int) $a['start_ts'] <=> (int) $b['start_ts'];
			}
		);

		foreach ( $items as &$item ) {
			unset( $item['start_ts'] );
		}
		unset( $item );

		return rest_ensure_response( $items );
	}

	/**
	 * Cancel booking for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel_booking( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return new WP_Error( 'not_logged_in', __( 'Login required.', 'vk-booking-manager' ), array( 'status' => 401 ) );
		}

		$booking_id = absint( $request['id'] ?? 0 );
		if ( $booking_id <= 0 ) {
			return new WP_Error( 'invalid_booking', __( 'The reservation ID is invalid.', 'vk-booking-manager' ), array( 'status' => 400 ) );
		}

		$post = get_post( $booking_id );
		if ( ! $post instanceof WP_Post || Booking_Post_Type::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'booking_not_found', __( 'No reservations found.', 'vk-booking-manager' ), array( 'status' => 404 ) );
		}

		if ( (int) $post->post_author !== $user_id ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to cancel this reservation.', 'vk-booking-manager' ), array( 'status' => 403 ) );
		}

		// 可否の判定とキャンセル後の処理（ステータス変更・通知メール・外部連携への通知）は、
		// ゲスト予約のキャンセル用リンクと共通の部品に任せる。
		$result = $this->customer_cancellation->cancel( $booking_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data    = array( 'cancelled' => true );
		$message = \VKBookingManager\Tickets\Ticket_Booking::return_message( $booking_id, true );
		if ( '' !== $message ) {
			$data['ticket_returned'] = $message;
		}
		return new WP_REST_Response( $data );
	}
}
