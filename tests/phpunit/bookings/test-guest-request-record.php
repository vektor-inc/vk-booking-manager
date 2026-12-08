<?php
/**
 * 申し込み記録のテスト。
 *
 * @package VKBookingManager
 */

namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Bookings\Guest_Request_Record;
use VKBookingManager\Bookings\Guest_Booking_Controller;
use VKBookingManager\Admin\Guest_Request_Page;
use VKBookingManager\Uninstall\Uninstaller;
use WP_UnitTestCase;

/** 記録の状態と削除を検証する。 */
class Guest_Request_Record_Test extends WP_UnitTestCase {
	/** 希望日程をサイトのタイムゾーンで表示する。 */
	public function test_format_schedule(): void {
		$previous_timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Tokyo' );
		try {
			$cases = array(
				array( 'time slot', '2026-11-28T10:00:00+09:00', '2026-11-28T11:00:00+09:00', false, '2026-11-28 10:00 – 11:00' ),
				array( 'timezone conversion', '2026-11-28T01:00:00+00:00', '2026-11-28T02:00:00+00:00', false, '2026-11-28 10:00 – 11:00' ),
				array( 'different days', '2026-11-28T23:00:00+09:00', '2026-11-29T01:00:00+09:00', false, '2026-11-28 23:00 – 2026-11-29 01:00' ),
				array( 'lodging', '2026-11-28', '2026-11-30', true, '2026-11-28 – 2026-11-30' ),
			);
			foreach ( $cases as $case ) {
				$this->assertSame( $case[4], Guest_Request_Page::format_schedule( $case[1], $case[2], $case[3] ), $case[0] );
			}
		} finally {
			update_option( 'timezone_string', $previous_timezone );
		}
	}

	/** テスト用保存先を登録する。 */
	public function set_up(): void {
		parent::set_up();
		( new Guest_Request_Record() )->register_post_type();
	}

	/**
	 * 一覧と削除の検証に使う記録を作る。
	 *
	 * @param string $hash_key ハッシュの元。
	 * @param array  $changes 保存内容の差分。
	 * @return int 記録 ID。
	 */
	private function create_request( string $hash_key, array $changes = array() ): int {
		$now     = time();
		$pending = array(
			'draft'      => array(
				'menu_id'     => 1,
				'menu_label'  => 'Plan',
				'resource_id' => 2,
				'slot'        => array(
					'start_at' => '2026-12-01 10:00:00',
					'end_at'   => '2026-12-01 11:00:00',
				),
			),
			'guest'      => array(
				'name'  => 'Applicant',
				'email' => $hash_key . '@example.com',
				'phone' => '',
			),
			'created_at' => $now,
			'expires_at' => $now + HOUR_IN_SECONDS,
		);
		$pending = array_replace_recursive( $pending, $changes );
		return Guest_Request_Record::prepare( hash( 'sha256', $hash_key ), $pending, $hash_key );
	}

	/** 人数の内訳を人数の直後に表示する。 */
	public function test_render_places_guest_tiers_after_guests(): void {
		$this->create_request(
			'detail-order',
			array(
				'draft' => array(
					'guests'      => 2,
					'guest_tiers' => array( array( 'label' => 'Adult', 'count' => 2 ) ),
				),
			)
		);
		Guest_Request_Record::mark_sent( hash( 'sha256', 'detail-order' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['state'] = 'all';
		ob_start();
		( new Guest_Request_Page() )->render();
		$html = ob_get_clean();
		$_GET = array();
		$guests = esc_html( __( 'Guests', 'vk-booking-manager' ) . ': 2' );
		$expiry = esc_html( __( 'Confirmation link expires at', 'vk-booking-manager' ) . ':' );
		$this->assertStringContainsString( '<p>' . $guests . '</p><p>Adult: 2</p><p>' . $expiry, $html );
	}

	/** 閲覧権限がなければ一覧の描画を拒否する。 */
	public function test_render_rejects_user_without_view_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$handler = static function () {
			return static function ( $message ) {
				throw new \RuntimeException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- テストで拒否メッセージを検証する。
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			( new Guest_Request_Page() )->render();
			$this->fail( '権限のない描画は拒否される' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( __( 'You are not allowed to view reservations.', 'vk-booking-manager' ), $exception->getMessage() );
		} finally {
			remove_filter( 'wp_die_handler', $handler );
		}
	}

	/** 削除は権限、nonce、投稿タイプ、確認待ちを検証する。 */
	public function test_delete_request_guards_and_deletable_states(): void {
		$expired = $this->create_request( 'delete-expired', array( 'expires_at' => time() - 1 ) );
		$waiting = $this->create_request( 'delete-waiting' );
		$failed  = $this->create_request( 'delete-failed' );
		Guest_Request_Record::complete(
			hash( 'sha256', 'delete-failed' ),
			array(
				'outcome' => 'rejected',
				'code'    => 'slot_unavailable',
			)
		);
		$other    = self::factory()->post->create();
		$handler  = static function () {
			return static function ( $message ) {
				throw new \RuntimeException( 'die:' . wp_strip_all_tags( (string) $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- テスト用の例外。
			};
		};
		$redirect = static function () {
			throw new \RuntimeException( 'redirect' );
		};
		add_filter( 'wp_die_handler', $handler );
		add_filter( 'wp_redirect', $redirect );
		try {
			$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
			$cases = array(
				array(
					'id'          => $expired,
					'role'        => 'subscriber',
					'valid_nonce' => true,
					'expected'    => 'die:',
				),
				array(
					'id'          => $expired,
					'role'        => 'administrator',
					'valid_nonce' => false,
					'expected'    => 'die:',
				),
				array(
					'id'          => $waiting,
					'role'        => 'administrator',
					'valid_nonce' => true,
					'expected'    => 'die:',
				),
				array(
					'id'          => $other,
					'role'        => 'administrator',
					'valid_nonce' => true,
					'expected'    => 'die:',
				),
				array(
					'id'          => $expired,
					'role'        => 'administrator',
					'valid_nonce' => true,
					'expected'    => 'redirect',
				),
				array(
					'id'          => $failed,
					'role'        => 'administrator',
					'valid_nonce' => true,
					'expected'    => 'redirect',
				),
			);
			foreach ( $cases as $case ) {
				wp_set_current_user( 'administrator' === $case['role'] ? $admin : self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
				$_POST    = array(
					'request_id' => (string) $case['id'],
					'_wpnonce'   => $case['valid_nonce'] ? wp_create_nonce( 'vkbm_delete_guest_request_' . $case['id'] ) : 'invalid',
				);
				$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- テスト入力を再現する。
				try {
					( new Guest_Request_Page() )->delete_request();
					$this->fail( '削除処理は停止または転送する' );
				} catch ( \RuntimeException $exception ) {
					$this->assertStringStartsWith( $case['expected'], $exception->getMessage() );
				}
			}
			$this->assertNotNull( get_post( $waiting ) );
			$this->assertNotNull( get_post( $other ) );
			$this->assertNull( get_post( $expired ) );
			$this->assertNull( get_post( $failed ) );
		} finally {
			remove_filter( 'wp_die_handler', $handler );
			remove_filter( 'wp_redirect', $redirect );
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	/** 申し込み日、希望日、プランを絞り、準備中と保存期限切れを件数から外す。 */
	public function test_render_filters_and_excludes_hidden_records(): void {
		$menu   = self::factory()->post->create( array( 'post_title' => 'Target plan' ) );
		$base   = array(
			'draft' => array(
				'menu_id' => $menu,
				'slot'    => array( 'start_at' => '2026-12-01 10:00:00' ),
			),
		);
		$target = $this->create_request( 'filter-target', $base );
		Guest_Request_Record::mark_sent( hash( 'sha256', 'filter-target' ) );
		$other_date = $this->create_request( 'filter-date', array_replace_recursive( $base, array( 'draft' => array( 'slot' => array( 'start_at' => '2026-12-02 10:00:00' ) ) ) ) );
		Guest_Request_Record::mark_sent( hash( 'sha256', 'filter-date' ) );
		$other_menu = $this->create_request(
			'filter-menu',
			array(
				'draft' => array(
					'menu_id' => $menu + 100,
					'slot'    => array( 'start_at' => '2026-12-01 10:00:00' ),
				),
			)
		);
		Guest_Request_Record::mark_sent( hash( 'sha256', 'filter-menu' ) );
		$lodging = $this->create_request(
			'filter-lodging',
			array(
				'draft' => array(
					'lodging' => array(
						'check_in_date'  => '2026-12-01',
						'check_out_date' => '2026-12-02',
					),
					'slot'    => array( 'start_at' => '' ),
				),
			)
		);
		Guest_Request_Record::mark_sent( hash( 'sha256', 'filter-lodging' ) );
		$this->create_request( 'filter-preparing', $base );
		$this->create_request( 'filter-old', array_replace_recursive( $base, array( 'created_at' => time() - Guest_Request_Record::RETENTION - 1 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page    = new Guest_Request_Page();
		$applied = wp_date( 'Y-m-d' );
		$cases   = array(
			array(
				'filters' => array( 'state' => 'all' ),
				'count'   => 4,
				'visible' => array( $target, $other_date, $other_menu, $lodging ),
			),
			array(
				'filters' => array( 'state' => 'all', 'applied' => '2026-13-45' ),
				'count'   => 4,
				'visible' => array( $target, $other_date, $other_menu, $lodging ),
			),
			array(
				'filters' => array( 'state' => 'all', 'applied' => '2026-02-30' ),
				'count'   => 4,
				'visible' => array( $target, $other_date, $other_menu, $lodging ),
			),
			array(
				'filters' => array( 'state' => 'all', 'desired' => '2026-13-45' ),
				'count'   => 4,
				'visible' => array( $target, $other_date, $other_menu, $lodging ),
			),
			array(
				'filters' => array( 'state' => 'all', 'desired' => '2026-02-30' ),
				'count'   => 4,
				'visible' => array( $target, $other_date, $other_menu, $lodging ),
			),
			array(
				'filters' => array(
					'state'   => 'all',
					'desired' => '2026-12-01',
				),
				'count'   => 3,
				'visible' => array( $target, $other_menu, $lodging ),
			),
			array(
				'filters' => array(
					'state' => 'all',
					'menu'  => (string) $menu,
				),
				'count'   => 2,
				'visible' => array( $target, $other_date ),
			),
			array(
				'filters' => array(
					'state'   => 'all',
					'applied' => $applied,
				),
				'count'   => 4,
				'visible' => array( $target, $other_date, $other_menu, $lodging ),
			),
			array(
				'filters' => array(
					'state'   => 'all',
					'applied' => '2020-01-01',
				),
				'count'   => 0,
				'visible' => array(),
			),
		);
		foreach ( $cases as $case ) {
			$_GET = $case['filters'];
			ob_start();
			$page->render();
			$html  = ob_get_clean();
			$first = $case['count'] ? 1 : 0;
			/* translators: 1: total requests, 2: first displayed item, 3: last displayed item. */
			$this->assertStringContainsString( sprintf( __( '%1$d requests, showing %2$d–%3$d', 'vk-booking-manager' ), $case['count'], $first, $case['count'] ), $html );
			foreach ( $case['visible'] as $id ) {
				$this->assertStringContainsString( (string) Guest_Request_Record::value( $id, 'email' ), $html );
			}
			foreach ( array_diff( array( $target, $other_date, $other_menu, $lodging ), $case['visible'] ) as $id ) {
				$this->assertStringNotContainsString( (string) Guest_Request_Record::value( $id, 'email' ), $html );
			}
		}
		$_GET = array();
	}

	/** 画面を経由せずに渡した不正な日付も検索条件へ加えない。 */
	public function test_meta_query_ignores_invalid_dates(): void {
		$page   = new Guest_Request_Page();
		$method = new \ReflectionMethod( $page, 'meta_query' );
		$base   = $method->invoke( $page, 'all', array() );
		foreach ( array( 'applied', 'desired' ) as $key ) {
			foreach ( array( '2026-13-45', '2026-02-30' ) as $date ) {
				$this->assertSame( $base, $method->invoke( $page, 'all', array( $key => $date ) ) );
			}
		}
	}

	/** Cron フックは保存期限を過ぎた記録だけを消す。 */
	public function test_cleanup_cron_retains_recent_requests(): void {
		$old    = $this->create_request( 'cron-old', array( 'created_at' => time() - Guest_Request_Record::RETENTION - 1 ) );
		$recent = $this->create_request( 'cron-recent', array( 'created_at' => time() - Guest_Request_Record::RETENTION + HOUR_IN_SECONDS ) );
		$record = new Guest_Request_Record();
		$record->register();
		do_action( Guest_Request_Record::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- 定数に接頭辞がある。
		$this->assertNull( get_post( $old ) );
		$this->assertNotNull( get_post( $recent ) );
		remove_action( Guest_Request_Record::CRON_HOOK, array( $record, 'cleanup' ) );
	}

	/** 準備から送信・失敗・成功までの状態を検証する。 */
	public function test_prepare_and_complete(): void {
		$now     = time();
		$pending = array(
			'draft'      => array(
				'menu_id'     => 1,
				'resource_id' => 2,
				'menu_label'  => 'Plan',
				'staff_label' => 'Room',
				'guests'      => 2,
				'slot'        => array(
					'start_at' => '2026-12-01 10:00:00',
					'end_at'   => '2026-12-01 11:00:00',
				),
			),
			'guest'      => array(
				'name'  => 'Test',
				'email' => 'test@example.com',
				'phone' => '',
			),
			'created_at' => $now,
			'expires_at' => $now + 3600,
		);
		$cases   = array(
			array(
				'test_condition_name' => '確定すると記録を消す',
				'outcome'             => 'created',
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '恒久失敗は理由を残す',
				'outcome'             => 'rejected',
				'expected'            => 1,
			),
			array(
				'test_condition_name' => '一時失敗は確認待ちのまま',
				'outcome'             => 'retry',
				'expected'            => 1,
			),
		);
		foreach ( $cases as $index => $case ) {
			$hash = hash( 'sha256', 'test' . $index );
			$id   = Guest_Request_Record::prepare( $hash, $pending, 'slot' );
			$this->assertGreaterThan( 0, $id, $case['test_condition_name'] );
			Guest_Request_Record::mark_sent( $hash );
			Guest_Request_Record::complete(
				$hash,
				array(
					'outcome' => $case['outcome'],
					'code'    => 'booking_rejected',
				)
			);
			$this->assertSame( $case['expected'], Guest_Request_Record::find( $hash ) ? 1 : 0, $case['test_condition_name'] );
		}
		$hash = hash( 'sha256', 'early-verification' );
		Guest_Request_Record::prepare( $hash, $pending, 'slot' );
		Guest_Request_Record::complete( $hash, array( 'outcome' => 'created' ) );
		Guest_Request_Record::mark_sent( $hash );
		$this->assertSame( 0, Guest_Request_Record::find( $hash ), '送信中に予約ができても記録は復活しない' );
	}

	/** 個人データ消去で確認リンクも無効にする。 */
	public function test_erase(): void {
		$now  = time();
		$hash = hash( 'sha256', 'privacy' );
		$id   = Guest_Request_Record::prepare(
			$hash,
			array(
				'draft'      => array(
					'menu_id'     => 1,
					'resource_id' => 2,
					'slot'        => array(),
				),
				'guest'      => array(
					'name'  => 'Test',
					'email' => 'test@example.com',
					'phone' => '',
				),
				'created_at' => $now,
				'expires_at' => $now + 3600,
			),
			'slot'
		);
		$this->assertGreaterThan( 0, $id );
		set_transient( Guest_Booking_Controller::PENDING_PREFIX . $hash, array( 'test' => true ), 3600 );
		$result = ( new Guest_Request_Record() )->erase( 'test@example.com' );
		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( 0, Guest_Request_Record::find( $hash ) );
		$this->assertFalse( get_transient( Guest_Booking_Controller::PENDING_PREFIX . $hash ) );
	}

	/** 有効期限の境界と30日後の削除を確認する。 */
	public function test_cleanup(): void {
		$now   = time();
		$cases = array(
			array(
				'test_condition_name' => '有効期限内は確認待ち',
				'created_at'          => $now - 100,
				'expires_at'          => $now + HOUR_IN_SECONDS,
				'state'               => 'waiting',
				'deleted'             => false,
			),
			array(
				'test_condition_name' => '有効期限ちょうどは期限切れ',
				'created_at'          => $now - 100,
				'expires_at'          => $now,
				'state'               => 'expired',
				'deleted'             => false,
			),
			array(
				'test_condition_name' => '30日を過ぎた記録は削除',
				'created_at'          => $now - Guest_Request_Record::RETENTION - 1,
				'expires_at'          => $now - 1,
				'state'               => 'expired',
				'deleted'             => true,
			),
		);
		foreach ( $cases as $index => $case ) {
			$hash = hash( 'sha256', 'cleanup' . $index );
			$id   = Guest_Request_Record::prepare(
				$hash,
				array(
					'draft'      => array(
						'menu_id'     => 1,
						'resource_id' => 2,
						'slot'        => array(),
					),
					'guest'      => array(
						'name'  => 'Test',
						'email' => 'test@example.com',
						'phone' => '',
					),
					'created_at' => $case['created_at'],
					'expires_at' => $case['expires_at'],
				),
				'slot'
			);
			$this->assertSame( $case['state'], Guest_Request_Page::state( $id ), $case['test_condition_name'] );
			( new Guest_Request_Record() )->cleanup();
			$remaining = Guest_Request_Record::find( $hash );
			$this->assertSame( $case['deleted'], 0 === $remaining, $case['test_condition_name'] );
		}
	}

	/**
	 * 削除処理の検証用に、保存期限だけを持つ記録を作る。
	 *
	 * @param int $delete_at 削除予定の時刻。
	 * @return int 記録 ID。
	 */
	private function insert_record_with_delete_at( int $delete_at ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'   => Guest_Request_Record::POST_TYPE,
				'post_status' => 'publish',
				'meta_input'  => array( Guest_Request_Record::META_PREFIX . 'delete_at' => $delete_at ),
			)
		);
	}

	/**
	 * 期限切れの記録の件数を数える。
	 *
	 * @return int 件数。
	 */
	private function count_expired_records(): int {
		$ids = get_posts(
			array(
				'post_type'   => Guest_Request_Record::POST_TYPE,
				'post_status' => 'publish',
				'fields'      => 'ids',
				'numberposts' => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- テストで件数を数える。
				'meta_query'  => array(
					array(
						'key'     => Guest_Request_Record::META_PREFIX . 'delete_at',
						'value'   => time(),
						'compare' => '<=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		return count( $ids );
	}

	/** 期限切れが 200 件を超えても 1 回の処理で残らず、期限内の記録は消えない。 */
	public function test_cleanup_deletes_more_than_one_batch(): void {
		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		$expired_count = Guest_Request_Record::CLEANUP_BATCH_SIZE * 2 + 50;
		for ( $i = 0; $i < $expired_count; $i++ ) {
			$this->insert_record_with_delete_at( time() - 10 );
		}
		$kept = $this->insert_record_with_delete_at( time() + DAY_IN_SECONDS );

		( new Guest_Request_Record() )->cleanup();

		$this->assertSame( 0, $this->count_expired_records(), '期限切れが残らない' );
		$this->assertNotNull( get_post( $kept ), '期限内の記録は消さない' );
		$this->assertFalse( wp_next_scheduled( Guest_Request_Record::CRON_HOOK ), '続きの予約は不要' );
		$this->assertFalse( get_option( 'vkbm_guest_request_cleanup_lock' ), 'ロックを解除する' );
	}

	/**
	 * 経過時間を制御できる削除処理を作る。削除の試行 1 回ごとに $step 秒進む。
	 *
	 * @param array $attempted 試した記録の ID を受け取る配列（参照）。
	 * @param int[] $blocked   削除に失敗させる記録の ID。
	 * @param int   $step      削除の試行 1 回で進める秒数。
	 * @return Guest_Request_Record 時計を差し替えた処理。
	 */
	private function make_timed_record( array &$attempted, array $blocked, int $step ): Guest_Request_Record {
		$clock = new \ArrayObject( array( 'now' => 1000.0 ) );
		add_filter(
			'pre_delete_post',
			static function ( $check, $post ) use ( &$attempted, $blocked, $clock, $step ) {
				if ( Guest_Request_Record::POST_TYPE !== $post->post_type ) {
					return $check;
				}
				$attempted[]  = (int) $post->ID;
				$clock['now'] = $clock['now'] + $step;
				return in_array( (int) $post->ID, $blocked, true ) ? false : $check;
			},
			10,
			2
		);
		return new class( $clock ) extends Guest_Request_Record {
			/** 時計。 @var \ArrayObject */
			private $clock;

			/**
			 * 時計を受け取る。
			 *
			 * @param \ArrayObject $clock 時計。
			 */
			public function __construct( $clock ) {
				$this->clock = $clock;
			}

			/**
			 * 差し替えた現在時刻を返す。
			 *
			 * @return float
			 */
			protected function now(): float {
				return (float) $this->clock['now'];
			}
		};
	}

	/**
	 * 予約済みの単発イベント（引数付き）を取得する。
	 *
	 * @return array[] 各イベントの引数の配列。
	 */
	private function pending_continuations(): array {
		$found = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( (array) ( $hooks[ Guest_Request_Record::CRON_HOOK ] ?? array() ) as $event ) {
				$found[] = $event['args'];
			}
		}
		return $found;
	}

	/** 時間の上限に達したら、次の削除を始めず、続きの単発イベントを 1 つだけ予約する。 */
	public function test_cleanup_schedules_continuation_when_time_limit_reached(): void {
		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->insert_record_with_delete_at( time() - 10 );
		}
		$attempted = array();
		// 上限は既定の 20 秒。1 回の削除で 10 秒進めるので、2 件消した時点で上限に達する。
		$record = $this->make_timed_record( $attempted, array(), 10 );
		$record->cleanup();

		$this->assertSame( array( $ids[0], $ids[1] ), $attempted, '上限に達したら次の削除を始めない' );
		$this->assertSame( 3, $this->count_expired_records() );
		$this->assertSame( array( array( $ids[1] ) ), $this->pending_continuations(), '続きを、最後に試した ID を引数にして予約する' );
		$this->assertFalse( get_option( 'vkbm_guest_request_cleanup_lock' ), 'ロックを解除する' );

		$record->cleanup();
		$this->assertCount( 1, $this->pending_continuations(), '単発イベントが重複しない' );
		$this->assertSame( 1, $this->count_expired_records() );

		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		( new Guest_Request_Record() )->cleanup( $ids[1] );
		$this->assertSame( 0, $this->count_expired_records() );
		$this->assertSame( array(), $this->pending_continuations(), '残りが無ければ予約しない' );
	}

	/** 時間の上限に 0 以下が渡されたら既定値として扱う。 */
	public function test_cleanup_time_limit_filter_non_positive_uses_default(): void {
		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		$this->insert_record_with_delete_at( time() - 10 );
		$this->insert_record_with_delete_at( time() - 10 );
		$zero = static function () {
			return 0;
		};
		add_filter( 'vkbm_guest_request_cleanup_time_limit', $zero );
		try {
			( new Guest_Request_Record() )->cleanup();
		} finally {
			remove_filter( 'vkbm_guest_request_cleanup_time_limit', $zero );
		}
		$this->assertSame( 0, $this->count_expired_records() );
	}

	/** 先頭側に削除できない記録が 200 件以上あっても、後ろの削除できる記録は消え、処理は終わる。 */
	public function test_cleanup_skips_undeletable_records(): void {
		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		$blocked = array();
		for ( $i = 0; $i < Guest_Request_Record::CLEANUP_BATCH_SIZE + 5; $i++ ) {
			$blocked[] = $this->insert_record_with_delete_at( time() - 10 );
		}
		$deletable = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$deletable[] = $this->insert_record_with_delete_at( time() - 10 );
		}
		$attempted = array();
		$record    = $this->make_timed_record( $attempted, $blocked, 0 );
		$record->cleanup();

		foreach ( $deletable as $id ) {
			$this->assertNull( get_post( $id ), '後ろの削除できる記録は消える' );
		}
		$this->assertSame( count( $blocked ), $this->count_expired_records(), '削除できない記録は残る' );
		$this->assertSame( array(), $this->pending_continuations(), '削除できない記録のために続きを予約しない' );
	}

	/** 削除できない記録が続いて時間切れになっても、続きの処理が後ろの記録を消す。 */
	public function test_cleanup_continuation_passes_undeletable_head(): void {
		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		$blocked = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$blocked[] = $this->insert_record_with_delete_at( time() - 10 );
		}
		$deletable = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$deletable[] = $this->insert_record_with_delete_at( time() - 10 );
		}
		$attempted = array();
		// 1 回の試行で 1 秒進む。20 回（失敗を含む）試した時点で上限に達する。
		$record = $this->make_timed_record( $attempted, $blocked, 1 );
		$record->cleanup();
		$this->assertCount( 20, $attempted );
		$events = $this->pending_continuations();
		$this->assertSame( array( array( $blocked[19] ) ), $events, '失敗した記録も含めて進めた ID を引き継ぐ' );

		wp_unschedule_hook( Guest_Request_Record::CRON_HOOK );
		$attempted = array();
		$record    = $this->make_timed_record( $attempted, $blocked, 1 );
		$record->cleanup( $events[0][0] );
		foreach ( $deletable as $id ) {
			$this->assertNull( get_post( $id ), '続きの処理で後ろの削除できる記録が消える' );
		}
		$this->assertSame( array(), $this->pending_continuations() );
	}

	/** 非公開の保存先とアンインストール対象を確認する。 */
	public function test_register_post_type(): void {
		$type = get_post_type_object( Guest_Request_Record::POST_TYPE );
		$this->assertFalse( $type->public );
		$this->assertFalse( $type->show_ui );
		$this->assertFalse( $type->show_in_rest );
		$this->assertFalse( $type->can_export );
		$this->assertSame( 'vkbm_guest_request', $type->capability_type );
		$this->assertTrue( $type->map_meta_cap );
		$this->assertSame( 'edit_vkbm_guest_requests', $type->cap->create_posts );
		$this->assertSame( 'edit_vkbm_guest_requests', $type->cap->edit_posts );
		$this->assertSame( 'delete_vkbm_guest_requests', $type->cap->delete_posts );
		$this->assertContains( Guest_Request_Record::POST_TYPE, Uninstaller::POST_TYPES );
	}

	/** 専用権限がない利用者は ID を知っていても削除できず、内部削除は動く。 */
	public function test_delete_requires_dedicated_capability(): void {
		foreach ( array( 'editor', 'administrator' ) as $role ) {
			$id = $this->create_request( 'capability-' . $role );
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertFalse( current_user_can( 'delete_post', $id ), $role );
			$this->assertTrue( Guest_Request_Record::delete( $id ), $role );
			$this->assertNull( get_post( $id ), $role );
		}
	}

	/** タブの空表示と理由の表示名を確認する。 */
	public function test_render_empty_states_and_reason_labels(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$page     = new Guest_Request_Page();
		$messages = array(
			'all'     => __( 'No incomplete requests are currently saved.', 'vk-booking-manager' ),
			'waiting' => __( 'No requests are awaiting confirmation.', 'vk-booking-manager' ),
			'expired' => __( 'No expired requests.', 'vk-booking-manager' ),
			'failed'  => __( 'No requests failed to become reservations.', 'vk-booking-manager' ),
		);
		foreach ( $messages as $state => $message ) {
			$_GET['state'] = $state;
			ob_start();
			$page->render();
			$html = ob_get_clean();
			$this->assertStringContainsString( $message, $html );
			$this->assertStringContainsString( 'aria-current="page"', $html );
		}
		unset( $_GET['state'] );
		$this->assertSame( __( 'A reservation could not be created.', 'vk-booking-manager' ), Guest_Request_Page::reason_label( 'unknown_code' ) );
		$this->assertSame( __( 'A reservation already exists for this customer at that time.', 'vk-booking-manager' ), Guest_Request_Page::reason_label( 'booking_time_conflict' ) );
	}

	/** 投稿 ID の名前を優先し、個人データを書き出せることを確認する。 */
	public function test_prepare_names_and_export(): void {
		$menu_id     = self::factory()->post->create( array( 'post_title' => 'Server plan' ) );
		$resource_id = self::factory()->post->create( array( 'post_title' => 'Server staff' ) );
		$hash        = hash( 'sha256', 'names-and-export' );
		$id          = Guest_Request_Record::prepare(
			$hash,
			array(
				'draft'      => array(
					'menu_id'     => $menu_id,
					'menu_label'  => 'Untrusted plan',
					'resource_id' => $resource_id,
					'staff_label' => 'Untrusted staff',
				),
				'guest'      => array(
					'name'  => 'Test',
					'email' => 'test@example.com',
					'phone' => '',
				),
				'created_at' => time(),
				'expires_at' => time() + 3600,
			),
			'slot'
		);
		$this->assertSame( 'Server plan', Guest_Request_Record::value( $id, 'menu_name' ) );
		$this->assertSame( 'Server staff', Guest_Request_Record::value( $id, 'resource_name' ) );
		$export = ( new Guest_Request_Record() )->export( 'test@example.com' );
		$this->assertCount( 1, $export['data'] );
		$this->assertSame( 'guest-request-' . $id, $export['data'][0]['item_id'] );
	}

	/** ID が無い場合は現在の投稿を参照せず、投稿タイトルのフィルターも通さない。 */
	public function test_prepare_uses_raw_titles_and_fallback_labels(): void {
		$menu_id         = self::factory()->post->create( array( 'post_title' => 'Plan & symbols' ) );
		$current         = self::factory()->post->create( array( 'post_title' => 'Current post' ) );
		$GLOBALS['post'] = get_post( $current ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- ID 0 の誤参照を再現するテスト。
		$title_filter    = static function () {
			return 'Filtered title';
		};
		add_filter( 'the_title', $title_filter );
		$id = $this->create_request(
			'raw-titles',
			array(
				'draft' => array(
					'menu_id'     => $menu_id,
					'resource_id' => 0,
					'staff_label' => 'Unassigned',
				),
			)
		);
		remove_filter( 'the_title', $title_filter );
		$this->assertSame( get_post_field( 'post_title', $menu_id ), Guest_Request_Record::value( $id, 'menu_name' ) );
		$this->assertSame( 'Unassigned', Guest_Request_Record::value( $id, 'resource_name' ) );
	}

	/** データを残す設定でも短期記録を消す。 */
	public function test_cleanup_current_site(): void {
		$now  = time();
		$hash = hash( 'sha256', 'uninstall' );
		$id   = Guest_Request_Record::prepare(
			$hash,
			array(
				'draft'      => array(
					'menu_id'     => 1,
					'resource_id' => 2,
					'slot'        => array(),
				),
				'guest'      => array(
					'name'  => 'Test',
					'email' => 'test@example.com',
					'phone' => '',
				),
				'created_at' => $now,
				'expires_at' => $now + 3600,
			),
			'slot'
		);
		$this->assertGreaterThan( 0, $id );
		update_option( Uninstaller::SETTINGS_OPTION, array( Uninstaller::SETTINGS_KEY => Uninstaller::MODE_KEEP ) );
		$this->assertSame( Uninstaller::MODE_KEEP, Uninstaller::cleanup_current_site() );
		$this->assertSame( 0, Guest_Request_Record::find( $hash ) );
	}
}
