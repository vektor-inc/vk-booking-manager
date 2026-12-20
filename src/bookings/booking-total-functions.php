<?php
/**
 * 予約の合計金額を返す公開関数。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Bookings\Booking_Confirmation_Controller;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\ProviderSettings\Settings_Repository;

if ( ! function_exists( 'vkbm_calculate_booking_total' ) ) {
	/**
	 * 予約の下書きから、予約の合計金額（円）を返す。
	 *
	 * 決済プラグインが、お客様が予約ボタンを押した時点（予約確定より前）にカードの仮押さえ金額を決めるために呼ぶ。
	 * 予約確定が vkbm_booking_payment_check フィルターに渡す $base_total_price と、同じ下書きで、料金設定（メニューの基本料金・料金区分・指名料・貸し切り料金・宿泊料金など）が変わっていなければ同じ金額になる
	 * （確定処理もこの関数と同じ計算 Booking_Confirmation_Controller::calculate_base_total_price() を使う）。
	 * 仮押さえから確定までの間に管理者が料金を変えた場合は一致しない。
	 *
	 * 含む金額: 料金区分ごとの単価×人数（区分なしは基本料金×人数）、1ツアーあたりの料金と規定人数を超えた追加料金、
	 * 指名料（指名した予約だけ。自動割当は 0 円）、貸し切り料金、宿泊プランの宿泊料金、料金を表示しないメニューの 0 円。
	 * この関数があるかどうか（function_exists）で、本体が対応しているかを判断できる。
	 *
	 * 確かめるのは、メニューの投稿があること（サービスメニューで、公開中。非公開は管理権限のあるユーザーのみ）、人数・料金区分・貸し切りの条件と、泊の日程・客室、指名に担当があること。時間枠の空き・予約できる日・提供期間は確かめないため、
	 * 金額が返っても予約の確定で断られることがある。
	 *
	 * @since 3.25.0
	 *
	 * @param array<string,mixed> $draft 予約の下書き（トランジェント vkbm_draft_{token} に保存した配列）。
	 * @return int|\WP_Error 合計金額（円・0 以上の整数）。メニューがない・下書きが不正、人数・貸し切り・泊の日程が受け付けられない、担当のない指名の場合は WP_Error。
	 */
	function vkbm_calculate_booking_total( array $draft ) {
		$settings_repository = new Settings_Repository();
		$controller          = new Booking_Confirmation_Controller( new Booking_Notification_Service( $settings_repository ), $settings_repository );

		return $controller->calculate_draft_total_price( $draft );
	}
}
