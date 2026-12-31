<?php
/**
 * 同一会員の同じ時間帯における利用者別予約の規則。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Attendees;

use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Bookings\Booking_Overlap;
use VKBookingManager\PostTypes\Booking_Post_Type;
use WP_Query;

/**
 * 空き枠と予約確定で共通の判定を提供する。
 */
class Same_Time_Attendee_Policy {
	public const SETTINGS_KEY = 'attendee_same_time_enabled';

	/**
	 * Pro 版で名簿と設定がともに有効な場合だけ、利用者別の重複判定を使う。
	 *
	 * @param array<string,mixed>|null $settings 設定値。
	 * @return bool 有効なら true。
	 */
	public static function is_enabled( ?array $settings = null ): bool {
		$settings = $settings ?? ( new Settings_Repository() )->get_settings();
		return class_exists( 'Free_Version_Deactivator' )
			&& \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE )
			&& ! empty( $settings['attendee_roster_enabled'] )
			&& ! empty( $settings[ self::SETTINGS_KEY ] );
	}

	/**
	 * 会員本人か現在の名簿にいる1人分の予約かを調べる。
	 *
	 * @param string            $id      利用者 ID。
	 * @param int               $guests  予約人数。
	 * @param array<int,string> $valid_ids 現在の名簿の ID。
	 * @param bool              $is_lodging 宿泊予約か。
	 * @return bool 対象なら true。
	 */
	public static function is_identified_single( string $id, int $guests, array $valid_ids, bool $is_lodging = false ): bool {
		return ! $is_lodging && 1 === $guests && '' !== $id && 'manual' !== $id && in_array( $id, $valid_ids, true );
	}

	/**
	 * 同じ会員の2件が同じ時間帯に共存できるかを返す。
	 *
	 * @param string            $new_id 新しい予約の利用者 ID。
	 * @param int               $new_guests 新しい予約の人数。
	 * @param string            $existing_id 既存予約の利用者 ID。
	 * @param int               $existing_guests 既存予約の人数。
	 * @param array<int,string> $valid_ids 現在の名簿の ID。
	 * @param bool              $new_is_lodging 新しい予約が宿泊か。
	 * @param bool              $existing_is_lodging 既存予約が宿泊か。
	 * @return bool 共存できれば true。
	 */
	public static function can_share( string $new_id, int $new_guests, string $existing_id, int $existing_guests, array $valid_ids, bool $new_is_lodging = false, bool $existing_is_lodging = false ): bool {
		return '' === self::conflict_reason( $new_id, $new_guests, $existing_id, $existing_guests, $valid_ids, $new_is_lodging, $existing_is_lodging );
	}

	/**
	 * 重なる2件が共存できない理由を優先順で返す。
	 *
	 * @param string            $new_id 新しい予約の利用者 ID。
	 * @param int               $new_guests 新しい予約の人数。
	 * @param string            $existing_id 既存予約の利用者 ID。
	 * @param int               $existing_guests 既存予約の人数。
	 * @param array<int,string> $valid_ids 現在の名簿の ID。
	 * @param bool              $new_is_lodging 新しい予約が宿泊か。
	 * @param bool              $existing_is_lodging 既存予約が宿泊か。
	 * @return string 空文字（共存可能）、lodging、multiple、existing、unknown、manual、same のいずれか。
	 */
	public static function conflict_reason( string $new_id, int $new_guests, string $existing_id, int $existing_guests, array $valid_ids, bool $new_is_lodging = false, bool $existing_is_lodging = false ): string {
		if ( $new_is_lodging ) {
			return 'lodging';
		}
		if ( 1 !== $new_guests ) {
			return 'multiple';
		}
		if ( $existing_is_lodging || 1 !== $existing_guests ) {
			return 'existing';
		}
		if ( ! self::is_identified_single( $existing_id, $existing_guests, $valid_ids ) ) {
			return 'unknown';
		}
		if ( '' === $new_id || 'manual' === $new_id ) {
			return 'manual';
		}
		if ( ! in_array( $new_id, $valid_ids, true ) ) {
			return 'unknown';
		}
		return $new_id === $existing_id ? 'same' : '';
	}

	/**
	 * 指定時間帯と重なる会員の公開予約 ID を取得する。
	 *
	 * ロック取得後の再検索で別リクエストの保存結果を読むため、検索キャッシュを使わない。
	 *
	 * @param int    $user_id 会員 ID。
	 * @param string $start_for_storage サイト時刻の開始日時。
	 * @param string $end_for_storage サイト時刻の終了日時。
	 * @return array<int,int> 重なる予約 ID。
	 */
	public static function overlapping_booking_ids( int $user_id, string $start_for_storage, string $end_for_storage ): array {
		$query = new WP_Query(
			array(
				'post_type'              => Booking_Post_Type::POST_TYPE,
				'post_status'            => array( 'publish' ),
				'author'                 => $user_id,
				'posts_per_page'         => -1,
				'no_found_rows'          => true,
				'fields'                 => 'ids',
				'cache_results'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					'relation' => 'AND',
					array(
						'key'     => Booking_Overlap::META_START,
						'value'   => $end_for_storage,
						'compare' => '<',
						'type'    => 'DATETIME',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => Booking_Overlap::META_TOTAL_END,
							'value'   => $start_for_storage,
							'compare' => '>',
							'type'    => 'DATETIME',
						),
						array(
							'key'     => Booking_Overlap::META_END,
							'value'   => $start_for_storage,
							'compare' => '>',
							'type'    => 'DATETIME',
						),
					),
				),
			)
		);
		return array_map( 'intval', $query->posts );
	}

	/**
	 * 本人を含む、現在の名簿にある利用者 ID を取得する。
	 *
	 * @param int $user_id 会員 ID。
	 * @return array<int,string> 利用者 ID。
	 */
	public static function valid_ids( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return array();
		}
		return array_column( ( new Attendee_Roster() )->get_with_self( $user ), 'id' );
	}

	/**
	 * 名簿の人に今後の有効な予約があるかを返す。
	 *
	 * @param int    $user_id 会員 ID。
	 * @param string $attendee_id 利用者 ID。
	 * @return bool 予約があれば true。
	 */
	public static function has_future_booking( int $user_id, string $attendee_id ): bool {
		if ( '' === $attendee_id || 'self' === $attendee_id ) {
			return false;
		}
		$bookings = get_posts(
			array(
				'post_type'     => 'vkbm_booking',
				'cache_results' => false,
				'post_status'   => 'publish',
				'author'        => $user_id,
				'numberposts'   => -1,
				'fields'        => 'ids',
				'meta_query'    => array(
					array(
						'key'   => '_vkbm_booking_attendee_id',
						'value' => $attendee_id,
					),
					array(
						'key'     => '_vkbm_booking_service_start',
						'value'   => current_time( 'mysql' ),
						'compare' => '>=',
						'type'    => 'DATETIME',
					),
				),
			)
		);
		foreach ( $bookings as $booking_id ) {
			$status = (string) get_post_meta( $booking_id, '_vkbm_booking_status', true );
			if ( ! in_array( $status, array( 'cancelled', 'no_show' ), true ) ) {
				return true;
			}
		}
		return false;
	}
}
