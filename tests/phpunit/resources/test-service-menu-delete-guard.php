<?php
/**
 * サービスメニュー削除ガードのテスト。
 *
 * @package VKBookingManager
 */

use VKBookingManager\Resources\Service_Menu_Delete_Guard;

/** メニューの判定・削除経路・REST 応答を確認する。 */
class Service_Menu_Delete_Guard_Test extends WP_UnitTestCase {
	/**
	 * 条件を指定した予約を作る。
	 *
	 * @param int    $menu メニュー ID。
	 * @param string $status 予約状態。
	 * @param string $post_status 投稿状態。
	 * @return int 予約 ID。
	 */
	private function create_booking( int $menu, string $status, string $post_status = 'publish' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_booking',
				'post_status' => $post_status,
				'meta_input'  => array(
					'_vkbm_booking_service_id' => $menu,
					'_vkbm_booking_status'     => $status,
				),
			)
		);
	}

	/** 予約状態とゴミ箱による件数の違いを確認する。 */
	public function test_count_active_bookings(): void {
		$cases = array(
			array( 'pending', 'publish', 1 ),
			array( 'confirmed', 'private', 1 ),
			array( 'confirmed', 'trash', 0 ),
			array( 'cancelled', 'publish', 0 ),
			array( 'completed', 'publish', 0 ),
			array( 'no_show', 'publish', 0 ),
		);
		foreach ( $cases as [ $status, $post_status, $expected ] ) {
			$menu = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) );
			$this->create_booking( $menu, $status, $post_status );
			$this->assertSame( $expected, Service_Menu_Delete_Guard::count_active_bookings( $menu ), $status . '/' . $post_status );
			$this->assertTrue( Service_Menu_Delete_Guard::has_linked_bookings( $menu ) );
		}
		$this->assertSame( 0, Service_Menu_Delete_Guard::count_active_bookings( 0 ) );
		$this->assertFalse( Service_Menu_Delete_Guard::has_linked_bookings( 0 ) );
	}

	/** 対応中の予約はゴミ箱移動を止めず、全状態の予約が完全削除を止める。 */
	public function test_handle_pre_delete_post(): void {
		$menu    = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
			)
		);
		$booking = $this->create_booking( $menu, 'confirmed' );
		$this->assertInstanceOf( WP_Post::class, wp_trash_post( $menu ) );
		$this->assertFalse( wp_delete_post( $menu, true ) );
		wp_trash_post( $booking );
		$this->assertFalse( wp_delete_post( $menu, true ) );
		$this->assertNotNull( get_post( $menu ) );
		wp_delete_post( $booking, true );
		$this->assertInstanceOf( WP_Post::class, wp_delete_post( $menu, true ) );
	}

	/** 管理画面の一括削除では、ブロック後も次のメニューを削除できる。 */
	public function test_handle_pre_delete_post_bulk(): void {
		$guard   = new class() extends Service_Menu_Delete_Guard {
			/** @return bool 管理画面として扱う。 */
			protected function is_admin_screen_request(): bool {
				return true; }
		};
		$blocked = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'trash',
			)
		);
		$allowed = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'trash',
			)
		);
		$this->create_booking( $blocked, 'cancelled', 'trash' );
		add_filter( 'pre_delete_post', array( $guard, 'handle_pre_delete_post' ), 1, 3 );
		try {
			$this->assertWPError( wp_delete_post( $blocked, true ) );
			$this->assertInstanceOf( WP_Post::class, wp_delete_post( $allowed, true ) );
			$this->assertNotNull( get_post( $blocked ) );
			$this->assertNull( get_post( $allowed ) );
		} finally {
			remove_filter( 'pre_delete_post', array( $guard, 'handle_pre_delete_post' ), 1 );
		}
	}

	/** 本物の REST ルートで件数・リンク・エラー理由を確認する。 */
	public function test_guard_rest_delete(): void {
		$previous_user     = get_current_user_id();
		$previous_settings = get_option( 'vkbm_provider_settings' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// 呼び方を変更したエラーにも設定が反映される。
		$settings               = (array) $previous_settings;
		$settings['menu_label'] = 'Plan';
		update_option( 'vkbm_provider_settings', $settings );
		try {
			$menu = self::factory()->post->create(
				array(
					'post_type'   => 'vkbm_service_menu',
					'post_status' => 'publish',
				)
			);
			$this->create_booking( $menu, 'pending' );
			$this->create_booking( $menu, 'confirmed', 'trash' );
			$route    = rest_get_route_for_post( $menu );
			$request  = new WP_REST_Request( 'DELETE', $route );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data()['vkbm_delete_guard'];
			$this->assertSame( 1, $data['active_booking_count'] );
			$this->assertSame( Service_Menu_Delete_Guard::bookings_url( $menu, true ), $data['active_bookings_url'] );
			$request->set_param( 'force', true );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( 'vkbm_service_menu_has_bookings', $response->get_data()['code'] );
			$this->assertStringContainsString( 'Plan', $response->get_data()['message'] );
			// 権限のない利用者には予約情報を返さない。
			wp_set_current_user( 0 );
			$this->assertSame( 401, rest_get_server()->dispatch( $request )->get_status() );
		} finally {
			wp_set_current_user( $previous_user );
			if ( false === $previous_settings ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $previous_settings ); }
		}
	}

	/** 絞り込みでゴミ箱を含む全件と対応中だけを切り替える。 */
	public function test_filter_booking_query_by_resource(): void {
		$previous_get    = $_GET;
		$previous_query  = $GLOBALS['wp_the_query'];
		$previous_screen = get_current_screen();
		set_current_screen( 'edit-vkbm_booking' );
		try {
			foreach ( array( false, true ) as $active ) {
				$_GET  = array(
					'vkbm_service_menu_id'     => '123',
					'vkbm_booking_active_only' => $active ? '1' : '',
				);
				$query = new WP_Query();
				$query->set( 'post_type', 'vkbm_booking' );
				$GLOBALS['wp_the_query'] = $query;
				( new Service_Menu_Delete_Guard() )->filter_booking_query_by_resource( $query );
				$this->assertSame( '_vkbm_booking_service_id', $query->get( 'meta_query' )[0]['key'] );
				$this->assertSame( ! $active, in_array( 'trash', $query->get( 'post_status' ), true ) );
				$this->assertSame( 'readable', $query->get( 'perm' ) );
			}
		} finally {
			$_GET                      = $previous_get;
			$GLOBALS['wp_the_query']   = $previous_query;
			$GLOBALS['current_screen'] = $previous_screen;
		}
	}
	/** 通知と確認ダイアログの文言・呼び方・リンクを確認する。 */
	public function test_render_admin_notices(): void {
		$previous_user     = get_current_user_id();
		$previous_screen   = get_current_screen();
		$previous_settings = get_option( 'vkbm_provider_settings' );
		$user              = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		set_current_screen( 'edit-vkbm_service_menu' );
		$guard = new class() extends Service_Menu_Delete_Guard {
			/**
			 * 確認結果をテストへ公開する。
			 *
			 * @param array $results 確認結果。
			 * @return array 表示用の情報。
			 */
			public function check_results( array $results ): array {
				return $this->prepare_check_results( $results );
			}
		};
		try {
			foreach ( array( '', 'Plan' ) as $label ) {
				$settings                      = (array) $previous_settings;
				$settings['menu_label']        = $label;
				$settings['menu_label_plural'] = $label;
				update_option( 'vkbm_provider_settings', $settings );
				$menu = self::factory()->post->create(
					array(
						'post_type'   => 'vkbm_service_menu',
						'post_title'  => "<Test menu> & O'Reilly",
						'post_status' => 'publish',
					)
				);
				$this->create_booking( $menu, 'pending' );
				$guard->handle_pre_trash_post( null, get_post( $menu ) );
				$guard->flush_notices();
				ob_start();
				$guard->render_admin_notices();
				$html = ob_get_clean();
				$this->assertStringContainsString( 'notice-warning', $html );
				$this->assertStringNotContainsString( 'action=edit', $html );
				$this->assertStringContainsString( 'restore them from the Trash', $html );
				$this->assertStringContainsString( 'dashicons-warning', $html );
				$this->assertStringContainsString( 'vkbm_service_menu_id=' . $menu, $html );
				$this->assertStringContainsString( 'vkbm_booking_active_only=1', $html );
				$this->assertStringNotContainsString( '<Test menu>', $html );
				if ( '' !== $label ) {
					$this->assertStringContainsString( $label, $html );
				}
				$decoded = $guard->check_results(
					array(
						array(
							'id'          => $menu,
							'activeCount' => 1,
							'name'        => 'Cut &#038; O&#039;Reilly',
						),
					)
				);
				$this->assertSame( "Cut & O'Reilly", $decoded[0]['name'] );
				$this->assertStringContainsString( "Cut & O'Reilly", $decoded[0]['activeBookingsLabel'] );
				$results = $guard->check_results(
					array(
						array(
							'id'          => $menu,
							'activeCount' => 1,
							'name'        => 'Test menu',
						),
					)
				);
				$this->assertStringContainsString( (string) $menu, $results[0]['editUrl'] );
				$this->assertNotEmpty( $results[0]['activeCountLabel'] );
				$this->assertNotEmpty( $results[0]['bulkWarningTitle'] );
			}
		} finally {
			delete_transient( 'vkbm_service_menu_guard_notice_' . $user );
			wp_set_current_user( $previous_user );
			$GLOBALS['current_screen'] = $previous_screen;
			if ( false === $previous_settings ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $previous_settings ); }
		}
	}

	/** ゴミ箱のメニューで、お客様の空き枠取得とキャンセルの実際の判定を確認する。 */
	public function test_trashed_menu_customer_operations(): void {
		$previous_user     = get_current_user_id();
		$previous_settings = get_option( 'vkbm_provider_settings' );
		$menu              = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'trash',
			)
		);
		$booking           = $this->create_booking( $menu, 'confirmed' );
		update_post_meta( $booking, '_vkbm_booking_service_start', wp_date( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ) );
		$settings                                 = (array) $previous_settings;
		$settings['provider_booking_cancel_mode'] = 'hours';
		$settings['provider_booking_cancel_deadline_hours'] = 24;
		update_option( 'vkbm_provider_settings', $settings );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			// お客様向けの空き状況はゴミ箱のメニューを受け付けない。
			$result = ( new \VKBookingManager\Availability\Availability_Service() )->get_daily_slots(
				array(
					'menu_id' => $menu,
					'date'    => wp_date( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ),
				)
			);
			$this->assertWPError( $result );
			$this->assertSame( 'menu_not_public', $result->get_error_code() );
			// キャンセルはメニュー公開状態を条件にせず、期限内なら実行できる。
			$cancellation = new \VKBookingManager\Bookings\Booking_Customer_Cancellation();
			$this->assertSame( $cancellation::STATE_CAN_CANCEL, $cancellation->get_state( $booking ) );
			$this->assertTrue( $cancellation->cancel( $booking ) );
			$this->assertSame( 'cancelled', get_post_meta( $booking, '_vkbm_booking_status', true ) );
		} finally {
			wp_set_current_user( $previous_user );
			if ( false === $previous_settings ) {
				delete_option( 'vkbm_provider_settings' );
			} else {
				update_option( 'vkbm_provider_settings', $previous_settings ); }
		}
	}
}
