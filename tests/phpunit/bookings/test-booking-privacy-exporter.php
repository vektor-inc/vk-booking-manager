<?php
/** 個人データエクスポーターのテスト。 @package VKBookingManager */
declare( strict_types=1 );
namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Bookings\Booking_Privacy_Exporter;
use VKBookingManager\Attendees\Attendee_Roster;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\Common\Customer_Address;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/** @group bookings */
class Booking_Privacy_Exporter_Test extends WP_UnitTestCase {
	/** @var Booking_Privacy_Exporter */
	private $exporter;

	public function set_up(): void {
		parent::set_up();
		$this->exporter = new Booking_Privacy_Exporter();
	}

	private function booking( string $email, int $author = 0 ): int {
		$id = $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_author' => $author,
			)
		);
		update_post_meta( $id, '_vkbm_booking_customer_email', $email );
		return $id;
	}

	/** 予約の抽出条件と出力項目を確認する。 */
	public function test_export_bookings(): void {
		// 条件ごとに予約を作り、期待する item ID と内容を照合する。
		$customer = $this->factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'test@example.com' ) );
		$admin = $this->factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'admin@example.com' ) );
		$cases = array(
			array( 'test_condition_name' => '会員投稿者でメール一致なら対象', 'email' => 'test@example.com', 'author' => $customer, 'anonymized' => null, 'expected' => true ),
			array( 'test_condition_name' => '会員投稿者でもメールが異なれば対象外', 'email' => 'other@example.com', 'author' => $customer, 'anonymized' => null, 'expected' => false ),
			array( 'test_condition_name' => '匿名化印が空文字なら対象', 'email' => 'test@example.com', 'author' => 0, 'anonymized' => '', 'expected' => true ),
			array( 'test_condition_name' => '匿名化済みは対象外', 'email' => 'test@example.com', 'author' => 0, 'anonymized' => '2026-01-01', 'expected' => false ),
			array( 'test_condition_name' => '管理者が投稿者でメールが異なれば対象外', 'email' => 'other@example.com', 'author' => $admin, 'anonymized' => null, 'expected' => false ),
		);
		foreach ( $cases as $case ) {
			$id = $this->booking( $case['email'], $case['author'] );
			if ( null !== $case['anonymized'] ) {
				update_post_meta( $id, '_vkbm_booking_anonymized_at', $case['anonymized'] );
			}
			$result = $this->exporter->export_bookings( 'test@example.com' );
			$this->assertSame( $case['expected'] ? 1 : 0, array_count_values( array_column( $result['data'], 'item_id' ) )[ 'booking-' . $id ] ?? 0, $case['test_condition_name'] );
		}
		$this->assertSame( array(), $this->exporter->export_bookings( 'admin@example.com' )['data'], 'メールが一致しなければ対象にしない' );
		$duplicate = $this->booking( ' TEST@EXAMPLE.COM ' );
		add_post_meta( $duplicate, '_vkbm_booking_customer_email', 'test@example.com' );
		$result = $this->exporter->export_bookings( ' Test@Example.com ' );
		$this->assertSame( 1, array_count_values( array_column( $result['data'], 'item_id' ) )[ 'booking-' . $duplicate ] ?? 0, '同じ予約に一致するメールメタが複数あっても1件' );
		// 出力値と内部メモの非公開を確認する。
		update_post_meta( $id, '_vkbm_booking_internal_note', 'secret' );
		$target = $this->booking( 'test@example.com' );
		foreach ( array( '_vkbm_booking_status' => 'no_show', '_vkbm_booking_service_start' => '2026-12-01 10:00:00', '_vkbm_booking_service_end' => '2026-12-01 11:00:00', '_vkbm_booking_customer_name' => '山田', '_vkbm_booking_customer_tel' => '12345', '_vkbm_booking_customer_address_full' => '東京都', '_vkbm_booking_attendee_name' => '花子', '_vkbm_booking_attendee_number' => 'A1', '_vkbm_booking_note' => 'ご要望' ) as $key => $value ) {
			update_post_meta( $target, $key, $value );
		}
		$menu = $this->factory()->post->create( array( 'post_title' => 'メニューA' ) );
		$staff = $this->factory()->post->create( array( 'post_title' => '担当A' ) );
		update_post_meta( $target, '_vkbm_booking_service_id', $menu );
		update_post_meta( $target, '_vkbm_booking_resource_id', $staff );
		update_post_meta( $target, '_vkbm_booking_custom_fields', array( array( 'id' => 'cf_request', 'label' => 'ご希望', 'type' => 'text', 'value' => '窓際' ) ) );
		$result = $this->exporter->export_bookings( 'test@example.com' );
		$item = array_values( array_filter( $result['data'], static function ( $row ) use ( $target ) { return 'booking-' . $target === $row['item_id']; } ) )[0];
		$this->assertSame( __( 'VK Booking Manager reservations', 'vk-booking-manager' ), $item['group_label'] );
		$values = array_column( $item['data'], 'value', 'name' );
		$this->assertSame( __( 'No-show', 'vk-booking-manager' ), $values[ __( 'Reservation status', 'vk-booking-manager' ) ] );
		$this->assertSame( '窓際', $values['ご希望'] );
		foreach ( array( '2026-12-01 10:00:00', '2026-12-01 11:00:00', '山田', '12345', '東京都', '花子', 'A1', 'ご要望', 'メニューA', '担当A' ) as $value ) {
			$this->assertContains( $value, array_values( $values ) );
		}
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $result ) );
	}

	/** 会員の抽出条件と名簿の分離を確認する。 */
	public function test_export_member(): void {
		// 会員不在と2ページ目の境界を確認する。
		$empty_cases = array(
			array( 'test_condition_name' => '会員がいないメール', 'email' => 'missing@example.com', 'page' => 1 ),
			array( 'test_condition_name' => '2ページ目', 'email' => 'member@example.com', 'page' => 2 ),
		);
		$user = $this->factory()->user->create( array( 'user_email' => 'member@example.com' ) );
		foreach ( $empty_cases as $case ) {
			$result = $this->exporter->export_member( $case['email'], $case['page'] );
			$this->assertSame( array(), $result['data'], $case['test_condition_name'] );
		}
		update_user_meta( $user, Attendee_Roster::get_roster_meta_key(), array(
			array( 'id' => 'a', 'name' => '花子', 'kana' => 'ハナコ', 'number' => 'A1' ),
			array( 'id' => 'b', 'name' => '太郎', 'kana' => 'タロウ', 'number' => 'B2' ),
		) );
		update_user_meta( $user, 'gender', 'female' );
		update_user_meta( $user, 'phone_number', '12345' );
		$result = $this->exporter->export_member( 'member@example.com' );
		$this->assertCount( 3, $result['data'] );
		$this->assertSame( array( 'member-attendee-1', 'member-attendee-2' ), array_column( array_slice( $result['data'], 1 ), 'item_id' ) );
		$this->assertSame( '花子', $result['data'][1]['data'][0]['value'] );
		$this->assertSame( '太郎', $result['data'][2]['data'][0]['value'] );
		$this->assertSame( 'vkbm-member', $result['data'][0]['group_id'] );
		$this->assertSame( __( 'VK Booking Manager member profile', 'vk-booking-manager' ), $result['data'][0]['group_label'] );
		$this->assertSame( __( 'woman', 'vk-booking-manager' ), array_column( $result['data'][0]['data'], 'value', 'name' )[ __( 'Gender', 'vk-booking-manager' ) ] );
		$this->assertStringContainsString( '12345', wp_json_encode( $result ) );

		// 保存された住所は業種に関係なく出力し、空文字と未登録は省略する。
		$address_cases = array(
			array( 'test_condition_name' => '宿泊の会員住所を出力', 'industry' => 'lodging', 'address' => '東京都千代田区1-2-3', 'expected' => array( '東京都千代田区1-2-3' ) ),
			array( 'test_condition_name' => '空の会員住所は行を出さない', 'industry' => 'lodging', 'address' => '', 'expected' => array() ),
			array( 'test_condition_name' => '未登録の会員住所は行を出さない', 'industry' => 'lodging', 'address' => null, 'expected' => array() ),
			array( 'test_condition_name' => '宿泊以外でも保存された会員住所を出力', 'industry' => 'salon', 'address' => '大阪府大阪市4-5-6', 'expected' => array( '大阪府大阪市4-5-6' ) ),
		);
		$original_settings = get_option( Settings_Repository::OPTION_KEY );
		try {
			foreach ( $address_cases as $case ) {
				update_option( Settings_Repository::OPTION_KEY, array( 'industry_preset' => $case['industry'] ) );
				delete_user_meta( $user, Customer_Address::USER_META );
				if ( null !== $case['address'] ) {
					update_user_meta( $user, Customer_Address::USER_META, $case['address'] );
				}
				$result = $this->exporter->export_member( 'member@example.com' );
				$addresses = array_values( array_filter( $result['data'][0]['data'], static function ( $item ) {
					return __( 'Address', 'vk-booking-manager' ) === $item['name'];
				} ) );
				$this->assertSame( $case['expected'], array_column( $addresses, 'value' ), $case['test_condition_name'] );
			}
		} finally {
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
		}
	}

	/** 配列の性別メタでも会員情報の出力を継続する。 */
	public function test_export_member_with_array_gender(): void {
		$user = $this->factory()->user->create( array( 'user_email' => 'array@example.com' ) );
		update_user_meta( $user, 'gender', array( 'female' ) );
		$result = $this->exporter->export_member( 'array@example.com' );
		$this->assertArrayNotHasKey( __( 'Gender', 'vk-booking-manager' ), array_column( $result['data'][0]['data'], 'value', 'name' ) );
	}

	public function test_page_boundary(): void {
		for ( $i = 0; $i < 51; ++$i ) {
			$this->booking( 'page@example.com' );
		}
		$first  = $this->exporter->export_bookings( 'page@example.com', 1 );
		$second = $this->exporter->export_bookings( 'page@example.com', 2 );
		$this->assertCount( 50, $first['data'] );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertTrue( $second['done'] );
	}
}
