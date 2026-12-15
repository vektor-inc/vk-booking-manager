<?php
/**
 * 予約と会員プロフィールを WordPress の個人データとしてエクスポートする。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

use VKBookingManager\Attendees\Attendee_Roster;
use VKBookingManager\Attendees\Booking_Attendee_Resolver;
use VKBookingManager\Common\Attendee_Name;
use VKBookingManager\Common\Customer_Address;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Common\Booking_Custom_Fields;
use VKBookingManager\PostTypes\Booking_Post_Type;

/** 予約と会員情報の個人データエクスポーターを提供する。 */
class Booking_Privacy_Exporter {
	private const PER_PAGE = 50;

	/** 個人データエクスポーターの登録処理をフックに追加する。 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporters' ) );
	}

	/**
	 * 予約と会員情報のエクスポーターを登録する。
	 *
	 * @param array $exporters 登録済みのエクスポーター。
	 * @return array 予約と会員情報を追加したエクスポーター。
	 */
	public function register_exporters( array $exporters ): array {
		$exporters['vkbm-bookings'] = array(
			'exporter_friendly_name' => __( 'VK Booking Manager reservations', 'vk-booking-manager' ),
			'callback'               => array( $this, 'export_bookings' ),
		);
		$exporters['vkbm-member']   = array(
			'exporter_friendly_name' => __( 'VK Booking Manager member profile', 'vk-booking-manager' ),
			'callback'               => array( $this, 'export_member' ),
		);
		return $exporters;
	}

	/**
	 * 予約のエクスポート。依頼メールと予約のお客様メールが一致する予約を返す。
	 *
	 * @param string $email_address 依頼されたメールアドレス。
	 * @param int    $page ページ番号。
	 * @return array 予約データと次ページの有無。
	 */
	public function export_bookings( string $email_address, int $page = 1 ): array {
		$email = strtolower( trim( $email_address ) );
		if ( ! is_email( $email ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		global $wpdb;
		// 予約者の権限は後から変わりうるため、予約時のメールだけで対象を決める。
		$ids  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- 個人データのエクスポートでは大文字小文字を区別しないメールアドレスの完全一致と重複しない ID が必要。
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s WHERE p.post_type = %s AND LOWER(TRIM(pm.meta_value)) = %s AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} a WHERE a.post_id = p.ID AND a.meta_key = %s AND a.meta_value <> '') ORDER BY p.ID ASC LIMIT %d OFFSET %d",
				'_vkbm_booking_customer_email',
				Booking_Post_Type::POST_TYPE,
				$email,
				Booking_Anonymizer::META_ANONYMIZED_AT,
				self::PER_PAGE + 1,
				( max( 1, $page ) - 1 ) * self::PER_PAGE
			)
		);
		$done = count( $ids ) <= self::PER_PAGE;
		$ids  = array_map( 'intval', array_slice( $ids, 0, self::PER_PAGE ) );
		update_meta_cache( 'post', $ids );
		$data     = array();
		$settings = ( new Settings_Repository() )->get_settings();
		foreach ( $ids as $id ) {
			$items  = array();
			$status = (string) get_post_meta( $id, '_vkbm_booking_status', true );
			$this->add_item( $items, __( 'Reservation status', 'vk-booking-manager' ), Booking_Admin::get_status_options()[ $status ] ?? $status );
			$fields = array(
				'_vkbm_booking_service_start'         => __( 'Reservation start', 'vk-booking-manager' ),
				'_vkbm_booking_service_end'           => __( 'Reservation end', 'vk-booking-manager' ),
				'_vkbm_booking_customer_name'         => __( 'Customer name', 'vk-booking-manager' ),
				'_vkbm_booking_customer_email'        => __( 'Email address', 'vk-booking-manager' ),
				'_vkbm_booking_customer_tel'          => __( 'Telephone number', 'vk-booking-manager' ),
				'_vkbm_booking_customer_address_full' => __( 'Address', 'vk-booking-manager' ),
				'_vkbm_booking_attendee_name'         => Attendee_Name::get_label( $settings ),
				'_vkbm_booking_attendee_number'       => Booking_Attendee_Resolver::get_number_label( $settings ),
				'_vkbm_booking_note'                  => __( 'Requests/Notes', 'vk-booking-manager' ),
			);
			foreach ( $fields as $key => $label ) {
				$this->add_item( $items, $label, get_post_meta( $id, $key, true ) );
			}
			foreach ( array(
				'_vkbm_booking_service_id'  => vkbm_get_admin_menu_label_text(
					__( 'Menu', 'vk-booking-manager' ),
					'%s',
					array(),
					false
				),
				'_vkbm_booking_resource_id' => \vkbm_get_resource_label_singular(),
			) as $key => $label ) {
				$related_id = (int) get_post_meta( $id, $key, true );
				if ( $related_id ) {
					$this->add_item( $items, $label, get_the_title( $related_id ) );
				}
			}
			foreach ( Booking_Custom_Fields::get_booking_snapshot( $id ) as $answer ) {
				$this->add_item( $items, $answer['label'], $answer['value'] );
			}
			$data[] = array(
				'group_id'    => 'vkbm-bookings',
				'group_label' => __( 'VK Booking Manager reservations', 'vk-booking-manager' ),
				'item_id'     => 'booking-' . $id,
				'data'        => $items,
			);
		}
		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * 会員プロフィールと名簿のエクスポート。
	 *
	 * @param string $email_address 依頼されたメールアドレス。
	 * @param int    $page ページ番号。
	 * @return array 会員プロフィール・名簿のデータと処理完了の状態。
	 */
	public function export_member( string $email_address, int $page = 1 ): array {
		if ( $page > 1 || ! is_email( trim( $email_address ) ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$user = get_user_by( 'email', trim( $email_address ) );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$items = array();
		foreach ( array(
			'first_name'                => __( 'First name', 'vk-booking-manager' ),
			'last_name'                 => __( 'Last name', 'vk-booking-manager' ),
			'vkbm_kana_name'            => __( 'Furigana', 'vk-booking-manager' ),
			'vkbm_birth_date'           => __( 'Birth date', 'vk-booking-manager' ),
			'gender'                    => __( 'Gender', 'vk-booking-manager' ),
			'phone_number'              => __( 'Telephone number', 'vk-booking-manager' ),
			Customer_Address::USER_META => __( 'Address', 'vk-booking-manager' ),
		) as $key => $label ) {
			$value = get_user_meta( $user->ID, $key, true );
			if ( 'gender' === $key ) {
				$value = is_string( $value ) ? $value : '';
				$value = array(
					'male'   => __( 'male', 'vk-booking-manager' ),
					'female' => __( 'woman', 'vk-booking-manager' ),
					'other'  => __( 'others', 'vk-booking-manager' ),
				)[ $value ] ?? $value;
			}
			$this->add_item( $items, $label, $value );
		}
		$group_label = __( 'VK Booking Manager member profile', 'vk-booking-manager' );
		$data        = array(
			array(
				'group_id'    => 'vkbm-member',
				'group_label' => $group_label,
				'item_id'     => 'member-' . $user->ID,
				'data'        => $items,
			),
		);
		$settings    = ( new Settings_Repository() )->get_settings();
		$kana_label  = trim( (string) ( $settings['attendee_roster_kana_label'] ?? '' ) );
		$kana_label  = '' !== $kana_label ? $kana_label : __( 'Furigana', 'vk-booking-manager' );
		$roster      = ( new Attendee_Roster() )->get( $user->ID );
		foreach ( $roster as $index => $row ) {
			$roster_items = array();
			foreach ( array(
				'name'   => Attendee_Name::get_label( $settings ),
				'kana'   => $kana_label,
				'number' => Booking_Attendee_Resolver::get_number_label( $settings ),
			) as $key => $label ) {
				$this->add_item( $roster_items, $label, $row[ $key ] ?? '' );
			}
			$data[] = array(
				'group_id'    => 'vkbm-member',
				'group_label' => $group_label,
				'item_id'     => 'member-attendee-' . ( $index + 1 ),
				'data'        => $roster_items,
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * 空でない単一の値をエクスポート項目に追加する。
	 *
	 * @param array  $items エクスポート項目の配列。
	 * @param string $label 項目名。
	 * @param mixed  $value 保存された値。
	 */
	private function add_item( array &$items, string $label, $value ): void {
		if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
			$items[] = array(
				'name'  => $label,
				'value' => (string) $value,
			);
		}
	}
}
