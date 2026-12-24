<?php
/**
 * 会員への付与と、増減記録からの残り回数の計算。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

// 専用テーブルは整合性確認の都度読み書きし、キャッシュしない。
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

use VKBookingManager\Auth\Auth_Shortcodes;

/** 書き込みの排他と業務上の検証をまとめる。 */
class Ticket_Grants {

	/**
	 * 履歴と個人データ書き出しで共通の操作名を返す。
	 *
	 * @param string $kind 操作種類。
	 * @param string $name チケット名。
	 * @return string 操作名。未知の種類は元の値。
	 */
	public static function operation_label( string $kind, string $name ): string {
		$labels = array(
			'return'  => /* translators: %s: チケット名。 */ __( '%s returned after a reservation', 'vk-booking-manager' ),
			'consume' => /* translators: %s: チケット名。 */ __( '%s used for a reservation', 'vk-booking-manager' ),
			'grant'   => /* translators: %s: チケット名。 */ __( '%s granted', 'vk-booking-manager' ),
			'add'     => /* translators: %s: チケット名。 */ __( 'Uses added to %s', 'vk-booking-manager' ),
			'reverse' => /* translators: %s: チケット名。 */ __( 'Addition to %s cancelled', 'vk-booking-manager' ),
			'end'     => /* translators: %s: チケット名。 */ __( 'End scheduled for %s', 'vk-booking-manager' ),
			'cancel'  => /* translators: %s: チケット名。 */ __( '%s cancelled', 'vk-booking-manager' ),
			'restore' => /* translators: %s: チケット名。 */ __( '%s restored', 'vk-booking-manager' ),
		);
		return isset( $labels[ $kind ] ) ? sprintf( $labels[ $kind ], $name ) : $kind;
	}

	/**
	 * 回数を変更できる状態かを返す。
	 *
	 * @param array $grant 付与。
	 * @return bool 変更可能か。
	 */
	public static function can_adjust( array $grant ): bool {
		return null !== $grant['uses'] && ! in_array( self::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['state'], array( 'expired', 'ended', 'cancelled' ), true );
	}

	/**
	 * 追加を取り消せる状態と対象月かを返す。
	 *
	 * @param array $grant 付与。
	 * @param array $movement 元の追加記録。
	 * @return bool 取り消し可能か。
	 */
	public static function can_reverse( array $grant, array $movement ): bool {
		if ( ! self::can_adjust( $grant ) || 'add' !== $movement['kind'] ) {
			return false;
		}
		$day = 'monthly' === $grant['grant_mode'] ? max( $movement['target_month'] . '-01', $grant['starts_on'] ) : current_datetime()->format( 'Y-m-d' );
		if ( self::balance( $grant, $day )['remaining'] < (int) $movement['delta'] ) {
			return false;
		}
		return 'once' === $grant['grant_mode'] || ( $movement['target_month'] >= substr( $grant['starts_on'], 0, 7 ) && ( ! $grant['ends_on'] || $movement['target_month'] <= substr( $grant['ends_on'], 0, 7 ) ) );
	}

	/**
	 * 今月から12ヶ月先までで、追加できる月を返す。
	 *
	 * @param array $grant 付与。
	 * @return string[] 対象月。
	 */
	public static function addition_months( array $grant ): array {
		if ( ! self::can_adjust( $grant ) ) {
			return array();
		}
		$months = array();
		$first  = current_datetime()->modify( 'first day of this month' );
		for ( $offset = 0; $offset <= 12; ++$offset ) {
			$date  = $first->modify( '+' . $offset . ' months' );
			$month = $date->format( 'Y-m' );
			if ( $month >= substr( $grant['starts_on'], 0, 7 ) && ( ! $grant['ends_on'] || $month <= substr( $grant['ends_on'], 0, 7 ) ) ) {
				$months[] = $month;
			}
		}
		return $months;
	}

	/**
	 * 今月末で終了できるかを返す。
	 *
	 * @param array $grant 付与。
	 * @return bool 終了可能か。
	 */
	public static function can_end( array $grant ): bool {
		return 'monthly' === $grant['grant_mode'] && ! $grant['ends_on'] && in_array( self::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['state'], array( 'active', 'empty' ), true );
	}

	/**
	 * 店舗側の操作権限を返す。
	 *
	 * @return bool 操作可能か。
	 */
	public static function can_manage(): bool {
		return current_user_can( \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS ) && current_user_can( 'list_users' );
	}

	/**
	 * このサイトの会員かを返す。
	 *
	 * @param int $id ユーザーID。
	 * @return bool 付与可能か。
	 */
	public static function eligible( int $id ): bool {
		$user = get_userdata( $id );
		return $user && is_user_member_of_blog( $id ) && Auth_Shortcodes::is_booking_customer( $user );
	}

	/**
	 * サイトの暦日を厳密に読み込む。
	 *
	 * @param string $value 日付。
	 * @return \DateTimeImmutable|null 日付。
	 */
	public static function date( string $value ): ?\DateTimeImmutable {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * 月末を丸めて有効期限を求める。
	 *
	 * @param string $start 付与日。
	 * @param int    $value 期間。
	 * @param string $unit 単位。
	 * @return string 最終日。
	 */
	public static function expiry( string $start, int $value, string $unit ): string {
		$date = self::date( $start );
		if ( 'months' === $unit ) {
			$month = $date->modify( 'first day of this month' )->modify( '+' . $value . ' months' );
			return $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'm' ), min( (int) $date->format( 'd' ), (int) $month->format( 't' ) ) )->format( 'Y-m-d' );
		}
		return $date->modify( '+' . $value . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * 付与と記録をまとめて読み込む。
	 *
	 * @param int[] $users 会員ID。
	 * @return array 付与一覧。
	 */
	public function for_users( array $users ): array {
		global $wpdb;
		$users = array_filter( array_map( 'absint', $users ) );
		if ( ! $users ) {
			return array();
		}
		$ids    = implode( ',', $users );
		$grants = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_grants WHERE user_id IN ($ids) ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- absint 済みID。
		if ( ! $grants ) {
			return array();
		}
		_prime_post_caches( array_map( 'absint', array_column( $grants, 'type_id' ) ), false, true );
		$ids       = implode( ',', array_map( 'absint', array_column( $grants, 'id' ) ) );
		$movements = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id IN ($ids) ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- absint 済みID。
		$grouped   = array();
		foreach ( $movements as $movement ) {
			$grouped[ $movement['grant_id'] ][] = $movement;
		}
		foreach ( $grants as &$grant ) {
			$grant['movements'] = $grouped[ $grant['id'] ] ?? array();
		}
		return $grants;
	}

	/**
	 * 指定日の残り回数と状態を求める。
	 *
	 * @param array  $grant 記録込みの付与。
	 * @param string $day 判定日。
	 * @return array 状態・残り回数・増減。
	 */
	public static function balance( array $grant, string $day ): array {
		$delta = 0;

		foreach ( $grant['movements'] ?? array() as $movement ) {
			if ( 'monthly' !== $grant['grant_mode'] || substr( $day, 0, 7 ) === $movement['target_month'] ) {
				$delta += (int) $movement['delta'];
			}
		}
		$remaining = null === $grant['uses'] ? null : (int) $grant['uses'] + $delta;
		$state     = 'active';
		if ( $grant['cancelled_at'] ) {
			$state = 'cancelled';
		} elseif ( $grant['ends_on'] && $day > $grant['ends_on'] ) {
			$state = 'monthly' === $grant['grant_mode'] ? 'ended' : 'expired';
		} elseif ( $day < $grant['starts_on'] ) {
			$state = 'scheduled';
		} elseif ( null !== $remaining && $remaining <= 0 ) {
			$state = 'empty';
		} elseif ( 'monthly' === $grant['grant_mode'] && $grant['ends_on'] ) {
			$state = 'ending';
		}
		return array(
			'state'     => $state,
			'remaining' => $remaining,
			'delta'     => $delta,
		);
	}

	/**
	 * 追加と予約使用の内訳を返す。
	 *
	 * @param array  $grant 記録込みの付与。
	 * @param string $day 判定日。
	 * @return array 追加数と使用回数。
	 */
	public static function breakdown( array $grant, string $day ): array {
		$result = array(
			'added' => 0,
			'used'  => 0,
		);
		foreach ( $grant['movements'] ?? array() as $movement ) {
			if ( 'monthly' === $grant['grant_mode'] && substr( $day, 0, 7 ) !== $movement['target_month'] ) {
				continue;
			}
			if ( in_array( $movement['kind'], array( 'add', 'reverse' ), true ) ) {
				$result['added'] += (int) $movement['delta'];
			} elseif ( 'consume' === $movement['kind'] ) {
				++$result['used'];
			} elseif ( 'return' === $movement['kind'] ) {
				--$result['used'];
			}
		}
		return $result;
	}

	/**
	 * 利用中の会員数を一度の問い合わせで取得する。
	 *
	 * @return array 種類IDをキーにした人数。
	 */
	public static function active_counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type_id, COUNT(DISTINCT user_id) AS total FROM {$wpdb->prefix}vkbm_ticket_grants WHERE cancelled_at IS NULL AND (ends_on IS NULL OR ends_on >= %s) GROUP BY type_id", current_datetime()->format( 'Y-m-d' ) ), ARRAY_A );
		return array_column( $rows ?? array(), 'total', 'type_id' );
	}

	/**
	 * 種類の削除と共有する接続単位のロック名を返す。
	 *
	 * @param int $id 種類ID。
	 * @return string ロック名。
	 */
	public static function lock_name( int $id ): string {
		global $wpdb;
		return 'vkbm-ticket-' . md5( $wpdb->prefix . ':' . $id );
	}

	/**
	 * 月額の期間重複をロック取得後に検査する。
	 *
	 * @param array $grant 付与候補。
	 * @return bool 重複するか。
	 * @throws \RuntimeException 検査クエリの失敗時.
	 */
	private function overlaps( array $grant ): bool {
		global $wpdb;
		if ( 'monthly' !== $grant['grant_mode'] ) {
			return false;
		}
		$overlap = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE user_id = %d AND type_id = %d AND id <> %d AND grant_mode = 'monthly' AND cancelled_at IS NULL AND (ends_on IS NULL OR ends_on >= %s) AND starts_on <= %s LIMIT 1 FOR UPDATE", $grant['user_id'], $grant['type_id'], $grant['id'] ?? 0, $grant['starts_on'], $grant['ends_on'] ?? '9999-12-31' ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) );
		}
		return (bool) $overlap;
	}

	/**
	 * 付与・追加・追加取り消し・終了・復元を原子的に保存する。
	 *
	 * @param int    $user_id 会員ID。
	 * @param string $action 操作。
	 * @param array  $input 検証前の入力。
	 * @param string $operation 操作ID。
	 * @return int|\WP_Error 記録IDまたはエラー。
	 * @throws \RuntimeException 保存失敗時は内部で捕捉してエラーを返す.
	 */
	public function write( int $user_id, string $action, array $input, string $operation ) {
		global $wpdb;
		if ( ! self::can_manage() || ! self::eligible( $user_id ) ) {
			return new \WP_Error( 'forbidden', __( 'You cannot manage tickets for this member.', 'vk-booking-manager' ) );
		}
		if ( ! wp_is_uuid( $operation ) || ! ( new Ticket_Store() )->upgrade() ) {
			return new \WP_Error( 'storage', __( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) );
		}
		if ( in_array( $action, array( 'end', 'cancel' ), true ) && ! Ticket_Store::supports_booking_transaction() ) {
			return Ticket_Booking::error( 'storage' );
		}
		$reconnect_retries       = $wpdb->reconnect_retries;
		$wpdb->reconnect_retries = 0;
		$today                   = current_datetime()->format( 'Y-m-d' );
		$now                     = current_time( 'mysql', true );
		$type_lock               = '';
		$cancelled               = array();
		$deferred                = null;
		$committed               = false;
		try {
			$this->query( 'START TRANSACTION' );
			// 同一会員の新規付与も、既存行がない場合から直列化する。
			$locked_user = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d FOR UPDATE", $user_id ) );
			if ( (int) $locked_user !== $user_id || $wpdb->last_error || ! self::eligible( $user_id ) ) {
				throw new \RuntimeException( __( 'You cannot manage tickets for this member.', 'vk-booking-manager' ) );
			}
			$duplicate = $wpdb->get_row( $wpdb->prepare( "SELECT m.id, g.user_id FROM {$wpdb->prefix}vkbm_ticket_movements m INNER JOIN {$wpdb->prefix}vkbm_ticket_grants g ON g.id = m.grant_id WHERE m.operation_id = %s", $operation ), ARRAY_A );
			if ( $duplicate ) {
				if ( (int) $duplicate['user_id'] !== $user_id ) {
					throw new \RuntimeException( __( 'Invalid ticket operation.', 'vk-booking-manager' ) );
				}
				$this->query( 'COMMIT' );
				return (int) $duplicate['id'];
			}
			$grant = null;
			if ( 'grant' !== $action ) {
				$grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_grants WHERE id = %d AND user_id = %d FOR UPDATE", absint( $input['grant_id'] ?? 0 ), $user_id ), ARRAY_A );
				if ( ! $grant ) {
					throw new \RuntimeException( __( 'Invalid ticket operation.', 'vk-booking-manager' ) );
				}
			}
			$type_id = $grant ? (int) $grant['type_id'] : absint( $input['type_id'] ?? 0 );
			// 削除と付与を同じ名前付きロックで直列化する。
			$type_lock = self::lock_name( $type_id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $type_lock ) ) ) {
				throw new \RuntimeException( esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) );
			}
			// 種類の投稿行も書き込み中はロックする。
			$type     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $type_id ), ARRAY_A );
			$movement = array(
				'target_month' => '',
				'kind'         => $action,
				'delta'        => 0,
				'operation_id' => $operation,
				'memo'         => sanitize_textarea_field( $input['memo'] ?? '' ),
				'actor_id'     => get_current_user_id(),
				'created_at'   => $now,
			);
			if ( 'grant' === $action ) {
				$rules = get_post_meta( $type_id, Ticket_Types::META_KEY, true );
				if ( ! $type || Ticket_Types::POST_TYPE !== $type['post_type'] || 'publish' !== $type['post_status'] || get_post_meta( $type_id, '_vkbm_ticket_stopped', true ) || ! is_array( $rules ) || is_wp_error( Ticket_Types::validate( $rules, $rules ) ) ) {
					throw new \RuntimeException( __( 'Choose an available ticket type.', 'vk-booking-manager' ) );
				}
				$start = (string) ( $input['starts_on'] ?? '' );
				if ( 'monthly' === $rules['grant_mode'] ) {
					$start .= '-01';
					if ( $start < substr( $today, 0, 7 ) . '-01' || $start > current_datetime()->modify( 'first day of this month' )->modify( '+12 months' )->format( 'Y-m-d' ) ) {
						throw new \RuntimeException( __( 'Choose a starting month within the next 12 months.', 'vk-booking-manager' ) );
					}
				}
				if ( ! self::date( $start ) ) {
					throw new \RuntimeException( __( 'Enter a valid grant date.', 'vk-booking-manager' ) );
				}
				$uses = $rules['uses'];
				if ( 'once' === $rules['grant_mode'] && null !== $uses ) {
					$uses = $input['uses'] ?? $uses;
					if ( ! preg_match( '/^[1-9][0-9]{0,3}$/D', (string) $uses ) ) {
						throw new \RuntimeException( __( 'Enter a number of uses from 1 to 9999.', 'vk-booking-manager' ) );
					}
				}
				$end = 'once' === $rules['grant_mode'] ? self::expiry( $start, (int) $rules['validity_value'], $rules['validity_unit'] ) : null;
				if ( $end && $end < $today ) {
					throw new \RuntimeException( __( 'This grant date results in an expired ticket.', 'vk-booking-manager' ) . ' ' . __( 'Please correct the grant date.', 'vk-booking-manager' ) );
				}
				$grant = array(
					'user_id'        => $user_id,
					'type_id'        => $type_id,
					'name'           => $type['post_title'],
					'grant_mode'     => $rules['grant_mode'],
					'uses'           => null === $uses ? null : (int) $uses,
					'validity_value' => $rules['validity_value'],
					'validity_unit'  => $rules['validity_unit'],
					'starts_on'      => $start,
					'ends_on'        => $end,
					'actor_id'       => get_current_user_id(),
					'created_at'     => $now,
				);
				if ( $this->overlaps( $grant ) ) {
					throw new \RuntimeException( __( 'This member already has this monthly ticket during that period.', 'vk-booking-manager' ) );
				}
				if ( false === $wpdb->insert( $wpdb->prefix . 'vkbm_ticket_grants', $grant ) ) {
					throw new \RuntimeException( esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) );
				}
				$grant['id'] = $wpdb->insert_id;
			} else {
				$grant['movements'] = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d", $grant['id'] ), ARRAY_A );
				$state              = self::balance( $grant, $today )['state'];
				$live               = ! in_array( $state, array( 'expired', 'ended', 'cancelled' ), true );
				$update             = array();
				if ( 'add' === $action || 'reverse' === $action ) {
					if ( ! self::can_adjust( $grant ) ) {
						throw new \RuntimeException( __( 'Uses cannot be added to this ticket.', 'vk-booking-manager' ) );
					}
					$month = 'monthly' === $grant['grant_mode'] ? (string) ( $input['target_month'] ?? '' ) : '';
					if ( 'reverse' === $action ) {
						$original = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_movements WHERE id = %d AND grant_id = %d AND kind = 'add' FOR UPDATE", absint( $input['movement_id'] ?? 0 ), $grant['id'] ), ARRAY_A );
						if ( ! $original || ! self::can_adjust( $grant ) || ( 'monthly' === $grant['grant_mode'] && ( $original['target_month'] < substr( $grant['starts_on'], 0, 7 ) || ( $grant['ends_on'] && $original['target_month'] > substr( $grant['ends_on'], 0, 7 ) ) ) ) ) {
							throw new \RuntimeException( __( 'Invalid ticket operation.', 'vk-booking-manager' ) );
						}
						$month                   = $original['target_month'];
						$movement['reverses_id'] = $original['id'];
						$movement['delta']       = - (int) $original['delta'];
					} else {
						if ( ! preg_match( '/^[1-9][0-9]{0,3}$/D', (string) ( $input['uses'] ?? '' ) ) ) {
							throw new \RuntimeException( __( 'Enter a number of uses from 1 to 9999.', 'vk-booking-manager' ) );
						}
						$movement['delta'] = (int) $input['uses'];
					}
					$day = $today;
					if ( 'monthly' === $grant['grant_mode'] ) {
						if ( 'add' === $action && ! in_array( $month, self::addition_months( $grant ), true ) ) {
							throw new \RuntimeException( __( 'Choose a month within the next 12 months and the ticket period.', 'vk-booking-manager' ) );
						}
						$day = max( $month . '-01', $grant['starts_on'] );
						if ( substr( $day, 0, 7 ) !== $month || ( $grant['ends_on'] && $day > $grant['ends_on'] ) ) {
							throw new \RuntimeException( __( 'That month is outside the ticket period.', 'vk-booking-manager' ) );
						}
					}
					if ( self::balance( $grant, $day )['remaining'] + $movement['delta'] < 0 ) {
						throw new \RuntimeException( __( 'These additional uses have already been used.', 'vk-booking-manager' ) );
					}
					$movement['target_month'] = $month;
				} elseif ( 'cancel' === $action && $live ) {
					$update['cancelled_at'] = $now;
				} elseif ( 'end' === $action && self::can_end( $grant ) ) {
					$update['ends_on'] = current_datetime()->format( 'Y-m-t' );
					if ( $update['ends_on'] < $grant['starts_on'] ) {
						throw new \RuntimeException( __( 'Cancel this ticket before its starting month.', 'vk-booking-manager' ) );
					}
				} elseif ( 'restore' === $action && ( $grant['cancelled_at'] || $grant['ends_on'] ) ) {
					if ( ! $type || Ticket_Types::POST_TYPE !== $type['post_type'] || 'trash' === $type['post_status'] || ( $grant['ends_on'] && $grant['ends_on'] < $today ) ) {
						throw new \RuntimeException( __( 'This ticket cannot be restored.', 'vk-booking-manager' ) );
					}
					$update['cancelled_at'] = null;
					if ( ! $grant['cancelled_at'] && 'monthly' === $grant['grant_mode'] ) {
						$update['ends_on'] = null;
					}
					if ( $this->overlaps( array_merge( $grant, $update ) ) ) {
						throw new \RuntimeException( __( 'This member already has this monthly ticket during that period.', 'vk-booking-manager' ) );
					}
				} else {
					throw new \RuntimeException( __( 'Invalid ticket operation.', 'vk-booking-manager' ) );
				}
				if ( in_array( $action, array( 'end', 'cancel' ), true ) ) {
					$deferred  = new Ticket_Deferred_Actions();
					$cancelled = Ticket_Grant_Cancellation::save( (int) $grant['id'], $action, (string) ( $input['reservations_token'] ?? '' ) );
					if ( is_wp_error( $cancelled ) ) {
						throw new \RuntimeException( $cancelled->get_error_message() );
					}
				}
				if ( $update && false === $wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', $update, array( 'id' => $grant['id'] ) ) ) {
					throw new \RuntimeException( esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) );
				}
			}
			$movement['grant_id'] = $grant['id'];
			if ( false === $wpdb->insert( $wpdb->prefix . 'vkbm_ticket_movements', $movement ) ) {
				throw new \RuntimeException( esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) );
			}
			$id = (int) $wpdb->insert_id;
			$this->query( 'COMMIT' );
			$committed = true;
			return $id;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'ticket', $error->getMessage() );
		} finally {
			$wpdb->reconnect_retries = $reconnect_retries;
			if ( $type_lock ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $type_lock ) );
			}
			if ( $deferred ) {
				$deferred->finish( $committed );
			}
			if ( $committed && is_array( $cancelled ) ) {
				Ticket_Grant_Cancellation::notify( $cancelled );
			}
		}
	}

	/**
	 * DBエラーでトランザクションを中断する。
	 *
	 * @param string $sql クエリ。
	 * @throws \RuntimeException DB操作失敗時.
	 * @return void
	 */
	private function query( string $sql ): void {
		global $wpdb;
		if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- 呼び出し元で prepare 済み。
			throw new \RuntimeException( esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) );
		}
	}
}
