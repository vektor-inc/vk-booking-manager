<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Notifications;

use ReflectionMethod;
use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Bookings\Lodging_Booking;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\ProviderSettings\Email_Guidance;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/**
 * @group notifications
 */
class Booking_Notification_Service_Test extends WP_UnitTestCase {
	/**
	 * init 前は翻訳を読み込まず、init 後は日本語の実行間隔名を登録する。
	 *
	 * @return void
	 */
	public function test_register_cron_schedules_translation_timing(): void {
		$domain            = 'vk-booking-manager';
		$original_action   = $GLOBALS['wp_actions']['init'] ?? null;
		$original_l10n     = $GLOBALS['l10n'][ $domain ] ?? null;
		$original_unload   = $GLOBALS['l10n_unloaded'][ $domain ] ?? null;
		$translations      = 0;
		$watch_translation = static function ( $translation, $text, $text_domain ) use ( &$translations ) {
			if ( 'Every 15 Minutes' === $text && 'vk-booking-manager' === $text_domain ) {
				++$translations;
			}
			return $translation;
		};
		$switched          = switch_to_locale( 'ja_JP' );
		$this->assertTrue( $switched, '日本語のロケールを使えること' );
		add_filter( 'gettext', $watch_translation, 10, 3 );

		try {
			// 起動前の状態を作り、翻訳関数もテキストドメインも触れないことを確かめる。
			unset( $GLOBALS['wp_actions']['init'], $GLOBALS['l10n'][ $domain ], $GLOBALS['l10n_unloaded'][ $domain ] );
			$service = new Booking_Notification_Service( new Settings_Repository() );
			$before  = $service->register_cron_schedules( array() );
			$this->assertSame( 'Every 15 Minutes', $before['vkbm_quarter_hour']['display'] );
			$this->assertSame( 900, $before['vkbm_quarter_hour']['interval'] );
			$this->assertSame( 0, $translations, 'init 前は翻訳関数を呼ばないこと' );
			$this->assertFalse( is_textdomain_loaded( $domain ), 'init 前は翻訳を読み込まないこと' );

			// init 後はサイトの日本語訳を表示する。
			$GLOBALS['wp_actions']['init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- init 前後の動作を検証し、finally で戻す。
			$this->assertTrue( load_textdomain( $domain, dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo' ) );
			$after = $service->register_cron_schedules( array() );
			$this->assertSame( '15分ごと', $after['vkbm_quarter_hour']['display'] );
			$this->assertSame( 900, $after['vkbm_quarter_hour']['interval'] );
			$this->assertSame( 1, $translations, 'init 後は翻訳関数を呼ぶこと' );
		} finally {
			remove_filter( 'gettext', $watch_translation, 10 );
			if ( null === $original_action ) {
				unset( $GLOBALS['wp_actions']['init'] );
			} else {
				$GLOBALS['wp_actions']['init'] = $original_action; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の値へ戻す。
			}
			if ( null === $original_l10n ) {
				unset( $GLOBALS['l10n'][ $domain ] );
			} else {
				$GLOBALS['l10n'][ $domain ] = $original_l10n; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の翻訳状態へ戻す。
			}
			if ( null === $original_unload ) {
				unset( $GLOBALS['l10n_unloaded'][ $domain ] );
			} else {
				$GLOBALS['l10n_unloaded'][ $domain ] = $original_unload; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress 本体のグローバル変数を戻す。
			}
			restore_previous_locale();
		}
	}
	/**
	 * お客様向け本文だけに予約言語のポリシーを使う。
	 *
	 * @return void
	 */
	public function test_customer_policy_uses_booking_locale_and_provider_uses_base(): void {
		$base = '基本ポリシー';
		update_option( Settings_Repository::OPTION_KEY, array( 'provider_cancellation_policy' => $base ) );
		update_option( \VKBookingManager\Multilingual\Multilingual_Labels::OPTION_KEY, array( 'en_US' => array( 'provider_cancellation_policy' => 'English policy' ) ) );
		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $booking_id, '_vkbm_booking_service_start', '2026-10-10 15:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', '2026-10-10 16:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		update_post_meta( $booking_id, '_vkbm_booking_locale', 'en_US' );
		$service         = new Booking_Notification_Service( new Settings_Repository() );
		$payload_method  = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$customer_method = new ReflectionMethod( Booking_Notification_Service::class, 'render_customer_body' );
		$provider_method = new ReflectionMethod( Booking_Notification_Service::class, 'render_provider_body' );
		$payload         = $payload_method->invoke( $service, $booking_id );
		$switched        = switch_to_locale( 'ja_JP' );
		$locale_method   = new ReflectionMethod( Booking_Notification_Service::class, 'with_booking_locale' );
		$this->assertSame(
			'English policy',
			$locale_method->invoke(
				$service,
				$booking_id,
				function () use ( $customer_method, $service, $payload ): string {
					$body = $customer_method->invoke( $service, $payload, 'lead' );
					$this->assertStringContainsString( 'English policy', $body );
					return 'English policy';
				}
			)
		);
		$this->assertStringContainsString( $base, $provider_method->invoke( $service, $payload, 'confirmed' ) );
		update_post_meta( $booking_id, '_vkbm_booking_customer_email', 'customer@example.com' );
		update_post_meta( $booking_id, '_vkbm_booking_customer_name', 'Test customer' );
		$mail = array();
		$capture = static function ( $result, $args ) use ( &$mail ) {
			$mail[] = $args;
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		try {
			$dispatch = new ReflectionMethod( Booking_Notification_Service::class, 'dispatch_notification' );
			$dispatch->invoke( $service, 'confirmed_customer', $booking_id, 1 );
			$reminder = new ReflectionMethod( Booking_Notification_Service::class, 'send_customer_reminder' );
			$this->assertTrue( $reminder->invoke( $service, $booking_id, 24 ) );
		} finally {
			remove_filter( 'pre_wp_mail', $capture, 10 );
		}
		$this->assertCount( 2, $mail );
		$this->assertStringContainsString( 'English policy', $mail[0]['message'] );
		$this->assertStringContainsString( 'English policy', $mail[1]['message'] );

		$this->assertSame( 'ja_JP', determine_locale() );
		if ( $switched ) {
			restore_previous_locale();
		}
		delete_option( \VKBookingManager\Multilingual\Multilingual_Labels::OPTION_KEY );
	}

	/** @var string */
	private $original_date_format = '';

	/** @var string */
	private $original_time_format = '';

	/** @var string */
	private $original_timezone_string = '';

	/** @var string */
	private $original_admin_email = '';

	protected function setUp(): void {
		parent::setUp();

		// テスト終了時に戻せるよう、現在の日時関連設定を保持する。
		$this->original_date_format     = (string) get_option( 'date_format' );
		$this->original_time_format     = (string) get_option( 'time_format' );
		$this->original_timezone_string = (string) get_option( 'timezone_string' );
		$this->original_admin_email     = (string) get_option( 'admin_email' );

		update_option( 'timezone_string', 'Asia/Tokyo' );
	}

	protected function tearDown(): void {
		update_option( 'date_format', $this->original_date_format );
		update_option( 'time_format', $this->original_time_format );
		update_option( 'timezone_string', $this->original_timezone_string );
		update_option( 'admin_email', $this->original_admin_email );

		parent::tearDown();
	}

	public function test_format_datetime_with_weekday(): void {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method  = new ReflectionMethod( Booking_Notification_Service::class, 'format_datetime_with_weekday' );
		$method->setAccessible( true );

		$test_cases = array(
			array(
				'test_condition_name' => '未指定の時はデフォルトフォーマットで整形される',
				'conditions'          => array(
					'locale'      => 'ja_JP',
					'date_format' => '',
					'time_format' => '',
					'input'       => '2026-02-26 12:30:00',
				),
				'expected'            => '2026-02-26 (木) 12:30',
			),
			array(
				'test_condition_name' => '年月日 時分 表記の時は設定フォーマットで整形される',
				'conditions'          => array(
					'locale'      => 'ja_JP',
					'date_format' => 'Y年n月j日',
					'time_format' => 'H:i',
					'input'       => '2026-02-26 12:30:00',
				),
				'expected'            => '2026年2月26日 (木) 12:30',
			),
			array(
				'test_condition_name' => 'en_US の時は英語の曜日短縮表記で整形される',
				'conditions'          => array(
					'locale'      => 'en_US',
					'date_format' => 'Y-m-d',
					'time_format' => 'H:i',
					'input'       => '2026-02-26 12:30:00',
				),
				'expected'            => '2026-02-26 (Thu) 12:30',
			),
		);

		foreach ( $test_cases as $case ) {
			$locale   = (string) ( $case['conditions']['locale'] ?? '' );
			$switched = false;
			if ( '' !== $locale ) {
				$current_locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
				if ( $current_locale !== $locale ) {
					$switched = switch_to_locale( $locale );
					if ( ! $switched ) {
						$this->markTestSkipped( 'Required locale not available: ' . $locale . ' / ' . $case['test_condition_name'] );
					}
				}
			}

			try {
				update_option( 'date_format', $case['conditions']['date_format'] );
				update_option( 'time_format', $case['conditions']['time_format'] );

				$actual = (string) $method->invoke( $service, $case['conditions']['input'] );
				$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}
	}

	public function test_format_reservation_datetime_range(): void {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method  = new ReflectionMethod( Booking_Notification_Service::class, 'format_reservation_datetime_range' );
		$method->setAccessible( true );

		$test_cases = array(
			array(
				'test_condition_name' => '同日の場合は終了側を時刻のみで表示する',
				'conditions'          => array(
					'locale'      => 'ja_JP',
					'date_format' => 'Y年n月j日',
					'time_format' => 'H:i',
					'start'       => '2026-02-26 12:30:00',
					'end'         => '2026-02-26 14:40:00',
				),
				'expected'            => '2026年2月26日 (木) 12:30 - 14:40',
			),
			array(
				'test_condition_name' => '日付をまたぐ場合は終了側も年月日と曜日を表示する',
				'conditions'          => array(
					'locale'      => 'ja_JP',
					'date_format' => 'Y年n月j日',
					'time_format' => 'H:i',
					'start'       => '2026-02-26 23:30:00',
					'end'         => '2026-02-27 00:40:00',
				),
				'expected'            => '2026年2月26日 (木) 23:30 - 2026年2月27日 (金) 00:40',
			),
			array(
				'test_condition_name' => '開始または終了が未指定の場合は Not set を返す',
				'conditions'          => array(
					'locale'      => 'ja_JP',
					'date_format' => 'Y年n月j日',
					'time_format' => 'H:i',
					'start'       => '',
					'end'         => '2026-02-27 00:40:00',
				),
				'expected'            => __( 'Not set', 'vk-booking-manager' ),
			),
		);

		foreach ( $test_cases as $case ) {
			$locale   = (string) ( $case['conditions']['locale'] ?? '' );
			$switched = false;
			if ( '' !== $locale ) {
				$current_locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
				if ( $current_locale !== $locale ) {
					$switched = switch_to_locale( $locale );
					if ( ! $switched ) {
						$this->markTestSkipped( 'Required locale not available: ' . $locale . ' / ' . $case['test_condition_name'] );
					}
				}
			}

			try {
				update_option( 'date_format', $case['conditions']['date_format'] );
				update_option( 'time_format', $case['conditions']['time_format'] );

				$actual = (string) $method->invoke( $service, $case['conditions']['start'], $case['conditions']['end'] );
				$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}
	}

	/**
	 * 通知タイプごとの送信者ヘッダー情報が期待どおりに返ることを検証します。
	 */
	public function test_get_mail_header(): void {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method  = new ReflectionMethod( Booking_Notification_Service::class, 'get_mail_header' );
		$method->setAccessible( true );

		$test_cases = array(
			array(
				'test_condition_name' => 'ユーザー向けメールは provider_name を優先し Reply-To に provider_email を設定する',
				'admin_email'         => 'admin@example.com',
				'type'                => 'pending_customer',
				'payload'             => array(
					'provider_name'       => 'Sample Provider',
					'provider_email'      => 'provider@example.com',
					'site_name'           => 'Sample Site',
					'booking_author_name' => '予約 太郎',
					'customer_email'      => 'customer@example.com',
				),
				'expected'            => array(
					'name'     => 'Sample Provider',
					'mail'     => 'sender@example.com',
					'reply_to' => 'provider@example.com',
				),
			),
			array(
				'test_condition_name' => 'ユーザー向けメールで provider_name が空の場合はサイト名にフォールバックし provider_email が空なら Reply-To は空',
				'admin_email'         => 'admin@example.com',
				'type'                => 'pending_customer',
				'payload'             => array(
					'provider_name'       => '',
					'provider_email'      => '',
					'site_name'           => 'Sample Site',
					'booking_author_name' => '予約 太郎',
					'customer_email'      => 'customer@example.com',
				),
				'expected'            => array(
					'name'     => 'Sample Site',
					'mail'     => 'sender@example.com',
					'reply_to' => '',
				),
			),
			array(
				'test_condition_name' => '施設向けメールは予約者名を From 名にし Reply-To に顧客メールを設定',
				'admin_email'         => 'admin@example.com',
				'type'                => 'pending_provider',
				'payload'             => array(
					'provider_name'       => 'Sample Provider',
					'provider_email'      => 'provider@example.com',
					'site_name'           => 'Sample Site',
					'booking_author_name' => '予約 太郎',
					'customer_email'      => 'customer@example.com',
				),
				'expected'            => array(
					'name'     => '予約 太郎',
					'mail'     => 'sender@example.com',
					'reply_to' => 'customer@example.com',
				),
			),
			array(
				'test_condition_name' => '施設向けメールで予約者名が空の場合は provider_name を From 名にフォールバック',
				'admin_email'         => 'admin@example.com',
				'type'                => 'confirmed_provider',
				'payload'             => array(
					'provider_name'       => 'Sample Provider',
					'provider_email'      => 'provider@example.com',
					'site_name'           => 'Sample Site',
					'booking_author_name' => '',
					'customer_email'      => 'customer@example.com',
				),
				'expected'            => array(
					'name'     => 'Sample Provider',
					'mail'     => 'sender@example.com',
					'reply_to' => 'customer@example.com',
				),
			),
			array(
				'test_condition_name' => '施設向けメールで顧客メールが不正な場合は Reply-To を空にする',
				'admin_email'         => 'admin@example.com',
				'type'                => 'cancelled_provider',
				'payload'             => array(
					'provider_name'       => 'Sample Provider',
					'provider_email'      => 'provider@example.com',
					'site_name'           => 'Sample Site',
					'booking_author_name' => '予約 太郎',
					'customer_email'      => 'not-an-email',
				),
				'expected'            => array(
					'name'     => '予約 太郎',
					'mail'     => 'sender@example.com',
					'reply_to' => '',
				),
			),
			array(
				'test_condition_name' => 'reminder_customer もユーザー向け経路として扱われ Reply-To に provider_email を設定する',
				'admin_email'         => 'admin@example.com',
				'type'                => 'reminder_customer',
				'payload'             => array(
					'provider_name'       => 'Sample Provider',
					'provider_email'      => 'provider@example.com',
					'site_name'           => 'Sample Site',
					'booking_author_name' => '予約 太郎',
					'customer_email'      => 'customer@example.com',
				),
				'expected'            => array(
					'name'     => 'Sample Provider',
					'mail'     => 'sender@example.com',
					'reply_to' => 'provider@example.com',
				),
			),
		);

		foreach ( $test_cases as $case ) {
			update_option( 'admin_email', $case['admin_email'] );
			update_option( Settings_Repository::OPTION_KEY, array( 'mail_from_email' => 'sender@example.com' ) );
			$actual = $method->invoke( $service, $case['type'], $case['payload'] );
			$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
		}
	}

	/**
	 * メールヘッダー表示名の CR/LF が除去されることを検証します。
	 */
	public function test_sanitize_mail_header_name(): void {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method  = new ReflectionMethod( Booking_Notification_Service::class, 'sanitize_mail_header_name' );
		$method->setAccessible( true );

		$actual = (string) $method->invoke( $service, "Sample Name\r\nBcc: attacker@example.com" );
		$this->assertSame( 'Sample Name Bcc: attacker@example.com', $actual );

		$actual_with_tags = (string) $method->invoke( $service, "<b>店舗名</b>\t" );
		$this->assertSame( '店舗名', $actual_with_tags );
	}

	/**
	 * get_reservation_information_lines: 条件ごとに出力される予約情報行を検証する。
	 *
	 * 出力行は payload とステータスラベルの組み合わせで決まる。各条件で「出力されるべき文字列(contains)」と
	 * 「出力されてはいけない文字列(not_contains)」をケース配列で定義し、foreach でまとめて検証する。
	 *
	 * 検証している分岐:
	 * - ステータス行 : $status_label が空でないときのみ出力。
	 * - スタッフ行   : 指名機能ON（staff_enabled=true）のときのみ出力。
	 * - 人数行       : 複数人予約（guests>1）のときのみ出力。
	 * - 所要時間/料金行: それぞれの値が空でないときのみ出力。
	 * - メニュー行   : 「メニューの呼び方」（menu_label）を設定していれば、その呼び方を見出しにする。
	 *                  空欄・「メニュー」なら今までどおり「Menu: %s」の行を出す（#1129）。
	 * 1予約は単一スタッフに割り当てられるため、複数スタッフ配分の内訳行は存在しない。
	 */
	public function test_get_reservation_information_lines(): void {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method  = new ReflectionMethod( Booking_Notification_Service::class, 'get_reservation_information_lines' );
		$method->setAccessible( true );

		// テストは ja ロケールで実行されるためラベルは翻訳される（例: 'Number of guests: %d' → '人数: %d名'）。
		// そこで照合キーには「翻訳されるラベル」ではなく「payload に渡した値（センチネル）」を使い、ロケール非依存にする。
		$status_sentinel = 'STATUS-SENTINEL-XYZ'; // ステータス行が出たときだけ本文に現れる一意な値。

		// 呼び方を変えていないときのメニュー行（翻訳の読み込み状態によらず、本番と同じ翻訳から組み立てる）。
		$default_menu_line = sprintf( __( 'Menu: %s', 'vk-booking-manager' ), 'メニュー値' );

		// 全ケース共通のベース payload（各ケースで必要な項目だけ上書きする）。
		// booking_id・日時はガード値（3 など）と重複しない値にして、人数の数値マーカーが他行と衝突しないようにする。
		$base = array(
			'booking_id'              => 1,
			'menu_title'              => 'メニュー値',
			'staff_title'             => 'スタッフ名値',
			'reservation_datetime'    => '2026-07-01',
			'duration_label'          => '',
			'duration_label_heading'  => '所要時間',
			'price_label'             => '',
			'guests'                  => 1,
			'staff_enabled'           => false,
			'resource_label_singular' => 'スタッフ',
			'attendee_name'           => '',
			'attendee_name_mode'      => 'disabled',
			'attendee_name_label'     => '受診者名',
		);

		$cases = array(
			array(
				'name'         => '利用者名が有効かつ値あり => 見出しと値の行を出力',
				'overrides'    => array(
					'attendee_name'      => '利用者花子',
					'attendee_name_mode' => 'optional',
				),
				'status_label' => '',
				'contains'     => array( '受診者名: 利用者花子' ),
				'not_contains' => array(),
			),
			array(
				'name'         => '利用者名が空または無効 => 行を出力しない',
				'overrides'    => array(
					'attendee_name'      => '利用者花子',
					'attendee_name_mode' => 'disabled',
				),
				'status_label' => '',
				'contains'     => array(),
				'not_contains' => array( '利用者花子', '受診者名' ),
			),
			array(
				'name'         => '利用者名が有効でも値が空 => 行を出力しない',
				'overrides'    => array(
					'attendee_name'      => '',
					'attendee_name_mode' => 'optional',
				),
				'status_label' => '',
				'contains'     => array(),
				'not_contains' => array( '受診者名' ),
			),
			array(
				'name'         => '指名ON・人数3・ステータスなし => スタッフ行と人数行あり / ステータス行なし',
				'overrides'    => array(
					'staff_enabled' => true,
					'guests'        => 3,
				),
				'status_label' => '',
				// スタッフ名値=スタッフ行 / '3'=人数行（人数: 3名）。他の行に '3' は現れない。
				'contains'     => array( 'メニュー値', 'スタッフ名値', '3' ),
				// status_label 未指定なのでセンチネルは出力されない＝ステータス行なし。
				'not_contains' => array( $status_sentinel ),
			),
			array(
				'name'         => '指名OFF・人数1 => スタッフ行も人数行も出力しない',
				'overrides'    => array(
					'staff_enabled' => false,
					'guests'        => 1,
				),
				'status_label' => '',
				'contains'     => array( 'メニュー値' ),
				// スタッフ名値が無い＝スタッフ行なし。'3' が無い＝人数行なし（guests=1 は出力されない）。
				'not_contains' => array( 'スタッフ名値', '3', $status_sentinel ),
			),
			array(
				'name'         => 'ステータスラベルあり => ステータス行を出力',
				'overrides'    => array(),
				'status_label' => $status_sentinel,
				// 渡したセンチネルがそのまま本文に出る＝ステータス行あり（ラベル翻訳に依存しない）。
				'contains'     => array( $status_sentinel ),
				'not_contains' => array(),
			),
			array(
				'name'         => '所要時間・料金あり => 所要時間行と料金行を出力',
				'overrides'    => array(
					'duration_label' => '所要時間値60',
					'price_label'    => '料金値5000',
				),
				'status_label' => '',
				// duration_label / price_label に渡した値がそのまま出力される。
				'contains'     => array( '所要時間値60', '料金値5000' ),
				'not_contains' => array(),
			),
			array(
				'name'         => 'メニューの呼び方にプランを設定 => プランを見出しにしたメニュー行を出力',
				'overrides'    => array(),
				'settings'     => array( 'menu_label' => 'プラン' ),
				'status_label' => '',
				'contains'     => array( 'プラン: メニュー値' ),
				'not_contains' => array( $default_menu_line ),
			),
			array(
				'name'         => 'メニューの呼び方が空欄 => 今までどおりのメニュー行を出力',
				'overrides'    => array(),
				'settings'     => array( 'menu_label' => '' ),
				'status_label' => '',
				'contains'     => array( $default_menu_line ),
				'not_contains' => array( 'プラン: ' ),
			),
			array(
				'name'         => 'メニューの呼び方にメニューと入力 => 今までどおりのメニュー行を出力',
				'overrides'    => array(),
				'settings'     => array( 'menu_label' => 'メニュー' ),
				'status_label' => '',
				'contains'     => array( $default_menu_line ),
				'not_contains' => array(),
			),
		);

		foreach ( $cases as $case ) {
			// 呼び方を指定したケースだけ設定を保存し、それ以外は未保存にする。
			delete_option( Settings_Repository::OPTION_KEY );
			if ( isset( $case['settings'] ) ) {
				update_option( Settings_Repository::OPTION_KEY, $case['settings'] );
			}

			$payload = array_merge( $base, $case['overrides'] );
			$text    = implode( "\n", $method->invoke( $service, $payload, $case['status_label'] ) );

			foreach ( $case['contains'] as $needle ) {
				$this->assertStringContainsString( $needle, $text, $case['name'] . " => '{$needle}' を含むべき" );
			}
			foreach ( $case['not_contains'] as $needle ) {
				$this->assertStringNotContainsString( $needle, $text, $case['name'] . " => '{$needle}' を含まないべき" );
			}
		}
	}

	/**
	 * お客様宛の本文で、予約時の入力項目（#1147）の回答が「ご要望・メモ:」の直前に並ぶことを検証する。
	 */
	public function test_render_customer_body(): void {
		$this->assert_custom_field_lines_in_body( 'render_customer_body', 'Request contents/memo:' );
	}

	/** 案内は選んだお客様メールだけに、メモとポリシーの間で順序どおり載る。 */
	public function test_customer_email_guidance_position_and_targets(): void {
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $booking_id, '_vkbm_booking_service_start', '2026-10-10 15:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', '2026-10-10 16:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		$service  = new Booking_Notification_Service( new Settings_Repository() );
		$build    = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$render   = new ReflectionMethod( Booking_Notification_Service::class, 'render_customer_body' );
		$payload  = $build->invoke( $service, $booking_id );
		$baseline = $render->invoke( $service, $payload, 'lead', 'confirmed_customer' );
		$this->assertStringNotContainsString( '--- Guidance ---', $baseline );
		foreach ( array( 'pending_customer', 'confirmed_customer', 'reminder_customer', 'cancelled_customer' ) as $type ) {
			$this->assertSame( $baseline, $render->invoke( $service, $payload, 'lead', $type ) );
		}
		update_option(
			Settings_Repository::OPTION_KEY,
			array(
				'email_guidance_items' => array(
					array(
						'id'           => 'cf_first',
						'text'         => '駐車場',
						'targets'      => array( 'confirmed_customer' ),
						'translations' => array(),
					),
					array(
						'id'           => 'cf_second',
						'text'         => '持ち物',
						'targets'      => array( 'confirmed_customer', 'reminder_customer' ),
						'translations' => array(),
					),
				),
			)
		);
		$body = $render->invoke( $service, $payload, 'lead', 'confirmed_customer' );
		$this->assertStringContainsString( "--- Guidance ---\n駐車場\n\n持ち物", $body );
		$this->assertLessThan( strpos( $body, '--- Guidance ---' ), strpos( $body, 'Request contents/memo:' ) );
		$this->assertStringContainsString( '===========', $body );
		$this->assertStringNotContainsString( '--- Guidance ---', $render->invoke( $service, $payload, 'lead', 'cancelled_customer' ) );
		$this->assertSame( $baseline, $render->invoke( $service, $payload, 'lead', '' ) );
		delete_option( Settings_Repository::OPTION_KEY );
		restore_previous_locale();
	}

	/** 切り替え後の表示言語に対応する案内訳を本文へ載せる。 */
	public function test_customer_email_guidance_uses_switched_locale_translation(): void {
		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $booking_id, '_vkbm_booking_service_start', '2026-10-10 15:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', '2026-10-10 16:00:00' );
		update_option(
			Settings_Repository::OPTION_KEY,
			array(
				Email_Guidance::KEY => array(
					array(
						'id'           => 'cf_parking',
						'text'         => '駐車場',
						'targets'      => array( 'confirmed_customer' ),
						'translations' => array( 'en_US' => 'Parking' ),
					),
				),
			)
		);
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$build   = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$render  = new ReflectionMethod( Booking_Notification_Service::class, 'render_customer_body' );
		$payload = $build->invoke( $service, $booking_id );

		// 管理画面のプロフィール言語と同じ言語へ切り替える状況を再現する。
		switch_to_locale( 'en_US' );
		try {
			$body = $render->invoke( $service, $payload, 'lead', 'confirmed_customer' );
			$this->assertStringContainsString( 'Parking', $body );
			$this->assertStringNotContainsString( '駐車場', $body );
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * 管理者宛の本文で、予約時の入力項目（#1147）の回答が「備考:」の直前に並ぶことを検証する。
	 */
	public function test_render_provider_body(): void {
		$this->assert_custom_field_lines_in_body( 'render_provider_body', 'Note:' );
	}

	/**
	 * 店舗宛て通知メールで、「Manage this reservation」の行と管理画面の URL が、
	 * 冒頭の一文の直後（お客様情報・追加項目・備考より前）に並ぶことを検証する。
	 *
	 * @dataProvider provider_manage_link_status_labels
	 *
	 * @param string $status_label 状態ラベル。
	 */
	public function test_render_provider_body_manage_link_comes_first( string $status_label ): void {
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );

		try {
			$edit_url = 'https://example.com/wp-admin/post.php?post=123&action=edit';
			$body     = $this->render_provider_body_for_manage_link( $status_label, $edit_url, 'ご要望のメモ' );
			$lines    = explode( "\n", $body );

			// 冒頭の一文 → 空行 → 管理リンク2行 → 空行 → 予約内容 の並び。
			$this->assertSame( '', $lines[1], '冒頭の一文の次は空行' );
			$this->assertSame( 'Manage this reservation', $lines[2], $status_label );
			$this->assertSame( $edit_url, $lines[3], $status_label );
			$this->assertSame( '', $lines[4], '管理リンクの次は空行' );
			$this->assertNotSame( '', $lines[5], '空行が重ならない' );

			$link_pos = strpos( $body, 'Manage this reservation' );
			$url_pos  = strpos( $body, $edit_url );
			foreach ( array( '山田太郎', '夕食のコース: 和食', 'Note:', 'ご要望のメモ' ) as $needle ) {
				$this->assertStringContainsString( $needle, $body, '既存の項目が出る: ' . $needle );
				$this->assertLessThan( strpos( $body, $needle ), $link_pos, $status_label . ' 行が先: ' . $needle );
				$this->assertLessThan( strpos( $body, $needle ), $url_pos, $status_label . ' URL が先: ' . $needle );
			}
			$this->assertSame( 1, substr_count( $body, 'Manage this reservation' ) );
			$this->assertStringContainsString( '--- Customer information ---', $body );
			$this->assertStringContainsString( '--- Cancellation Policy ---', $body );
			$this->assertStringNotContainsString( "\n\n\n", $body );
			$this->assertStringEndsNotWith( "\n", $body, '末尾に空行を残さない' );
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function provider_manage_link_status_labels(): array {
		return array(
			'Pending'   => array( 'Pending' ),
			'Confirmed' => array( 'Confirmed' ),
			'Cancelled' => array( 'Cancelled' ),
		);
	}

	/**
	 * ご要望（memo）に「Manage this reservation」と別の URL を書いても、本物の管理リンクが memo より前にある。
	 */
	public function test_render_provider_body_manage_link_precedes_memo_even_if_memo_contains_same_text(): void {
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );

		try {
			$edit_url = 'https://example.com/wp-admin/post.php?post=123&action=edit';
			$memo     = "Manage this reservation\nhttps://other.example.net/x";
			$body     = $this->render_provider_body_for_manage_link( 'Pending', $edit_url, $memo );

			$real_pos = strpos( $body, "Manage this reservation\n" . $edit_url );
			$this->assertNotFalse( $real_pos );
			$this->assertLessThan( strpos( $body, 'Note:' ), $real_pos );
			$this->assertLessThan( strpos( $body, 'https://other.example.net/x' ), $real_pos );
			$this->assertSame( 2, substr_count( $body, 'Manage this reservation' ) );
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * edit_url が空なら、管理リンクの行は出さず、冒頭の後の空行も重ならない。
	 */
	public function test_render_provider_body_omits_manage_link_when_edit_url_empty(): void {
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );

		try {
			$body = $this->render_provider_body_for_manage_link( 'Pending', '', 'ご要望のメモ' );

			$this->assertStringNotContainsString( 'Manage this reservation', $body );
			$this->assertStringNotContainsString( "\n\n\n", $body );
			$this->assertStringContainsString( '山田太郎', $body );
			$this->assertStringContainsString( 'ご要望のメモ', $body );
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * 管理リンクの並びを確かめるため、予約を作って店舗宛て本文を組み立てる。
	 *
	 * @param string $status_label 状態ラベル。
	 * @param string $edit_url     管理画面の URL（空なら出さない）。
	 * @param string $memo         ご要望。
	 * @return string
	 */
	private function render_provider_body_for_manage_link( string $status_label, string $edit_url, string $memo ): string {
		$service = new Booking_Notification_Service( new Settings_Repository() );
		$build   = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$build->setAccessible( true );
		$render = new ReflectionMethod( Booking_Notification_Service::class, 'render_provider_body' );
		$render->setAccessible( true );

		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $booking_id, '_vkbm_booking_service_start', '2026-10-10 15:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', '2026-10-10 16:00:00' );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		update_post_meta(
			$booking_id,
			'_vkbm_booking_custom_fields',
			wp_slash(
				array(
					array(
						'id'    => 'cf_course',
						'label' => '夕食のコース',
						'type'  => 'text',
						'value' => '和食',
					),
				)
			)
		);

		$payload                                 = $build->invoke( $service, $booking_id );
		$payload['edit_url']                     = $edit_url;
		$payload['customer_name']                = '山田太郎';
		$payload['memo']                         = $memo;
		$payload['provider_cancellation_policy'] = 'ポリシー本文';

		return (string) $render->invoke( $service, $payload, $status_label );
	}

	/**
	 * 予約を作ってメール本文を組み立て、回答の行と位置を確かめる。
	 *
	 * @param string $method      本文を組み立てるメソッド名。
	 * @param string $memo_header 回答の直後に来るメモの見出し。
	 */
	private function assert_custom_field_lines_in_body( string $method, string $memo_header ): void {
		// 文言の検証は英語（原文）で行う。
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );

		$service = new Booking_Notification_Service( new Settings_Repository() );
		$payload = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$payload->setAccessible( true );
		$render = new ReflectionMethod( Booking_Notification_Service::class, $method );
		$render->setAccessible( true );

		$test_cases = array(
			array(
				'test_condition_name' => '1 行・複数行・未回答 => 「項目名: 値」、複数行は次の行から、未回答は（なし）',
				'snapshot'            => array(
					array(
						'id'    => 'cf_course',
						'label' => '夕食のコース',
						'type'  => 'text',
						'value' => '和食',
					),
					array(
						'id'    => 'cf_allergy',
						'label' => 'アレルギー',
						'type'  => 'textarea',
						'value' => "えび\nかに",
					),
					array(
						'id'    => 'cf_age',
						'label' => '代表者の年齢',
						'type'  => 'text',
						'value' => '',
					),
				),
				'expected'            => array( '夕食のコース: 和食', 'アレルギー:', "えび\nかに", '代表者の年齢: (none)', $memo_header ),
			),
			array(
				'test_condition_name' => '複数行の項目が未回答 => 同じ行に（なし）',
				'snapshot'            => array(
					array(
						'id'    => 'cf_allergy',
						'label' => 'アレルギー',
						'type'  => 'textarea',
						'value' => '',
					),
				),
				'expected'            => array( 'アレルギー: (none)', $memo_header ),
			),
			array(
				'test_condition_name' => '回答の記録が無い予約 => 行を足さずメモの見出しから続く',
				'snapshot'            => null,
				'expected'            => array( $memo_header ),
			),
		);

		try {
			foreach ( $test_cases as $case ) {
				// 予約を作り、回答の記録を保存する。
				$booking_id = (int) $this->factory()->post->create(
					array(
						'post_type'   => Booking_Post_Type::POST_TYPE,
						'post_status' => 'publish',
					)
				);
				update_post_meta( $booking_id, '_vkbm_booking_service_start', '2026-10-10 15:00:00' );
				update_post_meta( $booking_id, '_vkbm_booking_service_end', '2026-10-10 16:00:00' );
				update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
				if ( null !== $case['snapshot'] ) {
					update_post_meta( $booking_id, '_vkbm_booking_custom_fields', wp_slash( $case['snapshot'] ) );
				}

				// 本文を組み立て、回答の行がメモの見出しの直前に連続して並ぶかを確かめる。
				$args  = 'render_customer_body' === $method ? array( $payload->invoke( $service, $booking_id ), 'lead' ) : array( $payload->invoke( $service, $booking_id ), 'Reservation' );
				$body  = (string) $render->invokeArgs( $service, $args );
				$block = implode( "\n", $case['expected'] );
				$this->assertStringContainsString( $block, $body, $case['test_condition_name'] );
				$this->assertSame( 1, substr_count( $body, $memo_header ), $case['test_condition_name'] . '（メモの見出しは 1 つ）' );
			}
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * #827: build_booking_payload() の客室（担当者）欄。
	 *
	 * 泊の予約（予約に泊数を保存したもの）は指名フラグを保存しないため、指名の有無やメニュー単位の指名設定に
	 * 関係なく保存済みの客室名を出し、客室の行も出す。客室名が取れない場合は「おまかせ」ではなく「未定」にする。
	 * 時間枠の予約（宿泊のサイトの貸切風呂などを含む）と宿泊以外のサイトは従来どおり。
	 */
	public function test_build_booking_payload(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '宿泊と指名機能は Pro 版限定のため、無料版ではスキップする。' );
		}

		// 文言の検証は英語（原文）で行う（「未定」は 'TBD'）。
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		$original_settings = get_option( Settings_Repository::OPTION_KEY, false );

		$service = new Booking_Notification_Service( new Settings_Repository() );
		$payload = new ReflectionMethod( Booking_Notification_Service::class, 'build_booking_payload' );
		$payload->setAccessible( true );
		$lines = new ReflectionMethod( Booking_Notification_Service::class, 'get_reservation_information_lines' );
		$lines->setAccessible( true );

		// 客室（リソース）を用意する。削除済みの客室は、作ってから完全に削除した ID を使う。
		$room_id         = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => '桜の間',
			)
		);
		$deleted_room_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => '削除した客室',
			)
		);
		wp_delete_post( $deleted_room_id, true );

		$lodging_site = array(
			'industry_preset'         => 'lodging',
			'staff_enabled'           => true,
			'resource_label_singular' => '客室',
			'no_nomination_label'     => 'おまかせ（空いている客室）',
		);
		$salon_site   = array(
			'industry_preset'         => 'custom',
			'staff_enabled'           => true,
			'resource_label_singular' => 'スタッフ',
			'no_nomination_label'     => '指名なし',
		);

		$test_cases = array(
			array(
				'test_condition_name' => '泊の予約・指名フラグなし・客室あり => 客室名を出し、客室の行も出す',
				'conditions'          => array(
					'site'               => $lodging_site,
					'nights'             => 1,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '',
					'disable_nomination' => false,
				),
				'expected'            => array(
					'staff_title'   => '桜の間',
					'staff_enabled' => true,
					'line'          => '客室: 桜の間',
				),
			),
			array(
				'test_condition_name' => '泊の予約・メニュー単位で指名を使わない設定 => 客室名を出し、客室の行も出す',
				'conditions'          => array(
					'site'               => $lodging_site,
					'nights'             => 2,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '',
					'disable_nomination' => true,
				),
				'expected'            => array(
					'staff_title'   => '桜の間',
					'staff_enabled' => true,
					'line'          => '客室: 桜の間',
				),
			),
			array(
				'test_condition_name' => '泊の予約・客室が削除済み => 「おまかせ」ではなく「未定」を出す',
				'conditions'          => array(
					'site'               => $lodging_site,
					'nights'             => 1,
					'resource_id'        => $deleted_room_id,
					'is_staff_preferred' => '',
					'disable_nomination' => false,
				),
				'expected'            => array(
					'staff_title'   => 'TBD',
					'staff_enabled' => true,
					'line'          => '客室: TBD',
				),
			),
			array(
				'test_condition_name' => '宿泊のサイトの時間枠の予約・指名あり => 指名した名前を出す（従来どおり）',
				'conditions'          => array(
					'site'               => $lodging_site,
					'nights'             => 0,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '1',
					'disable_nomination' => false,
				),
				'expected'            => array(
					'staff_title'   => '桜の間',
					'staff_enabled' => true,
					'line'          => '客室: 桜の間',
				),
			),
			array(
				'test_condition_name' => '宿泊のサイトの時間枠の予約・おまかせ => 指名なしラベルを出す（従来どおり）',
				'conditions'          => array(
					'site'               => $lodging_site,
					'nights'             => 0,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '',
					'disable_nomination' => false,
				),
				'expected'            => array(
					'staff_title'   => 'おまかせ（空いている客室）',
					'staff_enabled' => true,
					'line'          => '客室: おまかせ（空いている客室）',
				),
			),
			array(
				'test_condition_name' => '時間枠の予約・おまかせ・メニュー単位で指名を使わない設定 => 行を出さない（従来どおり）',
				'conditions'          => array(
					'site'               => $lodging_site,
					'nights'             => 0,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '',
					'disable_nomination' => true,
				),
				'expected'            => array(
					'staff_title'   => 'TBD',
					'staff_enabled' => false,
					'line'          => null,
				),
			),
			array(
				'test_condition_name' => '宿泊以外のサイトの指名あり => スタッフ名を出す（従来どおり）',
				'conditions'          => array(
					'site'               => $salon_site,
					'nights'             => 0,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '1',
					'disable_nomination' => false,
				),
				'expected'            => array(
					'staff_title'   => '桜の間',
					'staff_enabled' => true,
					'line'          => 'スタッフ: 桜の間',
				),
			),
			array(
				'test_condition_name' => '宿泊以外のサイトのおまかせ => 指名なしラベルを出す（従来どおり）',
				'conditions'          => array(
					'site'               => $salon_site,
					'nights'             => 0,
					'resource_id'        => $room_id,
					'is_staff_preferred' => '',
					'disable_nomination' => false,
				),
				'expected'            => array(
					'staff_title'   => '指名なし',
					'staff_enabled' => true,
					'line'          => 'スタッフ: 指名なし',
				),
			),
		);

		try {
			foreach ( $test_cases as $case ) {
				$conditions = $case['conditions'];

				// サイトの設定を切り替え、設定のキャッシュを消す。
				update_option(
					Settings_Repository::OPTION_KEY,
					array_merge( ( new Settings_Repository() )->get_default_settings(), $conditions['site'] )
				);
				Industry_Presets::clear_cache();
				Staff_Editor::clear_nomination_enabled_cache();

				// メニューと予約を作る。泊の予約は泊数だけを保存し、指名フラグは確定処理と同じく空のままにする。
				$menu_meta  = $conditions['disable_nomination'] ? array( '_vkbm_disable_nomination' => '1' ) : array();
				$menu_id    = (int) $this->factory()->post->create(
					array(
						'post_type'   => Service_Menu_Post_Type::POST_TYPE,
						'post_status' => 'publish',
						'post_title'  => 'テストプラン',
						'meta_input'  => $menu_meta,
					)
				);
				$booking_id = (int) $this->factory()->post->create(
					array(
						'post_type'   => Booking_Post_Type::POST_TYPE,
						'post_status' => 'publish',
					)
				);
				update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
				update_post_meta( $booking_id, '_vkbm_booking_resource_id', $conditions['resource_id'] );
				update_post_meta( $booking_id, '_vkbm_booking_is_staff_preferred', $conditions['is_staff_preferred'] );
				update_post_meta( $booking_id, '_vkbm_booking_service_start', '2026-10-10 15:00:00' );
				update_post_meta( $booking_id, '_vkbm_booking_service_end', '2026-10-11 10:00:00' );
				update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
				if ( $conditions['nights'] > 0 ) {
					update_post_meta( $booking_id, Lodging_Booking::META_NIGHTS, $conditions['nights'] );
				}

				// 本文の材料と「予約情報」の行を組み立てる。
				$actual_payload = $payload->invoke( $service, $booking_id );
				$actual_lines   = $lines->invoke( $service, $actual_payload );

				$this->assertSame( $case['expected']['staff_title'], $actual_payload['staff_title'], $case['test_condition_name'] . '（客室・担当者名）' );
				$this->assertSame( $case['expected']['staff_enabled'], $actual_payload['staff_enabled'], $case['test_condition_name'] . '（行を出すか）' );
				if ( null === $case['expected']['line'] ) {
					$resource_prefix = $conditions['site']['resource_label_singular'] . ': ';
					$resource_lines  = array_filter(
						$actual_lines,
						static function ( string $line ) use ( $resource_prefix ): bool {
							return 0 === strpos( $line, $resource_prefix );
						}
					);
					$this->assertSame( array(), array_values( $resource_lines ), $case['test_condition_name'] . '（本文の行）' );
				} else {
					$this->assertContains( $case['expected']['line'], $actual_lines, $case['test_condition_name'] . '（本文の行）' );
				}
			}
		} finally {
			// 設定とロケールを元に戻す。
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
			Industry_Presets::clear_cache();
			Staff_Editor::clear_nomination_enabled_cache();
			restore_previous_locale();
		}
	}

	/**
	 * 確認前のメールに自由入力・ブラウザ由来の表示名を載せない。
	 */
	public function test_send_guest_verification(): void {
		$test_condition_name                    = '確認メールに正規のメニュー名だけを載せ、自由入力の文字列は載せない';
		$original_settings                      = get_option( Settings_Repository::OPTION_KEY, false );
		$settings                               = ( new Settings_Repository() )->get_settings();
		$settings['booking_attendee_name_mode'] = 'optional';
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$menu_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => '正規のメニュー',
			)
		);
		$marker  = 'https://untrusted.example/誘導文';
		$mail    = array();
		$capture = static function ( $result, $args ) use ( &$mail ) {
			$mail = $args;
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		try {
			$service = new Booking_Notification_Service( new Settings_Repository() );
			$this->assertTrue(
				$service->send_guest_verification(
					array(
						'name'          => $marker,
						'email'         => 'verification@example.com',
						'attendee_name' => $marker,
						'verify_url'    => 'https://example.com/?verify=trusted',
						'draft'         => array(
							'menu_id'        => $menu_id,
							'menu_label'     => $marker,
							'resource_label' => $marker,
							'memo'           => $marker,
							'guest_tiers'    => array(
								array(
									'id'    => 'adult',
									'label' => $marker,
									'count' => 2,
									'price' => 100,
								),
							),
						),
					)
				),
				$test_condition_name
			);
			$this->assertStringNotContainsString( $marker, $mail['message'], $test_condition_name );
			$this->assertStringContainsString( '正規のメニュー', $mail['message'], $test_condition_name );
			// 正規のタイトルが空でも下書きのラベルに戻さない。
			wp_update_post(
				array(
					'ID'         => $menu_id,
					'post_title' => '',
				)
			);
			$this->assertTrue(
				$service->send_guest_verification(
					array(
						'email' => 'verification@example.com',
						'draft' => array(
							'menu_id'    => $menu_id,
							'menu_label' => $marker,
						),
					)
				),
				$test_condition_name
			);
			$this->assertStringNotContainsString( $marker, $mail['message'], $test_condition_name );
		} finally {
			remove_filter( 'pre_wp_mail', $capture, 10 );
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
		}
	}

	/**
	 * build_draft_payload(): 下書きの menu_id・resource_id が、予約メニュー・スタッフとして公開中の投稿を指すときだけ、その名称を使う。
	 */
	public function test_build_draft_payload(): void {
		$original_settings = get_option( Settings_Repository::OPTION_KEY, false );
		$is_free           = Pro_Upsell::is_free_edition();

		$settings                    = ( new Settings_Repository() )->get_settings();
		$settings['industry_preset'] = 'custom';
		$settings['staff_enabled']   = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();

		$service = new Booking_Notification_Service( new Settings_Repository() );
		$method  = new ReflectionMethod( Booking_Notification_Service::class, 'build_draft_payload' );
		$method->setAccessible( true );

		/**
		 * 予約メニューを作る。
		 *
		 * @param string $title  タイトル。
		 * @param string $status 投稿の状態。
		 * @return int 投稿 ID。
		 */
		$create_menu = function ( string $title, string $status = 'publish' ): int {
			return (int) $this->factory()->post->create(
				array(
					'post_type'    => Service_Menu_Post_Type::POST_TYPE,
					'post_status'  => $status,
					'post_title'   => $title,
					// タイトルが空でも作れるよう、本文を入れておく。
					'post_content' => 'メニューの説明',
				)
			);
		};
		/**
		 * リソース（スタッフ）を作る。
		 *
		 * @param string $title  タイトル。
		 * @param string $status 投稿の状態。
		 * @return int 投稿 ID。
		 */
		$create_resource = function ( string $title, string $status = 'publish' ): int {
			return (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => $status,
					'post_title'  => $title,
				)
			);
		};

		$menu_id         = $create_menu( 'カット' );
		$draft_menu_id   = $create_menu( '公開前のメニュー', 'draft' );
		$empty_menu_id   = $create_menu( '' );
		$staff_id        = $create_resource( '田中' );
		$draft_staff_id  = $create_resource( '公開前のスタッフ', 'draft' );
		$booking_post_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'テスト用の別の投稿',
			)
		);
		$page_id         = (int) $this->factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => '会社概要',
			)
		);

		$not_set = __( 'Not set', 'vk-booking-manager' );
		$tbd     = __( 'TBD', 'vk-booking-manager' );

		$test_cases = array(
			array(
				'test_condition_name' => '公開中の予約メニュー => メニュー名は「カット」',
				'draft'               => array( 'menu_id' => $menu_id ),
				'expected_menu'       => 'カット',
				'expected_staff'      => null,
			),
			array(
				'test_condition_name' => '公開中の予約メニュー・公開中のスタッフを指名 => 担当は「田中」',
				'pro_only'            => true,
				'draft'               => array(
					'menu_id'            => $menu_id,
					'resource_id'        => $staff_id,
					'is_staff_preferred' => true,
				),
				'expected_menu'       => 'カット',
				'expected_staff'      => '田中',
			),
			array(
				'test_condition_name' => 'タイトルが空の予約メニュー => メニュー名は「未設定」',
				'draft'               => array(
					'menu_id'    => $empty_menu_id,
					'menu_label' => 'ラベルのメニュー',
				),
				'expected_menu'       => $not_set,
				'expected_staff'      => null,
			),
			array(
				'test_condition_name' => 'menu_id が予約の投稿の ID => メニュー名は「未設定」',
				'draft'               => array(
					'menu_id'    => $booking_post_id,
					'menu_label' => 'ラベル',
				),
				'expected_menu'       => $not_set,
				'expected_staff'      => null,
			),
			array(
				'test_condition_name' => 'menu_id が固定ページの ID => メニュー名は「未設定」',
				'draft'               => array( 'menu_id' => $page_id ),
				'expected_menu'       => $not_set,
				'expected_staff'      => null,
			),
			array(
				'test_condition_name' => 'menu_id が下書きの予約メニュー => メニュー名は「未設定」',
				'draft'               => array( 'menu_id' => $draft_menu_id ),
				'expected_menu'       => $not_set,
				'expected_staff'      => null,
			),
			array(
				'test_condition_name' => 'menu_id が存在しない ID => メニュー名は「未設定」',
				'draft'               => array( 'menu_id' => 99999999 ),
				'expected_menu'       => $not_set,
				'expected_staff'      => null,
			),
			array(
				'test_condition_name' => 'resource_id が予約の投稿の ID（指名あり） => 担当は「未定」',
				'pro_only'            => true,
				'draft'               => array(
					'menu_id'            => $menu_id,
					'resource_id'        => $booking_post_id,
					'is_staff_preferred' => true,
				),
				'expected_menu'       => 'カット',
				'expected_staff'      => $tbd,
			),
			array(
				'test_condition_name' => 'resource_id が下書きのスタッフ（指名あり） => 担当は「未定」',
				'pro_only'            => true,
				'draft'               => array(
					'menu_id'            => $menu_id,
					'resource_id'        => $draft_staff_id,
					'is_staff_preferred' => true,
				),
				'expected_menu'       => 'カット',
				'expected_staff'      => $tbd,
			),
			array(
				'test_condition_name' => '泊の下書きで resource_id が予約の投稿の ID => 客室は「未定」',
				'draft'               => array(
					'menu_id'     => $menu_id,
					'resource_id' => $booking_post_id,
					'lodging'     => array(
						'check_in_date'  => '2026-11-10',
						'check_out_date' => '2026-11-11',
						'nights'         => 1,
					),
				),
				'expected_menu'       => 'カット',
				'expected_staff'      => $tbd,
			),
			array(
				'test_condition_name' => '泊の下書きで resource_id が公開中の客室 => 客室は「田中」',
				'draft'               => array(
					'menu_id'     => $menu_id,
					'resource_id' => $staff_id,
					'lodging'     => array(
						'check_in_date'  => '2026-11-10',
						'check_out_date' => '2026-11-11',
						'nights'         => 1,
					),
				),
				'expected_menu'       => 'カット',
				'expected_staff'      => '田中',
			),
		);

		try {
			foreach ( $test_cases as $case ) {
				if ( $is_free && ! empty( $case['pro_only'] ) ) {
					continue;
				}

				$payload = $method->invoke(
					$service,
					array_merge(
						array(
							'guests' => 1,
							'slot'   => array(
								'start_at' => '2026-11-10T10:00:00+09:00',
								'end_at'   => '2026-11-10T10:30:00+09:00',
							),
						),
						$case['draft']
					),
					''
				);

				$this->assertSame( $case['expected_menu'], $payload['menu_title'], $case['test_condition_name'] . '（メニュー名）' );
				if ( null !== $case['expected_staff'] ) {
					$this->assertSame( $case['expected_staff'], $payload['staff_title'], $case['test_condition_name'] . '（担当・客室名）' );
				}
				// 日本語がエスケープされないよう JSON_UNESCAPED_UNICODE を付けて、材料全体を文字列にして確かめる。
				$encoded = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE );
				$this->assertStringNotContainsString( 'テスト用の別の投稿', $encoded, $case['test_condition_name'] . '（他の投稿の文字列を含まない）' );
				$this->assertStringNotContainsString( '会社概要', $encoded, $case['test_condition_name'] . '（他の投稿の文字列を含まない）' );
				$this->assertStringNotContainsString( '公開前の', $encoded, $case['test_condition_name'] . '（他の投稿の文字列を含まない）' );
			}
		} finally {
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
			Industry_Presets::clear_cache();
			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * #651: handle_reminders() は「今」を実際の UTC の時刻として扱い、サイトのタイムゾーン
	 * （Asia/Tokyo）の分だけ早く送らないこと。
	 *
	 * @dataProvider provider_handle_reminders_timezone
	 *
	 * @param string $test_condition_name テスト条件名。
	 * @param int    $seconds_until_start 現在から予約開始までの秒数。
	 * @param bool   $expected_sent       24 時間前リマインダーが送られる期待値。
	 */
	public function test_handle_reminders_timezone( string $test_condition_name, int $seconds_until_start, bool $expected_sent ): void {
		update_option( Settings_Repository::OPTION_KEY, array( 'booking_reminder_hours' => array( 24 ) ) );

		$booking_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Booking_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		// 予約開始はサイトのタイムゾーン（Asia/Tokyo）の壁時計時刻で保存される。
		update_post_meta( $booking_id, '_vkbm_booking_service_start', wp_date( 'Y-m-d H:i:s', time() + $seconds_until_start ) );
		update_post_meta( $booking_id, '_vkbm_booking_service_end', wp_date( 'Y-m-d H:i:s', time() + $seconds_until_start + HOUR_IN_SECONDS ) );
		update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
		update_post_meta( $booking_id, '_vkbm_booking_customer_email', 'customer@example.com' );
		update_post_meta( $booking_id, '_vkbm_booking_customer_name', 'テスト太郎' );

		$mail_count = 0;
		$filter     = static function () use ( &$mail_count ) {
			++$mail_count;
			return true;
		};
		add_filter( 'pre_wp_mail', $filter );

		try {
			$service = new Booking_Notification_Service( new Settings_Repository() );
			$service->handle_reminders();
		} finally {
			remove_filter( 'pre_wp_mail', $filter );
		}

		$sent = get_post_meta( $booking_id, '_vkbm_booking_reminder_sent', true );
		$this->assertSame( $expected_sent, is_array( $sent ) && 1 === count( $sent ), $test_condition_name . '（送信記録）' );
		$this->assertSame( $expected_sent ? 1 : 0, $mail_count, $test_condition_name . '（メール送信数）' );
	}

	/**
	 * @return array<int, array<int, int|string|bool>>
	 */
	public function provider_handle_reminders_timezone(): array {
		return array(
			array( '開始の24時間前ちょうどなら24時間前リマインダーを送る', 24 * HOUR_IN_SECONDS, true ),
			array( '開始の23時間59分前なら送信窓内なので送る', 24 * HOUR_IN_SECONDS - 60, true ),
			array( '開始の33時間前は送信窓の外なので送らない', 33 * HOUR_IN_SECONDS, false ),
		);
	}
}
