<?php
/**
 * 同じ会員の利用者別の予約判定を確かめる。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Attendees;

use VKBookingManager\Attendees\Attendee_Roster;
use VKBookingManager\Attendees\Same_Time_Attendee_Policy;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/**
 * 同一会員の利用者別予約規則のテスト。
 *
 * @group attendees
 */
class Same_Time_Attendee_Policy_Test extends WP_UnitTestCase {
	private const BROTHER = '11111111-1111-4111-8111-111111111111';
	private const SISTER  = '22222222-2222-4222-8222-222222222222';

	/**
	 * 重複判定の各条件を確かめる。
	 *
	 * @return void
	 */
	public function test_can_share(): void {
		$ids   = array( 'self', self::BROTHER, self::SISTER );
		$cases = array(
			array( '本人と家族', 'self', 1, self::BROTHER, 1, true ),
			array( '兄と弟', self::BROTHER, 1, self::SISTER, 1, true ),
			array( '手入力して名簿に保存した人', self::SISTER, 1, self::BROTHER, 1, true ),
			array( '同じ人', self::BROTHER, 1, self::BROTHER, 1, false ),
			array( '新しい手入力', 'manual', 1, self::BROTHER, 1, false ),
			array( '既存の手入力', self::BROTHER, 1, 'manual', 1, false ),
			array( '利用者の記録なし', self::BROTHER, 1, '', 1, false ),
			array( '削除済みの人', self::BROTHER, 1, '33333333-3333-4333-8333-333333333333', 1, false ),
			array( '新しい予約が複数人', self::SISTER, 2, self::BROTHER, 1, false ),
			array( '既存予約が複数人', self::SISTER, 1, self::BROTHER, 2, false ),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case[5], Same_Time_Attendee_Policy::can_share( $case[1], $case[2], $case[3], $case[4], $ids ), $case[0] );
		}
		$this->assertFalse( Same_Time_Attendee_Policy::can_share( self::SISTER, 1, self::BROTHER, 1, $ids, true, false ), '新しい予約が宿泊' );
		$this->assertFalse( Same_Time_Attendee_Policy::can_share( self::SISTER, 1, self::BROTHER, 1, $ids, false, true ), '既存予約が宿泊' );
	}

	/**
	 * 重複理由は予約内容に合い、複数の条件では優先順が安定する。
	 *
	 * @return void
	 */
	public function test_conflict_reason(): void {
		$ids   = array( 'self', self::BROTHER, self::SISTER );
		$cases = array(
			array( '本人と家族', 'self', 1, self::BROTHER, 1, false, false, '' ),
			array( '兄と弟', self::SISTER, 1, self::BROTHER, 1, false, false, '' ),
			array( '同じ人', self::BROTHER, 1, self::BROTHER, 1, false, false, 'same' ),
			array( '手入力', 'manual', 1, self::BROTHER, 1, false, false, 'manual' ),
			array( '既存の手入力', self::SISTER, 1, 'manual', 1, false, false, 'unknown' ),
			array( '既存に記録なし', self::SISTER, 1, '', 1, false, false, 'unknown' ),
			array( '削除済み', self::SISTER, 1, '33333333-3333-4333-8333-333333333333', 1, false, false, 'unknown' ),
			array( '新規が複数', self::SISTER, 2, self::BROTHER, 1, false, false, 'multiple' ),
			array( '既存が複数', self::SISTER, 1, self::BROTHER, 2, false, false, 'existing' ),
			array( '新規が宿泊', self::SISTER, 1, self::BROTHER, 1, true, false, 'lodging' ),
			array( '既存が宿泊', self::SISTER, 1, self::BROTHER, 1, false, true, 'existing' ),
			array( '複数と不明が重なる', 'manual', 2, '', 1, false, false, 'multiple' ),
			array( '不明と手入力が重なる', 'manual', 1, '', 1, false, false, 'unknown' ),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case[7], Same_Time_Attendee_Policy::conflict_reason( $case[1], $case[2], $case[3], $case[4], $ids, $case[5], $case[6] ), $case[0] );
		}
	}

	/**
	 * 設定・名簿・版の組み合わせを確かめる。
	 *
	 * @return void
	 */
	public function test_is_enabled(): void {
		$settings = ( new Settings_Repository() )->get_settings();
		foreach ( array( array( false, false, false ), array( true, false, false ), array( false, true, false ), array( true, true, true ) ) as $case ) {
			$settings['attendee_roster_enabled']                 = $case[0];
			$settings[ Same_Time_Attendee_Policy::SETTINGS_KEY ] = $case[1];
			$expected = $case[2] && class_exists( 'Free_Version_Deactivator' ) && \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE );
			$this->assertSame( $expected, Same_Time_Attendee_Policy::is_enabled( $settings ) );
		}
	}

	/**
	 * 予約がある名簿の人は削除できない。
	 *
	 * @return void
	 */
	public function test_save_prevents_removal_with_future_booking(): void {
		$is_pro                              = class_exists( 'Free_Version_Deactivator' ) && \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE );
		$settings                            = ( new Settings_Repository() )->get_settings();
		$settings['attendee_roster_enabled'] = true;
		$settings[ Same_Time_Attendee_Policy::SETTINGS_KEY ] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$user_id = self::factory()->user->create();
		$roster  = new Attendee_Roster();
		$self    = array(
			'id'     => 'self',
			'name'   => '本人',
			'kana'   => '',
			'number' => '',
		);
		$row     = array(
			'id'     => self::BROTHER,
			'name'   => '兄',
			'kana'   => '',
			'number' => '',
		);
		$this->assertTrue( $roster->save( $user_id, array( $self, $row ) ) );
		$booking_id = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_booking',
				'post_status' => 'publish',
				'post_author' => $user_id,
			)
		);
		update_post_meta( $booking_id, '_vkbm_booking_attendee_id', self::BROTHER );
		update_post_meta( $booking_id, '_vkbm_booking_service_start', '2099-01-01 10:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		$result = $roster->save( $user_id, array( $self ) );
		if ( $is_pro ) {
			$this->assertWPError( $result );
			$this->assertSame( 'vkbm_attendee_has_booking', $result->get_error_code() );
		} else {
			$this->assertTrue( $result, '無料版では削除制限を使わない' );
		}
		update_post_meta( $booking_id, '_vkbm_booking_status', 'cancelled' );
		$this->assertTrue( $roster->save( $user_id, array( $self ) ) );
	}

	/**
	 * 同時予約が有効なとき、会員ロックが取れなければ名簿を保存しない。
	 *
	 * @return void
	 */
	public function test_save_rejects_when_member_lock_is_held(): void {
		if ( ! class_exists( 'Free_Version_Deactivator' ) || ! \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE ) ) {
			$this->markTestSkipped( 'Pro 版だけの設定' );
		}
		$settings                            = ( new Settings_Repository() )->get_settings();
		$settings['attendee_roster_enabled'] = true;
		$settings[ Same_Time_Attendee_Policy::SETTINGS_KEY ] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$user_id   = self::factory()->user->create();
		$lock_name = 'vkbm_booking_mutex_user_' . $user_id;
		set_transient( $lock_name, 'other-request|' . time(), 30 );
		try {
			$result = ( new Attendee_Roster() )->save(
				$user_id,
				array(
					array(
						'id'     => 'self',
						'name'   => '本人',
						'kana'   => '',
						'number' => '',
					),
				)
			);
			$this->assertWPError( $result );
			$this->assertSame( 'vkbm_attendee_roster_busy', $result->get_error_code() );
			$this->assertSame( '', get_user_meta( $user_id, Attendee_Roster::get_roster_meta_key(), true ) );
		} finally {
			delete_transient( $lock_name );
		}
		$this->assertTrue(
			( new Attendee_Roster() )->save(
				$user_id,
				array(
					array(
						'id'     => 'self',
						'name'   => '本人',
						'kana'   => '',
						'number' => '',
					),
				)
			)
		);
		$this->assertFalse( get_transient( $lock_name ), '保存後に会員ロックを解放する' );
	}
}
