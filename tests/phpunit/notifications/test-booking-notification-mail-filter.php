<?php
/** 通知メールの送信直前フィルターのテスト。 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Notifications;

use ReflectionMethod;
use VKBookingManager\Admin\Email_Log_Repository;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/** @group notifications */
class Booking_Notification_Mail_Filter_Test extends WP_UnitTestCase {
	/**
	 * 送信履歴に変更後の件名を記録する。
	 *
	 * @return void
	 */
	public function test_changed_subject_is_recorded_in_log(): void {
		$settings = new Settings_Repository();
		$original = $settings->get_settings();
		$enabled = $original;
		$enabled['email_log_enabled'] = true;
		$settings->update_settings( $enabled );
		$logs = new Email_Log_Repository();
		$logs->clear_logs();
		$filter = static function ( $mail ) {
			$mail['subject'] = '履歴に残す件名';
			return $mail;
		};
		$capture = static function () { return true; };
		add_filter( 'vkbm_notification_mail', $filter );
		add_filter( 'pre_wp_mail', $capture );
		try {
			$service = new Booking_Notification_Service( $settings, $logs );
			$method = new ReflectionMethod( Booking_Notification_Service::class, 'send_mail' );
			$this->assertTrue( $method->invoke( $service, 'guest@example.com', '元の件名', '元の本文', 'pending_customer', array(), 1, 3, 42 ) );
			$entries = $logs->get_logs();
			$this->assertCount( 1, $entries );
			$this->assertSame( '履歴に残す件名', $entries[0]['subject'] );
		} finally {
			remove_filter( 'vkbm_notification_mail', $filter );
			remove_filter( 'pre_wp_mail', $capture );
			$logs->clear_logs();
			$settings->update_settings( $original );
		}
	}
	/**
	 * 改行を含む件名は送信と履歴の両方で一行にする。
	 *
	 * @return void
	 */
	public function test_subject_newlines_are_replaced_in_mail_and_log(): void {
		$settings = new Settings_Repository();
		$original = $settings->get_settings();
		$enabled = $original;
		$enabled['email_log_enabled'] = true;
		$settings->update_settings( $enabled );
		$logs = new Email_Log_Repository();
		$logs->clear_logs();
		$filter = static function ( $mail ) {
			$mail['subject'] = "一行目\r\n二行目\n三行目";
			return $mail;
		};
		$sent = array();
		$capture = static function ( $result, $args ) use ( &$sent ) {
			$sent[] = $args;
			return true;
		};
		add_filter( 'vkbm_notification_mail', $filter );
		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		try {
			$service = new Booking_Notification_Service( $settings, $logs );
			$method = new ReflectionMethod( Booking_Notification_Service::class, 'send_mail' );
			$this->assertTrue( $method->invoke( $service, 'guest@example.com', '元の件名', '元の本文', 'pending_customer', array(), 1, 3, 42 ) );
			$this->assertCount( 1, $sent );
			$this->assertSame( '一行目  二行目 三行目', $sent[0]['subject'] );
			$entries = $logs->get_logs();
			$this->assertCount( 1, $entries );
			$this->assertSame( '一行目  二行目 三行目', $entries[0]['subject'] );
		} finally {
			remove_filter( 'vkbm_notification_mail', $filter );
			remove_filter( 'pre_wp_mail', $capture, 10 );
			$logs->clear_logs();
			$settings->update_settings( $original );
		}
	}

	/**
	 * 件名・本文の変更と全引数を確認する。
	 *
	 * @return void
	 */
	public function test_filter_changes_mail_and_receives_context(): void {
		$seen = array();
		$filter = static function ( $mail, $type, $booking_id, $payload, $locale ) use ( &$seen ) {
			$seen[] = array( $mail, $type, $booking_id, $payload, $locale );
			return array( 'subject' => '変更後の件名', 'body' => '変更後の本文' );
		};
		$capture = static function ( $result, $args ) use ( &$seen ) {
			$seen[] = $args;
			return true;
		};
		add_filter( 'vkbm_notification_mail', $filter, 10, 5 );
		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		try {
			$this->send_test_mail( array( 'customer_name' => 'テスト' ), 0 );
		} finally {
			remove_filter( 'vkbm_notification_mail', $filter, 10 );
			remove_filter( 'pre_wp_mail', $capture, 10 );
		}
		$this->assertCount( 2, $seen );
		$this->assertSame( array( 'subject' => '元の件名', 'body' => '元の本文' ), $seen[0][0] );
		$this->assertSame( 'guest_verification_customer', $seen[0][1] );
		$this->assertSame( 0, $seen[0][2] );
		$this->assertSame( array( 'customer_name' => 'テスト' ), $seen[0][3] );
		$this->assertSame( get_locale(), $seen[0][4] );
		$this->assertSame( '変更後の件名', $seen[1]['subject'] );
		$this->assertSame( '変更後の本文', $seen[1]['message'] );
	}

	/**
	 * 不正な戻り値や未登録のときに標準文面で送信する。
	 *
	 * @return void
	 */
	public function test_invalid_values_keep_original_mail(): void {
		$sent = array();
		$capture = static function ( $result, $args ) use ( &$sent ) {
			$sent[] = $args;
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		try {
			$this->send_test_mail( array(), 42 );
			foreach ( array( false, array(), array( 'subject' => '  ', 'body' => array() ), array( 'subject' => 1, 'body' => '' ) ) as $invalid ) {
				$filter = static function () use ( $invalid ) { return $invalid; };
				add_filter( 'vkbm_notification_mail', $filter );
				$this->send_test_mail( array(), 42 );
				remove_filter( 'vkbm_notification_mail', $filter );
			}
		} finally {
			remove_filter( 'pre_wp_mail', $capture, 10 );
		}
		$this->assertCount( 5, $sent );
		foreach ( $sent as $mail ) {
			$this->assertSame( '元の件名', $mail['subject'] );
			$this->assertSame( '元の本文', $mail['message'] );
		}
	}

	/**
	 * 共通の送信経路を呼ぶ。
	 *
	 * @param array<string,mixed> $payload 予約内容。
	 * @param int $booking_id 予約 ID。
	 * @return void
	 */
	private function send_test_mail( array $payload, int $booking_id ): void {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method = new ReflectionMethod( Booking_Notification_Service::class, 'send_mail' );
		$this->assertTrue( $method->invoke( $service, 'guest@example.com', '元の件名', '元の本文', 'guest_verification_customer', $payload, 0, 0, $booking_id ) );
	}
}
