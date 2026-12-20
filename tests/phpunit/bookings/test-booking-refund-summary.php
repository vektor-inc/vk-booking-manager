<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Bookings\Booking_Refund_Summary;
use WP_UnitTestCase;

/**
 * キャンセルした予約の返金の表示用まとめ（フィルターの値の確認と、メール向けの整形）のテスト。
 *
 * @group bookings
 */
class Booking_Refund_Summary_Test extends WP_UnitTestCase {
	protected function setUp(): void {
		parent::setUp();
		// 通貨記号が設定やサイトの言語で変わらないよう、英語のサイトで確かめる。
		switch_to_locale( 'en_US' );
		update_option( \VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY, array( 'currency_symbol' => '¥' ) );
	}

	protected function tearDown(): void {
		delete_option( \VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY );
		restore_previous_locale();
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
	 * 正しい返金のまとめの例を作る。
	 *
	 * @param array<string, mixed> $overrides 上書きする値。
	 * @return array<string, mixed>
	 */
	private function summary( array $overrides = array() ): array {
		return array_merge(
			array(
				'status'      => 'partially_refunded',
				'amount'      => 3000,
				'paid'        => 10000,
				'fee'         => 7000,
				'currency'    => 'jpy',
				'refunded_at' => 1700000000,
			),
			$overrides
		);
	}

	/**
	 * フィルターの戻り値の確認: 正しい値だけを通し、不正な値は null にする。
	 */
	public function test_normalize(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '正しい値 => そのまま通す',
				'raw'                 => $this->summary(),
				'expected'            => $this->summary(),
			),
			array(
				'test_condition_name' => '数字の文字列の金額 => 整数にして通す',
				'raw'                 => $this->summary( array( 'amount' => '3000', 'paid' => '10000', 'fee' => '7000' ) ),
				'expected'            => $this->summary(),
			),
			array(
				'test_condition_name' => 'paid・fee・refunded_at が無い => 0 にして通す',
				'raw'                 => array( 'status' => 'refunded', 'amount' => 500, 'currency' => 'jpy' ),
				'expected'            => array( 'status' => 'refunded', 'amount' => 500, 'paid' => 0, 'fee' => 0, 'currency' => 'jpy', 'refunded_at' => 0 ),
			),
			array(
				'test_condition_name' => '金額 0 の返金なし => 通す',
				'raw'                 => $this->summary( array( 'status' => 'no_refund', 'amount' => 0 ) ),
				'expected'            => $this->summary( array( 'status' => 'no_refund', 'amount' => 0 ) ),
			),
			array(
				'test_condition_name' => 'null => null',
				'raw'                 => null,
				'expected'            => null,
			),
			array(
				'test_condition_name' => '配列でない => null',
				'raw'                 => 'refunded',
				'expected'            => null,
			),
			array(
				'test_condition_name' => '知らない status => null',
				'raw'                 => $this->summary( array( 'status' => 'canceled' ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => 'status が無い => null',
				'raw'                 => array( 'amount' => 3000, 'currency' => 'jpy' ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '返金額が負 => null',
				'raw'                 => $this->summary( array( 'amount' => -1 ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => 'お支払い額が負 => null',
				'raw'                 => $this->summary( array( 'paid' => -10000 ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => 'キャンセル料が負 => null',
				'raw'                 => $this->summary( array( 'fee' => -1 ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '返金額が数値でない => null',
				'raw'                 => $this->summary( array( 'amount' => 'abc' ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '返金額が無い => null',
				'raw'                 => array( 'status' => 'refunded', 'currency' => 'jpy' ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => 'fee を null で明示 => null',
				'raw'                 => $this->summary( array( 'fee' => null ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => 'paid を null で明示 => null',
				'raw'                 => $this->summary( array( 'paid' => null ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => 'refunded_at を null で明示 => null',
				'raw'                 => $this->summary( array( 'refunded_at' => null ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '返金額を null で明示 => null',
				'raw'                 => $this->summary( array( 'amount' => null ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '通貨が jpy 以外 => null',
				'raw'                 => $this->summary( array( 'currency' => 'usd' ) ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '通貨が無い => null',
				'raw'                 => array( 'status' => 'refunded', 'amount' => 3000 ),
				'expected'            => null,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->assertSame( $case['expected'], Booking_Refund_Summary::normalize( $case['raw'] ), $case['test_condition_name'] );
		}
	}

	/**
	 * 取得: フィルターへ予約 ID と取得先を渡し、戻り値を確かめて返す。誰も値を返さなければ null。
	 */
	public function test_get(): void {
		$booking_id = 123;

		// 誰も値を差し込まないときは null。
		$this->assertNull( Booking_Refund_Summary::get( $booking_id, 'mail' ), '誰も値を返さない => null' );

		$received = array();
		$callback = function ( $value, $id, $context ) use ( &$received ) {
			$received[] = array( $value, $id, $context );
			return $this->summary();
		};
		add_filter( Booking_Refund_Summary::FILTER, $callback, 10, 3 );

		$this->assertSame( $this->summary(), Booking_Refund_Summary::get( $booking_id, 'my_bookings' ), '正しい値を返す' );
		$this->assertSame( array( array( null, $booking_id, 'my_bookings' ) ), $received, '既定値 null・予約 ID・取得先を渡す' );

		remove_filter( Booking_Refund_Summary::FILTER, $callback, 10 );

		// 受け取り先が例外を出したときは、例外にせず null（ログの出力先は一時的に捨てる）。
		add_filter(
			Booking_Refund_Summary::FILTER,
			static function () {
				throw new \RuntimeException( 'failed' );
			}
		);
		$original_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- テスト中だけ、エラーログの出力先を捨てる。
		try {
			$this->assertNull( Booking_Refund_Summary::get( $booking_id, 'mail' ), 'フィルターが例外 => null' );
		} finally {
			ini_set( 'error_log', $original_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- 元に戻す。
		}
		remove_all_filters( Booking_Refund_Summary::FILTER );

		add_filter(
			Booking_Refund_Summary::FILTER,
			static function () {
				return array( 'status' => 'refunded', 'amount' => -5, 'currency' => 'jpy' );
			}
		);
		$this->assertNull( Booking_Refund_Summary::get( $booking_id, 'mail' ), '不正な値 => null' );
	}

	/**
	 * マイページ向け: status と amount だけを返す。
	 */
	public function test_get_for_my_bookings(): void {
		$this->assertNull( Booking_Refund_Summary::get_for_my_bookings( 1 ), '誰も値を返さない => null' );

		add_filter(
			Booking_Refund_Summary::FILTER,
			function ( $value, $id, $context ) {
				return 'my_bookings' === $context ? $this->summary() : null;
			},
			10,
			3
		);
		$this->assertSame( array( 'status' => 'partially_refunded', 'amount' => 3000 ), Booking_Refund_Summary::get_for_my_bookings( 1 ), 'status と amount だけ返す' );
	}

	/**
	 * お客様宛てメールの「ご返金について」ブロックの行。
	 */
	public function test_build_customer_mail_lines(): void {
		$card_lines = array(
			$this->t( 'We will refund the amount to the card used for payment.' ),
			$this->t( 'The number of days until the refund appears on your card statement depends on the card company.' ),
		);
		$full       = static function ( string $amount ): string {
			return sprintf( __( 'Refund amount: %s (full refund)', 'vk-booking-manager' ), $amount );
		};
		$partial    = array( $this->t( 'Refund amount: %s', '¥3,000' ), $this->t( '(Amount paid %1$s - Cancellation fee %2$s)', '¥10,000', '¥7,000' ) );

		$test_cases = array(
			array(
				'test_condition_name' => '全額返金 => 全額の文とカードの案内',
				'summary'             => $this->summary( array( 'status' => 'refunded', 'amount' => 10000, 'fee' => 0 ) ),
				'expected_lines'      => array_merge( array( $full( '¥10,000' ) ), $card_lines ),
			),
			array(
				'test_condition_name' => '一部返金 => 返金額と内訳とカードの案内',
				'summary'             => $this->summary(),
				'expected_lines'      => array_merge( $partial, $card_lines ),
			),
			array(
				'test_condition_name' => '一部返金でお支払い額が 0 => 内訳の行を出さない',
				'summary'             => $this->summary( array( 'paid' => 0, 'fee' => 0 ) ),
				'expected_lines'      => array_merge( array( $partial[0] ), $card_lines ),
			),
			array(
				'test_condition_name' => '処理中でキャンセル料なし => 全額返金と同じ文（返金します）',
				'summary'             => $this->summary( array( 'status' => 'processing', 'amount' => 10000, 'fee' => 0 ) ),
				'expected_lines'      => array_merge( array( $full( '¥10,000' ) ), $card_lines ),
			),
			array(
				'test_condition_name' => '処理中でキャンセル料あり => 一部返金と同じ文',
				'summary'             => $this->summary( array( 'status' => 'processing' ) ),
				'expected_lines'      => array_merge( $partial, $card_lines ),
			),
			array(
				'test_condition_name' => '要問い合わせ => メールの時点では処理中と同じ文（問い合わせの案内は付けない）',
				'summary'             => $this->summary( array( 'status' => 'needs_contact' ) ),
				'expected_lines'      => array_merge( $partial, $card_lines ),
			),
			array(
				'test_condition_name' => '返金なし => 返金がない旨だけ',
				'summary'             => $this->summary( array( 'status' => 'no_refund', 'amount' => 0, 'fee' => 10000 ) ),
				'expected_lines'      => array( $this->t( 'Because the cancellation fee equals the full amount paid, there is no refund.' ) ),
			),
			array(
				'test_condition_name' => '支払い確定前のキャンセル => 請求がない旨と戻る日数の案内',
				'summary'             => $this->summary( array( 'status' => 'authorization_released', 'amount' => 0, 'paid' => 0, 'fee' => 0 ) ),
				'expected_lines'      => array(
					$this->t( 'Because the reservation was canceled before payment was confirmed, your card will not be charged.' ),
					$this->t( 'The number of days until your available credit is restored depends on the card company.' ),
				),
			),
		);

		foreach ( $test_cases as $case ) {
			$lines = Booking_Refund_Summary::build_customer_mail_lines( $case['summary'] );
			$this->assertSame( array_merge( array( '', $this->t( '--- About your refund ---' ) ), $case['expected_lines'] ), $lines, $case['test_condition_name'] );
			// お客様向けの文に「仮押さえ」「税込」は使わない。
			$this->assertStringNotContainsString( '仮押さえ', implode( "\n", $lines ), $case['test_condition_name'] );
			$this->assertStringNotContainsString( '税込', implode( "\n", $lines ), $case['test_condition_name'] );
		}
	}

	/**
	 * 店舗宛てメールの「返金」ブロックの行。
	 */
	public function test_build_provider_mail_lines(): void {
		$result_line = $this->t( 'Please check the refund result under "Payment information" on the "Manage this reservation" screen.' );
		$scheduled   = function ( string $amount, string $paid, string $rate ): string {
			return $this->t( 'Scheduled refund: %1$s (Amount paid %2$s, Cancellation fee %3$s%%)', $amount, $paid, $rate );
		};

		$test_cases = array(
			array(
				'test_condition_name' => '一部返金 => 返金予定額・お支払い額・料率と、決済情報での確認',
				'summary'             => $this->summary(),
				'expected_lines'      => array( $scheduled( '¥3,000', '¥10,000', '70' ), $result_line ),
			),
			array(
				'test_condition_name' => '料率が割り切れない => 小数第 1 位まで',
				'summary'             => $this->summary( array( 'paid' => 3000, 'amount' => 2000, 'fee' => 1000 ) ),
				'expected_lines'      => array( $scheduled( '¥2,000', '¥3,000', '33.3' ), $result_line ),
			),
			array(
				'test_condition_name' => '全額返金（料率 0%） => 料率 0%',
				'summary'             => $this->summary( array( 'status' => 'refunded', 'amount' => 10000, 'fee' => 0 ) ),
				'expected_lines'      => array( $scheduled( '¥10,000', '¥10,000', '0' ), $result_line ),
			),
			array(
				'test_condition_name' => 'お支払い額が無い => 返金予定額だけ',
				'summary'             => $this->summary( array( 'paid' => 0, 'fee' => 0 ) ),
				'expected_lines'      => array( $this->t( 'Scheduled refund: %s', '¥3,000' ), $result_line ),
			),
			array(
				'test_condition_name' => '返金なし => 返金がない旨',
				'summary'             => $this->summary( array( 'status' => 'no_refund', 'amount' => 0, 'fee' => 10000 ) ),
				'expected_lines'      => array( $this->t( 'No refund (the cancellation fee equals the full amount paid).' ) ),
			),
			array(
				'test_condition_name' => '支払い確定前のキャンセル => 請求がない旨',
				'summary'             => $this->summary( array( 'status' => 'authorization_released', 'amount' => 0, 'paid' => 0, 'fee' => 0 ) ),
				'expected_lines'      => array( $this->t( 'No charge (canceled before payment was confirmed).' ) ),
			),
		);

		foreach ( $test_cases as $case ) {
			$lines = Booking_Refund_Summary::build_provider_mail_lines( $case['summary'] );
			$this->assertSame( array_merge( array( '', $this->t( '--- Refund ---' ) ), $case['expected_lines'] ), $lines, $case['test_condition_name'] );
		}
	}
}
