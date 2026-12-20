<?php
/**
 * キャンセルした予約の返金の表示用まとめ（受け渡しの口と、メール・マイページ向けの整形）。
 *
 * 返金の処理は決済プラグインが行う。本体は、フィルター `vkbm_booking_refund_summary` で
 * 決済プラグインから状態と金額だけを受け取り、文言は本体の翻訳で組み立てる
 * （docs/specification-booking-refund-summary.md）。
 * 無料版・Pro 版の両方で使う（誰もフィルターに値を返さなければ、何も出さない）。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Common\VKBM_Helper;
use function __;
use function apply_filters;
use function error_log; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 拡張プラグインの不具合を管理者が追跡できるよう記録する（個人情報は含めない）。
use function get_class;
use function is_numeric;
use function number_format_i18n;
use function sprintf;

/**
 * 返金の表示用まとめ。
 */
class Booking_Refund_Summary {
	/**
	 * 決済プラグインが値を差し込むフィルター名。
	 */
	public const FILTER = 'vkbm_booking_refund_summary';

	/**
	 * 取得先: キャンセルメール。
	 */
	public const CONTEXT_MAIL = 'mail';

	/**
	 * 取得先: マイページ。
	 */
	public const CONTEXT_MY_BOOKINGS = 'my_bookings';

	/**
	 * 全額返金済み。
	 */
	public const STATUS_REFUNDED = 'refunded';

	/**
	 * 一部返金済み。
	 */
	public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

	/**
	 * 処理中・再試行待ち。
	 */
	public const STATUS_PROCESSING = 'processing';

	/**
	 * 自動の再試行でも完了せず、お店への問い合わせが必要。
	 */
	public const STATUS_NEEDS_CONTACT = 'needs_contact';

	/**
	 * キャンセル料がお支払い額の全額で、返金なし。
	 */
	public const STATUS_NO_REFUND = 'no_refund';

	/**
	 * 支払い確定前のキャンセル（仮押さえの取り消し）。
	 */
	public const STATUS_AUTHORIZATION_RELEASED = 'authorization_released';

	/**
	 * 受け付ける通貨（決済は日本円だけ）。
	 */
	private const CURRENCY = 'jpy';

	/**
	 * 予約の返金のまとめを取得し、表示してよい形に確かめて返す。
	 *
	 * @param int    $booking_id 予約の投稿 ID。
	 * @param string $context    CONTEXT_MAIL か CONTEXT_MY_BOOKINGS。
	 * @return array{status:string,amount:int,paid:int,fee:int,currency:string,refunded_at:int}|null 表示してよい値。無い・不正・受け取り先が例外を出したときは null。
	 */
	public static function get( int $booking_id, string $context ): ?array {
		/**
		 * キャンセルした予約の返金の表示用まとめを、決済プラグインから受け取る。
		 *
		 * 何も返さない（null のまま）なら、メールにもマイページにも返金の表示を出さない。
		 * 返す配列のキー: status（refunded / partially_refunded / processing / needs_contact / no_refund / authorization_released）、
		 * amount（返金額。処理中は予定額）、paid（お支払い額）、fee（キャンセル料）、currency（jpy）、refunded_at（Unix 時刻。無ければ 0）。
		 *
		 * @param array|null $summary    返金のまとめ。既定は null。
		 * @param int        $booking_id 予約の投稿 ID。
		 * @param string     $context    'mail'（キャンセルメール）か 'my_bookings'（マイページ）。
		 */
		// 受け取り先が例外を出しても、キャンセルメール・再送・マイページを止めないため、値が無いものとして扱う。
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER は 'vkbm_booking_refund_summary' の固定文字列（クラス定数）で、プレフィックス済み。
			$raw = apply_filters( self::FILTER, null, $booking_id, $context );
		} catch ( \Throwable $e ) {
			// 例外のメッセージ（外部プラグインが作る文字列。支払い ID や改行を含みうる）とスタックトレースは記録しない。
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 拡張プラグインの不具合を管理者が追跡できるよう記録する（個人情報は含めない）。
			error_log(
				sprintf(
					'[vkbm] %s callback failed. booking_id=%d context=%s exception=%s at=%s:%d',
					self::FILTER,
					$booking_id,
					$context,
					get_class( $e ),
					$e->getFile(),
					$e->getLine()
				)
			);
			return null;
		}

		return self::normalize( $raw );
	}

	/**
	 * フィルターの戻り値を確かめ、表示してよい形に整える。
	 *
	 * 配列でない・知らない status・負の金額・通貨が jpy 以外（未指定を含む）は、何も出さないため null を返す。
	 *
	 * @param mixed $raw フィルターの戻り値。
	 * @return array{status:string,amount:int,paid:int,fee:int,currency:string,refunded_at:int}|null 整えた値。不正なら null。
	 */
	public static function normalize( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$status = isset( $raw['status'] ) && is_string( $raw['status'] ) ? $raw['status'] : '';
		if ( ! in_array( $status, self::get_statuses(), true ) ) {
			return null;
		}

		$currency = isset( $raw['currency'] ) && is_string( $raw['currency'] ) ? strtolower( $raw['currency'] ) : '';
		if ( self::CURRENCY !== $currency ) {
			return null;
		}

		// 返金額は必須。金額は、数値でない・負のものがあれば全体を捨てる（paid・fee・refunded_at はキーが無ければ 0。null を明示したときは数値でないものとして扱う）。
		if ( ! array_key_exists( 'amount', $raw ) ) {
			return null;
		}
		$numbers = array();
		foreach ( array( 'amount', 'paid', 'fee', 'refunded_at' ) as $key ) {
			$value = array_key_exists( $key, $raw ) ? $raw[ $key ] : 0;
			if ( ! is_numeric( $value ) || (float) $value < 0 ) {
				return null;
			}
			$numbers[ $key ] = (int) $value;
		}

		return array(
			'status'      => $status,
			'amount'      => $numbers['amount'],
			'paid'        => $numbers['paid'],
			'fee'         => $numbers['fee'],
			'currency'    => $currency,
			'refunded_at' => $numbers['refunded_at'],
		);
	}

	/**
	 * 受け付ける status の一覧。
	 *
	 * @return string[]
	 */
	public static function get_statuses(): array {
		return array(
			self::STATUS_REFUNDED,
			self::STATUS_PARTIALLY_REFUNDED,
			self::STATUS_PROCESSING,
			self::STATUS_NEEDS_CONTACT,
			self::STATUS_NO_REFUND,
			self::STATUS_AUTHORIZATION_RELEASED,
		);
	}

	/**
	 * マイページの予約 1 件分に載せる `refund` の値を作る。
	 *
	 * 表示に必要な status と amount だけを返す（内訳はメールだけに出す）。
	 *
	 * @param int $booking_id 予約の投稿 ID。
	 * @return array{status:string,amount:int}|null 値が無いときは null。
	 */
	public static function get_for_my_bookings( int $booking_id ): ?array {
		$summary = self::get( $booking_id, self::CONTEXT_MY_BOOKINGS );
		if ( null === $summary ) {
			return null;
		}

		return array(
			'status' => $summary['status'],
			'amount' => $summary['amount'],
		);
	}

	/**
	 * お客様宛てキャンセルメールの「ご返金について」ブロックの行を作る。
	 *
	 * 文は「返金します」という予定の形で書く（Stripe 側が処理中のことがあり、明細に出るまで日数がかかるため）。
	 * 「仮押さえ」は管理画面の言葉なので、お客様向けの文には使わない。
	 *
	 * @param array<string,mixed> $summary normalize() を通した返金のまとめ。
	 * @return string[] 本文の行（前後の空行を含む）。
	 */
	public static function build_customer_mail_lines( array $summary ): array {
		$lines   = array();
		$lines[] = '';
		$lines[] = __( '--- About your refund ---', 'vk-booking-manager' );

		switch ( $summary['status'] ) {
			case self::STATUS_NO_REFUND:
				$lines[] = __( 'Because the cancellation fee equals the full amount paid, there is no refund.', 'vk-booking-manager' );
				break;

			case self::STATUS_AUTHORIZATION_RELEASED:
				$lines[] = __( 'Because the reservation was canceled before payment was confirmed, your card will not be charged.', 'vk-booking-manager' );
				$lines[] = __( 'The number of days until your available credit is restored depends on the card company.', 'vk-booking-manager' );
				break;

			default:
				// 全額返金・一部返金・処理中・要問い合わせ（メールの時点では処理中と同じ文）。
				$is_partial = self::STATUS_PARTIALLY_REFUNDED === $summary['status'] || $summary['fee'] > 0;
				$amount     = VKBM_Helper::format_currency( $summary['amount'] );
				if ( $is_partial ) {
					/* translators: %s: Refund amount. */
					$lines[] = sprintf( __( 'Refund amount: %s', 'vk-booking-manager' ), $amount );
					if ( $summary['paid'] > 0 ) {
						/* translators: 1: Amount paid, 2: Cancellation fee. */
						$lines[] = sprintf( __( '(Amount paid %1$s - Cancellation fee %2$s)', 'vk-booking-manager' ), VKBM_Helper::format_currency( $summary['paid'] ), VKBM_Helper::format_currency( $summary['fee'] ) );
					}
				} else {
					/* translators: %s: Refund amount. */
					$lines[] = sprintf( __( 'Refund amount: %s (full refund)', 'vk-booking-manager' ), $amount );
				}
				$lines[] = __( 'We will refund the amount to the card used for payment.', 'vk-booking-manager' );
				$lines[] = __( 'The number of days until the refund appears on your card statement depends on the card company.', 'vk-booking-manager' );
				break;
		}

		return $lines;
	}

	/**
	 * 店舗宛てキャンセルメールの「返金」ブロックの行を作る。
	 *
	 * @param array<string,mixed> $summary normalize() を通した返金のまとめ。
	 * @return string[] 本文の行（前後の空行を含む）。
	 */
	public static function build_provider_mail_lines( array $summary ): array {
		$lines   = array();
		$lines[] = '';
		$lines[] = __( '--- Refund ---', 'vk-booking-manager' );

		switch ( $summary['status'] ) {
			case self::STATUS_NO_REFUND:
				$lines[] = __( 'No refund (the cancellation fee equals the full amount paid).', 'vk-booking-manager' );
				break;

			case self::STATUS_AUTHORIZATION_RELEASED:
				$lines[] = __( 'No charge (canceled before payment was confirmed).', 'vk-booking-manager' );
				break;

			default:
				$amount = VKBM_Helper::format_currency( $summary['amount'] );
				if ( $summary['paid'] > 0 ) {
					/* translators: 1: Scheduled refund amount, 2: Amount paid, 3: Cancellation fee rate (percent). */
					$lines[] = sprintf( __( 'Scheduled refund: %1$s (Amount paid %2$s, Cancellation fee %3$s%%)', 'vk-booking-manager' ), $amount, VKBM_Helper::format_currency( $summary['paid'] ), self::format_fee_rate( $summary['fee'], $summary['paid'] ) );
				} else {
					/* translators: %s: Scheduled refund amount. */
					$lines[] = sprintf( __( 'Scheduled refund: %s', 'vk-booking-manager' ), $amount );
				}
				$lines[] = __( 'Please check the refund result under "Payment information" on the "Manage this reservation" screen.', 'vk-booking-manager' );
				break;
		}

		return $lines;
	}

	/**
	 * キャンセル料の料率（キャンセル料 ÷ お支払い額）を、小数第 1 位までの文字列にする。
	 *
	 * @param int $fee  キャンセル料。
	 * @param int $paid お支払い額（0 より大きい）。
	 * @return string 例: 70 / 33.3
	 */
	private static function format_fee_rate( int $fee, int $paid ): string {
		$rate = round( $fee / $paid * 100, 1 );

		return number_format_i18n( $rate, floor( $rate ) === $rate ? 0 : 1 );
	}
}
