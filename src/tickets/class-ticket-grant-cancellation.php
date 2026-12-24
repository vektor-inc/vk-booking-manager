<?php
/**
 * 付与終了時に取り消す予約の確認と保存。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

// 消費の原記録と予約の最新状態を照合する。
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** 付与の変更トランザクションから使うキャンセル処理。 */
class Ticket_Grant_Cancellation {
	/**
	 * 終了方法に対応する将来の有効予約を取得する。
	 *
	 * @param int    $grant 付与。
	 * @param string $action 終了方法。
	 * @return array 予約一覧。
	 */
	public static function reservations( int $grant, string $action ): array {
		global $wpdb;
		$boundary = 'end' === $action ? current_datetime()->modify( 'first day of next month' )->format( 'Y-m-d 00:00:00' ) : current_datetime()->format( 'Y-m-d H:i:s' );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_title, d.meta_value AS starts_at, s.meta_value AS status FROM {$wpdb->posts} p INNER JOIN {$wpdb->prefix}vkbm_ticket_movements m ON m.booking_id = p.ID INNER JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_vkbm_booking_service_start' INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_vkbm_booking_status' WHERE m.grant_id = %d AND m.kind = 'consume' AND p.post_type = 'vkbm_booking' AND p.post_status = 'publish' AND s.meta_value IN ('confirmed','pending') AND (d.meta_value > %s OR (%s = 'end' AND d.meta_value = %s)) ORDER BY d.meta_value, p.ID",
				$grant,
				$boundary,
				$action,
				$boundary
			),
			ARRAY_A
		);
		return $rows;
	}

	/**
	 * 一覧の対象と内容を改変できない確認値へ変換する。
	 *
	 * @param int    $grant 付与。
	 * @param string $action 終了方法。
	 * @param array  $rows 一覧。
	 * @return string 確認値。
	 */
	public static function token( int $grant, string $action, array $rows ): string {
		return wp_hash( wp_json_encode( array( $grant, $action, $rows ) ) );
	}

	/**
	 * 会員・付与のロック下で対象を再照合し、状態だけを保存する。
	 *
	 * @param int    $grant 付与。
	 * @param string $action 終了方法。
	 * @param string $token 確認済みの対象。
	 * @return array|\WP_Error コミット後の通知に使う変更前の状態。
	 */
	public static function save( int $grant, string $action, string $token ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT booking_id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d AND booking_id IS NOT NULL ORDER BY booking_id", $grant ) );
		foreach ( $ids as $id ) {
			$wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id ) );
			$wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id FOR UPDATE", $id ) );
			wp_cache_delete( (int) $id, 'posts' );
			wp_cache_delete( (int) $id, 'post_meta' );
		}
		$rows = self::reservations( $grant, $action );
		if ( ! hash_equals( self::token( $grant, $action, $rows ), $token ) ) {
			return new \WP_Error( 'ticket_reservations_changed', __( 'The reservations to cancel have changed. Review the latest list and try again.', 'vk-booking-manager' ) );
		}
		$before     = array();
		$dispatcher = new \VKBookingManager\Integrations\Booking_Event_Dispatcher();
		foreach ( $rows as $row ) {
			$id            = (int) $row['ID'];
			$before[ $id ] = $dispatcher->capture_snapshot( $id );
			$ticket_before = Ticket_Booking::snapshot( $id );
			if ( ! update_post_meta( $id, '_vkbm_booking_status', 'cancelled' ) ) {
				return Ticket_Booking::error( 'storage' );
			}
			$result = Ticket_Booking::reconcile( $id, $ticket_before );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return $before;
	}

	/**
	 * 保存確定後に既存のキャンセル通知経路へ渡す。
	 *
	 * @param array $before 変更前の予約。
	 * @return void
	 */
	public static function notify( array $before ): void {
		$service = new \VKBookingManager\Bookings\Booking_Customer_Cancellation( null, new \VKBookingManager\Notifications\Booking_Notification_Service( new \VKBookingManager\ProviderSettings\Settings_Repository() ) );
		foreach ( $before as $id => $snapshot ) {
			clean_post_cache( (int) $id );
			wp_cache_delete( (int) $id, 'post_meta' );
			$service->notify_cancellation( (int) $id, $snapshot );
		}
	}
}
