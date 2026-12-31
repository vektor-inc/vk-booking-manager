<?php
/**
 * Sanitizes provider settings form submissions.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\ProviderSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Bookings\Customer_Booking_Limit;
use VKBookingManager\Common\Booking_Custom_Fields;
use VKBookingManager\Common\Lodging_Rate;
use VKBookingManager\Common\Page_Reference;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\Shifts\Shift_Editor;
use VKBookingManager\Uninstall\Uninstaller;
use function __;
use function vkbm_sanitize_resource_menu_icon;

/**
 * Sanitizes provider settings form submissions.
 */
class Settings_Sanitizer {
	/**
	 * 予約メニュー一覧の画像比率を許可値に正規化する。
	 *
	 * @param array $settings プロバイダー設定。
	 * @return string 許可された画像比率。未設定・不正値は content。
	 */
	public static function resolve_reservation_menu_list_image_aspect_ratio( array $settings ): string {
		$value = $settings['reservation_menu_list_image_aspect_ratio'] ?? 'content';
		return in_array( $value, array( 'content', 'original', '1-1', '4-3', '16-9' ), true ) ? $value : 'content';
	}

	/**
	 * 自動匿名化で選べる保持月数を返す。
	 *
	 * @return int[]
	 */
	public static function get_booking_auto_anonymize_month_choices(): array {
		$choices = apply_filters( 'vkbm_booking_auto_anonymize_month_choices', array( 0, 3, 6, 12, 24, 36, 60 ) );
		return array_values(
			array_unique(
				array_filter(
					array_map( 'absint', is_array( $choices ) ? $choices : array() ),
					static function ( int $value ): bool {
						return 0 === $value || $value > 0;
					}
				)
			)
		);
	}

	/**
	 * 自動匿名化の保持月数を許可値へ正規化する。
	 *
	 * @param int $value 値。
	 * @return int
	 */
	public static function normalize_booking_auto_anonymize_months( int $value ): int {
		return in_array( $value, self::get_booking_auto_anonymize_month_choices(), true ) ? $value : 0;
	}
	/**
	 * 「角丸の基本サイズ」（design_radius_md）の上限値（px）。
	 *
	 * この値に追従する要素のうち最も背の低い時間枠カード（.vkbm-slot-list__item）の
	 * 内側余白が --vkbm--spacing--xs（0.5rem = 8px）のため、これを大きく超えると
	 * 角丸が内容領域へ食い込み始める。管理画面の入力欄の max 属性
	 * （class-provider-settings-page.php）もこの定数を参照する。
	 */
	public const DESIGN_RADIUS_MD_MAX = 32;

	/**
	 * ヘッダーに表示する店舗ロゴ画像の横幅（design_header_logo_width）の上限（px）。
	 *
	 * 桁を間違えた入力（例: 10000）でヘッダーが横スクロールするのを防ぐための上限。
	 */
	public const DESIGN_HEADER_LOGO_WIDTH_MAX = 1000;

	/**
	 * 絞り込み検索のデザイン（design_menu_search_style）の初期値。
	 */
	public const DESIGN_MENU_SEARCH_STYLE_DEFAULT = 'plain';

	/**
	 * サービスメニューカードの背景の初期値。
	 */
	public const DESIGN_MENU_CARD_BACKGROUND_DEFAULT = 'transparent';

	/**
	 * 絞り込み検索のデザインとして選べる値と、管理画面に表示するラベルの一覧を返す。
	 *
	 * デザインを追加するときは、ここに 1 行足す。サニタイズの許可リストと
	 * BM設定画面のプルダウンの選択肢は、どちらもこの一覧から作る。
	 *
	 * @return array<string,string> 値 => ラベル。
	 */
	public static function get_design_menu_search_style_choices(): array {
		return array(
			self::DESIGN_MENU_SEARCH_STYLE_DEFAULT => __( 'Plain', 'vk-booking-manager' ),
			'framed'                               => __( 'Surround with a frame', 'vk-booking-manager' ),
		);
	}

	/**
	 * サービスメニューカードの背景の選択肢を返す。
	 *
	 * @return array<string,string> 値 => ラベル。
	 */
	public static function get_design_menu_card_background_choices(): array {
		return array(
			self::DESIGN_MENU_CARD_BACKGROUND_DEFAULT => __( 'Transparent (match the page background)', 'vk-booking-manager' ),
			'white'                                   => __( 'White', 'vk-booking-manager' ),
		);
	}

	/**
	 * 保存済みのカード背景を正規化する。
	 *
	 * @param array<string,mixed> $settings 設定値。
	 * @return string 許可された背景の値。
	 */
	public static function resolve_menu_card_background( array $settings ): string {
		$value = $settings['design_menu_card_background'] ?? self::DESIGN_MENU_CARD_BACKGROUND_DEFAULT;
		return is_string( $value ) && array_key_exists( $value, self::get_design_menu_card_background_choices() )
			? $value
			: self::DESIGN_MENU_CARD_BACKGROUND_DEFAULT;
	}

	/**
	 * カードが透明以外の背景を持つか判定する。
	 *
	 * @param array<string,mixed> $settings 設定値。
	 * @return bool 背景を持つ場合は true。
	 */
	public static function has_menu_card_surface( array $settings ): bool {
		return 'transparent' !== self::resolve_menu_card_background( $settings );
	}

	/**
	 * 仮予約の完了画面の案内文の最大文字数。
	 *
	 * @var int
	 */
	public const BOOKING_COMPLETE_MESSAGE_MAX_LENGTH = 1000;

	/** 利用者名入力欄の見出しの最大文字数。 */
	public const BOOKING_ATTENDEE_NAME_LABEL_MAX_LENGTH = 200;

	/** 基本設定画面の「最終チェックイン時刻（宿泊プラン）」の「時」のプルダウンの送信名（#1136）。 */
	public const LODGING_LATEST_CHECK_IN_HOUR_FIELD = 'lodging_latest_check_in_hour';

	/** 基本設定画面の「最終チェックイン時刻（宿泊プラン）」の「分」のプルダウンの送信名（#1136）。 */
	public const LODGING_LATEST_CHECK_IN_MINUTE_FIELD = 'lodging_latest_check_in_minute';

	private const HOLIDAY_FREQUENCIES = array(
		'weekly',
		'nth-1',
		'nth-2',
		'nth-3',
		'nth-4',
		'nth-5',
	);

	private const WEEKDAY_KEYS = array(
		'mon',
		'tue',
		'wed',
		'thu',
		'fri',
		'sat',
		'sun',
	);

	private const BUSINESS_DAY_KEYS = array(
		'mon',
		'tue',
		'wed',
		'thu',
		'fri',
		'sat',
		'sun',
		'holiday',
		'holiday_eve',
	);

	/**
	 * Collected validation errors.
	 *
	 * @var array<int, string>
	 */
	private $errors = array();

	/**
	 * Structured field errors.
	 *
	 * @var array<string, mixed>
	 */
	private $field_errors = array();

	/**
	 * 仮予約の完了画面の案内文をサニタイズする。
	 *
	 * 改行コードを LF にそろえ、HTML タグを除去し、前後の空白を除いて上限文字数までに切り詰める。
	 * 設定の保存（sanitize()）と、検証エラー後のフォーム再表示用の入力保持の両方で使う。
	 *
	 * @param mixed $value 入力値。
	 * @return string サニタイズ後の案内文。
	 */
	public static function sanitize_booking_complete_message( $value ): string {
		// 改行コードを LF にそろえてから切る（CRLF を 2 文字として数えないため）。
		$value = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );

		return mb_substr(
			trim( sanitize_textarea_field( $value ) ),
			0,
			self::BOOKING_COMPLETE_MESSAGE_MAX_LENGTH
		);
	}

	/**
	 * Sanitize submitted settings data.
	 *
	 * @param array<string, mixed> $input    Raw input values.
	 * @param array<string, mixed> $defaults Default values to merge against.
	 * @return array<string, mixed>
	 */
	public function sanitize( array $input, array $defaults ): array {
		$this->errors       = array();
		$this->field_errors = array();

		$data                    = array_merge( $defaults, $input );
		$data['industry_preset'] = Industry_Presets::sanitize_preset_key( $input['industry_preset'] ?? 'custom' );
		$data['industry_preset'] = Industry_Presets::get_current_preset( $data, $defaults );

		$data['provider_name']           = sanitize_text_field( $data['provider_name'] );
		$data['provider_address']        = sanitize_textarea_field( $data['provider_address'] );
		$data['provider_phone']          = sanitize_text_field( $data['provider_phone'] );
		$data['provider_payment_method'] = sanitize_textarea_field( (string) ( $data['provider_payment_method'] ?? '' ) );
		$data['resource_label_singular'] = sanitize_text_field( (string) ( $data['resource_label_singular'] ?? '' ) );
		$data['resource_label_plural']   = sanitize_text_field( (string) ( $data['resource_label_plural'] ?? '' ) );
		$data['resource_label_menu']     = sanitize_text_field( (string) ( $data['resource_label_menu'] ?? '' ) );
		$data['resource_menu_icon']      = vkbm_sanitize_resource_menu_icon( $data['resource_menu_icon'] ?? '' );
		$data['no_nomination_label']     = sanitize_text_field( (string) ( $data['no_nomination_label'] ?? '' ) );
		$data['nomination_fee_label']    = sanitize_text_field( (string) ( $data['nomination_fee_label'] ?? '' ) );
		$data['duration_label']          = sanitize_text_field( (string) ( $data['duration_label'] ?? '' ) );
		$data['other_conditions_label']  = sanitize_text_field( (string) ( $data['other_conditions_label'] ?? '' ) );
		// 数量の見出しは既存ラベル群と同じく sanitize_text_field を適用する（空ならデフォルトへフォールバックは表示側ヘルパーが担当）。
		$data['guests_count_label'] = sanitize_text_field( (string) ( $data['guests_count_label'] ?? '' ) );
		// 数量の単位は null（未設定）/ ''（単位なし）を区別して保持する。
		$data['guests_unit_label'] = $this->sanitize_guests_unit_label( $input, $data );
		// メニューの呼び方は空欄のまま保持する（表示側ヘルパーが「メニュー」へフォールバックする）。
		$data['menu_label']                                     = sanitize_text_field( (string) ( $data['menu_label'] ?? '' ) );
		$data['menu_label_plural']                              = sanitize_text_field( (string) ( $data['menu_label_plural'] ?? '' ) );
			$data['provider_business_hours']                    = sanitize_textarea_field( $data['provider_business_hours'] );
			$data['provider_reservation_deadline_hours']        = $this->sanitize_non_negative_int(
				$input['provider_reservation_deadline_hours'] ?? ( $data['provider_reservation_deadline_hours'] ?? 0 )
			);
			$slot_step_minutes                                  = isset( $input['provider_slot_step_minutes'] ) ? (int) $input['provider_slot_step_minutes'] : ( $data['provider_slot_step_minutes'] ?? 15 );
			$allowed_slot_steps                                 = array( 10, 15, 20, 30, 60 );
			$data['provider_slot_step_minutes']                 = in_array( $slot_step_minutes, $allowed_slot_steps, true ) ? $slot_step_minutes : 15;
			$data['provider_service_menu_buffer_after_minutes'] = $this->sanitize_non_negative_int(
				$input['provider_service_menu_buffer_after_minutes'] ?? ( $data['provider_service_menu_buffer_after_minutes'] ?? 0 )
			);
			$booking_status_mode                                = sanitize_key( (string) ( $input['provider_booking_status_mode'] ?? ( $data['provider_booking_status_mode'] ?? Settings_Repository::BOOKING_STATUS_MODE_PENDING ) ) );
			$data['provider_booking_status_mode']               = in_array( $booking_status_mode, Settings_Repository::BOOKING_STATUS_MODES, true ) ? $booking_status_mode : Settings_Repository::BOOKING_STATUS_MODE_PENDING;
			$data[ Settings_Repository::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED ] = Settings_Repository::is_guest_email_verification_required(
				array_merge( $data, array( Settings_Repository::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED => $input[ Settings_Repository::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED ] ?? ( $data[ Settings_Repository::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED ] ?? true ) ) )
			);
		// #958: 予約の受付方法。送られなかった場合は保存済みの値（なければ初期値の member）を使い、許可外の値は member に倒す。
		$customer_mode_raw                              = $input['booking_customer_mode'] ?? ( $data['booking_customer_mode'] ?? Settings_Repository::BOOKING_CUSTOMER_MODE_MEMBER );
		$data['booking_customer_mode']                  = Settings_Repository::normalize_booking_customer_mode( is_string( $customer_mode_raw ) ? sanitize_key( $customer_mode_raw ) : '' );
		$cancel_mode                                    = sanitize_key( (string) ( $input['provider_booking_cancel_mode'] ?? ( $data['provider_booking_cancel_mode'] ?? 'hours' ) ) );
		$data['provider_booking_cancel_mode']           = in_array( $cancel_mode, array( 'hours', 'none' ), true ) ? $cancel_mode : 'hours';
		$data['provider_booking_cancel_deadline_hours'] = $this->sanitize_non_negative_int(
			$input['provider_booking_cancel_deadline_hours'] ?? ( $data['provider_booking_cancel_deadline_hours'] ?? 24 )
		);
		// お客様1人あたりの予約数の上限。空欄は 0（上限なし）。送られなかった場合は保存済みの値（なければ既定値）を使う。
		$data[ Customer_Booking_Limit::SETTINGS_KEY ] = $this->sanitize_non_negative_int(
			$input[ Customer_Booking_Limit::SETTINGS_KEY ] ?? ( $data[ Customer_Booking_Limit::SETTINGS_KEY ] ?? Customer_Booking_Limit::DEFAULT_LIMIT )
		);
		// 仮予約の完了画面の案内文。改行は保持し、前後の空白を除いて1000文字までに制限する（空欄なら標準文が使われる）。
		$data['provider_booking_complete_message_pending'] = self::sanitize_booking_complete_message(
			$input['provider_booking_complete_message_pending'] ?? ( $data['provider_booking_complete_message_pending'] ?? '' )
		);
		$data['provider_allow_staff_overlap_admin']        = ! empty( $input['provider_allow_staff_overlap_admin'] );
		$attendee_name_mode                                = sanitize_key( (string) ( $input['booking_attendee_name_mode'] ?? ( $data['booking_attendee_name_mode'] ?? 'disabled' ) ) );
		$data['booking_attendee_name_mode']                = in_array( $attendee_name_mode, array( 'disabled', 'optional', 'required' ), true ) ? $attendee_name_mode : 'disabled';
		$attendee_name_label                               = sanitize_text_field( (string) ( $input['booking_attendee_name_label'] ?? ( $data['booking_attendee_name_label'] ?? '' ) ) );
		$data['booking_attendee_name_label']               = mb_strlen( $attendee_name_label ) > self::BOOKING_ATTENDEE_NAME_LABEL_MAX_LENGTH ? mb_substr( $attendee_name_label, 0, self::BOOKING_ATTENDEE_NAME_LABEL_MAX_LENGTH ) : $attendee_name_label;
		$data['booking_custom_fields']                     = $this->sanitize_booking_custom_fields( $input, $data );
		$data[ Email_Guidance::KEY ]                       = Email_Guidance::sanitize( $input[ Email_Guidance::KEY ] ?? $data[ Email_Guidance::KEY ] ?? array() );
		unset( $data[ Email_Guidance::SUBMITTED_KEY ], $data[ Email_Guidance::TRANSLATIONS_KEY ] );
		$data['attendee_roster_enabled']      = ! empty( $input['attendee_roster_enabled'] );
		$data['attendee_same_time_enabled']   = ! empty( $input['attendee_same_time_enabled'] );
		$data['attendee_roster_label']        = sanitize_text_field( (string) ( $input['attendee_roster_label'] ?? '' ) );
		$data['attendee_roster_show_self']    = ! empty( $input['attendee_roster_show_self'] );
		$data['attendee_roster_kana_enabled'] = ! empty( $input['attendee_roster_kana_enabled'] );
		$data['attendee_roster_kana_label']   = sanitize_text_field( (string) ( $input['attendee_roster_kana_label'] ?? '' ) );
		$data['attendee_number_enabled']      = ! empty( $input['attendee_number_enabled'] );
		$data['attendee_number_label']        = sanitize_text_field( (string) ( $input['attendee_number_label'] ?? '' ) );
			$data['provider_website_url']     = $this->sanitize_url( $data['provider_website_url'] );
			$data['reservation_page_url']     = $this->sanitize_url( $data['reservation_page_url'] );
		// 予約時の入力項目の印（booking_custom_fields_submitted）は判定にだけ使い、保存しない。
		unset( $data[ Booking_Custom_Fields::SETTINGS_SUBMITTED_KEY ] );
		// 予約ページの固定ページ（#1050）。存在する固定ページの ID だけを通し、「その他」（other）や削除済みの ID は 0 にする。
		$data['reservation_page_id'] = Page_Reference::sanitize_page_id( $data['reservation_page_id'] ?? 0 );
		// プルダウンで「選択してください」（空文字）を選んで保存したときは、残っていた URL も消して未設定に戻す。
		// 0 や未送信（プログラムからの保存・旧バージョンの保存形式）では URL をそのまま残す。
		if ( array_key_exists( 'reservation_page_id', $input ) && '' === (string) $input['reservation_page_id'] ) {
			$data['reservation_page_url'] = '';
		}
		// #427: 「絞り込み検索」チェックボックス。未送信＝チェック無しとして扱う（他のチェックボックス項目と同様）。
		$data['reservation_show_menu_search'] = ! empty( $input['reservation_show_menu_search'] );
		// #431: 「リソースタグ検索」チェックボックス。「絞り込み検索」の子項目のため、
		// 親（reservation_show_menu_search）がOFFなら送信値に関わらず強制的にOFFにする
		// （画面側JS の自動オフ挙動をサーバー側でも保証し、フォーム直接送信での不整合を防ぐ）。
		$data['resource_tag_search_enabled'] = ! empty( $input['resource_tag_search_enabled'] ) && $data['reservation_show_menu_search'];
		// リソースタグ機能自体が Pro 版限定のため、無料版では送信値に関わらず無効へ強制する。
		if ( \VKBookingManager\Admin\Pro_Upsell::is_free_edition() ) {
			$data['resource_tag_search_enabled'] = false;
		}
		// 「日付で絞り込む」チェックボックス。「絞り込み検索」の子項目のため、
		// 親（reservation_show_menu_search）がOFFなら送信値に関わらず強制的にOFFにする（リソースタグ検索と同じ扱い）。
		$data['reservation_date_search_enabled'] = ! empty( $input['reservation_date_search_enabled'] ) && $data['reservation_show_menu_search'];
		$data['reservation_show_menu_list']      = ! empty( $input['reservation_show_menu_list'] );
		// 別タブや部分更新では、送られていない設定の現在値を維持する。
		$data['reservation_show_ended_menus']             = array_key_exists( 'reservation_show_ended_menus', $input )
			? '1' === (string) $input['reservation_show_ended_menus']
			: ! empty( $data['reservation_show_ended_menus'] );
		$menu_list_display_mode                           = sanitize_key( (string) ( $input['reservation_menu_list_display_mode'] ?? ( $data['reservation_menu_list_display_mode'] ?? 'card' ) ) );
		$data['reservation_menu_list_display_mode']       = in_array( $menu_list_display_mode, array( 'card', 'text' ), true ) ? $menu_list_display_mode : 'card';
		$data['reservation_menu_list_image_aspect_ratio'] = self::resolve_reservation_menu_list_image_aspect_ratio( array_merge( $data, $input ) );
		$data['reservation_show_provider_logo']           = ! empty( $input['reservation_show_provider_logo'] );
		$data['reservation_show_provider_name']           = ! empty( $input['reservation_show_provider_name'] );
		$data['reservation_show_footer']                  = ! empty( $input['reservation_show_footer'] );
		$currency_symbol_raw                              = (string) ( $input['currency_symbol'] ?? ( $data['currency_symbol'] ?? '' ) );
		$data['currency_symbol']                          = sanitize_text_field( $currency_symbol_raw );
		$tax_label_raw                                    = (string) ( $input['tax_label_text'] ?? ( $data['tax_label_text'] ?? '' ) );
		// Allow leading/trailing spaces, while stripping tags.
		// 先頭・末尾の空白は維持しつつ、タグは除去します.
		$data['tax_label_text'] = wp_kses( $tax_label_raw, array() );

		// #635: サービスメニュー詳細ページの表示方法。許可外の値は従来の動作の 'template' にする。
		$detail_mode_key          = Settings_Repository::KEY_SERVICE_MENU_DETAIL_DISPLAY_MODE;
		$detail_display_mode      = sanitize_key( (string) ( $input[ $detail_mode_key ] ?? ( $data[ $detail_mode_key ] ?? Settings_Repository::DETAIL_DISPLAY_MODE_BLOCK ) ) );
		$data[ $detail_mode_key ] = in_array( $detail_display_mode, Settings_Repository::DETAIL_DISPLAY_MODES, true ) ? $detail_display_mode : Settings_Repository::DETAIL_DISPLAY_MODE_TEMPLATE;

		$data['provider_email'] = $this->sanitize_email( $data['provider_email'] );
		if ( '' === $data['provider_email'] ) {
			$data['provider_email'] = $this->sanitize_email( (string) get_option( 'admin_email' ) );
		}
		$mail_from_raw = $input['mail_from_email'] ?? ( $data['mail_from_email'] ?? '' );
		$mail_from_raw = is_string( $mail_from_raw ) ? trim( $mail_from_raw ) : $mail_from_raw;
		if ( ! is_string( $mail_from_raw ) || ( '' !== $mail_from_raw && ( false !== strpbrk( $mail_from_raw, "\r\n," ) || ! is_email( $mail_from_raw ) ) ) ) {
			$this->errors[]                        = __( 'Please enter a valid sender email address.', 'vk-booking-manager' );
			$this->field_errors['mail_from_email'] = __( 'Please enter a valid email address.', 'vk-booking-manager' );
			$data['mail_from_email']               = (string) ( $defaults['mail_from_email'] ?? '' );
		} else {
			$data['mail_from_email'] = '' === $mail_from_raw ? '' : sanitize_email( $mail_from_raw );
		}
		$shift_alert_months         = $this->sanitize_non_negative_int(
			$input['shift_alert_months'] ?? ( $data['shift_alert_months'] ?? 1 )
		);
		$data['shift_alert_months'] = min( 4, max( 1, $shift_alert_months ) );
		// シフトの自動登録月数。許可値（0〜6）の判定は Shift_Editor::normalize_auto_register_months() に
		// 一本化している（Setup_Notices・Shift_Editor 自身の判定と基準をそろえるため）。
		$shift_auto_register_months         = $this->sanitize_non_negative_int(
			$input['shift_auto_register_months'] ?? ( $data['shift_auto_register_months'] ?? 0 )
		);
		$data['shift_auto_register_months'] = Shift_Editor::normalize_auto_register_months( $shift_auto_register_months );
		$auto_anonymize_raw                 = $input['booking_auto_anonymize_months'] ?? ( $data['booking_auto_anonymize_months'] ?? 0 );
		$auto_anonymize                     = is_scalar( $auto_anonymize_raw ) && preg_match( '/^\d+$/', (string) $auto_anonymize_raw ) ? (int) $auto_anonymize_raw : -1;
		if ( ! in_array( $auto_anonymize, self::get_booking_auto_anonymize_month_choices(), true ) ) {
			$this->errors[]                                      = __( 'Please select a valid automatic anonymization period.', 'vk-booking-manager' );
			$this->field_errors['booking_auto_anonymize_months'] = __( 'Please select a valid period.', 'vk-booking-manager' );
			$auto_anonymize                                      = (int) ( $defaults['booking_auto_anonymize_months'] ?? 0 );
		}
		$data['lodging_address_required']      = ! empty( $input['lodging_address_required'] ?? $data['lodging_address_required'] ?? true );
		$data['customer_phone_required']       = ! empty( $input['customer_phone_required'] ?? $data['customer_phone_required'] ?? true );
		$data['customer_name_required']        = ! empty( $input['customer_name_required'] ?? $data['customer_name_required'] ?? false );
		$data['booking_auto_anonymize_months'] = \VKBookingManager\Admin\Pro_Upsell::is_free_edition() ? 0 : $auto_anonymize;
		$data['booking_reminder_hours']        = $this->sanitize_reminder_hours(
			$input['booking_reminder_hours'] ?? ( $data['booking_reminder_hours'] ?? array() )
		);
		$data['design_primary_color']          = $this->sanitize_color( $input['design_primary_color'] ?? ( $data['design_primary_color'] ?? '' ) );
		// カード背景は許可された選択肢へ正規化する。
		$data['design_menu_card_background']     = self::resolve_menu_card_background(
			array( 'design_menu_card_background' => $input['design_menu_card_background'] ?? $data['design_menu_card_background'] ?? self::DESIGN_MENU_CARD_BACKGROUND_DEFAULT )
		);
		$data['design_menu_card_catch_color']    = $this->sanitize_color( $input['design_menu_card_catch_color'] ?? ( $data['design_menu_card_catch_color'] ?? '' ) );
		$data['design_reservation_button_color'] = $this->sanitize_color(
			$input['design_reservation_button_color'] ?? ( $data['design_reservation_button_color'] ?? '' )
		);
		$data['design_menu_card_price_color']    = $this->sanitize_color(
			$input['design_menu_card_price_color'] ?? ( $data['design_menu_card_price_color'] ?? '' )
		);
		// #825: フッターの色。不正な値は空（指定なし）として保存する。
		$data['design_footer_background_color'] = $this->sanitize_color(
			$input['design_footer_background_color'] ?? ( $data['design_footer_background_color'] ?? '' )
		);
		$data['design_footer_text_color']       = $this->sanitize_color(
			$input['design_footer_text_color'] ?? ( $data['design_footer_text_color'] ?? '' )
		);
		// #864: 見出しをフッターと同じ色にするか。フォームはチェックボックスの前に値 0 の hidden を置き、オフでも '0' を送る。
		$data['design_menu_heading_use_footer_color'] = ! empty(
			$input['design_menu_heading_use_footer_color'] ?? ( $data['design_menu_heading_use_footer_color'] ?? false )
		);
		// 未入力・0 は「指定なし」（現状の表示幅のまま）として空文字で保存する。
		$header_logo_width_raw            = $input['design_header_logo_width'] ?? ( $data['design_header_logo_width'] ?? '' );
		$header_logo_width                = $this->sanitize_non_negative_int( $header_logo_width_raw );
		$data['design_header_logo_width'] = 0 === $header_logo_width
			? ''
			: min( self::DESIGN_HEADER_LOGO_WIDTH_MAX, $header_logo_width );
		// 選択肢外の値は初期値（plain）として保存する。
		$menu_search_style                       = isset( $input['design_menu_search_style'] ) && is_string( $input['design_menu_search_style'] )
			? $input['design_menu_search_style']
			: '';
		$data['design_menu_search_style']        = array_key_exists( $menu_search_style, self::get_design_menu_search_style_choices() )
			? $menu_search_style
			: self::DESIGN_MENU_SEARCH_STYLE_DEFAULT;
		$design_radius_raw                       = $input['design_radius_md'] ?? ( $data['design_radius_md'] ?? 8 );
		$data['design_radius_md']                = '' === $design_radius_raw
			? ''
			: min( self::DESIGN_RADIUS_MD_MAX, $this->sanitize_non_negative_int( $design_radius_raw ) );
		$data['provider_logo_id']                = absint( $data['provider_logo_id'] );
		$data['provider_cancellation_policy']    = sanitize_textarea_field( $data['provider_cancellation_policy'] );
		$data['provider_terms_of_service']       = sanitize_textarea_field( $data['provider_terms_of_service'] );
		$privacy_mode                            = sanitize_key( (string) ( $input['provider_privacy_policy_mode'] ?? ( $data['provider_privacy_policy_mode'] ?? 'none' ) ) );
		$data['provider_privacy_policy_mode']    = in_array( $privacy_mode, array( 'none', 'url', 'content' ), true ) ? $privacy_mode : 'none';
		$data['provider_privacy_policy_url']     = $this->sanitize_url(
			$input['provider_privacy_policy_url'] ?? ( $data['provider_privacy_policy_url'] ?? '' )
		);
		$data['provider_privacy_policy_content'] = sanitize_textarea_field(
			(string) ( $input['provider_privacy_policy_content'] ?? ( $data['provider_privacy_policy_content'] ?? '' ) )
		);
		// プライバシーポリシーの固定ページ（#1168）。存在する固定ページの ID だけを通し、「その他」（other）や削除済みの ID は 0 にする。
		$data['provider_privacy_policy_page_id'] = Page_Reference::sanitize_page_id( $data['provider_privacy_policy_page_id'] ?? 0 );
		// プルダウンで「選択してください」（空文字）を選んで保存したときは、残っていた URL も消して未設定に戻す。
		// 0 や未送信（プログラムからの保存・旧バージョンの保存形式）では URL をそのまま残す。
		if ( isset( $input['provider_privacy_policy_page_id'] ) && '' === $input['provider_privacy_policy_page_id'] ) {
			$data['provider_privacy_policy_url'] = '';
		}

		$data['provider_regular_holidays_disabled'] = ! empty( $input['provider_regular_holidays_disabled'] );
		$data['provider_regular_holidays']          = $data['provider_regular_holidays_disabled']
			? array()
			: $this->sanitize_regular_holidays( $input['provider_regular_holidays'] ?? array() );
		$data['provider_business_hours_basic']      = $this->sanitize_business_hours_basic(
			$input['provider_business_hours_basic'] ?? array()
		);
		$data['provider_business_hours_weekly']     = $this->sanitize_business_hours_weekly(
			$input['provider_business_hours_weekly'] ?? array(),
			$defaults['provider_business_hours_weekly'] ?? $this->get_default_business_hours_weekly(),
			$data['provider_business_hours_basic'],
			$data['provider_regular_holidays']
		);

		$data['registration_email_verification_enabled'] = ! empty( $input['registration_email_verification_enabled'] );
		$data['membership_redirect_wp_register']         = ! empty( $input['membership_redirect_wp_register'] );
		$data['membership_redirect_wp_login']            = ! empty( $input['membership_redirect_wp_login'] );
		$data['auth_rate_limit_enabled']                 = ! empty( $input['auth_rate_limit_enabled'] );
		$register_limit                                  = $this->sanitize_non_negative_int(
			$input['auth_rate_limit_register_max'] ?? ( $data['auth_rate_limit_register_max'] ?? 5 )
		);
		$data['auth_rate_limit_register_max']            = max( 1, $register_limit );
		$login_limit                                     = $this->sanitize_non_negative_int(
			$input['auth_rate_limit_login_max'] ?? ( $data['auth_rate_limit_login_max'] ?? 10 )
		);
		$data['auth_rate_limit_login_max']               = max( 1, $login_limit );
		$data['closed_day_label']                        = sanitize_text_field( (string) ( $input['closed_day_label'] ?? ( $data['closed_day_label'] ?? '' ) ) );
		$data['menu_loop_reserve_button_label']          = sanitize_text_field( (string) ( $input['menu_loop_reserve_button_label'] ?? ( $data['menu_loop_reserve_button_label'] ?? '' ) ) );
		$data['menu_loop_ended_label']                   = sanitize_text_field( (string) ( $input['menu_loop_ended_label'] ?? ( $data['menu_loop_ended_label'] ?? '' ) ) );
		$data['menu_loop_detail_button_label']           = sanitize_text_field( (string) ( $input['menu_loop_detail_button_label'] ?? ( $data['menu_loop_detail_button_label'] ?? '' ) ) );

		$data['resource_tag_display_enabled'] = ! empty( $input['resource_tag_display_enabled'] );
		// 指名機能の有効・無効を保存する。
		$data['staff_enabled'] = ! empty( $input['staff_enabled'] );
		// 無料版では指名機能は常に無効のため、送信値に関わらず保存値も無効へ強制する。
		// 管理画面の「無効固定」表示と保存値・実挙動を一致させる。
		if ( \VKBookingManager\Admin\Pro_Upsell::is_free_edition() ) {
			$data['staff_enabled'] = false;
		}

		// 予約枠の定員（同一枠で複数人を受け入れる）機能の有効/無効を保存する。
		// 後方互換のため、フォーム未送信時はマージ済みの値（既存保存値または既定 true）を維持し、
		// 送信されたときのみその値で更新する。「明示的にOFFを選んだとき」だけ false になるようにする。
		$data['slot_capacity_enabled'] = $this->sanitize_slot_capacity_enabled( $input, $data );
		// 旧キー（multiple_guests_enabled）は新キーへ集約するため保存データから除去する。
		// これにより get_settings() の array_merge 後も旧キーが残らず、読み取り側の判定が新キー一本になる。
		unset( $data['multiple_guests_enabled'] );
		// 無料版ではこの機能は利用できないため、送信値に関わらず無効へ強制する。
		// 管理画面の固定表示と保存値・実挙動を一致させる。
		if ( \VKBookingManager\Admin\Pro_Upsell::is_free_edition() ) {
			$data['slot_capacity_enabled'] = false;
		}

		// プラグイン削除時の片付け。許可した 2 つの値以外は「残す」に揃える（データを消す側には倒さない）。
		$data['uninstall_cleanup'] = Uninstaller::normalize_mode(
			$input['uninstall_cleanup'] ?? ( $data['uninstall_cleanup'] ?? Uninstaller::MODE_KEEP )
		);

		// 宿泊プランの料金区分（#737）。休前日とする曜日は、チェックが 1 つも無い（空配列）保存も有効な値として受け付ける。
		$data['lodging_pre_holiday_weekdays'] = Lodging_Rate::normalize_weekdays(
			$input['lodging_pre_holiday_weekdays'] ?? ( $data['lodging_pre_holiday_weekdays'] ?? array() )
		);
		$data['lodging_special_dates']        = $this->sanitize_lodging_special_dates(
			$input['lodging_special_dates'] ?? ( $data['lodging_special_dates'] ?? array() )
		);

		// 宿泊プランの最終チェックイン時刻の既定値（#1136）。画面の「時」「分」の2つのプルダウンを1つの値にまとめ、プルダウンの送信値は保存しない。
		$data[ Settings_Repository::KEY_LODGING_LATEST_CHECK_IN_TIME ] = self::sanitize_lodging_latest_check_in_time( $input, $data );
		unset( $data[ self::LODGING_LATEST_CHECK_IN_HOUR_FIELD ], $data[ self::LODGING_LATEST_CHECK_IN_MINUTE_FIELD ] );

		$data['email_log_enabled'] = ! empty( $input['email_log_enabled'] );

		$retention_raw = $input['email_log_retention_days'] ?? ( $data['email_log_retention_days'] ?? 1 );
		if ( '' === $retention_raw || null === $retention_raw ) {
			$retention_raw = $defaults['email_log_retention_days'] ?? 1;
		}
		$data['email_log_retention_days'] = max( 1, $this->sanitize_non_negative_int( $retention_raw ) );

		return $data;
	}

	/**
	 * 宿泊プランの最終チェックイン時刻の既定値（#1136）を保存用の値（HH:MM または空文字）にする。
	 *
	 * - 基本設定画面からの保存: 「時」のプルダウン（LODGING_LATEST_CHECK_IN_HOUR_FIELD）が送られていれば、それを優先する。
	 *   「時」が「設定しない」（空文字）なら未設定にする。「分」は「設定しない」の間は無効で送られないため、無いときは 00 分とする。
	 * - それ以外（REST などで HH:MM を直接渡す、別タブの保存で保存済みの値を引き継ぐ）: KEY_LODGING_LATEST_CHECK_IN_TIME の値を検証する。
	 * - 不正な値は未設定（空文字）にする。
	 *
	 * @param array<string, mixed> $input 送信された値。
	 * @param array<string, mixed> $data  既定値と送信値をまとめた値。
	 * @return string HH:MM。未設定・不正値は空文字。
	 */
	public static function sanitize_lodging_latest_check_in_time( array $input, array $data ): string {
		if ( array_key_exists( self::LODGING_LATEST_CHECK_IN_HOUR_FIELD, $input ) ) {
			$hour = is_scalar( $input[ self::LODGING_LATEST_CHECK_IN_HOUR_FIELD ] ) ? (string) $input[ self::LODGING_LATEST_CHECK_IN_HOUR_FIELD ] : '';
			if ( '' === $hour ) {
				return '';
			}
			$minute = isset( $input[ self::LODGING_LATEST_CHECK_IN_MINUTE_FIELD ] ) && is_scalar( $input[ self::LODGING_LATEST_CHECK_IN_MINUTE_FIELD ] )
				? (string) $input[ self::LODGING_LATEST_CHECK_IN_MINUTE_FIELD ]
				: '00';

			return Service_Menu_Post_Type::sanitize_time_value( $hour . ':' . $minute );
		}

		return Service_Menu_Post_Type::sanitize_time_value( $data[ Settings_Repository::KEY_LODGING_LATEST_CHECK_IN_TIME ] ?? '' );
	}

	/**
	 * 特定日（宿泊プランの料金）の入力を検証して保存用の配列にする（#737）。
	 *
	 * - 開始日・終了日・名称がすべて空の行は、入力途中の空行として捨てる。
	 * - 開始日・終了日のどちらかだけの行、実在しない日付の行、終了日が開始日より前の行はエラーにする。
	 *   エラーの行は field_errors['lodging_special_dates'][行の番号] に入れ、画面の該当行に表示する。
	 *
	 * @param mixed $raw 生の入力。`[ 行の番号 => [ 'start' => ..., 'end' => ..., 'label' => ... ] ]` を想定する。
	 * @return array<int, array{start: string, end: string, label: string}> 開始日の昇順に並べた特定日。
	 */
	private function sanitize_lodging_special_dates( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$valid_rows = array();
		foreach ( $raw as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$start_raw = isset( $row['start'] ) && is_scalar( $row['start'] ) ? trim( (string) $row['start'] ) : '';
			$end_raw   = isset( $row['end'] ) && is_scalar( $row['end'] ) ? trim( (string) $row['end'] ) : '';
			$label     = Lodging_Rate::normalize_label( $row['label'] ?? '' );

			if ( '' === $start_raw && '' === $end_raw && '' === $label ) {
				continue;
			}

			$start = Lodging_Rate::normalize_date( $start_raw );
			$end   = Lodging_Rate::normalize_date( $end_raw );
			if ( '' === $start || '' === $end ) {
				$this->add_lodging_special_date_error( (string) $index, __( 'Please enter both the start date and the end date.', 'vk-booking-manager' ) );
				continue;
			}

			if ( $end < $start ) {
				$this->add_lodging_special_date_error( (string) $index, __( 'Please set the end date on or after the start date.', 'vk-booking-manager' ) );
				continue;
			}

			$valid_rows[] = array(
				'start' => $start,
				'end'   => $end,
				'label' => $label,
			);
		}

		return Lodging_Rate::normalize_special_periods( $valid_rows );
	}

	/**
	 * 予約時の入力項目（#1147）の定義を検証して保存用の配列にする。
	 *
	 * - 設定画面の欄が送られた保存（行が 0 件でも印 booking_custom_fields_submitted が届く）では、送られた行で置き換える。
	 * - 欄が送られなかった保存（REST の部分更新など）では、保存済みの値（$data）を正規化して保つ。
	 * - 項目名が空の行・上限を超えた件数はエラーにし、field_errors['booking_custom_fields'][行の番号] に入れる。
	 *
	 * @param array<string, mixed> $input 送信された値。
	 * @param array<string, mixed> $data  既定値と送信値をまとめた値。
	 * @return array<int, array{id: string, label: string, type: string, required: bool}> 保存用の定義。
	 */
	private function sanitize_booking_custom_fields( array $input, array $data ): array {
		$submitted = array_key_exists( Booking_Custom_Fields::SETTINGS_KEY, $input ) || ! empty( $input[ Booking_Custom_Fields::SETTINGS_SUBMITTED_KEY ] );
		if ( ! $submitted ) {
			return Booking_Custom_Fields::normalize_definitions( $data[ Booking_Custom_Fields::SETTINGS_KEY ] ?? array() );
		}

		$result = Booking_Custom_Fields::sanitize_definitions_input( $input[ Booking_Custom_Fields::SETTINGS_KEY ] ?? array() );
		foreach ( $result['errors'] as $index => $message ) {
			$this->errors[] = $message;
			if ( ! isset( $this->field_errors[ Booking_Custom_Fields::SETTINGS_KEY ] ) || ! is_array( $this->field_errors[ Booking_Custom_Fields::SETTINGS_KEY ] ) ) {
				$this->field_errors[ Booking_Custom_Fields::SETTINGS_KEY ] = array();
			}
			$this->field_errors[ Booking_Custom_Fields::SETTINGS_KEY ][ (string) $index ] = $message;
			if ( isset( $result['error_fields'][ (string) $index ] ) ) {
				$this->field_errors[ Booking_Custom_Fields::SETTINGS_KEY . '_error_fields' ][ (string) $index ] = $result['error_fields'][ (string) $index ];
			}
		}

		return $result['definitions'];
	}

	/**
	 * 特定日の行のエラーを記録する。
	 *
	 * @param string $index   行の番号（フォームの name に使った番号）。
	 * @param string $message 行に表示するエラーメッセージ。
	 */
	private function add_lodging_special_date_error( string $index, string $message ): void {
		$this->errors[] = $message;
		if ( ! isset( $this->field_errors['lodging_special_dates'] ) || ! is_array( $this->field_errors['lodging_special_dates'] ) ) {
			$this->field_errors['lodging_special_dates'] = array();
		}
		$this->field_errors['lodging_special_dates'][ $index ] = $message;
	}

	/**
	 * Returns the validation errors collected during sanitization.
	 *
	 * @return array<int, string>
	 */
	public function get_errors(): array {
		return $this->errors;
	}

	/**
	 * Returns structured field errors keyed by input path.
	 *
	 * @return array<string, mixed>
	 */
	public function get_field_errors(): array {
		return $this->field_errors;
	}

	/**
	 * 数量の単位ラベルをサニタイズする（null / '' を保持する）。
	 *
	 * - フォームから送信されていない（$input にキーが無い）場合は、マージ済みの値を尊重する。
	 *   既定値は null のため、未送信時は null（＝ロケール既定）が維持される。
	 * - 送信されている場合は sanitize_text_field を適用した値を返す。
	 *   ユーザーが意図的に空にしたケースを表現するため、空文字は null に潰さずそのまま保持する。
	 *
	 * @param array<string, mixed> $input 生の入力値。
	 * @param array<string, mixed> $data  defaults とマージ済みの値。
	 * @return string|null
	 */
	private function sanitize_guests_unit_label( array $input, array $data ): ?string {
		// フォームに単位フィールドが存在しない場合は、マージ済みの値（通常は既定の null）をそのまま使う。
		// これによりプログラム的な保存などでフィールド未送信時に null が維持される。
		if ( ! array_key_exists( 'guests_unit_label', $input ) ) {
			$merged = $data['guests_unit_label'] ?? null;

			return null === $merged ? null : sanitize_text_field( (string) $merged );
		}

		$raw = $input['guests_unit_label'];

		// 明示的に null が送られた場合は null（ロケール既定）として保持する。
		if ( null === $raw ) {
			return null;
		}

		// 空文字を含め、送信された値はサニタイズして保持する（'' は単位なしを意味する）。
		return sanitize_text_field( (string) $raw );
	}

	/**
	 * 予約枠の定員（同一枠で複数人を受け入れる）機能の有効/無効をサニタイズする（後方互換フォールバック付き）。
	 *
	 * - フォームから送信されていない（$input に新旧いずれのキーも無い）場合は、マージ済みの値を尊重する。
	 *   既定値は true のため、未送信時は既存保存値（無ければ true）が維持される。
	 *   #392 より前は指名機能ON時にこのセレクトが disabled で送信されない仕様だったため、
	 *   このフォールバックが実質的な既定値の担保になっていた。#392 でその disabled 化を撤廃した
	 *   後も、プログラム的な部分保存など「フォームを介さない保存」で値が来ないケースのために残す。
	 * - 新キー（slot_capacity_enabled）が送信されていればそれを優先し、
	 *   旧キー（multiple_guests_enabled）が送信されていれば旧キーを見る（未リリース段階の後方互換）。
	 * - 送信されている場合は真偽値へ変換した値を返す（'0' / '' は false、'1' は true）。
	 *
	 * @param array<string, mixed> $input 生の入力値。
	 * @param array<string, mixed> $data  defaults とマージ済みの値。
	 * @return bool
	 */
	private function sanitize_slot_capacity_enabled( array $input, array $data ): bool {
		// フォームに新キーが送信されていればそれを優先する。
		if ( array_key_exists( 'slot_capacity_enabled', $input ) ) {
			return ! empty( $input['slot_capacity_enabled'] );
		}

		// 新キーが無く旧キーが送信されている場合は旧キーを見る（後方互換）。
		if ( array_key_exists( 'multiple_guests_enabled', $input ) ) {
			return ! empty( $input['multiple_guests_enabled'] );
		}

		// どちらも送信されていない場合はマージ済みの値をそのまま使う。
		// 新キー → 旧キー → 既定 true の順にフォールバックする。
		if ( isset( $data['slot_capacity_enabled'] ) ) {
			return (bool) $data['slot_capacity_enabled'];
		}
		if ( isset( $data['multiple_guests_enabled'] ) ) {
			return (bool) $data['multiple_guests_enabled'];
		}
		return true;
	}

	/**
	 * Sanitize URL while allowing empty strings.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function sanitize_url( $value ): string {
		if ( empty( $value ) ) {
			return '';
		}

		return esc_url_raw( (string) $value );
	}

	/**
	 * Sanitize email while allowing empty strings.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function sanitize_email( $value ): string {
		if ( empty( $value ) ) {
			return '';
		}

		$email = sanitize_email( (string) $value );

		if ( ! is_email( $email ) ) {
			return '';
		}

		return $email;
	}

	/**
	 * Sanitize reminder hours array.
	 *
	 * @param mixed $raw Raw reminder hour values.
	 * @return array<int, int>
	 */
	private function sanitize_reminder_hours( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $raw as $value ) {
			if ( '' === $value || null === $value ) {
				continue;
			}

			$hours = $this->sanitize_non_negative_int( $value );
			if ( $hours <= 0 ) {
				continue;
			}

			$sanitized[] = $hours;
		}

		$sanitized = array_values( array_unique( $sanitized ) );
		sort( $sanitized );

		return $sanitized;
	}

	/**
	 * Sanitize a hex color while allowing empty strings.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function sanitize_color( $value ): string {
		if ( empty( $value ) ) {
			return '';
		}

		$color = sanitize_hex_color( (string) $value );
		if ( ! is_string( $color ) ) {
			return '';
		}

		return $color;
	}

	/**
	 * Sanitize regular holiday rules.
	 *
	 * @param mixed $raw_holidays Raw input.
	 * @return array<int, array<string, string>>
	 */
	private function sanitize_regular_holidays( $raw_holidays ): array {
		if ( ! is_array( $raw_holidays ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $raw_holidays as $holiday ) {
			if ( ! is_array( $holiday ) ) {
				continue;
			}

			$frequency = sanitize_text_field( $holiday['frequency'] ?? '' );
			$weekday   = sanitize_text_field( $holiday['weekday'] ?? '' );

			if ( ! in_array( $frequency, self::HOLIDAY_FREQUENCIES, true ) ) {
				continue;
			}

			if ( ! in_array( $weekday, self::WEEKDAY_KEYS, true ) ) {
				continue;
			}

			$sanitized[] = array(
				'frequency' => $frequency,
				'weekday'   => $weekday,
			);
		}

		return $sanitized;
	}

	/**
	 * Sanitize a non-negative integer value.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private function sanitize_non_negative_int( $value ): int {
		if ( '' === $value || null === $value ) {
			return 0;
		}

		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}

		return 0;
	}

	/**
	 * Sanitize shared basic business hours slots.
	 *
	 * @param mixed $raw_basic Raw input.
	 * @return array<int, array{start:string,end:string}>
	 */
	private function sanitize_business_hours_basic( $raw_basic ): array {
		if ( ! is_array( $raw_basic ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $raw_basic as $index => $slot_input ) {
			if ( ! is_array( $slot_input ) ) {
				continue;
			}

			$slot_label = __( 'Basic business hours', 'vk-booking-manager' );

			$slot = $this->sanitize_time_slot(
				$slot_input,
				$slot_label,
				array(
					'basic',
					(string) $index,
				)
			);

			if ( null === $slot ) {
				continue;
			}

			$sanitized[] = $slot;
		}

		return $sanitized;
	}

	/**
	 * Sanitize weekly business hours.
	 *
	 * @param mixed                               $raw_hours Raw input.
	 * @param array<string, array<string, mixed>> $defaults Default structure.
	 * @param array<int, array<string, string>>   $basic_slots Sanitized basic slots.
	 * @param array<int, array<string, string>>   $regular_holidays Sanitized holidays.
	 * @return array<string, array<string, mixed>>
	 */
	private function sanitize_business_hours_weekly(
		$raw_hours,
		array $defaults,
		array $basic_slots,
		array $regular_holidays
	): array {
		if ( ! is_array( $raw_hours ) ) {
			$raw_hours = array();
		}

		$sanitized = $this->get_default_business_hours_weekly();

		if ( ! empty( $defaults ) ) {
			$sanitized = array_merge( $sanitized, $defaults );
		}

		foreach ( $sanitized as $day_key => $default_values ) {
			$day_label = $this->get_day_label( $day_key );

			if ( $this->is_forced_regular_holiday( $day_key, $regular_holidays ) ) {
				$sanitized[ $day_key ] = array(
					'use_custom' => false,
					'time_slots' => array(),
				);
				continue;
			}

			$day_input = isset( $raw_hours[ $day_key ] ) && is_array( $raw_hours[ $day_key ] )
				? $raw_hours[ $day_key ]
				: array();

			$default_use_custom = isset( $default_values['use_custom'] ) ? (bool) $default_values['use_custom'] : false;
			$use_custom         = isset( $day_input['use_custom'] ) ? (bool) $day_input['use_custom'] : $default_use_custom;
			$time_slots         = array();

			if ( $use_custom ) {
				$raw_slots = isset( $day_input['time_slots'] ) && is_array( $day_input['time_slots'] )
					? $day_input['time_slots']
					: array();

				foreach ( $raw_slots as $index => $slot_input ) {
					if ( ! is_array( $slot_input ) ) {
						continue;
					}

					$slot_label = $this->get_time_slot_label( $day_key, (int) $index );
					$slot       = $this->sanitize_time_slot(
						$slot_input,
						$slot_label,
						array(
							'weekly',
							$day_key,
							(string) $index,
						)
					);

					if ( null === $slot ) {
						continue;
					}

					$time_slots[] = $slot;
				}
			}

			$should_use_custom = $use_custom;

			$sanitized[ $day_key ] = array(
				'use_custom' => $should_use_custom,
				'time_slots' => $should_use_custom ? $time_slots : array(),
			);
		}

		return $sanitized;
	}

	/**
	 * Convert posted time fields into HH:MM format.
	 *
	 * @param array<string, mixed> $input        Slot input array.
	 * @param string               $prefix       'start' or 'end'.
	 * @param string               $context_label Label for error messages.
	 * @param array<int, string>   $field_path   Path used for field error mapping.
	 * @return string
	 */
	private function sanitize_time_components( array $input, string $prefix, string $context_label, array $field_path ): string {
		$hour_key   = $prefix . '_hour';
		$minute_key = $prefix . '_minute';

		$hour   = sanitize_text_field( $input[ $hour_key ] ?? ( $input[ $prefix ] ?? '' ) );
		$minute = sanitize_text_field( $input[ $minute_key ] ?? '' );

		if ( '' === $minute && preg_match( '/^\d{2}:\d{2}$/', $hour ) ) {
			return $hour;
		}

		if ( '' === $hour || '' === $minute ) {
			$this->add_error(
				sprintf(
					/* translators: %s: context label. */
					__( 'Please enter the start and end times for business hours for %s.', 'vk-booking-manager' ),
					$context_label
				),
				$field_path
			);

			return '';
		}

		if ( ! ctype_digit( $hour ) || ! ctype_digit( $minute ) ) {
			$this->add_error(
				sprintf(
					/* translators: %s: context label. */
					__( 'The time specification for %s is invalid.', 'vk-booking-manager' ),
					$context_label
				),
				$field_path
			);

			return '';
		}

		$hour_int   = (int) $hour;
		$minute_int = (int) $minute;

		if ( 24 === $hour_int ) {
			if ( 'end' === $prefix && 0 === $minute_int ) {
				return '24:00';
			}

			$this->add_error(
				sprintf(
					/* translators: %s: context label. */
					__( 'The time specification for %s is invalid.', 'vk-booking-manager' ),
					$context_label
				),
				$field_path
			);

			return '';
		}

		if ( $hour_int < 0 || $hour_int > 23 ) {
			$this->add_error(
				sprintf(
					/* translators: %s: context label. */
					__( 'The time specification for %s is invalid.', 'vk-booking-manager' ),
					$context_label
				),
				$field_path
			);

			return '';
		}

		if ( ! in_array( $minute_int, array( 0, 10, 20, 30, 40, 50 ), true ) ) {
			$this->add_error(
				sprintf(
					/* translators: %s: context label. */
					__( 'Please specify the minutes for %s in 10 minute increments.', 'vk-booking-manager' ),
					$context_label
				),
				$field_path
			);

			return '';
		}

		return sprintf( '%02d:%02d', $hour_int, $minute_int );
	}

	/**
	 * Sanitize a single time slot entry.
	 *
	 * @param array<string, mixed> $slot_input    Slot input.
	 * @param string               $context_label Context label for errors.
	 * @param array<int, string>   $field_path    Path used for field error mapping.
	 * @return array{start:string,end:string}|null
	 */
	private function sanitize_time_slot( array $slot_input, string $context_label, array $field_path ): ?array {
		$raw_start_hour   = isset( $slot_input['start_hour'] ) ? (string) $slot_input['start_hour'] : (string) ( $slot_input['start'] ?? '' );
		$raw_start_minute = isset( $slot_input['start_minute'] ) ? (string) $slot_input['start_minute'] : '';
		$raw_end_hour     = isset( $slot_input['end_hour'] ) ? (string) $slot_input['end_hour'] : (string) ( $slot_input['end'] ?? '' );
		$raw_end_minute   = isset( $slot_input['end_minute'] ) ? (string) $slot_input['end_minute'] : '';

		$has_start_input = '' !== $raw_start_hour || '' !== $raw_start_minute;
		$has_end_input   = '' !== $raw_end_hour || '' !== $raw_end_minute;

		if ( ! $has_start_input && ! $has_end_input ) {
			return null;
		}

		$start = $this->sanitize_time_components( $slot_input, 'start', $context_label, $field_path );
		$end   = $this->sanitize_time_components( $slot_input, 'end', $context_label, $field_path );

		if ( '' === $start || '' === $end ) {
			return null;
		}

		if ( ! $this->is_valid_time_range( $start, $end ) ) {
			$this->add_error(
				sprintf(
					/* translators: %s: context label. */
					__( 'Business hours for %s must start time before end time.', 'vk-booking-manager' ),
					$context_label
				),
				$field_path
			);

			return null;
		}

		return array(
			'start' => $start,
			'end'   => $end,
		);
	}

	/**
	 * Validate that end time is later than start time.
	 *
	 * @param string $start Start time.
	 * @param string $end   End time.
	 * @return bool
	 */
	private function is_valid_time_range( string $start, string $end ): bool {
		$start_parts = explode( ':', $start );
		$end_parts   = explode( ':', $end );

		if ( 2 !== count( $start_parts ) || 2 !== count( $end_parts ) ) {
			return false;
		}

		$start_minutes = ( (int) $start_parts[0] * 60 ) + (int) $start_parts[1];
		$end_minutes   = ( (int) $end_parts[0] * 60 ) + (int) $end_parts[1];

		return $start_minutes < $end_minutes;
	}

	/**
	 * Returns the default weekly business hours structure.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_default_business_hours_weekly(): array {
		$defaults = array();

		foreach ( self::BUSINESS_DAY_KEYS as $key ) {
			$defaults[ $key ] = array(
				'use_custom' => false,
				'time_slots' => array(),
			);
		}

		return $defaults;
	}

	/**
	 * Returns the localized day label for business hours.
	 *
	 * @param string $day_key Day key.
	 * @return string
	 */
	private function get_day_label( string $day_key ): string {
		$labels = array(
			'mon'         => __( 'Monday', 'vk-booking-manager' ),
			'tue'         => __( 'Tuesday', 'vk-booking-manager' ),
			'wed'         => __( 'Wednesday', 'vk-booking-manager' ),
			'thu'         => __( 'Thursday', 'vk-booking-manager' ),
			'fri'         => __( 'Friday', 'vk-booking-manager' ),
			'sat'         => __( 'Saturday', 'vk-booking-manager' ),
			'sun'         => __( 'Sunday', 'vk-booking-manager' ),
			'holiday'     => __( 'Holiday', 'vk-booking-manager' ),
			'holiday_eve' => __( 'The day before a public holiday', 'vk-booking-manager' ),
		);

		return $labels[ $day_key ] ?? $day_key;
	}

	/**
	 * Returns a localized label for error messages on time slots.
	 *
	 * @param string $day_key    Day identifier.
	 * @param int    $slot_index Zero-based slot index.
	 * @return string
	 */
	private function get_time_slot_label( string $day_key, int $slot_index ): string {
		$day_label  = $this->get_day_label( $day_key );
		$slot_order = $slot_index + 1;

		return sprintf(
			/* translators: 1: Day label, 2: slot order number. */
			__( '%1$s (frame %2$d)', 'vk-booking-manager' ),
			$day_label,
			$slot_order
		);
	}

	/**
	 * Determine whether the given day is forced closed by weekly regular holidays.
	 *
	 * @param string                            $day_key Day identifier.
	 * @param array<int, array<string, string>> $regular_holidays Regular holiday rules.
	 * @return bool
	 */
	private function is_forced_regular_holiday( string $day_key, array $regular_holidays ): bool {
		if ( ! in_array( $day_key, self::WEEKDAY_KEYS, true ) ) {
			return false;
		}

		foreach ( $regular_holidays as $holiday_rule ) {
			if ( ! is_array( $holiday_rule ) ) {
				continue;
			}

			if ( ( $holiday_rule['frequency'] ?? '' ) !== 'weekly' ) {
				continue;
			}

			if ( ( $holiday_rule['weekday'] ?? '' ) === $day_key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Append an error message.
	 *
	 * @param string             $message    Error message.
	 * @param array<int, string> $field_path Field path for inline display.
	 */
	private function add_error( string $message, array $field_path = array() ): void {
		$this->errors[] = $message;

		if ( empty( $field_path ) ) {
			return;
		}

		$ref =& $this->field_errors;

		foreach ( $field_path as $segment ) {
			if ( ! isset( $ref[ $segment ] ) || ! is_array( $ref[ $segment ] ) ) {
				$ref[ $segment ] = array();
			}

			$ref =& $ref[ $segment ];
		}

		if ( ! is_array( $ref ) ) {
			$ref = array();
		}

		$ref[] = $message;
	}
}
