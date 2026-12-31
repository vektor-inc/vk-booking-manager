<?php
/**
 * Persists provider settings to the WordPress options table.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\ProviderSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Bookings\Customer_Booking_Limit;
use VKBookingManager\Uninstall\Uninstaller;
use function __;

/**
 * Persists provider settings to the WordPress options table.
 */
class Settings_Repository {
	public const OPTION_KEY = 'vkbm_provider_settings';

	/** 未保存の予約受付期間（日数）。保存済みの 0 は無制限。 */
	public const DEFAULT_MAX_ADVANCE_BOOKING_DAYS = 365;

	/**
	 * サービスメニュー詳細ページの表示方法の設定キー（#635）。
	 */
	public const KEY_SERVICE_MENU_DETAIL_DISPLAY_MODE = 'service_menu_detail_display_mode';

	/**
	 * 詳細ページの表示方法: 予約ブロック内で表示する。
	 */
	public const DETAIL_DISPLAY_MODE_BLOCK = 'block';

	/**
	 * 詳細ページの表示方法: WordPress の個別投稿として表示する（従来の動作）。
	 */
	public const DETAIL_DISPLAY_MODE_TEMPLATE = 'template';

	/**
	 * 詳細ページの表示方法として保存してよい値。
	 */
	public const DETAIL_DISPLAY_MODES = array( self::DETAIL_DISPLAY_MODE_BLOCK, self::DETAIL_DISPLAY_MODE_TEMPLATE );

	/**
	 * 予約ステータス（利用者の予約の初期ステータス）の設定キー（#924）。
	 */
	public const KEY_BOOKING_STATUS_MODE = 'provider_booking_status_mode';

	/** ゲスト予約でメールの確認リンクを必須にする設定。 */
	public const KEY_GUEST_EMAIL_VERIFICATION_REQUIRED = 'guest_email_verification_required';

	/**
	 * 予約ステータス: 即時確定。
	 */
	public const BOOKING_STATUS_MODE_CONFIRMED = 'confirmed';

	/**
	 * 予約ステータス: 仮予約にする。新規インストールの初期値。
	 */
	public const BOOKING_STATUS_MODE_PENDING = 'pending';

	/**
	 * 予約ステータスとして保存してよい値。
	 */
	public const BOOKING_STATUS_MODES = array( self::BOOKING_STATUS_MODE_CONFIRMED, self::BOOKING_STATUS_MODE_PENDING );

	/**
	 * 予約の受付方法（会員のみ・ゲストのみ・どちらでも）の設定キー（#958。仕様は docs/specification-guest-booking.md）。
	 */
	public const KEY_BOOKING_CUSTOMER_MODE = 'booking_customer_mode';

	/**
	 * 予約の受付方法: 会員のみ（ログインしたお客様だけが予約できる）。初期値で、従来の動作。
	 */
	public const BOOKING_CUSTOMER_MODE_MEMBER = 'member';

	/**
	 * 予約の受付方法: ゲストのみ（ユーザー登録なしで予約できる）。
	 */
	public const BOOKING_CUSTOMER_MODE_GUEST = 'guest';

	/**
	 * 予約の受付方法: 会員・ゲストのどちらでも（お客様が予約画面で選ぶ）。
	 */
	public const BOOKING_CUSTOMER_MODE_BOTH = 'both';

	/**
	 * 予約の受付方法として保存してよい値。
	 */
	public const BOOKING_CUSTOMER_MODES = array( self::BOOKING_CUSTOMER_MODE_MEMBER, self::BOOKING_CUSTOMER_MODE_GUEST, self::BOOKING_CUSTOMER_MODE_BOTH );

	/**
	 * 宿泊プランの最終チェックイン時刻の既定値（HH:MM。未設定は空文字）の設定キー（#1136）。
	 * プラン側（_vkbm_latest_check_in_time）が未設定のときに使う。
	 */
	public const KEY_LODGING_LATEST_CHECK_IN_TIME = 'lodging_latest_check_in_time';

	/**
	 * Option key used for persistence.
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Constructor.
	 *
	 * @param string $option_key Option key to use.
	 */
	public function __construct( string $option_key = self::OPTION_KEY ) {
		$this->option_key = $option_key;
	}

	/**
	 * Returns the default settings structure.
	 *
	 * @return array<string, mixed>
	 */
	public function get_default_settings(): array {
		$is_japanese = $this->is_japanese_locale();

		return array(
			'industry_preset'                            => 'custom',
			'provider_name'                              => '',
			'provider_address'                           => '',
			'provider_phone'                             => '',
			// お支払いの案内。カード決済を有効にした場合もそのまま表示されるため、
			// 現地での支払いに限った内容であることが分かる書き方にしている（#540）。
			// 過去の初期値は Payment_Instructions::get_legacy_default_texts() を参照。
			'provider_payment_method'                    => $is_japanese
				? __(
					'現地でのお支払いには、現金・クレジットカード・交通系ICカードがご利用いただけます。',
					'vk-booking-manager'
				)
				: __(
					'For on-site payment, we accept cash, credit cards, and transit IC cards.',
					'vk-booking-manager'
				),
			'resource_label_singular'                    => __( 'Staff', 'vk-booking-manager' ),
			'resource_label_plural'                      => __( 'Staff', 'vk-booking-manager' ),
			'resource_label_menu'                        => __( 'Staff available', 'vk-booking-manager' ),
			'resource_menu_icon'                         => 'dashicons-groups',
			'no_nomination_label'                        => __( 'No preference', 'vk-booking-manager' ),
			'nomination_fee_label'                       => __( 'Nomination fee', 'vk-booking-manager' ),
			'duration_label'                             => __( 'Time', 'vk-booking-manager' ),
			'other_conditions_label'                     => __( 'Other conditions', 'vk-booking-manager' ),
			// 数量の見出し。空文字の場合は翻訳既定（Number of guests / 人数）へフォールバックする。
			'guests_count_label'                         => '',
			// 数量の単位。null（未設定）はロケール既定（日本語「名」/英語「guests」相当）を意味し、
			// 従来挙動を維持する。空文字はユーザーが意図的に単位なしにした状態を表す。
			'guests_unit_label'                          => null,
			// メニューの呼び方（単数・複数形）。空文字の場合は「メニュー」へフォールバックする。
			'menu_label'                                 => '',
			'menu_label_plural'                          => '',
			'menu_loop_ended_label'                      => '',
			'provider_business_hours'                    => '',
			'provider_reservation_deadline_hours'        => 3,
			'provider_max_advance_booking_days'          => self::DEFAULT_MAX_ADVANCE_BOOKING_DAYS,
			// お客様1人あたりの、これから先の予約数の上限。0 は上限なし。保存済みの値が無いサイトにも 3 が効く。
			Customer_Booking_Limit::SETTINGS_KEY         => Customer_Booking_Limit::DEFAULT_LIMIT,
			'provider_slot_step_minutes'                 => 15,
			'provider_service_menu_buffer_after_minutes' => 0,
			'provider_booking_status_mode'               => self::BOOKING_STATUS_MODE_PENDING,
			self::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED  => true,
			'booking_customer_mode'                      => self::BOOKING_CUSTOMER_MODE_MEMBER,
			// 仮予約の完了画面で見出しの下に表示する案内文。空文字のときは get_default_booking_complete_message_pending() の標準文を表示する。
			'provider_booking_complete_message_pending'  => '',
			'provider_booking_cancel_mode'               => 'hours',
			'provider_booking_cancel_deadline_hours'     => 24,
			'provider_allow_staff_overlap_admin'         => false,
			'booking_attendee_name_mode'                 => 'disabled',
			'booking_attendee_name_label'                => '',
			// 予約時の入力項目（#1147）。項目ごとに id・label・type（text / textarea）・required を持つ。
			'booking_custom_fields'                      => array(),
			'email_guidance_items'                       => array(),
			'attendee_roster_enabled'                    => false,
			'attendee_same_time_enabled'                 => false,
			'attendee_roster_label'                      => '',
			'attendee_roster_show_self'                  => true,
			'attendee_roster_kana_enabled'               => false,
			'attendee_roster_kana_label'                 => '',
			'attendee_number_enabled'                    => false,
			'attendee_number_label'                      => '',
			'provider_website_url'                       => '',
			'provider_email'                             => '',
			'mail_from_email'                            => '',
			'shift_alert_months'                         => 1,
			// シフトの自動登録設定。0=無効（既定）、1〜6=翌月〜6ヶ月先までを自動登録する。
			// 未保存時は既定の0（無効）が適用されるため、導入前の既存サイトの挙動は変わらない。
			'shift_auto_register_months'                 => 0,
			'booking_auto_anonymize_months'              => 0,
			'lodging_address_required'                   => true,
			// お客様の電話番号を必須にするか。既定は必須（更新しただけでは既存サイトの挙動を変えない）。
			'customer_phone_required'                    => true,
			'customer_name_required'                     => false,
			'booking_reminder_hours'                     => array(),
			// プラグイン削除時の片付け。既定は「残す（Google連携情報は削除）」。
			// 既存のサイトが何も変えずにプラグインを削除したとき、予約データが消えないようにするため。
			'uninstall_cleanup'                          => Uninstaller::MODE_KEEP,
			'design_primary_color'                       => '',
			'design_menu_card_catch_color'               => '',
			'design_reservation_button_color'            => '',
			// サービスメニューカードの料金の色。空は未指定（既存の濃い赤のまま）。
			'design_menu_card_price_color'               => '',
			// #825: フッターの背景色・文字色。空文字は「指定なし」で、CSS 変数を出力せず従来の見た目のままにする。
			'design_footer_background_color'             => '',
			'design_footer_text_color'                   => '',
			// #864: メニューループブロックのグループ見出しと、予約ブロックのメニュー詳細の見出しを、フッターと同じ色にするか。既定はオフ（従来の見た目のまま）。
			'design_menu_heading_use_footer_color'       => false,
			// ヘッダーに表示する店舗ロゴ画像の横幅（px）。空は未指定（現状の表示幅のまま）。
			'design_header_logo_width'                   => '',
			'design_menu_card_background'                => Settings_Sanitizer::DESIGN_MENU_CARD_BACKGROUND_DEFAULT,
			// 絞り込み検索のデザイン（plain / framed）。選択肢は Settings_Sanitizer::get_design_menu_search_style_choices() で定義する。
			'design_menu_search_style'                   => 'plain',
			'design_radius_md'                           => 8,
			'provider_logo_id'                           => 0,
			'provider_cancellation_policy'               => $is_japanese
				? $this->get_default_cancellation_policy_ja()
				: __(
					'For cancellations or changes, please contact us during business hours the day before your reservation date.
If you cancel on the day, 100% of the price of your reservation will be charged as a cancellation fee.
In case of cancellation without notice, 100% of the price of your reservation will be charged.
Please be sure to contact us if you will be late for your reservation time. If you are late, your session may be shortened (the price will not change).',
					'vk-booking-manager'
				),
			'provider_terms_of_service'                  => $is_japanese
				? $this->get_default_terms_of_service_ja()
				: __(
					"[System Terms of Use]

These Terms set forth the terms of use of the reservation system (hereinafter referred to as the \"Service\") provided by us (the business operating this reservation system; \"we\" or \"us\" below). Customers who use this service (hereinafter referred to as \"users\") must agree to these terms before using the service.

1. Application
These Terms apply to all relationships related to the use of this service between users and us.

2. Registration for use
When using this service, you may be required to register for use as necessary. If there are any falsehoods, errors, or omissions in the registered information, we may cancel the approval of registration.

3. Account Management
Users shall manage their account information at their own risk. We are not responsible for any damage caused by unauthorized use of your account, unless it is intentional or grossly negligent on our part.

4. Reservations/Changes/Cancellations
Handling of reservations, changes, cancellations, late arrivals, etc. shall be in accordance with the \"Cancellation Policy\" that we separately establish.

5. Prohibited matters
Users must not engage in the following acts when using this service.
- Acts that violate laws and regulations or public order and morals
- Acts that make reservations using false information
- Acts that infringe on our rights and interests or those of third parties
- Acts that interfere with the operation of this service (excessive access, unauthorized access to the system, etc.)
- Other acts that we deem inappropriate

6.Disclaimer
We do not guarantee the accuracy, completeness, usefulness, etc. of the content of this service. This service may be unavailable due to communication line/equipment/system failures, maintenance, force majeure, etc., and we will not be responsible for any damage caused to users as a result, unless there is intentional or gross negligence on our part.

7. Handling of personal information
We handle users' personal information appropriately in accordance with our privacy policy.

8. Changes to Terms
We may change the contents of these Terms as necessary. The revised Terms will be made known by posting on the Service or any other method that we deem appropriate, and if the User uses the Service after being made aware, the User will be deemed to have agreed to the changes.

9. Governing law/jurisdiction
Japanese law shall be the governing law for the interpretation of these Terms, and in the event of any dispute regarding this service, the court with jurisdiction over our location shall have exclusive jurisdiction.",
					'vk-booking-manager'
				),
			'provider_privacy_policy_mode'               => 'none',
			// プライバシーポリシーのページ（#1168）。固定ページを選んだときは provider_privacy_policy_page_id（0 は未選択）、
			// 「その他（URL を入力）」のときは provider_privacy_policy_url を使う。両方あるときは ID を優先する。
			'provider_privacy_policy_page_id'            => 0,
			'provider_privacy_policy_url'                => '',
			'provider_privacy_policy_content'            => $is_japanese
				? $this->get_default_privacy_policy_ja()
				: __(
					"[Privacy Policy]

We (the business operating this reservation system) use customers' personal information for the following purposes.
1. Management and communication of reservations
2. Information on service provision and improvement
3. Response based on laws and regulations

Information to be acquired: name, email address, telephone number, date of birth, etc.

Provision to third parties: Unless required by law, information will not be provided to third parties without the consent of the individual.

Storage and management: We will take necessary safety management measures to prevent unauthorized access, etc.

Disclosure/Correction/Deletion: If there is a request from the person in question, we will respond according to the prescribed method.

Contact us: Please contact us.",
					'vk-booking-manager'
				),
			// 予約ページ（#1050）。固定ページを選んだときは reservation_page_id（0 は未選択）、
			// 「その他（URL を入力）」のときは reservation_page_url を使う。両方あるときは ID を優先する。
			'reservation_page_id'                        => 0,
			'reservation_page_url'                       => '',
			// #427: 「絞り込み検索」（メニュー／スタッフのプルダウン選択 UI）の表示設定。
			// 既定は false。未保存の既存サイトでも、これまでどおり「サービスメニュー一覧」の
			// 設定だけで表示（一覧のみ／一覧なし＝絞り込み検索）が決まるようにするため。
			'reservation_show_menu_search'               => false,
			// #431: 「リソースタグ検索」。絞り込み検索（reservation_show_menu_search）の子項目。
			// Pro版限定・既定は false（未保存の既存サイトでは表示しない）。
			'resource_tag_search_enabled'                => false,
			// 「日付で絞り込む」。絞り込み検索（reservation_show_menu_search）の子項目。
			// 無料版・Pro 版の両方で使える。既定は false（既存サイトの表示を変えない）。
			'reservation_date_search_enabled'            => false,
			'reservation_show_menu_list'                 => true,
			'reservation_show_ended_menus'               => false,
			'reservation_menu_list_display_mode'         => 'card',
			'reservation_menu_list_image_aspect_ratio'   => 'content',
			// #635: サービスメニュー詳細ページの表示方法。実効値は get_settings() が保存状況に応じて決める。
			'service_menu_detail_display_mode'           => 'block',
			'reservation_show_provider_logo'             => false,
			'reservation_show_provider_name'             => false,
			// #633: 予約ブロック末尾のフッター（店舗情報・規約リンク）。既存の表示要素と同じく初期値は非表示。
			'reservation_show_footer'                    => false,
			'currency_symbol'                            => '',
			'tax_label_text'                             => __( '(tax included)', 'vk-booking-manager' ),
			'provider_regular_holidays'                  => array(),
			'provider_regular_holidays_disabled'         => false,
			'provider_business_hours_basic'              => array(),
			'provider_business_hours_weekly'             => $this->get_default_business_hours_weekly(),
			'registration_email_verification_enabled'    => true,
			'membership_redirect_wp_register'            => true,
			'membership_redirect_wp_login'               => true,
			'auth_rate_limit_enabled'                    => true,
			'auth_rate_limit_register_max'               => 5,
			'auth_rate_limit_login_max'                  => 10,
			'closed_day_label'                           => '',
			'resource_tag_display_enabled'               => false,
			'email_log_enabled'                          => false,
			'email_log_retention_days'                   => 1,
			'staff_enabled'                              => true,
			// 予約枠の定員（同一枠で複数人を受け入れる）機能の有効/無効。後方互換のため既定値は true（未保存サイトは有効）。
			// この機能は指名機能OFF時のみ利用可能な仕様のため、両者を組み合わせて判定する。
			// 旧キー名は multiple_guests_enabled（読み取り側で旧キーへのフォールバックを持つ）。
			'slot_capacity_enabled'                      => true,
			// #737: 宿泊プランの料金区分。休前日とする曜日（初期値は土曜のみ）と、特定日の期間 [ { start, end, label } ]。
			// 宿泊以外の業種へ切り替えても値は消さず、料金の計算に使わないだけにする（#570 の方針）。
			'lodging_pre_holiday_weekdays'               => array( 'sat' ),
			'lodging_special_dates'                      => array(),
			// #1136: 宿泊プランの最終チェックイン時刻の既定値。業種プリセット「宿泊」でも初期値は入れない（未設定のまま）。
			self::KEY_LODGING_LATEST_CHECK_IN_TIME       => '',
		);
	}

	/**
	 * Fetches persisted settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		// 設定が一度も保存されていない（新規インストール）かどうかを、保存値の有無で判定する。
		$stored          = get_option( $this->option_key, false );
		$has_saved_value = false !== $stored;

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$defaults = $this->get_default_settings();
		$settings = array_merge( $defaults, $stored );

		$settings[ self::KEY_SERVICE_MENU_DETAIL_DISPLAY_MODE ]  = $this->resolve_service_menu_detail_display_mode( $stored, $has_saved_value );
		$settings[ self::KEY_BOOKING_STATUS_MODE ]               = $this->resolve_booking_status_mode( $stored, $has_saved_value );
		$settings[ self::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED ] = self::is_guest_email_verification_required( $settings );
		$settings[ self::KEY_BOOKING_CUSTOMER_MODE ]             = self::normalize_booking_customer_mode( $settings[ self::KEY_BOOKING_CUSTOMER_MODE ] ?? null );
		$settings = Industry_Presets::apply_effective_values( $settings, $defaults );

		$settings['provider_business_hours_basic'] = $this->normalize_business_hours_basic(
			$settings['provider_business_hours_basic'] ?? array()
		);

		$settings['provider_business_hours_weekly'] = $this->normalize_business_hours_weekly(
			$settings['provider_business_hours_weekly'] ?? array()
		);

		return $settings;
	}

	/**
	 * ゲスト予約で確認リンクが必要か、予約ステータスも含めて判定する。
	 *
	 * @param array<string,mixed> $settings 設定値。
	 * @return bool 確認リンクが必要なら true。
	 */
	public static function is_guest_email_verification_required( array $settings ): bool {
		return self::BOOKING_STATUS_MODE_CONFIRMED === ( $settings[ self::KEY_BOOKING_STATUS_MODE ] ?? '' )
			|| ! in_array( $settings[ self::KEY_GUEST_EMAIL_VERIFICATION_REQUIRED ] ?? true, array( false, 0, '0' ), true );
	}

	/**
	 * サービスメニュー詳細ページの表示方法の実効値を決める（#635）。
	 *
	 * 既存サイトの見え方を変えないため、保存状況に応じて次のように決める。
	 * - 保存値がある: 保存値（許可外の値は従来の動作の 'template'）
	 * - 設定は保存済みだがこのキーが無い（既存サイト）: 'template'
	 * - 設定が一度も保存されていない（新規インストール）: 'block'
	 *
	 * @param array<string,mixed> $stored          保存済みの設定（未保存なら空配列）。
	 * @param bool                $has_saved_value 設定のオプション自体が保存されているか。
	 * @return string 'block' または 'template'。
	 */
	private function resolve_service_menu_detail_display_mode( array $stored, bool $has_saved_value ): string {
		if ( ! array_key_exists( self::KEY_SERVICE_MENU_DETAIL_DISPLAY_MODE, $stored ) ) {
			return $has_saved_value ? self::DETAIL_DISPLAY_MODE_TEMPLATE : self::DETAIL_DISPLAY_MODE_BLOCK;
		}

		$mode = is_string( $stored[ self::KEY_SERVICE_MENU_DETAIL_DISPLAY_MODE ] ) ? $stored[ self::KEY_SERVICE_MENU_DETAIL_DISPLAY_MODE ] : '';

		return in_array( $mode, self::DETAIL_DISPLAY_MODES, true ) ? $mode : self::DETAIL_DISPLAY_MODE_TEMPLATE;
	}

	/**
	 * 予約ステータスの実効値を決める（#924）。
	 *
	 * 導入直後のサイトだけ仮予約を初期値にし、運用中のサイトの動作は更新で変えない。
	 * - 保存値がある: 保存値（許可外の値は、確認なしで確定させない 'pending'）
	 * - 設定は保存済みだがこのキーが無い（予約ステータスの設定が追加される前から使っている既存サイト）: 'confirmed'
	 * - 設定が一度も保存されていない（新規インストール）: 'pending'
	 *
	 * @param array<string,mixed> $stored          保存済みの設定（未保存なら空配列）。
	 * @param bool                $has_saved_value 設定のオプション自体が保存されているか。
	 * @return string 'confirmed' または 'pending'。
	 */
	private function resolve_booking_status_mode( array $stored, bool $has_saved_value ): string {
		if ( ! array_key_exists( self::KEY_BOOKING_STATUS_MODE, $stored ) ) {
			return $has_saved_value ? self::BOOKING_STATUS_MODE_CONFIRMED : self::BOOKING_STATUS_MODE_PENDING;
		}

		$mode = is_string( $stored[ self::KEY_BOOKING_STATUS_MODE ] ) ? $stored[ self::KEY_BOOKING_STATUS_MODE ] : '';

		return in_array( $mode, self::BOOKING_STATUS_MODES, true ) ? $mode : self::BOOKING_STATUS_MODE_PENDING;
	}

	/**
	 * お客様の電話番号を必須にする設定かを返す。未保存・未設定のときは必須（従来の動作）とみなす。
	 *
	 * @param array<string,mixed> $settings 設定値。
	 * @return bool 必須なら true。
	 */
	public static function is_customer_phone_required( array $settings ): bool {
		return ! empty( $settings['customer_phone_required'] ?? true );
	}

	/**
	 * お客様の姓名を必須にする設定かを返す。未設定のときは任意とみなす。
	 *
	 * @param array<string,mixed> $settings 設定値。
	 * @return bool 必須なら true。
	 */
	public static function is_customer_name_required( array $settings ): bool {
		return ! empty( $settings['customer_name_required'] ?? false );
	}

	/**
	 * 予約の受付方法の値を検査する。許可外の値・文字列以外は、従来の動作の 'member'（会員のみ）にする（#958）。
	 *
	 * @param mixed $value 検査する値。
	 * @return string 'member'・'guest'・'both' のいずれか。
	 */
	public static function normalize_booking_customer_mode( $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::BOOKING_CUSTOMER_MODES, true ) ) {
			return self::BOOKING_CUSTOMER_MODE_MEMBER;
		}

		return $value;
	}

	/**
	 * Persists the provided settings array.
	 *
	 * @param array<string, mixed> $settings Sanitized settings array.
	 * @return bool True on success, false on failure.
	 */
	public function update_settings( array $settings ): bool {
		// REST 等の別経路から渡された場合も非表示項目の保存値をプリセットと一致させる。
		// 無料版では apply_effective_values() が industry_preset を書き換えないため、
		// 保存済みの選択済みプリセットは保存経路でも失われない（#387 レビュー指摘・安藤案B）。
		$settings = Industry_Presets::apply_effective_values( $settings, $this->get_default_settings() );
		return update_option( $this->option_key, $settings );
	}

	/**
	 * 仮予約の完了画面に表示する標準の案内文を返す。案内文の設定が空のときに使われる。
	 *
	 * @return string
	 */
	public function get_default_booking_complete_message_pending(): string {
		return __( 'We will check the details and email you once your reservation is confirmed. Please wait for that email. You can close this page.', 'vk-booking-manager' );
	}

	/**
	 * 仮予約の完了画面に表示する案内文の実効値を返す（設定が空白のみ・空のときは標準文）。
	 *
	 * @param array<string, mixed> $settings get_settings() が返す設定配列。
	 * @return string
	 */
	public function resolve_booking_complete_message_pending( array $settings ): string {
		$message = isset( $settings['provider_booking_complete_message_pending'] ) ? trim( (string) $settings['provider_booking_complete_message_pending'] ) : '';

		return '' !== $message ? $message : $this->get_default_booking_complete_message_pending();
	}

	/**
	 * Check if the current locale is Japanese.
	 *
	 * @return bool
	 */
	private function is_japanese_locale(): bool {
		$locale = get_locale();
		return strpos( $locale, 'ja' ) === 0;
	}

	/**
	 * Returns the default cancellation policy in Japanese.
	 *
	 * These are default values that users can edit in the admin panel.
	 *
	 * @return string
	 */
	private function get_default_cancellation_policy_ja(): string {
		return 'キャンセル・変更の場合は、予約日の前日までに営業時間内にご連絡ください。
当日キャンセルの場合、ご利用料金の100%をキャンセル料として頂戴いたします。
無断キャンセルの場合、ご利用料金の100%をキャンセル料として頂戴いたします。
ご予約の時間に遅れる場合は、必ずご連絡ください。遅れて開始した場合、ご利用時間が短くなることがあります（料金は変わりません）。';
	}

	/**
	 * Returns the default terms of service in Japanese.
	 *
	 * These are default values that users can edit in the admin panel.
	 *
	 * @return string
	 */
	private function get_default_terms_of_service_ja(): string {
		return '[システム利用規約]

本規約は、当方（本予約システムを運営する事業者をいいます。以下同じ）が提供する予約システム（以下「本サービス」といいます）の利用条件を定めるものです。本サービスをご利用のお客様（以下「ユーザー」といいます）は、本サービスを利用する前に、本規約に同意していただく必要があります。

第1条（適用）
本規約は、ユーザーと当方との間の本サービスの利用に関わる一切の関係に適用されるものとします。

第2条（利用登録）
本サービスの利用に際して、必要に応じて利用登録をしていただく場合があります。登録情報に虚偽、誤り、または不備があった場合、当方は登録の承認を取り消すことがあります。

第3条（アカウント管理）
ユーザーは、自己の責任において、アカウント情報を管理するものとします。当方の故意または重過失による場合を除き、アカウントの不正使用により生じた損害について、当方は一切の責任を負いません。

第4条（予約・変更・キャンセル）
予約、変更、キャンセル、遅刻等の取り扱いは、当方が別途定める「キャンセルポリシー」に従うものとします。

第5条（禁止事項）
ユーザーは、本サービスの利用にあたり、以下の行為を行ってはなりません。
- 法令または公序良俗に違反する行為
- 虚偽の情報を用いて予約を行う行為
- 当方または第三者の権利・利益を侵害する行為
- 本サービスの運営を妨害する行為（過度なアクセス、不正アクセス等）
- その他、当方が不適切と判断する行為

第6条（免責事項）
当方は、本サービスの内容の正確性、完全性、有用性等について一切保証するものではありません。本サービスは、通信回線・機器・システムの故障、メンテナンス、不可抗力等により利用できない場合があり、その結果ユーザーに生じた損害について、当方の故意または重過失による場合を除き、一切の責任を負いません。

第7条（個人情報の取り扱い）
当方は、ユーザーの個人情報を、当方のプライバシーポリシーに従い、適切に取り扱います。

第8条（規約の変更）
当方は、必要に応じて本規約の内容を変更することがあります。変更後の規約は、本サービス上への掲示その他当方が適切と判断する方法により通知し、ユーザーが通知後に本サービスを利用した場合、変更後の規約に同意したものとみなします。

第9条（準拠法・管轄裁判所）
本規約の解釈にあたっては、日本法を準拠法とし、本サービスに関する紛争については、当方の所在地を管轄する裁判所を専属的合意管轄裁判所とします。';
	}

	/**
	 * Returns the default privacy policy in Japanese.
	 *
	 * These are default values that users can edit in the admin panel.
	 *
	 * @return string
	 */
	private function get_default_privacy_policy_ja(): string {
		return '[プライバシーポリシー]

当方（本予約システムを運営する事業者をいいます）は、お客様の個人情報を以下の目的で利用いたします。
1. 予約の管理および連絡
2. サービス提供および改善のための情報提供
3. 法令に基づく対応

取得する情報：氏名、メールアドレス、電話番号、生年月日等

第三者への提供：法令に基づく場合を除き、本人の同意なく第三者に提供することはありません。

保管および管理：不正アクセス等を防ぐため、必要な安全管理措置を講じます。

開示・訂正・削除：本人からの請求があった場合、所定の方法に従い対応いたします。

お問い合わせ：当方までご連絡ください。';
	}

	/**
	 * Returns the default weekly business hours structure.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_default_business_hours_weekly(): array {
		$keys = array(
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

		$defaults = array();

		foreach ( $keys as $key ) {
			$defaults[ $key ] = array(
				'use_custom' => false,
				'time_slots' => array(),
			);
		}

		return $defaults;
	}

	/**
	 * Normalize basic business hour payloads.
	 *
	 * @param mixed $raw Raw value from the options table.
	 * @return array<int, array{start:string,end:string}>
	 */
	private function normalize_business_hours_basic( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$normalized = array();

		foreach ( $raw as $slot ) {
			if ( ! is_array( $slot ) ) {
				continue;
			}

			$start = isset( $slot['start'] ) ? (string) $slot['start'] : '';
			$end   = isset( $slot['end'] ) ? (string) $slot['end'] : '';

			if ( '' === $start || '' === $end ) {
				continue;
			}

			$normalized[] = array(
				'start' => $start,
				'end'   => $end,
			);
		}

		return $normalized;
	}

	/**
	 * Normalize weekly business hour payloads into the current structure.
	 *
	 * @param mixed $raw Raw value from the options table.
	 * @return array<string, array{use_custom:bool,time_slots:array<int, array{start:string,end:string}>}>
	 */
	private function normalize_business_hours_weekly( $raw ): array {
		$normalized = $this->get_default_business_hours_weekly();

		if ( ! is_array( $raw ) ) {
			return $normalized;
		}

		foreach ( $normalized as $day_key => $default_value ) {
			$day_value = $raw[ $day_key ] ?? null;

			if ( ! is_array( $day_value ) ) {
				// Try to map the legacy format directly from merged array.
				$day_value = $this->convert_legacy_day_value( $day_value );
			}

			if ( ! is_array( $day_value ) ) {
				continue;
			}

			$use_custom = isset( $day_value['use_custom'] ) ? (bool) $day_value['use_custom'] : false;
			$time_slots = array();

			if ( isset( $day_value['time_slots'] ) && is_array( $day_value['time_slots'] ) ) {
				foreach ( $day_value['time_slots'] as $slot ) {
					if ( ! is_array( $slot ) ) {
						continue;
					}

					$start = isset( $slot['start'] ) ? (string) $slot['start'] : '';
					$end   = isset( $slot['end'] ) ? (string) $slot['end'] : '';

					if ( '' === $start || '' === $end ) {
						continue;
					}

					$time_slots[] = array(
						'start' => $start,
						'end'   => $end,
					);
				}
			} elseif ( isset( $day_value['start'], $day_value['end'] ) ) {
				// Legacy single slot format.
				$start = (string) $day_value['start'];
				$end   = (string) $day_value['end'];

				if ( '' !== $start && '' !== $end ) {
					$time_slots[] = array(
						'start' => $start,
						'end'   => $end,
					);
				}
			}

			$normalized[ $day_key ] = array(
				'use_custom' => $use_custom,
				'time_slots' => $time_slots,
			);
		}

		return $normalized;
	}

	/**
	 * Attempt to convert legacy day values into the new structure.
	 *
	 * @param mixed $value Raw value for a day.
	 * @return array<string, mixed>|null
	 */
	private function convert_legacy_day_value( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		if ( array_key_exists( 'use_custom', $value ) || array_key_exists( 'time_slots', $value ) ) {
			if ( array_key_exists( 'use_basic', $value ) && ! array_key_exists( 'use_custom', $value ) ) {
				$value['use_custom'] = ! empty( $value['use_basic'] );
				unset( $value['use_basic'] );
			}

			return $value;
		}

		if ( array_key_exists( 'use_basic', $value ) ) {
			$use_basic  = ! empty( $value['use_basic'] );
			$time_slots = isset( $value['time_slots'] ) && is_array( $value['time_slots'] ) ? $value['time_slots'] : array();

			return array(
				'use_custom' => ! $use_basic,
				'time_slots' => $time_slots,
			);
		}

		$enabled = ! empty( $value['enabled'] );
		$start   = isset( $value['start'] ) ? (string) $value['start'] : '';
		$end     = isset( $value['end'] ) ? (string) $value['end'] : '';

		if ( ! $enabled || '' === $start || '' === $end ) {
			return array(
				'use_custom' => false,
				'time_slots' => array(),
			);
		}

		return array(
			'use_custom' => true,
			'time_slots' => array(
				array(
					'start' => $start,
					'end'   => $end,
				),
			),
		);
	}
}
