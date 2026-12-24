<?php
/**
 * 予約時のチケット選択と原子的な消費。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

// 予約確定にはキャッシュされた残数を使わない。
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** すべての予約入口で共有するチケットの業務処理。 */
class Ticket_Booking {
	public const META_USED = '_vkbm_ticket_used';

	/**
	 * 再送を会員と下書きに結び付ける。
	 *
	 * @param int    $user_id 操作者。
	 * @param string $token 下書きトークン。
	 * @return string 操作UUID。
	 */
	public static function operation( int $user_id, string $token ): string {
		$key = md5( get_current_blog_id() . ':' . $user_id . ':' . $token );
		return substr( $key, 0, 8 ) . '-' . substr( $key, 8, 4 ) . '-4' . substr( $key, 13, 3 ) . '-a' . substr( $key, 17, 3 ) . '-' . substr( $key, 20 );
	}

	/**
	 * 認可済みの再送に対する結果を返す。
	 *
	 * @param int    $user_id 操作者。
	 * @param string $token 下書きトークン。
	 * @return int 既存の予約ID。
	 */
	public static function previous( int $user_id, string $token ): int {
		global $wpdb;
		if ( ! $token || ! Ticket_Store::ready() || ! (int) wp_count_posts( Ticket_Types::POST_TYPE )->publish ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT booking_id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE operation_id = %s AND actor_id = %d", self::operation( $user_id, $token ), $user_id ) );
	}

	/**
	 * 理由を区別できる予約エラーを返す。
	 *
	 * @param string $reason 理由。
	 * @param array  $data 補助情報。
	 * @return \WP_Error エラー。
	 */
	public static function error( string $reason, array $data = array() ): \WP_Error {
		$messages = array(
			'login_required' => __( 'Please log in as a member to book this menu with a ticket.', 'vk-booking-manager' ),
			'no_ticket'      => __( 'You do not have a ticket for this menu.', 'vk-booking-manager' ),
			'returned'       => __( 'This ticket use has already been returned.', 'vk-booking-manager' ),
			'cancelled'      => __( 'This ticket grant has been cancelled.', 'vk-booking-manager' ),
			'month'          => __( 'The reservation must stay in the month in which the ticket was used.', 'vk-booking-manager' ),
			'invalid_date'   => __( 'Enter a valid reservation date.', 'vk-booking-manager' ),
			'empty'          => __( 'No ticket uses remain for this reservation date.', 'vk-booking-manager' ),
			'expired'        => __( 'This reservation date is after the ticket expiry date.', 'vk-booking-manager' ),
			'not_started'    => __( 'This reservation date is before the ticket start date.', 'vk-booking-manager' ),
			'guests'         => __( 'Ticket reservations are limited to one person.', 'vk-booking-manager' ),
			'storage'        => __( 'Tickets could not be saved.', 'vk-booking-manager' ),
		);
		return new \WP_Error( 'ticket_' . $reason, $messages[ $reason ], array_merge( array( 'status' => 'storage' === $reason ? 503 : 400 ), $data ) );
	}

	/**
	 * 会員・日付に使える1つの付与と予約後の残数を返す。
	 *
	 * @param int    $user_id 会員。
	 * @param int    $menu_id メニュー。
	 * @param string $day サイトの予約日。
	 * @param int    $guests 人数。
	 * @return array|\WP_Error 選択結果。対象外は空配列。
	 */
	public static function select( int $user_id, int $menu_id, string $day, int $guests = 1 ) {
		$types = Ticket_Types::required_types( $menu_id );
		if ( ! $types ) {
			return array();
		}
		if ( ! $user_id || ! Ticket_Grants::eligible( $user_id ) ) {
			return self::error( 'login_required' );
		}
		if ( 1 !== $guests ) {
			return self::error( 'guests' );
		}
		if ( ! Ticket_Grants::date( $day ) || ! Ticket_Store::ready() ) {
			return self::error( 'storage' );
		}
		global $wpdb;
		$grants = ( new Ticket_Grants() )->for_users( array( $user_id ) );
		if ( $wpdb->last_error ) {
			return self::error( 'storage' );
		}
		$candidates = array();
		$reasons    = array();
		foreach ( $grants as $grant ) {
			if ( ! in_array( (int) $grant['type_id'], $types, true ) || $grant['cancelled_at'] ) {
				continue;
			}
			$balance = Ticket_Grants::balance( $grant, $day );
			if ( in_array( $balance['state'], array( 'active', 'ending' ), true ) ) {
				$expiry = $grant['ends_on'] ?? '9999-12-31';
				if ( 'monthly' === $grant['grant_mode'] ) {
					$expiry = min( $expiry, Ticket_Grants::date( $day )->format( 'Y-m-t' ) );
				}
				$candidates[] = array(
					'grant'      => $grant,
					'expires_on' => $expiry,
					'remaining'  => null === $balance['remaining'] ? null : $balance['remaining'] - 1,
				);
			} else {
				$reason = array(
					'empty'     => 'empty',
					'expired'   => 'expired',
					'ended'     => 'expired',
					'scheduled' => 'not_started',
				)[ $balance['state'] ] ?? 'no_ticket';
				$detail = array(
					'ticket'           => $grant['name'],
					'month'            => 'monthly' === $grant['grant_mode'] ? substr( $day, 0, 7 ) : null,
					'starts_on'        => $grant['starts_on'],
					'ends_on'          => $grant['ends_on'],
					'available_months' => array(),
				);
				// 次の画面で選び直せる月だけを案内する。
				if ( 'monthly' === $grant['grant_mode'] ) {
					foreach ( Ticket_Grants::addition_months( $grant ) as $month ) {
						$future = Ticket_Grants::balance( $grant, max( $month . '-01', $grant['starts_on'] ) );
						if ( in_array( $future['state'], array( 'active', 'ending' ), true ) ) {
							$detail['available_months'][] = array(
								'month'     => $month,
								'remaining' => $future['remaining'],
							);
						}
					}
				}
				$previous = $reasons[ $reason ] ?? null;
				if ( ! $previous || ( 'expired' === $reason && $detail['ends_on'] > $previous['ends_on'] ) || ( 'not_started' === $reason && $detail['starts_on'] < $previous['starts_on'] ) || ( 'empty' === $reason && count( $detail['available_months'] ) > count( $previous['available_months'] ) ) ) {
					$reasons[ $reason ] = $detail;
				}
			}
		}
		if ( ! $candidates ) {
			foreach ( array( 'empty', 'expired', 'not_started' ) as $reason ) {
				if ( isset( $reasons[ $reason ] ) ) {
					return self::error( $reason, $reasons[ $reason ] );
				}
			}
			return self::error( 'no_ticket' );
		}
		usort(
			$candidates,
			static function ( $a, $b ) {
				return array( null !== $a['grant']['uses'], $a['expires_on'], $a['grant']['created_at'], (int) $a['grant']['id'] ) <=> array( null !== $b['grant']['uses'], $b['expires_on'], $b['grant']['created_at'], (int) $b['grant']['id'] );
			}
		);
		return $candidates[0];
	}

	/**
	 * 予約が実際に使ったチケットの最新の消費記録を返す。
	 *
	 * @param int $booking_id 予約。
	 * @return array 消費記録。閲覧権限は呼び出し元で確認する。
	 */
	public static function usage( int $booking_id ): array {
		global $wpdb;
		if ( ! get_post_meta( $booking_id, self::META_USED, true ) || ! Ticket_Store::ready() ) {
			return array();
		}
		$usage = $wpdb->get_row( $wpdb->prepare( "SELECT m.*, g.name FROM {$wpdb->prefix}vkbm_ticket_movements m INNER JOIN {$wpdb->prefix}vkbm_ticket_grants g ON g.id = m.grant_id WHERE m.booking_id = %d AND m.kind = 'consume' ORDER BY m.id DESC LIMIT 1", $booking_id ), ARRAY_A );
		return $usage ? $usage : array();
	}

	/**
	 * 保存前の状態案内に使う回数の変化を返す。権限は呼び出し元で確認する。
	 *
	 * @param int    $id 予約。
	 * @param string $status 保存する予約状態。
	 * @return array チケット名・増減・操作。対象外は空配列。
	 */
	public static function status_effect( int $id, string $status ): array {
		$usage = self::usage( $id );
		if ( ! $usage ) {
			return array();
		}
		$range  = self::date_range( $id );
		$effect = 'none';
		if ( 'cancelled' === $status && ! $range['returned'] ) {
			$effect = 'return';
		} elseif ( 'cancelled' !== $status && $range['returned'] ) {
			$effect = 'consume';
		}
		return array(
			'ticket'       => $usage['name'],
			'effect'       => $effect,
			'delta'        => 'none' === $effect ? 0 : ( 'return' === $effect ? - (int) $usage['delta'] : (int) $usage['delta'] ),
			'target_month' => $usage['target_month'],
		);
	}

	/**
	 * 通知メールに使用と返却の記録を示す。
	 *
	 * @param int $id 予約。
	 * @return string チケットの行。対象外は空文字。
	 */
	public static function notification_label( int $id ): string {
		$usage = self::usage( $id );
		if ( ! $usage ) {
			return '';
		}
		$range = self::date_range( $id );
		// 付与の終了で自動キャンセルした予約と受け放題には回数を付けない。
		if ( ! (int) $usage['delta'] || $range['cancelled'] || ( $range['ends_on'] && substr( (string) get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) > $range['ends_on'] ) ) {
			/* translators: %s: 使用したチケット名。 */
			$format = __( 'Ticket used: %s', 'vk-booking-manager' );
		} elseif ( $range['returned'] ) {
			/* translators: %s: 使用したチケット名。 */
			$format = __( 'Ticket used: %s (1 use returned)', 'vk-booking-manager' );
		} else {
			/* translators: %s: 使用したチケット名。 */
			$format = __( 'Ticket used: %s (1 use)', 'vk-booking-manager' );
		}
		return sprintf( $format, $usage['name'] );
	}

	/**
	 * 会員の確認と店舗の保存前に、返却先と利用制限を説明する。
	 *
	 * @param int  $id 予約。
	 * @param bool $completed 完了後の案内か。
	 * @return string 回数制限のない予約では空文字。
	 */
	public static function return_message( int $id, bool $completed = false ): string {
		$usage = self::usage( $id );
		if ( ! $usage || ! (int) $usage['delta'] ) {
			return '';
		}
		$range   = self::date_range( $id );
		$message = sprintf( /* translators: %s: チケット名。 */ $completed ? __( 'One use has been returned to “%s”.', 'vk-booking-manager' ) : __( 'One use will be returned to “%s”.', 'vk-booking-manager' ), $usage['name'] );
		if ( $range['target_month'] ) {
			$message .= ' ' . sprintf( /* translators: %s: 対象月。 */ __( 'It can only be used for reservations in %s.', 'vk-booking-manager' ), $range['target_month'] );
		}
		if ( $range['cancelled'] || ( $range['ends_on'] && $range['ends_on'] < current_datetime()->format( 'Y-m-d' ) ) ) {
			$message .= ' ' . __( 'The ticket is no longer available, so returned uses cannot be used for new reservations.', 'vk-booking-manager' );
		} elseif ( $range['ends_on'] ) {
			$message .= ' ' . sprintf( /* translators: %s: 有効期限。 */ __( 'The expiry date remains %s.', 'vk-booking-manager' ), $range['ends_on'] );
		}
		return $message;
	}

	/**
	 * 返却判定に使う予約状態を取得する。
	 *
	 * @param int $id 予約。
	 * @return array 投稿状態・予約状態・開始日時。
	 */
	public static function snapshot( int $id ): array {
		return array(
			'post'   => get_post_status( $id ),
			'status' => (string) get_post_meta( $id, '_vkbm_booking_status', true ),
			'start'  => (string) get_post_meta( $id, '_vkbm_booking_service_start', true ),
		);
	}

	/**
	 * 保存された付与と消費から日付変更範囲を返す。権限は呼び出し元で確認する。
	 *
	 * @param int $id 予約。
	 * @return array 開始日・最終日・元の月・返却状態。
	 */
	public static function date_range( int $id ): array {
		global $wpdb;
		$usage = self::usage( $id );
		if ( ! $usage ) {
			return array();
		}
		$grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_grants WHERE id = %d", $usage['grant_id'] ), ARRAY_A );
		if ( ! $grant ) {
			return array();
		}
		$start = $grant['starts_on'];
		$end   = $grant['ends_on'];
		$month = 'monthly' === $grant['grant_mode'] && null !== $grant['uses'] ? $usage['target_month'] : '';
		if ( $month ) {
			$start = max( $start, $month . '-01' );
			$last  = ( new \DateTimeImmutable( $month . '-01', wp_timezone() ) )->format( 'Y-m-t' );
			$end   = $end ? min( $end, $last ) : $last;
		}
		return array(
			'starts_on'    => $start,
			'ends_on'      => $end,
			'target_month' => $month,
			'cancelled'    => ! empty( $grant['cancelled_at'] ),
			'returned'     => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE reverses_id = %d AND kind = 'return'", $usage['id'] ) ),
		);
	}

	/**
	 * 消費済み予約の日付を範囲と状態から検証する。
	 *
	 * @param int    $id 予約。
	 * @param string $day 変更先の日。
	 * @return true|\WP_Error 許可または固定コード。
	 */
	public static function validate_date( int $id, string $day ) {
		$range = self::date_range( $id );
		if ( ! $range ) {
			return self::error( 'storage' );
		}
		if ( ! Ticket_Grants::date( $day ) ) {
			return self::error( 'invalid_date' );
		}
		foreach ( array( 'cancelled', 'returned' ) as $reason ) {
			if ( $range[ $reason ] ) {
				return self::error( $reason );
			}
		}
		$period_error = self::period_error( $range, $day );
		return $period_error ? $period_error : true;
	}

	/**
	 * 返却状態に依存せず現在の付与期間の制限を返す。
	 *
	 * @param array  $range 付与期間。対象月がある場合は同月に制限する。
	 * @param string $day 予約日。
	 * @return \WP_Error|null 期間外・取り消しの理由、期間内なら null。
	 */
	public static function period_error( array $range, string $day ): ?\WP_Error {
		if ( ! empty( $range['cancelled'] ) ) {
			return self::error( 'cancelled' );
		}
		if ( ! empty( $range['target_month'] ) && substr( $day, 0, 7 ) !== $range['target_month'] ) {
			return self::error( 'month', $range );
		}
		if ( $day < $range['starts_on'] ) {
			return self::error( 'not_started', $range );
		}
		if ( $range['ends_on'] && $day > $range['ends_on'] ) {
			return self::error( 'expired', $range );
		}
		return null;
	}

	/**
	 * 会員・付与・予約のロックを持つ既存取引の中で状態に対応する増減を記録する。
	 *
	 * @param int   $id 予約。
	 * @param array $before 保存前の状態。
	 * @return true|\WP_Error 成功または理由。
	 */
	public static function reconcile( int $id, array $before ) {
		global $wpdb;
		$usage = self::usage( $id );
		if ( ! $usage ) {
			return true;
		}
		$wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE id = %d FOR UPDATE", $usage['id'] ) );
		$after = self::snapshot( $id );
		// 復帰で再び枠を占有するときは、保存後の担当と時間を確認する。
		if ( 'trash' !== $after['post'] && Ticket_Staff_Booking::active( $after['status'] ) && ( 'trash' === $before['post'] || ! Ticket_Staff_Booking::active( $before['status'] ) ) ) {
			$resource = (int) get_post_meta( $id, '_vkbm_booking_resource_id', true );
			// サービス後のバッファだけが重なる予約も復帰を拒否する。
			$conflict_end = max( (string) get_post_meta( $id, '_vkbm_booking_total_end', true ), (string) get_post_meta( $id, '_vkbm_booking_service_end', true ) );
			if ( $resource && ! \VKBookingManager\Common\Staff_Conflict_Detector::is_staff_overlap_allowed_in_admin() && \VKBookingManager\Common\Staff_Conflict_Detector::is_staff_in_conflict( $resource, $id, $after['start'], $conflict_end, (int) get_post_meta( $id, '_vkbm_booking_service_id', true ), 1 ) ) {
				return new \WP_Error( 'staff_conflict', __( 'The selected staff is not available.', 'vk-booking-manager' ) );
			}
		}
		$return  = 'cancelled' !== $before['status'] && 'cancelled' === $after['status'];
		$restore = 'cancelled' === $before['status'] && 'cancelled' !== $after['status'];
		if ( 'trash' !== $before['post'] && 'trash' === $after['post'] ) {
			$return = Ticket_Staff_Booking::active( $before['status'] ) && $before['start'] > current_datetime()->format( 'Y-m-d H:i:s' );
		}
		if ( 'trash' === $before['post'] && 'trash' !== $after['post'] ) {
			$restore = 'cancelled' !== $after['status'] && (bool) get_post_meta( $id, '_vkbm_ticket_trash_return', true );
			// 再消費しない復元でも、ゴミ箱の返却印を残さない。
			delete_post_meta( $id, '_vkbm_ticket_trash_return' );
		}
		$returned = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE reverses_id = %d AND kind = 'return' FOR UPDATE", $usage['id'] ) );
		if ( $return && ! $returned ) {
			$kind  = 'return';
			$delta = - (int) $usage['delta'];
		} elseif ( $restore && $returned ) {
			$grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_grants WHERE id = %d", $usage['grant_id'] ), ARRAY_A );
			if ( ! $grant || $grant['cancelled_at'] ) {
				return self::error( 'cancelled' );
			}
			// 今日の期限ではなく、訂正する予約日が現在の付与期間に含まれるか確認する。
			$day = substr( $after['start'], 0, 10 );
			if ( ! Ticket_Grants::date( $day ) ) {
				return self::error( 'invalid_date' );
			}
			$period_error = self::period_error( $grant, $day );
			if ( $period_error ) {
				return $period_error;
			}
			$grant['movements'] = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d", $usage['grant_id'] ), ARRAY_A );
			$balance            = Ticket_Grants::balance( $grant, $usage['target_month'] ? $usage['target_month'] . '-01' : $grant['starts_on'] );
			if ( null !== $balance['remaining'] && $balance['remaining'] < 1 ) {
				return self::error( 'empty' );
			}
			$kind  = 'consume';
			$delta = (int) $usage['delta'];
		} else {
			return true;
		}
		if ( false === $wpdb->insert(
			$wpdb->prefix . 'vkbm_ticket_movements',
			array(
				'grant_id'     => $usage['grant_id'],
				'booking_id'   => $id,
				'target_month' => $usage['target_month'],
				'kind'         => $kind,
				'delta'        => $delta,
				'reverses_id'  => 'return' === $kind ? $usage['id'] : null,
				'operation_id' => wp_generate_uuid4(),
				'memo'         => '',
				'actor_id'     => get_current_user_id(),
				'created_at'   => current_time( 'mysql', true ),
			)
		) ) {
			return self::error( 'storage' );
		}
		if ( 'trash' === $after['post'] && 'return' === $kind ) {
			update_post_meta( $id, '_vkbm_ticket_trash_return', 1 );
		} elseif ( 'trash' === $before['post'] ) {
			delete_post_meta( $id, '_vkbm_ticket_trash_return' );
		}
		return true;
	}

	/**
	 * 消費済み予約の変更を、付与終了によるキャンセルと直列化する。
	 *
	 * @param int      $user_id 会員。
	 * @param int      $booking_id 予約。
	 * @param callable $save ロック取得後に再検証して保存する処理。
	 * @param int      $resource_id 保存先の担当。省略時は保存済みの担当。
	 * @return int|\WP_Error 保存結果。
	 * @throws \RuntimeException 内部で捕捉してロールバックする.
	 */
	public static function update( int $user_id, int $booking_id, callable $save, int $resource_id = 0 ) {
		global $wpdb;
		if ( ! Ticket_Store::ready() || ! Ticket_Store::supports_booking_transaction() ) {
			return self::error( 'storage' );
		}
		$settings   = new \VKBookingManager\ProviderSettings\Settings_Repository();
		$controller = new \VKBookingManager\Bookings\Booking_Confirmation_Controller( new \VKBookingManager\Notifications\Booking_Notification_Service( $settings ), $settings );
		$resource   = $resource_id ? $resource_id : (int) get_post_meta( $booking_id, '_vkbm_booking_resource_id', true );
		$locks      = $controller->acquire_mutex_locks( $resource ? array( 'vkbm_booking_mutex_staff_' . $resource ) : array() );
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		$retries                 = $wpdb->reconnect_retries;
		$wpdb->reconnect_retries = 0;
		$committed               = false;
		$deferred                = new Ticket_Deferred_Actions();
		$failed                  = false;
		$monitor                 = static function ( $sql ) use ( $wpdb, &$failed ) {
			$failed = $failed || '' !== $wpdb->last_error;
			return $sql;
		};
		add_filter( 'query', $monitor );
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return self::error( 'storage' );
			}
			if ( $user_id && ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d FOR UPDATE", $user_id ) ) ) {
				throw new \RuntimeException();
			}
			$usage = self::usage( $booking_id );
			if ( $usage ) {
				$wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE id = %d FOR UPDATE", $usage['grant_id'] ) );
			}
			$wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $booking_id ) );
			wp_cache_delete( $booking_id, 'posts' );
			wp_cache_delete( $booking_id, 'post_meta' );
			$before = self::snapshot( $booking_id );
			$result = $save();
			if ( ! $result ) {
				$result = self::error( 'storage' );
			}
			if ( ! is_wp_error( $result ) ) {
				$movement = self::reconcile( $booking_id, $before );
				if ( is_wp_error( $movement ) ) {
					$result = $movement;
				}
			}
			if ( is_wp_error( $result ) || $failed || $wpdb->last_error ) {
				$wpdb->query( 'ROLLBACK' );
				return is_wp_error( $result ) ? $result : self::error( 'storage' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException();
			}
			$committed = true;
			return $result;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( 'storage' );
		} finally {
			remove_filter( 'query', $monitor );
			$wpdb->reconnect_retries = $retries;
			wp_cache_delete( $booking_id, 'posts' );
			wp_cache_delete( $booking_id, 'post_meta' );
			$controller->release_slot_mutexes( $locks );
			$deferred->finish( $committed );
		}
	}

	/**
	 * 会員ロック下で予約の保存と消費を確定する。呼び出し元は利用者、枠の順で先にロックする。
	 * 保存コールバックには通知を含めず、全メタ保存後の予約IDを返す。
	 *
	 * @param int      $user_id 会員。
	 * @param int      $menu_id メニュー。
	 * @param string   $day 予約日。
	 * @param int      $guests 人数。
	 * @param string   $operation 認可済みの下書きに結び付いたUUID。
	 * @param callable $save 予約保存。
	 * @param int      $existing_booking_id 更新対象。
	 * @return int|\WP_Error 予約IDまたはエラー。
	 * @throws \RuntimeException 内部で捕捉してロールバックする.
	 */
	public static function save( int $user_id, int $menu_id, string $day, int $guests, string $operation, callable $save, int $existing_booking_id = 0 ) {
		global $wpdb;
		if ( ! wp_is_uuid( $operation ) || ! Ticket_Store::ready() ) {
			return self::error( 'storage' );
		}
		// WordPress の投稿・メタも同じ接続で取り消せることを確かめる。
		if ( ! Ticket_Store::supports_booking_transaction() ) {
			return self::error( 'storage' );
		}
		// 切断後に取引なしでSQLが再送されることを防ぐ。
		$reconnect_retries       = $wpdb->reconnect_retries;
		$wpdb->reconnect_retries = 0;
		$locks                   = array();
		$booking_id              = 0;
		$hooks                   = array();
		$events                  = array();
		$failed                  = false;
		$monitor                 = static function ( $sql ) use ( $wpdb, &$failed ) {
			$failed = $failed || '' !== $wpdb->last_error;
			return $sql;
		};
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return self::error( 'storage' );
			}
			add_filter( 'query', $monitor );
			if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d FOR UPDATE", $user_id ) ) !== $user_id ) {
				throw new \RuntimeException();
			}
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT m.booking_id, g.user_id FROM {$wpdb->prefix}vkbm_ticket_movements m INNER JOIN {$wpdb->prefix}vkbm_ticket_grants g ON g.id = m.grant_id WHERE m.operation_id = %s", $operation ), ARRAY_A );
			if ( $existing ) {
				$wpdb->query( 'ROLLBACK' );
				return (int) $existing['user_id'] === $user_id ? (int) $existing['booking_id'] : self::error( 'storage' );
			}
			if ( $existing_booking_id && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d AND kind = 'consume' LIMIT 1", $existing_booking_id ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				return $existing_booking_id;
			}
			$wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE user_id = %d ORDER BY id FOR UPDATE", $user_id ) );
			foreach ( Ticket_Types::required_types( $menu_id ) as $type_id ) {
				$lock = Ticket_Grants::lock_name( $type_id );
				if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
					throw new \RuntimeException();
				}
				$locks[] = $lock;
				$wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $type_id ) );
				clean_post_cache( $type_id );
				wp_cache_delete( $type_id, 'post_meta' );
			}
			$selected = self::select( $user_id, $menu_id, $day, $guests );
			if ( is_wp_error( $selected ) || ! $selected ) {
				$wpdb->query( 'ROLLBACK' );
				return is_wp_error( $selected ) ? $selected : self::error( 'storage' );
			}
			// 保存アクションの通知・連携はコミットするまで保留する。
			global $wp_filter;
			$deferred_hooks = array( 'transition_post_status', 'new_to_publish', 'publish_vkbm_booking', 'save_post_vkbm_booking', 'save_post', 'wp_insert_post', 'wp_after_insert_post', 'add_post_meta', 'added_post_meta', 'update_post_meta', 'updated_post_meta', 'delete_post_meta', 'deleted_post_meta', 'clean_post_cache' );
			foreach ( array_keys( get_post_stati() ) as $old ) {
				$deferred_hooks[] = $old . '_vkbm_booking';
				foreach ( array_merge( array( 'new' ), array_keys( get_post_stati() ) ) as $new ) {
					$deferred_hooks[] = $new . '_to_' . $old;
				}
			}
			$deferred_hooks = array_unique( array_merge( $deferred_hooks, array( 'pre_post_update', 'edit_post', 'edit_post_vkbm_booking', 'post_updated', 'wp_trash_post', 'trashed_post', 'untrash_post', 'untrashed_post' ) ) );
			foreach ( $deferred_hooks as $hook ) {
				$hooks[ $hook ] = $wp_filter[ $hook ] ?? null;
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- アクションをコミット後へ保留し finally で復元する。
				$wp_filter[ $hook ] = new \WP_Hook();
				add_action(
					$hook,
					static function ( ...$args ) use ( &$events, $hook ) {
						$events[] = array( $hook, $args );
					},
					10,
					10
				);
			}
			$booking_id = $save();
			if ( is_wp_error( $booking_id ) || ! $booking_id || $failed || $wpdb->last_error ) {
				throw new \RuntimeException();
			}
			// 別の操作IDでも、同じ予約の消費は会員ロック下で重複させない。
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d AND kind = 'consume' LIMIT 1", $booking_id ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				return (int) $booking_id;
			}
			$grant = $selected['grant'];
			if ( false === $wpdb->insert(
				$wpdb->prefix . 'vkbm_ticket_movements',
				array(
					'grant_id'     => $grant['id'],
					'booking_id'   => $booking_id,
					'target_month' => 'monthly' === $grant['grant_mode'] ? substr( $day, 0, 7 ) : '',
					'kind'         => 'consume',
					'delta'        => null === $grant['uses'] ? 0 : -1,
					'operation_id' => $operation,
					'memo'         => '',
					'actor_id'     => get_current_user_id(),
					'created_at'   => current_time( 'mysql', true ),
				)
			) ) {
				throw new \RuntimeException();
			}
			update_post_meta( (int) $booking_id, self::META_USED, '1' );
			update_post_meta(
				(int) $booking_id,
				'_vkbm_ticket_summary',
				array(
					'ticket'          => $selected['grant']['name'],
					'remaining_after' => $selected['remaining'],
				)
			);
			if ( $failed || $wpdb->last_error || false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException();
			}
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			foreach ( $events as list( $hook, $args ) ) {
				if ( in_array( $hook, array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ), true ) ) {
					wp_cache_delete( (int) $args[1], 'post_meta' );
				}
				if ( 'save_post' === $hook ) {
					clean_post_cache( (int) $args[0] );
					wp_cache_delete( (int) $args[0], 'post_meta' );
				}
			}
			$events = array();
			return self::error( 'storage' );
		} finally {
			$wpdb->reconnect_retries = $reconnect_retries;
			remove_filter( 'query', $monitor );
			foreach ( $hooks as $hook => $callbacks ) {
				if ( null === $callbacks ) {
					unset( $wp_filter[ $hook ] );
				} else {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 退避した同じフックを復元する。
					$wp_filter[ $hook ] = $callbacks;
				}
			}
			if ( is_int( $booking_id ) && $booking_id > 0 ) {
				clean_post_cache( $booking_id );
				wp_cache_delete( $booking_id, 'post_meta' );
			}
			foreach ( array_reverse( $locks ) as $lock ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		foreach ( $events as list( $hook, $args ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- 退避したWordPress標準アクションを再生する。
			do_action_ref_array( $hook, $args );
		}
		return (int) $booking_id;
	}
}
