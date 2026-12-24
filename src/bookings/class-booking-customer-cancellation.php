<?php
/**
 * お客様自身による予約のキャンセル（可否の判定と実行）。
 *
 * マイページのキャンセルと、ゲスト予約のキャンセル用リンク（docs/specification-guest-booking.md）が、
 * 同じ判定・同じ後処理（ステータス変更・通知メール・外部連携への通知）を通るように切り出している。
 * 本人確認（ログイン中の投稿者か、キャンセル用トークンか）は呼び出し側で済ませてから使う。
 * 無料版・Pro 版の両方で使う。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Integrations\Booking_Event_Dispatcher;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_Error;
use function __;
use function current_time;
use function error_log; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 拡張プラグインの不具合を管理者が追跡できるよう記録する（個人情報は含めない）。
use function get_class;
use function get_post_meta;
use function sanitize_text_field;
use function sprintf;
use function update_post_meta;

/**
 * お客様自身によるキャンセル。
 */
class Booking_Customer_Cancellation {
	/**
	 * キャンセルできる。
	 */
	public const STATE_CAN_CANCEL = 'can_cancel';

	/**
	 * すでにキャンセル済み。
	 */
	public const STATE_CANCELLED = 'cancelled';

	/**
	 * 設定が「キャンセル不可」。
	 */
	public const STATE_CANCEL_DISABLED = 'cancel_disabled';

	/**
	 * キャンセルの締め切りを過ぎている（開始時刻を過ぎた予約を含む）。
	 */
	public const STATE_DEADLINE_PASSED = 'cancel_deadline_passed';

	/**
	 * 予約の日時が読み取れない。
	 */
	public const STATE_INVALID_BOOKING = 'invalid_booking';

	/**
	 * キャンセル済みを表す予約ステータス。
	 */
	private const STATUS_CANCELLED = 'cancelled';

	/**
	 * 予約のステータスのメタキー。
	 */
	private const META_STATUS = '_vkbm_booking_status';

	/**
	 * 予約の開始日時のメタキー。
	 */
	private const META_SERVICE_START = '_vkbm_booking_service_start';

	/**
	 * 基本設定。
	 *
	 * @var Settings_Repository
	 */
	private Settings_Repository $settings_repository;

	/**
	 * 通知サービス。
	 *
	 * @var Booking_Notification_Service|null
	 */
	private ?Booking_Notification_Service $notification_service;

	/**
	 * 予約の状態変化を外部連携へ橋渡しするディスパッチャー。
	 *
	 * @var Booking_Event_Dispatcher
	 */
	private Booking_Event_Dispatcher $event_dispatcher;

	/**
	 * Constructor.
	 *
	 * @param Settings_Repository|null          $settings_repository  基本設定。
	 * @param Booking_Notification_Service|null $notification_service 通知サービス。
	 * @param Booking_Event_Dispatcher|null     $event_dispatcher     外部連携へのディスパッチャー。
	 */
	public function __construct(
		?Settings_Repository $settings_repository = null,
		?Booking_Notification_Service $notification_service = null,
		?Booking_Event_Dispatcher $event_dispatcher = null
	) {
		$this->settings_repository  = $settings_repository ?? new Settings_Repository();
		$this->notification_service = $notification_service;
		$this->event_dispatcher     = $event_dispatcher ?? new Booking_Event_Dispatcher();
	}

	/**
	 * 予約が今キャンセルできるかを、状態の名前で返す。
	 *
	 * キャンセル済みなら STATE_CANCELLED。そうでなければ、設定「予約キャンセル」と
	 * {@see Booking_Cancellation_Policy::can_cancel()} の判定で決める。
	 *
	 * @param int $booking_id 予約の投稿 ID。
	 * @return string STATE_* のいずれか。
	 */
	public function get_state( int $booking_id ): string {
		$start_at = sanitize_text_field( (string) get_post_meta( $booking_id, self::META_SERVICE_START, true ) );
		$start_ts = '' !== $start_at ? strtotime( $start_at ) : false;
		if ( false === $start_ts ) {
			return self::STATE_INVALID_BOOKING;
		}

		$status = sanitize_text_field( (string) get_post_meta( $booking_id, self::META_STATUS, true ) );
		if ( self::STATUS_CANCELLED === $status ) {
			return self::STATE_CANCELLED;
		}

		$settings     = $this->settings_repository->get_settings();
		$cancel_mode  = isset( $settings['provider_booking_cancel_mode'] ) ? (string) $settings['provider_booking_cancel_mode'] : 'hours';
		$cancel_hours = isset( $settings['provider_booking_cancel_deadline_hours'] ) ? (int) $settings['provider_booking_cancel_deadline_hours'] : 24;
		// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- Intentional site-local timestamp used consistently for comparisons.
		$now = (int) current_time( 'timestamp' );

		if ( Booking_Cancellation_Policy::can_cancel( (int) $start_ts, $now, $status, $cancel_mode, $cancel_hours ) ) {
			return self::STATE_CAN_CANCEL;
		}

		return 'none' === $cancel_mode ? self::STATE_CANCEL_DISABLED : self::STATE_DEADLINE_PASSED;
	}

	/**
	 * 状態に対応する、お客様向けの文言を返す。マイページとゲストのキャンセル用リンクで同じ文言を出す。
	 *
	 * @param string $state STATE_* のいずれか。
	 * @return string 文言。文言の無い状態（キャンセルできる・キャンセル済み）では空文字。
	 */
	public static function get_state_message( string $state ): string {
		switch ( $state ) {
			case self::STATE_CANCEL_DISABLED:
				return __( 'This reservation cannot be canceled online.', 'vk-booking-manager' );
			case self::STATE_DEADLINE_PASSED:
				return __( 'The cancellation deadline has passed.', 'vk-booking-manager' );
			case self::STATE_INVALID_BOOKING:
				return __( 'The reservation date and time is invalid.', 'vk-booking-manager' );
			default:
				return '';
		}
	}

	/**
	 * 予約をキャンセルする。
	 *
	 * すでにキャンセル済みなら、何もせず成功を返す（二重送信でエラーにしない）。
	 * キャンセルしたら、外部連携への通知（決済プラグインの返金など）のあとに、お客様・店舗へのキャンセル通知メールを送る。
	 * メールに返金額を載せるため、通知はメールより先に行う。通知先が例外を出しても、メールは必ず送る。
	 *
	 * @param int $booking_id 予約の投稿 ID。本人確認は呼び出し側で済ませておく。
	 * @return true|WP_Error 成功なら true。
	 */
	public function cancel( int $booking_id ) {
		if ( ! get_post_meta( $booking_id, \VKBookingManager\Tickets\Ticket_Booking::META_USED, true ) ) {
			return $this->cancel_inner( $booking_id );
		}
		$before  = null;
		$changed = false;
		$result  = \VKBookingManager\Tickets\Ticket_Booking::update(
			(int) get_post_field( 'post_author', $booking_id ),
			$booking_id,
			function () use ( $booking_id, &$before, &$changed ) {
				if ( 'trash' === get_post_status( $booking_id ) ) {
					return new WP_Error( 'vkbm_ticket_in_trash', __( 'This reservation is in the trash, so you cannot cancel it yourself.', 'vk-booking-manager' ), array( 'status' => 403 ) );
				}
				if ( 'no_show' === get_post_meta( $booking_id, self::META_STATUS, true ) ) {
					return new WP_Error( 'ticket_no_show', __( 'This reservation is marked as a no-show, so you cannot cancel it yourself.', 'vk-booking-manager' ), array( 'status' => 403 ) );
				}
				$before  = $this->event_dispatcher->capture_snapshot( $booking_id );
				$changed = self::STATUS_CANCELLED !== get_post_meta( $booking_id, self::META_STATUS, true );
				return $this->cancel_inner( $booking_id, false );
			}
		);
		if ( ! is_wp_error( $result ) && $changed ) {
			$this->notify_cancellation( $booking_id, $before );
		}
		return $result;
	}

	/**
	 * 受付条件を確認してキャンセルを保存する。
	 *
	 * @param int  $booking_id 予約。
	 * @param bool $notify 通知するか。
	 * @return true|WP_Error 成功または理由。
	 */
	private function cancel_inner( int $booking_id, bool $notify = true ) {
		$state = $this->get_state( $booking_id );

		if ( self::STATE_INVALID_BOOKING === $state ) {
			return new WP_Error( 'invalid_booking', self::get_state_message( $state ), array( 'status' => 400 ) );
		}

		if ( self::STATE_CANCELLED === $state ) {
			return true;
		}

		if ( self::STATE_CAN_CANCEL !== $state ) {
			$code = self::STATE_CANCEL_DISABLED === $state ? 'cancel_disabled' : 'cancel_deadline_passed';
			return new WP_Error( $code, self::get_state_message( $state ), array( 'status' => 403 ) );
		}

		// #474: このメソッド自身のメタ書き込みより前にスナップショットを確保する（外部連携用の
		// ディスパッチャーへ「変更前の内容」として渡す）。
		$event_before = $this->event_dispatcher->capture_snapshot( $booking_id );

		update_post_meta( $booking_id, self::META_STATUS, self::STATUS_CANCELLED );

		if ( $notify ) {
			$this->notify_cancellation( $booking_id, $event_before );
		}
		return true;
	}

	/**
	 * 確定済みキャンセルの通知・外部連携を実行する。
	 *
	 * @param int   $booking_id 予約。
	 * @param mixed $event_before 保存前の状態。
	 * @return void
	 */
	public function notify_cancellation( int $booking_id, $event_before ): void {
		// 外部連携への通知を先に行う（決済プラグインがここで返金し、メールに載せる返金額が決まる）。
		try {
			$this->event_dispatcher->dispatch_change( $booking_id, $event_before );
		} catch ( \Throwable $e ) {
			// キャンセルは成立済みのため、通知先の例外でメールを止めず、管理者が追跡できるようログだけ残す。
			// 例外のメッセージ（外部プラグインが作る文字列。支払い ID や改行を含みうる）・予約の内容（個人情報）・スタックトレースは記録しない。
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 拡張プラグインの不具合を管理者が追跡できるよう記録する（個人情報は含めない）。
			error_log(
				sprintf(
					'[vkbm] vkbm_booking_state_changed callback failed on customer cancellation. booking_id=%d exception=%s at=%s:%d',
					$booking_id,
					get_class( $e ),
					$e->getFile(),
					$e->getLine()
				)
			);
		}

		if ( $this->notification_service ) {
			$this->notification_service->handle_customer_cancellation( $booking_id );
		}
	}
}
