<?php
/**
 * Booking notification service.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use VKBookingManager\Admin\Email_Log_Repository;
use VKBookingManager\Bookings\Booking_Customer_Cancellation;
use VKBookingManager\Bookings\Booking_Source;
use VKBookingManager\Bookings\Booking_Refund_Summary;
use VKBookingManager\Bookings\Guest_Cancel_Controller;
use VKBookingManager\Bookings\Lodging_Booking;
use VKBookingManager\Common\Booking_Price;
use VKBookingManager\Common\Booking_Price_Display;
use VKBookingManager\Common\Mail_Error_Capture;
use VKBookingManager\Common\Mail_From;
use VKBookingManager\Common\Price_Tiers;
use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\Multilingual\Multilingual_Labels;
use VKBookingManager\Multilingual\Service_Menu_Texts;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Email_Guidance;
use VKBookingManager\Resources\Resource_Tag_Taxonomy;
use VKBookingManager\Staff\Staff_Editor;
use WP_Post;
use WP_User;
use function absint;
use function add_action;
use function add_filter;
use function admin_url;
use function __;
use function get_user_by;
use function get_option;
use function get_post;
use function get_post_meta;
use function get_available_languages;
use function get_post_status;
use function get_post_type;
use function get_bloginfo;
use function home_url;
use function is_email;
use function number_format_i18n;
use function sanitize_email;
use function sanitize_text_field;
use function sprintf;
use function strtotime;
use function remove_filter;
use function restore_previous_locale;
use function switch_to_locale;
use function wp_date;
use function wp_next_scheduled;
use function wp_schedule_event;
use function wp_schedule_single_event;
use function wp_timezone;
use function wp_clear_scheduled_hook;
use function wp_specialchars_decode;
use function wp_strip_all_tags;
use function wp_mail;
use function update_post_meta;
use function vkbm_get_menu_label_text;

/**
 * Handles booking-related email notifications.
 */
class Booking_Notification_Service {
	private const RETRY_ACTION            = 'vkbm_retry_booking_email';
	private const RETRY_DELAY             = 300;
	private const MAX_ATTEMPTS            = 3;
	private const REMINDER_ACTION         = 'vkbm_send_booking_reminders';
	private const REMINDER_SCHEDULE       = 'vkbm_quarter_hour';
	private const REMINDER_WINDOW         = 3600;
	private const META_REMINDER_SENT      = '_vkbm_booking_reminder_sent';
	private const META_LOCALE             = '_vkbm_booking_locale';
	private const META_DATE_START         = '_vkbm_booking_service_start';
	private const META_STATUS             = '_vkbm_booking_status';
	private const META_GUESTS             = '_vkbm_booking_guests';
	private const META_GUEST_TIERS        = '_vkbm_booking_guest_tiers';
	private const TYPE_PENDING_CUSTOMER   = 'pending_customer';
	private const TYPE_PENDING_PROVIDER   = 'pending_provider';
	private const TYPE_CONFIRMED_CUSTOMER = 'confirmed_customer';
	private const TYPE_CONFIRMED_PROVIDER = 'confirmed_provider';
	private const TYPE_CANCELLED_CUSTOMER = 'cancelled_customer';
	private const TYPE_CANCELLED_PROVIDER = 'cancelled_provider';
	private const TYPE_REMINDER_CUSTOMER  = 'reminder_customer';
	private const TYPE_GUEST_VERIFICATION = 'guest_verification_customer';

	/**
	 * Settings store.
	 *
	 * @var Settings_Repository
	 */
	private $settings_repository;

	/**
	 * メールログの保存先。
	 *
	 * @var Email_Log_Repository
	 */
	private $email_log_repository;

	/**
	 * Constructor.
	 *
	 * @param Settings_Repository       $settings_repository  Settings store.
	 * @param Email_Log_Repository|null $email_log_repository メールログの保存先（テスト時の差し替え用。省略時は新規作成）。
	 */
	public function __construct( Settings_Repository $settings_repository, ?Email_Log_Repository $email_log_repository = null ) {
		$this->settings_repository  = $settings_repository;
		$this->email_log_repository = $email_log_repository ?? new Email_Log_Repository();
	}

	/**
	 * Register cron hook listeners.
	 */
	public function register(): void {
		add_action( self::RETRY_ACTION, array( $this, 'handle_retry' ), 10, 3 );
		add_action( self::REMINDER_ACTION, array( $this, 'handle_reminders' ) );
		add_action( 'init', array( $this, 'ensure_reminder_schedule' ) );
		add_filter( 'cron_schedules', array( $this, 'register_cron_schedules' ) );
	}

	/**
	 * ゲスト予約の確認メール（リンク付き）をお客様へ送る。
	 *
	 * この時点では予約（予約データ）がまだ無いため、予約の下書きから本文の予約内容を組み立てる。
	 * お客様が自由に書ける備考は、他人のメールアドレス宛てに好きな文章を送る手段に使われないよう、本文に載せない。
	 * 再送はしない（送れなかったときは呼び出し側が申し込みを失敗として扱う）。
	 *
	 * @param array<string,mixed> $data 送信内容。name（お名前）、email（宛先）、verify_url（確認リンク）、
	 *                                  expires_at（リンクの有効期限の Unix タイムスタンプ）、draft（予約の下書き）、
	 *                                  attendee_name（ご利用になる方）、is_pending（リンクを開いた後が仮予約か）。
	 * @return bool 送信できたら true。
	 */
	public function send_guest_verification( array $data ): bool {
		$draft = isset( $data['draft'] ) && is_array( $data['draft'] ) ? $data['draft'] : array();
		return $this->with_locale(
			(string) ( $draft['locale'] ?? '' ),
			function () use ( $data ): bool {
				return $this->send_guest_verification_in_locale( $data );
			}
		);
	}

	/**
	 * 下書きの言語でゲスト確認メールを組み立てて送る。
	 *
	 * @param array<string,mixed> $data 送信内容。
	 * @return bool 送信できたら true。
	 */
	private function send_guest_verification_in_locale( array $data ): bool {
		$email = sanitize_email( (string) ( $data['email'] ?? '' ) );
		if ( ! is_email( $email ) ) {
			return false;
		}

		$draft   = isset( $data['draft'] ) && is_array( $data['draft'] ) ? $data['draft'] : array();
		$payload = $this->build_draft_payload( $draft, (string) ( $data['attendee_name'] ?? '' ) );

		$payload['customer_name']  = (string) ( $data['name'] ?? '' );
		$payload['customer_email'] = $email;

		$subject = sprintf(
			/* translators: %s: Provider name. */
			__( '[ %s ] Please complete your reservation request (confirmation email)', 'vk-booking-manager' ),
			$payload['provider_name']
		);

		$expires_at = (int) ( $data['expires_at'] ?? 0 );
		$lines      = array();
		$lines[]    = __( 'Dear customer,', 'vk-booking-manager' );
		$lines[]    = '';
		$lines[]    = __( 'Your reservation request is not complete yet. Please open the following link to complete your request.', 'vk-booking-manager' );
		$lines[]    = '';
		$lines[]    = (string) ( $data['verify_url'] ?? '' );
		$lines[]    = '';
		$lines[]    = ! empty( $data['is_pending'] )
			? __( 'When you open the link, your request will be complete and received as a tentative reservation. We will review the details and email you once your reservation is confirmed.', 'vk-booking-manager' )
			: __( 'When you open the link, your request will be complete and your reservation will be confirmed.', 'vk-booking-manager' );
		$lines[]    = '';
		if ( $expires_at > 0 ) {
			$lines[] = sprintf(
				/* translators: %s: Expiration date and time of the confirmation link. */
				__( 'This link is valid until %s.', 'vk-booking-manager' ),
				$this->format_datetime_with_weekday( wp_date( 'Y-m-d H:i:s', $expires_at, wp_timezone() ) )
			);
			$lines[] = __( 'If the link has expired, please make the reservation again from the reservation page.', 'vk-booking-manager' );
		}
		$lines[] = __( 'We check availability again when you open the link. If the date and time have been taken by another reservation in the meantime, the reservation cannot be made.', 'vk-booking-manager' );
		$lines[] = '';
		// 確認前の自由入力を本文に出さないよう、送信に渡す payload と分ける。
		$body_payload                  = $payload;
		$body_payload['attendee_name'] = '';
		$lines                         = array_merge( $lines, $this->get_reservation_information_lines( $body_payload ) );
		if ( '' !== (string) $payload['price_label'] ) {
			// 確認メールの料金は下書きからの目安。確定時に指名料・貸し切り料金などを計算し直すため、金額が変わることがある。
			$lines[] = __( 'The price shown is a guide. The amount in the email sent after confirmation is the final amount.', 'vk-booking-manager' );
		}
		$lines[] = '';
		$lines[] = __( 'If you do not recognize this email, please discard it without opening the link. No reservation will be created.', 'vk-booking-manager' );
		$lines[] = '';
		$lines[] = '===========';
		$lines[] = $payload['provider_name'];
		if ( $payload['provider_phone'] ) {
			/* translators: %s: Provider phone number. */
			$lines[] = sprintf( __( 'TEL: %s', 'vk-booking-manager' ), $payload['provider_phone'] );
		}
		if ( $payload['provider_address'] ) {
			$lines[] = $payload['provider_address'];
		}
		if ( $payload['provider_site'] ) {
			$lines[] = $payload['provider_site'];
		}

		return $this->send_mail( $email, $subject, implode( "\n", $lines ), self::TYPE_GUEST_VERIFICATION, $payload, 0, 0, 0 );
	}

	/**
	 * 指定した投稿タイプで、公開中の投稿かどうかを返す。
	 *
	 * @param int    $post_id   投稿 ID。
	 * @param string $post_type 期待する投稿タイプ。
	 * @return bool 該当すれば true。
	 */
	private function is_published_post_of_type( int $post_id, string $post_type ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		return get_post_type( $post_id ) === $post_type && 'publish' === get_post_status( $post_id );
	}

	/**
	 * 公開中のリソース（スタッフ・客室）の表示名を返す。該当しなければ空文字を返す。
	 *
	 * @param int $resource_id リソースの投稿 ID。
	 * @return string 表示名。
	 */
	private function get_published_resource_display_name( int $resource_id ): string {
		if ( ! $this->is_published_post_of_type( $resource_id, Resource_Post_Type::POST_TYPE ) ) {
			return '';
		}

		return vkbm_get_resource_display_name( $resource_id, true );
	}

	/**
	 * 予約の下書きから、確認メールの本文に使う予約内容を組み立てる。
	 *
	 * 予約が無い時点のため、保存済みの予約メタではなく下書きとメニュー・リソースの設定から作る。
	 * 料金は目安の表示で、予約の確定後に送るメールの金額が正。
	 *
	 * @param array<string,mixed> $draft         予約の下書き。
	 * @param string              $attendee_name ご利用になる方の名前（入力が無ければ空文字）。
	 * @return array<string,mixed> build_booking_payload() と同じ形の予約内容（booking_id は 0）。
	 */
	private function build_draft_payload( array $draft, string $attendee_name ): array {
		$settings           = $this->settings_repository->get_settings();
		$menu_id            = isset( $draft['menu_id'] ) ? (int) $draft['menu_id'] : 0;
		$staff_id           = isset( $draft['resource_id'] ) ? (int) $draft['resource_id'] : 0;
		$is_staff_preferred = ! empty( $draft['is_staff_preferred'] ) && Staff_Editor::is_enabled();
		$guests             = max( 1, isset( $draft['guests'] ) ? (int) $draft['guests'] : 1 );
		$resolved_tiers     = Price_Tiers::resolve_guest_tiers( Price_Tiers::normalize_tiers( get_post_meta( $menu_id, '_vkbm_price_tiers', true ) ), $draft['guest_tiers'] ?? array() );
		// 無効になった区分のメタが残っていても、全区分0名で基本料金を上書きしない。
		$guest_tiers        = Price_Tiers::total_count( $resolved_tiers ) > 0 ? $resolved_tiers : array();
		$nomination_enabled = Staff_Editor::is_nomination_enabled_for_menu( $menu_id );
		$price_hidden       = Service_Menu_Post_Type::is_price_hidden( $menu_id );
		$nomination_fee     = $nomination_enabled ? max( 0, isset( $draft['nomination_fee'] ) ? (int) $draft['nomination_fee'] : 0 ) : 0;
		$lodging            = isset( $draft['lodging'] ) && is_array( $draft['lodging'] ) ? $draft['lodging'] : array();
		$slot               = isset( $draft['slot'] ) && is_array( $draft['slot'] ) ? $draft['slot'] : array();

		// 予約メニューとして公開中の投稿だけを対象にする。
		$is_menu_usable = $this->is_published_post_of_type( $menu_id, Service_Menu_Post_Type::POST_TYPE );
		$menu_title     = $is_menu_usable ? Service_Menu_Texts::get_title( $menu_id ) : '';

		$staff_title = '';
		$nights      = 0;
		if ( array() !== $lodging ) {
			// キーの無い旧下書きだけ、確定時と同じ開始時刻を確認メールに出す。
			if ( ! array_key_exists( 'estimated_check_in_time', $lodging ) ) {
				$lodging['estimated_check_in_time'] = Service_Menu_Post_Type::get_check_in_time( $menu_id );
			}

			// 泊の予約: 客室を出し、日時の行はチェックイン／チェックアウトにする。
			$nights = (int) ( $lodging['nights'] ?? 0 );
			if ( $staff_id > 0 ) {
				$staff_title = $this->get_published_resource_display_name( $staff_id );
			}
			$date_format = (string) get_option( 'date_format' );
			$datetime    = sprintf(
				/* translators: 1: Check-in date and time, 2: Check-out date and time. */
				__( 'Check-in %1$s / Check-out %2$s', 'vk-booking-manager' ),
				wp_date( $date_format, (int) strtotime( (string) ( $lodging['check_in_date'] ?? '' ) ), wp_timezone() ),
				wp_date( $date_format, (int) strtotime( (string) ( $lodging['check_out_date'] ?? '' ) ), wp_timezone() )
			);
		} else {
			if ( $nomination_enabled ) {
				$staff_title = $is_staff_preferred && $staff_id > 0 ? $this->get_published_resource_display_name( $staff_id ) : vkbm_get_no_nomination_label();
			}
			$start_ts = strtotime( (string) ( $slot['start_at'] ?? '' ) );
			$end_ts   = strtotime( (string) ( $slot['end_at'] ?? '' ) );
			$datetime = false !== $start_ts && false !== $end_ts
				? $this->format_reservation_datetime_range( wp_date( 'Y-m-d H:i:s', $start_ts ), wp_date( 'Y-m-d H:i:s', $end_ts ) )
				: __( 'Not set', 'vk-booking-manager' );
		}

		$duration_heading = vkbm_get_duration_label();
		if ( $nights > 0 ) {
			$duration         = Lodging_Booking::format_nights_label( $nights );
			$duration_heading = __( 'Number of nights', 'vk-booking-manager' );
		} else {
			$duration = $this->get_menu_duration( $menu_id );
		}

		// 料金は、泊の予約では確定時に計算するため出さない。料金区分があれば区分の合計、無ければ基本料金×人数。
		$guests_labels         = Service_Menu_Post_Type::resolve_menu_guests_labels( $menu_id );
		$price_label           = '';
		$price_breakdown_lines = array();
		if ( 0 === $nights && ! $price_hidden ) {
			// 料金の単位が「1ツアーあたり」のメニューは人数を掛けない（下書きの計算と同じ Booking_Price で求める）。
			$price_unit        = Service_Menu_Post_Type::get_price_unit( $menu_id );
			$base_price        = max( 0, (int) get_post_meta( $menu_id, '_vkbm_base_price', true ) );
			$extra_guest_tiers = Booking_Price::is_per_booking( $price_unit ) && ! empty( $guest_tiers )
				? Booking_Price::resolve_extra_guest_tiers( $guest_tiers, Service_Menu_Post_Type::get_included_guests( $menu_id ) )
				: array();
			if ( array() !== $extra_guest_tiers ) {
				// 規定人数を超えた人がいる予約は、ツアー料金に追加料金を足した金額を出す（#1003）。超過がなければ従来の表記に戻る。
				$price_label           = $this->format_price_with_tax_label(
					Booking_Price::calculate_total(
						array(
							'price_unit'        => $price_unit,
							'base_price'        => $base_price,
							'extra_guest_tiers' => $extra_guest_tiers,
							'nomination_fee'    => $nomination_fee,
						)
					)
				);
				$price_breakdown_lines = $this->build_extra_guest_breakdown_lines( $base_price, $extra_guest_tiers, $nomination_fee, Service_Menu_Post_Type::get_included_guests( $menu_id ), $guests_labels['guests_unit_label'] );
			} elseif ( ! empty( $guest_tiers ) && ! Booking_Price::is_per_booking( $price_unit ) ) {
				$price_label = $this->format_price_with_tax_label( max( 0, Price_Tiers::total_price( $guest_tiers ) + $nomination_fee ) );
			} else {
				$price_label = $this->get_menu_price_label( $base_price, $nomination_fee, $guests, $price_unit );
			}
		}

		return array(
			'booking_id'              => 0,
			'menu_title'              => '' !== $menu_title ? $menu_title : __( 'Not set', 'vk-booking-manager' ),
			'staff_title'             => '' !== $staff_title ? $staff_title : __( 'TBD', 'vk-booking-manager' ),
			'reservation_datetime'    => $datetime,
			'estimated_check_in_time' => $nights > 0 ? Service_Menu_Post_Type::sanitize_time_value( $lodging['estimated_check_in_time'] ?? '' ) : '',
			'attendee_name'           => \VKBookingManager\Common\Attendee_Name::sanitize( $attendee_name ),
			'attendee_name_mode'      => \VKBookingManager\Common\Attendee_Name::get_mode( $settings ),
			'attendee_name_label'     => \VKBookingManager\Common\Attendee_Name::get_label( $settings ),
			'duration_label'          => $duration,
			'guests'                  => $guests,
			'guests_labels'           => $guests_labels,
			// #1126: 複数人予約を受け付けるメニューは、1 名でも人数の行を出す。
			'multi_guest_enabled'     => $this->is_multi_guest_booking_accepted( $menu_id ),
			'guest_tiers'             => $price_hidden ? array() : $guest_tiers,
			'guest_composition'       => ! $price_hidden && Booking_Price::is_per_booking( Service_Menu_Post_Type::get_price_unit( $menu_id ) ) ? Booking_Price_Display::format_guest_composition( $guests, $guest_tiers, $guests_labels['guests_unit_label'] ) : '',
			'price_label'             => $price_label,
			'price_hidden'            => $price_hidden,
			'price_breakdown_lines'   => $price_breakdown_lines,
			'provider_email'          => sanitize_email( (string) ( $settings['provider_email'] ?? '' ) ),
			'provider_name'           => isset( $settings['provider_name'] ) && '' !== $settings['provider_name'] ? $settings['provider_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'provider_phone'          => $settings['provider_phone'] ?? '',
			'provider_address'        => $settings['provider_address'] ?? '',
			'provider_site'           => isset( $settings['provider_website_url'] ) && '' !== $settings['provider_website_url'] ? $settings['provider_website_url'] : home_url(),
			'resource_label_singular' => vkbm_get_resource_label_singular(),
			'duration_label_heading'  => $duration_heading,
			'staff_enabled'           => array() !== $lodging || $nomination_enabled,
			'site_name'               => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'resource_tag_labels'     => array(),
		);
	}

	/**
	 * Triggered when a pending booking is created.
	 *
	 * @param int $booking_id Booking post ID.
	 */
	public function handle_pending_creation( int $booking_id ): void {
		$this->dispatch_notification( self::TYPE_PENDING_CUSTOMER, $booking_id, 1 );
		$this->dispatch_notification( self::TYPE_PENDING_PROVIDER, $booking_id, 1 );
	}

	/**
	 * Triggered when a confirmed booking is created.
	 *
	 * @param int $booking_id Booking post ID.
	 */
	public function handle_confirmed_creation( int $booking_id ): void {
		$this->dispatch_notification( self::TYPE_CONFIRMED_CUSTOMER, $booking_id, 1 );
		$this->dispatch_notification( self::TYPE_CONFIRMED_PROVIDER, $booking_id, 1 );
	}

	/**
	 * Triggered when a customer cancels a booking.
	 * 予約がキャンセルされた際に通知を送信します。
	 *
	 * @param int $booking_id Booking post ID.
	 */
	public function handle_customer_cancellation( int $booking_id ): void {
		$this->dispatch_notification( self::TYPE_CANCELLED_CUSTOMER, $booking_id, 1 );
		$this->dispatch_notification( self::TYPE_CANCELLED_PROVIDER, $booking_id, 1 );
	}

	/**
	 * Triggered when a booking changes status.
	 *
	 * @param int    $booking_id   Booking post ID.
	 * @param string $old_status   Previous status.
	 * @param string $new_status   Updated status.
	 */
	public function handle_status_transition( int $booking_id, string $old_status, string $new_status ): void {
		if ( in_array( $new_status, array( 'confirmed', 'cancelled' ), true ) ) {
			delete_post_meta( $booking_id, '_vkbm_guest_review_warnings' );
		}
		if ( 'confirmed' === $new_status && 'confirmed' !== $old_status ) {
			$this->dispatch_notification( self::TYPE_CONFIRMED_CUSTOMER, $booking_id, 1 );
		}
	}

	/**
	 * Cron callback for retries.
	 *
	 * @param string $type        Notification type.
	 * @param int    $booking_id  Booking ID.
	 * @param int    $attempt     Attempt counter.
	 */
	public function handle_retry( string $type, int $booking_id, int $attempt ): void {
		$this->dispatch_notification( $type, $booking_id, $attempt );
	}

	/**
	 * Cron callback for reservation reminders.
	 */
	public function handle_reminders(): void {
		$reminder_hours = $this->get_reminder_hours();
		if ( array() === $reminder_hours ) {
			return;
		}

		$max_hours = max( $reminder_hours );
		// 実際の UTC のタイムスタンプ。parse_datetime_to_timestamp() の戻り値と同じ基準で比較する（サイトのタイムゾーンの分だけずらさない）。
		$now        = time();
		$window_end = $now + ( $max_hours * HOUR_IN_SECONDS ) + self::REMINDER_WINDOW;
		$start_min  = wp_date( 'Y-m-d H:i:s', $now );
		$start_max  = wp_date( 'Y-m-d H:i:s', $window_end );

		$query = new \WP_Query(
			array(
				'post_type'      => Booking_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'meta_query'     => array(
					array(
						'key'     => self::META_STATUS,
						'value'   => 'confirmed',
						'compare' => '=',
					),
					array(
						'key'     => self::META_DATE_START,
						'value'   => array( $start_min, $start_max ),
						'compare' => 'BETWEEN',
						'type'    => 'DATETIME',
					),
				),
			)
		);

		if ( ! $query->have_posts() ) {
			return;
		}

		foreach ( $query->posts as $booking_id ) {
			$start = (string) get_post_meta( (int) $booking_id, self::META_DATE_START, true );
			if ( '' === $start ) {
				continue;
			}

			$start_ts = $this->parse_datetime_to_timestamp( $start );
			if ( ! $start_ts ) {
				continue;
			}

			$sent = $this->get_sent_reminders( (int) $booking_id );

			foreach ( $reminder_hours as $hours_before ) {
				$target = $start_ts - ( $hours_before * HOUR_IN_SECONDS );
				if ( $now < $target ) {
					continue;
				}

				if ( ( $now - $target ) > self::REMINDER_WINDOW ) {
					continue;
				}

				if ( $this->has_sent_reminder( $sent, $hours_before, $start ) ) {
					continue;
				}

				if ( $this->send_customer_reminder( (int) $booking_id, $hours_before ) ) {
					$sent[] = array(
						'hours'   => $hours_before,
						'start'   => $start,
						'sent_at' => wp_date( 'c', $now ),
					);
					update_post_meta( (int) $booking_id, self::META_REMINDER_SENT, $sent );
				}
			}
		}
	}

	/**
	 * Ensure reminder cron schedule exists if enabled.
	 */
	public function ensure_reminder_schedule(): void {
		$reminder_hours = $this->get_reminder_hours();
		$next_scheduled = wp_next_scheduled( self::REMINDER_ACTION );

		if ( array() === $reminder_hours ) {
			if ( $next_scheduled ) {
				wp_clear_scheduled_hook( self::REMINDER_ACTION );
			}
			return;
		}

		if ( ! $next_scheduled ) {
			wp_schedule_event( time() + 300, self::REMINDER_SCHEDULE, self::REMINDER_ACTION );
		}
	}

	/**
	 * Register custom cron schedules.
	 *
	 * @param array<string, array<string, mixed>> $schedules Existing schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_cron_schedules( array $schedules ): array {
		if ( ! isset( $schedules[ self::REMINDER_SCHEDULE ] ) ) {
			$schedules[ self::REMINDER_SCHEDULE ] = array(
				'interval' => 900,
				// init 前の翻訳呼び出しによる WordPress の注意を防ぐ。
				'display'  => did_action( 'init' ) ? __( 'Every 15 Minutes', 'vk-booking-manager' ) : 'Every 15 Minutes',
			);
		}

		return $schedules;
	}

	/**
	 * Dispatch a notification and schedule retries on failure.
	 *
	 * @param string $type       Notification type.
	 * @param int    $booking_id Booking ID.
	 * @param int    $attempt    Current attempt count.
	 */
	private function dispatch_notification( string $type, int $booking_id, int $attempt ): void {
		if ( $attempt > self::MAX_ATTEMPTS ) {
			// Notification abandoned after max attempts.
			return;
		}

		// 利用者宛ての組み立てと送信だけを予約時の言語で行う。
		if ( ! $this->is_provider_notification_type( $type ) ) {
			$this->with_booking_locale(
				$booking_id,
				function () use ( $type, $booking_id, $attempt ): void {
					$this->send_notification( $type, $booking_id, $attempt );
				}
			);
			return;
		}

		$this->send_notification( $type, $booking_id, $attempt );
	}

	/**
	 * 保存済みの有効な言語で通知を処理し、処理後は元の言語へ戻す。
	 *
	 * @param int      $booking_id 予約 ID。
	 * @param callable $callback  通知の組み立てと送信。
	 * @return mixed コールバックの結果。
	 */
	private function with_booking_locale( int $booking_id, callable $callback ) {
		return $this->with_locale( (string) get_post_meta( $booking_id, self::META_LOCALE, true ), $callback );
	}

	/**
	 * 有効な言語で処理し、処理後は元の言語へ戻す。
	 *
	 * @param string   $locale   切り替え先の言語。
	 * @param callable $callback 言語内で行う処理。
	 * @return mixed コールバックの結果。
	 */
	private function with_locale( string $locale, callable $callback ) {
		$locale = Multilingual_Labels::sanitize_locale( $locale );
		if ( '' === $locale || ! in_array( $locale, array_merge( array( 'en_US' ), get_available_languages() ), true ) || ! switch_to_locale( $locale ) ) {
			return $callback();
		}

		try {
			return $callback();
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * 通知の件名・本文を作り、宛先へ送る。
	 *
	 * @param string $type         通知種別。
	 * @param int    $booking_id   予約 ID。
	 * @param int    $attempt      送信回数。
	 * @return void
	 */
	private function send_notification( string $type, int $booking_id, int $attempt ): void {
		$payload = $this->build_booking_payload( $booking_id, ! $this->is_provider_notification_type( $type ) );
		if ( array() === $payload ) {
			return;
		}

		// キャンセルメールには、決済プラグインが返す返金の内容（無ければ null）を載せる。
		if ( in_array( $type, array( self::TYPE_CANCELLED_CUSTOMER, self::TYPE_CANCELLED_PROVIDER ), true ) ) {
			$payload['refund'] = Booking_Refund_Summary::get( $booking_id, Booking_Refund_Summary::CONTEXT_MAIL );
		}

		$payload = $this->attach_guest_cancel_info( $type, $booking_id, $payload );
		// 送れなかった場合に取り消すため、この送信で発行したトークンを保持する。
		$issued_token = (string) ( $payload['guest_cancel_token'] ?? '' );
		$message      = $this->build_message( $type, $payload );

		if ( '' === trim( $message['body'] ?? '' ) ) {
			Guest_Cancel_Controller::revoke_token( $booking_id, $issued_token );
			return;
		}

		// #510: 宛先は固定の payload 値ではなく、事業者向け通知の管理者メールへの
		// フォールバックを含めて解決する。解決できない場合は「未送信」として記録して終了する
		// （予約の作成・確定・キャンセルのみ対象。リマインダーはこの経路を通らないため記録しない）。
		$recipient = $this->resolve_recipient( $type, $payload );

		if ( '' === $recipient['to'] ) {
			Guest_Cancel_Controller::revoke_token( $booking_id, $issued_token );
			$this->record_skipped_notification(
				$type,
				$booking_id,
				(string) $message['subject'],
				$recipient['skip_reason'],
				$attempt,
				self::MAX_ATTEMPTS,
				$recipient['action_url'],
				$recipient['action_label']
			);
			return;
		}

		$sent = $this->send_mail(
			$recipient['to'],
			(string) $message['subject'],
			(string) $message['body'],
			$type,
			$payload,
			$attempt,
			self::MAX_ATTEMPTS,
			$booking_id
		);

		if ( $sent ) {
			return;
		}

		// 送れなかったメールのリンクは、お客様に届いていない。残すと上限を使い切り、先に届いたリンクが使えなくなる。
		Guest_Cancel_Controller::revoke_token( $booking_id, $issued_token );

		if ( $attempt >= self::MAX_ATTEMPTS ) {
			// Notification failed after max attempts.
			return;
		}

		wp_schedule_single_event(
			time() + self::RETRY_DELAY,
			self::RETRY_ACTION,
			array(
				$type,
				$booking_id,
				$attempt + 1,
			)
		);
	}

	/**
	 * ゲスト予約のお客様向けメールに、キャンセルについての案内（リンクまたは電話での連絡）を足す。
	 *
	 * 対象は、ゲスト予約の確定・仮予約のお知らせメールとリマインドメールだけ（会員の予約・店舗向け・キャンセル通知は変えない）。
	 * キャンセルできる間はキャンセル用リンク、設定が「キャンセル不可」か締め切りを過ぎているときは電話での連絡の案内にする。
	 * 予約にはトークンのハッシュしか無いため、予約を作った直後のメールは、そのとき発行した生のトークンを使う
	 * （{@see Guest_Cancel_Controller::take_fresh_token()}。同じリクエストの間だけ覚えている）。
	 * それ以外（再送・リマインド・仮予約から確定への切り替え）は、送るたびに新しく発行する
	 * （前のメールのリンクも上限まで使える。{@see Guest_Cancel_Controller::issue_token()}）。
	 *
	 * @param string               $type       通知タイプ。
	 * @param int                  $booking_id 予約の投稿 ID。
	 * @param array<string, mixed> $payload    予約データ。
	 * @return array<string, mixed> 案内を足した予約データ（対象外ならそのまま）。
	 */
	private function attach_guest_cancel_info( string $type, int $booking_id, array $payload ): array {
		if ( ! in_array( $type, array( self::TYPE_PENDING_CUSTOMER, self::TYPE_CONFIRMED_CUSTOMER, self::TYPE_REMINDER_CUSTOMER ), true ) ) {
			return $payload;
		}

		if ( Booking_Source::VALUE_GUEST !== (string) get_post_meta( $booking_id, Booking_Source::META_KEY, true ) ) {
			return $payload;
		}

		$state = ( new Booking_Customer_Cancellation( $this->settings_repository ) )->get_state( $booking_id );

		if ( Booking_Customer_Cancellation::STATE_CAN_CANCEL === $state ) {
			$guest_cancel_token = Guest_Cancel_Controller::take_fresh_token( $booking_id );
			if ( '' === $guest_cancel_token ) {
				$guest_cancel_token = Guest_Cancel_Controller::issue_token( $booking_id );
			}
			$settings                      = $this->settings_repository->get_settings();
			$payload['guest_cancel_token'] = $guest_cancel_token;
			$payload['guest_cancel_url']   = Guest_Cancel_Controller::build_cancel_url( $booking_id, $guest_cancel_token, $settings );
			// 設定が「開始の何時間前まで」のときだけ、いつまでキャンセルできるかを添える。
			$payload['guest_cancel_hours'] = 'none' === (string) ( $settings['provider_booking_cancel_mode'] ?? 'hours' ) ? 0 : max( 0, (int) ( $settings['provider_booking_cancel_deadline_hours'] ?? 24 ) );
		} elseif ( Booking_Customer_Cancellation::STATE_CANCEL_DISABLED === $state || Booking_Customer_Cancellation::STATE_DEADLINE_PASSED === $state ) {
			// 理由の違い（設定で不可／期限を過ぎた）をメール本文に出し分けるため、状態の名前を持たせる。
			$payload['guest_cancel_unavailable'] = $state;
		}

		return $payload;
	}

	/**
	 * 通知タイプに応じた送信先メールアドレスを解決する。
	 *
	 * 事業者向け通知は provider_email が空・不正な場合、WordPress の管理者メールアドレス
	 * （admin_email）へフォールバックする。管理者メールアドレスも空・不正な場合のみ
	 * 「送信先なし」を返す。利用者向け通知は customer_email が空・不正な場合に
	 * フォールバック無しで「送信先なし」を返す。
	 *
	 * @param string               $type    通知タイプ。
	 * @param array<string, mixed> $payload 予約データ。
	 * @return array{to:string,skip_reason:string,action_url:string,action_label:string} 解決した送信先
	 *         （解決できない場合は空文字）、その場合の未送信理由、および案内リンク（無ければ空文字）。
	 */
	private function resolve_recipient( string $type, array $payload ): array {
		$no_action = array(
			'action_url'   => '',
			'action_label' => '',
		);

		if ( $this->is_provider_notification_type( $type ) ) {
			$provider_email = sanitize_email( (string) ( $payload['provider_email'] ?? '' ) );
			if ( is_email( $provider_email ) ) {
				return array_merge(
					array(
						'to'          => $provider_email,
						'skip_reason' => '',
					),
					$no_action
				);
			}

			$admin_email = sanitize_email( (string) get_option( 'admin_email' ) );
			if ( is_email( $admin_email ) ) {
				return array_merge(
					array(
						'to'          => $admin_email,
						'skip_reason' => '',
					),
					$no_action
				);
			}

			return $this->get_missing_provider_email_recipient_result();
		}

		$customer_email = sanitize_email( (string) ( $payload['customer_email'] ?? '' ) );
		if ( is_email( $customer_email ) ) {
			return array_merge(
				array(
					'to'          => $customer_email,
					'skip_reason' => '',
				),
				$no_action
			);
		}

		return array_merge(
			array(
				'to'          => '',
				'skip_reason' => __( 'This booking has no customer email address, so the email was not sent.', 'vk-booking-manager' ),
			),
			$no_action
		);
	}

	/**
	 * 事業者向け通知の送信先（代表メールアドレス・管理者メールアドレスとも）が無いときの
	 * 未送信理由・案内リンクをまとめて組み立てる。
	 *
	 * 植草（UX）レビュー対応（#510）: リンク文言はリンク単体で行き先が分かる表現にし、
	 * URL を本文へ埋め込まず別要素として渡す。理由文言も「設定されていない」ではなく
	 * 「どちらも有効なメールアドレスではない」（形式不正のケースも含む）に修正。
	 *
	 * @return array{to:string,skip_reason:string,action_url:string,action_label:string}
	 */
	private function get_missing_provider_email_recipient_result(): array {
		return array(
			'to'           => '',
			'skip_reason'  => __( 'Not sent because neither the representative email address nor the WordPress administration email address is a valid email address.', 'vk-booking-manager' ),
			'action_url'   => admin_url( 'admin.php?page=vkbm-provider-settings&tab=email#vkbm-provider-email' ),
			'action_label' => __( 'Set the representative email address', 'vk-booking-manager' ),
		);
	}

	/**
	 * 送信先が解決できず送らなかった通知を、未送信としてメールログへ記録する。
	 *
	 * CodeRabbit 指摘対応（#510・#511）: attempt / max_attempts を常に 0 で保存すると、
	 * 1回目の送信が失敗して再送した際に宛先が無効になっていた場合、何回目の送信だったかが
	 * 失われる。呼び出し元（dispatch_notification）が持つ今回の attempt をそのまま渡す。
	 *
	 * @param string $type         通知タイプ。
	 * @param int    $booking_id   予約ID。
	 * @param string $subject      件名（送るはずだった文字列）。
	 * @param string $reason       未送信の理由。
	 * @param int    $attempt      今回が何回目の送信か。
	 * @param int    $max_attempts 最大送信回数。
	 * @param string $action_url   案内リンクの URL（無ければ空文字）。
	 * @param string $action_label 案内リンクの文言（無ければ空文字）。
	 */
	private function record_skipped_notification( string $type, int $booking_id, string $subject, string $reason, int $attempt = 0, int $max_attempts = 0, string $action_url = '', string $action_label = '' ): void {
		$settings = $this->settings_repository->get_settings();
		if ( empty( $settings['email_log_enabled'] ) ) {
			return;
		}

		$this->email_log_repository->add_log(
			'',
			$subject,
			Email_Log_Repository::STATUS_SKIPPED,
			$reason,
			$type,
			$attempt,
			$max_attempts,
			$booking_id,
			$action_url,
			$action_label
		);
	}

	/**
	 * Return reminder hours configured in settings.
	 *
	 * @return array<int, int>
	 */
	private function get_reminder_hours(): array {
		$settings = $this->settings_repository->get_settings();
		$raw      = $settings['booking_reminder_hours'] ?? array();

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$hours = array();
		foreach ( $raw as $value ) {
			$normalized = absint( $value );
			if ( $normalized <= 0 ) {
				continue;
			}
			$hours[] = $normalized;
		}

		$hours = array_values( array_unique( $hours ) );
		sort( $hours );

		return $hours;
	}

	/**
	 * Parse booking datetime string into a timestamp.
	 *
	 * @param string $value Datetime string in Y-m-d H:i:s.
	 * @return int|null
	 */
	private function parse_datetime_to_timestamp( string $value ): ?int {
		if ( '' === $value ) {
			return null;
		}

		$timezone = wp_timezone();
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, $timezone );

		if ( $datetime ) {
			return $datetime->getTimestamp();
		}

		$timestamp = strtotime( $value );
		return false !== $timestamp ? (int) $timestamp : null;
	}

	/**
	 * Get reminder send history for a booking.
	 *
	 * @param int $booking_id Booking ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_sent_reminders( int $booking_id ): array {
		$sent = get_post_meta( $booking_id, self::META_REMINDER_SENT, true );
		if ( ! is_array( $sent ) ) {
			return array();
		}

		return array_values( $sent );
	}

	/**
	 * Check if a reminder was already sent for the given offset.
	 *
	 * @param array<int, array<string, mixed>> $sent Sent reminder list.
	 * @param int                              $hours Hours before the booking.
	 * @param string                           $start Booking start datetime.
	 * @return bool
	 */
	private function has_sent_reminder( array $sent, int $hours, string $start ): bool {
		foreach ( $sent as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$entry_hours = isset( $entry['hours'] ) ? (int) $entry['hours'] : 0;
			$entry_start = isset( $entry['start'] ) ? (string) $entry['start'] : '';

			if ( $entry_hours === $hours && $entry_start === $start ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Send a reminder email to the booking customer.
	 *
	 * @param int $booking_id Booking ID.
	 * @param int $hours_before Hours before reservation.
	 * @return bool
	 */
	private function send_customer_reminder( int $booking_id, int $hours_before ): bool {
		return $this->with_booking_locale(
			$booking_id,
			function () use ( $booking_id, $hours_before ): bool {
				return $this->send_customer_reminder_in_locale( $booking_id, $hours_before );
			}
		);
	}

	/**
	 * 予約時の言語でリマインダーを組み立てて送る。
	 *
	 * @param int $booking_id 予約 ID。
	 * @param int $hours_before 開始前の時間。
	 * @return bool 送信結果。
	 */
	private function send_customer_reminder_in_locale( int $booking_id, int $hours_before ): bool {
		$payload = $this->build_booking_payload( $booking_id, true );
		if ( array() === $payload ) {
			return false;
		}

		$to = $payload['customer_email'];
		if ( '' === trim( (string) $to ) || ! is_email( $to ) ) {
			return false;
		}

		// リマインド時点では生のトークンを持っていない（予約にはハッシュしか無い）ため、送信のたびに新しく発行する。
		$payload = $this->attach_guest_cancel_info( self::TYPE_REMINDER_CUSTOMER, $booking_id, $payload );

		$subject = sprintf(
			/* translators: %1$s: Provider name, %2$d: Hours before reservation. */
			__( '[%1$s] Reservation reminder (%2$d hours before)', 'vk-booking-manager' ),
			$payload['provider_name'],
			$hours_before
		);
		$lead = sprintf(
			/* translators: %d: Hours before reservation. */
			__( 'This is a reminder for your reservation in %d hours.', 'vk-booking-manager' ),
			$hours_before
		);

		$body = $this->render_customer_body( $payload, $lead, self::TYPE_REMINDER_CUSTOMER );

		// リマインダーは再送（attempt）の概念を持たないため 0 を渡す（#510）。
		$sent = $this->send_mail(
			(string) $to,
			(string) $subject,
			(string) $body,
			self::TYPE_REMINDER_CUSTOMER,
			$payload,
			0,
			0,
			$booking_id
		);

		// 送れなかったメールのために発行したトークンは残さない（次の送信窓で、新しく発行し直す）。
		if ( ! $sent ) {
			Guest_Cancel_Controller::revoke_token( $booking_id, (string) ( $payload['guest_cancel_token'] ?? '' ) );
		}

		return $sent;
	}

	/**
	 * 通知タイプに応じた送信者情報を適用してメールを送信し、メールログが有効なときは結果を記録します。
	 *
	 * @param string               $to           送信先メールアドレス。
	 * @param string               $subject      件名。
	 * @param string               $body         本文。
	 * @param string               $type         通知タイプ。
	 * @param array<string, mixed> $payload      通知本文・送信先の生成に使う予約データ。
	 * @param int                  $attempt      今回が何回目の送信か（再送の概念が無い通知は 0）。
	 * @param int                  $max_attempts 最大送信回数（再送の概念が無い通知は 0）。
	 * @param int                  $booking_id   紐づく予約ID（0 は未紐づけ）。
	 * @return bool
	 */
	private function send_mail( string $to, string $subject, string $body, string $type, array $payload, int $attempt = 0, int $max_attempts = 0, int $booking_id = 0 ): bool {
		/**
		 * 送信直前の通知メール。確認メールのリンクを消すと申し込みを完了できない。
		 * payload には氏名・メールアドレス・電話番号などの個人情報と guest_cancel_token / guest_cancel_url が含まれる。
		 * 確認メールの本文には確認用トークン付き URL が含まれる。外部サービスへ送信したり、ログへ出力したりしない。
		 *
		 * @param array{subject:string,body:string} $mail 件名と本文。
		 * @param string $type 通知タイプ。
		 * @param int $booking_id 予約 ID。確認メールでは 0。
		 * @param array<string,mixed> $payload 予約または申し込み内容。
		 * @param string $locale 送信時の言語。
		 */
		$filtered_mail = apply_filters(
			'vkbm_notification_mail',
			array(
				'subject' => $subject,
				'body'    => $body,
			),
			$type,
			$booking_id,
			$payload,
			get_locale()
		);
		if ( is_array( $filtered_mail ) ) {
			if ( isset( $filtered_mail['subject'] ) && is_string( $filtered_mail['subject'] ) && '' !== trim( $filtered_mail['subject'] ) ) {
				$subject = str_replace( array( "\r", "\n" ), ' ', $filtered_mail['subject'] );
			}
			if ( isset( $filtered_mail['body'] ) && is_string( $filtered_mail['body'] ) && '' !== trim( $filtered_mail['body'] ) ) {
				$body = $filtered_mail['body'];
			}
		}
		$mail_header = $this->get_mail_header( $type, $payload );
		$from_name   = $this->sanitize_mail_header_name( (string) $mail_header['name'] );
		$headers     = $this->build_headers( (string) $mail_header['reply_to'] );

		// WordPress 標準の from / from_name フィルターで送信者情報を設定する。
		$from_mail_filter = static function ( $current_from ) use ( $mail_header ): string {
			$resolved_from = (string) $mail_header['mail'];
			return '' !== $resolved_from ? $resolved_from : (string) $current_from;
		};
		$from_name_filter = static function () use ( $from_name ) {
			return $from_name;
		};

		add_filter( 'wp_mail_from', $from_mail_filter );
		add_filter( 'wp_mail_from_name', $from_name_filter );

		try {
			// #510: wp_mail() の直前・直後だけ wp_mail_failed を購読し、今回の送信が
			// 失敗したかどうかを確かめてからエラー文を読む（連続送信での取り違え防止）。
			$result = Mail_Error_Capture::send(
				static function () use ( $to, $subject, $body, $headers ) {
					return wp_mail( $to, $subject, $body, $headers );
				}
			);
		} finally {
			remove_filter( 'wp_mail_from', $from_mail_filter );
			remove_filter( 'wp_mail_from_name', $from_name_filter );
		}

		$this->record_notification_log( $to, $subject, $type, $booking_id, $attempt, $max_attempts, $result['sent'], $result['error'] );

		return $result['sent'];
	}

	/**
	 * メールログが有効なときだけ、通知メールの送信結果を1件記録する。
	 *
	 * @param string $to           送信先メールアドレス。
	 * @param string $subject      件名（実際に送った文字列）。
	 * @param string $type         通知タイプ。
	 * @param int    $booking_id   紐づく予約ID。
	 * @param int    $attempt      今回が何回目の送信か。
	 * @param int    $max_attempts 最大送信回数。
	 * @param bool   $sent         送信に成功したか。
	 * @param string $error        失敗時のエラー文（成功時は空文字）。
	 */
	private function record_notification_log( string $to, string $subject, string $type, int $booking_id, int $attempt, int $max_attempts, bool $sent, string $error ): void {
		$settings = $this->settings_repository->get_settings();
		if ( empty( $settings['email_log_enabled'] ) ) {
			return;
		}

		// 再送の概念がある通知（$max_attempts > 0）に限り、失敗行の末尾に
		// 「自動で再送します。」／「これ以上再送しません。」を付け足す。
		if ( ! $sent && $attempt > 0 && $max_attempts > 0 ) {
			$error .= "\n" . ( $attempt < $max_attempts
				? __( 'It will be retried automatically.', 'vk-booking-manager' )
				: __( 'It will not be retried further.', 'vk-booking-manager' ) );
		}

		$this->email_log_repository->add_log(
			$to,
			$subject,
			$sent ? Email_Log_Repository::STATUS_SENT : Email_Log_Repository::STATUS_FAILED,
			$sent ? '' : $error,
			$type,
			$attempt,
			$max_attempts,
			$booking_id
		);
	}

	/**
	 * メールヘッダー用の表示名を安全な文字列に整形します。
	 *
	 * @param string $name 表示名。
	 * @return string
	 */
	private function sanitize_mail_header_name( string $name ): string {
		// 一般的なテキスト入力として正規化し、危険な文字列を除去する。
		$sanitized_name = sanitize_text_field( $name );

		// ヘッダーインジェクション対策として CR/LF を除去する。
		$sanitized_name = str_replace( array( "\r", "\n" ), '', $sanitized_name );

		return trim( $sanitized_name );
	}

	/**
	 * 送信ヘッダー文字列を組み立てます。
	 *
	 * @param string $reply_to Reply-To に設定するメールアドレス。
	 * @return array<int,string>
	 */
	private function build_headers( string $reply_to ): array {
		$headers = array(
			'Content-Type: text/plain; charset=UTF-8',
		);

		// 施設向け通知など Reply-To が必要なケースのみ付与する。
		if ( '' !== $reply_to ) {
			$headers[] = sprintf( 'Reply-To: %s', $reply_to );
		}

		return $headers;
	}

	/**
	 * 通知タイプに応じた送信者情報を返します。
	 *
	 * @param string               $type    通知タイプ。
	 * @param array<string, mixed> $payload 通知本文・送信先の生成に使う予約データ。
	 * @return array{name:string,mail:string,reply_to:string}
	 */
	private function get_mail_header( string $type, array $payload ): array {
		$from_mail = Mail_From::resolve();

		$provider_name = trim( (string) ( $payload['provider_name'] ?? '' ) );
		$site_name     = trim( (string) ( $payload['site_name'] ?? '' ) );
		$default_name  = '' !== $provider_name ? $provider_name : $site_name;

		$header = array(
			'name'     => $default_name,
			'mail'     => $from_mail,
			'reply_to' => '',
		);

		if ( ! $this->is_provider_notification_type( $type ) ) {
			// ユーザー向け通知は店舗メールアドレスを Reply-To に設定する。
			$provider_mail = sanitize_email( (string) ( $payload['provider_email'] ?? '' ) );
			if ( is_email( $provider_mail ) ) {
				$header['reply_to'] = $provider_mail;
			}
			return $header;
		}

		// 施設向け通知は予約投稿者名を優先して From 名に利用する。
		$author_name = trim( (string) ( $payload['booking_author_name'] ?? '' ) );
		if ( '' !== $author_name ) {
			$header['name'] = $author_name;
		}

		// 施設側が返信しやすいように Reply-To に予約者メールを設定する。
		$customer_mail = sanitize_email( (string) ( $payload['customer_email'] ?? '' ) );
		if ( is_email( $customer_mail ) ) {
			$header['reply_to'] = $customer_mail;
		}

		return $header;
	}

	/**
	 * 通知タイプが施設向け通知かどうかを判定します。
	 *
	 * @param string $type 通知タイプ。
	 * @return bool
	 */
	private function is_provider_notification_type( string $type ): bool {
		return in_array(
			$type,
			array(
				self::TYPE_PENDING_PROVIDER,
				self::TYPE_CONFIRMED_PROVIDER,
				self::TYPE_CANCELLED_PROVIDER,
			),
			true
		);
	}

	/**
	 * Build booking data used within notifications.
	 *
	 * @param int  $booking_id Booking ID.
	 * @param bool $localized  言語別の表示名を使うか。
	 * @return array<string,mixed>
	 */
	private function build_booking_payload( int $booking_id, bool $localized = false ): array {
		$booking = get_post( $booking_id );

		if ( ! $booking instanceof WP_Post || Booking_Post_Type::POST_TYPE !== $booking->post_type ) {
			return array();
		}

		$settings           = $this->settings_repository->get_settings();
		$menu_id            = (int) get_post_meta( $booking_id, '_vkbm_booking_service_id', true );
		$staff_id           = (int) get_post_meta( $booking_id, '_vkbm_booking_resource_id', true );
		$is_staff_preferred = '1' === (string) get_post_meta( $booking_id, '_vkbm_booking_is_staff_preferred', true );
		$start              = (string) get_post_meta( $booking_id, '_vkbm_booking_service_start', true );
		$end                = (string) get_post_meta( $booking_id, '_vkbm_booking_service_end', true );
		$customer_name      = (string) get_post_meta( $booking_id, '_vkbm_booking_customer_name', true );
		$customer_email     = sanitize_email( (string) get_post_meta( $booking_id, '_vkbm_booking_customer_email', true ) );
		$customer_tel       = (string) get_post_meta( $booking_id, '_vkbm_booking_customer_tel', true );
		$memo               = wp_strip_all_tags( (string) get_post_meta( $booking_id, '_vkbm_booking_note', true ) );
		$status             = (string) get_post_meta( $booking_id, '_vkbm_booking_status', true );
		$nomination_fee     = (int) get_post_meta( $booking_id, '_vkbm_booking_nomination_fee', true );
		// #391: サイト全体の判定からメニュー単位の判定へ置き換え。既存メニュー（新メタ未設定＝指名を使う）は
		// サイト全体の設定と等価な結果になるため、この置き換えで既存メニューの挙動は変わらない。
		if ( ! Staff_Editor::is_nomination_enabled_for_menu( $menu_id ) ) {
			$nomination_fee = 0;
		}
		$has_price_snapshot = metadata_exists( 'post', $booking_id, '_vkbm_booking_service_base_price' );
		$base_price         = $has_price_snapshot
			? (int) get_post_meta( $booking_id, '_vkbm_booking_service_base_price', true )
			: (int) get_post_meta( $menu_id, '_vkbm_base_price', true );
		$base_price         = max( 0, $base_price );
		// 予約人数（複数人予約）。未設定の既存予約は1名として扱う。
		$guests        = $this->get_booking_guests( $booking_id );
		$guests_labels = Service_Menu_Post_Type::resolve_booking_guests_labels( $booking_id );
		// 料金区分の人数内訳スナップショット。未設定の既存予約は空配列（従来表示）。
		$guest_tiers  = Price_Tiers::normalize_guest_tiers( get_post_meta( $booking_id, self::META_GUEST_TIERS, true ) );
		$price_hidden = Booking_Price::is_booking_price_hidden( $booking_id );

		$menu_title  = $menu_id > 0 ? Service_Menu_Texts::get_title( $menu_id ) : '';
		$staff_title = '';
		// #391: サイト全体の判定からメニュー単位の判定へ置き換え。
		$nomination_enabled = Staff_Editor::is_nomination_enabled_for_menu( $menu_id );
		// #827: 泊の予約は指名フラグを保存しない（常に指名なし）ため、指名の有無やメニュー単位の指名設定では判定せず、
		// 保存済みの客室をそのまま出す。客室が削除されて名前が取れない場合は「おまかせ」ではなく「未定」にする。
		// 泊の予約かの判定と泊数の表示で同じ値を使うよう、泊数はここで1回だけ取得する。
		$nights          = Lodging_Booking::get_booking_nights( $booking_id );
		$is_stay_booking = $nights > 0;
		if ( $is_stay_booking ) {
			if ( $staff_id > 0 ) {
				$staff_title = vkbm_get_resource_display_name( $staff_id, $localized );
			}
		} else {
			// 時間枠の予約：指名ありならスタッフ名、指名なしなら指名なしラベル。
			if ( $nomination_enabled && $is_staff_preferred && $staff_id > 0 ) {
				$staff_title = vkbm_get_resource_display_name( $staff_id, $localized );
			}
			if ( $nomination_enabled && '' === $staff_title ) {
				$staff_title = vkbm_get_no_nomination_label();
			}
		}
		// 泊の予約（予約に泊数が保存されている）は、日時の行をチェックイン／チェックアウトにし、
		// 所要時間の行を泊数に置き換える。判定は予約側の保存データで行い、メニューやサイトの現在の設定は見ない。
		if ( $is_stay_booking ) {
			$duration = Lodging_Booking::format_nights_label( $nights );
		} else {
			$duration = $this->get_menu_duration( $menu_id );
		}
		// 予約時点の料金の単位（1ツアーあたりの予約だけ保存されている）。
		$price_unit = Booking_Price::normalize_unit( get_post_meta( $booking_id, Booking_Price::META_BOOKING_PRICE_UNIT, true ) );
		// 料金区分がある予約・泊の予約・1ツアーあたりの予約は、確定保存済みの基本料金合計をそのまま表示する
		// （基本料金 × 人数で計算し直すと、人数を掛けない1ツアーあたりの予約で人数倍の金額が載る）。
		// それ以外は従来どおり 基本料金 × 人数（＋指名料）で表示する。
		if ( ( ! empty( $guest_tiers ) || $nights > 0 || Booking_Price::is_per_booking( $price_unit ) ) && metadata_exists( 'post', $booking_id, '_vkbm_booking_base_total_price' ) ) {
			$base_total  = max( 0, (int) get_post_meta( $booking_id, '_vkbm_booking_base_total_price', true ) );
			$price_label = $this->format_price_with_tax_label( $base_total );
		} else {
			$price_label = $this->get_menu_price_label( $base_price, $nomination_fee, $guests, $price_unit );
		}
		// 1ツアーあたりで規定人数を超えた分の追加料金がある予約は、ツアー料金と追加料金を分けた内訳も添える（#1003）。
		$extra_guests          = Booking_Price::normalize_extra_guests( get_post_meta( $booking_id, Booking_Price::META_BOOKING_EXTRA_GUESTS, true ) );
		$price_breakdown_lines = array() !== $extra_guests ? $this->build_extra_guest_breakdown_lines( $base_price, $extra_guests['tiers'], $nomination_fee, $extra_guests['included_guests'], $guests_labels['guests_unit_label'] ) : array();
		// 無料版では保存値ではなく既定値を返す共通関数を通す。
		$resource_label_singular = $localized ? vkbm_get_resource_label_singular() : vkbm_get_base_resource_label_singular();
		// Use the shared helper to get the duration label with fallback.
		// 共通ヘルパーを使用して所要時間ラベルを取得する（フォールバック付き）。
		$duration_label_heading = vkbm_get_duration_label();
		if ( $nights > 0 ) {
			$duration_label_heading = __( 'Number of nights', 'vk-booking-manager' );
		}

		$booking_author_name = $this->resolve_booking_author_name( $booking );

		if ( '' === trim( $customer_name ) ) {
			$customer_name = $booking_author_name;
		}

		$edit_url = get_edit_post_link( $booking_id, '', true );
		if ( ! $edit_url ) {
			$edit_url = admin_url( sprintf( 'post.php?post=%d&action=edit', $booking_id ) );
		}

		// #431: 予約時に指定したリソースタグ（希望タグ）。店舗向け通知メールにのみ記載する。
		// タグ名に「&」等が含まれる場合、REST 経由と同じく
		// HTMLエンティティエンコード済みの状態で保存されている可能性があるため、
		// サイト名（provider_name / site_name）と同じ扱いで wp_specialchars_decode() を通す。
		$resource_tag_ids    = get_post_meta( $booking_id, '_vkbm_booking_resource_tag_ids', true );
		$resource_tag_ids    = is_array( $resource_tag_ids ) ? array_map( 'intval', $resource_tag_ids ) : array();
		$resource_tag_labels = array_map(
			static function ( string $label ): string {
				return wp_specialchars_decode( $label, ENT_QUOTES );
			},
			Resource_Tag_Taxonomy::get_labels_for_tag_ids( $resource_tag_ids )
		);

		return array(
			'booking_id'                   => $booking_id,
			'unverified_guest'             => 'guest' === (string) get_post_meta( $booking_id, \VKBookingManager\Bookings\Booking_Source::META_KEY, true ) && ! get_post_meta( $booking_id, \VKBookingManager\Bookings\Booking_Source::META_GUEST_VERIFIED_AT, true ),
			'guest_review_warnings'        => get_post_meta( $booking_id, '_vkbm_guest_review_warnings', true ),
			'menu_title'                   => '' !== $menu_title ? $menu_title : __( 'Not set', 'vk-booking-manager' ),
			'staff_title'                  => '' !== $staff_title ? $staff_title : __( 'TBD', 'vk-booking-manager' ),
			'estimated_check_in_time'      => Lodging_Booking::get_booking_estimated_check_in_time( $booking_id ),
			'reservation_datetime'         => $nights > 0 ? $this->format_stay_datetime_range( $start, $end ) : $this->format_reservation_datetime_range( $start, $end ),
			'attendee_name'                => \VKBookingManager\Common\Attendee_Name::sanitize( get_post_meta( $booking_id, \VKBookingManager\Common\Attendee_Name::META_KEY, true ) ),
			'attendee_name_mode'           => \VKBookingManager\Attendees\Same_Time_Attendee_Policy::is_enabled( $settings ) ? 'optional' : \VKBookingManager\Common\Attendee_Name::get_mode( $settings ),
			'attendee_name_label'          => \VKBookingManager\Common\Attendee_Name::get_label( $settings ),
			'duration_label'               => $duration,
			'guests'                       => $guests,
			'guests_labels'                => $guests_labels,
			// #1126: 複数人予約を受け付けるメニューは、1 名でも人数の行を出す。
			'multi_guest_enabled'          => $this->is_multi_guest_booking_accepted( $menu_id ),
			'guest_tiers'                  => $price_hidden ? array() : $guest_tiers,
			'guest_composition'            => ! $price_hidden && Booking_Price::is_per_booking( $price_unit ) ? Booking_Price_Display::format_guest_composition( $guests, $guest_tiers, $guests_labels['guests_unit_label'] ) : '',
			'price_label'                  => $price_label,
			'price_hidden'                 => $price_hidden,
			'price_breakdown_lines'        => $price_breakdown_lines,
			'customer_name'                => '' !== $customer_name ? $customer_name : __( 'Customer', 'vk-booking-manager' ),
			'booking_author_name'          => $booking_author_name,
			'customer_email'               => $customer_email,
			'customer_tel'                 => $customer_tel,
			'memo'                         => '' !== $memo ? $memo : __( '(none)', 'vk-booking-manager' ),
			// 予約時の入力項目の回答（#1147）。回答した時点の項目名で出す。
			'custom_fields'                => \VKBookingManager\Common\Booking_Custom_Fields::get_booking_snapshot( $booking_id ),
			'status'                       => $status,
			'provider_email'               => sanitize_email( (string) ( $settings['provider_email'] ?? '' ) ),
			'provider_name'                => isset( $settings['provider_name'] ) && '' !== $settings['provider_name'] ? $settings['provider_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'provider_phone'               => $settings['provider_phone'] ?? '',
			'provider_address'             => $settings['provider_address'] ?? '',
			'provider_site'                => isset( $settings['provider_website_url'] ) && '' !== $settings['provider_website_url'] ? $settings['provider_website_url'] : home_url(),
			'provider_cancellation_policy' => isset( $settings['provider_cancellation_policy'] ) ? (string) $settings['provider_cancellation_policy'] : '',
			'resource_label_singular'      => $resource_label_singular,
			'duration_label_heading'       => $duration_label_heading,
			// #827: 泊の予約は、メニュー単位で指名を使わない設定でも客室の行を出す。
			'staff_enabled'                => $is_stay_booking || $nomination_enabled,
			'is_staff_preferred'           => $is_staff_preferred,
			'site_name'                    => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'edit_url'                     => $edit_url,
			// #431: 店舗向け通知メールにのみ記載する希望タグ（利用者向けメールには含めない）。
			'resource_tag_labels'          => $resource_tag_labels,
		);
	}

	/**
	 * Resolve customer name from booking author if no explicit name is stored.
	 *
	 * @param WP_Post $booking Booking post.
	 * @return string
	 */
	private function resolve_booking_author_name( WP_Post $booking ): string {
		$author_id = (int) $booking->post_author;
		if ( $author_id <= 0 ) {
			return '';
		}

		$user = get_user_by( 'id', $author_id );
		if ( ! $user instanceof WP_User ) {
			return '';
		}

		return VKBM_Helper::get_user_display_name( $user );
	}

	/**
	 * Build the outgoing message details.
	 *
	 * 送信先（to）は #510 で resolve_recipient() 側に一本化したため、ここでは
	 * 件名・本文のみを組み立てる。
	 *
	 * @param string               $type    Notification type.
	 * @param array<string, mixed> $payload Booking payload.
	 * @return array{subject:string,body:string}
	 */
	private function build_message( string $type, array $payload ): array {
		switch ( $type ) {
			case self::TYPE_PENDING_PROVIDER:
				return array(
					/* translators: %1$s: Provider name, %2$s: Booking status label. */
					'subject' => sprintf( __( '[ %1$s ][ %2$s ] A new reservation has been made.', 'vk-booking-manager' ), $payload['provider_name'], __( 'Pending', 'vk-booking-manager' ) ),
					'body'    => $this->render_provider_body( $payload, __( 'Pending', 'vk-booking-manager' ) ),
				);

			case self::TYPE_CONFIRMED_PROVIDER:
				return array(
					/* translators: %s: Provider name. */
					'subject' => sprintf( __( '[ %s ] Reservation confirmed', 'vk-booking-manager' ), $payload['provider_name'] ),
					'body'    => $this->render_provider_body( $payload, __( 'Confirmed', 'vk-booking-manager' ) ),
				);

			case self::TYPE_CONFIRMED_CUSTOMER:
				return array(
					/* translators: %s: Provider name. */
					'subject' => sprintf( __( '[ %s ] Your reservation has been confirmed', 'vk-booking-manager' ), $payload['provider_name'] ),
					'body'    => $this->render_customer_body( $payload, __( 'Your reservation has been confirmed.', 'vk-booking-manager' ), $type ),
				);

			case self::TYPE_CANCELLED_CUSTOMER:
				return array(
					/* translators: %s: Provider name. */
					'subject' => sprintf( __( '[ %s ] Your reservation has been canceled', 'vk-booking-manager' ), $payload['provider_name'] ),
					'body'    => $this->render_customer_body( $payload, __( 'Your reservation has been cancelled.', 'vk-booking-manager' ), $type ),
				);

			case self::TYPE_CANCELLED_PROVIDER:
				return array(
					/* translators: %s: Provider name. */
					'subject' => sprintf( __( '[ %s ] Reservation canceled', 'vk-booking-manager' ), $payload['provider_name'] ),
					'body'    => $this->render_provider_body( $payload, __( 'Cancelled', 'vk-booking-manager' ) ),
				);

			case self::TYPE_PENDING_CUSTOMER:
			default:
				return array(
					/* translators: %1$s: Provider name, %2$s: Booking status label. */
					'subject' => sprintf( __( '[ %1$s ][ %2$s ] Your reservation has been accepted.', 'vk-booking-manager' ), $payload['provider_name'], __( 'Pending', 'vk-booking-manager' ) ),
					'body'    => $this->render_customer_body( $payload, __( 'We have tentatively accepted your reservation.', 'vk-booking-manager' ), self::TYPE_PENDING_CUSTOMER ),
				);
		}
	}

	/**
	 * Build shared reservation information lines.
	 *
	 * @param array<string,mixed> $payload           Booking payload.
	 * @param string              $status_label      Status label.
	 * @param bool                $show_resource_tag #431: 希望タグ行（担当者名の行の直後）を含めるか。
	 *                                                店舗向け通知メールのみ true にする。
	 * @return array<int,string>
	 */
	private function get_reservation_information_lines( array $payload, string $status_label = '', bool $show_resource_tag = false ): array {
		$lines   = array();
		$lines[] = __( '--- Reservation information ---', 'vk-booking-manager' );
		$ticket  = \VKBookingManager\Tickets\Ticket_Booking::notification_label( (int) $payload['booking_id'] );
		if ( $ticket ) {
			$lines[] = $ticket;
		}
		// ゲスト予約の確認メールは、まだ予約が無いため予約番号の行を出さない。
		if ( (int) $payload['booking_id'] > 0 ) {
			/* translators: %d: Booking ID. */
			$lines[] = sprintf( __( 'Reservation number: #%d', 'vk-booking-manager' ), $payload['booking_id'] );
		}
		if ( '' !== $status_label ) {
			/* translators: %s: Booking status label. */
			$lines[] = sprintf( __( 'Status: %s', 'vk-booking-manager' ), $status_label );
		}
		// メニューの行は、送信する時点の「メニューの呼び方」を見出しにする（客室の行と同じ組み方）。
		$lines[] = vkbm_get_menu_label_text(
			/* translators: %s: Menu title. */
			sprintf( __( 'Menu: %s', 'vk-booking-manager' ), $payload['menu_title'] ),
			/* translators: 1: menu term set in the settings (e.g. Plan), 2: Menu title. */
			__( '%1$s: %2$s', 'vk-booking-manager' ),
			array( $payload['menu_title'] )
		);
		// 指名機能が有効な場合のみスタッフ行を出力する。
		if ( ! empty( $payload['staff_enabled'] ) ) {
			/* translators: 1: Resource label, 2: Staff name. */
			$lines[] = sprintf( __( '%1$s: %2$s', 'vk-booking-manager' ), $payload['resource_label_singular'], $payload['staff_title'] );
		}
		// #431: 予約時に指定したリソースタグ（希望タグ）を、
		// 担当者名の行の直後に表示する。$show_resource_tag は店舗向け通知メールのみ true にし、
		// 利用者向けメールには含めない（担当変更時にタグを見落として付け替えないようにするための
		// 情報のため、利用者側には不要）。
		if ( $show_resource_tag && ! empty( $payload['resource_tag_labels'] ) && is_array( $payload['resource_tag_labels'] ) ) {
			/* translators: %s: Comma-separated resource tag names requested by the customer. */
			$lines[] = sprintf( __( 'Requested tag: %s', 'vk-booking-manager' ), implode( ', ', $payload['resource_tag_labels'] ) );
		}
		/* translators: %s: Reservation datetime range. */
		$lines[] = sprintf( __( 'Reservation date and time: %s', 'vk-booking-manager' ), $payload['reservation_datetime'] );
		if ( ! empty( $payload['estimated_check_in_time'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: 宿泊者の到着予定時刻（HH:MM）。 */
				__( 'Estimated check-in time: %s', 'vk-booking-manager' ),
				$payload['estimated_check_in_time']
			);
		}
		if ( 'disabled' !== ( $payload['attendee_name_mode'] ?? 'disabled' ) && '' !== ( $payload['attendee_name'] ?? '' ) ) {
			$lines[] = sprintf(
				/* translators: 1: Attendee name field label, 2: Attendee name. */
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				(string) $payload['attendee_name_label'],
				(string) $payload['attendee_name']
			);
		}
		// 人数の行は、2 名以上の予約と、複数人予約を受け付けるメニューの予約（1 名でも）に出力する（#1126）。
		// 1 人ずつしか予約できないメニューの 1 名の予約には出さない。
		// 見出し・単位は予約時の保存値を優先し、保存値がなければ基本設定に従う。
		// 1ツアーあたりの予約は、人数の行に区分ごとの構成を添え、区分ごとの行は重ねて出さない（#1003）。
		$guest_composition   = isset( $payload['guest_composition'] ) ? (string) $payload['guest_composition'] : '';
		$guests_count        = isset( $payload['guests'] ) ? (int) $payload['guests'] : 0;
		$guests_labels       = $payload['guests_labels'] ?? array(
			'guests_count_label' => vkbm_get_guests_count_label(),
			'guests_unit_label'  => vkbm_get_guests_unit_label(),
		);
		$multi_guest_enabled = ! empty( $payload['multi_guest_enabled'] );
		if ( $guests_count > 1 || ( $multi_guest_enabled && 1 === $guests_count ) ) {
			$lines[] = sprintf(
				/* translators: 1: Quantity label heading, 2: Quantity value (with unit). */
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				$guests_labels['guests_count_label'],
				'' !== $guest_composition ? $guest_composition : vkbm_format_guests_count( $guests_count, $guests_labels['guests_unit_label'] )
			);
		}
		// 料金区分が定義されている予約は、区分ごとの人数内訳を出力する（0名の区分は省略する）。
		if ( '' === $guest_composition && ! empty( $payload['guest_tiers'] ) && is_array( $payload['guest_tiers'] ) ) {
			foreach ( $payload['guest_tiers'] as $tier ) {
				if ( ! is_array( $tier ) ) {
					continue;
				}
				$count = isset( $tier['count'] ) ? (int) $tier['count'] : 0;
				if ( $count < 1 ) {
					continue;
				}
				$lines[] = sprintf(
					/* translators: 1: Price category label, 2: Quantity value (with unit). */
					__( '%1$s: %2$s', 'vk-booking-manager' ),
					(string) ( $tier['label'] ?? '' ),
					vkbm_format_guests_count( $count, $guests_labels['guests_unit_label'] )
				);
			}
		}
		if ( $payload['duration_label'] ) {
			// Use the configurable duration label heading from provider settings.
			// 基本設定の所要時間ラベル見出しを使用する。
			$lines[] = sprintf(
				/* translators: 1: Duration label heading, 2: Duration value. */
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				$payload['duration_label_heading'],
				$payload['duration_label']
			);
		}
		if ( empty( $payload['price_hidden'] ) && $payload['price_label'] ) {
			/* translators: %s: Price label. */
			$lines[] = sprintf( __( 'Price: %s', 'vk-booking-manager' ), $payload['price_label'] );
		}
		// 1ツアーあたりで規定人数を超えた分の追加料金がある予約は、ツアー料金と追加料金の内訳を料金の下に出す。
		if ( empty( $payload['price_hidden'] ) && ! empty( $payload['price_breakdown_lines'] ) && is_array( $payload['price_breakdown_lines'] ) ) {
			foreach ( $payload['price_breakdown_lines'] as $breakdown_line ) {
				$lines[] = (string) $breakdown_line;
			}
		}

		return $lines;
	}

	/**
	 * お客様宛てのメール本文を組み立てる。
	 *
	 * @param array<string,mixed> $payload 予約内容。
	 * @param string              $lead    冒頭の文。
	 * @param string              $type    通知種別。
	 * @return string メール本文。
	 */
	private function render_customer_body( array $payload, string $lead, string $type = '' ): string {
		$lines               = array();
		$cancellation_policy = trim( Multilingual_Labels::resolve_text( 'provider_cancellation_policy', (string) ( $payload['provider_cancellation_policy'] ?? '' ) ) );

		// メールアドレスを確認していないゲスト予約は、店舗が確定するまで、申し込んだ人の自由入力
		// （お名前・ご利用になる方・ご要望・追加項目）を本文に載せず、呼びかけを「お客様」にする。
		// 宛先は本人のものと確かめていないため、他人のアドレス宛てに任意の文面を送る手段にさせない。
		// 予約内容（メニュー・日時・料金など）は載せる。確定（confirmed）のメールには載せる。
		$hide_free_input = ! empty( $payload['unverified_guest'] ) && 'confirmed' !== (string) ( $payload['status'] ?? '' );
		if ( $hide_free_input ) {
			$payload['attendee_name'] = '';
			$payload['memo']          = '';
			$payload['custom_fields'] = array();
		}

		if ( $hide_free_input ) {
			// 呼びかけは名前を入れない固定の文言にする（確認メールと同じ）。
			$lines[] = __( 'Dear customer,', 'vk-booking-manager' );
		} else {
			/* translators: %s: Customer name. */
			$lines[] = sprintf( __( 'Dear %s', 'vk-booking-manager' ), $payload['customer_name'] );
		}
		$lines[] = '';
		$lines[] = $lead;
		if ( 'pending' === (string) ( $payload['status'] ?? '' ) ) {
			$lines[] = __( 'This reservation is tentative. It will be confirmed after we review it.', 'vk-booking-manager' );
		}
		if ( ! empty( $payload['unverified_guest'] ) && 'pending' === (string) ( $payload['status'] ?? '' ) ) {
			$lines[] = __( 'Your reservation is not yet confirmed. We will email you again once it is confirmed.', 'vk-booking-manager' );
			// 入力内容を載せていないことと、確定時のメールに載ることを伝える（不審なメールと誤解されないため）。
			$lines[] = __( 'The name, requests and other details you entered when applying are not included in this email. They will appear in the email we send once your reservation is confirmed.', 'vk-booking-manager' );
			$lines[] = ! empty( $payload['guest_cancel_url'] )
				? __( 'If you do not recognize this email, please cancel from the link under About cancellation below.', 'vk-booking-manager' )
				: ( ! empty( $payload['provider_phone'] ) || ! empty( $payload['provider_address'] ) || ! empty( $payload['provider_site'] )
					? __( 'If you do not recognize this email, please contact us using the details at the end of this email.', 'vk-booking-manager' )
					: __( 'If you do not recognize this email, please contact us.', 'vk-booking-manager' ) );
		}
		$lines[]      = __( 'Please check the following information.', 'vk-booking-manager' );
		$lines[]      = '';
		$lines        = array_merge( $lines, $this->get_reservation_information_lines( $payload ) );
		$customer_tel = isset( $payload['customer_tel'] ) && '' !== $payload['customer_tel'] ? $payload['customer_tel'] : __( 'Not provided', 'vk-booking-manager' );
		/* translators: %s: Customer contact value. */
		$lines[] = sprintf( __( 'Contact: %s', 'vk-booking-manager' ), $customer_tel );
		$lines   = array_merge( $lines, \VKBookingManager\Common\Booking_Custom_Fields::build_email_lines( is_array( $payload['custom_fields'] ?? null ) ? $payload['custom_fields'] : array() ) );
		if ( ! $hide_free_input ) {
			$lines[] = __( 'Request contents/memo:', 'vk-booking-manager' );
			$lines[] = $payload['memo'];
		}
		// キャンセルメールだけ、予約情報の後ろ（案内・キャンセルポリシーの前）に返金の案内を入れる。
		if ( is_array( $payload['refund'] ?? null ) ) {
			$lines = array_merge( $lines, Booking_Refund_Summary::build_customer_mail_lines( $payload['refund'] ) );
		}
		$lines[]  = '';
		$guidance = Email_Guidance::texts_for( (array) ( get_option( 'vkbm_provider_settings', array() )[ Email_Guidance::KEY ] ?? array() ), $type, determine_locale() );
		if ( array() !== $guidance ) {
			$lines[] = __( '--- Guidance ---', 'vk-booking-manager' );
			$lines[] = implode( "\n\n", $guidance );
			$lines[] = '';
		}
		if ( '' !== $cancellation_policy ) {
			$lines[] = '';
			$lines[] = __( '--- Cancellation Policy ---', 'vk-booking-manager' );
			$lines[] = $cancellation_policy;
			$lines[] = '';
		}
		// ゲスト予約だけ、キャンセルの方法を案内する（会員の予約はマイページからキャンセルする）。
		if ( ! empty( $payload['guest_cancel_url'] ) ) {
			$lines[] = '';
			$lines[] = __( '--- About cancellation ---', 'vk-booking-manager' );
			$lines[] = __( 'You can cancel this reservation from the link below.', 'vk-booking-manager' );
			if ( (int) ( $payload['guest_cancel_hours'] ?? 0 ) > 0 ) {
				/* translators: %d: Hours before the reservation starts. */
				$lines[] = sprintf( __( 'You can cancel up to %d hours before your reservation starts.', 'vk-booking-manager' ), (int) $payload['guest_cancel_hours'] );
			}
			$lines[] = __( 'Opening the link does not cancel your reservation. Please press the cancel button on the page.', 'vk-booking-manager' );
			$lines[] = (string) $payload['guest_cancel_url'];
			$lines[] = __( 'This link is for you only. Please do not share it with others.', 'vk-booking-manager' );
			$lines[] = '';
		} elseif ( ! empty( $payload['guest_cancel_unavailable'] ) ) {
			$lines[]     = '';
			$lines[]     = __( '--- About cancellation ---', 'vk-booking-manager' );
			$is_deadline = Booking_Customer_Cancellation::STATE_DEADLINE_PASSED === $payload['guest_cancel_unavailable'];
			if ( $payload['provider_phone'] ) {
				$lines[] = $is_deadline
					? __( 'The deadline for cancellation requests has passed, so you cannot cancel this reservation on the web. Please call us.', 'vk-booking-manager' )
					: __( 'You cannot cancel this reservation on the web. Please call us.', 'vk-booking-manager' );
				/* translators: %s: Provider phone number. */
				$lines[] = sprintf( __( 'TEL: %s', 'vk-booking-manager' ), $payload['provider_phone'] );
			} else {
				$lines[] = $is_deadline
					? __( 'The deadline for cancellation requests has passed, so you cannot cancel this reservation on the web. Please contact us directly.', 'vk-booking-manager' )
					: __( 'You cannot cancel this reservation on the web. Please contact us directly.', 'vk-booking-manager' );
			}
			$lines[] = '';
		}
		$lines[] = '===========';
		$lines[] = $payload['provider_name'];
		if ( $payload['provider_phone'] ) {
			/* translators: %s: Provider phone number. */
			$lines[] = sprintf( __( 'TEL: %s', 'vk-booking-manager' ), $payload['provider_phone'] );
		}
		if ( $payload['provider_address'] ) {
			$lines[] = $payload['provider_address'];
		}
		if ( $payload['provider_site'] ) {
			$lines[] = $payload['provider_site'];
		}
		if ( empty( $payload['unverified_guest'] ) || 'pending' !== (string) ( $payload['status'] ?? '' ) ) {
			$lines[] = __( 'If you do not recognize this email, please discard it.', 'vk-booking-manager' );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Format message body for providers.
	 *
	 * @param array<string,mixed> $payload Booking payload.
	 * @param string              $status_label Status label.
	 * @return string
	 */
	private function render_provider_body( array $payload, string $status_label ): string {
		$lines               = array();
		$cancellation_policy = trim( (string) ( $payload['provider_cancellation_policy'] ?? '' ) );

		if ( __( 'Cancelled', 'vk-booking-manager' ) === $status_label ) {
			// Use a clearer lead for cancellation notifications.
			// キャンセル通知では自然な表現に置き換える.
			$lines[] = __( 'Your reservation has been cancelled.', 'vk-booking-manager' );
		} else {
			/* translators: %s: Booking status label. */
			$lines[] = sprintf( __( 'A new %s has been registered.', 'vk-booking-manager' ), $status_label );
		}
		$lines[] = '';
		// 管理画面へのリンクは、お客様が入力できる項目（お名前・追加項目・ご要望など）より前に置く。
		// 冒頭の一文の直後にあるものが本物のリンクだと分かるようにするため。
		if ( ! empty( $payload['edit_url'] ) ) {
			$lines[] = __( 'Manage this reservation', 'vk-booking-manager' );
			$lines[] = $payload['edit_url'];
			$lines[] = '';
		}
		// #431: 希望タグは店舗向け通知メールにのみ含める（$show_resource_tag = true）。
		// 表示位置（担当者名の行の直後）は get_reservation_information_lines() 側で制御する。
		$lines = array_merge( $lines, $this->get_reservation_information_lines( $payload, $status_label, true ) );
		// キャンセルメールだけ、予約情報の後ろに返金の内容を入れる。
		if ( is_array( $payload['refund'] ?? null ) ) {
			$lines = array_merge( $lines, Booking_Refund_Summary::build_provider_mail_lines( $payload['refund'] ) );
		}
		$lines[] = '';
		$lines[] = __( '--- Customer information ---', 'vk-booking-manager' );
		/* translators: %s: Customer name. */
		$lines[]        = sprintf( __( 'Name: %s', 'vk-booking-manager' ), $payload['customer_name'] );
		$customer_email = isset( $payload['customer_email'] ) && '' !== $payload['customer_email'] ? $payload['customer_email'] : __( 'Not provided', 'vk-booking-manager' );
		$customer_tel   = isset( $payload['customer_tel'] ) && '' !== $payload['customer_tel'] ? $payload['customer_tel'] : __( 'Not provided', 'vk-booking-manager' );
		/* translators: %s: Customer email address. */
		$lines[] = sprintf( __( 'Email: %s', 'vk-booking-manager' ), $customer_email );
		/* translators: %s: Customer phone number. */
		$lines[] = sprintf( __( 'Phone number: %s', 'vk-booking-manager' ), $customer_tel );
		$lines   = array_merge( $lines, \VKBookingManager\Common\Booking_Custom_Fields::build_email_lines( is_array( $payload['custom_fields'] ?? null ) ? $payload['custom_fields'] : array() ) );
		$lines[] = __( 'Note:', 'vk-booking-manager' );
		$lines[] = $payload['memo'];
		if ( 'pending' === (string) ( $payload['status'] ?? '' ) && ! empty( $payload['guest_review_warnings'] ) ) {
			$lines[] = __( 'Needs review: This request requires your attention. Check the details in the admin screen before confirming.', 'vk-booking-manager' );
		}
		if ( '' !== $cancellation_policy ) {
			$lines[] = '';
			$lines[] = __( '--- Cancellation Policy ---', 'vk-booking-manager' );
			$lines[] = $cancellation_policy;
		}
		return implode( "\n", $lines );
	}

	/**
	 * WordPress の日付・時刻設定を使って日時を整形します。
	 *
	 * @param string $value DB 保存形式の日時文字列.
	 * @return string
	 */
	private function format_datetime( string $value ): string {
		if ( '' === $value ) {
			return __( 'Not set', 'vk-booking-manager' );
		}

		$timezone = wp_timezone();
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, $timezone );

		if ( ! $datetime ) {
			return $value;
		}

		$date_format = (string) get_option( 'date_format' );
		$time_format = (string) get_option( 'time_format' );

		if ( '' === trim( $date_format ) ) {
			$date_format = 'Y-m-d';
		}
		if ( '' === trim( $time_format ) ) {
			$time_format = 'H:i';
		}

		return wp_date( $date_format . ' ' . $time_format, $datetime->getTimestamp(), $timezone );
	}

	/**
	 * WordPress の日付・時刻設定を使って、曜日付きの日時を整形します。
	 *
	 * @param string $value DB 保存形式の日時文字列.
	 * @return string
	 */
	private function format_datetime_with_weekday( string $value ): string {
		if ( '' === $value ) {
			return __( 'Not set', 'vk-booking-manager' );
		}

		$timezone = wp_timezone();
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, $timezone );

		if ( ! $datetime ) {
			return $value;
		}

		$date_format = (string) get_option( 'date_format' );
		$time_format = (string) get_option( 'time_format' );

		if ( '' === trim( $date_format ) ) {
			$date_format = 'Y-m-d';
		}
		if ( '' === trim( $time_format ) ) {
			$time_format = 'H:i';
		}

		$timestamp = $datetime->getTimestamp();
		$date_text = wp_date( $date_format, $timestamp, $timezone );
		$day_text  = $this->get_localized_weekday_abbrev( $timestamp, $timezone );
		$time_text = wp_date( $time_format, $timestamp, $timezone );

		/* translators: 1: Date text, 2: Day of week, 3: Time text. */
		return sprintf( __( '%1$s (%2$s) %3$s', 'vk-booking-manager' ), $date_text, $day_text, $time_text );
	}

	/**
	 * 指定タイムスタンプの曜日略称を、WordPress ロケール情報から取得します。
	 *
	 * @param int           $timestamp Unix timestamp.
	 * @param \DateTimeZone $timezone タイムゾーン.
	 * @return string
	 */
	private function get_localized_weekday_abbrev( int $timestamp, \DateTimeZone $timezone ): string {
		$locale         = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$weekday_number = (int) wp_date( 'w', $timestamp, $timezone );

		if ( 0 === strpos( (string) $locale, 'ja' ) ) {
			$ja_weekdays = array( '日', '月', '火', '水', '木', '金', '土' );
			if ( isset( $ja_weekdays[ $weekday_number ] ) ) {
				return $ja_weekdays[ $weekday_number ];
			}
		}

		global $wp_locale;

		if ( isset( $wp_locale ) && method_exists( $wp_locale, 'get_weekday' ) && method_exists( $wp_locale, 'get_weekday_abbrev' ) ) {
			$weekday_name = (string) $wp_locale->get_weekday( $weekday_number );

			if ( '' !== $weekday_name ) {
				return (string) $wp_locale->get_weekday_abbrev( $weekday_name );
			}
		}

		return wp_date( 'D', $timestamp, $timezone );
	}

	/**
	 * 泊の予約のチェックイン／チェックアウト日時を1行に整形します。
	 * 通知メールは運営者が書いた本文に差し込まれるため、改行せず「／」で区切ります。
	 *
	 * @param string $check_in  DB 保存形式のチェックイン日時文字列.
	 * @param string $check_out DB 保存形式のチェックアウト日時文字列.
	 * @return string
	 */
	private function format_stay_datetime_range( string $check_in, string $check_out ): string {
		if ( '' === $check_in || '' === $check_out ) {
			return __( 'Not set', 'vk-booking-manager' );
		}

		return sprintf(
			/* translators: 1: Check-in date and time, 2: Check-out date and time. */
			__( 'Check-in %1$s / Check-out %2$s', 'vk-booking-manager' ),
			$this->format_datetime_with_weekday( $check_in ),
			$this->format_datetime_with_weekday( $check_out )
		);
	}

	/**
	 * 予約の日時範囲を整形します。
	 * 同日の予約は終了時刻のみを表示し、日付をまたぐ予約は終了日時をフル表示します。
	 *
	 * @param string $start DB 保存形式の開始日時文字列.
	 * @param string $end   DB 保存形式の終了日時文字列.
	 * @return string
	 */
	private function format_reservation_datetime_range( string $start, string $end ): string {
		if ( '' === $start || '' === $end ) {
			return __( 'Not set', 'vk-booking-manager' );
		}

		$timezone       = wp_timezone();
		$start_datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $start, $timezone );
		$end_datetime   = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $end, $timezone );

		if ( ! $start_datetime || ! $end_datetime ) {
			return $this->format_datetime_with_weekday( $start ) . ' - ' . $this->format_datetime_with_weekday( $end );
		}

		$start_timestamp = $start_datetime->getTimestamp();
		$end_timestamp   = $end_datetime->getTimestamp();
		$start_full      = $this->format_datetime_with_weekday( $start );

		if ( wp_date( 'Y-m-d', $start_timestamp, $timezone ) === wp_date( 'Y-m-d', $end_timestamp, $timezone ) ) {
			$time_format = (string) get_option( 'time_format' );
			if ( '' === trim( $time_format ) ) {
				$time_format = 'H:i';
			}

			return $start_full . ' - ' . wp_date( $time_format, $end_timestamp, $timezone );
		}

		return $start_full . ' - ' . $this->format_datetime_with_weekday( $end );
	}

	/**
	 * Return the service duration as a label.
	 *
	 * @param int $menu_id Menu post ID.
	 * @return string
	 */
	private function get_menu_duration( int $menu_id ): string {
		if ( $menu_id <= 0 ) {
			return '';
		}

		$duration = (int) get_post_meta( $menu_id, '_vkbm_duration_minutes', true );

		if ( $duration <= 0 ) {
			return '';
		}

		/* translators: %d: duration in minutes */
		return sprintf( __( '%d minutes', 'vk-booking-manager' ), $duration );
	}

	/**
	 * 予約の人数（複数人予約）を取得する。未設定の既存予約は1名として扱う。
	 *
	 * Get the booking's guest count (multi-guest). Legacy bookings without the meta count as 1.
	 *
	 * @param int $booking_id Booking post ID.
	 * @return int
	 */
	private function get_booking_guests( int $booking_id ): int {
		return max( 1, (int) get_post_meta( $booking_id, self::META_GUESTS, true ) );
	}

	/**
	 * このメニューが複数人の予約を受け付けるか（#1126）。
	 *
	 * 予約画面で人数を入力できるかの判定（Booking_Draft_Controller / Booking_Confirmation_Controller の人数の上限）と揃え、
	 * Pro 版で予約枠の定員機能が有効、かつメニューの複数人一括予約が有効（1室1泊あたりのプラン・1ツアーあたりのメニューを含む）のときに true。
	 *
	 * @param int $menu_id Menu post ID.
	 * @return bool 複数人の予約を受け付けるなら true。
	 */
	private function is_multi_guest_booking_accepted( int $menu_id ): bool {
		if ( $menu_id <= 0 || ! Staff_Editor::is_multi_guest_available_for_menu( $menu_id ) ) {
			return false;
		}

		return Service_Menu_Post_Type::is_multi_guest_booking_enabled( $menu_id );
	}

	/**
	 * 1ツアーあたりの予約の料金の内訳（ツアー料金と、規定人数を超えた分の追加料金）をメールの行にして返す（#1003）。
	 *
	 * 追加料金の行には、区分ごとの追加料金の単価と超過人数を添える。超過した人がいない（追加料金がない）ときは空配列。
	 * ツアー料金の行には、基本料金に含まれる人数を「（3名まで）」の形で添える（#1175）。人数が分からない（0）ときは添えない。
	 *
	 * @param int                                                      $base_price        ツアー料金（基本料金）。
	 * @param array<int, array{label: string, price: int, count: int}> $extra_guest_tiers 超過した人がいる区分と超過人数。
	 * @param int                                                      $nomination_fee    指名料。0 のときは指名料の行を出さない。
	 * @param int                                                      $included_guests   基本料金に含まれる人数。0 のときは人数を添えない。
	 * @param string|null                                              $unit              数量の単位。省略時は共通設定。
	 * @return array<int, string> メールの行。
	 */
	private function build_extra_guest_breakdown_lines( int $base_price, array $extra_guest_tiers, int $nomination_fee = 0, int $included_guests = 0, ?string $unit = null ): array {
		if ( array() === $extra_guest_tiers ) {
			return array();
		}

		$details = array();
		foreach ( $extra_guest_tiers as $tier ) {
			$details[] = Booking_Price_Display::format_extra_guest_tier_text( $tier, $unit );
		}

		// ツアー料金の行。基本料金に含まれる人数が分かるときは見出しに添える。
		$tour_fee = VKBM_Helper::format_currency( max( 0, $base_price ) );
		if ( $included_guests > 0 ) {
			$tour_fee_line = sprintf(
				/* translators: 1: number of guests included in the tour fee with unit (e.g. 3 guests), 2: tour fee (the basic price of one tour). */
				__( 'Tour fee (up to %1$s): %2$s', 'vk-booking-manager' ),
				vkbm_format_guests_count( $included_guests, $unit ),
				$tour_fee
			);
		} else {
			/* translators: %s: tour fee (the basic price of one tour). */
			$tour_fee_line = sprintf( __( 'Tour fee: %s', 'vk-booking-manager' ), $tour_fee );
		}

		$lines = array(
			$tour_fee_line,
			sprintf(
				/* translators: 1: total extra guest fee, 2: breakdown by price category (e.g. Child ¥1,500 × 1 guest). */
				__( 'Extra guest fee: %1$s (%2$s)', 'vk-booking-manager' ),
				VKBM_Helper::format_currency( Price_Tiers::total_price( $extra_guest_tiers ) ),
				implode( ', ', $details )
			),
		);

		// 合計にはツアー料金・追加料金のほかに指名料も入る。内訳だけでは合計と合わなくなるため、指名料があれば行を足す。
		if ( $nomination_fee > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: nomination fee label, 2: nomination fee amount. */
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				vkbm_get_nomination_fee_label(),
				VKBM_Helper::format_currency( $nomination_fee )
			);
		}

		return $lines;
	}

	/**
	 * Build the price label, including nomination fee if present.
	 *
	 * @param int    $base_price     Base price (per guest, or per tour when the price unit is per booking).
	 * @param int    $nomination_fee Nomination fee.
	 * @param int    $guests         Number of guests (multi-guest booking).
	 * @param string $price_unit     Booking_Price::UNIT_PER_GUEST or Booking_Price::UNIT_PER_BOOKING.
	 * @return string
	 */
	private function get_menu_price_label( int $base_price, int $nomination_fee, int $guests = 1, string $price_unit = Booking_Price::UNIT_PER_GUEST ): string {
		// 基本料金は人数分を掛ける（複数人予約）。1ツアーあたりは人数を掛けない。計算は Booking_Price に集約している。
		$display = Booking_Price::calculate_service_total(
			array(
				'price_unit' => $price_unit,
				'base_price' => $base_price,
				'guests'     => $guests,
			)
		);

		// Build the base price portion.
		// 基本料金部分を組み立てる。
		$label = VKBM_Helper::format_currency( (int) $display );

		// Append nomination fee if present.
		// 指名料がある場合は追加する。
		if ( $nomination_fee > 0 ) {
			$label .= sprintf(
				/* translators: 1: nomination fee label, 2: nomination fee amount. */
				__( '+ %1$s %2$s', 'vk-booking-manager' ),
				vkbm_get_nomination_fee_label(),
				VKBM_Helper::format_currency( absint( $nomination_fee ) )
			);
		}

		// Append tax-included label at the end of the entire price string.
		// （税込）ラベルを料金文字列全体の末尾に追加する。
		$tax_label = VKBM_Helper::get_tax_included_label();
		if ( '' !== $tax_label ) {
			$label .= $tax_label;
		}

		return $label;
	}

	/**
	 * 金額に税込ラベルを付与した表示用文字列を組み立てる。
	 *
	 * 料金区分利用時のように、合計金額が確定済みの場面で使用する。
	 *
	 * @param int $amount 金額。
	 * @return string
	 */
	private function format_price_with_tax_label( int $amount ): string {
		$label     = VKBM_Helper::format_currency( max( 0, $amount ) );
		$tax_label = VKBM_Helper::get_tax_included_label();
		if ( '' !== $tax_label ) {
			$label .= $tax_label;
		}

		return $label;
	}
}
