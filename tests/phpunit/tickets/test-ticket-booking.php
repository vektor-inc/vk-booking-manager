<?php
/**
 * 予約時のチケット消費の検証。
 *
 * @package VKBookingManager
 */
use VKBookingManager\Tickets\Ticket_Booking;
use VKBookingManager\Tickets\Ticket_Grants;
use VKBookingManager\Tickets\Ticket_Store;
use VKBookingManager\Tickets\Ticket_Types;
use VKBookingManager\Tickets\Ticket_Status_Controller;

/** @group tickets */
class Ticket_Booking_Test extends WP_UnitTestCase {
	private $member;
	private $menu;
	private $type;
	private $day;

	/** @title 会員なしの予約投稿は権限でなく会員の理由を残し、cron は閲覧者へ通知しない */
	public function test_fix9_member_cron(): void {
		global $wpdb;
		$admin = get_current_user_id();
		foreach ( array( false, true ) as $logged_cron ) {
			$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $admin ) );
			foreach ( array( 'service_id' => $this->menu, 'service_start' => $this->day . ' 10:00:00', 'status' => 'pending', 'guests' => 1 ) as $key => $value ) {
				update_post_meta( $id, '_vkbm_booking_' . $key, $value );
			}
			$past = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_date' => $past, 'post_date_gmt' => $past ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			wp_set_current_user( $logged_cron ? $this->member : 0 );
			if ( $logged_cron ) { add_filter( 'wp_doing_cron', '__return_true' ); }
			try { check_and_publish_future_post( $id ); } finally { remove_filter( 'wp_doing_cron', '__return_true' ); wp_set_current_user( $admin ); }
			$this->assertSame( array( 'code' => 'ticket_member_required', 'from_future' => true ), get_post_meta( $id, '_vkbm_ticket_publication_rejection', true ) );
			$this->assertFalse( get_transient( 'vkbm_ticket_edit_error_' . $this->member ) );
		}
	}

	/** @title 拒否時は既存理由だけ更新し、固定コードなしでは前の理由を保つ */
	public function test_fix9_rejection_retention(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
		update_post_meta( $id, $guard::META_REJECTION, array( 'code' => 'ticket_empty', 'from_future' => true ) );
		$guard::rejection_message( $id, '', 'staff_required' );
		$this->assertSame( array( 'code' => 'staff_required', 'from_future' => true ), get_post_meta( $id, $guard::META_REJECTION, true ) );
		$guard::queue_rejection( $id, 'Current', '' );
		$this->assertSame( 'staff_required', get_post_meta( $id, $guard::META_REJECTION, true )['code'] );
		set_current_screen( 'edit-vkbm_booking' );
		ob_start(); $guard->notice(); $html = ob_get_clean();
		$this->assertSame( 1, substr_count( $html, '<strong>' ) );
		$this->assertStringContainsString( 'action=edit', $html );
		( new \ReflectionProperty( $guard, 'rejected' ) )->setValue( null, array() );
		ob_start(); $guard->notice(); $html = ob_get_clean();
		$this->assertStringContainsString( 'No staff is assigned.', $html );
		set_current_screen( 'front' );
	}

	/**
	 * @title 自動保存では拒否理由を消さない
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fix9_autosave(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => get_current_user_id() ) );
		update_post_meta( $id, $guard::META_REJECTION, array( 'code' => 'ticket_empty' ) );
		define( 'DOING_AUTOSAVE', true );
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Autosaved' ) );
		$this->assertNotEmpty( get_post_meta( $id, $guard::META_REJECTION, true ) );
	}

	/** @title 保存済み通知は日本語全文・状態・画面・権限に合わせて案内する */
	public function test_fix9_japanese_messages(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$screen = get_current_screen();
		$post = $GLOBALS['post'] ?? null;
		$admin = get_current_user_id();
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
		switch_to_locale( 'ja' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
		$rows = array(
			'ticket_no_ticket' => array( 'このメニューに使えるチケットがありません。', '会員のチケットを確認してから、', '' ),
			'ticket_empty' => array( 'この予約日に使える回数が残っていません。', '会員のチケットを確認してから、', '' ),
			'ticket_expired' => array( '予約日がチケットの有効期限を過ぎています。', '会員のチケットを確認してから、', '' ),
			'ticket_not_started' => array( '予約日はチケットの開始日より前です。', '会員のチケットを確認してから、', '' ),
			'ticket_member_required' => array( '会員が未選択または無効です。', '', '有効な会員を選び、' ),
			'staff_required' => array( '担当が割り当てられていません。', '', '担当を選び、' ),
			'staff_conflict' => array( '選んだ担当者は予約できません。', '', '担当または時間を変更し、' ),
			'ticket_guests' => array( 'チケットを使う予約は1件1名でお申し込みください。', '', '人数を減らし、' ),
			'guests_exceeded' => array( '予約人数が予約可能な上限を超えています。', '', '人数を減らし、' ),
			'booking_busy' => array( '別の予約を処理中です。', '', '' ),
			'ticket_storage' => array( 'チケットを保存できませんでした。', '', '' ),
			'ticket_login_required' => array( 'このメニューはチケットをお持ちの会員でログインしてご予約ください。', '', null ),
			'ticket_future' => array( 'チケットを使う予約は、公開日時を先の日付にできません。', '', null, array( 'edit-vkbm_booking' => 'この予約を開いて公開日時を現在か過去に直し、「公開」を押してください。', 'vkbm_booking' => '「公開」欄の日時の「編集」から現在か過去の日時に直し、「公開」を押してください。' ) ),
			'ticket_edit_locked' => array( 'チケットを使った予約は、メニュー・人数・予約者を変えられません。 変えたい場合は、この予約をキャンセルしてから、新しい予約を追加してください。', '', null ),
		);
		try {
			// 固定コード全件を、状態・画面・操作できる利用者ごとに照合する。
			global $wpdb;
			$states = array(
				'draft' => '公開日時に公開できなかったため、下書きになっています。',
				'pending' => '公開できませんでした。 承認待ちのままです。',
				'future' => '公開できませんでした。 予約投稿のままです。',
				'publish' => '保存していません。 公開済みの予約は変更前のままです。',
			);
			foreach ( $states as $status => $result ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) );
				clean_post_cache( $id );
				foreach ( array( 'edit-vkbm_booking', 'vkbm_booking' ) as $target ) {
					set_current_screen( $target );
					$GLOBALS['post'] = get_post( $id );
					foreach ( $rows as $code => $row ) {
						update_post_meta( $id, $guard::META_REJECTION, array( 'code' => $code, 'from_future' => true ) );
						$action = isset( $row[3] ) ? $row[3][ $target ] : ( null === $row[2] ? '' : $row[1] . ( 'edit-vkbm_booking' === $target ? 'この予約を開いて' : '' ) . $row[2] . '「公開」を押してください。' );
						if ( 'publish' === $status && '' !== $action ) {
							$action = 'edit-vkbm_booking' === $target ? 'この予約を開いて内容を確認し、「更新」を押してください。' : '内容を確認して「更新」を押してください。';
						}
						$actual = ( new \ReflectionMethod( $guard, 'publication_rejections' ) )->invoke( $guard )[ $id ];
						$this->assertSame( trim( $result . ' ' . $row[0] . ' ' . $action ), $actual, $status . '/' . $target . '/' . $code );
					}
					wp_set_current_user( $this->member );
					$this->assertStringEndsWith( '会員が未選択または無効です。 予約者を変更できる管理者に依頼してください。', $guard::rejection_message( $id, '', 'ticket_member_required', true ) );
					wp_set_current_user( $admin );
				}
			}
		} finally {
			wp_set_current_user( $admin ); set_current_screen( $screen ); $GLOBALS['post'] = $post;
			restore_previous_locale(); unload_textdomain( 'vk-booking-manager', true );
		}
	}

	/** @title フォーム通知の前後いずれの登録順でも保存済み理由を二重に出さない */
	public function test_fix9_form_notice_deduplication(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$admin = ( new \ReflectionClass( \VKBookingManager\Bookings\Booking_Admin::class ) )->newInstanceWithoutConstructor();
		$screen = get_current_screen();
		$query = $_GET;
		try {
			foreach ( array( true, false ) as $form_first ) {
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
				update_post_meta( $id, $guard::META_REJECTION, array( 'code' => 'ticket_empty', 'from_future' => true ) );
				set_current_screen( 'edit-vkbm_booking' );
				$_GET['vkbm_booking_staff_conflict'] = $id;
				set_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id, array( 'message' => 'Current form reason', 'type' => 'error' ) );
				ob_start();
				if ( $form_first ) { $admin->render_staff_conflict_notice(); $guard->notice(); } else { $guard->notice(); $admin->render_staff_conflict_notice(); }
				$html = ob_get_clean();
				$this->assertSame( 1, substr_count( $html, 'Current form reason' ) );
				$this->assertStringNotContainsString( 'No ticket uses remain', $html );
				// 次のリクエストでは、古いクエリ文字列があっても理由を再表示する。
				( new \ReflectionProperty( $guard, 'rejected' ) )->setValue( null, array() );
				ob_start(); $guard->notice(); $html = ob_get_clean();
				$this->assertStringContainsString( 'No ticket uses remain', $html );
				delete_post_meta( $id, $guard::META_REJECTION );
			}
		} finally { $_GET = $query; set_current_screen( $screen ); }
	}

	/** @title 消費済みの未公開予約も公開前に検証し、拒否後の状態と消費記録を保つ */
	public function test_fix8_used_publication(): void {
		global $wpdb;
		$original = $_POST;
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$this->grant( 200 );
		try {
			foreach ( array( 'draft', 'pending', 'future' ) as $old ) {
				foreach ( array( 'form', 'quick', 'bulk', 'direct' ) as $route ) {
					foreach ( array( 'ok', 'conflict', 'unassigned', 'menu', 'date', 'guests', 'reactivate', 'cancelled', 'no_show', 'future' ) as $reason ) {
						if ( 'form' !== $route && ! in_array( $reason, 'quick' === $route ? array( 'ok', 'cancelled', 'no_show', 'future', 'reactivate', 'unassigned' ) : array( 'ok', 'cancelled', 'no_show', 'future' ), true ) ) {
							continue; }
						$_POST  = array();
						$staff  = self::factory()->post->create(
							array(
								'post_type'   => 'vkbm_resource',
								'post_status' => 'publish',
							)
						);
						$id     = self::factory()->post->create(
							array(
								'post_type'   => 'vkbm_booking',
								'post_status' => 'draft',
								'post_author' => $this->member,
							)
						);
						$values = array(
							'resource_id'   => 'quick' === $route && 'unassigned' === $reason ? 0 : $staff,
							'service_id'    => $this->menu,
							'service_start' => $this->day . ' 10:00:00',
							'service_end'   => $this->day . ' 11:00:00',
							'total_end'     => $this->day . ' 11:00:00',
							'status'        => in_array( $reason, array( 'reactivate', 'cancelled' ), true ) ? 'cancelled' : ( 'no_show' === $reason ? 'no_show' : 'pending' ),
							'guests'        => 1,
						);
						foreach ( $values as $key => $value ) {
							update_post_meta( $id, '_vkbm_booking_' . $key, $value ); }
						// 実際に一度消費してから、未公開に戻した予約を再現する。
						Ticket_Booking::save(
							$this->member,
							$this->menu,
							$this->day,
							1,
							wp_generate_uuid4(),
							static function () use ( $id ) {
								return $id;
							},
							$id
						);
						$wpdb->update( $wpdb->posts, array( 'post_status' => $old ), array( 'ID' => $id ) );
						clean_post_cache( $id );
						$balance = Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'];
						if ( 'conflict' === $reason ) {
							$other = self::factory()->post->create(
								array(
									'post_type'   => 'vkbm_booking',
									'post_status' => 'publish',
								)
							);
							foreach ( $values as $key => $value ) {
								update_post_meta( $other, '_vkbm_booking_' . $key, $value ); }
						}
						update_post_meta( $id, '_vkbm_ticket_publication_rejection', array( 'code' => 'ticket_empty', 'from_future' => true ) );
						if ( 'form' === $route ) {
							$_POST = array(
								'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
								'vkbm_booking'             => array(
									'service_id'           => $this->menu,
									'allow_service_change' => 1,
									'service_id_select'    => 'menu' === $reason ? self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) ) : $this->menu,
									'date'                 => 'date' === $reason ? '2099-02-02' : $this->day,
									'start_time'           => '10:00',
									'end_time'             => '11:00',
									'expected_status'      => $values['status'],
									'status'               => 'reactivate' === $reason ? 'confirmed' : $values['status'],
									'guests'               => 'guests' === $reason ? 2 : 1,
									'author_id'            => $this->member,
									'resource_id'          => 'unassigned' === $reason ? 0 : $staff,
								),
							);
						}
						if ( 'quick' === $route ) {
							$_POST = array(
								'_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ),
								'vkbm_booking' => array( 'expected_status' => $values['status'], 'status' => in_array( $reason, array( 'reactivate', 'unassigned' ), true ) ? 'confirmed' : $values['status'] ),
							);
						}
						if ( 'bulk' === $route && 'future' !== $reason ) {
							bulk_edit_posts(
								array(
									'post_type' => 'vkbm_booking',
									'post'      => array( $id ),
									'_status'   => 'publish',
								)
							);
						} elseif ( 'direct' === $route && 'future' !== $reason ) {
							wp_publish_post( $id ); } else {
							wp_update_post(
								array(
									'ID'            => $id,
									'edit_date'     => true,
									'post_status'   => 'future' === $reason ? 'future' : 'publish',
									'post_date'     => 'future' === $reason ? '2099-01-01 00:00:00' : current_time( 'mysql' ),
									'post_date_gmt' => 'future' === $reason ? '2099-01-01 00:00:00' : current_time( 'mysql', true ),
								)
							);
							}
							$ok = in_array( $reason, array( 'ok', 'cancelled', 'no_show', 'reactivate' ), true );
						$this->assertSame( $this->member, (int) get_post_field( 'post_author', $id ) );
							$this->assertSame( $ok ? 'publish' : ( 'future' === $old ? 'draft' : $old ), get_post_status( $id ), "$old/$route/$reason" );
							foreach ( $values as $key => $value ) {
								$this->assertEquals( 'reactivate' === $reason && 'status' === $key ? 'confirmed' : $value, get_post_meta( $id, '_vkbm_booking_' . $key, true ), "$old/$route/$reason/$key" ); }
							$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d AND kind = 'consume'", $id ) ) );
							$this->assertSame( $balance, Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'] );
							if ( ! $ok ) {
								$stored = get_post_meta( $id, '_vkbm_ticket_publication_rejection', true );
								$this->assertNotSame( 'ticket_empty', $stored['code'] ?? '', "$old/$route/$reason" );
								$this->assertTrue( $stored['from_future'] ?? false );
								$notice  = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
								$message = $notice['notices'][0]['message'] ?? ( get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() )[ $id ] ?? '' );
								$this->assertStringContainsString( 'pending' === $old ? 'The reservation remains pending review.' : ( 'future' === $old ? 'The reservation is now a draft.' : 'The reservation remains a draft.' ), $message );
							}
					}
				}
			}
		} finally {
			$_POST = $original; }
	}

	/** @title 定期処理の拒否理由は別の管理者の一覧と編集画面に残り、保存成功・公開・ゴミ箱で消える */
	public function test_fix8_cron_notice(): void {
		global $wpdb;
		$admin    = get_current_user_id();
		$screen   = get_current_screen();
		$old_post = $GLOBALS['post'] ?? null;
		$guard    = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$other    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( apply_filters( 'wxr_export_skip_postmeta', false, '_vkbm_ticket_publication_rejection', (object) array() ) );
		try {
			foreach ( array( 'save', 'trash', 'publish' ) as $clear ) {
				$id = self::factory()->post->create(
					array(
						'post_type'   => 'vkbm_booking',
						'post_status' => 'draft',
						'post_author' => $this->member,
					)
				);
				foreach ( array(
					'service_id'    => $this->menu,
					'service_start' => $this->day . ' 10:00:00',
					'service_end'   => $this->day . ' 11:00:00',
					'status'        => 'pending',
					'guests'        => 1,
				) as $key => $value ) {
					update_post_meta( $id, '_vkbm_booking_' . $key, $value ); }
				$past = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_status'   => 'future',
						'post_date'     => $past,
						'post_date_gmt' => $past,
					),
					array( 'ID' => $id )
				);
				clean_post_cache( $id );
				wp_set_current_user( 0 );
				check_and_publish_future_post( $id );
				$this->assertSame( 'draft', get_post_status( $id ) );
				$this->assertSame(
					array(
						'code'        => 'ticket_no_ticket',
						'from_future' => true,
					),
					get_post_meta( $id, '_vkbm_ticket_publication_rejection', true )
				);
				wp_set_current_user( $other );
				( new \ReflectionProperty( $guard, 'rejected' ) )->setValue( null, array() );
				foreach ( array( 'edit-vkbm_booking', 'vkbm_booking' ) as $target ) {
					set_current_screen( $target );
					$GLOBALS['post'] = get_post( $id );
					ob_start();
					$guard->notice();
					$html = ob_get_clean();
					$this->assertStringContainsString( 'The reservation is a draft because it could not be published at the scheduled time.', $html );
					$this->assertStringContainsString( 'You do not have a ticket for this menu.', $html );
					$this->assertNotEmpty( get_post_meta( $id, '_vkbm_ticket_publication_rejection', true ) );
				}
				wp_set_current_user( $this->member );
				ob_start();
				$guard->notice();
				$this->assertSame( '', ob_get_clean() );
				wp_set_current_user( $admin );
				if ( 'trash' === $clear ) {
					wp_trash_post( $id ); } elseif ( 'publish' === $clear ) {
					$this->grant( 10 );
					wp_publish_post( $id );
					} else {
						$guard::save(
							$id,
							$this->member,
							$this->menu,
							$this->day,
							1,
							'pending',
							static function () use ( $id ) {
								return $id;
							}
						);
					}
					$this->assertSame( '', get_post_meta( $id, '_vkbm_ticket_publication_rejection', true ) );
			}
		} finally {
			wp_set_current_user( $admin );
			set_current_screen( $screen );
			$GLOBALS['post'] = $old_post; }
	}

	/** @title 定期処理の通知は権限・5件上限・継続表示・操作時の置換を守る */
	public function test_fix8_cron_notice_limit(): void {
		$admin = get_current_user_id();
		$screen = get_current_screen();
		$old_post = $GLOBALS['post'] ?? null;
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$ids = array();
		try {
			for ( $i = 0; $i < 7; ++$i ) {
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_title' => '<予約>' . $i ) );
				wp_set_current_user( 0 );
				$guard::queue_rejection( $id, 'Not stored', 'ticket_empty' );
				$ids[] = $id;
				wp_set_current_user( $admin );
			}
			set_current_screen( 'edit-vkbm_booking' );
			foreach ( array( 1, 2 ) as $visit ) {
				ob_start(); $guard->notice(); $html = ob_get_clean();
				$this->assertSame( 5, substr_count( $html, '<strong>' ) );
				$this->assertStringContainsString( 'And 2 more.', $html );
				$this->assertStringNotContainsString( '<予約>', $html );
			}
			// 個別の編集権限を落とすと、その予約だけ通知しない。
			$deny = static function ( $caps, $cap, $user, $args ) use ( $ids ) { return (int) ( $args[0] ?? 0 ) === (int) $ids[0] ? array( 'do_not_allow' ) : $caps; };
			add_filter( 'map_meta_cap', $deny, PHP_INT_MAX, 4 );
			try { ob_start(); $guard->notice(); $html = ob_get_clean(); $this->assertStringContainsString( 'And 1 more.', $html ); } finally { remove_filter( 'map_meta_cap', $deny, PHP_INT_MAX ); }
			$guard::queue_rejection( $ids[0], $guard::rejection_message( $ids[0], 'Current reason', 'ticket_empty' ), 'ticket_empty' );
			ob_start(); $guard->notice(); $html = ob_get_clean();
			$this->assertSame( 1, substr_count( $html, 'Current reason' ) );
			$this->assertSame( 'ticket_empty', get_post_meta( $ids[0], '_vkbm_ticket_publication_rejection', true )['code'] );
			wp_update_post( array( 'ID' => $ids[1], 'post_title' => 'Saved title' ) );
			$this->assertSame( '', get_post_meta( $ids[1], '_vkbm_ticket_publication_rejection', true ) );
			wp_set_current_user( 0 );
			$guard::queue_rejection( $ids[1], 'Not stored', 'ticket_member_required' );
			wp_set_current_user( $admin );
			set_current_screen( 'vkbm_booking' );
			$GLOBALS['post'] = get_post( $ids[1] );
			ob_start(); $guard->notice(); $html = ob_get_clean();
			$this->assertStringContainsString( 'No active member is selected.', $html );
		} finally { wp_set_current_user( $admin ); set_current_screen( $screen ); $GLOBALS['post'] = $old_post; }
	}

	/** 定期処理と直接公開の入口。 @return array 入口。 */
	public static function due_publication_rows(): array {
		return array( array( 'direct' ), array( 'cron' ) );
	}

	/**
	 * @title 公開日時を過ぎた予約投稿の拒否は下書きにして消費しない
	 * @dataProvider due_publication_rows
	 * @param string $route 公開入口。
	 */
	public function test_capture_publication_due_future( string $route ): void {
		global $wpdb;
		// 機能導入前の予約投稿を、既に公開時刻を過ぎた状態で用意する。
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $this->member ) );
		foreach ( array( 'service_id' => $this->menu, 'service_start' => $this->day . ' 10:00:00', 'service_end' => $this->day . ' 11:00:00', 'status' => 'pending', 'guests' => 1 ) as $key => $value ) {
			update_post_meta( $id, '_vkbm_booking_' . $key, $value );
		}
		$past = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_date' => get_date_from_gmt( $past ), 'post_date_gmt' => $past ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		// 本体の公開処理を実行し、未消費の公開状態が残らないことを確認する。
		if ( 'cron' === $route ) {
			check_and_publish_future_post( $id );
		} else {
			wp_publish_post( $id );
		}
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertEmpty( get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d AND kind = 'consume'", $id ) ) );
		$this->assertStringContainsString( 'The reservation is now a draft.', get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() )[ $id ] );
		// 日本語でも状態が変わったことを案内し、次の拒否では「まま」に戻す。
		switch_to_locale( 'ja' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
		try {
			$this->assertStringContainsString( '下書きになっています。', \VKBookingManager\Tickets\Ticket_Staff_Booking::rejection_message( $id, '理由', 'ticket_empty' ) );
		} finally {
			restore_previous_locale();
		}
		wp_publish_post( $id );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertStringContainsString( __( 'The reservation remains a draft.', 'vk-booking-manager' ), get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() )[ $id ] );
	}

	/** @title 理由の原文を変えても固定コードから次の操作を選ぶ */
	public function test_fix7_reason_code(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
		$this->assertSame( 'Reservation details were not saved. The title has been saved. The reservation remains a draft. Changed reason. Change the staff or time.', \VKBookingManager\Tickets\Ticket_Staff_Booking::rejection_message( $id, 'Changed reason.', 'staff_conflict' ) );
	}

	/** @title 新規とメニュー変更の通知は同じ固定コードで日本語の全文を組み立てる */
	public function test_fix7_form_notice_entry(): void {
		$original = $_POST;
		switch_to_locale( 'ja' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
		try {
			foreach ( array( 0, self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) ), $this->menu ) as $stored ) {
				foreach ( array( 'unassigned', 'conflict', 'guests' ) as $reason ) {
					$_POST = array();
					$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $this->member ) );
					update_post_meta( $id, '_vkbm_booking_service_id', $stored );
					$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
					if ( 'conflict' === $reason ) {
						$other = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
						foreach ( array( 'resource_id' => $staff, 'service_id' => $this->menu, 'service_start' => $this->day . ' 10:00:00', 'service_end' => $this->day . ' 11:00:00', 'total_end' => $this->day . ' 11:00:00', 'status' => 'confirmed' ) as $key => $value ) { update_post_meta( $other, '_vkbm_booking_' . $key, $value ); }
					}
					$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'service_id' => $stored, 'allow_service_change' => 1, 'service_id_select' => $this->menu, 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'pending', 'guests' => 'guests' === $reason ? 99 : 1, 'author_id' => $this->member, 'resource_id' => 'unassigned' === $reason ? 0 : $staff ) );
					wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
					$reasons = array( 'unassigned' => '担当が割り当てられていません。 担当を1人以上選択してください。', 'conflict' => '選んだ担当者は予約できません。 担当または時間を変更してください。', 'guests' => sprintf( '%s1人あたりの人数が上限（1名）を超えています。 人数を減らして保存し直してください。', vkbm_get_base_resource_label_singular() ) );
					$notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
					$this->assertSame( '予約詳細の欄は保存していません。 タイトルは保存されています。 下書きのままです。 ' . $reasons[ $reason ] . ' 予約詳細の欄には、入力した値を表示しています。', $notice['notices'][0]['message'] );
				}
			}
			$_POST = array();
			wp_trash_post( $id );
			update_post_meta( $id, Ticket_Booking::META_USED, 1 );
			$this->assertFalse( wp_untrash_post( $id ) );
			$this->assertSame( '復元していません。 この予約はゴミ箱のままです。 チケットを使った予約は、メニュー・人数・予約者を変えられません。 変えたい場合は、この予約をキャンセルしてから、新しい予約を追加してください。 必要な場合は、新しい予約を追加してください。', get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() )[ $id ] );
		} finally { $_POST = $original; restore_previous_locale(); }
	}

	/** @title 公開前のメニュー変更は全検証が通るまで元の状態と残数を保つ */
	public function test_fix7_publication_matrix(): void {
		global $wpdb;
		$original = $_POST;
		$plain = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
		$second = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
		$rules = get_post_meta( $this->type, Ticket_Types::META_KEY, true );
		$rules['menu_ids'][] = $second;
		update_post_meta( $this->type, Ticket_Types::META_KEY, $rules );
		$grant = $this->grant( 200 );
		try {
			foreach ( array( array( $this->menu, $plain ), array( $plain, $this->menu ), array( $this->menu, $second ) ) as list( $stored, $menu ) ) {
				foreach ( array( 'draft', 'pending' ) as $old ) {
					foreach ( array( 'publish', 'future' ) as $next ) {
						foreach ( array( 'ok', 'unassigned', 'guests', 'conflict', 'empty', 'lock', 'storage' ) as $reason ) {
							$_POST = array();
							$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
							$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => $old, 'post_author' => $this->member ) );
							update_post_meta( $id, '_vkbm_booking_service_id', $stored );
							$other = 0;
							if ( 'conflict' === $reason ) {
								$other = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
								foreach ( array( 'resource_id' => $staff, 'service_id' => $menu, 'service_start' => $this->day . ' 10:00:00', 'service_end' => $this->day . ' 11:00:00', 'total_end' => $this->day . ' 11:00:00', 'status' => 'confirmed', 'guests' => 1 ) as $key => $value ) { update_post_meta( $other, '_vkbm_booking_' . $key, $value ); }
							}
							$required = (bool) Ticket_Types::required_types( $menu );
							$member = 'empty' === $reason ? self::factory()->user->create( array( 'role' => 'subscriber' ) ) : $this->member;
							$before = Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'];
							$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'service_id' => $stored, 'allow_service_change' => 1, 'service_id_select' => $menu, 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'pending', 'guests' => 'guests' === $reason ? 99 : 1, 'author_id' => $member, 'resource_id' => 'unassigned' === $reason ? 0 : $staff ) );
							$lock = '_transient_vkbm_booking_mutex_user_' . $member;
							if ( 'lock' === $reason ) { add_option( $lock, 'held|' . time(), '', false ); }
							$failure = static function ( $sql ) { return str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'vkbm_ticket_movements' ) ? 'INVALID TICKET SQL' : $sql; };
							if ( 'storage' === $reason ) { add_filter( 'query', $failure, 99 ); $wpdb->suppress_errors( true ); }
							try {
								wp_update_post( array( 'ID' => $id, 'post_status' => $next, 'post_date' => 'future' === $next ? '2099-01-01 00:00:00' : current_time( 'mysql' ), 'post_date_gmt' => 'future' === $next ? '2099-01-01 00:00:00' : current_time( 'mysql', true ), 'edit_date' => true ) );
							} finally { remove_filter( 'query', $failure, 99 ); $wpdb->suppress_errors( false ); delete_option( $lock ); }
							$denied = in_array( $reason, array( 'guests', 'unassigned', 'conflict' ), true ) || ( $required && ( 'future' === $next || 'ok' !== $reason ) );
							$label = "$stored/$menu/$old/$next/$reason";
							$this->assertSame( $denied ? $old : $next, get_post_status( $id ), $label );
							$this->assertSame( $denied ? $stored : $menu, (int) get_post_meta( $id, '_vkbm_booking_service_id', true ), $label );
							$this->assertSame( $before - ( ! $denied && $required ? 1 : 0 ), Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'], $label );
							if ( $other ) { wp_delete_post( $other, true ); }
						}
					}
				}
			}
		} finally { $_POST = $original; }
	}

	/** @title 管理画面の復元だけは拒否後も本体の処理を続け件数と編集リンクを補正する */
	public function test_fix7_restore_core_redirect(): void {
		global $pagenow;
		$original = $_REQUEST;
		$old_page = $pagenow;
		$screen = get_current_screen();
		set_current_screen( 'edit-vkbm_booking' );
		$pagenow = 'edit.php';
		try {
			foreach ( array( 'post', 'ids' ) as $key ) {
				$ids = array();
				foreach ( array( true, false, true ) as $used ) {
					$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
					wp_trash_post( $id );
					if ( $used ) { update_post_meta( $id, Ticket_Booking::META_USED, 1 ); }
					$ids[] = $id;
				}
				$_REQUEST = array( 'action' => 'untrash', $key => $ids );
				foreach ( $ids as $id ) { $this->assertNotFalse( wp_untrash_post( $id ) ); }
				$this->assertSame( array( 'trash', 'draft', 'trash' ), array_map( 'get_post_status', $ids ) );
				$url = apply_filters( 'wp_redirect', admin_url( 'edit.php?untrashed=3&ids=' . implode( ',', $ids ) ), 302 );
				parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$this->assertSame( '1', $query['untrashed'] );
				$this->assertSame( (string) $ids[1], $query['ids'] );
				$this->assertSame( $url, apply_filters( 'wp_redirect', $url, 302 ) );
			}
			$_REQUEST = array( 'action' => 'untrash', 'filter_action' => 'Filter' );
			$this->assertFalse( wp_untrash_post( $ids[0] ) );
			$_REQUEST = array( 'action' => 'untrash', 'delete_all' => 'Empty Trash' );
			$this->assertFalse( wp_untrash_post( $ids[0] ) );
			$_REQUEST = array( 'action' => 'untrash' );
			$this->assertTrue( wp_untrash_post( $ids[0] ) );
			$url = apply_filters( 'wp_redirect', admin_url( 'edit.php?untrashed=1&ids=' . $ids[0] ), 302 );
			$this->assertStringNotContainsString( 'untrashed=', $url );
			$this->assertStringNotContainsString( 'ids=', $url );
		} finally { $_REQUEST = $original; $pagenow = $old_page; set_current_screen( $screen ); }
	}

	/** @title 変更後のメニューと消費記録で予約投稿の可否が一致する */
	public function test_fix6_future_menu_changes(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$plain = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) );
		$original = $_POST;
		try {
			foreach ( array( array( 'draft', false ), array( 'publish', false ), array( 'draft', true ) ) as list( $old, $used ) ) {
				$_POST = array();
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => $old, 'post_author' => $this->member ) );
				update_post_meta( $id, '_vkbm_booking_service_id', $used ? $plain : $this->menu );
				if ( $used ) { update_post_meta( $id, Ticket_Booking::META_USED, '1' ); }
				$_POST = array( 'vkbm_booking' => array( 'service_id' => $plain ) );
				$data = $guard->protect_author( array( 'post_type' => 'vkbm_booking', 'post_status' => 'future', 'post_author' => $this->member ), array( 'ID' => $id ) );
				$this->assertSame( 'publish' === $old ? 'publish' : 'draft', $data['post_status'] );
				$method = new ReflectionMethod( $guard, 'final_status' );
				$method->setAccessible( true );
				$result = $method->invoke( null, 'future', $plain, false, $this->member, 1, $id );
				$this->assertSame( $used, is_wp_error( $result ) );
				if ( $used ) { $this->assertSame( 'ticket_future', $result->get_error_code() ); }
				$guard::release_pending_publish( $id );
				$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
				update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
				update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
				$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'service_id' => $plain, 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'cancelled', 'guests' => 1, 'author_id' => $this->member, 'resource_id' => $staff ) );

				wp_update_post( array( 'ID' => $id, 'post_status' => 'future', 'post_date' => '2099-01-01 00:00:00', 'post_date_gmt' => '2099-01-01 00:00:00', 'edit_date' => true ) );
				$this->assertSame( $used ? 'draft' : 'future', get_post_status( $id ), $old );
				$this->assertSame( $plain, (int) get_post_meta( $id, '_vkbm_booking_service_id', true ) );
				if ( $used ) { $notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id ); $this->assertStringContainsString( 'Reservations using tickets cannot have a future post publication date.', $notice['notices'][0]['message'] ); }

			}
		} finally { $_POST = $original; }
	}

	/** @title 通知表N1〜N6は結果・理由・操作の全文と順序を保持する */
	public function test_fix6_notice_matrix(): void {
		$original = $_POST;
		try {
			foreach ( array( 'form', 'quick', 'bulk', 'direct', 'restore', 'restore_bulk' ) as $route ) {
				foreach ( array( 'publish', 'draft', 'pending', 'trash' ) as $state ) {
					if ( ( str_starts_with( $route, 'restore' ) ) !== ( 'trash' === $state ) ) { continue; }
					foreach ( array( 'empty', 'guests', 'storage', 'future', 'locked', 'member', 'unassigned', 'conflict', 'busy' ) as $reason ) {
						$_POST = array();
						$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => $state ) );
						$_POST = 'form' === $route ? array( 'vkbm_booking' => array() ) : array();
						$guard = \VKBookingManager\Tickets\Ticket_Staff_Booking::class;
						$message = 'future' === $reason ? 'Reservations using tickets cannot have a future post publication date.' : ( 'locked' === $reason ? $guard::locked_message() : Ticket_Booking::error( in_array( $reason, array( 'empty', 'guests', 'storage' ), true ) ? $reason : 'empty' )->get_error_message() );
						if ( 'member' === $reason ) { $message = 'Select the member whose ticket will be used. Register the member and grant a ticket first if needed.'; }
						if ( 'unassigned' === $reason ) { $message = \VKBookingManager\Common\Staff_Conflict_Detector::get_staff_required_message(); }
						if ( 'conflict' === $reason ) { $message = 'The selected staff is not available.'; }
						if ( 'busy' === $reason ) { $message = 'The system is currently processing another booking. Please try again in a few seconds.'; }
						$raw_message = $message;
						$expected = 'publish' === $state ? 'Not saved. The published reservation remains unchanged.' : ( 'trash' === $state ? 'Not restored. This reservation remains in the trash.' : 'Reservation details were not saved. The title has been saved. ' . ( 'pending' === $state ? 'The reservation remains pending review.' : 'The reservation remains a draft.' ) );
						$action = 'Check the details and try again.';
						if ( 'locked' === $reason ) { $message = 'The menu, number of guests and member cannot be changed after a ticket has been used. To change them, cancel this reservation and add a new reservation.'; $action = ''; }
						if ( 'future' === $reason ) { $action = 'Use Edit next to the date in the Publish box to set the present or past.'; }
						if ( 'guests' === $reason ) { $action = 'Please reduce the number of guests and save again.'; }
						if ( 'conflict' === $reason ) { $action = 'Change the staff or time.'; }
						if ( 'member' === $reason ) { $message = 'No active member is selected.'; $action = 'Select an active member.'; }
						if ( 'unassigned' === $reason ) { $message = 'No staff is assigned.'; $action = 'Select at least one staff member.'; }
						if ( 'busy' === $reason ) { $message = 'Another booking is being processed.'; $action = 'Please try again in a few seconds.'; }
						if ( 'trash' === $state ) { $action = 'busy' === $reason ? 'Please try again in a few seconds.' : ( in_array( $reason, array( 'locked', 'member', 'unassigned', 'conflict', 'future', 'guests' ), true ) ? 'Add a new reservation if needed.' : 'Check the member tickets and try restoring again.' ); if ( 'locked' === $reason ) { $message = 'The menu, number of guests and member cannot be changed after a ticket has been used. To change them, cancel this reservation and add a new reservation.'; } }
						$expected = trim( $expected . ' ' . $message . ' ' . $action );
						if ( 'form' === $route ) { $expected .= ' The Reservation details fields show the values you entered.'; }
						$actual = $guard::rejection_message( $id, $raw_message, array( 'locked' => 'ticket_edit_locked', 'member' => 'ticket_member_required', 'unassigned' => 'staff_required', 'conflict' => 'staff_conflict', 'busy' => 'booking_busy' )[ $reason ] ?? 'ticket_' . $reason );
						$this->assertSame( $expected, $actual, "$route/$state/$reason" );
						$this->assertSame( $state, get_post_status( $id ) );
					}
				}
			}
		} finally { $_POST = $original; }
	}

	/** @title 一括の復元は拒否を飛ばして続行し件数と予約別通知を保持する */
	public function test_fix6_mixed_restore(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$ids = array();
		delete_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
		foreach ( array( true, false, true ) as $used ) {
			$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_title' => '<b>Private</b>' ) );
			wp_trash_post( $id );
			if ( $used ) { update_post_meta( $id, Ticket_Booking::META_USED, '1' ); }
			$ids[] = $id;
		}
		$this->assertSame( array( false, true, false ), array_map( static function ( $id ) { return (bool) wp_untrash_post( $id ); }, $ids ) );
		$this->assertSame( array( 'trash', 'draft', 'trash' ), array_map( 'get_post_status', $ids ) );
		$items = get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
		$this->assertSame( array( $ids[0], $ids[2] ), array_keys( $items ) );
		foreach ( $items as $message ) { $this->assertSame( 'Not restored. This reservation remains in the trash. The menu, number of guests and member cannot be changed after a ticket has been used. To change them, cancel this reservation and add a new reservation. Add a new reservation if needed.', $message ); }
		ob_start(); $guard->notice(); $html = ob_get_clean();
		$this->assertStringContainsString( '&lt;b&gt;Private&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>Private', $html );
	}

	/** @title 一括編集3件の成功と拒否を分けて通知と実件数を表示する */
	public function test_fix6_mixed_bulk_edit(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$guard = \VKBookingManager\Tickets\Ticket_Staff_Booking::class;
		$original = $_POST;
		$_POST = array();
		$property = new ReflectionProperty( $guard, 'rejected' );
		$property->setAccessible( true );
		$previous = $property->getValue();
		$property->setValue( null, array() );
		delete_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
		try {
			$target = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			$plain = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) );
			$ids = array();
			foreach ( array( $plain, $this->menu, $plain ) as $menu ) {
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $this->member, 'post_title' => 'Batch ' . count( $ids ) ) );
				update_post_meta( $id, '_vkbm_booking_service_id', $menu );
				update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
				update_post_meta( $id, '_vkbm_booking_status', 'pending' );
				$ids[] = $id;
			}
			$result = bulk_edit_posts( array( 'post_type' => 'vkbm_booking', 'post' => $ids, 'post_author' => $target, '_status' => '-1' ) );
			$this->assertCount( 3, $result['updated'] );
			$this->assertSame( array( $target, $this->member, $target ), array_map( static function ( $id ) { return (int) get_post_field( 'post_author', $id ); }, $ids ) );
			$url = apply_filters( 'wp_redirect', admin_url( 'edit.php?post_type=vkbm_booking&updated=3' ), 302 );
			$this->assertStringContainsString( 'updated=2', $url );
			$this->assertSame( $url, apply_filters( 'wp_redirect', $url, 302 ) );
			$items = get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
			$this->assertSame( array( $ids[1] ), array_keys( $items ) );
			$this->assertSame( 'Not saved. The published reservation remains unchanged. You do not have a ticket for this menu. Check the details and try again.', $items[ $ids[1] ] );
		} finally { $_POST = $original; $property->setValue( null, $previous ); }
	}

	/** @title 日本語の通知も結果・理由・操作の全文を照合する */
	public function test_fix6_japanese_notices(): void {
		$original = $_POST;
		$_POST = array();
		switch_to_locale( 'ja' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
		try {
			$guard = \VKBookingManager\Tickets\Ticket_Staff_Booking::class;
			$rows = array(
				array( __( 'The system is currently processing another booking. Please try again in a few seconds.', 'vk-booking-manager' ), '別の予約を処理中です。 数秒待ってからやり直してください。' ),
				array( Ticket_Booking::error( 'empty' )->get_error_message(), 'この予約日に使える回数が残っていません。 内容を確認して、もう一度操作してください。' ),
				array( Ticket_Booking::error( 'storage' )->get_error_message(), 'チケットを保存できませんでした。 内容を確認して、もう一度操作してください。' ),
				array( Ticket_Booking::error( 'guests' )->get_error_message(), 'チケットを使う予約は1件1名でお申し込みください。 人数を減らして保存し直してください。' ),
				array( __( 'Select the member whose ticket will be used. Register the member and grant a ticket first if needed.', 'vk-booking-manager' ), '会員が未選択または無効です。 有効な会員を選択してください。' ),
				array( \VKBookingManager\Common\Staff_Conflict_Detector::get_staff_required_message(), '担当が割り当てられていません。 担当を1人以上選択してください。' ),
				array( __( 'The selected staff is not available.', 'vk-booking-manager' ), __( 'The selected staff is not available.', 'vk-booking-manager' ) . ' 担当または時間を変更してください。' ),
				array( $guard::locked_message(), 'チケットを使った予約は、メニュー・人数・予約者を変えられません。 変えたい場合は、この予約をキャンセルしてから、新しい予約を追加してください。' ),
				array( __( 'Reservations using tickets cannot have a future post publication date.', 'vk-booking-manager' ), 'チケットを使う予約は、公開日時を先の日付にできません。 「公開」欄の日時の「編集」から、現在か過去の日時に直してください。' ),
			);
			foreach ( array( 'publish' => '保存していません。 公開済みの予約は変更前のままです。 ', 'draft' => '予約詳細の欄は保存していません。 タイトルは保存されています。 下書きのままです。 ', 'trash' => '復元していません。 この予約はゴミ箱のままです。 ' ) as $state => $prefix ) {
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => $state ) );
				foreach ( $rows as $index => list( $reason, $expected ) ) {
					$code = array( 'booking_busy', 'ticket_empty', 'ticket_storage', 'ticket_guests', 'ticket_member_required', 'staff_required', 'staff_conflict', 'ticket_edit_locked', 'ticket_future' )[ $index ];
					if ( 'trash' === $state ) {
						$actions = array( '数秒待ってからやり直してください。', '会員のチケットを確認してから、もう一度復元してください。', '会員のチケットを確認してから、もう一度復元してください。', '必要な場合は、新しい予約を追加してください。', '必要な場合は、新しい予約を追加してください。', '必要な場合は、新しい予約を追加してください。', '必要な場合は、新しい予約を追加してください。', '必要な場合は、新しい予約を追加してください。', '必要な場合は、新しい予約を追加してください。' );
						$expected = explode( ' ', $expected )[0] . ' ' . $actions[ $index ];
						if ( 7 === $index ) { $expected = 'チケットを使った予約は、メニュー・人数・予約者を変えられません。 変えたい場合は、この予約をキャンセルしてから、新しい予約を追加してください。 ' . $actions[ $index ]; }
					}
					$this->assertSame( $prefix . $expected, $guard::rejection_message( $id, $reason, $code ) );
				}
			}
		} finally { $_POST = $original; restore_previous_locale(); }
	}

	/** @title 一覧通知は5件に抑え、空題の代替と閲覧時の編集権限を確認する */
	public function test_fix6_notice_visibility_and_limit(): void {
		$guard = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		delete_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
		for ( $i = 0; $i < 7; ++$i ) {
			$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_title' => '' ) );
			$guard::queue_rejection( $id, '<script>Reason</script>' );
		}
		ob_start(); $guard->notice(); $html = ob_get_clean();
		$this->assertSame( 5, preg_match_all( '/<strong><a href="[^"]+">#\d+/', $html ) );
		$this->assertStringContainsString( 'And 2 more.', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$guard::queue_rejection( $id, 'Private reason' );
		$deny = static function () { return array( 'do_not_allow' ); };
		add_filter( 'map_meta_cap', $deny, PHP_INT_MAX, 2 );
		try { ob_start(); $guard->notice(); $this->assertSame( '', ob_get_clean() ); } finally { remove_filter( 'map_meta_cap', $deny, PHP_INT_MAX ); }
	}

	/** @title 残数不足の下書きは投稿項目だけの保存と予約内容の拒否を正しく知らせる */
	public function test_fix6_draft_empty_save_result(): void {
		$original = $_POST;
		$_POST = array();
		$this->grant( 0 );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $this->member ) );
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
		update_post_meta( $id, '_vkbm_booking_note', 'Before' );
		try {
			$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'service_id' => $this->menu, 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'pending', 'guests' => 1, 'author_id' => $this->member, 'resource_id' => $staff, 'note' => 'After' ) );
			wp_update_post( array( 'ID' => $id, 'post_status' => 'publish', 'post_title' => 'Saved title' ) );
			$this->assertSame( 'draft', get_post_status( $id ) );
			$this->assertSame( 'Saved title', get_post_field( 'post_title', $id ) );
			$this->assertSame( 'Before', get_post_meta( $id, '_vkbm_booking_note', true ) );
			$notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
			$this->assertSame( 'Reservation details were not saved. The title has been saved. The reservation remains a draft. No ticket uses remain for this reservation date. Check the details and try again. The Reservation details fields show the values you entered.', $notice['notices'][0]['message'] );
		} finally { $_POST = $original; }
	}

	/** @title 一部だけ保護した保存では他項目の保存を否定しない */
	public function test_fix6_partial_rejection(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $this->member ) );
		update_post_meta( $id, Ticket_Booking::META_USED, '1' );
		delete_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Saved title', 'post_author' => self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) );
		$this->assertSame( $this->member, (int) get_post_field( 'post_author', $id ) );
		$this->assertSame( 'Saved title', get_post_field( 'post_title', $id ) );
		$this->assertSame( 'The member was not changed. The menu, number of guests and member cannot be changed after a ticket has been used. To change them, cancel this reservation and add a new reservation.', get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() )[ $id ] );
	}

	/** 状態表を保存経路・残数と掛け合わせる。 @return array 行。 */
	public static function staff_state_rows(): array {
		$rows = array();
		foreach ( array( 'auto-draft', 'draft', 'pending', 'publish', 'trash' ) as $old ) {
			foreach ( array( 'draft', 'pending', 'publish' ) as $next ) {
				foreach ( array( false, true ) as $required ) {
					foreach ( array( false, true ) as $used ) {
						if ( 'auto-draft' === $old && $used ) {
							continue; }
						foreach ( array( false, true ) as $balance ) {
							foreach ( array( 'form', 'quick', 'bulk' ) as $route ) {
								$consume  = $required && ! $used && 'publish' === $next && 'publish' !== $old;
								$expected = $used && 'trash' === $old ? 'trash' : ( $consume && ! $balance ? 'draft' : $next );
								$rows[]   = array( $old, $next, $required, $used, $balance, $route, $expected, $consume && $balance );
							}
						}
					}
				}
			}
		}
		// 既存の予約投稿は公開拒否でも、予約投稿のままの保存拒否でも下書きにする。
		foreach ( array( 'form', 'quick', 'bulk' ) as $route ) {
			foreach ( array( 'publish', 'future' ) as $next ) {
				$rows[] = array( 'future', $next, true, false, false, $route, 'draft', false );
				$rows[] = array( 'future', $next, true, false, false, $route, 'draft', false, 'pending', 'member', '2000-01-01 00:00:00' );
			}
		}
		// 復元・予約投稿・取消状態・会員不在を実際の操作入口で検証する。
		foreach ( array( 'form', 'quick', 'bulk' ) as $route ) {
			foreach ( array( 'cancelled', 'no_show', 'confirmed' ) as $status ) {
				foreach ( array( false, true ) as $balance ) {
					$rows[] = array( 'draft', 'publish', true, false, $balance, $route, 'confirmed' !== $status || $balance ? 'publish' : 'draft', 'confirmed' === $status && $balance, $status );
				}
			}
			$rows[] = array( 'draft', 'future', true, false, true, $route, 'draft', false );
			$rows[] = array( 'draft', 'future', false, false, false, $route, 'publish', false );
			foreach ( array( 'missing', 'deleted' ) as $member ) {
				$rows[] = array( 'draft', 'publish', true, false, true, $route, 'draft', false, 'pending', $member );
			}
		}
		foreach ( array( 'draft', 'pending', 'publish' ) as $old ) {
			foreach ( array( false, true ) as $balance ) {
				$rows[] = array( $old, 'publish', true, false, $balance, 'restore', 'publish' === $old ? ( $balance ? 'publish' : 'trash' ) : $old, 'publish' === $old && $balance );
			}
		}
		foreach ( array( false, true ) as $balance ) {
			$rows[] = array( 'future', 'publish', true, false, $balance, 'direct', $balance ? 'publish' : 'draft', $balance );
		}
		foreach ( array( 'auto-draft', 'draft', 'pending', 'future', 'publish' ) as $old ) {
			$rows[] = array( $old, 'future', true, false, false, 'bulk', 'publish' === $old ? 'publish' : 'draft', false, 'cancelled' );
			if ( 'auto-draft' !== $old ) {
				$rows[] = array( $old, 'future', true, true, true, 'bulk', 'publish' === $old ? 'publish' : 'draft', false );
			}
		}
		$rows[] = array( 'future', 'draft', true, false, false, 'bulk', 'draft', false );
		$rows[] = array( 'future', 'pending', true, false, false, 'bulk', 'pending', false );
		$rows[] = array( 'trash', 'publish', true, true, true, 'direct', 'trash', false );
		$rows[] = array( 'publish', 'publish', true, false, false, 'restore', 'publish', false, 'cancelled' );
		foreach ( $rows as &$row ) {
			if ( 'draft' === $row[6] && 'pending' === $row[0] && in_array( $row[1], array( 'publish', 'future' ), true ) ) { $row[6] = $row[0]; }
		}
		unset( $row );
		return $rows;
	}

	/**
	 * @title 店舗保存の状態表で公開時の初回消費を全経路で検証する
	 * @dataProvider staff_state_rows
	 */
	public function test_staff_state_matrix( $old, $next, $required, $used, $balance, $route, $expected, $consume, $booking_status = 'pending', $member_state = 'member', $publication_date = '2099-01-01 00:00:00' ): void {
		$this->grant( $balance ? 2 : 0 );
		$menu = $required ? $this->menu : self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
			)
		);
		$id   = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_booking',
				'post_status' => $old,
				'post_date' => 'future' === $old ? $publication_date : current_time( 'mysql' ),
				'post_author' => $this->member,
			)
		);
		if ( 'future' === $old && '2099-01-01 00:00:00' !== $publication_date ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_date' => $publication_date, 'post_date_gmt' => get_gmt_from_date( $publication_date ) ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		update_post_meta( $id, '_vkbm_booking_service_id', $menu );
		update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
		update_post_meta( $id, '_vkbm_booking_service_end', $this->day . ' 11:00:00' );
		update_post_meta( $id, '_vkbm_booking_status', $booking_status );
		if ( $used ) {
			update_post_meta( $id, Ticket_Booking::META_USED, '1' ); }
		if ( 'member' !== $member_state ) {
			if ( 'deleted' === $member_state ) {
				wp_delete_user( $this->member );
			} else {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
				update_post_meta( $id, \VKBookingManager\Bookings\Booking_Source::META_KEY, 'guest' );
				clean_post_cache( $id );
			}
		}
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
        update_post_meta( $id, '_vkbm_booking_resource_id', $staff );
        $before = $_POST;
		try {
			$_POST = 'form' === $route ? array(
				'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
				'vkbm_booking'             => array(
					'date'       => $this->day,
					'start_time' => '10:00',
					'end_time'   => '11:00',
					'service_id' => $menu, 'resource_id' => $staff,
					'author_id'  => 'member' === $member_state ? $this->member : 0,
                    'customer' => 'Ticket member',
					'guests'     => 1,
					'status'     => $booking_status,
				),
			) : ( 'quick' === $route ? array(
				'_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ),
				'vkbm_booking'              => array( 'status' => $booking_status ),
			) : array() );
			if ( 'restore' === $route ) {
				wp_trash_post( $id );
				wp_untrash_post( $id );
			} elseif ( 'direct' === $route ) {
				wp_publish_post( $id );
			} else {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $next,
					'edit_date' => true,
					'post_date' => 'future' === $next ? $publication_date : current_time( 'mysql' ),
					'post_date_gmt' => 'future' === $next ? $publication_date : current_time( 'mysql', true ),
				)
			);
			if ( 'future' === $next && ! $required ) {
				wp_publish_post( $id );
			}
			}
			$this->assertSame( $expected, get_post_status( $id ), wp_json_encode( array( get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() ), get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id ) ) ) );
			if ( 'future' === $old && 'draft' === $expected && in_array( $next, array( 'publish', 'future' ), true ) ) {
				$notices = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
				$message = $notices ? $notices['notices'][0]['message'] : ( get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() )[ $id ] ?? '' );
				$this->assertStringContainsString( 'The reservation is now a draft.', $message );
			}
			global $wpdb;
			$this->assertSame( $consume ? 1 : 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d AND kind = 'consume'", $id ) ) );
			if ( $required && ! $used && ! $balance && 'publish' === $next && 'publish' !== $old && 'pending' === $booking_status && 'member' === $member_state && ( 'restore' !== $route || 'publish' === $old ) ) {
				$this->assertNotEmpty( get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() ) ?: get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id ) ?: get_transient( 'vkbm_ticket_input_' . get_current_user_id() . '_' . $id ) );
			}
		} finally {
			$_POST = $before; }
	}

	/** @title 取消状態で公開した後、有効にすると初回消費する */
	public function test_cancelled_publish_then_activate(): void {
		$this->grant( 2 );
		$before = $_POST;
		try {
			foreach ( array( 'cancelled', 'no_show' ) as $status ) {
				$_POST = array();
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $this->member ) );
				update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
				update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
				update_post_meta( $id, '_vkbm_booking_status', $status );
				wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
				$this->assertSame( 'publish', get_post_status( $id ) );
				$this->assertSame( '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
				$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
				update_post_meta( $id, '_vkbm_booking_resource_id', $staff );
				$_POST = array( '_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ), 'vkbm_booking' => array( 'status' => 'confirmed', 'expected_status' => get_post_meta( $id, '_vkbm_booking_status', true ) ) );
				wp_update_post( array( 'ID' => $id ) );
				$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
				ob_start();
				( new \VKBookingManager\Tickets\Ticket_Staff_Booking() )->render( get_post( $id ) );
				$html = ob_get_clean();
				$this->assertStringContainsString( sprintf( __( 'Ticket used: %s', 'vk-booking-manager' ), 'Course' ), $html );
			}
		} finally {
			$_POST = $before;
		}
	}

	/** @title メタ付き直接作成でも公開時だけ消費し予約投稿は拒否する */
	public function test_insert_publication(): void {
		$this->grant( 2 );
		foreach ( array( 'publish' => 'publish', 'future' => 'draft' ) as $requested => $expected ) {
			$id = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => $requested, 'post_author' => $this->member, 'post_date' => 'future' === $requested ? '2099-01-01 00:00:00' : current_time( 'mysql' ), 'meta_input' => array( '_vkbm_booking_service_id' => $this->menu, '_vkbm_booking_service_start' => $this->day . ' 10:00:00', '_vkbm_booking_status' => 'pending' ) ) );
			$this->assertSame( $expected, get_post_status( $id ) );
			$this->assertSame( 'publish' === $requested ? '1' : '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		}
	}

	/** @title 消費済み予約の会員削除でも保守処理が予約者を除去できる */
	public function test_consumed_member_deletion(): void {
		$this->grant( 2 );
		$id = $this->book();
		wp_delete_user( $this->member );
		$this->assertSame( 0, (int) get_post_field( 'post_author', $id ) );
	}

	/** @title 削除済み会員の予約を選び直す場合も公開と初回消費を一緒に判定する */
	public function test_deleted_member_reselection(): void {
		$before = $_POST;
		try {
			foreach ( array( false, true ) as $balance ) {
				$_POST = array();
				$old = self::factory()->user->create( array( 'role' => 'subscriber' ) );
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $old ) );
				update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
				wp_delete_user( $old );
				if ( $balance ) {
					$this->grant( 2 );
				}
				$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
				$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'service_id' => $this->menu, 'resource_id' => $staff, 'author_id' => $this->member, 'customer' => 'Member', 'guests' => 1, 'status' => 'pending' ) );
				wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
				$this->assertSame( $balance ? 'publish' : 'draft', get_post_status( $id ) );
				$this->assertSame( $balance ? '1' : '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
			}
		} finally {
			$_POST = $before;
		}
	}

	/** @title 公開済み未消費予約の予約者変更もチケットを検証する */
	public function test_published_author_change_consumes(): void {
		$this->grant( 2 );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => get_current_user_id() ) );
		update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
		update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
		update_post_meta( $id, '_vkbm_booking_status', 'pending' );
		wp_update_post( array( 'ID' => $id, 'post_author' => $this->member ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
	}

	/** @title 予約者の変更権限が無い保存では元の会員のチケットを使う */
	public function test_save_uses_authorized_member(): void {
		$this->grant( 2 );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft', 'post_author' => $this->member ) );
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		$before = $_POST;
		$deny = static function ( $caps ) { $caps['list_users'] = false; return $caps; };
		add_filter( 'user_has_cap', $deny );
		try {
			// 予約者の変更に関する権限確認を、メニューの種類によらずそろえる。
			$free_menu = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
			foreach ( array( 0, $free_menu ) as $menu ) {
				update_post_meta( $id, '_vkbm_booking_service_id', $menu );
				wp_update_post( array( 'ID' => $id, 'post_status' => 'draft', 'post_author' => $other, 'post_author_override' => $other ) );
				$this->assertSame( $this->member, (int) get_post_field( 'post_author', $id ) );
			}
			$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'service_id' => $this->menu, 'resource_id' => $staff, 'author_id' => $other, 'guests' => 1, 'status' => 'pending' ) );
			wp_update_post( array( 'ID' => $id, 'post_status' => 'publish', 'post_author' => $other, 'post_author_override' => $other ) );
			$this->assertSame( $this->member, (int) get_post_field( 'post_author', $id ) );
			$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
			$this->assertSame( 0, Ticket_Booking::select( $this->member, $this->menu, $this->day )['remaining'] );
		} finally { $_POST = $before; remove_filter( 'user_has_cap', $deny ); }
	}

	/** @title チケット不要の下書き・復元・公開は投稿状態を維持する */
	public function test_non_ticket_draft_restore_and_publish(): void {
		$menu = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
		$before = $_POST;
		try {
			$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'service_id' => $menu, 'guests' => 1, 'status' => 'pending' ) );
			wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
			$this->assertSame( 'draft', get_post_status( $id ) );
			wp_trash_post( $id );
			wp_untrash_post( $id );
			wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
			$this->assertSame( 'draft', get_post_status( $id ) );
			wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
			$this->assertSame( 'publish', get_post_status( $id ) );
			$this->assertSame( '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		} finally { $_POST = $before; }
	}

	/** @title 会員未選択は選択案内、対象外はチケット不要として返す */
	public function test_staff_status_without_member(): void {
		$request = new WP_REST_Request( 'GET' );
		$request['menu_id'] = $this->menu;
		$controller = new Ticket_Status_Controller();
		foreach ( array( 0, get_current_user_id() ) as $member ) {
			$request['member_id'] = $member;
			$response = $controller->status( $request );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'ticket_member_required', $response->get_data()['code'] );
			$request['menu_id'] = 999999;
			$this->assertSame( array( 'required' => false ), $controller->status( $request )->get_data() );
			$request['menu_id'] = $this->menu;
		}
	}

	/** @title 会員検索は予約管理と会員一覧の両権限を要求する */
	public function test_member_search_permissions(): void {
		$controller = new Ticket_Status_Controller();
		do_action( 'rest_api_init' );
		$routes = rest_get_server()->get_routes();
		$permission = $routes['/vkbm/v1/ticket-members'][0]['permission_callback'];
		$this->assertTrue( $permission() );
		foreach ( array( 'list_users', \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS ) as $cap ) {
			$deny = static function ( $caps ) use ( $cap ) { $caps[ $cap ] = false; return $caps; };
			add_filter( 'user_has_cap', $deny );
			try { $this->assertFalse( $permission() ); } finally { remove_filter( 'user_has_cap', $deny ); }
		}
		wp_set_current_user( $this->member );
		$this->assertFalse( $permission() );
		wp_set_current_user( 0 );
		$this->assertFalse( $permission() );
	}

	/** テストの外側でスキーマを更新する。 */
	public static function wpSetUpBeforeClass( $factory ): void {
		( new Ticket_Store() )->upgrade();
	}

	/** 取引を保存点に置き換える。 */
	public function transaction_query( $sql ) {
		return array( 'START TRANSACTION' => 'SAVEPOINT consumption_test', 'COMMIT' => 'RELEASE SAVEPOINT consumption_test', 'ROLLBACK' => 'ROLLBACK TO SAVEPOINT consumption_test' )[ $sql ] ?? $sql;
	}

	/** 会員・種類・付与を作る。 */
	public function set_up(): void {
		parent::set_up();
		// 英語原文を検証するテストのため、サイト言語や実行順に左右されない状態にする。
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		add_filter( 'query', array( $this, 'transaction_query' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->menu = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
		$this->type = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Course' ) );
		update_post_meta( $this->type, Ticket_Types::META_KEY, array( 'menu_ids' => array( $this->menu ), 'grant_mode' => 'monthly', 'uses' => 2, 'validity_value' => null, 'validity_unit' => null ) );
		wp_update_post( array( 'ID' => $this->type, 'post_status' => 'publish' ) );
		$this->day = current_datetime()->format( 'Y-m-d' );
	}

	/** 保存点変換を解除する。 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'transaction_query' ) );
		wp_set_current_user( 0 );
		restore_previous_locale();
		parent::tear_down();
	}

	/** 付与を直接作成する。 */
	private function grant( $uses = 2, $mode = 'monthly', $start = null, $end = null ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_grants', array( 'user_id' => $this->member, 'type_id' => $this->type, 'name' => 'Course', 'uses' => $uses, 'grant_mode' => $mode, 'starts_on' => $start ?? substr( $this->day, 0, 7 ) . '-01', 'ends_on' => $end, 'actor_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ) ) );
		return (int) $wpdb->insert_id;
	}

	/** 予約を作成し消費する。 */
	private function book( $operation = null, $save = null ) {
		return Ticket_Booking::save( $this->member, $this->menu, $this->day, 1, $operation ?? wp_generate_uuid4(), $save ?? function () {
			$id = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $this->member ) );
			update_post_meta( $id, '_vkbm_booking_status', 'pending' );
			return $id;
		} );
	}

	/** キャンセルは消費を残して元の付与へ返す。 */
	public function test_return_on_cancellation(): void {
		$this->grant();
		$id = $this->book();
		$result = Ticket_Booking::update( $this->member, $id, static function () use ( $id ) {
			update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
			return $id;
		} );
		$this->assertSame( $id, $result );
		$grant = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$this->assertSame( 2, Ticket_Grants::balance( $grant, $this->day )['remaining'] );
	}

	/** 同じ会員の兄弟に1回ずつ使い、片方のキャンセルで1回だけ返す。 */
	public function test_siblings_share_member_ticket_balance(): void {
		$this->grant( 2 );
		$first = $this->book();
		update_post_meta( $first, '_vkbm_booking_attendee_id', '11111111-1111-4111-8111-111111111111' );
		$this->assertSame( 1, Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'] );
		$second = $this->book();
		update_post_meta( $second, '_vkbm_booking_attendee_id', '22222222-2222-4222-8222-222222222222' );
		$this->assertSame( 0, Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'] );
		$this->assertSame( 'ticket_empty', $this->book()->get_error_code() );
		$result = Ticket_Booking::update( $this->member, $first, static function () use ( $first ) {
			update_post_meta( $first, '_vkbm_booking_status', 'cancelled' );
			return $first;
		} );
		$this->assertSame( $first, $result );
		$this->assertSame( 1, Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'] );
	}

	/** 消費した月の別の日へは残数ゼロでも変更できる。 */
	public function test_guard_allows_ticket_date_range(): void {
		$this->grant( 1 );
		$id = $this->book();
		update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
		update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
		$day = substr( $this->day, 0, 7 ) . ( '01' === substr( $this->day, 8 ) ? '-02' : '-01' );
		$this->assertTrue( \VKBookingManager\Tickets\Ticket_Staff_Booking::guard( $id, $this->member, $this->menu, $day, 1, 'pending' ) );
	}

	/** 状態遷移の全組み合わせと再送・往復で増減が重複しない。 */
	public function test_reconcile_status_transitions(): void {
		$this->grant( 100 );
		foreach ( array( 'confirmed', 'pending', 'no_show', 'cancelled' ) as $from ) {
			foreach ( array( 'confirmed', 'pending', 'no_show', 'cancelled' ) as $to ) {
				$id = $this->book();
				$this->ticket_booking_fields( $id );
				$this->change_ticket_status( $id, $from );
				foreach ( array( $to, $to, 'cancelled', 'confirmed', 'cancelled', 'confirmed', $to ) as $status ) {
					$result = $this->change_ticket_status( $id, $status );
					$this->assertSame( $id, $result, $from . ' -> ' . $status );
					$range = Ticket_Booking::date_range( $id );
					$this->assertSame( 'cancelled' === $status, $range['returned'] );
				}
			}
		}
	}

	/** 取引内で予約状態を変更する。 @param int $id 予約。 @param string $status 状態。 @return mixed 結果。 */
	private function change_ticket_status( int $id, string $status ) {
		return Ticket_Booking::update( $this->member, $id, static function () use ( $id, $status ) {
			update_post_meta( $id, '_vkbm_booking_status', $status );
			return $id;
		} );
	}

	/** 復帰と日付検証に必要な予約項目を設定する。 @param int $id 予約。 */
	private function ticket_booking_fields( int $id ): void {
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		foreach ( array( 'service_id' => $this->menu, 'service_start' => $this->day . ' 10:00:00', 'service_end' => $this->day . ' 11:00:00', 'resource_id' => $staff, 'guests' => 1 ) as $key => $value ) {
			update_post_meta( $id, '_vkbm_booking_' . $key, $value );
		}
	}

	/** 管理画面のバッファ競合で、チケット消費・予約メタを進めずに止める。 */
	public function test_save_post_service_buffer(): void {
		global $wpdb;
		$this->grant( 50 );
		update_post_meta( $this->menu, '_vkbm_buffer_after_minutes', 20 );
		$settings = get_option( \VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY, array() );
		$rows = array(
			'初回消費とバッファ保存' => array( 'save' => true ),
			'初回消費前のバッファ競合' => array( 'conflict' => true, 'save' => false ),
			'初回消費のロック取得までに別予約の状態が変わる' => array( 'race' => 'status', 'save' => false ),
			'初回消費のロック取得までに別予約が時間内へ入る' => array( 'race' => 'service_start', 'save' => false ),
			'消費済み予約のメモ保存' => array( 'used' => true, 'conflict' => true, 'save' => true ),
			'消費済み予約の担当変更' => array( 'used' => true, 'staff_change' => true, 'conflict' => true, 'save' => false ),
			'消費済み予約もロック取得後に状態を再確認' => array( 'used' => true, 'staff_change' => true, 'race' => 'status', 'save' => false ),
			'消費済み予約もロック取得後に時間を再確認' => array( 'used' => true, 'staff_change' => true, 'race' => 'service_start', 'save' => false ),
			'重複許可なら初回消費して警告' => array( 'conflict' => true, 'allow' => true, 'save' => true ),
		);
		try {
			foreach ( $rows as $name => $case ) {
				$_POST = array();
				update_option( \VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY, array_merge( (array) $settings, array( 'provider_allow_staff_overlap_admin' => $case['allow'] ?? false ) ) );
				$used = ! empty( $case['used'] );
				$id = $used ? $this->book() : self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $this->member ) );
				$this->ticket_booking_fields( $id );
				$staff = (int) get_post_meta( $id, '_vkbm_booking_resource_id', true );
				update_post_meta( $id, '_vkbm_booking_total_end', $this->day . ' 11:20:00' );
				if ( $used ) {
					update_post_meta( $id, '_vkbm_booking_status', 'confirmed' );
				}
				$peer = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
				foreach ( array( 'service_start' => $this->day . ' 11:10:00', 'service_end' => $this->day . ' 12:00:00', 'total_end' => $this->day . ' 12:00:00', 'resource_id' => $staff, 'service_id' => 0, 'guests' => 1, 'status' => ! empty( $case['conflict'] ) || 'service_start' === ( $case['race'] ?? '' ) ? 'confirmed' : 'cancelled' ) as $key => $value ) {
					update_post_meta( $peer, '_vkbm_booking_' . $key, $value );
				}
				if ( 'service_start' === ( $case['race'] ?? '' ) ) {
					update_post_meta( $peer, '_vkbm_booking_service_start', $this->day . ' 11:30:00' );
				}
				if ( ! empty( $case['staff_change'] ) ) {
					update_post_meta( $id, '_vkbm_booking_resource_id', 999999 );
				}
				$before = get_post_meta( $id );
				$movements = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d", $id ) );
				$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'service_id' => $this->menu, 'resource_id' => $staff, 'guests' => 1, 'status' => 'confirmed', 'author_id' => $this->member, 'note' => $name ) );
				$injected = false;
				// 保存前チェックの後、スタッフのロックを取る瞬間に別予約が有効になる状況を作る。
				$race = function ( $sql ) use ( $wpdb, $case, $peer, $staff, &$injected ) {
					if ( ! empty( $case['race'] ) && ! $injected && str_contains( $sql, 'INSERT IGNORE INTO' ) && str_contains( $sql, 'vkbm_booking_mutex_staff_' . $staff ) ) {
						$injected = true;
						// 別リクエストの保存を再現するため、このプロセスのキャッシュを消さずに書き換える。
						$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'status' === $case['race'] ? 'confirmed' : $this->day . ' 11:10:00' ), array( 'post_id' => $peer, 'meta_key' => '_vkbm_booking_' . $case['race'] ) );
					}
					return $sql;
				};
				add_filter( 'query', $race );
				try {
					( new \VKBookingManager\Bookings\Booking_Admin() )->save_post( $id, get_post( $id ) );
				} finally {
					remove_filter( 'query', $race );
					$_POST = array();
				}
				$this->assertSame( ! empty( $case['race'] ), $injected, $name );
				$this->assertSame( $case['save'] ? $name : '', get_post_meta( $id, '_vkbm_booking_note', true ), $name );
				$this->assertSame( $this->day . ' 11:20:00', get_post_meta( $id, '_vkbm_booking_total_end', true ), $name );
				$this->assertSame( $movements + ( ! $used && $case['save'] ? 1 : 0 ), (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE booking_id = %d", $id ) ), $name );
				if ( ! $case['save'] ) {
					$after = get_post_meta( $id );
					foreach ( $before as $key => $value ) {
						$this->assertSame( $value, $after[ $key ] ?? array(), $name . '/' . $key );
					}
				}
				if ( ! empty( $case['conflict'] ) || ! empty( $case['race'] ) ) {
					$notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
					$this->assertStringContainsString( 'The post-service buffer is also included in this check.', $notice['notices'][0]['message'], $name );
				}
			}
		} finally {
			update_option( \VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY, $settings );
		}
	}

	/** @title #1342 古い状態の保存を拒否し、開き直した復帰だけ許可する */
	public function test_save_expected_status(): void {
		$this->grant( 20 );
		foreach ( array( array( 'pending', false ), array( 'confirmed', false ), array( null, false ), array( 'cancelled', true ) ) as list( $expected, $allowed ) ) {
			$id = $this->book();
			$this->ticket_booking_fields( $id );
			$this->change_ticket_status( $id, 'cancelled' );
			$result = \VKBookingManager\Tickets\Ticket_Staff_Booking::save( $id, $this->member, $this->menu, $this->day, 1, 'confirmed', static function () use ( $id ) {
				update_post_meta( $id, '_vkbm_booking_status', 'confirmed' );
				return $id;
			}, array( 'expected_status' => $expected ) );
			$this->assertSame( $allowed, ! is_wp_error( $result ) );
			$this->assertSame( ! $allowed, Ticket_Booking::date_range( $id )['returned'] );
			if ( ! $allowed ) {
				$this->assertSame( 'ticket_status_changed', $result->get_error_code() );
			}
		}
	}

	/** @title #1342 ゴミ箱の会員キャンセル拒否とキャンセル済み復元を検証する */
	public function test_restore_cancelled_trash(): void {
		$this->grant( 10 );
		foreach ( array( false, true ) as $cancelled ) {
			$id = $this->book();
			$this->ticket_booking_fields( $id );
			update_post_meta( $id, '_vkbm_booking_service_start', current_datetime()->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ) );
			wp_trash_post( $id );
			$service = new \VKBookingManager\Bookings\Booking_Customer_Cancellation( new \VKBookingManager\ProviderSettings\Settings_Repository() );
			$this->assertSame( 'vkbm_ticket_in_trash', $service->cancel( $id )->get_error_code() );
			if ( $cancelled ) {
				update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
			}
			$this->assertInstanceOf( WP_Post::class, wp_untrash_post( $id ) );
			$this->assertSame( $cancelled, Ticket_Booking::date_range( $id )['returned'] );
			$this->assertSame( '', get_post_meta( $id, '_vkbm_ticket_trash_return', true ) );
		}
	}

	/** @title #1342 予約状態と付与期間の案内は返却状態と一致する */
	public function test_period_guidance(): void {
		global $wpdb;
		$guard = \VKBookingManager\Tickets\Ticket_Staff_Booking::class;
		foreach ( array( 'confirmed', 'pending', 'cancelled', 'no_show' ) as $status ) {
			foreach ( array( 'within', 'month', 'start', 'end', 'cancelled', 'empty' ) as $condition ) {
				$grant = $this->grant( 10 );
				$id    = $this->book();
				$this->ticket_booking_fields( $id );
				// 返却後の無断キャンセルも含め、状態名だけで返却を推測しない。
				$this->change_ticket_status( $id, 'cancelled' );
				update_post_meta( $id, '_vkbm_booking_status', $status );
				$usage   = Ticket_Booking::usage( $id );
				$grant   = (int) $usage['grant_id'];
				$changes = array(
					'start'     => array( 'starts_on' => '2099-01-01' ),
					'end'       => array( 'ends_on' => '2000-01-01' ),
					'cancelled' => array( 'cancelled_at' => current_time( 'mysql', true ) ),
					'empty'     => array( 'uses' => 0 ),
				);
				if ( isset( $changes[ $condition ] ) ) {
					$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', $changes[ $condition ], array( 'id' => $grant ) );
				}
				if ( 'month' === $condition ) {
					update_post_meta( $id, '_vkbm_booking_service_start', '2099-01-01 10:00:00' );
				}
				$settings = $guard::date_settings( $id );
				$messages = $guard::status_messages( $id );
				$this->assertTrue( $settings['readonly'] );
				$outside = in_array( $condition, array( 'month', 'start', 'end' ), true );
				if ( $outside ) {
					$this->assertStringContainsString( 'saved date is outside', $settings['description'] );
				}
				foreach ( array( 'confirmed', 'pending', 'no_show' ) as $next ) {
					$this->assertStringContainsString( $outside ? 'cannot be restored' : ( 'cancelled' === $condition ? 'restore the original ticket' : 'again' ), $messages[ $next ] );
				}
				foreach ( array( 'ticket_month', 'ticket_not_started', 'ticket_expired', 'ticket_returned' ) as $code ) {
					if ( $outside ) {
						$this->assertStringContainsString( 'Add a new reservation if needed.', $guard::rejection_message( $id, 'reason', $code ) );
					}
				}
				// 他の予約に同じ付与を使わせず、各行を独立させる。
				$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'cancelled_at' => current_time( 'mysql', true ) ), array( 'id' => $grant ) );
			}
		}
	}

	/** @title #1342 使用記録が無い予約は日付を固定し、メモ保存とゴミ箱移動を許す */
	public function test_missing_usage_date_and_trash(): void {
		global $wpdb;
		$this->grant();
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		$wpdb->update( $wpdb->prefix . 'vkbm_ticket_movements', array( 'booking_id' => null ), array( 'booking_id' => $id ) );
		$guard = \VKBookingManager\Tickets\Ticket_Staff_Booking::class;
		$this->assertTrue( $guard::date_settings( $id )['readonly'] );
		$this->assertNotEmpty( $guard::date_settings( $id )['description'] );
		$this->assertSame( $id, $guard::save( $id, $this->member, $this->menu, $this->day, 1, 'confirmed', static function () use ( $id ) {
			update_post_meta( $id, '_vkbm_booking_note', 'memo' );
			return $id;
		} ) );
		$this->assertSame( 'memo', get_post_meta( $id, '_vkbm_booking_note', true ) );
		$this->assertInstanceOf( WP_Post::class, wp_trash_post( $id ) );
	}

	/** @title #1342 復元拒否の案内は理由別の実行可能な操作を残す */
	public function test_restore_rejection_actions(): void {
		$this->grant();
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		update_post_meta( $id, '_vkbm_booking_service_start', current_datetime()->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ) );
		wp_trash_post( $id );
		foreach ( array( 'ticket_empty' => 'Add uses', 'ticket_cancelled' => 'restore the original ticket', 'ticket_expired' => 'Add a new reservation', 'ticket_month' => 'Add a new reservation', 'ticket_not_started' => 'Add a new reservation', 'ticket_storage' => 'try restoring again' ) as $code => $action ) {
			$this->assertStringContainsString( $action, \VKBookingManager\Tickets\Ticket_Staff_Booking::rejection_message( $id, 'reason', $code ) );
		}
	}

	/** @title #1342 終了確認の予約編集リンクは権限を確認し、新しいタブで開く */
	public function test_ending_reservation_links(): void {
		$this->grant( 10 );
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		update_post_meta( $id, '_vkbm_booking_service_start', current_datetime()->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ) );
		$grant = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$method = new ReflectionMethod( \VKBookingManager\Tickets\Ticket_Admin::class, 'controls' );
		$method->setAccessible( true );
		$admin = get_current_user_id();
		try {
			foreach ( array( $admin => true, 0 => false ) as $user => $allowed ) {
				wp_set_current_user( $user );
				ob_start();
				$method->invoke( new \VKBookingManager\Tickets\Ticket_Admin(), $grant, $this->member, false );
				$html = ob_get_clean();
				$this->assertSame( $allowed, str_contains( $html, 'post.php?post=' . $id ) );
				if ( $allowed ) {
					$this->assertStringContainsString( 'target="_blank"', $html );
					$this->assertStringContainsString( 'screen-reader-text', $html );
					$this->assertStringContainsString( '(opens in a new tab)', $html );
				}
			}
		} finally { wp_set_current_user( $admin ); }
	}

	/** 有限・受け放題の境界日、月末、月またぎを保存済み付与から判定する。 */
	public function test_validate_date(): void {
		global $wpdb;
		$rows = array(
			array( 'monthly', 1, '2028-02-01', '2028-04-30', '2028-02-01', true ),
			array( 'monthly', 1, '2028-02-01', '2028-04-30', '2028-02-29', true ),
			array( 'monthly', 1, '2028-02-01', '2028-04-30', '2028-03-01', 'ticket_month' ),
			array( 'once', 1, '2028-02-01', '2028-02-29', '2028-01-31', 'ticket_not_started' ),
			array( 'once', 1, '2028-02-01', '2028-02-29', '2028-02-01', true ),
			array( 'once', 1, '2028-02-01', '2028-02-29', '2028-02-29', true ),
			array( 'once', 1, '2028-02-01', '2028-02-29', '2028-03-01', 'ticket_expired' ),
			array( 'monthly', null, '2028-02-01', '2028-04-30', '2028-04-30', true ),
			array( 'monthly', null, '2028-02-01', '2028-04-30', '2028-05-01', 'ticket_expired' ),
		);
		foreach ( $rows as list( $mode, $uses, $start, $end, $target, $expected ) ) {
			$this->day = '2028-02-10';
			$grant = $this->grant( $uses, $mode, $start, $end );
			$id = $this->book();
			$this->assertIsInt( $id );
			$this->ticket_booking_fields( $id );
			$result = Ticket_Booking::validate_date( $id, $target );
			$this->assertSame( $expected, is_wp_error( $result ) ? $result->get_error_code() : $result );
			// 次の条件は、別の付与へ振り替えずに独立して検証する。
			$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'cancelled_at' => current_time( 'mysql', true ) ), array( 'id' => $grant ) );
			$this->assertSame( 'ticket_cancelled', Ticket_Booking::validate_date( $id, $target )->get_error_code() );
		}
	}

	/** 保存失敗と残数不足では状態・増減・通知を巻き戻す。 */
	public function test_update_return_rollback(): void {
		$this->grant( 1 );
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		$notified = 0;
		$listener = static function () use ( &$notified ) { ++$notified; };
		add_action( 'updated_post_meta', $listener );
		try {
			$result = Ticket_Booking::update( $this->member, $id, static function () use ( $id ) {
				update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
				return new WP_Error( 'save_failed' );
			} );
			$this->assertWPError( $result );
			$this->assertSame( 'pending', get_post_meta( $id, '_vkbm_booking_status', true ) );
			$this->assertFalse( Ticket_Booking::date_range( $id )['returned'] );
			$this->assertSame( 0, $notified );
		} finally { remove_action( 'updated_post_meta', $listener ); }
		$this->change_ticket_status( $id, 'cancelled' );
		$this->assertIsInt( $this->book() );
		$this->assertSame( 'ticket_empty', $this->change_ticket_status( $id, 'confirmed' )->get_error_code() );
		$this->assertSame( 'cancelled', get_post_meta( $id, '_vkbm_booking_status', true ) );
	}

	/** ゴミ箱の開始日時境界と復元での再消費を検証する。 */
	public function test_trash_ticket_boundaries(): void {
		$this->grant( 20 );
		$now = current_datetime();
		foreach ( array( array( 60, 'pending', true ), array( 0, 'confirmed', false ), array( -60, 'confirmed', false ), array( 60, 'no_show', false ), array( 60, 'cancelled', true ) ) as list( $offset, $status, $returned ) ) {
			$id = $this->book();
			$this->ticket_booking_fields( $id );
			$this->change_ticket_status( $id, $status );
			update_post_meta( $id, '_vkbm_booking_service_start', $now->modify( $offset . ' seconds' )->format( 'Y-m-d H:i:s' ) );
			$this->assertInstanceOf( WP_Post::class, wp_trash_post( $id ) );
			$this->assertSame( $returned, Ticket_Booking::date_range( $id )['returned'] );
			$rules = get_post_meta( $this->type, Ticket_Types::META_KEY, true );
			update_post_meta( $this->type, Ticket_Types::META_KEY, array_merge( $rules, array( 'menu_ids' => array() ) ) );
			$this->assertInstanceOf( WP_Post::class, wp_untrash_post( $id ) );
			$this->assertSame( 'publish', get_post_status( $id ) );
			update_post_meta( $this->type, Ticket_Types::META_KEY, $rules );
			$this->assertSame( 'cancelled' === $status, Ticket_Booking::date_range( $id )['returned'] );
		}
	}

	/** 会員キャンセルと無断キャンセル拒否を同じ入口で検証する。 */
	public function test_customer_ticket_cancellation(): void {
		$settings_key = \VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY;
		$original = get_option( $settings_key );
		update_option( $settings_key, array_merge( is_array( $original ) ? $original : array(), array( 'provider_booking_cancel_mode' => 'hours', 'provider_booking_cancel_deadline_hours' => 0 ) ) );
		$this->grant( 10 );
		$service = new \VKBookingManager\Bookings\Booking_Customer_Cancellation( new \VKBookingManager\ProviderSettings\Settings_Repository() );
		try {
			foreach ( array( 'pending', 'confirmed', 'no_show' ) as $status ) {
				$id = $this->book();
				$this->ticket_booking_fields( $id );
				update_post_meta( $id, '_vkbm_booking_service_start', current_datetime()->modify( '+3 days' )->format( 'Y-m-d H:i:s' ) );
				update_post_meta( $id, '_vkbm_booking_status', $status );
				$result = $service->cancel( $id );
				if ( 'no_show' === $status ) {
					$this->assertSame( 'ticket_no_show', $result->get_error_code() );
					$this->assertSame( 403, $result->get_error_data()['status'] );
					$this->assertFalse( Ticket_Booking::date_range( $id )['returned'] );
				} else {
					$this->assertTrue( $result );
					$this->assertTrue( Ticket_Booking::date_range( $id )['returned'] );
					$this->assertTrue( $service->cancel( $id ) );
				}
			}
		} finally { update_option( $settings_key, $original ); }
	}

	/** 無制限の月またぎ後も元の月に増減ゼロで返却し、新規消費を記録する。 */
	public function test_unlimited_return_and_original_month(): void {
		global $wpdb;
		$grant = $this->grant( null, 'monthly' );
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		$month = Ticket_Booking::usage( $id )['target_month'];
		$target = current_datetime()->modify( 'first day of next month' )->format( 'Y-m-d' );
		$this->assertTrue( Ticket_Booking::validate_date( $id, $target ) );
		update_post_meta( $id, '_vkbm_booking_service_start', $target . ' 10:00:00' );
		$this->assertSame( $id, $this->change_ticket_status( $id, 'cancelled' ) );
		$this->assertSame( 'consume', Ticket_Booking::status_effect( $id, 'confirmed' )['effect'] );
		$this->assertSame( $id, $this->change_ticket_status( $id, 'confirmed' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT kind, delta, target_month FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d AND kind IN ('consume','return') ORDER BY id", $grant ), ARRAY_A );
		$this->assertSame( array( 'consume', 'return', 'consume' ), array_column( $rows, 'kind' ) );
		$this->assertSame( array( '0', '0', '0' ), array_column( $rows, 'delta' ) );
		$this->assertSame( array( $month, $month, $month ), array_column( $rows, 'target_month' ) );
	}

	/** 直接の投稿状態変更と復元失敗でも、残数とゴミ箱状態を一緒に保つ。 */
	public function test_direct_trash_restore(): void {
		$this->grant( 1 );
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		update_post_meta( $id, '_vkbm_booking_service_start', current_datetime()->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'trash' ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertTrue( Ticket_Booking::date_range( $id )['returned'] );
		$other = $this->book();
		$this->assertIsInt( $other );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertTrue( Ticket_Booking::date_range( $id )['returned'] );
		$this->change_ticket_status( $other, 'cancelled' );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertFalse( Ticket_Booking::date_range( $id )['returned'] );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'trash' ) );
		$this->assertTrue( Ticket_Booking::date_range( $id )['returned'] );
		wp_publish_post( $id );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertFalse( Ticket_Booking::date_range( $id )['returned'] );

		wp_delete_post( $id, true );
		$record = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$this->assertSame( 0, Ticket_Grants::balance( $record, $this->day )['remaining'] );
	}

	/** 一意制約と保存失敗が返却の重複・片側保存を防ぐ。 */
	public function test_return_unique_and_storage_failure(): void {
		global $wpdb;
		$this->grant( 1 );
		$id = $this->book();
		$usage = Ticket_Booking::usage( $id );
		$block = static function ( $sql ) {
			return false !== strpos( $sql, 'INSERT INTO' ) && false !== strpos( $sql, 'vkbm_ticket_movements' ) ? 'INSERT INTO vkbm_missing_ticket_table VALUES (1)' : $sql;
		};
		$previous = $wpdb->suppress_errors( true );
		add_filter( 'query', $block );
		try {
			$this->assertSame( 'ticket_storage', $this->change_ticket_status( $id, 'cancelled' )->get_error_code() );
			$this->assertSame( 'pending', get_post_meta( $id, '_vkbm_booking_status', true ) );
		} finally { remove_filter( 'query', $block ); $wpdb->suppress_errors( $previous ); }
		$this->assertSame( $id, $this->change_ticket_status( $id, 'cancelled' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vkbm_ticket_movements WHERE reverses_id = %d", $usage['id'] ), ARRAY_A );
		unset( $row['id'] );
		$row['operation_id'] = wp_generate_uuid4();
		$previous = $wpdb->suppress_errors( true );
		try { $this->assertFalse( $wpdb->insert( $wpdb->prefix . 'vkbm_ticket_movements', $row ) ); }
		finally { $wpdb->suppress_errors( $previous ); }
	}

	/** @title 保存前の案内は返却・再消費・日付制限と受け放題を区別する */
	public function test_ticket_edit_guidance(): void {
		global $wpdb;
		$guard = \VKBookingManager\Tickets\Ticket_Staff_Booking::class;
		$grant = $this->grant();
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		$this->assertFalse( $guard::date_settings( $id )['readonly'] );
		$this->assertStringContainsString( 'One use will be returned', $guard::status_messages( $id )['cancelled'] );
		$this->assertStringContainsString( 'will not be returned', $guard::status_messages( $id )['no_show'] );
		$this->change_ticket_status( $id, 'cancelled' );
		$this->assertStringContainsString( 'original ticket', $guard::status_messages( $id )['confirmed'] );
		$this->assertSame( '', $guard::date_settings( $id )['min'] );
		$this->assertTrue( $guard::date_settings( $id )['readonly'] );
		$this->assertStringContainsString( 'has been returned', Ticket_Booking::return_message( $id, true ) );
		$this->assertSame( 'Ticket used: Course (1 use returned)', Ticket_Booking::notification_label( $id ) );
		$guard::queue_success( $id, 'return' );
		$this->assertStringContainsString( 'has been returned', get_transient( 'vkbm_ticket_success_' . get_current_user_id() )[ $id ] );
		$this->assertSame( $id, $this->change_ticket_status( $id, 'no_show' ) );
		$guard::queue_success( $id, 'none' );
		$this->assertSame( 'Used ticket uses will not be returned.', get_transient( 'vkbm_ticket_success_' . get_current_user_id() )[ $id ] );
		$this->assertTrue( $guard::date_settings( $id )['readonly'] );
		$this->assertSame( 'ticket_returned', $guard::guard( $id, $this->member, $this->menu, '2099-01-01', 1, 'confirmed' )->get_error_code() );
		$this->change_ticket_status( $id, 'confirmed' );
		// 現在の範囲外になった保存済み日付では、メモ保存を入力検証で止めない。
		$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'ends_on' => '2000-01-01' ), array( 'id' => $grant ) );
		$this->assertSame( '', $guard::date_settings( $id )['max'] );
		$this->assertStringContainsString( 'no longer available', Ticket_Booking::return_message( $id ) );
		$this->change_ticket_status( $id, 'cancelled' );
		$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'cancelled_at' => current_time( 'mysql', true ) ), array( 'id' => $grant ) );
		$this->assertStringContainsString( 'cancelled', $guard::date_settings( $id )['description'] );
		$this->assertSame( 'Ticket used: Course', Ticket_Booking::notification_label( $id ) );
		// 受け放題とチケット不要には回数の案内を出さない。
		$this->grant( null );
		$unlimited = $this->book();
		$this->assertSame( array(), $guard::status_messages( $unlimited ) );
		$this->assertSame( '', Ticket_Booking::return_message( $unlimited ) );
		$this->assertSame( 'Ticket used: Course', Ticket_Booking::notification_label( $unlimited ) );
		$this->assertSame( array(), $guard::date_settings( 0 ) );
	}

	/** @title チケット返却の説明は本人の予約だけに返す */
	public function test_member_return_guidance_privacy(): void {
		$this->day = current_datetime()->modify( '+3 days' )->format( 'Y-m-d' );
		$this->grant();
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		$controller = new \VKBookingManager\Bookings\My_Bookings_Controller( new \VKBookingManager\ProviderSettings\Settings_Repository() );
		wp_set_current_user( $this->member );
		$items = $controller->get_bookings( new WP_REST_Request( 'GET', '/vkbm/v1/my-bookings' ) )->get_data();
		$this->assertStringContainsString( 'Course', array_column( $items, null, 'id' )[ $id ]['ticket_return_message'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$items = $controller->get_bookings( new WP_REST_Request( 'GET', '/vkbm/v1/my-bookings' ) )->get_data();
		$this->assertNotContains( $id, array_column( $items, 'id' ) );
	}

	/** @title 再消費では今日でなく予約日を現在の付与期間と照合する */
	public function test_reconsume_current_grant_range(): void {
		global $wpdb;
		foreach ( array( 'confirmed', 'no_show', 'trash' ) as $route ) {
			foreach ( array( 'starts_on', 'ends_on', 'past' ) as $boundary ) {
				$this->day = '2028-02-10';
				$grant = $this->grant( 1, 'once', '2028-02-01', '2028-02-29' );
				$id = $this->book();
				$this->ticket_booking_fields( $id );
				if ( 'trash' === $route ) {
					wp_trash_post( $id );
				} else {
					$this->change_ticket_status( $id, 'cancelled' );
				}
				$changes = 'starts_on' === $boundary ? array( 'starts_on' => '2028-02-11' ) : array( 'ends_on' => '2028-02-09' );
				if ( 'past' === $boundary ) {
					// 今日には期限切れでも予約日が範囲内なら訂正できる。
					update_post_meta( $id, '_vkbm_booking_service_start', '2020-02-10 10:00:00' );
					update_post_meta( $id, '_vkbm_booking_service_end', '2020-02-10 11:00:00' );
					$changes = array( 'starts_on' => '2020-02-01', 'ends_on' => '2020-02-29' );
				}
				$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', $changes, array( 'id' => $grant ) );
				$result = 'trash' === $route ? wp_untrash_post( $id ) : $this->change_ticket_status( $id, $route );
				if ( 'past' === $boundary ) {
					$this->assertNotFalse( $result );
					$this->assertFalse( is_wp_error( $result ) );
					$this->assertFalse( Ticket_Booking::date_range( $id )['returned'] );
				} else {
					if ( 'trash' !== $route ) {
						$this->assertSame( 'starts_on' === $boundary ? 'ticket_not_started' : 'ticket_expired', $result->get_error_code() );
					}
					$this->assertTrue( Ticket_Booking::date_range( $id )['returned'] );
					$this->assertSame( 'trash' === $route ? 'trash' : 'publish', get_post_status( $id ) );
				}
			}
		}
	}

	/** @title 担当なしの既存予約もキャンセルから訂正できる */
	public function test_reconsume_unassigned_booking(): void {
		$this->grant();
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		delete_post_meta( $id, '_vkbm_booking_resource_id' );
		$this->change_ticket_status( $id, 'cancelled' );
		$this->assertSame( $id, $this->change_ticket_status( $id, 'confirmed' ) );
	}

	/** @title ゴミ箱保存失敗は理由を通知し一件・一括の成功件数から除く */
	public function test_trash_failure_notice_and_counts(): void {
		global $pagenow;
		$old_page = $pagenow;
		$original = $_REQUEST;
		set_current_screen( 'edit-vkbm_booking' );
		$pagenow = 'edit.php';
		$this->grant( 3 );
		try {
			foreach ( array( 1, 2 ) as $count ) {
				$ids = array();
				for ( $i = 0; $i < $count; ++$i ) {
					$id = $this->book();
					$this->ticket_booking_fields( $id );
					update_post_meta( $id, '_vkbm_booking_service_start', current_datetime()->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) );
					$ids[] = $id;
				}
				$_REQUEST = array( 'action' => 'trash', 'post' => $ids );
				$lock = '_transient_vkbm_booking_mutex_staff_' . get_post_meta( $id, '_vkbm_booking_resource_id', true );
				add_option( $lock, 'held|' . time(), '', false );
				try {
					foreach ( $ids as $id ) {
						$staff_lock = '_transient_vkbm_booking_mutex_staff_' . get_post_meta( $id, '_vkbm_booking_resource_id', true );
						add_option( $staff_lock, 'held|' . time(), '', false );
						$this->assertNotFalse( wp_trash_post( $id ) );
						delete_option( $staff_lock );
						$this->assertSame( 'publish', get_post_status( $id ) );
					}
				} finally { delete_option( $lock ); }
				$url = apply_filters( 'wp_redirect', admin_url( 'edit.php?trashed=' . $count . '&ids=' . implode( ',', $ids ) ), 302 );
				$this->assertStringNotContainsString( 'trashed=', $url );
				$messages = get_transient( 'vkbm_ticket_edit_error_' . get_current_user_id() );
				foreach ( $ids as $id ) {
					$this->assertStringContainsString( 'original location', $messages[ $id ] );
					$this->assertStringContainsString( 'Another booking', $messages[ $id ] );
				}
			}
		} finally { $_REQUEST = $original; $pagenow = $old_page; set_current_screen( 'front' ); }
	}

	/**
	 * @title #1362 チケット予約も共通の占有終了の保持・移送規則を使う。
	 *
	 * @return void
	 */
	public function test_save_post_buffer(): void {
		$this->grant( 30 );
		$other_menu = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu', 'post_status' => 'publish' ) );
		$original = $_POST;
		// 空・不正値・メニュー変更と、正常な移送の対照を並べる。
		$cases = array(
			'通常の移送' => array( false, '10:00', '11:00:00', '11:30:00', false, '10:30:00' ),
			'終了時間が空' => array( false, '', '11:00:00', '11:30:00', false, '' ),
			'終了時間が不正' => array( false, 'invalid', '11:00:00', '11:30:00', false, '' ),
			'メニュー変更' => array( false, '10:00', '11:00:00', '11:30:00', true, '10:00:00' ),
			'保存済み終了が空' => array( false, '10:00', '', '11:30:00', false, '10:00:00' ),
			'保存済み総終了が空' => array( false, '10:00', '11:00:00', '', false, '10:00:00' ),
			'保存済み終了が不正' => array( false, '10:00', '0000-invalid', '11:30:00', false, '10:00:00' ),
			'保存済み総終了が不正' => array( false, '10:00', '11:00:00', 'zzz-invalid', false, '10:00:00' ),
			'消費済みの通常の移送' => array( true, '10:00', '11:00:00', '11:30:00', false, '10:30:00' ),
			'消費済みの終了時間が空' => array( true, '', '11:00:00', '11:30:00', false, '' ),
		);
		try {
			foreach ( $cases as $label => list( $consumed, $end_time, $saved_end, $saved_total_end, $change_menu, $expected ) ) {
				$_POST = array();
				// チケット必須化前の未消費予約でもメニューを変更できる経路を通す。
				$id = $consumed ? $this->book() : self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $this->member ) );
				$this->ticket_booking_fields( $id );
				update_post_meta( $id, '_vkbm_booking_status', 'pending' );
				update_post_meta( $id, '_vkbm_booking_service_end', '' === $saved_end ? '' : $this->day . ' ' . $saved_end );
				update_post_meta( $id, '_vkbm_booking_total_end', '' === $saved_total_end ? '' : $this->day . ' ' . $saved_total_end );
				$menu = $change_menu ? $other_menu : $this->menu;
				$_POST = array(
					'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
					'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '09:00', 'end_time' => $end_time, 'service_id' => $this->menu, 'allow_service_change' => '1', 'service_id_select' => $menu, 'resource_id' => get_post_meta( $id, '_vkbm_booking_resource_id', true ), 'author_id' => $this->member, 'guests' => 1, 'status' => 'pending', 'expected_status' => 'pending' ),
				);
				wp_update_post( array( 'ID' => $id ) );
				$this->assertSame( (string) $menu, get_post_meta( $id, '_vkbm_booking_service_id', true ), $label );
				$this->assertSame( '' === $expected ? '' : $this->day . ' ' . $expected, get_post_meta( $id, '_vkbm_booking_total_end', true ), $label );
				if ( '' === $expected ) {
					$this->assertFalse( metadata_exists( 'post', $id, '_vkbm_booking_total_end' ), $label );
				}
			}
		} finally {
			$_POST = $original;
		}
	}

	/** @title #1342 バッファだけが重なる状態復帰とゴミ箱復元は回数も状態も保持する */
	public function test_reconcile_buffer_conflict(): void {
		global $wpdb;
		$this->day = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' );
		$this->grant( 30 );
		$settings = get_option( 'vkbm_provider_settings' );
		$original = $_POST;
		try {
			foreach ( array( 'status', 'trash', 'form' ) as $route ) {
				foreach ( array( false, true ) as $overlap ) {
					foreach ( array( false, true ) as $allow ) {
						$_POST = array();
						update_option( 'vkbm_provider_settings', array_merge( (array) $settings, array( 'provider_allow_staff_overlap_admin' => $allow ) ) );
						$id = $this->book();
						$this->ticket_booking_fields( $id );
						update_post_meta( $id, '_vkbm_booking_total_end', $this->day . ' 11:30:00' );
						if ( 'trash' === $route ) {
							wp_trash_post( $id );
						} else {
							$this->change_ticket_status( $id, 'cancelled' );
						}
						$before = Ticket_Booking::snapshot( $id );
						$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements" );
						// 編集保存は時間を早める。古い11:30ではなく新しい10:30までを判定する。
						$other_start = 'form' === $route ? ( $overlap ? '10:00:00' : '10:30:00' ) : ( $overlap ? '11:00:00' : '11:30:00' );
						$other = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
						foreach ( array( 'resource_id' => get_post_meta( $id, '_vkbm_booking_resource_id', true ), 'service_id' => $this->menu, 'service_start' => $this->day . ' ' . $other_start, 'service_end' => $this->day . ' 12:00:00', 'total_end' => $this->day . ' 12:00:00', 'status' => 'confirmed', 'guests' => 1 ) as $key => $value ) {
							update_post_meta( $other, '_vkbm_booking_' . $key, $value );
						}
						if ( 'trash' === $route ) {
							wp_untrash_post( $id );
						} elseif ( 'form' === $route ) {
							$_POST = array(
								'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
								'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '09:00', 'end_time' => '10:00', 'service_id' => $this->menu, 'resource_id' => get_post_meta( $id, '_vkbm_booking_resource_id', true ), 'author_id' => $this->member, 'guests' => 1, 'status' => 'confirmed', 'expected_status' => 'cancelled' ),
							);
							wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
						} else {
							$this->change_ticket_status( $id, 'confirmed' );
						}
						$denied = $overlap && ! $allow;
						$label = "$route/overlap=$overlap/allow=$allow";
						$this->assertSame( $denied, Ticket_Booking::date_range( $id )['returned'], $label );
						$this->assertSame( $count + ( $denied ? 0 : 1 ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements" ), $label );
						if ( $denied ) {
							$this->assertSame( $before, Ticket_Booking::snapshot( $id ), $label );
						} else {
							$this->assertSame( 'publish', get_post_status( $id ), $label );
							$this->assertSame( 'status' === $route || 'form' === $route ? 'confirmed' : 'pending', get_post_meta( $id, '_vkbm_booking_status', true ), $label );
							$this->assertSame( $this->day . ( 'form' === $route ? ' 10:30:00' : ' 11:30:00' ), get_post_meta( $id, '_vkbm_booking_total_end', true ), $label );
						}
					}
				}
			}
		} finally {
			$_POST = $original;
			update_option( 'vkbm_provider_settings', $settings );
		}
	}

	/** 有効状態への復帰では、担当者の重複と取り消し済み付与を拒否する。 */
	public function test_restore_ticket_conflict_and_cancelled_grant(): void {
		global $wpdb;
		$grant = $this->grant( 1 );
		$id = $this->book();
		$this->ticket_booking_fields( $id );
		$this->change_ticket_status( $id, 'cancelled' );
		$other = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
		foreach ( array( 'resource_id', 'service_id', 'service_start', 'service_end' ) as $key ) {
			update_post_meta( $other, '_vkbm_booking_' . $key, get_post_meta( $id, '_vkbm_booking_' . $key, true ) );
		}
		update_post_meta( $other, '_vkbm_booking_total_end', $this->day . ' 11:00:00' );
		update_post_meta( $other, '_vkbm_booking_status', 'confirmed' );
		$this->assertSame( 'staff_conflict', $this->change_ticket_status( $id, 'confirmed' )->get_error_code() );
		$this->assertTrue( Ticket_Booking::date_range( $id )['returned'] );
		$settings = get_option( 'vkbm_provider_settings' );
		update_option( 'vkbm_provider_settings', array_merge( (array) $settings, array( 'provider_allow_staff_overlap_admin' => true ) ) );
		try {
			$this->assertSame( $id, $this->change_ticket_status( $id, 'confirmed' ) );
			$this->change_ticket_status( $id, 'cancelled' );
		} finally { update_option( 'vkbm_provider_settings', $settings ); }
		$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'cancelled_at' => current_time( 'mysql', true ) ), array( 'id' => $grant ) );
		$this->assertSame( 'ticket_cancelled', $this->change_ticket_status( $id, 'no_show' )->get_error_code() );
	}

	/** 期限切れへの返却と、書き出し・匿名化・会員削除は返却行も扱う。 */
	public function test_return_lifecycle(): void {
		global $wpdb;
		$grant = $this->grant( 1, 'once', $this->day, $this->day );
		$id = $this->book();
		$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'ends_on' => '2020-01-01' ), array( 'id' => $grant ) );
		$this->assertSame( $id, $this->change_ticket_status( $id, 'cancelled' ) );
		$record = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$this->assertSame( array( 'added' => 0, 'used' => 0 ), Ticket_Grants::breakdown( $record, $this->day ) );
		$this->assertSame( 1, Ticket_Grants::balance( $record, $this->day )['remaining'] );
		$lifecycle = new \VKBookingManager\Tickets\Ticket_Lifecycle();
		$export = $lifecycle->export( get_userdata( $this->member )->user_email );
		$this->assertCount( 2, $export['data'] );
		$this->assertStringContainsString( Ticket_Grants::operation_label( 'return', 'Course' ), wp_json_encode( $export ) );
		$lifecycle->detach_booking( $id );
		$this->assertSame( '2', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d AND booking_id IS NULL", $grant ) ) );
		$this->assertTrue( $lifecycle->delete_member( $this->member ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d", $grant ) ) );
	}

	/** 月2回と翌月、二重送信を確かめる。 */
	public function test_monthly_consumption_and_retry(): void {
		$grant = $this->grant();
		$key = wp_generate_uuid4();
		$id = $this->book( $key );
		$this->assertIsInt( $id );
		$this->assertSame( $id, $this->book( $key ) );
		$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		$this->assertSame( 'Course', Ticket_Booking::usage( $id )['name'] );
		$this->assertSame( array(), Ticket_Booking::usage( 0 ) );
		$this->assertSame( $id, $this->book( null, static function () use ( $id ) { return $id; } ) );
		$this->assertIsInt( $this->book() );
		$this->assertSame( 'ticket_empty', $this->book()->get_error_code() );
		$next = current_datetime()->modify( 'first day of next month' )->format( 'Y-m-d' );
		$this->assertSame( 1, Ticket_Booking::select( $this->member, $this->menu, $next )['remaining'] );
		$record = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$this->assertSame( array( 'added' => 0, 'used' => 2 ), Ticket_Grants::breakdown( $record, $this->day ) );
	}

	/** 登録済み・付与停止・下書き・ゴミ箱の判定。 */
	public function test_required_type_states(): void {
		$this->assertSame( array( $this->type ), Ticket_Types::required_types( $this->menu ) );
		update_post_meta( $this->type, '_vkbm_ticket_stopped', '1' );
		$this->assertSame( array( $this->type ), Ticket_Types::required_types( $this->menu ) );
		foreach ( array( 'draft', 'trash' ) as $state ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => $state ), array( 'ID' => $this->type ) );
			clean_post_cache( $this->type );
			wp_cache_delete( 'vkbm_ticket_type', 'counts' );
			$this->assertSame( array(), Ticket_Types::required_types( $this->menu ) );
		}
	}

	/** 期限当日・翌日、開始前、ゲストと複数人を区別する。 */
	public function test_date_and_identity_errors(): void {
		$this->assertSame( 'ticket_login_required', Ticket_Booking::select( 0, $this->menu, $this->day )->get_error_code() );
		$this->assertSame( 'ticket_no_ticket', Ticket_Booking::select( $this->member, $this->menu, $this->day )->get_error_code() );
		$this->grant( 10, 'once', $this->day, $this->day );
		$this->assertSame( 9, Ticket_Booking::select( $this->member, $this->menu, $this->day )['remaining'] );
		$tomorrow = Ticket_Grants::date( $this->day )->modify( '+1 day' )->format( 'Y-m-d' );
		$yesterday = Ticket_Grants::date( $this->day )->modify( '-1 day' )->format( 'Y-m-d' );
		$this->assertSame( 'ticket_expired', Ticket_Booking::select( $this->member, $this->menu, $tomorrow )->get_error_code() );
		$error = Ticket_Booking::select( $this->member, $this->menu, $yesterday );
		$this->assertSame( 'ticket_not_started', $error->get_error_code() );
		$this->assertSame( $this->day, $error->get_error_data()['starts_on'] );
		$this->assertSame( 'ticket_guests', Ticket_Booking::select( $this->member, $this->menu, $this->day, 2 )->get_error_code() );
	}

	/** 無制限、期限、付与順の優先。 */
	public function test_selection_priority(): void {
		$first = $this->grant( 2, 'once', $this->day, '2098-01-01' );
		$soon = $this->grant( 2, 'once', $this->day, '2097-01-01' );
		$this->assertSame( $soon, (int) Ticket_Booking::select( $this->member, $this->menu, $this->day )['grant']['id'] );
		$unlimited = $this->grant( null, 'once', $this->day, '2099-01-01' );
		$this->assertSame( $unlimited, (int) Ticket_Booking::select( $this->member, $this->menu, $this->day )['grant']['id'] );
		$this->assertIsInt( $this->book() );
		$this->assertNull( Ticket_Booking::select( $this->member, $this->menu, $this->day )['remaining'] );
	}

	/** 消費挿入の失敗で投稿・メタ・通知を残さない。 */
	public function test_failed_consumption_rolls_back_and_defers_hooks(): void {
		$this->grant();
		$id = 0;
		$called = 0;
		$notice = static function () use ( &$called ) { ++$called; };
		$failure = static function ( $sql ) { return str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'vkbm_ticket_movements' ) ? 'INVALID TICKET SQL' : $sql; };
		add_action( 'save_post_vkbm_booking', $notice );
		add_filter( 'query', $failure, 99 );
		global $wpdb;
		$wpdb->suppress_errors( true );
		try {
			$result = $this->book( null, function () use ( &$id ) {
				$id = wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
				update_post_meta( $id, 'test', 'cached' );
				return $id;
			} );
			$this->assertSame( 'ticket_storage', $result->get_error_code() );
			$this->assertNull( get_post( $id ) );
			$this->assertSame( '', get_post_meta( $id, 'test', true ) );
			$this->assertSame( 0, $called );
		} finally {
			remove_filter( 'query', $failure, 99 );
			remove_action( 'save_post_vkbm_booking', $notice );
			$wpdb->suppress_errors( false );
		}
		$this->assertIsInt( $this->book() );
	}

	/** 移行失敗は対象予約だけを止める。 */
	public function test_schema_failure_is_scoped(): void {
		update_option( 'vkbm_ticket_schema', '1' );
		$this->assertTrue( Ticket_Store::has_records_schema() );
		$this->assertFalse( Ticket_Store::ready() );
		$this->assertSame( 'ticket_storage', Ticket_Booking::select( $this->member, $this->menu, $this->day )->get_error_code() );
		$this->assertSame( array(), Ticket_Booking::select( $this->member, $this->menu + 10000, $this->day ) );
	}

	/** 本人の状況はキャッシュさせず、任意の会員IDは使わない。 */
	public function test_status_privacy(): void {
		$this->grant();
		$request = new WP_REST_Request( 'GET', '/vkbm/v1/ticket-status' );
		$request['menu_id'] = $this->menu;
		$request['user_id'] = $this->member;
		wp_set_current_user( $this->member );
		$response = ( new Ticket_Status_Controller() )->status( $request );
		$this->assertSame( 1, $response->get_data()['remaining_after'] );
		$this->assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] );
		wp_set_current_user( 0 );
		$this->assertSame( 'ticket_login_required', ( new Ticket_Status_Controller() )->status( $request )->get_data()['code'] );
	}
	/** 独立接続の同時申し込みで残り1回を超えない。 */
	public function test_independent_connections_last_use(): void {
		global $wpdb;
		$primary = $wpdb;
		$admin = get_current_user_id();
		$grant = $this->grant( 1 );
		// 別接続から同じ会員を参照できるよう、準備だけを確定する。
		remove_filter( 'query', array( $this, 'transaction_query' ) );
		$primary->query( 'COMMIT' );
		$second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$second->set_prefix( $primary->prefix );
		$second->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$second->suppress_errors( true );
		$competing = null;
		try {
			$id = $this->book( null, function () use ( $primary, $second, &$competing ) {
				global $wpdb;
				try {
					$wpdb = $second;
					$competing = $this->book();
				} finally {
					$wpdb = $primary;
				}
				return wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $this->member ) );
			} );
			$this->assertSame( 'ticket_storage', $competing->get_error_code() );
			$this->assertIsInt( $id );
			$wpdb = $second;
			$this->assertSame( 'ticket_empty', $this->book()->get_error_code() );
		} finally {
			$wpdb = $primary;
			$second->close();
			if ( isset( $id ) && is_int( $id ) ) {
				wp_delete_post( $id, true );
			}
			$primary->delete( $primary->prefix . 'vkbm_ticket_movements', array( 'grant_id' => $grant ) );
			$primary->delete( $primary->prefix . 'vkbm_ticket_grants', array( 'id' => $grant ) );
			wp_delete_post( $this->type, true );
			wp_delete_post( $this->menu, true );
			wp_delete_user( $this->member );
			wp_set_current_user( 0 );
			wp_delete_user( $admin );
			$primary->query( 'START TRANSACTION' );
			add_filter( 'query', array( $this, 'transaction_query' ) );
		}
	}

	/** チケット使用の印は通常メニューの予約上限から双方向に除く。 */
	public function test_limit_excludes_used_booking(): void {
		$this->grant();
		$id = $this->book();
		update_post_meta( $id, \VKBookingManager\Bookings\Booking_Overlap::META_START, '2099-01-01 10:00:00' );
		$this->assertSame( 0, \VKBookingManager\Bookings\Customer_Booking_Limit::count_upcoming_for_member( $this->member ) );
		delete_post_meta( $id, Ticket_Booking::META_USED );
		$this->assertSame( 1, \VKBookingManager\Bookings\Customer_Booking_Limit::count_upcoming_for_member( $this->member ) );
	}

	/** 消費の書き出し・匿名化は残数を変えず、追加取消は負残数を拒む。 */
	public function test_consumption_lifecycle_and_reversal(): void {
		global $wpdb;
		$grant = $this->grant( 0 );
		$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_movements', array( 'grant_id' => $grant, 'kind' => 'add', 'delta' => 1, 'target_month' => substr( $this->day, 0, 7 ), 'operation_id' => wp_generate_uuid4(), 'memo' => '', 'actor_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ) ) );
		$id = $this->book();
		$record = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$addition = array_values( array_filter( $record['movements'], static function ( $row ) { return 'add' === $row['kind']; } ) )[0];
		$this->assertFalse( Ticket_Grants::can_reverse( $record, $addition ) );
		$error = ( new Ticket_Grants() )->write( $this->member, 'reverse', array( 'grant_id' => $grant, 'movement_id' => $addition['id'] ), wp_generate_uuid4() );
		$this->assertSame( __( 'These additional uses have already been used.', 'vk-booking-manager' ), $error->get_error_message() );
		$handler = new \VKBookingManager\Tickets\Ticket_Lifecycle();
		$export = $handler->export( get_userdata( $this->member )->user_email );
		$this->assertStringContainsString( Ticket_Grants::operation_label( 'consume', 'Course' ), wp_json_encode( $export, JSON_UNESCAPED_UNICODE ) );
		$handler->detach_booking( $id );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT booking_id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id = %d AND kind = 'consume'", $grant ) ) );
		$this->assertSame( 0, Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day )['remaining'] );
	}

	/** 取引中の再接続を止め、保存アクションを確定後に1度だけ実行する。 */
	public function test_actions_are_deferred_and_connection_retry_restored(): void {
		global $wpdb;
		$before = $wpdb->reconnect_retries;
		$this->grant();
		$called = 0;
		$listener = function ( $id ) use ( &$called, $before, $wpdb ) {
			++$called;
			$this->assertSame( $before, $wpdb->reconnect_retries );
			$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		};
		add_action( 'save_post_vkbm_booking', $listener );
		$key = wp_generate_uuid4();
		try {
			$id = $this->book( $key, function () use ( $wpdb ) {
				$this->assertSame( 0, $wpdb->reconnect_retries );
				return wp_insert_post( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) );
			} );
			$this->assertIsInt( $id );
			$this->assertSame( $id, $this->book( $key ) );
			$this->assertSame( 1, $called );
		} finally {
			remove_action( 'save_post_vkbm_booking', $listener );
		}
		$this->assertSame( $before, $wpdb->reconnect_retries );
	}

	/** @title 複数の無効な付与では最も利用しやすい期間を案内する */
	public function test_invalid_grant_guidance(): void {
		$this->grant( 2, 'once', '2020-01-01', '2020-12-31' );
		$this->grant( 2, 'once', '2021-01-01', '2021-12-31' );
		$error = Ticket_Booking::select( $this->member, $this->menu, $this->day );
		$this->assertSame( '2021-12-31', $error->get_error_data()['ends_on'] );
		$this->grant( 2, 'once', '2099-01-01', '2099-12-31' );
		$this->grant( 2, 'once', '2098-01-01', '2098-12-31' );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}vkbm_ticket_grants WHERE ends_on < '2022-01-01'" );
		$this->assertSame( '2098-01-01', Ticket_Booking::select( $this->member, $this->menu, $this->day )->get_error_data()['starts_on'] );
	}

	/** @title 管理保存は初回だけ消費し、旧予約の承認では消費しない */
	public function test_staff_save_and_locked_changes(): void {
		$this->grant( 4 );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_author' => $this->member ) );
		$save = function () use ( $id ) {
			update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
			update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 10:00:00' );
			update_post_meta( $id, '_vkbm_booking_guests', 1 );
			update_post_meta( $id, '_vkbm_booking_status', 'pending' );
			return $id;
		};
		$this->assertSame( $id, \VKBookingManager\Tickets\Ticket_Staff_Booking::save( $id, $this->member, $this->menu, $this->day, 1, 'pending', $save ) );
		$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		foreach ( array(
			array( $this->member, $this->menu, $this->day, 1, 'confirmed', true ),
			array( $this->member, $this->menu, $this->day, 1, 'cancelled', true ),
			array( $this->member, $this->menu, $this->day, 2, 'confirmed', false ),
			array( $this->member, $this->menu, '2099-01-01', 1, 'confirmed', false ),
			array( $this->member, 0, $this->day, 1, 'confirmed', false ),
			array( 0, $this->menu, $this->day, 1, 'confirmed', false ),
		) as $case ) {
			$expected = array_pop( $case );
			$this->assertSame( $expected, ! is_wp_error( \VKBookingManager\Tickets\Ticket_Staff_Booking::guard( $id, ...$case ) ) );
		}
		update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
		$this->assertTrue( \VKBookingManager\Tickets\Ticket_Staff_Booking::guard( $id, $this->member, $this->menu, $this->day, 1, 'confirmed' ) );
		$this->assertInstanceOf( WP_Post::class, wp_untrash_post( wp_trash_post( $id )->ID ) );
		delete_post_meta( $id, Ticket_Booking::META_USED );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		update_post_meta( $id, '_vkbm_booking_status', 'pending' );
		$this->assertSame( $id, \VKBookingManager\Tickets\Ticket_Staff_Booking::save( $id, $this->member, $this->menu, $this->day, 1, 'confirmed', $save ) );
		$this->assertSame( '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
	}

	/** @title 代理会員の未指定と検索権限を検証する */
	public function test_proxy_member_and_private_status(): void {
		$this->grant();
		$this->assertSame( $this->member, \VKBookingManager\Tickets\Ticket_Staff_Booking::proxy_member( $this->member ) );
		$this->assertWPError( \VKBookingManager\Tickets\Ticket_Staff_Booking::proxy_member( 0 ) );
		$request = new WP_REST_Request( 'GET' );
		$request['menu_id'] = $this->menu;
		$request['date'] = $this->day;
		$request['member_id'] = $this->member;
		$controller = new Ticket_Status_Controller();
		$this->assertSame( 200, $controller->status( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $controller->status( $request )->get_status() );
		$this->assertWPError( \VKBookingManager\Tickets\Ticket_Staff_Booking::proxy_member( $this->member ) );
	}

	/** @title 更新時のフックはコミット後だけ実行し、失敗時は保存値を戻す */
	public function test_update_hooks_are_deferred(): void {
		$this->grant( 4 );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'draft' ) );
		$inside = false;
		$calls = 0;
		$listener = function () use ( &$inside, &$calls ) { $this->assertFalse( $inside ); ++$calls; };
		add_action( 'edit_post', $listener );
		try {
			$result = $this->book( null, function () use ( $id, &$inside ) {
				$inside = true;
				wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
				$inside = false;
				return $id;
			} );
			$this->assertSame( $id, $result );
			$this->assertSame( 1, $calls );
			$this->assertWPError( $this->book( null, function () use ( $id ) { wp_update_post( array( 'ID' => $id, 'post_title' => 'rollback' ) ); throw new RuntimeException(); } ) );
			$this->assertSame( 1, $calls );
			$this->assertNotSame( 'rollback', get_post( $id )->post_title );
		} finally { remove_action( 'edit_post', $listener ); }
	}

	/** @title 終了確認後に対象が変わると保存せず、確定時だけ一度キャンセルする */
	public function test_grant_cancellation_preview_and_atomic_save(): void {
		$grant = $this->grant( 4 );
		$id = $this->book();
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		update_post_meta( $id, '_vkbm_booking_service_start', '2099-01-01 10:00:00' );
		$action = 'cancel';
		$rows = \VKBookingManager\Tickets\Ticket_Grant_Cancellation::reservations( $grant, $action );
		$this->assertCount( 1, $rows );
		$token = \VKBookingManager\Tickets\Ticket_Grant_Cancellation::token( $grant, $action, $rows );
		$writer = new Ticket_Grants();
		$this->assertWPError( $writer->write( $this->member, $action, array( 'grant_id' => $grant, 'reservations_token' => 'changed' ), wp_generate_uuid4() ) );
		$this->assertSame( 'pending', get_post_meta( $id, '_vkbm_booking_status', true ) );
		$operation = wp_generate_uuid4();
		$input = array( 'grant_id' => $grant, 'reservations_token' => $token );
		$before_notifications = did_action( 'vkbm_booking_state_changed' );
		$result = $writer->write( $this->member, $action, $input, $operation );
		$this->assertIsInt( $result );
		$this->assertSame( 'cancelled', get_post_meta( $id, '_vkbm_booking_status', true ) );
		$this->assertSame( $result, $writer->write( $this->member, $action, $input, $operation ) );
		$this->assertSame( 1, did_action( 'vkbm_booking_state_changed' ) - $before_notifications );
		$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		$record = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$this->assertSame( 4, Ticket_Grants::balance( $record, $this->day )['remaining'] );
		$this->assertIsInt( $writer->write( $this->member, 'restore', array( 'grant_id' => $grant ), wp_generate_uuid4() ) );
		$record = ( new Ticket_Grants() )->for_users( array( $this->member ) )[0];
		$this->assertSame( 4, Ticket_Grants::balance( $record, $this->day )['remaining'] );

	}

	/** @title 予約IDは返却や再消費を記録できる通常索引である */
	public function test_booking_index_is_not_unique(): void {
		global $wpdb;
		$index = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->prefix}vkbm_ticket_movements WHERE Key_name = 'booking_id'", ARRAY_A );
		$this->assertSame( '1', (string) $index['Non_unique'] );
		$this->assertTrue( Ticket_Store::ready() );
	}

	/** シフト承認でも消費に失敗した公開予約の全項目を保持する。 */
	public function test_published_shift_approval_preserves_rejected_booking(): void {
		$this->grant( 2 );
		$original = $_POST;
		$request = $_REQUEST;
		$handler = static function () { return static function () { throw new WPDieException(); }; };
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $handler );
		try {
			foreach ( array( true, false ) as $balance ) {
				$_POST = array();
				$member = $balance ? $this->member : self::factory()->user->create( array( 'role' => 'subscriber' ) );
				$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $member ) );
				$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
				foreach ( array( 'service_id' => $this->menu, 'service_start' => $this->day . ' 10:00:00', 'service_end' => $this->day . ' 11:00:00', 'total_end' => $this->day . ' 11:00:00', 'resource_id' => $staff, 'status' => 'cancelled', 'guests' => 1 ) as $key => $value ) { update_post_meta( $id, '_vkbm_booking_' . $key, $value ); }
				$before = get_post( $id, ARRAY_A );
				$meta = get_post_meta( $id );
				$_REQUEST['nonce'] = wp_create_nonce( 'vkbm_confirm_booking' );
				$_POST['booking_id'] = $id;
				ob_start();
				try { ( new \VKBookingManager\Admin\Shift_Dashboard_Page( 'manage_options' ) )->ajax_confirm_booking(); } catch ( WPDieException $error ) { unset( $error ); }
				$result = json_decode( ob_get_clean(), true );
				$this->assertSame( $balance, $result['success'] );
				$this->assertSame( $before, get_post( $id, ARRAY_A ) );
				if ( $balance ) { $this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) ); }
				else { $this->assertSame( $meta, get_post_meta( $id ) ); }
			}
		} finally {
			$_POST = $original; $_REQUEST = $request;
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $handler );
		}
	}

	/** 復元したメニューで担当候補の再判定を行う。 */
	public function test_restored_menu_is_used_for_staff_candidates(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking' ) );
		$admin = new class() extends \VKBookingManager\Bookings\Booking_Admin {
			public int $checked_menu = 0;
			/**
			 * 判定に渡したメニューを記録する。
			 * @param int $post_id 予約。
			 * @param string $start_at 開始。
			 * @param string $end_at 終了。
			 * @param int $service_id メニュー。
			 * @param int $guests 人数。
			 * @param string $status 状態。
			 * @return array 競合担当。
			 */
			protected function get_staff_conflict_preview( int $post_id, string $start_at, string $end_at, int $service_id, int $guests, string $status ): array {
				$this->checked_menu = $service_id;
				return array( 'ids' => array(), 'buffer_ids' => array(), 'warning_ids' => array() );
			}
		};
		$original = $_POST;
		$handler = static function () { return static function () { throw new WPDieException(); }; };
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $handler );
		try {
			$_POST = array( 'nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'post_id' => $id, 'service_id' => $this->menu, 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00' );
			ob_start();
			try { $admin->ajax_conflicting_staff(); } catch ( WPDieException $error ) { unset( $error ); }
			$result = json_decode( ob_get_clean(), true );
			$this->assertTrue( $result['success'] );
			$this->assertSame( $this->menu, $admin->checked_menu );
		} finally {
			$_POST = $original;
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $handler );
		}
	}

	/** 入れ子の保存を公開の取り込みと投稿の保護が取り込まない。 */
	public function test_nested_save_skips_publication_capture(): void {
		$this->grant();
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_booking',
				'post_status' => 'publish',
				'post_author' => $this->member,
			)
		);
		update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
		update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
		$guard  = new \VKBookingManager\Tickets\Ticket_Staff_Booking();
		$result = $guard::save(
			$id,
			$this->member,
			$this->menu,
			$this->day,
			1,
			'pending',
			function () use ( $id, $guard ) {
				$this->assertTrue( $guard::is_saving( $id ) );
				$data                = get_post( $id, ARRAY_A );
				$data['post_status'] = 'future';
				$this->assertSame( $data, $guard->protect_author( $data, array( 'ID' => $id ) ) );
				$guard->capture_publication( 'future', 'draft', get_post( $id ) );
				$this->assertFalse( $guard::release_pending_publish( $id ) );
				return $id;
			}
		);
		$this->assertSame( $id, $result );
		$this->assertFalse( $guard::is_saving( $id ) );
	}

	/** クイック・一括編集でも公開済みの投稿全項目を保護する。 */
	public function test_published_quick_and_bulk_changes(): void {
		$this->grant( 10 );
		$original = $_POST;
		try {
			foreach ( array( 'quick', 'bulk' ) as $route ) {
				foreach ( array( 'author', 'future', 'used_future', 'used_author' ) as $change ) {
					foreach ( array( true, false ) as $allowed ) {
						$_POST      = array();
						$old_member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
						$id         = self::factory()->post->create(
							array(
								'post_type'   => 'vkbm_booking',
								'post_status' => 'publish',
								'post_author' => $old_member,
							)
						);
						$staff      = self::factory()->post->create(
							array(
								'post_type'   => 'vkbm_resource',
								'post_status' => 'publish',
							)
						);
						foreach ( array(
							'service_id'    => $this->menu,
							'service_start' => $this->day . ' 10:00:00',
							'service_end'   => $this->day . ' 11:00:00',
							'resource_id'   => $staff,
							'status'        => 'pending',
							'guests'        => 1,
						) as $key => $value ) {
							update_post_meta( $id, '_vkbm_booking_' . $key, $value ); }
						if ( in_array( $change, array( 'used_future', 'used_author' ), true ) ) {
							update_post_meta( $id, Ticket_Booking::META_USED, '1' ); }
						$before = get_post( $id, ARRAY_A );
						$meta   = get_post_meta( $id );
						$update = array(
							'ID'           => $id,
							'post_title'   => 'Changed title',
							'post_content' => 'Changed content',
							'post_author'  => $allowed ? $this->member : self::factory()->user->create( array( 'role' => 'subscriber' ) ),
						);
						if ( in_array( $change, array( 'future', 'used_future' ), true ) ) {
							$update += array(
								'post_status'   => 'future',
								'post_date'     => '2099-01-01 00:00:00',
								'post_date_gmt' => '2099-01-01 00:00:00',
								'edit_date'     => true,
							); }
						if ( 'quick' === $route ) {
							$_POST = array(
								'_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ),
								'vkbm_booking' => array( 'status' => 'pending' ),
							); }
						wp_update_post( $update );
						$this->assertSame( 'publish', get_post_status( $id ), $route . $change );
						if ( ! $allowed || 'author' !== $change ) {
							$this->assertSame( $before, get_post( $id, ARRAY_A ), $route . $change );
							$this->assertSame( $meta, get_post_meta( $id ), $route . $change );
						} else {
							$this->assertSame( $this->member, (int) get_post_field( 'post_author', $id ) );
							$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
						}
					}
				}
			}
		} finally {
			$_POST = $original; }
	}

	/** 変更チェックだけ送信された場合も保存済みメニューを使う。 */
	public function test_missing_service_selection_keeps_saved_menu(): void {
		$this->grant();
		$id    = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_booking',
				'post_status' => 'draft',
				'post_author' => $this->member,
			)
		);
		$staff = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_resource',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
		$original = $_POST;
		try {
			$_POST = array(
				'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
				'vkbm_booking'             => array(
					'allow_service_change' => 1,
					'service_id'           => $this->menu,
					'date'                 => $this->day,
					'start_time'           => '10:00',
					'end_time'             => '11:00',
					'resource_id'          => $staff,
					'author_id'            => $this->member,
					'guests'               => 1,
					'status'               => 'pending',
				),
			);
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
			$this->assertSame( $this->menu, (int) get_post_meta( $id, '_vkbm_booking_service_id', true ) );
			$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
			// 保存済みメニューのない新規予約では、本体の未選択の扱いを保つ。
			$submitted = $_POST;
			$_POST = array();
			$new_id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'auto-draft' ) );
			$_POST = $submitted;
			wp_update_post( array( 'ID' => $new_id, 'post_status' => 'publish' ) );
			$this->assertSame( 0, (int) get_post_meta( $new_id, '_vkbm_booking_service_id', true ) );
			$this->assertSame( '', get_post_meta( $new_id, Ticket_Booking::META_USED, true ) );

		} finally {
			$_POST = $original; }
	}

	/** 公開済みのフォーム保存を変更種別と残数で検証する。 */
	public function test_published_form_changes(): void {
		$this->grant( 20 );
		$original = $_POST;
		try {
			foreach ( array( 'author', 'date', 'menu', 'guests', 'reactivate', 'future', 'combined', 'lock', 'storage', 'invalid', 'conflict', 'used_future', 'cancelled_author', 'unassigned' ) as $change ) {
				foreach ( array( true, false ) as $allowed ) {
					$_POST = array();
					$id    = self::factory()->post->create(
						array(
							'post_type'   => 'vkbm_booking',
							'post_status' => 'publish',
							'post_author' => $this->member,
						)
					);
					$staff = self::factory()->post->create(
						array(
							'post_type'   => 'vkbm_resource',
							'post_status' => 'publish',
						)
					);
					$menu  = 'menu' === $change ? self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) ) : $this->menu;
					foreach ( array(
						'service_id'    => $menu,
						'service_start' => $this->day . ' 10:00:00',
						'service_end'   => $this->day . ' 11:00:00',
						'resource_id'   => $staff,
						'guests'        => 1,
						'status'        => in_array( $change, array( 'reactivate', 'cancelled_author' ), true ) ? 'cancelled' : 'pending',
						'note'          => 'before',
					) as $key => $value ) {
						update_post_meta( $id, '_vkbm_booking_' . $key, $value );
					}
					if ( 'used_future' === $change ) {
						update_post_meta( $id, Ticket_Booking::META_USED, '1' ); }
					$before = get_post( $id, ARRAY_A );
					$meta   = get_post_meta( $id );
					$input  = array(
						'date'        => $this->day,
						'start_time'  => '10:00',
						'end_time'    => '11:00',
						'service_id'  => $this->menu,
						'resource_id' => $staff,
						'author_id'   => $this->member,
						'guests'      => 1,
						'status'      => 'pending',
						'note'        => 'after',
						'customer'    => 'Member',
					);
					if ( in_array( $change, array( 'date', 'combined', 'lock', 'storage', 'invalid', 'conflict' ), true ) ) {
						$input['date'] = gmdate( 'Y-m-d', strtotime( $this->day . ' +1 day' ) ); }
					if ( in_array( $change, array( 'author', 'cancelled_author' ), true ) ) {
						global $wpdb;
						$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
						clean_post_cache( $id );
						$before = get_post( $id, ARRAY_A );
					}
					if ( 'cancelled_author' === $change ) {
						$input['status'] = 'cancelled'; }
					if ( 'unassigned' === $change ) {
						$input['resource_id'] = 0; }
					if ( 'guests' === $change ) {
						$input['guests'] = 2; }
					// 残数のない会員への変更で、全項目の保持を検証する。
					if ( ! $allowed ) {
						$input['author_id'] = self::factory()->user->create( array( 'role' => 'subscriber' ) ); }
					$_POST  = array(
						'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
						'vkbm_booking'             => $input,
					);
					$update = array(
						'ID'           => $id,
						'post_title'   => 'Changed',
						'post_content' => 'Changed content',
					);
					if ( in_array( $change, array( 'future', 'used_future' ), true ) ) {
						$update += array(
							'post_status'   => 'future',
							'post_date'     => '2099-01-01 00:00:00',
							'post_date_gmt' => '2099-01-01 00:00:00',
							'edit_date'     => true,
						); }
					global $wpdb;
					$balance_before = Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day );
					$movements      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements" );
					$failure        = static function ( $sql ) {
						return str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'vkbm_ticket_movements' ) ? 'INVALID TICKET SQL' : $sql;
					};
					if ( 'invalid' === $change ) {
						$_POST['vkbm_booking']['author_id'] = self::factory()->user->create( array( 'role' => 'administrator' ) ); }
					$lock_key = '_transient_vkbm_booking_mutex_user_' . $_POST['vkbm_booking']['author_id'];
					if ( 'lock' === $change ) {
						add_option( $lock_key, 'held|' . time(), '', false ); }
					if ( 'conflict' === $change ) {
						$submitted = $_POST;
						$_POST     = array();
						$other     = self::factory()->post->create(
							array(
								'post_type'   => 'vkbm_booking',
								'post_status' => 'publish',
							)
						);
						foreach ( array(
							'resource_id'   => $staff,
							'service_id'    => $this->menu,
							'service_start' => $input['date'] . ' 10:00:00',
							'service_end'   => $input['date'] . ' 11:00:00',
							'total_end'     => $input['date'] . ' 11:00:00',
							'status'        => 'confirmed',
						) as $key => $value ) {
							update_post_meta( $other, '_vkbm_booking_' . $key, $value ); }
					}
					if ( 'conflict' === $change ) {
						$_POST = $submitted; }
					if ( 'storage' === $change ) {
						add_filter( 'query', $failure, 99 );
						$wpdb->suppress_errors( true ); }
					try {
						wp_update_post( $update ); } finally {
						remove_filter( 'query', $failure, 99 );
						$wpdb->suppress_errors( false );
						delete_option( $lock_key );
						}

						$denied = ( ! $allowed && 'cancelled_author' !== $change ) || in_array( $change, array( 'guests', 'future', 'used_future', 'lock', 'storage', 'invalid', 'conflict', 'unassigned' ), true );
						$this->assertSame( 'publish', get_post_status( $id ), $change );
						if ( $denied ) {
							$this->assertSame( $before, get_post( $id, ARRAY_A ), $change );
							$this->assertStringNotContainsString( 'message=', apply_filters( 'redirect_post_location', admin_url( 'post.php?message=1' ), $id ) );
							$notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
							$this->assertStringContainsString( 'The published reservation remains unchanged.', $notice['notices'][0]['message'] );
							$this->assertStringContainsString( 'The Reservation details fields show the values you entered.', $notice['notices'][0]['message'] );
							$this->assertSame( $meta, get_post_meta( $id ), $change );
						$this->assertSame( $_POST['vkbm_booking'], get_transient( 'vkbm_ticket_input_' . get_current_user_id() . '_' . $id ), $change );
							$this->assertSame( $balance_before, Ticket_Grants::balance( ( new Ticket_Grants() )->for_users( array( $this->member ) )[0], $this->day ) );
							$this->assertSame( $movements, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements" ), $change );
							if ( 'date' === $change ) {
								$availability = new \VKBookingManager\Availability\Availability_Service();
								$bookings     = $availability->get_bookings_for_staff_date( $staff, $this->day, wp_timezone() );
								$this->assertSame( 1, $availability->count_guests_for_slot( new DateTimeImmutable( $this->day . ' 10:00:00', wp_timezone() ), new DateTimeImmutable( $this->day . ' 11:00:00', wp_timezone() ), $bookings ) );
							}
						} else {
							$this->assertSame( 'Changed', get_post_field( 'post_title', $id ), $change );
							$this->assertSame( 'Changed content', get_post_field( 'post_content', $id ), $change );
							$this->assertSame( (int) $_POST['vkbm_booking']['author_id'], (int) get_post_field( 'post_author', $id ), $change );
							$this->assertSame( 'Member', get_post_meta( $id, '_vkbm_booking_customer_name', true ), $change );
							foreach ( array(
								'note'          => 'after',
								'status'        => $input['status'],
								'service_id'    => $input['service_id'],
								'resource_id'   => $staff,
								'service_start' => $input['date'] . ' 10:00:00',
								'service_end'   => $input['date'] . ' 11:00:00',
								'guests'        => $input['guests'],
							) as $key => $value ) {
								$this->assertSame( (string) $value, get_post_meta( $id, '_vkbm_booking_' . $key, true ), $change . $key );
							}
						}
						if ( ! $denied && 'cancelled_author' === $change ) {
							$this->assertSame( '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
						} elseif ( ! $denied ) {
							$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ), $change );
						}
				}
			}
		} finally {
			$_POST = $original; }
	}

	/** @title 保留後のフォーム保存は最新タイトルと入力全項目を反映する */
	public function test_pending_form_title(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$original = $_POST;
		try {
			foreach ( array( array( 'Before', '' ), array( '', 'Changed' ) ) as $titles ) {
				$_POST = array();
				$id    = self::factory()->post->create(
					array(
						'post_type'   => 'vkbm_booking',
						'post_status' => 'publish',
						'post_author' => $this->member,
					)
				);
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_title' => $titles[0] ), array( 'ID' => $id ) );
				clean_post_cache( $id );
				$staff = self::factory()->post->create(
					array(
						'post_type'   => 'vkbm_resource',
						'post_status' => 'publish',
					)
				);
				foreach ( array(
					'service_id'    => $this->menu,
					'resource_id'   => $staff,
					'service_start' => $this->day . ' 10:00:00',
					'service_end'   => $this->day . ' 11:00:00',
					'guests'        => 1,
					'status'        => 'cancelled',
				) as $key => $value ) {
					update_post_meta( $id, '_vkbm_booking_' . $key, $value );
				}
				$_POST = array(
					'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
					'vkbm_booking'             => array(
						'date'        => $this->day,
						'start_time'  => '10:00',
						'end_time'    => '11:00',
						'service_id'  => $this->menu,
						'resource_id' => $staff,
						'author_id'   => $this->member,
						'guests'      => 1,
						'status'      => 'cancelled',
						'customer'    => 'Member',
						'note'        => 'Changed note',
					),
				);
				edit_post(
					array(
						'post_ID'     => $id,
						'post_type'   => 'vkbm_booking',
						'post_status' => 'publish',
						'post_title'  => $titles[1],
						'content'     => 'Changed content',
						'excerpt'     => 'Changed excerpt',
					)
				);
				$this->assertSame( 'Changed' === $titles[1] ? 'Changed' : 'Member / ' . ( new DateTimeImmutable( $this->day . ' 10:00:00' ) )->format( 'Y.n.j H:i' ), get_post_field( 'post_title', $id ) );
				$this->assertSame( 'Changed content', get_post_field( 'post_content', $id ) );
				$this->assertSame( 'Changed excerpt', get_post_field( 'post_excerpt', $id ) );
				foreach ( array(
					'service_id'    => $this->menu,
					'resource_id'   => $staff,
					'service_start' => $this->day . ' 10:00:00',
					'service_end'   => $this->day . ' 11:00:00',
					'guests'        => 1,
					'status'        => 'cancelled',
					'customer_name' => 'Member',
					'note'          => 'Changed note',
				) as $key => $value ) {
					$this->assertSame( (string) $value, get_post_meta( $id, '_vkbm_booking_' . $key, true ), $key );
				}
			}
		} finally {
			$_POST = $original;
		}
	}

	/** @title 未公開の担当なし拒否は成功通知を消し、通常予約は通知を維持する */
	public function test_unpublished_rejection_notice(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$original = $_POST;
		try {
			foreach ( array( true, false ) as $required ) {
				remove_filter( 'redirect_post_location', array( \VKBookingManager\Tickets\Ticket_Staff_Booking::class, 'remove_success_notice' ) );
				$_POST = array();
				$menu  = $required ? $this->menu : self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) );
				$id    = self::factory()->post->create(
					array(
						'post_type'   => 'vkbm_booking',
						'post_status' => 'draft',
					)
				);
				update_post_meta( $id, '_vkbm_booking_service_id', $menu );
				$_POST = array(
					'_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ),
					'vkbm_booking'             => array(
						'service_id'  => $menu,
						'date'        => $this->day,
						'start_time'  => '10:00',
						'end_time'    => '11:00',
						'status'      => 'pending',
						'guests'      => 1,
						'author_id'   => $this->member,
						'resource_id' => 0,
					),
				);
				edit_post(
					array(
						'post_ID'     => $id,
						'post_type'   => 'vkbm_booking',
						'post_title'  => 'Changed',
						'post_status' => 'publish',
					)
				);
				$location = apply_filters( 'redirect_post_location', admin_url( 'post.php?message=6' ), $id );
				$this->assertSame( ! $required, str_contains( $location, 'message=6' ) );
				$notice = get_transient( 'vkbm_booking_staff_conflict_' . get_current_user_id() . '_' . $id );
				$this->assertStringNotContainsString( 'published reservation remains unchanged', $notice['notices'][0]['message'] );
				$this->assertSame( $required ? 'draft' : 'publish', get_post_status( $id ) );
			}
		} finally {
			$_POST = $original;
		}
	}

	/** @title 必須解除後の消費済み予約も変更をまとめて拒否する */
	public function test_removed_required_menu_rejection(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$original = $_POST;
		try {
			foreach ( array( 'quick', 'bulk', 'form', 'draft', 'pending' ) as $route ) {
				$_POST = array();
				$menu  = self::factory()->post->create( array( 'post_type' => 'vkbm_service_menu' ) );
				$id    = self::factory()->post->create(
					array(
						'post_type'   => 'vkbm_booking',
						'post_status' => 'publish',
						'post_author' => $this->member,
					)
				);
				update_post_meta( $id, '_vkbm_booking_service_id', $menu );
				update_post_meta( $id, '_vkbm_booking_status', 'cancelled' );
				update_post_meta( $id, Ticket_Booking::META_USED, '1' );
				$before = get_post( $id, ARRAY_A );
				$meta   = get_post_meta( $id );
				$_POST  = 'quick' === $route ? array(
					'_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ),
					'vkbm_booking'              => array( 'status' => 'cancelled' ),
				) : array();
				if ( in_array( $route, array( 'form', 'draft', 'pending' ), true ) ) {
					$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
					$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'service_id' => $menu, 'resource_id' => $staff, 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'guests' => 1, 'author_id' => $this->member, 'status' => 'pending' ) );
					edit_post( array( 'post_ID' => $id, 'post_type' => 'vkbm_booking', 'post_status' => 'form' === $route ? 'publish' : $route, 'post_title' => 'Changed' ) );
					if ( 'form' !== $route ) {
						$this->assertSame( $route, get_post_status( $id ) );
						$this->assertSame( 'cancelled', get_post_meta( $id, '_vkbm_booking_status', true ) );
						continue;
					}
				} else {
				wp_update_post(
					array(
						'ID'            => $id,
						'post_author'   => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
						'post_title'    => 'Changed',
						'post_status'   => 'future',
						'post_date'     => '2099-01-01 00:00:00',
						'post_date_gmt' => '2099-01-01 00:00:00',
					)
				);
				}

				$this->assertSame( $before, get_post( $id, ARRAY_A ), $route );
				$saved_meta = get_post_meta( $id );
				unset( $saved_meta['_edit_last'], $saved_meta['_edit_lock'] );
				$this->assertSame( $meta, $saved_meta, $route );
				$this->assertStringNotContainsString( 'updated=', apply_filters( 'wp_redirect', admin_url( 'edit.php?updated=1' ) ), $route );
			}
		} finally {
			$_POST = $original;
		}
	}

	/** @title 管理画面の新規・編集・クイック編集で保存とチケット検証を通す */
	public function test_admin_form_and_quick_edit_paths(): void {
		$original_post = $_POST;
		$this->grant( 1 );
		$staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
		$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'auto-draft' ) );
		try {
			$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '10:00', 'end_time' => '11:00', 'service_id' => $this->menu, 'resource_id' => $staff, 'author_id' => $this->member, 'guests' => 1, 'status' => 'pending', 'note' => 'Keep this note' ) );
			wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
			$this->assertSame( 'publish', get_post_status( $id ) );
			$this->assertSame( '1', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
			$this->assertSame( $this->member, (int) get_post_field( 'post_author', $id ) );
			$_POST['vkbm_booking']['date'] = '2099-01-01';
			wp_update_post( array( 'ID' => $id ) );
			$this->assertSame( $this->day, substr( get_post_meta( $id, '_vkbm_booking_service_start', true ), 0, 10 ) );
			$this->assertSame( '2099-01-01', get_transient( 'vkbm_ticket_input_' . get_current_user_id() . '_' . $id )['date'] );
			$_POST = array( '_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ), 'vkbm_booking' => array( 'status' => 'confirmed', 'expected_status' => get_post_meta( $id, '_vkbm_booking_status', true ) ) );
			$admin = new \VKBookingManager\Bookings\Booking_Admin();
			$admin->save_quick_edit( $id, get_post( $id ), true );
			$this->assertSame( 'confirmed', get_post_meta( $id, '_vkbm_booking_status', true ) );
			$this->change_ticket_status( $id, 'cancelled' );
			$_POST['vkbm_booking']['expected_status'] = 'cancelled';
			$admin->save_quick_edit( $id, get_post( $id ), true );
			$this->assertSame( 'confirmed', get_post_meta( $id, '_vkbm_booking_status', true ) );
			$this->change_ticket_status( $id, 'cancelled' );
			$_POST = array();
			$this->assertIsInt( $this->book() );
			$_POST = array( '_vkbm_booking_quick_nonce' => wp_create_nonce( 'vkbm_booking_quick_edit' ), 'vkbm_booking' => array( 'status' => 'confirmed', 'expected_status' => get_post_meta( $id, '_vkbm_booking_status', true ) ) );
			$ajax = static function () { return true; };
			$die = static function () { return static function ( $message ) { throw new WPDieException( $message ); }; };
			add_filter( 'wp_doing_ajax', $ajax );
			add_filter( 'wp_die_ajax_handler', $die );
			try {
				$admin->save_quick_edit( $id, get_post( $id ), true );
				$this->fail( 'Ajax must return the rejection reason.' );
			} catch ( WPDieException $error ) {
				$this->assertStringContainsString( 'ticket', strtolower( $error->getMessage() ) );
			} finally {
				remove_filter( 'wp_doing_ajax', $ajax );
				remove_filter( 'wp_die_ajax_handler', $die );
			}
			$_POST = array();
			$denied = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'auto-draft' ) );
			$_POST = array( '_vkbm_booking_meta_nonce' => wp_create_nonce( 'vkbm_booking_meta' ), 'vkbm_booking' => array( 'date' => $this->day, 'start_time' => '15:00', 'end_time' => '16:00', 'service_id' => $this->menu, 'resource_id' => $staff, 'author_id' => $this->member, 'guests' => 1, 'status' => 'confirmed', 'note' => 'Keep rejected input' ) );
			wp_update_post( array( 'ID' => $denied, 'post_status' => 'publish' ) );
			$this->assertSame( 'draft', get_post_status( $denied ) );
			$this->assertSame( '', get_post_meta( $denied, '_vkbm_booking_status', true ) );
			$this->assertStringNotContainsString( 'message=', apply_filters( 'redirect_post_location', admin_url( 'post.php?message=6&post=' . $denied ), $denied ) );
			$this->assertSame( 'Keep rejected input', get_transient( 'vkbm_ticket_input_' . get_current_user_id() . '_' . $denied )['note'] );
			ob_start();
			( new \VKBookingManager\Tickets\Ticket_Staff_Booking() )->render( get_post( $denied ) );
			$html = ob_get_clean();
			$this->assertStringContainsString( esc_url( \VKBookingManager\Tickets\Ticket_Admin::url( $this->member ) ), $html );
		} finally { $_POST = $original_post; }
	}

	/** @title 終了操作の途中で記録を保存できなければ予約も付与も戻す */
	public function test_grant_cancellation_rolls_back(): void {
		global $wpdb;
		$grant = $this->grant();
		$id = $this->book();
		update_post_meta( $id, '_vkbm_booking_service_start', '2099-01-01 10:00:00' );
		$rows = \VKBookingManager\Tickets\Ticket_Grant_Cancellation::reservations( $grant, 'end' );
		$token = \VKBookingManager\Tickets\Ticket_Grant_Cancellation::token( $grant, 'end', $rows );
		$failure = static function ( $sql ) { return str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'vkbm_ticket_movements' ) ? 'INVALID TICKET SQL' : $sql; };
		$notifications = did_action( 'vkbm_booking_state_changed' );
		add_filter( 'query', $failure, 99 );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$result = ( new Ticket_Grants() )->write( $this->member, 'end', array( 'grant_id' => $grant, 'reservations_token' => $token ), wp_generate_uuid4() );
			$this->assertWPError( $result );
			$this->assertSame( 'pending', get_post_meta( $id, '_vkbm_booking_status', true ) );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT ends_on FROM {$wpdb->prefix}vkbm_ticket_grants WHERE id = %d", $grant ) ) );
			$this->assertSame( $notifications, did_action( 'vkbm_booking_state_changed' ) );
		} finally {
			remove_filter( 'query', $failure, 99 );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/** @title 未消費予約のゴミ箱復元は初回消費が成功するときだけ許可する */
	public function test_unconsumed_trash_restore_consumes(): void {
		$this->grant( 1 );
		foreach ( array( true, false ) as $allowed ) {
			$id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish', 'post_author' => $this->member ) );
			update_post_meta( $id, '_vkbm_booking_service_id', $this->menu );
			update_post_meta( $id, '_vkbm_booking_service_start', $this->day . ' 12:00:00' );
			update_post_meta( $id, '_vkbm_booking_status', 'pending' );
			wp_trash_post( $id );
			$this->assertSame( $allowed, (bool) wp_untrash_post( $id ) );
			$this->assertSame( $allowed ? 'publish' : 'trash', get_post_status( $id ) );
			$this->assertSame( $allowed ? '1' : '', get_post_meta( $id, Ticket_Booking::META_USED, true ) );
		}
	}

	/** @title 消費済み予約の更新も確定するまで保存アクションを実行しない */
	public function test_used_booking_update_transaction(): void {
		$this->grant();
		$id = $this->book();
		$count = 0;
		$listener = static function () use ( &$count ) { ++$count; };
		add_action( 'updated_post_meta', $listener );
		update_post_meta( $id, 'ticket_test_note', 'before' );
		try {
			$this->assertWPError( Ticket_Booking::update( $this->member, $id, static function () use ( $id ) {
				update_post_meta( $id, 'ticket_test_note', 'rollback' );
				return new WP_Error( 'test', 'rejected' );
			} ) );
			$this->assertSame( 'before', get_post_meta( $id, 'ticket_test_note', true ) );
			$this->assertSame( 0, $count );
			$this->assertSame( $id, Ticket_Booking::update( $this->member, $id, static function () use ( $id ) {
				update_post_meta( $id, 'ticket_test_note', 'after' );
				return $id;
			} ) );
			$this->assertSame( 'after', get_post_meta( $id, 'ticket_test_note', true ) );
			$this->assertSame( 1, $count );
		} finally { remove_action( 'updated_post_meta', $listener ); }
	}

	/** @title 消費済みでも予約の匿名化は個人情報と予約との関連を除去する */
	public function test_consumed_booking_can_be_anonymized(): void {
		$this->grant();
		$id = $this->book();
		update_post_meta( $id, '_vkbm_booking_service_start', '2020-01-01 10:00:00' );
		update_post_meta( $id, '_vkbm_booking_service_end', '2020-01-01 11:00:00' );
		update_post_meta( $id, '_vkbm_booking_total_end', '2020-01-01 11:00:00' );
		$anonymizer = new \VKBookingManager\Bookings\Booking_Anonymizer();
		$this->assertSame( \VKBookingManager\Bookings\Booking_Anonymizer::RESULT_ANONYMIZED, $anonymizer->anonymize( $id ) );
		$this->assertSame( 0, (int) get_post_field( 'post_author', $id ) );
		$this->assertSame( array(), Ticket_Booking::usage( $id ) );
	}

	/** 消費時の残数を保存し、追加や再送で変えない。 */
	public function test_consumption_summary(): void {
		$this->grant();
		$key      = wp_generate_uuid4();
		$id       = $this->book( $key );
		$expected = array(
			'ticket'          => 'Course',
			'remaining_after' => 1,
		);
		$this->assertSame( $expected, get_post_meta( $id, '_vkbm_ticket_summary', true ) );
		$this->book();
		$this->assertSame( $id, $this->book( $key ) );
		$this->assertSame( $expected, get_post_meta( $id, '_vkbm_ticket_summary', true ) );
	}

	/** 登録済みの種類がある店舗だけに通知し、閉じた利用者には出さない。 */
	public function test_ticket_launch_notice(): void {
		foreach ( array(
			'administrator' => true,
			'subscriber'    => false,
		) as $role => $expected ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			ob_start();
			\VKBookingManager\Tickets\Ticket_Admin::notice();
			$html = ob_get_clean();
			$this->assertSame( $expected, str_contains( $html, 'vkbm_dismiss_ticket_notice' ) );
			update_user_meta( get_current_user_id(), '_vkbm_ticket_notice_dismissed', '1' );
			ob_start();
			\VKBookingManager\Tickets\Ticket_Admin::notice();
			$this->assertSame( '', ob_get_clean() );
		}
	}

	/** 使用を追加と分け、権限を持つ店舗に予約へのリンクを表示する。 */
	public function test_member_usage_history(): void {
		$this->grant();
		$id     = $this->book();
		$admin  = new \VKBookingManager\Tickets\Ticket_Admin();
		$grants = ( new Ticket_Grants() )->for_users( array( $this->member ) );
		foreach ( array(
			'remaining' => array( $grants[0], $this->day ),
			'history'   => array( $grants, $this->member ),
		) as $method => $args ) {
			$reflection = new ReflectionMethod( $admin, $method );
			$reflection->setAccessible( true );
			ob_start();
			$reflection->invokeArgs( $admin, $args );
			$html = ob_get_clean();
			$this->assertStringNotContainsString( 'For now, reservations', $html );
			$this->assertStringContainsString( 'remaining' === $method ? 'used for reservations 1' : 'post=' . $id, $html );
		}
	}
 /** 公開カードには必要性だけを表示し、最少人数も1名を許可する。 */
 public function test_public_ticket_marker_and_minimum(): void {
  $loop = new \VKBookingManager\Blocks\Menu_Loop_Block();
  $availability = new \VKBookingManager\Availability\Availability_Service();
  foreach ( array( true, false ) as $required ) {
   global $wpdb;
   $wpdb->update( $wpdb->posts, array( 'post_status' => $required ? 'publish' : 'draft' ), array( 'ID' => $this->type ) );
   clean_post_cache( $this->type );
   wp_cache_delete( 'vkbm_ticket_type', 'counts' );
   $html = $loop->render_menu_card( $this->menu );
   $this->assertSame( $required, str_contains( $html, 'Ticket required' ) );
   $this->assertStringNotContainsString( 'remaining_after', $html );
   $this->assertSame( $required ? 1 : 0, $availability->get_menu_nomination_min_guests( get_post( $this->menu ) ) );
  }
 }

 /** 会員・店舗メールの共通明細は使用券と1回だけを記載する。 */
 public function test_ticket_email_lines(): void {
  $this->grant();
  $id = $this->book();
  $service = new \VKBookingManager\Notifications\Booking_Notification_Service( new \VKBookingManager\ProviderSettings\Settings_Repository() );
  $build = new ReflectionMethod( $service, 'build_booking_payload' );
  $build->setAccessible( true );
  $lines = new ReflectionMethod( $service, 'get_reservation_information_lines' );
  $lines->setAccessible( true );
  foreach ( array( $id, self::factory()->post->create( array( 'post_type' => 'vkbm_booking', 'post_status' => 'publish' ) ) ) as $booking ) {
   $payload = $build->invoke( $service, $booking );
   $text = implode( "\n", $lines->invoke( $service, $payload ) );
   $this->assertSame( $booking === $id, str_contains( $text, 'Ticket used: Course (1 use)' ) );
   $this->assertStringNotContainsString( 'remaining', $text );
  }
 }

 /** 代理の検索応答には適格な会員と専用画面のリンクが入る。 */
 public function test_ticket_member_search(): void {
  $controller = new Ticket_Status_Controller();
  rest_get_server();
  add_action( 'rest_api_init', array( $controller, 'routes' ) );
  do_action( 'rest_api_init' );
  remove_action( 'rest_api_init', array( $controller, 'routes' ) );
  $user = get_userdata( $this->member );
  $request = new WP_REST_Request( 'GET', '/vkbm/v1/ticket-members' );
  $request['search'] = $user->user_email;
  $response = rest_do_request( $request );
  $this->assertSame( 200, $response->get_status() );
  $this->assertSame( $this->member, $response->get_data()[0]['id'] );
  $this->assertStringContainsString( 'member=' . $this->member, $response->get_data()[0]['ticket_url'] );
  wp_set_current_user( $this->member );
  $this->assertSame( 403, rest_do_request( $request )->get_status() );
 }

 /** シフトの確定でも再消費せず、取り消し済みの復帰を拒否する。 */
 public function test_shift_confirmation_ticket_guard(): void {
  $this->grant( 1 );
  $id = $this->book();
  $staff = self::factory()->post->create( array( 'post_type' => 'vkbm_resource', 'post_status' => 'publish' ) );
  foreach ( array( 'service_start' => $this->day . ' 10:00:00', 'service_end' => $this->day . ' 11:00:00', 'total_end' => $this->day . ' 11:00:00', 'resource_id' => $staff, 'service_id' => $this->menu, 'guests' => 1 ) as $key => $value ) {
   update_post_meta( $id, '_vkbm_booking_' . $key, $value );
  }
  $post = $_POST;
  $request = $_REQUEST;
  $handler = static function () { return static function () { throw new WPDieException(); }; };
  add_filter( 'wp_doing_ajax', '__return_true' );
  add_filter( 'wp_die_ajax_handler', $handler );
  try {
   foreach ( array( 'pending' => true, 'cancelled' => false, 'confirmed' => false, 'no_show' => false ) as $status => $expected ) {
    update_post_meta( $id, '_vkbm_booking_status', $status );
    $_REQUEST['nonce'] = wp_create_nonce( 'vkbm_confirm_booking' );
    $_POST['booking_id'] = $id;
    ob_start();
    try { ( new \VKBookingManager\Admin\Shift_Dashboard_Page( 'manage_options' ) )->ajax_confirm_booking(); } catch ( WPDieException $error ) { unset( $error ); }
    $result = json_decode( ob_get_clean(), true );
    $this->assertSame( $expected, $result['success'] );
    $this->assertSame( $expected ? 'confirmed' : $status, get_post_meta( $id, '_vkbm_booking_status', true ) );
    $this->assertSame( 'ticket_empty', Ticket_Booking::select( $this->member, $this->menu, $this->day )->get_error_code() );
   }
  } finally {
   $_POST = $post; $_REQUEST = $request;
   remove_filter( 'wp_doing_ajax', '__return_true' );
   remove_filter( 'wp_die_ajax_handler', $handler );
  }
 }

}
