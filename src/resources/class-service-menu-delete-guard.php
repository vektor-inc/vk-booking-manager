<?php
/**
 * サービスメニューの削除ガード。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Resources;

use VKBookingManager\Assets\Common_Styles;
use VKBookingManager\Capabilities\Capabilities;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/** メニュー固有の文言と REST 応答を提供する。 */
class Service_Menu_Delete_Guard extends Booking_Linked_Post_Delete_Guard {
	protected const POST_TYPE                = 'vkbm_service_menu';
	protected const META_LINKED_POST_ID      = '_vkbm_booking_service_id';
	protected const NOTICE_TRANSIENT_PREFIX  = 'vkbm_service_menu_guard_notice_';
	protected const AJAX_ACTION              = 'vkbm_service_menu_delete_check';
	protected const NONCE_ACTION             = 'vkbm_service_menu_delete_guard';
	protected const MANAGE_CAPABILITY        = Capabilities::MANAGE_SERVICE_MENUS;
	protected const QUERY_VAR_LINKED_POST_ID = self::QUERY_VAR_SERVICE_MENU_ID;
	public const QUERY_VAR_SERVICE_MENU_ID   = 'vkbm_service_menu_id';

	/** 共通フックとメニュー専用 REST フックを登録する。 */
	public function register(): void {
		$this->register_hooks();
		add_filter( 'rest_pre_dispatch', array( $this, 'guard_rest_delete' ), 10, 3 );
		add_action( 'rest_delete_' . self::POST_TYPE, array( $this, 'add_rest_warning' ), 10, 3 );
	}

	/**
	 * メニューの表示名を返す。
	 *
	 * @param int $post_id 投稿 ID。
	 * @return string 表示名。
	 */
	protected static function get_linked_post_name( int $post_id ): string {
		return get_the_title( $post_id );
	}

	/**
	 * 完全削除を止める理由を返す。
	 *
	 * @return WP_Error 予約との競合を示す HTTP 409 エラー。
	 */
	protected function get_delete_error(): WP_Error {
		return new WP_Error(
			'vkbm_service_menu_has_bookings',
			vkbm_get_admin_menu_label_text(
				__( 'This service menu cannot be permanently deleted because a booking is still linked to it.', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'This %s cannot be permanently deleted because a booking is still linked to it.', 'vk-booking-manager' )
			),
			array( 'status' => 409 )
		);
	}

	/**
	 * 権限のあるメニューの REST 完全削除に、具体的な理由を返す。
	 *
	 * @param mixed           $result 先行するフィルターの結果。
	 * @param WP_REST_Server  $server REST サーバー。
	 * @param WP_REST_Request $request リクエスト。
	 * @return mixed 処理結果またはエラー。
	 */
	public function guard_rest_delete( $result, WP_REST_Server $server, WP_REST_Request $request ) {
		unset( $server );
		if ( null !== $result || 'DELETE' !== $request->get_method() || ! rest_sanitize_boolean( $request->get_param( 'force' ) ) ) {
			return $result;
		}

		// ID パラメーターはルーティング前なので URL から取得する。
		$type  = get_post_type_object( self::POST_TYPE );
		$base  = $type->rest_base ? $type->rest_base : self::POST_TYPE;
		$space = $type->rest_namespace ? $type->rest_namespace : 'wp/v2';
		if ( ! preg_match( '#^/' . preg_quote( $space . '/' . $base, '#' ) . '/(\d+)/?$#', $request->get_route(), $matches ) ) {
			return $result;
		}
		$id = (int) $matches[1];
		// 権限のない利用者には本体の認証・権限エラーを返す。
		if ( ! static::is_resource_post( $id ) || ! current_user_can( 'delete_post', $id ) ) {
			return $result;
		}
		return self::has_linked_bookings( $id ) ? $this->get_delete_error() : $result;
	}

	/**
	 * ゴミ箱移動に成功した REST 応答に予約件数と確認先を追加する。
	 *
	 * @param WP_Post          $post 対象投稿。
	 * @param WP_REST_Response $response 応答。
	 * @param WP_REST_Request  $request リクエスト。
	 */
	public function add_rest_warning( WP_Post $post, WP_REST_Response $response, WP_REST_Request $request ): void {
		if ( rest_sanitize_boolean( $request->get_param( 'force' ) ) ) {
			return;
		}
		$data                      = $response->get_data();
		$data['vkbm_delete_guard'] = array(
			'active_booking_count' => self::count_active_bookings( $post->ID ),
			'active_bookings_url'  => self::bookings_url( $post->ID, true ),
		);
		$response->set_data( $data );
	}

	/**
	 * 予約一覧への URL を返す。
	 *
	 * @param int  $post_id メニュー ID。
	 * @param bool $active_only 対応中だけに絞るか。
	 * @return string 管理画面 URL。
	 */
	public static function bookings_url( int $post_id, bool $active_only ): string {
		$args = array(
			'post_type'                     => 'vkbm_booking',
			self::QUERY_VAR_SERVICE_MENU_ID => $post_id,
		);
		if ( $active_only ) {
			$args[ self::QUERY_VAR_ACTIVE_ONLY ] = 1;
		}
		return add_query_arg( $args, admin_url( 'edit.php' ) );
	}

	/**
	 * ゴミ箱移動の影響を説明する。
	 *
	 * @return string 説明文。
	 */
	private static function warning_detail(): string {
		return vkbm_get_admin_menu_label_text(
			__( 'Moving this service menu to the Trash hides it from the booking page and stops new bookings.', 'vk-booking-manager' ),
			/* translators: %s: メニューの呼び方。 */
			__( 'Moving this %s to the Trash hides it from the booking page and stops new bookings.', 'vk-booking-manager' )
		) . ' ' . __( 'Existing bookings will not be cancelled.', 'vk-booking-manager' )
			. ' ' . __( 'Customers will no longer be able to reschedule these bookings.', 'vk-booking-manager' );
	}

	/**
	 * ゴミ箱移動後の影響と復元方法を説明する。
	 *
	 * @param int $count メニュー件数。
	 * @return string 通知本文。
	 */
	private static function trash_notice_detail( int $count ): string {
		// 日本語の翻訳でも単数と複数を区別するため、単数には文脈を付ける。
		return __( 'Existing bookings will not be cancelled.', 'vk-booking-manager' ) . ' ' . vkbm_get_admin_menu_label_text(
			1 === $count ? _x( 'This service menu is hidden from the booking page and no longer accepts new bookings.', 'single service menu trash notice', 'vk-booking-manager' ) : _n( 'This service menu is hidden from the booking page and no longer accepts new bookings.', 'These service menus are hidden from the booking page and no longer accept new bookings.', $count, 'vk-booking-manager' ),
			/* translators: %s: メニューの呼び方。 */
			1 === $count ? _x( 'This %s is hidden from the booking page and no longer accepts new bookings.', 'single service menu trash notice', 'vk-booking-manager' ) : _n( 'This %s is hidden from the booking page and no longer accepts new bookings.', 'These %s are hidden from the booking page and no longer accept new bookings.', $count, 'vk-booking-manager' ),
			array(),
			$count > 1
		) . ' ' . __( 'Customers will no longer be able to reschedule these bookings.', 'vk-booking-manager' )
			. ' ' . __( 'To undo this, restore them from the Trash.', 'vk-booking-manager' );
	}

	/**
	 * 削除せずアーカイブする代替手段を説明する。
	 *
	 * @return string 説明文。
	 */
	private static function archive_guidance(): string {
		return __( 'To hide it from the booking page, turn on "Mark as archived" on the edit screen instead of deleting it.', 'vk-booking-manager' );
	}

	/**
	 * 一覧に警告・完全削除ブロックを表示する。
	 *
	 * @param array $items 対象メニュー。
	 * @param bool  $is_warning ゴミ箱移動の警告か。
	 */
	protected function render_notice( array $items, bool $is_warning ): void {
		$count   = count( $items );
		$heading = $is_warning
			? vkbm_get_admin_menu_label_text(
				/* translators: %d: メニュー件数。 */
				sprintf( _n( 'Moved %d service menu with active bookings to the Trash.', 'Moved %d service menus with active bookings to the Trash.', $count, 'vk-booking-manager' ), $count ),
				/* translators: 1: メニューの呼び方、2: 件数。 */
				_n( 'Moved %2$d %1$s with active bookings to the Trash.', 'Moved %2$d %1$s with active bookings to the Trash.', $count, 'vk-booking-manager' ),
				array( $count ),
				$count > 1
			)
			: vkbm_get_admin_menu_label_text(
				/* translators: %d: メニュー件数。 */
				sprintf( _n( 'Skipped permanently deleting %d service menu because bookings are still linked to it.', 'Skipped permanently deleting %d service menus because bookings are still linked to them.', $count, 'vk-booking-manager' ), $count ),
				/* translators: 1: メニューの呼び方、2: 件数。 */
				_n( 'Skipped permanently deleting %2$d %1$s because bookings are still linked to it.', 'Skipped permanently deleting %2$d %1$s because bookings are still linked to them.', $count, 'vk-booking-manager' ),
				array( $count ),
				$count > 1
			);
		$body = $is_warning ? self::trash_notice_detail( $count )
			: __( 'You can leave it in the Trash to preserve booking records; it will not appear on the booking page.', 'vk-booking-manager' ) . ' ' . __( 'Delete the linked bookings before trying again.', 'vk-booking-manager' ) . ' ' . __( 'The list also includes bookings that are already in the Trash.', 'vk-booking-manager' );
		printf( '<div class="notice %s vkbm-resource-guard-notice"><p class="vkbm-resource-guard-notice__heading"><span class="dashicons %s" aria-hidden="true"></span> %s</p><p>%s</p><ul class="vkbm-resource-guard-notice__list">', esc_attr( $is_warning ? 'notice-warning' : 'notice-error' ), esc_attr( $is_warning ? 'dashicons-warning' : 'dashicons-dismiss' ), esc_html( $heading ), esc_html( $body ) );
		foreach ( $items as $item ) {
			$label = $item['name'];
			if ( $is_warning ) {
				/* translators: 1: メニュー名、2: 対応中の予約件数。 */
				$label = sprintf( _n( '%1$s (%2$d active booking)', '%1$s (%2$d active bookings)', $item['count'], 'vk-booking-manager' ), $label, $item['count'] );
			}
			printf( '<li><a href="%s">%s</a>', esc_url( self::bookings_url( $item['id'], $is_warning ) ), esc_html( $label ) );
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * 一覧画面だけに確認ダイアログを追加する。
	 *
	 * @param string $hook_suffix 管理画面フック。
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$screen = get_current_screen();
		if ( 'edit.php' !== $hook_suffix || ! $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}
		wp_enqueue_style( Common_Styles::ADMIN_HANDLE );
		wp_enqueue_script( 'vkbm-guard-dialog', VKBM_PLUGIN_DIR_URL . 'assets/js/admin-guard-dialog.js', array(), VKBM_VERSION, true );
		wp_enqueue_script( 'vkbm-linked-post-delete-guard', VKBM_PLUGIN_DIR_URL . 'assets/js/booking-linked-post-delete-guard.js', array( 'vkbm-guard-dialog' ), VKBM_VERSION, true );
		wp_enqueue_script( 'vkbm-service-menu-delete-guard', VKBM_PLUGIN_DIR_URL . 'assets/js/service-menu-delete-guard.js', array( 'vkbm-linked-post-delete-guard' ), VKBM_VERSION, true );
		wp_localize_script(
			'vkbm-service-menu-delete-guard',
			'vkbmServiceMenuDeleteGuard',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => array(
					'warningTitle'       => vkbm_get_admin_menu_label_text(
						__( 'This service menu has active bookings', 'vk-booking-manager' ),
						/* translators: %s: メニューの呼び方。 */
						__( 'This %s has active bookings', 'vk-booking-manager' )
					),
					'warningBodyDetail'  => self::warning_detail(),
					'warningAlternative' => self::archive_guidance(),
					'checkBookingsLink'  => __( 'Check the active bookings', 'vk-booking-manager' ),
					'editLink'           => __( 'Open the edit screen', 'vk-booking-manager' ),
					'proceedTrash'       => __( 'Move to Trash anyway', 'vk-booking-manager' ),
					'cancel'             => __( 'Cancel', 'vk-booking-manager' ),
					'blockTitle'         => vkbm_get_admin_menu_label_text(
						__( 'This service menu cannot be permanently deleted', 'vk-booking-manager' ),
						/* translators: %s: メニューの呼び方。 */
						__( 'This %s cannot be permanently deleted', 'vk-booking-manager' )
					),
					'blockBody'          => $this->get_delete_error()->get_error_message(),
					'blockBodyTrashNote' => __( 'You can leave it in the Trash to preserve booking records; it will not appear on the booking page.', 'vk-booking-manager' ) . ' ' . __( 'Delete the linked bookings before trying again.', 'vk-booking-manager' ) . ' ' . __( 'The list also includes bookings that are already in the Trash.', 'vk-booking-manager' ),
					'checkLinkedLink'    => __( 'Check the linked bookings', 'vk-booking-manager' ),
					'close'              => __( 'Close', 'vk-booking-manager' ),
				),
			)
		);
	}

	/**
	 * 件数に応じた文言と編集リンクを確認結果に追加する。
	 *
	 * @param array $results 確認結果。
	 * @return array 表示用の確認結果。
	 */
	protected function prepare_check_results( array $results ): array {
		$count = count( array_filter( $results, static fn( $item ) => $item['activeCount'] > 0 ) );
		foreach ( $results as &$item ) {
			// textContent に渡す名前は実体参照から元の文字へ戻す。
			$item['name'] = html_entity_decode( $item['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$active       = $item['activeCount'];
			/* translators: 1: メニュー名、2: 対応中の予約件数。 */
			$item['activeBookingsLabel'] = sprintf( _n( '%1$s (%2$d active booking)', '%1$s (%2$d active bookings)', $active, 'vk-booking-manager' ), $item['name'], $active );
			$item['activeCountLabel']    = vkbm_get_admin_menu_label_text(
				/* translators: %d: 対応中の予約件数。 */
				sprintf( _n( 'This service menu currently has %d active booking (pending or confirmed).', 'This service menu currently has %d active bookings (pending or confirmed).', $active, 'vk-booking-manager' ), $active ),
				/* translators: 1: メニューの呼び方、2: 対応中の予約件数。 */
				_n( 'This %1$s currently has %2$d active booking (pending or confirmed).', 'This %1$s currently has %2$d active bookings (pending or confirmed).', $active, 'vk-booking-manager' ),
				array( $active )
			);
			$item['bulkWarningTitle'] = vkbm_get_admin_menu_label_text(
				/* translators: %d: 対応中の予約があるメニュー件数。 */
				sprintf( _n( '%d service menu has active bookings', '%d service menus have active bookings', $count, 'vk-booking-manager' ), $count ),
				/* translators: 1: メニューの呼び方、2: メニュー件数。 */
				_n( '%2$d %1$s has active bookings', '%2$d %1$s have active bookings', $count, 'vk-booking-manager' ),
				array( $count ),
				$count > 1
			);
			$item['editUrl'] = admin_url( 'post.php?post=' . $item['id'] . '&action=edit' );
		}
		return $results;
	}
}
