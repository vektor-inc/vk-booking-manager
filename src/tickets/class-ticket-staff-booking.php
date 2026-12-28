<?php
/**
 * 店舗の予約保存で共有するチケットの検証。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

/** 代理予約と管理操作を同じ業務ルールへ接続する。 */
class Ticket_Staff_Booking {
	/**
	 * 投稿本体の保存後に確定するゴミ箱状態の変更。
	 *
	 * @var array
	 */
	private static array $pending_lifecycle = array();

	/** 定期処理で保留した公開の理由。 */
	public const META_REJECTION = '_vkbm_ticket_publication_rejection';

	/**
	 * 保存開始時の消費状態。
	 *
	 * @var array
	 */
	private static array $previous_used = array();

	/**
	 * 公開要求を保留した予約。
	 *
	 * @var array
	 */
	private static array $pending_publish = array();

	/**
	 * 保存前の予約者。
	 *
	 * @var array
	 */
	private static array $previous_author = array();

	/**
	 * 予約投稿から下書きへ変更して保留した予約。
	 *
	 * @var array
	 */
	private static array $drafted_from_future = array();

	/**
	 * 保存済み通知の再入を区別する予約。
	 *
	 * @var array
	 */
	private static array $saving = array();

	/**
	 * 判定まで保留する公開済み投稿の変更。
	 *
	 * @var array
	 */
	private static array $pending_data = array();

	/**
	 * 投稿本体の変更を拒否する予約。
	 *
	 * @var array
	 */
	private static array $pending_errors = array();

	/**
	 * 同じ予約の保存中かを返す。
	 *
	 * @param int $id 予約。
	 * @return bool 保存中か。
	 */
	public static function is_saving( int $id ): bool {
		return isset( self::$saving[ $id ] );
	}

	/**
	 * 保存と消費に使う予約者を認可済みの値にそろえる。
	 *
	 * @param int $id 予約。
	 * @param int $requested 入力した会員。
	 * @return int 予約者。
	 */
	public static function effective_author( int $id, int $requested ): int {
		return ! \VKBookingManager\Bookings\Booking_Anonymizer::is_anonymized( $id ) && $requested > 0 && current_user_can( 'list_users' ) ? $requested : (int) get_post_field( 'post_author', $id );
	}

	/**
	 * 今回保留した公開要求だけを取り出す。
	 *
	 * @param int $id 予約。
	 * @return bool 公開要求。
	 */
	public static function release_pending_publish( int $id ): bool {
		$pending = isset( self::$pending_publish[ $id ] );
		unset( self::$pending_publish[ $id ] );
		return $pending;
	}

	/**
	 * 同じ復元操作の再入を防ぐ。
	 *
	 * @var bool
	 */
	private bool $restoring = false;

	/**
	 * 匿名化などの本体保守処理だけに許可する投稿者変更。
	 *
	 * @var array
	 */
	private static array $maintenance = array();

	/**
	 * 保守処理による個人情報の除去を通常の予約編集と区別する。
	 *
	 * @param int      $id 予約。
	 * @param callable $save 保守処理。
	 * @return mixed 保存結果。
	 */
	public static function maintain( int $id, callable $save ) {
		$previous                 = self::$maintenance[ $id ] ?? false;
		self::$maintenance[ $id ] = true;
		try {
			return $save();
		} finally {
			if ( $previous ) {
				self::$maintenance[ $id ] = true;
			} else {
				unset( self::$maintenance[ $id ] );
			}
		}
	}

	/**
	 * 代理予約の会員を検証する。
	 *
	 * @param int $member 会員ID。
	 * @return int|\WP_Error 会員または理由。
	 */
	public static function proxy_member( int $member ) {
		if ( ! current_user_can( 'list_users' ) || ! current_user_can( \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS ) ) {
			return new \WP_Error( 'ticket_forbidden', __( 'You cannot search reservers.', 'vk-booking-manager' ), array( 'status' => 403 ) );
		}
		return $member && Ticket_Grants::eligible( $member ) ? $member : new \WP_Error( 'ticket_member_required', __( 'Select the member whose ticket will be used. Register the member and grant a ticket first if needed.', 'vk-booking-manager' ), array( 'status' => 400 ) );
	}

	/**
	 * 枠を使う状態かを返す。
	 *
	 * @param string $status 状態。
	 * @return bool 有効な状態か。
	 */
	public static function active( string $status ): bool {
		return ! in_array( $status, array( '', 'cancelled', 'no_show', 'trash' ), true );
	}

	/**
	 * 消費済み予約の変更と状態復帰を検査する。
	 *
	 * @param int    $id 予約。
	 * @param int    $member 予約者。
	 * @param int    $menu メニュー。
	 * @param string $day 予約日。
	 * @param int    $guests 人数。
	 * @param string $status 状態。
	 * @return true|\WP_Error 許可または理由。
	 */
	public static function guard( int $id, int $member, int $menu, string $day, int $guests, string $status ) {
		if ( ! get_post_meta( $id, Ticket_Booking::META_USED, true ) ) {
			return true;
		}
		if ( ! Ticket_Booking::usage( $id ) && ( 'trash' === get_post_status( $id ) || ( 'cancelled' === get_post_meta( $id, '_vkbm_booking_status', true ) && self::active( $status ) ) ) ) {
			return new \WP_Error( 'ticket_edit_locked', self::locked_message() );
		}
		$changed = (int) get_post_field( 'post_author', $id ) !== $member
			|| (int) get_post_meta( $id, '_vkbm_booking_service_id', true ) !== $menu
			|| max( 1, (int) get_post_meta( $id, '_vkbm_booking_guests', true ) ) !== $guests;
		if ( $changed ) {
			return new \WP_Error( 'ticket_edit_locked', self::locked_message() );
		}
		if ( substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) !== $day ) {
			if ( in_array( get_post_meta( $id, '_vkbm_booking_status', true ), array( 'cancelled', 'no_show' ), true ) ) {
				return Ticket_Booking::error( 'returned' );
			}
			return Ticket_Booking::validate_date( $id, $day );
		}
		return true;
	}

	/**
	 * 保存済みチケットの日付欄の範囲と理由を返す。
	 *
	 * @param int $id 予約。
	 * @return array 日付入力の設定。
	 */
	public static function date_settings( int $id ): array {
		$range = Ticket_Booking::date_range( $id );
		if ( ! $range ) {
			return get_post_meta( $id, Ticket_Booking::META_USED, true ) ? array(
				'readonly'    => true,
				'description' => __( 'The ticket usage record is unavailable, so the reservation date cannot be changed.', 'vk-booking-manager' ),
			) : array();
		}
		$period_error = Ticket_Booking::period_error( $range, substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) );
		$readonly     = is_wp_error( Ticket_Booking::validate_date( $id, substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) ) ) || in_array( get_post_meta( $id, '_vkbm_booking_status', true ), array( 'cancelled', 'no_show' ), true );
		$reason       = $range['cancelled'] ? __( 'The ticket has been cancelled, so the reservation date cannot be changed.', 'vk-booking-manager' ) : __( 'To change the date, first restore the reservation status and save.', 'vk-booking-manager' );
		$period       = $range['ends_on'] ? sprintf( /* translators: 1: 開始日、2: 終了日。 */ __( 'Choose a date from %1$s to %2$s.', 'vk-booking-manager' ), $range['starts_on'], $range['ends_on'] ) : sprintf( /* translators: %s: 開始日。 */ __( 'Choose a date on or after %s while the ticket is active.', 'vk-booking-manager' ), $range['starts_on'] );
		if ( $period_error && ! $range['cancelled'] ) {
			$reason = __( 'The saved date is outside the current ticket period, so the reservation date cannot be changed.', 'vk-booking-manager' );
		}
		return array(
			'readonly'    => (bool) $readonly,
			'min'         => $readonly ? '' : $range['starts_on'],
			'max'         => $readonly ? '' : $range['ends_on'],
			'description' => $readonly ? $reason : $period,
			'error'       => $period,
		);
	}

	/**
	 * 状態の選択に対応する保存前の案内を返す。
	 *
	 * @param int $id 予約。
	 * @return array 状態ごとの案内。
	 */
	public static function status_messages( int $id ): array {
		$usage = Ticket_Booking::usage( $id );
		if ( ! $usage || ! (int) $usage['delta'] ) {
			return array();
		}
		$messages = array();
		foreach ( array( 'confirmed', 'pending', 'cancelled', 'no_show' ) as $status ) {
			$effect = Ticket_Booking::status_effect( $id, $status );
			if ( 'return' === $effect['effect'] ) {
				$messages[ $status ] = Ticket_Booking::return_message( $id );
			} elseif ( 'consume' === $effect['effect'] ) {
				$range = Ticket_Booking::date_range( $id );
				$error = Ticket_Booking::period_error( $range, substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) );
				if ( ! $error ) {
					$messages[ $status ] = sprintf( /* translators: %s: チケット名。 */ __( 'Saving will use one use from the original ticket “%s” again.', 'vk-booking-manager' ), $usage['name'] );
				} elseif ( $range['cancelled'] ) {
					$messages[ $status ] = $error->get_error_message() . ' ' . __( 'Check the member tickets and restore the original ticket before trying again.', 'vk-booking-manager' );
				} else {
					$messages[ $status ] = __( 'The reservation cannot be restored because its date is outside the current ticket period.', 'vk-booking-manager' ) . ' ' . __( 'Add a new reservation if needed.', 'vk-booking-manager' );
				}
			} elseif ( 'no_show' === $status ) {
				$messages[ $status ] = __( 'Used ticket uses will not be returned.', 'vk-booking-manager' ) . ' ' . __( 'To return the use, select Cancelled.', 'vk-booking-manager' );
			}
		}
		return $messages;
	}

	/** 変更制限の理由を返す。 @return string 理由。 */
	public static function locked_message(): string {
		return __( 'The menu, number of guests and member cannot be changed after a ticket has been used.', 'vk-booking-manager' ) . ' ' . __( 'To change them, cancel this reservation and add a new reservation.', 'vk-booking-manager' );
	}

	/**
	 * 通知を含まない保存を必要に応じて消費と一緒に確定する。
	 *
	 * @param int      $id 予約。
	 * @param int      $member 会員。
	 * @param int      $menu メニュー。
	 * @param string   $day 予約日。
	 * @param int      $guests 人数。
	 * @param string   $status 状態。
	 * @param callable $save 保存。
	 * @param array    $target 保存予定の担当者と時間。
	 * @return int|\WP_Error 予約または理由。
	 */
	public static function save( int $id, int $member, int $menu, string $day, int $guests, string $status, callable $save, array $target = array() ) {
		$effect              = Ticket_Booking::status_effect( $id, $status );
		$previous            = self::$saving[ $id ] ?? false;
		self::$saving[ $id ] = true;
		try {
			$previous_member  = self::$previous_author[ $id ] ?? $member;
			$requested_member = (int) ( self::$pending_data[ $id ]['post_author'] ?? $member );
			$member           = $requested_member !== $previous_member ? $requested_member : $member;
			$result           = self::save_inner( $id, $member, $menu, $day, $guests, $status, $save, $target );
		} finally {
			if ( $previous ) {
				self::$saving[ $id ] = true;
			} else {
				unset( self::$saving[ $id ], self::$pending_data[ $id ], self::$pending_publish[ $id ], self::$pending_errors[ $id ] );
			}
		}

		if ( ! is_wp_error( $result ) ) {
			self::clear_rejection( $id );
			self::queue_success( $id, $effect['effect'] ?? 'none' );
		}
		return $result;
	}

	/**
	 * 検証済みの保存をチケット取引へ接続する。
	 *
	 * @param int      $id 予約。
	 * @param int      $member 会員。
	 * @param int      $menu メニュー。
	 * @param string   $day 来店日。
	 * @param int      $guests 人数。
	 * @param string   $status 予約状態。
	 * @param callable $save 保存。
	 * @param array    $target 担当と時間。
	 * @return int|\WP_Error 保存結果。
	 */
	private static function save_inner( int $id, int $member, int $menu, string $day, int $guests, string $status, callable $save, array $target ) {
		if ( isset( self::$pending_errors[ $id ] ) ) {
			return new \WP_Error( 'ticket_edit_locked', self::locked_message() );
		}
		$guard = self::guard( $id, $member, $menu, $day, $guests, $status );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$requested = self::$pending_data[ $id ]['post_status'] ?? self::$pending_publish[ $id ] ?? get_post_status( $id );
		$consume   = self::should_consume( $id, $member, $menu, $day, $guests, $status, $requested );
		$decision  = self::final_status( $requested, $menu, $consume, $member, $guests, $id );
		if ( is_wp_error( $decision ) ) {
			return $decision;
		}
		$persist = $save;
		$save    = static function () use ( $id, $persist, $decision ) {
			// タイトル更新で保存フックが再入する前に要求を受け取る。
			$publish = self::release_pending_publish( $id );
			// 投稿本体も消費と同じ取引で反映し、失敗時は元の公開予約を残す。
			if ( isset( self::$pending_data[ $id ] ) ) {
				$result = \VKBookingManager\Bookings\Booking_Source::allow_author_change(
					$id,
					static function () use ( $id ) {
						return wp_update_post( wp_slash( array_merge( self::$pending_data[ $id ], array( 'ID' => $id ) ) ), true );
					}
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$result = $persist();
			if ( ! is_wp_error( $result ) && $publish ) {
				return self::maintain(
					$id,
					static function () use ( $id, $decision ) {
						if ( 'publish' === $decision ) {
							wp_publish_post( $id );
							return $id;
						}
						return wp_update_post(
							array(
								'ID'          => $id,
								'post_status' => $decision,
							),
							true
						);
					}
				);
			}
			return $result;
		};
		if ( get_post_meta( $id, Ticket_Booking::META_USED, true ) ) {
			return Ticket_Booking::update(
				$member,
				$id,
				static function () use ( $id, $member, $menu, $day, $guests, $status, $save, $target ) {
					// 画面を開いた時点の状態をロック後の値と照合する。
					$current = (string) get_post_meta( $id, '_vkbm_booking_status', true );
					if ( array_key_exists( 'expected_status', $target ) && ( ( null !== $target['expected_status'] && $target['expected_status'] !== $current ) || ( null === $target['expected_status'] && 'cancelled' === $current && 'cancelled' !== $status ) ) ) {
						return new \WP_Error( 'ticket_status_changed', __( 'The reservation status has changed.', 'vk-booking-manager' ) . ' ' . __( 'Reopen the screen and try again.', 'vk-booking-manager' ) );
					}
					$locked_guard = self::guard( $id, $member, $menu, $day, $guests, $status );
					if ( is_wp_error( $locked_guard ) ) {
						return $locked_guard;
					}
					// 編集画面で決めた占有終了を使い、ロック取得後にも同じ規則で確認する。
					if ( isset( $target['check_conflict'] ) && is_callable( $target['check_conflict'] ) ) {
						$conflict = $target['check_conflict']();
						if ( is_wp_error( $conflict ) ) {
							return $conflict;
						}
					}
					return $save();
				},
				(int) ( $target['resource'] ?? 0 )
			);
		}
		if ( ! $consume ) {
			return isset( self::$pending_data[ $id ] ) ? Ticket_Booking::update( get_userdata( $member ) ? $member : 0, $id, $save ) : $save();
		}
		$settings   = new \VKBookingManager\ProviderSettings\Settings_Repository();
		$controller = new \VKBookingManager\Bookings\Booking_Confirmation_Controller( new \VKBookingManager\Notifications\Booking_Notification_Service( $settings ), $settings );
		$resource   = (int) ( $target['resource'] ?? get_post_meta( $id, '_vkbm_booking_resource_id', true ) );
		$keys       = array( 'vkbm_booking_mutex_user_' . $member );
		if ( $resource ) {
			$keys[] = 'vkbm_booking_mutex_staff_' . $resource;
		}
		$locks = $controller->acquire_mutex_locks( $keys );
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		try {
			if ( isset( $target['check_conflict'] ) && is_callable( $target['check_conflict'] ) ) {
				$conflict = $target['check_conflict']();
				if ( is_wp_error( $conflict ) ) {
					return $conflict;
				}
			} elseif ( isset( $target['start'], $target['end'] ) && \VKBookingManager\Common\Staff_Conflict_Detector::is_staff_in_conflict( $resource, $id, $target['start'], $target['end'], $menu, $guests ) && ! \VKBookingManager\Common\Staff_Conflict_Detector::is_staff_overlap_allowed_in_admin() ) {
				return new \WP_Error( 'staff_conflict', __( 'The selected staff is not available.', 'vk-booking-manager' ) );
			}
			return Ticket_Booking::save( $member, $menu, $day, $guests, Ticket_Booking::operation( $member, 'admin:' . $id ), $save, $id );
		} finally {
			$controller->release_slot_mutexes( $locks );
		}
	}

	/**
	 * 公開後に有効な予約となる保存で初回消費が必要か判定する。
	 *
	 * @param int    $id 予約。
	 * @param int    $member 予約者。
	 * @param int    $menu メニュー。
	 * @param string $day 来店日。
	 * @param int    $guests 人数。
	 * @param string $status 予約状態。
	 * @param string $requested 投稿状態の要求。
	 * @return bool 消費が必要か。
	 */
	private static function should_consume( int $id, int $member, int $menu, string $day, int $guests, string $status, string $requested ): bool {
		return 'publish' === $requested && Ticket_Types::required_types( $menu ) && self::active( $status )
			&& ! get_post_meta( $id, Ticket_Booking::META_USED, true )
			&& ( isset( self::$pending_publish[ $id ] ) || 'trash' === get_post_status( $id )
				|| ! self::active( (string) get_post_meta( $id, '_vkbm_booking_status', true ) )
				|| (int) get_post_meta( $id, '_vkbm_booking_service_id', true ) !== $menu
				|| (int) ( self::$previous_author[ $id ] ?? get_post_field( 'post_author', $id ) ) !== $member
				|| substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) !== $day
				|| max( 1, (int) get_post_meta( $id, '_vkbm_booking_guests', true ) ) !== $guests );
	}

	/**
	 * 最終投稿状態、または下書きに留める理由を返す。
	 *
	 * @param string $requested 店舗が求めた投稿状態。
	 * @param int    $menu メニュー。
	 * @param bool   $consume 消費が必要か。
	 * @param int    $member 会員。
	 * @param int    $guests 人数。
	 * @param int    $id 予約。
	 * @return string|\WP_Error 投稿状態または理由。
	 */
	private static function final_status( string $requested, int $menu, bool $consume, int $member, int $guests, int $id ) {
		if ( 'future' === $requested && self::disallows_future( $id, $menu ) ) {
			$message = __( 'Reservations using tickets cannot have a future post publication date.', 'vk-booking-manager' );

			return new \WP_Error( 'ticket_future', $message );
		}
		if ( $consume && 1 !== $guests ) {
			return Ticket_Booking::error( 'guests' );
		}
		if ( $consume && ! Ticket_Grants::eligible( $member ) ) {
			return new \WP_Error( 'ticket_member_required', __( 'No active member is selected.', 'vk-booking-manager' ), array( 'status' => 400 ) );
		}
		return $requested;
	}

	/** フックを登録する。 @return void */
	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'clear_publication_rejection' ), 20, 3 );
		add_filter( 'wxr_export_skip_postmeta', array( $this, 'skip_rejection_export' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'vkbm_booking_meta_box_notices', array( $this, 'render' ) );
		add_filter( 'wp_untrash_post_status', array( $this, 'restore_status' ), 10, 3 );
		add_filter( 'pre_trash_post', array( $this, 'trash' ), 10, 3 );
		add_filter( 'pre_untrash_post', array( $this, 'untrash' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'save_pending_lifecycle' ), 1, 2 );
		add_action( 'wp_after_insert_post', array( $this, 'save_pending_publish' ), 20, 2 );
		add_action( 'wp_after_insert_post', array( $this, 'clear_saved_rejection' ), 30, 2 );
		add_action( 'transition_post_status', array( $this, 'capture_publication' ), 1, 3 );
		add_filter( 'wp_insert_post_data', array( $this, 'protect_author' ), 50, 2 );
	}

	/**
	 * 入力保持と投稿の保留に共通する対象を判定する。
	 *
	 * @param int $id 予約。
	 * @param int $menu 保存予定のメニュー。
	 * @return bool チケットに関わる予約か。
	 */
	public static function is_ticket_booking( int $id, int $menu ): bool {
		return (bool) ( get_post_meta( $id, Ticket_Booking::META_USED, true ) || Ticket_Types::required_types( $menu ) || Ticket_Types::required_types( (int) get_post_meta( $id, '_vkbm_booking_service_id', true ) ) );
	}

	/**
	 * 拒否理由と実際の保存状態を揃え、成功通知を除く。
	 *
	 * @param int    $id 予約。
	 * @param string $message 拒否理由。
	 * @param string $code 理由の固定コード。
	 * @param bool   $historical 定期処理で保存された理由か。
	 * @param bool   $trash ゴミ箱移動を拒否したか。
	 * @return string 状態と次の操作を含む案内。
	 */
	public static function rejection_message( int $id, string $message, string $code = '', bool $historical = false, bool $trash = false ): string {
		if ( ! $historical ) {
			self::remember_rejection( $id, $code );
			add_filter( 'redirect_post_location', array( __CLASS__, 'remove_success_notice' ) );
			add_filter( 'wp_redirect', array( __CLASS__, 'remove_success_notice' ) );
			self::$rejected[ $id ] = true;
		}
		$status = get_post_status( $id );
		$result = __( 'Not saved.', 'vk-booking-manager' );
		if ( 'trash' === $status ) {
			$result = __( 'Not restored.', 'vk-booking-manager' ) . ' ' . __( 'This reservation remains in the trash.', 'vk-booking-manager' );
		} elseif ( 'publish' === $status ) {
			$result .= ' ' . __( 'The published reservation remains unchanged.', 'vk-booking-manager' );
		} else {
			$result  = __( 'Reservation details were not saved.', 'vk-booking-manager' ) . ' ' . __( 'The title has been saved.', 'vk-booking-manager' );
			$states  = array(
				'draft'      => __( 'The reservation remains a draft.', 'vk-booking-manager' ),
				'auto-draft' => __( 'The reservation remains a draft.', 'vk-booking-manager' ),
				'pending'    => __( 'The reservation remains pending review.', 'vk-booking-manager' ),
			);
			$result .= ' ' . ( 'draft' === $status && isset( self::$drafted_from_future[ $id ] ) ? __( 'The reservation is now a draft.', 'vk-booking-manager' ) : ( $states[ $status ] ?? '' ) );
		}
		if ( $trash ) {
			$result = __( 'Not moved to trash.', 'vk-booking-manager' ) . ' ' . __( 'This reservation remains in its original location.', 'vk-booking-manager' );
		}
		// 理由は翻訳文ではなく固定コードで分類する。
		$default_action = __( 'Check the details and try again.', 'vk-booking-manager' );
		$action         = $default_action;
		switch ( $code ) {
			case 'ticket_returned':
				$message = __( 'To change the date, first restore the reservation status and save.', 'vk-booking-manager' );
				$action  = '';
				$range   = Ticket_Booking::date_range( $id );
				if ( ! empty( $range['returned'] ) && Ticket_Booking::period_error( $range, substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) ) ) {
					$message = $range['cancelled'] ? Ticket_Booking::error( 'cancelled' )->get_error_message() : __( 'The reservation cannot be restored because its date is outside the current ticket period.', 'vk-booking-manager' );
					$action  = $range['cancelled'] ? __( 'Check the member tickets and restore the original ticket before trying again.', 'vk-booking-manager' ) : __( 'Add a new reservation if needed.', 'vk-booking-manager' );
				}
				break;
			case 'ticket_cancelled':
				$action = __( 'Check the member tickets and restore the original ticket before trying again.', 'vk-booking-manager' );
				break;
			case 'ticket_empty':
				$action = ! empty( Ticket_Booking::date_range( $id )['returned'] ) ? __( 'Add uses to the member ticket and try again.', 'vk-booking-manager' ) : $action;
				break;
			case 'ticket_month':
			case 'ticket_expired':
			case 'ticket_not_started':
				$range  = Ticket_Booking::date_range( $id );
				$action = ! empty( $range['returned'] ) && Ticket_Booking::period_error( $range, substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) ) ? __( 'Add a new reservation if needed.', 'vk-booking-manager' ) : ( $range ? __( 'Choose a date within the ticket period.', 'vk-booking-manager' ) : $action );
				break;
			case 'staff_required':
				$message = __( 'No staff is assigned.', 'vk-booking-manager' );
				$action  = __( 'Select at least one staff member.', 'vk-booking-manager' );
				break;
			case 'ticket_member_required':
				$message = __( 'No active member is selected.', 'vk-booking-manager' );
				$action  = __( 'Select an active member.', 'vk-booking-manager' );
				break;
			case 'staff_conflict':
				$action = __( 'Change the staff or time.', 'vk-booking-manager' );
				break;
			case 'booking_busy':
				$message = __( 'Another booking is being processed.', 'vk-booking-manager' );
				$action  = __( 'Please try again in a few seconds.', 'vk-booking-manager' );
				break;
			case 'ticket_edit_locked':
				$message = self::locked_message();
				$action  = '';
				break;
			case 'ticket_future':
				$action = wp_doing_ajax() ? __( 'Set the Date field to the present or past.', 'vk-booking-manager' ) : __( 'Use Edit next to the date in the Publish box to set the present or past.', 'vk-booking-manager' );
				break;
			case 'ticket_guests':
			case 'guests_exceeded':
				$action = __( 'Please reduce the number of guests and save again.', 'vk-booking-manager' );
				break;
		}
		if ( 'trash' === $status ) {
			if ( $default_action === $action ) {
				$action = __( 'Check the member tickets and try restoring again.', 'vk-booking-manager' );
			}
			if ( in_array( $code, array( 'ticket_expired', 'ticket_month', 'ticket_not_started' ), true ) ) {
				$action = __( 'Add a new reservation if needed.', 'vk-booking-manager' );
			}
			if ( in_array( $code, array( 'ticket_edit_locked', 'ticket_guests', 'guests_exceeded', 'ticket_member_required', 'ticket_future', 'staff_required', 'staff_conflict' ), true ) ) {
				$action = __( 'Add a new reservation if needed.', 'vk-booking-manager' );
			}
			if ( 'booking_busy' === $code ) {
				$action = __( 'Please try again in a few seconds.', 'vk-booking-manager' );
			}
		}
		if ( $historical ) {
			return self::historical_message( $id, $message, $code );
		}

		$message = trim( $result . ' ' . $message . ' ' . $action );
		if ( ! $historical && ! wp_doing_ajax() && isset( $_POST['vkbm_booking'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 入力値は参照しない。
			$message .= ' ' . __( 'The Reservation details fields show the values you entered.', 'vk-booking-manager' );
		}
		return $message;
	}

	/**
	 * 今回保存を拒否した予約。
	 *
	 * @var array
	 */
	private static array $rejected = array();

	/**
	 * 予約投稿を拒否する共通条件。
	 *
	 * @param int $id 予約。
	 * @param int $menu 変更後のメニュー。
	 * @return bool 拒否するか。
	 */
	private static function disallows_future( int $id, int $menu ): bool {
		return (bool) ( Ticket_Types::required_types( $menu ) || get_post_meta( $id, Ticket_Booking::META_USED, true ) );
	}

	/**
	 * 成功件数から拒否した予約だけを除く。
	 *
	 * @param string $location 遷移先。
	 * @return string 補正後の遷移先。
	 */
	public static function remove_success_notice( string $location ): string {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		if ( isset( $query['trashed'] ) && self::$rejected_trashes ) {
			$ids      = array_diff( wp_parse_id_list( $query['ids'] ?? '' ), array_keys( self::$rejected_trashes ) );
			$count    = max( 0, (int) $query['trashed'] - count( self::$rejected_trashes ) );
			$location = remove_query_arg( array( 'trashed', 'ids' ), $location );
			if ( $count ) {
				$location = add_query_arg(
					array(
						'trashed' => $count,
						'ids'     => implode( ',', $ids ),
					),
					$location
				);
			}
			self::$rejected_trashes = array();
			return $location;
		}
		if ( isset( $query['untrashed'] ) && self::$rejected_restores ) {
			$ids      = array_diff( wp_parse_id_list( $query['ids'] ?? '' ), array_keys( self::$rejected_restores ) );
			$count    = max( 0, (int) $query['untrashed'] - count( self::$rejected_restores ) );
			$location = remove_query_arg( array( 'untrashed', 'ids' ), $location );
			if ( $count ) {
				$location = add_query_arg(
					array(
						'untrashed' => $count,
						'ids'       => implode( ',', $ids ),
					),
					$location
				);
			}
			self::$rejected_restores = array();
			return $location;
		}
		if ( isset( $query['updated'] ) ) {
			// フィルターが複数回通っても同じ件数から引く。
			static $locations = array();
			if ( isset( $locations[ $location ] ) ) {
				return $location;
			}
			$count    = max( 0, (int) $query['updated'] - count( self::$rejected ) );
			$location = remove_query_arg( array( 'message', 'updated' ), $location );
			if ( $count ) {
				$location = add_query_arg( 'updated', $count, $location );
			}
			$locations[ $location ] = true;
			return $location;
		}
		return remove_query_arg( 'message', $location );
	}

	/**
	 * 一覧の拒否理由を予約別に積む。
	 *
	 * @param int    $id 予約。
	 * @param string $message 表示文。
	 * @param string $code 理由の固定コード。
	 * @return void
	 */
	public static function queue_rejection( int $id, string $message, string $code = 'ticket_edit_locked' ): void {
		self::remember_rejection( $id, $code );
		if ( ! get_current_user_id() || wp_doing_cron() ) {
			return;
		}

		$key          = 'vkbm_ticket_edit_error_' . get_current_user_id();
		$items        = get_transient( $key );
		$items        = is_array( $items ) ? $items : array();
		$items[ $id ] = $message;
		set_transient( $key, $items, MINUTE_IN_SECONDS );
	}

	/**
	 * 無人処理の理由を保存し、既存の理由は拒否時のコードで更新する。
	 *
	 * @param int    $id 予約。
	 * @param string $code 固定コード。空なら前の理由を保つ。
	 * @return void
	 */
	private static function remember_rejection( int $id, string $code ): void {
		$reason = get_post_meta( $id, self::META_REJECTION, true );
		if ( '' !== $code && ( $reason || ! get_current_user_id() || wp_doing_cron() ) ) {
			update_post_meta(
				$id,
				self::META_REJECTION,
				array(
					'code'        => $code,
					'from_future' => ! empty( $reason['from_future'] ) || isset( self::$drafted_from_future[ $id ] ),
				)
			);
		}
	}

	/**
	 * 成功した利用者の保存・公開・ゴミ箱移動で理由を消す。
	 * 自動保存、リビジョン、無人の下書き保存、拒否では保持する。
	 *
	 * @param int  $id 予約。
	 * @param bool $saved 検証済みの保存か。
	 * @return void
	 */
	private static function clear_rejection( int $id, bool $saved = true ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $id ) || 'vkbm_booking' !== get_post_type( $id ) ) {
			return;
		}
		if ( ( $saved && get_current_user_id() && ! wp_doing_cron() ) || ( ! isset( self::$rejected[ $id ] ) && in_array( get_post_status( $id ), array( 'publish', 'trash' ), true ) ) ) {
			delete_post_meta( $id, self::META_REJECTION );
		}
	}

	/**
	 * 保存した固定コードから、結果・理由・次の操作を案内する。
	 *
	 * @param int    $id 予約。
	 * @param string $message 理由。
	 * @param string $code 固定コード。
	 * @return string 通知文。
	 */
	private static function historical_message( int $id, string $message, string $code ): string {
		$reason  = get_post_meta( $id, self::META_REJECTION, true );
		$status  = get_post_status( $id );
		$screen  = get_current_screen();
		$editing = $screen && 'post' === $screen->base && (int) ( $GLOBALS['post']->ID ?? 0 ) === $id;
		$result  = __( 'Could not publish.', 'vk-booking-manager' ) . ' ' . __( 'The reservation remains a draft.', 'vk-booking-manager' );
		if ( 'draft' === $status && ! empty( $reason['from_future'] ) ) {
			$result = __( 'The reservation is a draft because it could not be published at the scheduled time.', 'vk-booking-manager' );
		} elseif ( 'pending' === $status ) {
			$result = __( 'Could not publish.', 'vk-booking-manager' ) . ' ' . __( 'The reservation remains pending review.', 'vk-booking-manager' );
		} elseif ( 'publish' === $status ) {
			$result = __( 'Not saved.', 'vk-booking-manager' ) . ' ' . __( 'The published reservation remains unchanged.', 'vk-booking-manager' );
		} elseif ( 'future' === $status ) {
			$result = __( 'Could not publish.', 'vk-booking-manager' ) . ' ' . __( 'The reservation remains scheduled.', 'vk-booking-manager' );
		}
		$action = $editing ? __( 'Press “Publish”.', 'vk-booking-manager' ) : __( 'Open this reservation and press “Publish”.', 'vk-booking-manager' );
		switch ( $code ) {
			case 'ticket_no_ticket':
			case 'ticket_empty':
			case 'ticket_expired':
			case 'ticket_not_started':
				$action = $editing ? __( 'Check the member tickets, then press “Publish”.', 'vk-booking-manager' ) : __( 'Check the member tickets, then open this reservation and press “Publish”.', 'vk-booking-manager' );
				break;
			case 'ticket_member_required':
				$action = ! current_user_can( 'list_users' ) ? __( 'Ask an administrator who can change the reserver.', 'vk-booking-manager' ) : ( $editing ? __( 'Select an active member and press “Publish”.', 'vk-booking-manager' ) : __( 'Open this reservation, select an active member and press “Publish”.', 'vk-booking-manager' ) );
				break;
			case 'staff_required':
				$action = $editing ? __( 'Select staff and press “Publish”.', 'vk-booking-manager' ) : __( 'Open this reservation, select staff and press “Publish”.', 'vk-booking-manager' );
				break;
			case 'staff_conflict':
				$action = $editing ? __( 'Change the staff or time and press “Publish”.', 'vk-booking-manager' ) : __( 'Open this reservation, change the staff or time and press “Publish”.', 'vk-booking-manager' );
				break;
			case 'ticket_guests':
			case 'guests_exceeded':
				$action = $editing ? __( 'Reduce the number of guests and press “Publish”.', 'vk-booking-manager' ) : __( 'Open this reservation, reduce the number of guests and press “Publish”.', 'vk-booking-manager' );
				break;
			case 'ticket_edit_locked':
			case 'ticket_login_required':
				$action = '';
				break;
			case 'ticket_future':
				$action = $editing ? __( 'Use Edit next to the date in the Publish box to set the present or past, then press “Publish”.', 'vk-booking-manager' ) : __( 'Open this reservation, set the publication date to the present or past and press “Publish”.', 'vk-booking-manager' );
				break;
		}
		// 公開済みは更新ボタンへ案内し、操作なし・管理者への依頼は保つ。
		if ( 'publish' === $status && '' !== $action && ! ( 'ticket_member_required' === $code && ! current_user_can( 'list_users' ) ) ) {
			$action = $editing ? __( 'Review the details and press “Update”.', 'vk-booking-manager' ) : __( 'Open this reservation, review the details and press “Update”.', 'vk-booking-manager' );
		}
		return trim( $result . ' ' . $message . ' ' . $action );
	}

	/**
	 * 一括編集を含む投稿者の迂回変更を防ぐ。
	 *
	 * @param array $data 保存値。
	 * @param array $input 入力。
	 * @return array 保護後の値。
	 */
	public function protect_author( array $data, array $input ): array {
		if ( 'vkbm_booking' !== $data['post_type'] ) {
			return $data;
		}
		$id = (int) ( $input['ID'] ?? 0 );
		if ( isset( self::$maintenance[ $id ] ) || isset( self::$saving[ $id ] ) ) {
			return $data;
		}
		unset( self::$pending_lifecycle[ $id ] );
		if ( $id && Ticket_Booking::usage( $id ) && get_post_status( $id ) !== $data['post_status'] && ( 'trash' === $data['post_status'] || 'trash' === get_post_status( $id ) ) ) {
			if ( 'future' === $data['post_status'] ) {
				self::queue_rejection( $id, self::rejection_message( $id, '', 'ticket_future' ), 'ticket_future' );
				$data['post_status'] = get_post_status( $id );
				return $data;
			}
			self::$pending_lifecycle[ $id ] = $data['post_status'];
			$data['post_status']            = get_post_status( $id );
			$data['post_author']            = get_post_field( 'post_author', $id );
			return $data;
		}

		self::$previous_used[ $id ] = (bool) get_post_meta( $id, Ticket_Booking::META_USED, true );
		unset( self::$drafted_from_future[ $id ] );
		if ( 'vkbm_booking' === $data['post_type'] && $id && get_post_meta( $id, Ticket_Booking::META_USED, true ) ) {
			if ( (int) get_post_field( 'post_author', $id ) !== (int) $data['post_author'] || ( 'trash' === get_post_status( $id ) && 'trash' !== $data['post_status'] ) ) {
				if ( 'trash' === get_post_status( $id ) ) {
					self::queue_rejection( $id, self::rejection_message( $id, self::locked_message(), 'ticket_edit_locked' ) );
				} elseif ( 'publish' !== get_post_status( $id ) ) {
					self::queue_rejection( $id, __( 'The member was not changed.', 'vk-booking-manager' ) . ' ' . self::locked_message() );
				}
			}
			if ( 'publish' === get_post_status( $id ) && (int) get_post_field( 'post_author', $id ) !== (int) $data['post_author'] ) {
				self::$pending_errors[ $id ] = true;
			}
			if ( 'trash' === get_post_status( $id ) ) {
				$data['post_status'] = 'trash';
			}
			$data['post_author'] = get_post_field( 'post_author', $id );
		}
		self::$previous_author[ $id ] = (int) get_post_field( 'post_author', $id );
		$menu                         = self::requested_menu( $id );
		if ( $id ) {
			$data['post_author'] = self::effective_author( $id, (int) $data['post_author'] );
		}
		// 有効な公開予約は保存前の投稿全項目を保ち、判定後にまとめて反映する。
		if ( $id && 'publish' === get_post_status( $id ) && self::is_ticket_booking( $id, $menu ) && in_array( $data['post_status'], array( 'publish', 'future' ), true ) ) {
			self::$pending_data[ $id ] = wp_unslash( $data );
			$original                  = get_post( $id, ARRAY_A );
			foreach ( $data as $key => $value ) {
				if ( array_key_exists( $key, $original ) ) {
					$data[ $key ] = wp_slash( $original[ $key ] );
				}
			}
			return $data;
		}
		if ( ! $this->restoring && self::is_ticket_booking( $id, $menu ) && in_array( $data['post_status'], array( 'publish', 'future' ), true ) && $id
			&& ( 'future' === $data['post_status'] || 'publish' !== get_post_status( $id ) || (int) $data['post_author'] !== self::$previous_author[ $id ] ) ) {
			self::$pending_publish[ $id ] = $data['post_status'];
			// 期限切れの future は本体が公開へ変換するため、下書きで保留する。
			if ( 'future' === get_post_status( $id ) ) {
				self::$drafted_from_future[ $id ] = true;
			}
			$data['post_status'] = 'pending' === get_post_status( $id ) ? 'pending' : 'draft';
		}
		return $data;
	}

	/**
	 * 入力に含まれる保存予定のメニューを返す。
	 *
	 * @param int $id 予約。
	 * @return int メニュー。
	 */
	public static function requested_menu( int $id ): int {
		$old_menu = (int) get_post_meta( $id, '_vkbm_booking_service_id', true );
		$menu     = $old_menu;
		if ( isset( $_POST['vkbm_booking'] ) && is_array( $_POST['vkbm_booking'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 保存の入口で認証する前の状態判定。
			$raw  = wp_unslash( $_POST['vkbm_booking'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 下でIDを数値に制限する。
			$menu = absint( isset( $raw['allow_service_change'] ) ? ( $raw['service_id_select'] ?? $old_menu ) : ( $raw['service_id'] ?? $old_menu ) );
		}
		return $menu;
	}

	/**
	 * 本体の直接公開・予約投稿を、共通の保存判定へ接続する。
	 *
	 * @param string   $next 新状態。
	 * @param string   $old 旧状態。
	 * @param \WP_Post $post 予約。
	 * @return void
	 */
	public function capture_publication( string $next, string $old, \WP_Post $post ): void {
		$id = $post->ID;
		if ( $this->restoring || isset( self::$maintenance[ $id ] ) ) {
			return;
		}
		// 初回消費と一緒に確定済みの公開通知を再び保留しない。
		if ( get_post_meta( $id, Ticket_Booking::META_USED, true ) && ( 'new' === $old || ( 'trash' !== $old && isset( self::$previous_used[ $id ] ) && ! self::$previous_used[ $id ] ) ) ) {
			return;
		}
		if ( isset( self::$saving[ $id ] ) ) {
			return;
		}
		if ( 'vkbm_booking' === $post->post_type && 'publish' === $next && 'trash' === $old && get_post_meta( $id, Ticket_Booking::META_USED, true ) ) {
			self::maintain(
				$id,
				static function () use ( $id ) {
					return wp_update_post(
						array(
							'ID'          => $id,
							'post_status' => 'trash',
						)
					);
				}
			);
			if ( Ticket_Booking::usage( $id ) ) {
				self::$pending_lifecycle[ $id ] = 'publish';
				$this->save_pending_lifecycle( $id, get_post( $id ) );
				return;
			}
			self::queue_rejection( $id, self::rejection_message( $id, self::locked_message(), 'ticket_edit_locked' ) );
			return;
		}
		if ( 'vkbm_booking' !== $post->post_type || ! in_array( $next, array( 'publish', 'future' ), true ) || ( 'publish' === $next && 'publish' === $old ) || isset( self::$pending_publish[ $id ] )
			|| isset( self::$maintenance[ $id ] ) || $this->restoring || ! self::is_ticket_booking( $id, self::requested_menu( $id ) ) ) {
			return;
		}
		unset( self::$drafted_from_future[ $id ] );
		if ( 'future' === $old ) {
			self::$drafted_from_future[ $id ] = true;
		}
		self::maintain(
			$id,
			static function () use ( $id, $old ) {
				return wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => 'pending' === $old ? 'pending' : 'draft',
					)
				);
			}
		);
		self::$pending_publish[ $id ] = $next;
	}

	/**
	 * 投稿本体の保存成功後に、直接指定されたゴミ箱状態と増減を確定する。
	 *
	 * @param int      $id 予約。
	 * @param \WP_Post $post 投稿。
	 * @return void
	 */
	public function save_pending_lifecycle( int $id, \WP_Post $post ): void {
		if ( ! isset( self::$pending_lifecycle[ $id ] ) ) {
			return;
		}
		$status = self::$pending_lifecycle[ $id ];
		unset( self::$pending_lifecycle[ $id ] );
		$result = self::maintain(
			$id,
			static function () use ( $post, $id, $status ) {
				return Ticket_Booking::update(
					(int) $post->post_author,
					$id,
					static function () use ( $id, $status ) {
						return wp_update_post(
							array(
								'ID'          => $id,
								'post_status' => $status,
							),
							true
						);
					}
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			self::queue_rejection( $id, $result->get_error_message(), $result->get_error_code() );
		}
	}

	/**
	 * メタ編集を伴わない公開にも初回消費を適用する。
	 *
	 * @param int      $id 予約ID。
	 * @param \WP_Post $post 保存された予約。
	 * @return void
	 */
	public function save_pending_publish( int $id, \WP_Post $post ): void {
		if ( 'vkbm_booking' !== $post->post_type || isset( self::$saving[ $id ] ) || ( ! isset( self::$pending_publish[ $id ] ) && ! isset( self::$pending_data[ $id ] ) ) ) {
			return;
		}
		// 編集フォームの失敗後は、保存済みの値で再試行しない。
		if ( isset( $_POST['vkbm_booking'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 各保存処理が検証する。
			self::release_pending_publish( $id );
			unset( self::$pending_data[ $id ], self::$pending_errors[ $id ] );
			return;
		}
		$result = self::save(
			$id,
			(int) $post->post_author,
			(int) get_post_meta( $id, '_vkbm_booking_service_id', true ),
			substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ),
			max( 1, (int) get_post_meta( $id, '_vkbm_booking_guests', true ) ),
			(string) get_post_meta( $id, '_vkbm_booking_status', true ),
			static function () use ( $id ) {
				return $id;
			}
		);
		self::release_pending_publish( $id );
		if ( is_wp_error( $result ) ) {
			$message = self::rejection_message( $id, $result->get_error_message(), $result->get_error_code() );
			if ( wp_doing_ajax() ) {
				wp_die( esc_html( $message ) );
			}
			self::queue_rejection( $id, $message, $result->get_error_code() );
		}
	}

	/**
	 * 検証の拒否がない通常の保存で古い通知を消す。
	 *
	 * @param int      $id 予約。
	 * @param \WP_Post $post 保存後の投稿。
	 * @return void
	 */
	public function clear_saved_rejection( int $id, \WP_Post $post ): void {
		unset( self::$previous_used[ $id ] );
		if ( 'vkbm_booking' === $post->post_type && ! isset( self::$saving[ $id ] ) && ! isset( self::$maintenance[ $id ] ) && ! isset( self::$rejected[ $id ] ) ) {
			self::clear_rejection( $id );
		}
	}

	/**
	 * 店舗向けの一時的な拒否理由を標準書き出しから除く。
	 *
	 * @param bool   $skip 除外判定。
	 * @param string $key メタキー。
	 * @param object $meta メタ行。
	 * @return bool 除外するか。
	 */
	public function skip_rejection_export( bool $skip, string $key, $meta ): bool {
		return $skip || self::META_REJECTION === $key;
	}

	/**
	 * 公開またはゴミ箱への移動が完了した理由を消す。
	 *
	 * @param string   $next 新状態。
	 * @param string   $old 旧状態。
	 * @param \WP_Post $post 予約。
	 * @return void
	 */
	public function clear_publication_rejection( string $next, string $old, \WP_Post $post ): void {
		if ( ! isset( self::$saving[ $post->ID ] ) && ! isset( self::$maintenance[ $post->ID ] ) && ! isset( self::$pending_publish[ $post->ID ] ) && ! isset( self::$pending_data[ $post->ID ] ) ) {
			self::clear_rejection( $post->ID, false );
		}
	}

	/**
	 * 今回のフォーム通知を出した予約の保存済み通知を抑える。
	 *
	 * @param int $id 予約。
	 * @return void
	 */
	public static function suppress_saved_rejection( int $id ): void {
		self::$rejected[ $id ] = true;
	}

	/**
	 * 今回の編集フォーム通知と保存済み通知の重複を防ぐ。
	 *
	 * @param int $id 予約。
	 * @return bool 今回の通知があるか。
	 */
	private static function has_current_form_notice( int $id ): bool {
		return absint( $_GET['vkbm_booking_staff_conflict'] ?? 0 ) === $id && false !== get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 通知の重複抑止だけに使用する。
	}

	/**
	 * 予約画面で閲覧できる定期処理の拒否理由を取得する。
	 *
	 * @return array 予約ごとの通知文。
	 */
	private function publication_rejections(): array {
		$screen = get_current_screen();
		if ( ! $screen || 'vkbm_booking' !== $screen->post_type || ! in_array( $screen->base, array( 'edit', 'post' ), true ) ) {
			return array();
		}
		// 一覧では理由のある予約だけをまとめて取得する。
		$posts    = 'edit' === $screen->base ? get_posts(
			array(
				'post_type'      => 'vkbm_booking',
				'post_status'    => array( 'draft', 'pending', 'future', 'publish' ),
				'posts_per_page' => -1,
				'meta_key'       => self::META_REJECTION,
			)
		) : array( $GLOBALS['post'] ?? null ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- 理由のある予約だけを取得する。
		$messages = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			if ( isset( self::$rejected[ $post->ID ] ) || self::has_current_form_notice( $post->ID ) ) {
				continue;
			}
			$reason = get_post_meta( $post->ID, self::META_REJECTION, true );
			if ( ! is_array( $reason ) || empty( $reason['code'] ) ) {
				continue;
			}
			$code          = $reason['code'];
			$ticket_reason = str_replace( 'ticket_', '', $code );
			$message       = in_array( $ticket_reason, array( 'login_required', 'no_ticket', 'empty', 'expired', 'not_started', 'guests', 'storage', 'month', 'cancelled', 'returned', 'invalid_date' ), true ) ? Ticket_Booking::error( $ticket_reason )->get_error_message() : __( 'Tickets could not be saved.', 'vk-booking-manager' );
			if ( 'ticket_future' === $code ) {
				$message = __( 'Reservations using tickets cannot have a future post publication date.', 'vk-booking-manager' );
			} elseif ( 'guests_exceeded' === $code ) {
				$message = __( 'The number of guests exceeds the maximum that can be booked.', 'vk-booking-manager' );
			} elseif ( 'staff_conflict' === $code ) {
				$message = __( 'The selected staff is not available.', 'vk-booking-manager' );
			}
			$messages[ $post->ID ] = self::rejection_message( $post->ID, $message, $code, true );
		}
		return $messages;
	}

	/**
	 * 店舗の保存で確定した回数の変化を通知に積む。
	 *
	 * @param int    $id 予約。
	 * @param string $effect 操作。
	 * @return void
	 */
	public static function queue_success( int $id, string $effect ): void {
		$usage = Ticket_Booking::usage( $id );
		if ( ! $usage || ! (int) $usage['delta'] || ( 'none' === $effect && 'no_show' !== get_post_meta( $id, '_vkbm_booking_status', true ) ) || wp_doing_ajax() ) {
			return;
		}
		$message = 'return' === $effect ? Ticket_Booking::return_message( $id, true ) : sprintf( /* translators: %s: チケット名。 */ __( 'One use from “%s” was used again.', 'vk-booking-manager' ), $usage['name'] );
		if ( 'none' === $effect ) {
			$message = __( 'Used ticket uses will not be returned.', 'vk-booking-manager' );
		}
		$key             = 'vkbm_ticket_success_' . get_current_user_id();
		$messages        = get_transient( $key );
		$messages        = is_array( $messages ) ? $messages : array();
		$messages[ $id ] = $message;
		set_transient( $key, $messages, MINUTE_IN_SECONDS );
	}

	/** 一括操作や復元を拒否した理由を表示する。 @return void */
	public function notice(): void {
		$key      = 'vkbm_ticket_success_' . get_current_user_id();
		$messages = get_transient( $key );
		delete_transient( $key );
		foreach ( is_array( $messages ) ? $messages : array() as $id => $text ) {
			if ( current_user_can( 'edit_post', $id ) ) {
				echo '<div class="notice notice-success"><p>' . esc_html( $text ) . '</p></div>';
			}
		}
		$key        = 'vkbm_ticket_edit_error_' . get_current_user_id();
		$message    = get_transient( $key );
		$persistent = $this->publication_rejections();
		if ( $persistent ) {
			$message = ( is_array( $message ) ? $message : array() ) + $persistent;
		}
		if ( $message ) {
			delete_transient( $key );
			if ( ! is_array( $message ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
				return;
			}
			$visible = array_filter(
				$message,
				static function ( $id ) {
					return current_user_can( 'edit_post', $id );
				},
				ARRAY_FILTER_USE_KEY
			);
			if ( ! $visible ) {
				return;
			}
			echo '<div class="notice notice-error">';
			foreach ( array_slice( $visible, 0, 5, true ) as $id => $reason ) {
				$title = get_the_title( $id );
				if ( '' === trim( $title ) ) {
					$title = '#' . $id . ' ' . get_post_meta( $id, '_vkbm_booking_service_start', true );
				}
				$screen  = get_current_screen();
				$editing = $screen && 'post' === $screen->base && (int) ( $GLOBALS['post']->ID ?? 0 ) === (int) $id;
				$title   = ! $editing && 'trash' !== get_post_status( $id ) ? '<a href="' . esc_url( get_edit_post_link( $id, 'raw' ) ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
				echo '<p><strong>' . $title . '</strong>: ' . esc_html( $reason ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 題とURLは上でエスケープ済み。
			}
			if ( count( $visible ) > 5 ) {
				/* translators: %d: remaining rejected reservations. */
				echo '<p>' . esc_html( sprintf( __( 'And %d more.', 'vk-booking-manager' ), count( $visible ) - 5 ) ) . '</p>';
			}
			echo '</div>';
		}
	}

	/**
	 * 予約編集の案内と入力保持用データを出す。
	 *
	 * @param \WP_Post $post 予約。
	 * @return void
	 */
	public function render( \WP_Post $post ): void {
		$locked    = (bool) get_post_meta( $post->ID, Ticket_Booking::META_USED, true );
		$input_key = 'vkbm_ticket_input_' . get_current_user_id() . '_' . $post->ID;
		$input     = get_transient( $input_key );
		delete_transient( $input_key );
		if ( ! $locked && ! $input && ! (int) wp_count_posts( Ticket_Types::POST_TYPE )->publish ) {
			return;
		}
		if ( $locked ) {
			$usage = Ticket_Booking::usage( $post->ID );
			if ( $usage ) {
				/* translators: %s: 使ったチケット名。 */
				echo '<p>' . esc_html( sprintf( __( 'Ticket used: %s', 'vk-booking-manager' ), $usage['name'] ) ) . ( Ticket_Booking::date_range( $post->ID )['returned'] ? ' ' . esc_html__( '(Returned)', 'vk-booking-manager' ) : '' ) . '</p>';
			}
			echo '<div class="vkbm-alert vkbm-alert__info vkbm-ticket-booking-notice"><p>' . esc_html( self::locked_message() ) . '</p></div>';
		}
		$display_menu = $input ? absint( ! empty( $input['allow_service_change'] ) ? ( $input['service_id_select'] ?? get_post_meta( $post->ID, '_vkbm_booking_service_id', true ) ) : ( $input['service_id'] ?? 0 ) ) : (int) get_post_meta( $post->ID, '_vkbm_booking_service_id', true );
		$required     = (bool) Ticket_Types::required_types( $display_menu );
		$member       = $input && current_user_can( 'list_users' ) ? absint( $input['author_id'] ?? $post->post_author ) : (int) $post->post_author;
		$member       = Ticket_Grants::eligible( $member ) ? $member : 0;
		echo '<div data-ticket-booking-preview class="vkbm-alert vkbm-alert__info vkbm-ticket-booking-notice" hidden role="status"></div><p class="vkbm-ticket-booking-link" ' . ( $locked || $required ? '' : 'hidden' ) . '><a data-ticket-member-link href="' . esc_url( Ticket_Admin::url( $member ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Member tickets', 'vk-booking-manager' ) . '</a></p>';
		wp_enqueue_script( 'vkbm-booking-tickets', plugins_url( 'assets/js/booking-tickets.js', VKBM_PLUGIN_FILE ), array(), VKBM_VERSION, true );
		$selected_member = $input && $member ? get_userdata( $member ) : false;
		$attachments     = null;
		if ( $input && isset( $input['attachment_ids'] ) ) {
			$attachments = array();
			foreach ( wp_parse_id_list( $input['attachment_ids'] ) as $attachment_id ) {
				$url = wp_get_attachment_url( $attachment_id );
				if ( $url ) {
					$attachments[] = array(
						'id'  => $attachment_id,
						'url' => $url,
					);
				}
			}
		}

		wp_localize_script(
			'vkbm-booking-tickets',
			'vkbmBookingTickets',
			array(
				'loading'            => __( 'Loading ticket information…', 'vk-booking-manager' ),
				'failed'             => __( 'Could not load ticket information.', 'vk-booking-manager' ),
				'remaining'          => /* translators: %d: 予約後の残り回数。 */ __( '%d uses remaining after this reservation', 'vk-booking-manager' ),
				'unlimited'          => __( 'Unlimited', 'vk-booking-manager' ),
				'initialMenu'        => $display_menu,
				'initialRequired'    => $required,
				'locked'             => $locked,
				'dateSettings'       => self::date_settings( $post->ID ),
				'statusMessages'     => self::status_messages( $post->ID ),
				'input'              => $input,
				'url'                => rest_url( 'vkbm/v1/ticket-status' ),
				'nonce'              => wp_create_nonce( 'wp_rest' ),
				'memberUrl'          => Ticket_Admin::url(),
				'restoreAttachments' => $attachments,
				'restoreMember'      => $selected_member ? array(
					'label' => \VKBookingManager\Bookings\Reserver_Search::resolve_label( $selected_member ),
					'email' => $selected_member->user_email,
				) : null,
			)
		);
	}

	/**
	 * 管理画面で拒否した復元を成功件数から除くため記録する。
	 *
	 * @var array
	 */
	private static array $rejected_restores = array();

	/**
	 * ゴミ箱移動を拒否した予約。
	 *
	 * @var array
	 */
	private static array $rejected_trashes = array();

	/**
	 * 本体の管理画面の復元に限って処理を続けさせる。
	 *
	 * @param int    $id 予約。
	 * @param string $operation ゴミ箱操作。
	 * @return bool 本体に返す処理結果。
	 */
	private static function reject_restore( int $id, string $operation = 'untrash' ): bool {
		global $pagenow;
		// 操作と権限の検証は、本体が pre_untrash_post の前に行う。
		if ( is_admin() && in_array( $pagenow, array( 'edit.php', 'post.php' ), true ) ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 本体が検証済み。
			if ( '-1' === $action ) {
				$action = isset( $_REQUEST['action2'] ) && is_string( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			if ( $operation === $action && empty( $_REQUEST['filter_action'] ) && empty( $_REQUEST['delete_all'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( 'trash' === $operation ) {
					self::$rejected_trashes[ $id ] = true;
				} else {
					self::$rejected_restores[ $id ] = true;
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * 消費と一緒に復元する予約を元の公開状態へ戻す。
	 *
	 * @param string $status 復元先。
	 * @param int    $id 予約。
	 * @param string $previous 元の状態。
	 * @return string 復元先。
	 */
	public function restore_status( string $status, int $id, string $previous ): string {
		return 'vkbm_booking' === get_post_type( $id ) && ( Ticket_Booking::usage( $id ) || Ticket_Types::required_types( (int) get_post_meta( $id, '_vkbm_booking_service_id', true ) ) ) && ( $this->restoring || in_array( $previous, array( 'draft', 'pending' ), true ) ) ? $previous : $status;
	}

	/**
	 * ゴミ箱移動と返却を同じ取引で保存する。
	 *
	 * @param mixed    $result 先行結果。
	 * @param \WP_Post $post 予約。
	 * @param string   $previous 移動前の状態。
	 * @return mixed 本体へ返す結果。
	 */
	public function trash( $result, \WP_Post $post, string $previous ) {
		if ( $this->restoring || null !== $result || 'vkbm_booking' !== $post->post_type || ! get_post_meta( $post->ID, Ticket_Booking::META_USED, true ) ) {
			return $result;
		}
		$returned_before = ! empty( Ticket_Booking::date_range( $post->ID )['returned'] );
		$this->restoring = true;
		try {
			$saved = Ticket_Booking::update(
				(int) $post->post_author,
				$post->ID,
				static function () use ( $post ) {
					return self::maintain(
						$post->ID,
						static function () use ( $post ) {
							return wp_trash_post( $post->ID ) ? $post->ID : Ticket_Booking::error( 'storage' );
						}
					);
				}
			);
			if ( is_wp_error( $saved ) ) {
				self::queue_rejection( $post->ID, self::rejection_message( $post->ID, $saved->get_error_message(), $saved->get_error_code(), false, true ) );
				return self::reject_restore( $post->ID, 'trash' );
			}
			if ( ! $returned_before && ! empty( Ticket_Booking::date_range( $post->ID )['returned'] ) ) {
				self::queue_success( $post->ID, 'return' );
			}
			return get_post( $post->ID );
		} finally {
			$this->restoring = false;
		}
	}

	/**
	 * 消費済み予約のゴミ箱復元と再消費を同じ取引で保存する。
	 *
	 * @param mixed    $result 先行結果。
	 * @param \WP_Post $post 予約。
	 * @param string   $previous ゴミ箱移動前の状態。
	 * @return mixed 判定。
	 */
	public function untrash( $result, \WP_Post $post, string $previous ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( 'vkbm_booking' === $post->post_type && get_post_meta( $post->ID, Ticket_Booking::META_USED, true ) && ! Ticket_Booking::usage( $post->ID ) ) {
			self::queue_rejection( $post->ID, self::rejection_message( $post->ID, self::locked_message(), 'ticket_edit_locked' ) );
			return self::reject_restore( $post->ID );
		}

		if ( ! $this->restoring && 'vkbm_booking' === $post->post_type && get_post_meta( $post->ID, Ticket_Booking::META_USED, true ) ) {
			$returned_before = ! empty( Ticket_Booking::date_range( $post->ID )['returned'] );
			$this->restoring = true;
			try {
				$saved = Ticket_Booking::update(
					(int) $post->post_author,
					$post->ID,
					static function () use ( $post ) {
						return self::maintain(
							$post->ID,
							static function () use ( $post ) {
								return wp_untrash_post( $post->ID ) ? $post->ID : Ticket_Booking::error( 'storage' );
							}
						);
					}
				);
				if ( is_wp_error( $saved ) ) {
					self::queue_rejection( $post->ID, self::rejection_message( $post->ID, $saved->get_error_message(), $saved->get_error_code() ), $saved->get_error_code() );
					return self::reject_restore( $post->ID );
				}
				if ( $returned_before && 'cancelled' !== get_post_meta( $post->ID, '_vkbm_booking_status', true ) ) {
					self::queue_success( $post->ID, 'consume' );
				}
				return get_post( $post->ID );
			} finally {
				$this->restoring = false;
			}
		}
		if ( $this->restoring ) {
			return $result;
		}
		if ( in_array( $previous, array( 'draft', 'pending' ), true ) && 'vkbm_booking' === $post->post_type ) {
			return $result;
		}
		if ( ! $this->restoring && 'vkbm_booking' === $post->post_type && Ticket_Types::required_types( (int) get_post_meta( $post->ID, '_vkbm_booking_service_id', true ) ) ) {
			$this->restoring                    = true;
			self::$pending_publish[ $post->ID ] = $previous;
			try {
				$saved = self::save(
					$post->ID,
					(int) $post->post_author,
					(int) get_post_meta( $post->ID, '_vkbm_booking_service_id', true ),
					substr( (string) get_post_meta( $post->ID, '_vkbm_booking_service_start', true ), 0, 10 ),
					max( 1, (int) get_post_meta( $post->ID, '_vkbm_booking_guests', true ) ),
					(string) get_post_meta( $post->ID, '_vkbm_booking_status', true ),
					static function () use ( $post ) {
						return wp_untrash_post( $post->ID ) ? $post->ID : Ticket_Booking::error( 'storage' );
					}
				);
				if ( is_wp_error( $saved ) ) {
					self::queue_rejection( $post->ID, self::rejection_message( $post->ID, $saved->get_error_message(), $saved->get_error_code() ), $saved->get_error_code() );
					return self::reject_restore( $post->ID );
				}
				return get_post( $post->ID );
			} finally {
				$this->restoring = false;
				self::release_pending_publish( $post->ID );
			}
		}
		return $result;
	}
}
