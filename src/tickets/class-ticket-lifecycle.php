<?php
/**
 * チケットの削除ガードと個人データ対応。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

// 専用テーブルは整合性確認の都度読み書きし、キャッシュしない。
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** 種類・会員・サイトのライフサイクルをつなぐ。 */
class Ticket_Lifecycle {
	/**
	 * 匿名化された予約との連絡を外し、消費残数は維持する。
	 *
	 * @param int $booking_id 予約ID。
	 * @return void
	 */
	public function detach_booking( int $booking_id ): void {
		global $wpdb;
		if ( Ticket_Store::ready() ) {
			$wpdb->update( $wpdb->prefix . 'vkbm_ticket_movements', array( 'booking_id' => null ), array( 'booking_id' => $booking_id ) );
		}
	}

	/**
	 * ロック中の種類ID。
	 *
	 * @var int
	 */
	private $locked = 0;

	/** フックを登録する。 @return void */
	public function register(): void {
		add_filter( 'pre_trash_post', array( $this, 'guard' ), 10, 2 );
		add_filter( 'pre_delete_post', array( $this, 'guard' ), 10, 2 );
		add_action( 'trashed_post', array( $this, 'unlock' ) );
		add_action( 'deleted_post', array( $this, 'unlock' ) );
		add_action( 'shutdown', array( $this, 'release_pending_lock' ) );
		add_action( 'delete_user', array( $this, 'delete_member' ) );
		add_action( 'wpmu_delete_user', array( $this, 'delete_network_member' ) );
		add_action( 'remove_user_from_blog', array( $this, 'remove_member' ), 10, 2 );
		add_action( 'vkbm_booking_anonymized', array( $this, 'detach_booking' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
	}

	/**
	 * 投稿をロックして利用中の付与があれば削除を止める。
	 *
	 * @param mixed    $check 既存の判断。
	 * @param \WP_Post $post 種類。
	 * @return mixed 判断。
	 */
	public function guard( $check, \WP_Post $post ) {
		global $wpdb;
		if ( null !== $check || Ticket_Types::POST_TYPE !== $post->post_type ) {
			return $check;
		}
		if ( ! Ticket_Store::has_records_schema() ) {
			return $check;
		}
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', Ticket_Grants::lock_name( (int) $post->ID ) ) ) ) {
			return false;
		}
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE type_id = %d AND cancelled_at IS NULL AND (ends_on IS NULL OR ends_on >= %s) LIMIT 1", $post->ID, current_datetime()->format( 'Y-m-d' ) ) );
		if ( $active || $wpdb->last_error ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', Ticket_Grants::lock_name( (int) $post->ID ) ) );
			if ( $active && is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
				wp_die( wp_kses_post( self::deletion_message( $post ) ), '', array( 'back_link' => true ) );
			}
			return false;
		}
		$this->locked = $post->ID;
		return $check;
	}

	/**
	 * 削除できない理由と代わりの操作を返す。
	 *
	 * @param \WP_Post $post 種類。
	 * @return string 案内HTML。
	 */
	public static function deletion_message( \WP_Post $post ): string {
		return '<p><strong>' . esc_html( $post->post_title ) . '</strong></p><p>' . esc_html__( 'This type cannot be deleted while members are using it.', 'vk-booking-manager' ) . '</p><p><a href="' . esc_url( get_edit_post_link( $post->ID, 'raw' ) ) . '">' . esc_html__( 'To stop offering it, select Stop new grants.', 'vk-booking-manager' ) . '</a></p><p><a href="' . esc_url( admin_url( 'edit.php?post_type=' . Ticket_Types::POST_TYPE ) ) . '">' . esc_html__( 'Back', 'vk-booking-manager' ) . '</a></p>';
	}

	/**
	 * 投稿の更新後にロックを解放する。
	 *
	 * @param int $id 投稿ID。
	 * @return void
	 */
	public function unlock( int $id ): void {
		global $wpdb;
		if ( $this->locked === $id ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', Ticket_Grants::lock_name( $this->locked ) ) );
			$this->locked = 0;
		}
	}

	/** 中断時にも削除のロックを解放する。 @return void */
	public function release_pending_lock(): void {
		global $wpdb;
		if ( $this->locked ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', Ticket_Grants::lock_name( $this->locked ) ) );
			$this->locked = 0;
		}
	}

	/**
	 * 会員の付与と記録をまとめて消す。
	 *
	 * @param int $id 会員ID。
	 * @return bool 成功したか。
	 */
	public function delete_member( int $id ): bool {
		global $wpdb;
		if ( ! Ticket_Store::has_records_schema() ) {
			return true;
		}
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d FOR UPDATE", $id ) );
		$records = $wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->prefix}vkbm_ticket_movements m INNER JOIN {$wpdb->prefix}vkbm_ticket_grants g ON g.id = m.grant_id WHERE g.user_id = %d", $id ) );
		$grants  = $wpdb->delete( $wpdb->prefix . 'vkbm_ticket_grants', array( 'user_id' => $id ) );
		$success = false !== $records && false !== $grants;
		if ( $success ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		return $success;
	}

	/**
	 * サイト離脱時に対象サイトの記録を消す。
	 *
	 * @param int $id 会員ID。
	 * @param int $blog サイトID。
	 * @return void
	 */
	public function remove_member( int $id, int $blog ): void {
		if ( ! is_multisite() ) {
			$this->delete_member( $id );
			return;
		}
		switch_to_blog( $blog );
		$this->delete_member( $id );
		restore_current_blog();
	}

	/**
	 * ネットワーク削除で各サイトの記録を消す。
	 *
	 * @param int $id 会員ID。
	 * @return void
	 */
	public function delete_network_member( int $id ): void {
		foreach ( get_blogs_of_user( $id, true ) as $site ) {
			$this->remove_member( $id, (int) $site->userblog_id );
		}
	}

	/**
	 * 書き出しを登録する。
	 *
	 * @param array $items 登録済み処理。
	 * @return array 処理一覧。
	 */
	public function exporters( array $items ): array {
		$items['vkbm-tickets'] = array(
			'exporter_friendly_name' => __( 'Member tickets', 'vk-booking-manager' ),
			'callback'               => array( $this, 'export' ),
		);
		return $items;
	}

	/**
	 * 消去を登録する。
	 *
	 * @param array $items 登録済み処理。
	 * @return array 処理一覧。
	 */
	public function erasers( array $items ): array {
		$items['vkbm-tickets'] = array(
			'eraser_friendly_name' => __( 'Member tickets', 'vk-booking-manager' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $items;
	}

	/**
	 * 内部メモと操作者を除いた付与と増減を50件ずつ出す。
	 *
	 * @param string $email 依頼メール。
	 * @param int    $page ページ。
	 * @return array 書き出し結果。
	 */
	public function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		$rows = $user ? $wpdb->get_results( $wpdb->prepare( "SELECT g.name, g.starts_on, g.ends_on, g.uses, g.cancelled_at, m.id, m.kind, m.delta, m.target_month, m.created_at FROM {$wpdb->prefix}vkbm_ticket_grants g INNER JOIN {$wpdb->prefix}vkbm_ticket_movements m ON m.grant_id = g.id WHERE g.user_id = %d ORDER BY m.id LIMIT 50 OFFSET %d", $user->ID, max( 0, $page - 1 ) * 50 ), ARRAY_A ) : array();
		$data = array();
		foreach ( $rows as $row ) {
			// 操作名は管理画面とそろえ、保存時刻だけをサイト時刻に変換する。
			$row['kind'] = Ticket_Grants::operation_label( $row['kind'], $row['name'] );
			foreach ( array( 'created_at', 'cancelled_at' ) as $key ) {
				if ( ! empty( $row[ $key ] ) ) {
					$row[ $key ] = get_date_from_gmt( $row[ $key ] );
				}
			}
			$values = array();
			foreach ( array(
				'name'         => __( 'Ticket', 'vk-booking-manager' ),
				'starts_on'    => __( 'Grant date', 'vk-booking-manager' ),
				'ends_on'      => __( 'Expiry date', 'vk-booking-manager' ),
				'uses'         => __( 'Granted uses', 'vk-booking-manager' ),
				'cancelled_at' => __( 'Cancelled at', 'vk-booking-manager' ),
				'kind'         => __( 'Operation', 'vk-booking-manager' ),
				'delta'        => __( 'Change in uses', 'vk-booking-manager' ),
				'target_month' => __( 'Month', 'vk-booking-manager' ),
				'created_at'   => __( 'Date', 'vk-booking-manager' ),
			) as $key => $label ) {
				$values[] = array(
					'name'  => $label,
					'value' => 'uses' === $key && null === $row[ $key ] ? __( 'Unlimited', 'vk-booking-manager' ) : (string) $row[ $key ],
				);
			}
			$data[] = array(
				'group_id'    => 'vkbm-tickets',
				'group_label' => __( 'Member tickets', 'vk-booking-manager' ),
				'item_id'     => 'ticket-movement-' . $row['id'],
				'data'        => $values,
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < 50,
		);
	}

	/**
	 * メールに一致する会員の記録を消す。
	 *
	 * @param string $email 依頼メール。
	 * @return array 消去結果。
	 */
	public function erase( string $email ): array {
		$user = get_user_by( 'email', $email );
		global $wpdb;
		$has_data = $user && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE user_id = %d LIMIT 1", $user->ID ) );
		$ok       = ! $user || $this->delete_member( (int) $user->ID );
		return array(
			'items_removed'  => (bool) $has_data && $ok,
			'items_retained' => ! $ok,
			'messages'       => $ok ? array() : array( __( 'Ticket records could not be erased.', 'vk-booking-manager' ) ),
			'done'           => true,
		);
	}
}
