<?php
/**
 * ゲスト申し込みの短期保存記録。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 予約とは独立した申し込み記録を管理する。
 */
class Guest_Request_Record {
	public const POST_TYPE   = 'vkbm_guest_request';
	public const META_PREFIX = '_vkbm_guest_request_';
	public const CRON_HOOK   = 'vkbm_guest_request_cleanup_daily';
	public const RETENTION   = 30 * DAY_IN_SECONDS;

	/** フックを登録する。 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'schedule_cleanup' ) );
		add_action( self::CRON_HOOK, array( $this, 'cleanup' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/** 非公開の保存先を登録する。 */
	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'can_export'          => false,
				'map_meta_cap'        => true,
				'capability_type'     => 'vkbm_guest_request',
				'exclude_from_search' => true,
				'supports'            => array(),
			)
		);
	}

	/**
	 * メタ値を取得する。
	 *
	 * @param int    $id 投稿 ID。
	 * @param string $key 項目名。
	 * @return mixed 保存値。
	 */
	public static function value( int $id, string $key ) {
		return get_post_meta( $id, self::META_PREFIX . $key, true );
	}

	/**
	 * トークンハッシュから記録を探す。
	 *
	 * @param string $hash SHA-256。
	 * @return int 投稿 ID。無ければ 0。
	 */
	public static function find( string $hash ): int {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'numberposts'      => 1,
				'meta_key'         => self::META_PREFIX . 'token_hash',
				'meta_value'       => $hash,
				'suppress_filters' => true,
			)
		);
		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * 送信前の記録を作る。記録できない場合も予約受付は継続する。
	 *
	 * @param string              $hash トークンハッシュ。
	 * @param array<string,mixed> $pending 確認待ちデータ。
	 * @param string              $slot_key 正規化済みの同一枠キー。
	 * @return int 投稿 ID。
	 */
	public static function prepare( string $hash, array $pending, string $slot_key ): int {
		$draft   = $pending['draft'];
		$guest   = $pending['guest'];
		$slot    = $draft['slot'] ?? array();
		$created = (int) $pending['created_at'];
		$tiers   = array();
		foreach ( (array) ( $draft['guest_tiers'] ?? array() ) as $tier ) {
			if ( is_array( $tier ) ) {
				$tiers[] = array(
					'label' => sanitize_text_field( (string) ( $tier['label'] ?? '' ) ),
					'count' => max( 0, (int) ( $tier['count'] ?? 0 ) ),
				);
			}
		}
		$id = wp_insert_post(
			array(
				'post_type'     => self::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => 'Guest request',
				'post_content'  => '',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $created ),
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			error_log( 'VKBM: failed to save guest request' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 保存失敗を運用ログに残す。
			return 0;
		}
		$menu_id       = (int) ( $draft['menu_id'] ?? 0 );
		$resource_id   = (int) ( $draft['resource_id'] ?? 0 );
		$menu_name     = $menu_id > 0 ? get_post_field( 'post_title', $menu_id ) : '';
		$resource_name = $resource_id > 0 ? get_post_field( 'post_title', $resource_id ) : '';
		$fields        = array(
			'token_hash'     => $hash,
			'slot_key'       => $slot_key,
			'status'         => 'preparing',
			'name'           => $guest['name'],
			'email'          => $guest['email'],
			'phone'          => $guest['phone'],
			'kind'           => isset( $draft['lodging'] ) ? 'lodging' : 'slot',
			'check_in_date'  => (string) ( $draft['lodging']['check_in_date'] ?? '' ),
			'check_out_date' => (string) ( $draft['lodging']['check_out_date'] ?? '' ),
			'start_at'       => (string) ( $slot['start_at'] ?? '' ),
			'end_at'         => (string) ( $slot['end_at'] ?? '' ),
			'menu_id'        => $menu_id,
			'menu_name'      => (string) ( $menu_name ? $menu_name : ( $draft['menu_label'] ?? '' ) ),
			'resource_id'    => $resource_id,
			'resource_name'  => (string) ( $resource_name ? $resource_name : ( $draft['staff_label'] ?? '' ) ),
			'guests'         => (int) ( $draft['guests'] ?? 1 ),
			'guest_tiers'    => $tiers,
			'created_at'     => $created,
			'expires_at'     => (int) $pending['expires_at'],
			'delete_at'      => $created + self::RETENTION,
		);
		foreach ( $fields as $key => $value ) {
			if ( ! update_post_meta( (int) $id, self::META_PREFIX . $key, $value ) ) {
				self::delete( (int) $id );
				error_log( 'VKBM: failed to save guest request meta' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 保存失敗を運用ログに残す。
				return 0;
			}
		}
		return (int) $id;
	}

	/**
	 * 送信後、準備中の記録だけを確認待ちに変える。
	 *
	 * @param string $hash トークンハッシュ。
	 */
	public static function mark_sent( string $hash ): void {
		global $wpdb;
		$id = self::find( $hash );
		if ( ! $id ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- 準備中の記録だけを原子的に更新する。
		$changed = $wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => 'waiting' ),
			array(
				'post_id'    => $id,
				'meta_key'   => self::META_PREFIX . 'status',
				'meta_value' => 'preparing',
			),
			array( '%s' ),
			array( '%d', '%s', '%s' )
		);
		if ( false === $changed ) {
			error_log( 'VKBM: failed to update guest request status' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 更新失敗を運用ログに残す。
		}
		wp_cache_delete( $id, 'post_meta' );
	}

	/**
	 * リンクの処理結果を反映する。
	 *
	 * @param string              $hash トークンハッシュ。
	 * @param array<string,mixed> $result 処理結果。
	 */
	public static function complete( string $hash, array $result ): void {
		$id = self::find( $hash );
		if ( ! $id ) {
			return;
		}
		if ( 'created' === $result['outcome'] ) {
			self::delete( $id );
			return;
		}
		if ( 'retry' === $result['outcome'] ) {
			return;
		}
		update_post_meta( $id, self::META_PREFIX . 'status', 'failed' );
		update_post_meta( $id, self::META_PREFIX . 'result', sanitize_key( (string) $result['outcome'] ) );
		update_post_meta( $id, self::META_PREFIX . 'reason', sanitize_key( (string) ( $result['code'] ?? '' ) ) );
		update_post_meta( $id, self::META_PREFIX . 'processed_at', time() );
	}

	/**
	 * 投稿を完全削除する。
	 *
	 * @param int $id 投稿 ID。
	 * @return bool 削除できたか。
	 */
	public static function delete( int $id ): bool {
		return self::POST_TYPE === get_post_type( $id ) && false !== wp_delete_post( $id, true );
	}

	/** 日次の削除を予約する。 */
	public function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/** 期限を過ぎた記録を上限付きで完全削除する。 */
	public function cleanup(): void {
		$locked_at = (int) get_option( 'vkbm_guest_request_cleanup_lock', 0 );
		if ( $locked_at > 0 && $locked_at < time() - HOUR_IN_SECONDS ) {
			delete_option( 'vkbm_guest_request_cleanup_lock' );
		}
		if ( ! add_option( 'vkbm_guest_request_cleanup_lock', time(), '', false ) ) {
			return;
		}
		try {
			$ids = get_posts(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'publish',
					'fields'      => 'ids',
					'numberposts' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- 日次処理を一度に 200 件へ制限する。
					'meta_query'  => array(
						array(
							'key'     => self::META_PREFIX . 'delete_at',
							'value'   => time(),
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
				)
			);
			foreach ( $ids as $id ) {
				self::delete( (int) $id );
			}
		} finally {
			delete_option( 'vkbm_guest_request_cleanup_lock' );
		}
	}

	/**
	 * エクスポーターを登録する。
	 *
	 * @param array $exporters 登録済み一覧。
	 * @return array
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['vkbm-guest-requests'] = array(
			'exporter_friendly_name' => __( 'Guest reservation requests', 'vk-booking-manager' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * 消去処理を登録する。
	 *
	 * @param array $erasers 登録済み一覧。
	 * @return array
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['vkbm-guest-requests'] = array(
			'eraser_friendly_name' => __( 'Guest reservation requests', 'vk-booking-manager' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * メールアドレスに一致する記録を取得する。
	 *
	 * @param string $email メールアドレス。
	 * @param int    $page ページ番号。
	 * @return WP_Query
	 */
	private function privacy_query( string $email, int $page ): WP_Query {
		return new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'paged'          => max( 1, $page ),
				'meta_query'     => array(
					array(
						'key'   => self::META_PREFIX . 'email',
						'value' => strtolower( trim( $email ) ),
					),
				),
			)
		);
	}

	/**
	 * 個人データを書き出す。
	 *
	 * @param string $email メールアドレス。
	 * @param int    $page ページ番号。
	 * @return array
	 */
	public function export( string $email, int $page = 1 ): array {
		if ( ! is_email( $email ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$query = $this->privacy_query( $email, $page );
		$data  = array();
		foreach ( $query->posts as $post ) {
			$items = array();
			foreach ( array( 'name', 'email', 'phone', 'start_at', 'end_at', 'check_in_date', 'check_out_date', 'menu_name', 'resource_name', 'guests', 'guest_tiers', 'created_at', 'expires_at', 'result', 'reason' ) as $key ) {
				$value   = self::value( $post->ID, $key );
				$items[] = array(
					'name'  => $key,
					'value' => is_array( $value ) ? wp_json_encode( $value ) : (string) $value,
				);
			}
			$data[] = array(
				'group_id'    => 'vkbm-guest-requests',
				'group_label' => __( 'Guest reservation requests', 'vk-booking-manager' ),
				'item_id'     => 'guest-request-' . $post->ID,
				'data'        => $items,
			);
		}
		return array(
			'data' => $data,
			'done' => $page >= $query->max_num_pages,
		);
	}

	/**
	 * 個人データと有効な確認リンクを消去する。
	 *
	 * @param string $email メールアドレス。
	 * @param int    $page 未使用。先頭から削除する。
	 * @return array
	 */
	public function erase( string $email, int $page = 1 ): array {
		if ( ! is_email( $email ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$query    = $this->privacy_query( $email, 1 );
		$removed  = false;
		$retained = false;
		foreach ( $query->posts as $post ) {
			$hash    = (string) self::value( $post->ID, 'token_hash' );
			$deleted = self::delete( $post->ID );
			if ( $deleted ) {
				delete_transient( Guest_Booking_Controller::PENDING_PREFIX . $hash );
			}
			$removed  = $deleted || $removed;
			$retained = ! $deleted || $retained;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => array(),
			'done'           => $query->found_posts <= 20,
		);
	}
}
