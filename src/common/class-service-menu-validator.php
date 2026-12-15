<?php
/**
 * サービスメニューの保存経路に依存しない検証と整形。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Common;

use VKBookingManager\PostTypes\Service_Menu_Post_Type as Menu;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\Staff\Staff_Editor;
use VKBookingManager\Multilingual\Service_Menu_Texts;
use VKBookingManager\Multilingual\Multilingual_Labels;

/**
 * 保存済みメタと部分入力から、保存する値・削除・矛盾・調整を返す。
 */
class Service_Menu_Validator {
	/**
	 * 保存済みメタを単一値の配列で取得する（未保存のメタは含めない）。
	 *
	 * @param int $post_id 投稿 ID。
	 * @return array 保存済みメタ。
	 */
	public static function snapshot( int $post_id ): array {
		$values = array();
		foreach ( get_post_meta( $post_id ) as $key => $rows ) {
			$values[ $key ] = maybe_unserialize( $rows[0] );
		}
		return $values;
	}

	/**
	 * 版・業種・機能の現在の条件を取得する。
	 *
	 * @return array 検証条件。
	 */
	public static function context(): array {
		return array(
			'pro'             => class_exists( 'Free_Version_Deactivator' ) && \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE ),
			'capacity'        => Staff_Editor::is_slot_capacity_enabled(),
			'nomination'      => Staff_Editor::is_nomination_enabled(),
			'lodging'         => Industry_Presets::supports( 'lodging' ),
			'per_booking'     => Industry_Presets::supports( 'per_booking_price' ),
			'locales'         => Multilingual_Labels::get_locales(),
			'unfiltered_html' => current_user_can( 'unfiltered_html' ),
		);
	}

	/**
	 * メタ名をキーにした部分入力を検証する。省略は保持、配列は置換、空値は解除する。
	 *
	 * 検証自体は書き込みも通知の表示もしない。errors は一部の項目を前回値へ戻す矛盾、
	 * adjustments は後続の厳格な呼び出し側が保存前に判定できる変更前後の値。
	 *
	 * @param array $saved 保存済みメタ。
	 * @param array $input 送信されたメタ。
	 * @param array $context 版・機能条件（context() の戻り値）。
	 * @return array values・delete_meta・errors・notices・adjustments・notice_groups。
	 */
	public static function validate( array $saved, array $input, array $context ): array {
		$result = self::validate_state( $saved, $input, $context );
		if ( empty( $context['strict'] ) ) {
			return $result;
		}
		// 厳格な呼び出しでは、入力が無くても出る結果（保存済みの状態が原因のもの）を入力の結果と分ける。
		return self::exclude_saved_state_results( $result, self::validate_state( $saved, array(), $context ), $input );
	}

	/**
	 * 保存済みの状態だけで出る矛盾・整形を、入力が触れていない限り結果から除く。
	 *
	 * 自動保存などで残った矛盾や廃止メタの削除が原因で、関係のない項目の更新まで断られたり、
	 * 依頼していない項目の変更として許可の確認や応答に含まれたりするのを防ぐ。
	 *
	 * @param array $result 入力を重ねた検証結果。
	 * @param array $baseline 入力なしの検証結果。
	 * @param array $input 部分入力。
	 * @return array 入力が原因の結果だけを残した検証結果。
	 */
	private static function exclude_saved_state_results( array $result, array $baseline, array $input ): array {
		$is_saved_state = static function ( string $key, array $list ) use ( $input ): bool {
			return ! array_key_exists( $key, $input ) && in_array( $key, $list, true );
		};
		// 入力が触れていない項目の矛盾は、保存済みの状態と同じものなら返さない。
		$result['errors'] = array_values(
			array_filter(
				$result['errors'],
				static fn( $error ) => ! in_array( $error, $baseline['errors'], true ) || array_intersect( $error['fields'], array_keys( $input ) )
			)
		);
		// 入力なしでも同じ値へ整える・削除する項目は、入力による変更として返さない。
		foreach ( $result['values'] as $key => $value ) {
			if ( $is_saved_state( (string) $key, array_keys( $baseline['values'] ) ) && $baseline['values'][ $key ] == $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 数値文字列と数値は同じ保存値として扱う。
				unset( $result['values'][ $key ] );
			}
		}
		$result['delete_meta'] = array_values( array_filter( $result['delete_meta'], static fn( $key ) => ! $is_saved_state( $key, $baseline['delete_meta'] ) ) );
		$result['adjustments'] = array_values( array_filter( $result['adjustments'], static fn( $adjustment ) => array_key_exists( $adjustment['field'], $input ) || ! in_array( $adjustment, $baseline['adjustments'] ) ) ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- 数値文字列と数値は同じ値として比較する。
		return $result;
	}

	/**
	 * 部分入力を重ねた状態を検証・整形する（validate() の本体）。
	 *
	 * @param array $saved 保存済みメタ。
	 * @param array $input 送信されたメタ。
	 * @param array $context 版・機能条件。
	 * @return array values・delete_meta・errors・notices・adjustments・notice_groups。
	 */
	private static function validate_state( array $saved, array $input, array $context ): array {
		// AI は矛盾を保存前に断り、画面の保存では整形を継続する。
		$strict_errors = ! empty( $context['strict'] ) ? self::strict_errors( $saved, $input, $context ) : array();
		$state         = array_replace( $saved, $input );
		$simple_keys   = array( '_vkbm_reservation_deadline_hours', '_vkbm_max_advance_booking_days', '_vkbm_online_unavailable', '_vkbm_disable_nomination', '_vkbm_disable_nomination_fee', '_vkbm_fixed_start_times' );
		foreach ( array( '_vkbm_reservation_deadline_hours', '_vkbm_max_advance_booking_days' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$state[ $key ] = '' === $input[ $key ] ? '' : (string) max( 0, (int) $input[ $key ] );
			}
		}
		foreach ( array( '_vkbm_online_unavailable', '_vkbm_disable_nomination', '_vkbm_disable_nomination_fee' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$state[ $key ] = rest_sanitize_boolean( $input[ $key ] ) ? '1' : '';
			}
		}
		if ( isset( $input['_vkbm_fixed_start_times'] ) ) {
			$state['_vkbm_fixed_start_times'] = array_values( array_unique( $input['_vkbm_fixed_start_times'] ) );
			sort( $state['_vkbm_fixed_start_times'] );
		}
		$preserved     = array();
		$notices       = array();
		$notice_groups = array();
		$errors        = $strict_errors;
		$capacity_keys = array(
			Menu::META_MAX_CAPACITY,
			Menu::META_MIN_CAPACITY,
			Menu::META_ALLOW_MULTIPLE_GUESTS,
			Menu::META_PRICE_TIERS,
			Menu::META_EXCLUSIVE_WHEN_BOOKED,
			Menu::META_EXCLUSIVE_USER_SELECTABLE,
			Menu::META_EXCLUSIVE_FEE_PER_PERSON,
			Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS,
		);
		// 非表示の機能に対する入力は、編集画面と同じ削除／保持方針に揃える。
		if ( ! $context['pro'] ) {
			foreach ( $capacity_keys as $key ) {
				unset( $state[ $key ] );
			}
		} elseif ( ! $context['capacity'] ) {
			$preserved = $capacity_keys;
			foreach ( $capacity_keys as $key ) {
				unset( $state[ $key ] );
				if ( array_key_exists( $key, $saved ) ) {
					$state[ $key ] = $saved[ $key ];
				}
			}
		} else {
			$maximum = max( 1, (int) ( $state[ Menu::META_MAX_CAPACITY ] ?? 1 ) );
			// 省略された未保存の項目は、既定値のメタを新設しない。
			if ( array_key_exists( Menu::META_MAX_CAPACITY, $state ) ) {
				$state[ Menu::META_MAX_CAPACITY ] = $maximum;
			}
			$state[ Menu::META_MIN_CAPACITY ] = min( $maximum, max( 0, (int) ( $state[ Menu::META_MIN_CAPACITY ] ?? 0 ) ) );
			if ( ! $state[ Menu::META_MIN_CAPACITY ] ) {
				unset( $state[ Menu::META_MIN_CAPACITY ] );
			}
			if ( ! rest_sanitize_boolean( $state[ Menu::META_ALLOW_MULTIPLE_GUESTS ] ?? false ) ) {
				foreach ( array_slice( $capacity_keys, 2 ) as $key ) {
					unset( $state[ $key ] );
				}
			} else {
				$state[ Menu::META_ALLOW_MULTIPLE_GUESTS ] = true;
				$state[ Menu::META_PRICE_TIERS ]           = Price_Tiers::sanitize_tiers( $state[ Menu::META_PRICE_TIERS ] ?? array() );
				if ( ! empty( $state[ Menu::META_EXCLUSIVE_WHEN_BOOKED ] ) ) {
					$state[ Menu::META_EXCLUSIVE_WHEN_BOOKED ] = true;
					unset( $state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ] );
				} else {
					unset( $state[ Menu::META_EXCLUSIVE_WHEN_BOOKED ] );
				}
				if ( empty( $state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ] ) ) {
					unset( $state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ], $state[ Menu::META_EXCLUSIVE_FEE_PER_PERSON ], $state[ Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS ] );
				} else {
					$state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ] = true;
					foreach ( array( Menu::META_EXCLUSIVE_FEE_PER_PERSON, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS ) as $key ) {
						$state[ $key ] = max( 0, (int) ( $state[ $key ] ?? 0 ) );
						if ( ! $state[ $key ] ) {
							unset( $state[ $key ] );
						}
					}
				}
			}
		}
		unset( $state[ Menu::META_MAX_GUESTS_PER_BOOKING ] );

		// 業種で使えない設定は送信しても書き換えない。
		$industry_fields = array(
			'lodging'     => array( Menu::META_BOOKING_UNIT, Menu::META_NIGHT_PRICE_UNIT, Menu::META_CHECK_IN_TIME, Menu::META_CHECK_OUT_TIME, Menu::META_LATEST_CHECK_IN_TIME, Menu::META_NIGHT_EXTRA_GUEST_ENABLED, Menu::META_NIGHT_INCLUDED_GUESTS, Menu::META_NIGHT_PRICE_PRE_HOLIDAY, Menu::META_NIGHT_PRICE_SPECIAL ),
			'per_booking' => array( Menu::META_PRICE_UNIT, Menu::META_EXTRA_GUEST_ENABLED, Menu::META_INCLUDED_GUESTS ),
		);
		foreach ( $industry_fields as $feature => $keys ) {
			if ( $context[ $feature ] ) {
				continue;
			}
			$preserved = array_merge( $preserved, $keys );
			foreach ( $keys as $key ) {
				unset( $state[ $key ] );
				if ( array_key_exists( $key, $saved ) ) {
					$state[ $key ] = $saved[ $key ];
				}
			}
		}
		foreach ( array(
			Menu::META_BOOKING_UNIT     => Menu::BOOKING_UNIT_NIGHT,
			Menu::META_NIGHT_PRICE_UNIT => Menu::NIGHT_PRICE_UNIT_PER_ROOM,
			Menu::META_PRICE_UNIT       => Booking_Price::UNIT_PER_BOOKING,
		) as $key => $allowed ) {
			if ( ( in_array( $key, array( Menu::META_PRICE_UNIT ), true ) ? $context['per_booking'] : $context['lodging'] ) && array_key_exists( $key, $input ) && ! in_array( $state[ $key ] ?? '', array( $allowed ), true ) ) {
				unset( $state[ $key ] );
			}
		}
		foreach ( array( Menu::META_CHECK_IN_TIME, Menu::META_CHECK_OUT_TIME ) as $key ) {
			if ( $context['lodging'] && array_key_exists( $key, $input ) ) {
				$state[ $key ] = Menu::sanitize_time_value( $state[ $key ] ?? '' );
			}
		}
		$is_night             = $context['lodging'] && Menu::BOOKING_UNIT_NIGHT === ( $state[ Menu::META_BOOKING_UNIT ] ?? '' );
		$selected_per_booking = $context['per_booking'] && Booking_Price::is_per_booking( $state[ Menu::META_PRICE_UNIT ] ?? '' );
		$selected_per_room    = $context['lodging'] && Menu::NIGHT_PRICE_UNIT_PER_ROOM === ( $state[ Menu::META_NIGHT_PRICE_UNIT ] ?? '' );
		$is_per_booking       = ! $is_night && $selected_per_booking;
		$is_per_room          = $is_night && $selected_per_room;

		if ( array_intersect_key( $input, array_flip( array( Menu::META_RESERVATION_DAY_TYPE, Reservation_Day::META_CUSTOM_WEEKDAYS, Reservation_Day::META_CUSTOM_DATES ) ) ) ) {
			$reservation_day_type = Reservation_Day::sanitize_type( is_string( $state[ Menu::META_RESERVATION_DAY_TYPE ] ?? null ) ? $state[ Menu::META_RESERVATION_DAY_TYPE ] : '' );
			// 曜日指定（頻度 × 曜日）・日付指定（単日・期間）の詳細設定をサニタイズする。
			// 排他だが、切替時に非表示側の入力を保持するため両方とも常に保存する（選択中の種別のみ有効化）。
			$raw_weekdays = ( isset( $state[ Reservation_Day::META_CUSTOM_WEEKDAYS ] ) && is_array( $state[ Reservation_Day::META_CUSTOM_WEEKDAYS ] ) ) ? $state[ Reservation_Day::META_CUSTOM_WEEKDAYS ] : array();
			$raw_dates    = ( isset( $state[ Reservation_Day::META_CUSTOM_DATES ] ) && is_array( $state[ Reservation_Day::META_CUSTOM_DATES ] ) ) ? $state[ Reservation_Day::META_CUSTOM_DATES ] : array();
			// 種別だけの入力で、未送信の行を削除しない。
			$custom_weekdays = array_key_exists( Reservation_Day::META_CUSTOM_WEEKDAYS, $input ) ? Weekday_Rule::sanitize_rules( $raw_weekdays ) : $raw_weekdays;
			// 過去日のみの日付指定は「常に予約不可」を招くため、当日基準（サイトのタイムゾーン）で除外する。
			$today        = wp_date( 'Y-m-d' );
			$custom_dates = array_key_exists( Reservation_Day::META_CUSTOM_DATES, $input ) ? Reservation_Day::sanitize_custom_dates( $raw_dates, $today ) : $raw_dates;

			// 予約可能日の保存に関する管理画面通知（空選択防止・部分破棄）を組み立てる。
			$reservation_day_notices = array();

			// 空選択の防止（design-rules: 注意書きではなくシステム側で防ぐ）。
			// 曜日指定／日付指定を選んだのに有効な行が0件だと全曜日が不可になるため、種別を指定なしへ戻し理由を通知する。
			if ( Reservation_Day::TYPE_CUSTOM_WEEKDAY === $reservation_day_type && empty( $custom_weekdays ) ) {
				$reservation_day_type      = Reservation_Day::TYPE_NONE;
				$reservation_day_notices[] = __( 'No valid day-of-week rows were found, so the reservation date was reset to "Not specified".', 'vk-booking-manager' );
			} elseif ( Reservation_Day::TYPE_CUSTOM_DATE === $reservation_day_type && empty( $custom_dates ) ) {
				$reservation_day_type      = Reservation_Day::TYPE_NONE;
				$reservation_day_notices[] = __( 'No valid date rows were found, so the reservation date was reset to "Not specified".', 'vk-booking-manager' );
			} elseif ( Reservation_Day::TYPE_CUSTOM_WEEKDAY === $reservation_day_type
			&& count( $custom_weekdays ) < self::count_meaningful_weekday_rows( $raw_weekdays ) ) {
				// 選択中の種別が曜日指定で、入力のあった行の一部だけが破棄された場合に通知する（サイレント破棄の可視化）。
				$reservation_day_notices[] = __( 'Some invalid day-of-week rows were not saved.', 'vk-booking-manager' );
			} elseif ( Reservation_Day::TYPE_CUSTOM_DATE === $reservation_day_type
			&& count( $custom_dates ) < self::count_meaningful_date_rows( $raw_dates ) ) {
				// 選択中の種別が日付指定で、入力のあった行の一部だけ（過去日・開始と終了が逆など）が破棄された場合に通知する。
				$reservation_day_notices[] = __( 'Some invalid dates (past dates, or start after end) were not saved.', 'vk-booking-manager' );
			}

			$state[ Menu::META_RESERVATION_DAY_TYPE ]       = $reservation_day_type;
			$state[ Reservation_Day::META_CUSTOM_WEEKDAYS ] = $custom_weekdays;
			$state[ Reservation_Day::META_CUSTOM_DATES ]    = $custom_dates;
			$notices                                        = array_merge( $notices, $reservation_day_notices );
			$notice_groups['reservation_day']               = $reservation_day_notices;
		}

		// 逆転した提供期間は、期間の項目だけ前回値へ戻す。
		$period_keys = array( Service_Period::META_START, Service_Period::META_END, Service_Period::META_MODE );
		if ( array_intersect_key( $input, array_flip( $period_keys ) ) || $is_night ) {
			$mode       = $is_night ? 'range' : Service_Period::sanitize_mode( $state[ Service_Period::META_MODE ] ?? '' );
			$start      = Service_Period::sanitize_date( $state[ Service_Period::META_START ] ?? '' );
			$stored_end = Service_Period::sanitize_date( $state[ Service_Period::META_END ] ?? '' );
			$end        = 'single' === $mode ? $start : $stored_end;
			$message    = '';
			// 日付を省略したモードだけの変更では、保存済みの終了日を黙って書き換えない。
			$single_without_date = ! array_key_exists( Service_Period::META_START, $input ) && $start !== $stored_end;
			if ( 'single' === $mode && ( '' === $start || $single_without_date ) ) {
				$message = __( 'Enter a valid event date and save again. The previous service period was kept.', 'vk-booking-manager' );
			} elseif ( Service_Period::is_reversed( $start, $end ) ) {
				$message = Nomination_Min_Guests_Message::join_sentences(
					__( 'The start of the service period was later than its end, so the service period was saved with its previous values.', 'vk-booking-manager' ),
					__( 'Check the dates and save again.', 'vk-booking-manager' )
				);
			}
			if ( '' !== $message ) {
				if ( ! empty( $context['strict'] ) ) {
					$message = __( 'The service period is inconsistent (set the start date on or before the end date, and specify a valid event date for a single day).', 'vk-booking-manager' );
				}
				$errors[]  = array(
					'code'    => 'invalid_service_period',
					'fields'  => $period_keys,
					'message' => $message,
				);
				$notices[] = $message;
				foreach ( $period_keys as $key ) {
					unset( $state[ $key ] );
					if ( array_key_exists( $key, $saved ) ) {
						$state[ $key ] = $saved[ $key ];
					}
				}
			} else {
				$state[ Service_Period::META_START ] = $start;
				$state[ Service_Period::META_END ]   = $end;
				$state[ Service_Period::META_MODE ]  = $mode;
			}
		}
		// 最終チェックインの逆転は、最終時刻だけ保存しない。
		$key = Menu::META_LATEST_CHECK_IN_TIME;
		if ( $context['lodging'] && ( array_key_exists( $key, $input ) || array_key_exists( Menu::META_CHECK_IN_TIME, $input ) ) ) {
			$time     = Menu::sanitize_time_value( $state[ $key ] ?? '' );
			$check_in = Menu::sanitize_time_value( $state[ Menu::META_CHECK_IN_TIME ] ?? '' );
			$check_in = '' === $check_in ? Menu::DEFAULT_CHECK_IN_TIME : $check_in;
			if ( '' !== $time && $time < $check_in ) {
				$message = __( 'The latest check-in time was not saved because it was earlier than the check-in time.', 'vk-booking-manager' );
				if ( ! empty( $context['strict'] ) ) {
					$message = __( 'The latest check-in time is earlier than the check-in time (set the latest check-in time at or after the check-in time, or clear it with an empty string).', 'vk-booking-manager' );
				}
				$errors[]  = array(
					'code'    => 'invalid_latest_check_in',
					'fields'  => array( $key, Menu::META_CHECK_IN_TIME ),
					'message' => $message,
				);
				$notices[] = $message;
				unset( $state[ $key ] );
				if ( array_key_exists( $key, $saved ) ) {
					$state[ $key ] = $saved[ $key ];
				}
			} else {
				$state[ $key ] = $time;
			}
		}

		// 追加料金の設定は予約の単位を切り替えても保持するため、料金の単位の選択値で保存する。
		foreach ( array(
			array( 'lodging', Menu::META_NIGHT_INCLUDED_GUESTS, Menu::META_NIGHT_EXTRA_GUEST_ENABLED, $selected_per_room, $is_per_room ),
			array( 'per_booking', Menu::META_INCLUDED_GUESTS, Menu::META_EXTRA_GUEST_ENABLED, $selected_per_booking, $is_per_booking ),
		) as $rule ) {
			list( $feature, $included_key, $enabled_key, $active, $in_use ) = $rule;
			if ( ! $context[ $feature ] ) {
				continue;
			}
			// 外部ツール経由（strict）では、実際の予約の単位・料金の単位で使っていない人数は定員に合わせて丸めず、保存済みのまま残す。
			if ( array_key_exists( $included_key, $state ) && ( empty( $context['strict'] ) ? true : $in_use ) ) {
				$requested_guests       = max( 1, (int) $state[ $included_key ] );
				$maximum                = max( 1, (int) ( $state[ Menu::META_MAX_CAPACITY ] ?? 1 ) );
				$state[ $included_key ] = $context['pro'] && $context['capacity'] ? min( $maximum, $requested_guests ) : $requested_guests;
				if ( $active && ! empty( $state[ $enabled_key ] ) && $state[ $included_key ] < $requested_guests ) {
					$notices[] = sprintf(
						/* translators: %d: 基本料金に含められる最大人数。 */
						'lodging' === $feature ? __( 'The number of guests included in the basic price exceeded the maximum guests per room, so it was reduced to %d.', 'vk-booking-manager' ) : __( 'The number of guests included in the basic price exceeded the maximum guests per tour, so it was reduced to %d.', 'vk-booking-manager' ),
						$maximum
					);
				}
			}
			if ( $context['pro'] && $context['capacity'] && $active && ! empty( $state[ $enabled_key ] ) ) {
				$state[ Menu::META_PRICE_TIERS ] = Price_Tiers::sanitize_tiers( $input[ Menu::META_PRICE_TIERS ] ?? $saved[ Menu::META_PRICE_TIERS ] ?? array() );
				if ( empty( $state[ Menu::META_PRICE_TIERS ] ) ) {
					$notices[] = __( 'No price category is entered, so the extra guest fee is not added to the price. Enter at least one price category to charge the extra guest fee.', 'vk-booking-manager' );
				}
			}
		}
		if ( $is_night || $is_per_booking ) {
			unset( $state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ], $state[ Menu::META_EXCLUSIVE_FEE_PER_PERSON ], $state[ Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS ] );
		}
		if ( ( $is_per_room && empty( $state[ Menu::META_NIGHT_EXTRA_GUEST_ENABLED ] ) ) || ( $is_per_booking && empty( $state[ Menu::META_EXTRA_GUEST_ENABLED ] ) ) ) {
			unset( $state[ Menu::META_PRICE_TIERS ] );
			if ( $is_per_booking && ! empty( Price_Tiers::normalize_tiers( $saved[ Menu::META_PRICE_TIERS ] ?? array() ) ) ) {
				$notices[] = __( 'The price unit is "Per tour", so the price categories were deleted.', 'vk-booking-manager' );
			}
		}
		if ( $is_night ) {
			$state[ Menu::META_HIDE_PRICE ] = '0';
		}

		if ( array_key_exists( Service_Menu_Texts::META_KEY, $input ) ) {
			$state[ Service_Menu_Texts::META_KEY ] = Service_Menu_Texts::sanitize_input( $input[ Service_Menu_Texts::META_KEY ], $context['locales'] ?? array(), $context['unfiltered_html'] ?? false );
		}

		// 明示的な解除と従属メタの削除を、書き込み値と分離する。
		$delete      = array();
		$values      = array();
		$adjustments = array();
		$requested   = array_replace( $saved, $input );
		$managed     = array_merge( $simple_keys, $capacity_keys, $period_keys, $industry_fields['lodging'], $industry_fields['per_booking'], array( Menu::META_MAX_GUESTS_PER_BOOKING, Menu::META_HIDE_PRICE, Menu::META_RESERVATION_DAY_TYPE, Reservation_Day::META_CUSTOM_WEEKDAYS, Reservation_Day::META_CUSTOM_DATES, Service_Menu_Texts::META_KEY ) );
		foreach ( array_unique( array_merge( array_keys( $requested ), array_keys( $state ) ) ) as $key ) {
			if ( ! in_array( $key, $managed, true ) ) {
				continue;
			}
			$value      = $state[ $key ] ?? null;
			$keep_empty = array_key_exists( $key, $state ) && array_key_exists( $key, $saved ) && $saved[ $key ] === $value && ( ! array_key_exists( $key, $input ) || in_array( $key, $preserved, true ) );
			if ( ! $keep_empty && ( null === $value || '' === $value || array() === $value || false === $value ) ) {
				$delete[] = $key;
				unset( $state[ $key ] );
			} elseif ( array_key_exists( $key, $input ) || ! array_key_exists( $key, $saved ) || $saved[ $key ] !== $value ) {
				$values[ $key ] = $value;
			}
			$before = $requested[ $key ] ?? null;
			$after  = $state[ $key ] ?? null;
			if ( $before != $after ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 保存済みの数値文字列と数値は同じ値として比較する。
				$adjustments[] = array(
					'field' => $key,
					'from'  => $before,
					'to'    => $after,
				);
			}
		}
		return array(
			'values'        => $values,
			'delete_meta'   => $delete,
			'errors'        => $errors,
			'notices'       => $notices,
			'adjustments'   => $adjustments,
			'notice_groups' => $notice_groups,
		);
	}

	/**
	 * 部分入力を重ねた状態の利用条件と矛盾を検証する（書き込みは行わない）。
	 *
	 * @param array $saved 保存済みメタ。
	 * @param array $input 部分入力。
	 * @param array $context 版・業種・機能条件。
	 * @return array 項目・理由・直し方を持つエラー一覧。
	 */
	private static function strict_errors( array $saved, array $input, array $context ): array {
		$state           = array_replace( $saved, $input );
		$errors          = array();
		$add             = static function ( array $fields, string $reason ) use ( &$errors ): void {
			$errors[] = array(
				'code'    => 'invalid_booking_fields',
				'fields'  => $fields,
				'message' => $reason,
			);
		};
		$capacity_fields = array( Menu::META_MAX_CAPACITY, Menu::META_MIN_CAPACITY, Menu::META_ALLOW_MULTIPLE_GUESTS, Menu::META_PRICE_TIERS, Menu::META_EXCLUSIVE_WHEN_BOOKED, Menu::META_EXCLUSIVE_USER_SELECTABLE, Menu::META_EXCLUSIVE_FEE_PER_PERSON, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS, Menu::META_EXTRA_GUEST_ENABLED, Menu::META_INCLUDED_GUESTS );
		$night           = $context['lodging'] && Menu::BOOKING_UNIT_NIGHT === ( $state[ Menu::META_BOOKING_UNIT ] ?? '' );
		$tour            = ! $night && $context['per_booking'] && Booking_Price::is_per_booking( $state[ Menu::META_PRICE_UNIT ] ?? '' );
		$per_room        = $night && Menu::NIGHT_PRICE_UNIT_PER_ROOM === ( $state[ Menu::META_NIGHT_PRICE_UNIT ] ?? '' );
		$night_only      = array( Menu::META_NIGHT_PRICE_PRE_HOLIDAY, Menu::META_NIGHT_PRICE_SPECIAL, Menu::META_CHECK_IN_TIME, Menu::META_LATEST_CHECK_IN_TIME, Menu::META_CHECK_OUT_TIME );
		$per_room_only   = array( Menu::META_NIGHT_EXTRA_GUEST_ENABLED, Menu::META_NIGHT_INCLUDED_GUESTS );
		// 使えない項目は、解除の入力も黙って捨てず理由を返す。
		foreach ( $input as $key => $value ) {
			$reason = '';
			if ( in_array( $key, $capacity_fields, true ) && ( ! $context['pro'] || ! $context['capacity'] ) ) {
				$reason = __( 'This item is not available on this site (it requires the Pro version and the booking slot capacity feature, so remove it from the input or check the basic settings).', 'vk-booking-manager' );
			} elseif ( in_array( $key, array( Menu::META_EXTRA_GUEST_ENABLED, Menu::META_INCLUDED_GUESTS ), true ) && ! $tour ) {
				$reason = __( 'This item is not available on this site (it is only used for the activity price per tour, so remove it from the input).', 'vk-booking-manager' );
			} elseif ( '_vkbm_disable_nomination' === $key && ( ! $context['pro'] || empty( $context['nomination'] ) || $night ) ) {
				$reason = __( 'This item is not available on this site (it is only used for time slots where the Pro nomination feature is enabled, so remove it from the input).', 'vk-booking-manager' );
			} elseif ( '_vkbm_disable_nomination_fee' === $key && ( $context['lodging'] || empty( $context['nomination'] ) || ! empty( $state['_vkbm_disable_nomination'] ) ) ) {
				$reason = __( 'This item is not available on this site (it is only used when nomination is enabled for both the site and the menu outside of lodging, so remove it from the input or enable nomination).', 'vk-booking-manager' );
			} elseif ( $night && '_vkbm_fixed_start_times' === $key ) {
				$reason = __( 'This item is not available on this site (it is only used for time slots, so remove it from the input).', 'vk-booking-manager' );
			} elseif ( ! $context['lodging'] && in_array( $key, array_merge( $night_only, $per_room_only ), true ) ) {
				$reason = __( 'This item is not available on this site (it is only used when the industry preset is lodging, so remove it from the input).', 'vk-booking-manager' );
			} elseif ( ! $night && in_array( $key, array_merge( $night_only, $per_room_only ), true ) ) {
				$reason = __( 'This item is not available for this service menu (it is only used for per-night plans, so remove it from the input).', 'vk-booking-manager' );
			} elseif ( ! $per_room && in_array( $key, $per_room_only, true ) ) {
				$reason = __( 'This item is not available for this service menu (it is only used for per-night plans priced per room, so remove it from the input).', 'vk-booking-manager' );
			}
			if ( ! $reason && Menu::META_MIN_CAPACITY === $key && $night && Menu::NIGHT_PRICE_UNIT_PER_ROOM === ( $state[ Menu::META_NIGHT_PRICE_UNIT ] ?? '' ) ) {
				$reason = __( 'This item is not available on this site (a minimum number of guests is not set for per-room per-night pricing, so remove it from the input).', 'vk-booking-manager' );
			}
			if ( $reason ) {
				$add( array( $key ), $reason );
			}
		}
		$maximum = max( 1, (int) ( $state[ Menu::META_MAX_CAPACITY ] ?? 1 ) );
		$minimum = (int) ( $state[ Menu::META_MIN_CAPACITY ] ?? 0 );
		if ( $minimum > $maximum ) {
			$add( array( Menu::META_MIN_CAPACITY, Menu::META_MAX_CAPACITY ), __( 'The minimum number of guests exceeds the capacity (set the minimum at or below the capacity, or increase the capacity).', 'vk-booking-manager' ) );
		}
		foreach ( array( Menu::META_MAX_CAPACITY, Menu::META_INCLUDED_GUESTS, Menu::META_NIGHT_INCLUDED_GUESTS ) as $key ) {
			if ( isset( $input[ $key ] ) && '' !== $input[ $key ] && (int) $input[ $key ] < 1 ) {
				$add( array( $key ), __( 'Specify 1 or more for the number of guests (specify an empty string to restore the default).', 'vk-booking-manager' ) );
			}
		}
		if ( $tour && (int) ( $state[ Menu::META_INCLUDED_GUESTS ] ?? 1 ) > $maximum ) {
			$add( array( Menu::META_INCLUDED_GUESTS, Menu::META_MAX_CAPACITY ), __( 'The number of guests included in the basic price exceeds the capacity (set it at or below the capacity, or increase the capacity).', 'vk-booking-manager' ) );
		}
		if ( $per_room && $context['pro'] && $context['capacity'] && (int) ( $state[ Menu::META_NIGHT_INCLUDED_GUESTS ] ?? 1 ) > $maximum ) {
			$add( array( Menu::META_NIGHT_INCLUDED_GUESTS, Menu::META_MAX_CAPACITY ), __( 'The number of guests included in the basic price exceeds the maximum guests per room (set it at or below the maximum guests per room, or increase the maximum guests per room).', 'vk-booking-manager' ) );
		}
		if ( $tour && array_key_exists( Menu::META_ALLOW_MULTIPLE_GUESTS, $input ) && ! $input[ Menu::META_ALLOW_MULTIPLE_GUESTS ] ) {
			$add( array( Menu::META_ALLOW_MULTIPLE_GUESTS ), __( 'Booking multiple guests at once is always enabled for the price per tour (remove this item from the input).', 'vk-booking-manager' ) );
		}
		if ( ! empty( $input[ Menu::META_INCLUDED_GUESTS ] ) && empty( $state[ Menu::META_EXTRA_GUEST_ENABLED ] ) ) {
			$add( array( Menu::META_INCLUDED_GUESTS, Menu::META_EXTRA_GUEST_ENABLED ), __( 'The number of guests included in the basic price requires the extra guest fee (enable the extra guest fee, or clear this item).', 'vk-booking-manager' ) );
		}
		if ( $per_room && ! empty( $input[ Menu::META_NIGHT_INCLUDED_GUESTS ] ) && empty( $state[ Menu::META_NIGHT_EXTRA_GUEST_ENABLED ] ) ) {
			$add( array( Menu::META_NIGHT_INCLUDED_GUESTS, Menu::META_NIGHT_EXTRA_GUEST_ENABLED ), __( 'The number of guests included in the basic price requires the extra guest fee (enable the extra guest fee, or clear this item).', 'vk-booking-manager' ) );
		}
		if ( 'single' === ( $state[ Service_Period::META_MODE ] ?? '' ) && array_key_exists( Service_Period::META_END, $input ) && ( $input[ Service_Period::META_END ] ?? '' ) !== ( $state[ Service_Period::META_START ] ?? '' ) ) {
			$add( array( Service_Period::META_START, Service_Period::META_END ), __( 'A single-day service period needs the same start and end date (set the end date to the start date, or switch to the period mode).', 'vk-booking-manager' ) );
		}
		$multi = ! empty( $state[ Menu::META_ALLOW_MULTIPLE_GUESTS ] ) || $tour || $night;
		foreach ( array( Menu::META_MIN_CAPACITY, Menu::META_PRICE_TIERS, Menu::META_EXCLUSIVE_WHEN_BOOKED, Menu::META_EXCLUSIVE_USER_SELECTABLE ) as $key ) {
			if ( ! empty( $input[ $key ] ) && ( ! $multi || $maximum < 2 ) ) {
				$add( array( $key, Menu::META_ALLOW_MULTIPLE_GUESTS, Menu::META_MAX_CAPACITY ), __( 'Booking multiple guests at once and a capacity of 2 or more are required (set both, or clear this item).', 'vk-booking-manager' ) );
			}
		}
		if ( ! empty( $state[ Menu::META_EXCLUSIVE_WHEN_BOOKED ] ) && ! empty( $state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ] ) ) {
			$add( array( Menu::META_EXCLUSIVE_WHEN_BOOKED, Menu::META_EXCLUSIVE_USER_SELECTABLE ), __( 'Exclusive booking and exclusive booking chosen by the customer cannot be used together (set one of them to false).', 'vk-booking-manager' ) );
		}
		foreach ( array( Menu::META_EXCLUSIVE_USER_SELECTABLE, Menu::META_EXCLUSIVE_FEE_PER_PERSON, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS ) as $key ) {
			if ( ! empty( $input[ $key ] ) && ( $tour || $night || ( Menu::META_EXCLUSIVE_USER_SELECTABLE !== $key && empty( $state[ Menu::META_EXCLUSIVE_USER_SELECTABLE ] ) ) ) ) {
				$add( array( $key, Menu::META_EXCLUSIVE_USER_SELECTABLE ), __( 'This item is used for time slots and per-person prices where exclusive booking chosen by the customer is enabled (enable the setting it depends on, or clear this item).', 'vk-booking-manager' ) );
			}
		}
		$extra_key = $per_room ? Menu::META_NIGHT_EXTRA_GUEST_ENABLED : Menu::META_EXTRA_GUEST_ENABLED;
		if ( ( $tour || ( $per_room && $context['pro'] && $context['capacity'] ) ) && ! empty( $state[ $extra_key ] ) && empty( $state[ Menu::META_PRICE_TIERS ] ) ) {
			$add( array( Menu::META_PRICE_TIERS, $extra_key ), __( 'The extra guest fee requires price tiers (enter at least one price tier, or set the extra guest fee to false).', 'vk-booking-manager' ) );
		}
		if ( ! empty( $input[ Menu::META_PRICE_TIERS ] ) && ( $tour || $per_room ) && empty( $state[ $extra_key ] ) ) {
			$add( array( Menu::META_PRICE_TIERS, $extra_key ), __( 'This price tier cannot be used with the current price unit (enable the extra guest fee).', 'vk-booking-manager' ) );
		}
		if ( ! empty( $input[ Menu::META_PRICE_TIERS ] ) && $night && ! $per_room && empty( $state[ Menu::META_ALLOW_MULTIPLE_GUESTS ] ) ) {
			$add( array( Menu::META_PRICE_TIERS, Menu::META_ALLOW_MULTIPLE_GUESTS ), __( 'Price tiers for per-guest per-night plans require booking multiple guests at once (set capacity.allow_multiple_guests to true, or clear the price tiers).', 'vk-booking-manager' ) );
		}
		if ( isset( $input[ Menu::META_PRICE_TIERS ] ) && count( Price_Tiers::sanitize_tiers( $input[ Menu::META_PRICE_TIERS ] ) ) < count( $input[ Menu::META_PRICE_TIERS ] ) ) {
			$add( array( Menu::META_PRICE_TIERS ), __( 'A price tier name is empty (enter a name that remains after removing HTML, or remove the row).', 'vk-booking-manager' ) );
		}
		// 休前日・特定日の料金は泊単位だけで使える。泊単位以外では、保存済みと同じ値の送り直しだけ受け付ける。
		if ( isset( $input[ Menu::META_PRICE_TIERS ] ) && ! $night ) {
			$requested_prices = self::tier_extra_prices( $input[ Menu::META_PRICE_TIERS ] );
			$has_extra_prices = array() !== array_filter( $requested_prices, static fn( $pair ) => null !== $pair[0] || null !== $pair[1] );
			if ( $has_extra_prices && self::tier_extra_prices( $saved[ Menu::META_PRICE_TIERS ] ?? array() ) !== $requested_prices ) {
				$add( array( Menu::META_PRICE_TIERS ), __( 'The pre-holiday and special date prices of price tiers are only used for per-night plans on lodging sites (remove pre_holiday_price and special_price from the price tiers).', 'vk-booking-manager' ) );
			}
		}
		foreach ( array( Service_Period::META_START, Service_Period::META_END ) as $key ) {
			if ( ! empty( $state[ $key ] ) && '' === Service_Period::sanitize_date( $state[ $key ] ) ) {
				$add( array( $key ), __( 'This date does not exist (specify a real date in YYYY-MM-DD format, or clear it with an empty string).', 'vk-booking-manager' ) );
			}
		}
		$type = $state[ Menu::META_RESERVATION_DAY_TYPE ] ?? '';
		foreach ( array( Reservation_Day::META_CUSTOM_WEEKDAYS, Reservation_Day::META_CUSTOM_DATES ) as $key ) {
			$rows     = $state[ $key ] ?? array();
			$clean    = Reservation_Day::META_CUSTOM_WEEKDAYS === $key ? Weekday_Rule::sanitize_rules( $rows ) : Reservation_Day::sanitize_custom_dates( $rows, wp_date( 'Y-m-d' ) );
			$selected = Reservation_Day::META_CUSTOM_WEEKDAYS === $key ? 'custom_weekday' : 'custom_date';
			if ( ( $selected === $type && ! $clean ) || ( array_key_exists( $key, $input ) && count( $clean ) < count( $rows ) ) ) {
				$add( array( Menu::META_RESERVATION_DAY_TYPE, $key ), __( 'There are not enough valid rows for the available dates (check the weekdays and frequencies and the real dates, their order and past dates, or set the type to none).', 'vk-booking-manager' ) );
			}
		}
		return $errors;
	}

	/**
	 * 料金区分の各行から、休前日・特定日の料金を行の順に取り出す。
	 *
	 * @param mixed $tiers 料金区分（整形前の値）。
	 * @return array<int, array{0: int|null, 1: int|null}> 行ごとの [休前日の料金, 特定日の料金]。未設定は null。
	 */
	private static function tier_extra_prices( $tiers ): array {
		return array_map( static fn( $tier ) => array( $tier['pre_holiday_price'] ?? null, $tier['special_price'] ?? null ), Price_Tiers::sanitize_tiers( $tiers ) );
	}

	/**
	 * 曜日指定の生入力のうち「入力のあった行」の件数を数える。
	 *
	 * サニタイズ後の件数と比較して、一部の行だけが破棄されたか（部分破棄）を検出するために使う。
	 * 曜日行はセレクトのため通常は頻度・曜日のいずれかに値があり、値の入った行を対象とする。
	 *
	 * @param array $raw 曜日指定の生入力配列。
	 * @return int 入力のあった行数。
	 */
	private static function count_meaningful_weekday_rows( array $raw ): int {
		$count = 0;
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$frequency = trim( (string) ( $row['frequency'] ?? '' ) );
			$weekday   = trim( (string) ( $row['weekday'] ?? '' ) );
			if ( '' !== $frequency || '' !== $weekday ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * 日付指定の生入力のうち「入力のあった行」の件数を数える。
	 *
	 * 単日は日付が入っている行、期間は開始・終了のいずれかが入っている行を「入力あり」とみなす。
	 * サニタイズ後の件数と比較して、過去日・start>end などで一部の行だけが破棄されたか
	 * （部分破棄）を検出するために使う。完全に空の行は対象外（未入力のまま残した行は破棄しても通知しない）。
	 *
	 * @param array $raw 日付指定の生入力配列。
	 * @return int 入力のあった行数。
	 */
	private static function count_meaningful_date_rows( array $raw ): int {
		$count = 0;
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$type = (string) ( $row['type'] ?? '' );
			if ( 'range' === $type ) {
				$start = trim( (string) ( $row['start'] ?? '' ) );
				$end   = trim( (string) ( $row['end'] ?? '' ) );
				if ( '' !== $start || '' !== $end ) {
					++$count;
				}
			} else {
				// 既定は単日として扱う（type 未指定でも date があれば入力ありとみなす）。
				$date = trim( (string) ( $row['date'] ?? '' ) );
				if ( '' !== $date ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * 検証結果を書き込む。呼び出し側で権限・ノンスを確認してから使う。
	 *
	 * @param int   $post_id 投稿 ID。
	 * @param array $result validate() の戻り値。
	 * @return void
	 */
	public static function persist( int $post_id, array $result ): void {
		foreach ( $result['values'] as $key => $value ) {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
		foreach ( $result['delete_meta'] as $key ) {
			delete_post_meta( $post_id, $key );
		}
	}
}
