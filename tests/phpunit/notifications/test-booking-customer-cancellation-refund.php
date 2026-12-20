<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Notifications;

use VKBookingManager\Bookings\Booking_Customer_Cancellation;
use VKBookingManager\Bookings\Booking_Refund_Summary;
use VKBookingManager\Bookings\My_Bookings_Controller;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * お客様自身のキャンセルで、返金額をキャンセルメール・マイページへ出す流れのテスト。
 *
 * @group notifications
 * @group bookings
 */
class Booking_Customer_Cancellation_Refund_Test extends WP_UnitTestCase {
	private const CUSTOMER_EMAIL = 'customer@example.com';

	private const PROVIDER_EMAIL = 'shop@example.com';

	/**
	 * @var mixed
	 */
	private $original_settings = false;

	/**
	 * @var string
	 */
	private $original_timezone_string = '';

	/**
	 * 起きたことの記録（'dispatch' と、メールの宛先）。順番の確認に使う。
	 *
	 * @var string[]
	 */
	private array $events = array();

	/**
	 * 送ろうとしたメール（pre_wp_mail で受け取る）。
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * @var \Closure|null
	 */
	private ?\Closure $mail_filter = null;

	/**
	 * @var \Closure|null
	 */
	private ?\Closure $dispatch_listener = null;

	/**
	 * @var string
	 */
	private string $original_error_log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->original_settings        = get_option( Settings_Repository::OPTION_KEY, false );
		$this->original_timezone_string = (string) get_option( 'timezone_string', '' );
		update_option( 'timezone_string', 'Asia/Tokyo' );
		update_option(
			Settings_Repository::OPTION_KEY,
			array_merge(
				( new Settings_Repository() )->get_settings(),
				array(
					'provider_email'                         => self::PROVIDER_EMAIL,
					'currency_symbol'                        => '¥',
					'provider_booking_cancel_mode'           => 'hours',
					'provider_booking_cancel_deadline_hours' => 24,
				)
			)
		);

		$this->events      = array();
		$this->mails       = array();
		$this->mail_filter = function ( $pre, $atts ) {
			$this->mails[] = $atts;
			$this->events[] = 'mail:' . $atts['to'];
			return true;
		};
		add_filter( 'pre_wp_mail', $this->mail_filter, 10, 2 );

		// 英語の本文で確かめる（予約の言語が無ければ、この言語のまま組み立てる）。
		switch_to_locale( 'en_US' );
	}

	protected function tearDown(): void {
		restore_previous_locale();
		remove_filter( 'pre_wp_mail', $this->mail_filter, 10 );
		if ( null !== $this->dispatch_listener ) {
			remove_action( 'vkbm_booking_state_changed', $this->dispatch_listener, 10 );
		}
		remove_all_filters( Booking_Refund_Summary::FILTER );
		if ( false === $this->original_settings ) {
			delete_option( Settings_Repository::OPTION_KEY );
		} else {
			update_option( Settings_Repository::OPTION_KEY, $this->original_settings );
		}
		update_option( 'timezone_string', $this->original_timezone_string );
		parent::tearDown();
	}

	/**
	 * 本文に出る文を、いまの言語の翻訳で返す（言語の切り替え方によらず、本文と同じ言語で比べるため）。
	 *
	 * @param string $message 翻訳の元になる英語の文。
	 * @param string ...$args sprintf の引数。
	 * @return string
	 */
	private function t( string $message, string ...$args ): string {
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- テストで本文と同じ翻訳を引く。
		$translated = __( $message, 'vk-booking-manager' );

		return array() === $args ? $translated : vsprintf( $translated, $args );
	}

	/**
	 * 3 日後の確定済みの予約を 1 件作る。
	 *
	 * @param int                  $author_id 投稿者。
	 * @param array<string, mixed> $meta      上書きする予約メタ。
	 * @return int 予約 ID。
	 */
	private function create_booking( int $author_id = 0, array $meta = array() ): int {
		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);
		$values     = array_merge(
			array(
				'_vkbm_booking_service_start'  => wp_date( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS ),
				'_vkbm_booking_service_end'    => wp_date( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS + HOUR_IN_SECONDS ),
				'_vkbm_booking_status'         => 'confirmed',
				'_vkbm_booking_customer_name'  => '山田 太郎',
				'_vkbm_booking_customer_email' => self::CUSTOMER_EMAIL,
			),
			$meta
		);
		foreach ( $values as $key => $value ) {
			update_post_meta( $booking_id, $key, $value );
		}

		return $booking_id;
	}

	/**
	 * 通知サービス付きのキャンセル処理を作る。
	 */
	private function create_cancellation(): Booking_Customer_Cancellation {
		return new Booking_Customer_Cancellation( new Settings_Repository(), new Booking_Notification_Service( new Settings_Repository() ) );
	}

	/**
	 * 予約の状態の変化の通知を受けたことを記録する（決済プラグインが返金するタイミングの代わり）。
	 *
	 * @param callable|null $callback 通知を受けたときに追加で行う処理。
	 */
	private function listen_dispatch( ?callable $callback = null ): void {
		$this->dispatch_listener = function () use ( $callback ) {
			$this->events[] = 'dispatch';
			if ( null !== $callback ) {
				$callback();
			}
		};
		add_action( 'vkbm_booking_state_changed', $this->dispatch_listener, 10, 0 );
	}

	/**
	 * 宛先ごとのメール本文を返す。
	 *
	 * @param string $to 宛先。
	 * @return string 本文。送っていなければ空文字。
	 */
	private function mail_body( string $to ): string {
		foreach ( $this->mails as $mail ) {
			if ( $to === $mail['to'] ) {
				return (string) $mail['message'];
			}
		}

		return '';
	}

	/**
	 * キャンセルの送信順: 外部連携への通知を先に行い、そのあとにキャンセルメールを送る。
	 */
	public function test_cancel_dispatches_before_mail(): void {
		$booking_id = $this->create_booking();
		$this->listen_dispatch();

		$result = $this->create_cancellation()->cancel( $booking_id );

		$this->assertTrue( $result );
		$this->assertSame( array( 'dispatch', 'mail:' . self::CUSTOMER_EMAIL, 'mail:' . self::PROVIDER_EMAIL ), $this->events );
	}

	/**
	 * 通知先が例外を出しても、キャンセルは成立し、メールは両方送る。
	 */
	public function test_cancel_sends_mail_even_if_dispatch_throws(): void {
		$booking_id = $this->create_booking();
		$this->listen_dispatch(
			static function () {
				throw new \RuntimeException( 'other plugin failed' );
			}
		);

		// 例外はエラーログに記録される。テストの出力を汚さないよう、ログの出力先を一時的に捨てる。
		$this->original_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- テスト中だけ、エラーログの出力先を捨てる。
		try {
			$result = $this->create_cancellation()->cancel( $booking_id );
		} finally {
			ini_set( 'error_log', $this->original_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- 元に戻す。
		}

		$this->assertTrue( $result, '例外が出ても成功を返す' );
		$this->assertSame( 'cancelled', get_post_meta( $booking_id, '_vkbm_booking_status', true ), 'キャンセルは成立している' );
		$this->assertSame( array( 'dispatch', 'mail:' . self::CUSTOMER_EMAIL, 'mail:' . self::PROVIDER_EMAIL ), $this->events, 'メールは両方送る' );
	}

	/**
	 * 通知先が返金してから、メールに返金額が載る（返金の結果をメールの組み立て時に読める）。
	 */
	public function test_cancel_mail_includes_refund_decided_during_dispatch(): void {
		$booking_id = $this->create_booking();
		$refund     = null;
		add_filter(
			Booking_Refund_Summary::FILTER,
			static function () use ( &$refund ) {
				return $refund;
			}
		);
		// 通知を受けたときに、決済プラグインが返金額を決める。
		$this->listen_dispatch(
			static function () use ( &$refund ) {
				$refund = array( 'status' => 'partially_refunded', 'amount' => 3000, 'paid' => 10000, 'fee' => 7000, 'currency' => 'jpy', 'refunded_at' => 0 );
			}
		);

		$this->create_cancellation()->cancel( $booking_id );

		$customer_body = $this->mail_body( self::CUSTOMER_EMAIL );
		$this->assertStringContainsString( $this->t( '--- About your refund ---' ) . "\n" . $this->t( 'Refund amount: %s', '¥3,000' ) . "\n" . $this->t( '(Amount paid %1$s - Cancellation fee %2$s)', '¥10,000', '¥7,000' ), $customer_body );
		$provider_body = $this->mail_body( self::PROVIDER_EMAIL );
		$this->assertStringContainsString( $this->t( '--- Refund ---' ) . "\n" . $this->t( 'Scheduled refund: %1$s (Amount paid %2$s, Cancellation fee %3$s%%)', '¥3,000', '¥10,000', '70' ), $provider_body );
	}

	/**
	 * 返金のフィルターが例外を出す。例外のログは出力先を一時的に捨てて、テストの出力を汚さない。
	 *
	 * @param callable $callback 例外を出すフィルターを付けたうえで行う処理。
	 * @return mixed 処理の戻り値。
	 */
	private function run_with_throwing_refund_filter( callable $callback ) {
		add_filter(
			Booking_Refund_Summary::FILTER,
			static function () {
				throw new \RuntimeException( 'payment-id pi_secret' );
			}
		);

		$this->original_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- テスト中だけ、エラーログの出力先を捨てる。
		try {
			return $callback();
		} finally {
			ini_set( 'error_log', $this->original_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- 元に戻す。
		}
	}

	/**
	 * 返金のフィルターが例外を出しても、キャンセルは成立し、お客様宛て・店舗宛ての 2 通を返金ブロックなしで送る。
	 */
	public function test_cancel_sends_mail_even_if_refund_filter_throws(): void {
		$booking_id = $this->create_booking();

		$result = $this->run_with_throwing_refund_filter(
			function () use ( $booking_id ) {
				return $this->create_cancellation()->cancel( $booking_id );
			}
		);

		$this->assertTrue( $result, '例外が出ても成功を返す' );
		$this->assertSame( 'cancelled', get_post_meta( $booking_id, '_vkbm_booking_status', true ) );
		$this->assertSame( array( 'mail:' . self::CUSTOMER_EMAIL, 'mail:' . self::PROVIDER_EMAIL ), $this->events, 'メールは両方送る' );
		$this->assertStringNotContainsString( $this->t( '--- About your refund ---' ), $this->mail_body( self::CUSTOMER_EMAIL ) );
		$this->assertStringNotContainsString( $this->t( '--- Refund ---' ), $this->mail_body( self::PROVIDER_EMAIL ) );
	}

	/**
	 * 返金のフィルターが例外を出しても、マイページの一覧は返り、refund は null。
	 */
	public function test_get_bookings_refund_filter_throws(): void {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );
		$cancelled_id = $this->create_booking( $user_id, array( '_vkbm_booking_status' => 'cancelled' ) );

		$response = $this->run_with_throwing_refund_filter(
			static function () {
				return ( new My_Bookings_Controller( new Settings_Repository() ) )->get_bookings( new WP_REST_Request( 'GET', '/vkbm/v1/my-bookings' ) );
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$items = array_column( $response->get_data(), null, 'id' );
		$this->assertArrayHasKey( $cancelled_id, $items );
		$this->assertNull( $items[ $cancelled_id ]['refund'] );
		wp_set_current_user( 0 );
	}

	/**
	 * メール本文の返金ブロックの位置と、値が無いとき・不正なときに出ないこと。
	 */
	public function test_handle_customer_cancellation(): void {
		$policy = array( 'provider_cancellation_policy' => '当日のキャンセルは 70% を頂戴します。' );
		update_option( Settings_Repository::OPTION_KEY, array_merge( get_option( Settings_Repository::OPTION_KEY ), $policy ) );

		$valid = array( 'status' => 'refunded', 'amount' => 10000, 'paid' => 10000, 'fee' => 0, 'currency' => 'jpy', 'refunded_at' => 0 );

		$test_cases = array(
			array(
				'test_condition_name' => '全額返金 => 両方のメールに返金のブロック',
				'filter_value'        => $valid,
				'expected_block'      => true,
				'expected_customer'   => array( 'Refund amount: %s (full refund)', '¥10,000' ),
				'expected_provider'   => array( 'Scheduled refund: %1$s (Amount paid %2$s, Cancellation fee %3$s%%)', '¥10,000', '¥10,000', '0' ),
			),
			array(
				'test_condition_name' => '誰も値を返さない => 返金のブロックを出さない',
				'filter_value'        => null,
				'expected_block'      => false,
			),
			array(
				'test_condition_name' => '知らない status => 返金のブロックを出さない',
				'filter_value'        => array_merge( $valid, array( 'status' => 'unknown' ) ),
				'expected_block'      => false,
			),
			array(
				'test_condition_name' => '負の金額 => 返金のブロックを出さない',
				'filter_value'        => array_merge( $valid, array( 'amount' => -1 ) ),
				'expected_block'      => false,
			),
			array(
				'test_condition_name' => '通貨が jpy 以外 => 返金のブロックを出さない',
				'filter_value'        => array_merge( $valid, array( 'currency' => 'usd' ) ),
				'expected_block'      => false,
			),
			array(
				'test_condition_name' => '配列でない => 返金のブロックを出さない',
				'filter_value'        => 'refunded',
				'expected_block'      => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->mails = array();
			remove_all_filters( Booking_Refund_Summary::FILTER );
			add_filter(
				Booking_Refund_Summary::FILTER,
				static function () use ( $case ) {
					return $case['filter_value'];
				}
			);
			$booking_id = $this->create_booking( 0, array( '_vkbm_booking_status' => 'cancelled' ) );

			( new Booking_Notification_Service( new Settings_Repository() ) )->handle_customer_cancellation( $booking_id );

			$customer_body = $this->mail_body( self::CUSTOMER_EMAIL );
			$provider_body = $this->mail_body( self::PROVIDER_EMAIL );
			$this->assertNotSame( '', $customer_body, $case['test_condition_name'] . '（お客様宛てを送る）' );
			$this->assertNotSame( '', $provider_body, $case['test_condition_name'] . '（店舗宛てを送る）' );

			if ( ! $case['expected_block'] ) {
				$this->assertStringNotContainsString( $this->t( '--- About your refund ---' ), $customer_body, $case['test_condition_name'] );
				$this->assertStringNotContainsString( $this->t( '--- Refund ---' ), $provider_body, $case['test_condition_name'] );
				continue;
			}

			$this->assertStringContainsString( $this->t( ...$case['expected_customer'] ), $customer_body, $case['test_condition_name'] );
			$this->assertStringContainsString( $this->t( ...$case['expected_provider'] ), $provider_body, $case['test_condition_name'] );

			// お客様宛て: 予約情報の後ろ、キャンセルポリシーの前。
			$position_info   = strpos( $customer_body, $this->t( '--- Reservation information ---' ) );
			$position_refund = strpos( $customer_body, $this->t( '--- About your refund ---' ) );
			$position_policy = strpos( $customer_body, $this->t( '--- Cancellation Policy ---' ) );
			$this->assertTrue( $position_info < $position_refund && $position_refund < $position_policy, $case['test_condition_name'] . '（お客様宛ての位置）' );

			// 店舗宛て: 予約情報の後ろ、お客様情報の前。
			$position_info     = strpos( $provider_body, $this->t( '--- Reservation information ---' ) );
			$position_refund   = strpos( $provider_body, $this->t( '--- Refund ---' ) );
			$position_customer = strpos( $provider_body, $this->t( '--- Customer information ---' ) );
			$this->assertTrue( $position_info < $position_refund && $position_refund < $position_customer, $case['test_condition_name'] . '（店舗宛ての位置）' );
		}
	}

	/**
	 * 予約時の言語でお客様宛てを組み立て、店舗宛てはサイトの言語のままにする。
	 */
	public function test_handle_customer_cancellation_uses_booking_locale(): void {
		// サイトを日本語にして、予約は英語で受けた状態にする（予約時の言語はテスト環境で使える en_US を使う）。
		$this->assertTrue( switch_to_locale( 'ja_JP' ), 'サイトの言語を日本語に切り替えられる' );

		$locales = array();
		add_filter(
			Booking_Refund_Summary::FILTER,
			static function () use ( &$locales ) {
				$locales[] = determine_locale();
				return array( 'status' => 'partially_refunded', 'amount' => 3000, 'paid' => 10000, 'fee' => 7000, 'currency' => 'jpy', 'refunded_at' => 0 );
			}
		);
		$booking_id = $this->create_booking( 0, array( '_vkbm_booking_status' => 'cancelled', '_vkbm_booking_locale' => 'en_US' ) );

		try {
			( new Booking_Notification_Service( new Settings_Repository() ) )->handle_customer_cancellation( $booking_id );
			$locale_after = determine_locale();
		} finally {
			restore_previous_locale();
		}

		$this->assertSame( array( 'en_US', 'ja_JP' ), $locales, '返金の内容は、お客様宛ては予約時の言語・店舗宛てはサイトの言語で取得する' );
		$this->assertStringContainsString( $this->t( '--- About your refund ---' ), $this->mail_body( self::CUSTOMER_EMAIL ), 'お客様宛てに返金のブロックがある' );
		$this->assertSame( 'ja_JP', $locale_after, '組み立てたあと、サイトの言語へ戻る' );
	}

	/**
	 * マイページの一覧: キャンセル済みの予約だけ refund を載せ、値が無ければ null。
	 */
	public function test_get_bookings_refund(): void {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		$cancelled_id = $this->create_booking( $user_id, array( '_vkbm_booking_status' => 'cancelled' ) );
		$confirmed_id = $this->create_booking( $user_id );

		$fetch = function (): array {
			$request  = new WP_REST_Request( 'GET', '/vkbm/v1/my-bookings' );
			$response = ( new My_Bookings_Controller( new Settings_Repository() ) )->get_bookings( $request );
			$by_id    = array();
			foreach ( $response->get_data() as $item ) {
				$by_id[ $item['id'] ] = $item;
			}
			return $by_id;
		};

		// 誰も値を返さない: refund は null。
		$items = $fetch();
		$this->assertArrayHasKey( 'refund', $items[ $cancelled_id ] );
		$this->assertNull( $items[ $cancelled_id ]['refund'], '誰も値を返さない => null' );

		// 値を返す: キャンセル済みの予約だけに status と amount を載せる。取得先は my_bookings。
		$contexts = array();
		add_filter(
			Booking_Refund_Summary::FILTER,
			static function ( $value, $id, $context ) use ( &$contexts ) {
				$contexts[] = $context;
				return array( 'status' => 'partially_refunded', 'amount' => 3000, 'paid' => 10000, 'fee' => 7000, 'currency' => 'jpy', 'refunded_at' => 0 );
			},
			10,
			3
		);
		$items = $fetch();
		$this->assertSame( array( 'status' => 'partially_refunded', 'amount' => 3000 ), $items[ $cancelled_id ]['refund'], 'キャンセル済み => 返金の内容' );
		$this->assertNull( $items[ $confirmed_id ]['refund'], 'キャンセル済みでない予約 => null' );
		$this->assertSame( array( 'my_bookings' ), array_unique( $contexts ), '取得先は my_bookings' );

		// 不正な値は載せない。
		remove_all_filters( Booking_Refund_Summary::FILTER );
		add_filter(
			Booking_Refund_Summary::FILTER,
			static function () {
				return array( 'status' => 'partially_refunded', 'amount' => -3000, 'currency' => 'jpy' );
			}
		);
		$items = $fetch();
		$this->assertNull( $items[ $cancelled_id ]['refund'], '不正な値 => null' );

		wp_set_current_user( 0 );
	}
}
