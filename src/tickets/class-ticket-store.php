<?php
/**
 * チケット専用テーブルの更新と記録の読み書き。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

// 専用テーブルは整合性確認の都度読み書きし、キャッシュしない。
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** サイト単位のスキーマを管理する。 */
class Ticket_Store {
	public const VERSION = '2';

	/** 現在の保存形式が利用できるかを返す。 @return bool 利用可能か。 */
	public static function ready(): bool {
		return self::VERSION === get_option( 'vkbm_ticket_schema' );
	}

	/** 旧版も含め削除保護が必要かを返す。 @return bool 記録を持ちうるか。 */
	public static function has_records_schema(): bool {
		return false !== get_option( 'vkbm_ticket_schema', false );
	}

	/** 予約と消費を同じ取引で保存できるか確認する。 @return bool 利用可能か。 */
	public static function supports_booking_transaction(): bool {
		global $wpdb;
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->users, $wpdb->prefix . 'vkbm_ticket_grants', $wpdb->prefix . 'vkbm_ticket_movements' ) as $table ) {
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
			if ( ! $status || 'InnoDB' !== $status['Engine'] ) {
				return false;
			}
		}
		return true;
	}

	/** フックを登録する。 @return void */
	public function register(): void {
		add_action( 'init', array( $this, 'upgrade' ), 5 );
		add_action( 'wp_initialize_site', array( $this, 'initialize_site' ), 200 );
	}

	/**
	 * 新しいサイトにもテーブルを用意する。
	 *
	 * @param \WP_Site $site サイト。
	 * @return void
	 */
	public function initialize_site( \WP_Site $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( VKBM_PLUGIN_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		$this->upgrade();
		restore_current_blog();
	}

	/**
	 * 作成結果を確認してから版を保存し、失敗時は次回再試行する。
	 *
	 * @return bool 作成済みか。
	 */
	public function upgrade(): bool {
		global $wpdb;
		if ( self::ready() ) {
			return true;
		}
		$old_index = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'vkbm_ticket_movements' ) ) ) ? $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $wpdb->prefix . 'vkbm_ticket_movements', 'booking_id' ), ARRAY_A ) : null;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- 未公開の一意索引を通常索引へ移行する。
		if ( $old_index && '0' === (string) $old_index['Non_unique'] && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX booking_id', $wpdb->prefix . 'vkbm_ticket_movements' ) ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}vkbm_ticket_grants (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 user_id bigint(20) unsigned NOT NULL,
 type_id bigint(20) unsigned NOT NULL,
 name text NOT NULL,
 grant_mode varchar(10) NOT NULL,
 uses int unsigned DEFAULT NULL,
 validity_value int unsigned DEFAULT NULL,
 validity_unit varchar(10) DEFAULT NULL,
 starts_on date NOT NULL,
 ends_on date DEFAULT NULL,
 cancelled_at datetime DEFAULT NULL,
 actor_id bigint(20) unsigned NOT NULL,
 created_at datetime NOT NULL,
 PRIMARY KEY  (id),
 KEY member_type (user_id,type_id),
 KEY type_status (type_id,cancelled_at,ends_on)
) ENGINE=InnoDB $collate;"
		);
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}vkbm_ticket_movements (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 grant_id bigint(20) unsigned NOT NULL,
 booking_id bigint(20) unsigned DEFAULT NULL,
 target_month varchar(7) NOT NULL DEFAULT '',
 kind varchar(20) NOT NULL,
 delta int NOT NULL DEFAULT 0,
 reverses_id bigint(20) unsigned DEFAULT NULL,
 operation_id varchar(36) NOT NULL,
 memo text NOT NULL,
 actor_id bigint(20) unsigned NOT NULL,
 created_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY operation_id (operation_id),
 UNIQUE KEY reverses_id (reverses_id),
 KEY booking_id (booking_id),
 KEY grant_month (grant_id,target_month)
) ENGINE=InnoDB $collate;"
		);
		// 行ロックとロールバックが利用できるテーブルだけを採用する。
		foreach ( array( 'grants', 'movements' ) as $suffix ) {
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $wpdb->prefix . 'vkbm_ticket_' . $suffix ) );
			if ( ! $status || 'InnoDB' !== $status->Engine ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL の列名。
				return false;
			}
		}
		$required = array(
			'grants'    => array( 'id', 'user_id', 'type_id', 'name', 'grant_mode', 'uses', 'validity_value', 'validity_unit', 'starts_on', 'ends_on', 'cancelled_at', 'actor_id', 'created_at' ),
			'movements' => array( 'id', 'grant_id', 'booking_id', 'target_month', 'kind', 'delta', 'reverses_id', 'operation_id', 'memo', 'actor_id', 'created_at' ),
		);
		foreach ( $required as $suffix => $columns ) {
			$table  = $wpdb->prefix . 'vkbm_ticket_' . $suffix;
			$actual = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
			if ( array_diff( $columns, $actual ) ) {
				return false;
			}
		}
		$indexes       = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $wpdb->prefix . 'vkbm_ticket_movements' ), ARRAY_A );
		$unique        = array();
		$booking_index = false;
		foreach ( $indexes as $index ) {
			if ( 'booking_id' === $index['Column_name'] && '1' === (string) $index['Non_unique'] ) {
				$booking_index = true;
			}
			if ( '0' === (string) $index['Non_unique'] ) {
				$unique[ $index['Key_name'] ][] = $index['Column_name'];
			}
		}
		if ( ! $booking_index || array( 'operation_id' ) !== ( $unique['operation_id'] ?? array() ) || array( 'reverses_id' ) !== ( $unique['reverses_id'] ?? array() ) ) {
			return false;
		}
		update_option( 'vkbm_ticket_schema', self::VERSION, false );
		return true;
	}
}
