<?php
/**
 * チケット取引中の保存アクションを確定後まで保留する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

/** 予約データの保存と通知を分離する。 */
class Ticket_Deferred_Actions {
	/**
	 * 退避したコールバック。
	 *
	 * @var array
	 */
	private array $hooks = array();
	/**
	 * 保存アクションの引数。
	 *
	 * @var array
	 */
	private array $events = array();

	/** メタ保存のアクションを退避する。 */
	public function __construct() {
		global $wp_filter;
		$names = array( 'add_post_meta', 'added_post_meta', 'update_post_meta', 'updated_post_meta', 'delete_post_meta', 'deleted_post_meta', 'pre_post_update', 'edit_post', 'edit_post_vkbm_booking', 'post_updated', 'transition_post_status', 'save_post_vkbm_booking', 'save_post', 'wp_insert_post', 'wp_after_insert_post', 'wp_trash_post', 'trashed_post', 'untrash_post', 'untrashed_post', 'clean_post_cache' );
		foreach ( array_keys( get_post_stati() ) as $status ) {
			$names[] = $status . '_vkbm_booking';
			foreach ( array_merge( array( 'new' ), array_keys( get_post_stati() ) ) as $old ) {
				$names[] = $old . '_to_' . $status;
			}
		}
		foreach ( $names as $hook ) {
			$this->hooks[ $hook ] = $wp_filter[ $hook ] ?? null;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- finally で必ず同じフックへ復元する。
			$wp_filter[ $hook ] = new \WP_Hook();
			add_action(
				$hook,
				function ( ...$args ) use ( $hook ) {
					$this->events[] = array( $hook, $args );
				},
				10,
				10
			);
		}
	}

	/**
	 * 元のアクションを戻し、確定した変更だけ再生する。
	 *
	 * @param bool $committed 保存確定か。
	 * @return void
	 */
	public function finish( bool $committed ): void {
		global $wp_filter;
		foreach ( $this->hooks as $hook => $callbacks ) {
			if ( null === $callbacks ) {
				unset( $wp_filter[ $hook ] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 退避したフックを戻す。
				$wp_filter[ $hook ] = $callbacks;
			}
		}
		foreach ( $this->events as list( $hook, $args ) ) {
			if ( in_array( $hook, array( 'add_post_meta', 'added_post_meta', 'update_post_meta', 'updated_post_meta', 'delete_post_meta', 'deleted_post_meta' ), true ) ) {
				$id = (int) ( 'add_post_meta' === $hook ? $args[0] : $args[1] );
				wp_cache_delete( $id, 'post_meta' );
			}
			if ( $committed ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- 退避したアクションを再生する。
				do_action_ref_array( $hook, $args );
			}
		}
	}
}
