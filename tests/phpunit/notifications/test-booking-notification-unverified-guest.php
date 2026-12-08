<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Notifications;

use VKBookingManager\Bookings\Booking_Source;
use VKBookingManager\Common\Attendee_Name;
use VKBookingManager\Common\Booking_Custom_Fields;
use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/**
 * メールアドレスを確認していないゲスト予約の、お客様宛てメールの本文のテスト。
 *
 * 確定するまでは、お名前・ご利用になる方・ご要望・追加項目を載せず、呼びかけを「お客様」にする。
 *
 * @group notifications
 * @group guest-booking
 */
class Booking_Notification_Unverified_Guest_Test extends WP_UnitTestCase {

	private const NAME     = 'ゲスト太郎ZZ';
	private const ATTENDEE = '利用者花子ZZ';
	private const MEMO     = '備考の文面ZZ http://example.invalid/x';
	private const FIELD    = '追加項目の回答ZZ';
	private const MENU     = 'テストメニューYY';
	private const PRICE    = 12345;

	/**
	 * @var mixed
	 */
	private $original_settings = false;

	/**
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * @var \Closure|null
	 */
	private ?\Closure $mail_filter = null;

	protected function setUp(): void {
		parent::setUp();
		$this->original_settings = get_option( Settings_Repository::OPTION_KEY, false );
		$this->mails             = array();
		$this->mail_filter       = function ( $pre, $atts ) {
			$this->mails[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $this->mail_filter, 10, 2 );

		$repository = new Settings_Repository();
		update_option(
			Settings_Repository::OPTION_KEY,
			array_merge(
				$repository->get_settings(),
				array(
					'reservation_page_url'       => home_url( '/reserve/' ),
					'provider_email'             => 'shop@example.com',
					'booking_attendee_name_mode' => 'optional',
				)
			)
		);
	}

	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', $this->mail_filter, 10 );
		if ( false === $this->original_settings ) {
			delete_option( Settings_Repository::OPTION_KEY );
		} else {
			update_option( Settings_Repository::OPTION_KEY, $this->original_settings );
		}
		parent::tearDown();
	}

	/**
	 * 予約を 1 件作る。
	 *
	 * @param string|null $source      予約の出どころ。null なら会員の予約。
	 * @param string      $status      予約ステータス。
	 * @param bool        $verified_at メールの持ち主が確認した日時を保存するか。
	 * @return int 予約 ID。
	 */
	private function create_booking( ?string $source, string $status, bool $verified_at ): int {
		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_author' => 0,
			)
		);
		$menu_id    = (int) $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => self::MENU,
			)
		);
		$values     = array(
			'_vkbm_booking_service_id'         => $menu_id,
			'_vkbm_booking_service_base_price' => self::PRICE,
			'_vkbm_booking_service_start'      => wp_date( 'Y-m-d H:i:s', $this->start_timestamp() ),
			'_vkbm_booking_service_end'        => wp_date( 'Y-m-d H:i:s', $this->start_timestamp() + HOUR_IN_SECONDS ),
			'_vkbm_booking_status'             => $status,
			'_vkbm_booking_customer_name'      => self::NAME,
			'_vkbm_booking_customer_email'     => 'guest@example.com',
			'_vkbm_booking_note'               => self::MEMO,
			Attendee_Name::META_KEY            => self::ATTENDEE,
		);
		foreach ( $values as $key => $value ) {
			update_post_meta( $booking_id, $key, $value );
		}
		update_post_meta(
			$booking_id,
			Booking_Custom_Fields::META_KEY,
			array(
				array(
					'id'    => 'cf_abc1',
					'label' => 'Extra',
					'type'  => 'text',
					'value' => self::FIELD,
				),
			)
		);
		if ( null !== $source ) {
			update_post_meta( $booking_id, Booking_Source::META_KEY, $source );
		}
		if ( $verified_at ) {
			update_post_meta( $booking_id, Booking_Source::META_GUEST_VERIFIED_AT, gmdate( 'Y-m-d H:i:s' ) );
		}

		return $booking_id;
	}

	/**
	 * テストの予約の開始時刻（3日後の正時）。
	 *
	 * @return int タイムスタンプ。
	 */
	private function start_timestamp(): int {
		return (int) strtotime( wp_date( 'Y-m-d H:00:00', time() + 3 * DAY_IN_SECONDS ) );
	}

	/**
	 * お客様宛てのメールの本文を返す。
	 *
	 * @return string 本文。送っていなければ空文字。
	 */
	private function customer_mail_body(): string {
		foreach ( $this->mails as $mail ) {
			if ( 'guest@example.com' === $mail['to'] ) {
				return (string) $mail['message'];
			}
		}

		return '';
	}

	/**
	 * 未確認のゲスト予約は、確定するまでのお客様宛てメールに自由入力を載せない。確定メール・確認済み・会員は従来どおり載せる。
	 */
	public function test_render_customer_body(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '未確認のゲスト予約の仮予約受付メール => 自由入力を載せず「お客様」と呼びかける',
				'source'              => Booking_Source::VALUE_GUEST,
				'status'              => 'pending',
				'verified_at'         => false,
				'method'              => 'handle_pending_creation',
				'expected'            => false,
				'privacy_note'        => true,
			),
			array(
				'test_condition_name' => '未確認のゲスト予約の確定前のキャンセルメール => 自由入力を載せない',
				'source'              => Booking_Source::VALUE_GUEST,
				'status'              => 'cancelled',
				'verified_at'         => false,
				'method'              => 'handle_customer_cancellation',
				'expected'            => false,
			),
			array(
				'test_condition_name' => '未確認のゲスト予約を店舗が確定したあとの確定メール => 自由入力を載せる',
				'source'              => Booking_Source::VALUE_GUEST,
				'status'              => 'confirmed',
				'verified_at'         => false,
				'method'              => 'handle_confirmed_creation',
				'expected'            => true,
			),
			array(
				'test_condition_name' => '確認済みのゲスト予約（確認リンクが必要な設定）の仮予約受付メール => 従来どおり載せる',
				'source'              => Booking_Source::VALUE_GUEST,
				'status'              => 'pending',
				'verified_at'         => true,
				'method'              => 'handle_pending_creation',
				'expected'            => true,
			),
			array(
				'test_condition_name' => '会員の予約の仮予約受付メール => 従来どおり載せる',
				'source'              => null,
				'status'              => 'pending',
				'verified_at'         => false,
				'method'              => 'handle_pending_creation',
				'expected'            => true,
			),
		);

		$salutation_customer = __( 'Dear customer,', 'vk-booking-manager' );

		foreach ( $test_cases as $case ) {
			$this->mails = array();
			$booking_id  = $this->create_booking( $case['source'], $case['status'], $case['verified_at'] );

			( new Booking_Notification_Service( new Settings_Repository() ) )->{$case['method']}( $booking_id );

			$body = $this->customer_mail_body();
			$this->assertNotSame( '', $body, $case['test_condition_name'] . '（メールを送る）' );
			// 予約内容（メニュー名・日時・料金）は、自由入力を載せない場合も具体値で載せる。
			$this->assertStringContainsString( self::MENU, $body, $case['test_condition_name'] . '（メニュー名を載せる）' );
			$this->assertStringContainsString( wp_date( (string) get_option( 'date_format' ), $this->start_timestamp() ), $body, $case['test_condition_name'] . '（日付を載せる）' );
			$this->assertStringContainsString( wp_date( (string) get_option( 'time_format' ), $this->start_timestamp() ), $body, $case['test_condition_name'] . '（時刻を載せる）' );
			$this->assertStringContainsString( VKBM_Helper::format_currency( self::PRICE ), $body, $case['test_condition_name'] . '（料金を載せる）' );

			// 「入力内容を載せていない」旨の一文は、未確認の仮予約メールだけに出す。
			$privacy_note = __( 'The name, requests and other details you entered when applying are not included in this email. They will appear in the email we send once your reservation is confirmed.', 'vk-booking-manager' );
			if ( ! empty( $case['privacy_note'] ) ) {
				$this->assertStringContainsString( $privacy_note, $body, $case['test_condition_name'] . '（入力内容を載せていない旨の一文を出す）' );
			} else {
				$this->assertStringNotContainsString( $privacy_note, $body, $case['test_condition_name'] . '（入力内容を載せていない旨の一文を出さない）' );
			}

			foreach ( array( self::NAME, self::ATTENDEE, self::MEMO, self::FIELD ) as $input ) {
				if ( $case['expected'] ) {
					$this->assertStringContainsString( $input, $body, $case['test_condition_name'] . '（' . $input . ' を載せる）' );
				} else {
					$this->assertStringNotContainsString( $input, $body, $case['test_condition_name'] . '（' . $input . ' を載せない）' );
				}
			}
			$first_line = strtok( $body, "\n" );
			$this->assertSame( ! $case['expected'], $salutation_customer === $first_line, $case['test_condition_name'] . '（呼びかけ行が「お客様」か）' );
			$this->assertStringNotContainsString( 'お客様 様', $body, $case['test_condition_name'] . '（「お客様 様」にならない）' );
		}
	}
}
