<?php
/**
 * 同一会員の利用者別予約と空き枠の表示を確かめる。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Availability;

use DateTimeImmutable;
use VKBookingManager\Attendees\Attendee_Roster;
use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\Bookings\Lodging_Booking;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\PostTypes\Shift_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/**
 * @group availability
 * @group attendees
 */
class Same_Time_Attendee_Availability_Test extends WP_UnitTestCase {
	private const BROTHER = '11111111-1111-4111-8111-111111111111';
	private const SISTER  = '22222222-2222-4222-8222-222222222222';

	/**
	 * 利用者が判別できる予約だけ枠を残し、他会員の名は返さない。
	 *
	 * @return void
	 */
	public function test_get_daily_slots_same_time_attendees(): void {
		if ( ! Staff_Editor::is_enabled() ) {
			$this->markTestSkipped( '利用者別の空き枠は Pro 版だけで使う。' );
		}
		$settings = ( new Settings_Repository() )->get_settings();
		$settings['attendee_roster_enabled'] = true;
		$settings['attendee_same_time_enabled'] = true;
		$settings['slot_capacity_enabled'] = true;
		$settings['staff_enabled'] = false;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$member_id = self::factory()->user->create();
		$other_id  = self::factory()->user->create();
		( new Attendee_Roster() )->save( $member_id, array(
			array( 'id' => 'self', 'name' => '本人', 'kana' => '', 'number' => '' ),
			array( 'id' => self::BROTHER, 'name' => '兄', 'kana' => '', 'number' => '' ),
			array( 'id' => self::SISTER, 'name' => '弟', 'kana' => '', 'number' => '' ),
		) );
		$staff_id = self::factory()->post->create( array( 'post_type' => Resource_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$menu_id  = self::factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		update_post_meta( $menu_id, '_vkbm_duration_minutes', 30 );
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_max_capacity', 2 );
		$day   = current_datetime()->modify( 'first day of +1 month' )->format( 'Y-m-d' );
		$month = substr( $day, 0, 7 );
		$days  = array();
		for ( $number = 1; $number <= 31; $number++ ) {
			$days[ $number ] = array( 'status' => 'open', 'slots' => array( array( 'start' => '10:00', 'end' => '11:00' ) ) );
		}
		$shift_id = self::factory()->post->create( array( 'post_type' => Shift_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		update_post_meta( $shift_id, '_vkbm_shift_resource_id', $staff_id );
		update_post_meta( $shift_id, '_vkbm_shift_year', (int) substr( $month, 0, 4 ) );
		update_post_meta( $shift_id, '_vkbm_shift_month', (int) substr( $month, 5, 2 ) );
		update_post_meta( $shift_id, '_vkbm_shift_days', $days );
		$args = array( 'menu_id' => $menu_id, 'date' => $day, 'timezone' => 'Asia/Tokyo' );
		wp_set_current_user( $member_id );
		$before = ( new Availability_Service() )->get_daily_slots( $args );
		$this->assertIsArray( $before, is_wp_error( $before ) ? $before->get_error_code() : '' );
		$this->assertNotEmpty( $before['slots'] );
		$slot = $before['slots'][0];
		$start = ( new DateTimeImmutable( $slot['start_at'] ) )->format( 'Y-m-d H:i:s' );
		$end = ( new DateTimeImmutable( $slot['end_at'] ) )->format( 'Y-m-d H:i:s' );
		$booking_id = self::factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_author' => $member_id ) );
		update_post_meta( $booking_id, '_vkbm_booking_service_start', $start );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', $end );
		update_post_meta( $booking_id, '_vkbm_booking_total_end', $end );
		update_post_meta( $booking_id, '_vkbm_booking_resource_id', $staff_id );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		update_post_meta( $booking_id, '_vkbm_booking_attendee_id', self::BROTHER );
		update_post_meta( $booking_id, '_vkbm_booking_attendee_name', '兄' );
		update_post_meta( $booking_id, '_vkbm_booking_guests', 1 );
		$check = function () use ( $args, $slot ): array {
			$result = ( new Availability_Service() )->get_daily_slots( $args );
			$matches = array_values( array_filter( $result['slots'], static fn( array $candidate ): bool => $candidate['start_at'] === $slot['start_at'] ) );
			return $matches;
		};
		$this->assertSame( array( '兄' ), $check()[0]['booked_attendee_names'] ?? null );
		wp_set_current_user( $other_id );
		$this->assertArrayNotHasKey( 'booked_attendee_names', $check()[0] );
		wp_set_current_user( $member_id );
		foreach ( array( 'manual', '', self::SISTER ) as $id ) {
			update_post_meta( $booking_id, '_vkbm_booking_attendee_id', $id );
			$this->assertSame( $id, get_post_meta( $booking_id, '_vkbm_booking_attendee_id', true ) );
			if ( self::SISTER === $id ) {
				update_user_meta( $member_id, Attendee_Roster::get_roster_meta_key(), array( array( 'id' => 'self', 'name' => '本人', 'kana' => '', 'number' => '' ), array( 'id' => self::BROTHER, 'name' => '兄', 'kana' => '', 'number' => '' ) ) );
			}
			$this->assertSame( array(), $check(), '手入力・ID 不明・削除済みは枠を消す' );
		}
		update_post_meta( $booking_id, '_vkbm_booking_attendee_id', self::BROTHER );
		update_post_meta( $booking_id, '_vkbm_booking_guests', 2 );
		$this->assertSame( array(), $check(), '2名の予約は枠を消す' );
		update_post_meta( $booking_id, '_vkbm_booking_guests', 1 );
		update_post_meta( $booking_id, Lodging_Booking::META_NIGHTS, 1 );
		$this->assertSame( array(), $check(), '宿泊は枠を消す' );
		delete_post_meta( $booking_id, Lodging_Booking::META_NIGHTS );
		$settings['attendee_same_time_enabled'] = false;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$this->assertSame( array(), $check(), '設定オフでは枠を消す' );
	}
}
