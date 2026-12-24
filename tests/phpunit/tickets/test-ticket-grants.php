<?php
/**
 * 会員チケットの保存・境界・権限と削除のテスト。
 *
 * @package VKBookingManager
 */
use VKBookingManager\Tickets\Ticket_Grants;
use VKBookingManager\Tickets\Ticket_Store;
use VKBookingManager\Tickets\Ticket_Types;
use VKBookingManager\Tickets\Ticket_Lifecycle;

/**
 * 会員チケットの検証。
 *
 * @group tickets
 */
class Ticket_Grants_Test extends WP_UnitTestCase {
	/** @var int 会員。 */
	private $member;
	/** @var int 種類。 */
	private $type;
	/** @var Ticket_Grants 保存処理。 */
	private $service;

	/** スキーマをテストのトランザクションより先に作る。 */
	public static function wpSetUpBeforeClass( $factory ): void {
		( new Ticket_Store() )->upgrade();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}vkbm_ticket_movements" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}vkbm_ticket_grants" );
	}

	/**
	 * テスト本体のトランザクションの中では保存点を使う。
	 *
	 * @param string $query SQL。
	 * @return string SQL。
	 */
	public function transaction_query( string $query ): string {
		$queries = array(
			'START TRANSACTION' => 'SAVEPOINT ticket_test',
			'COMMIT'            => 'RELEASE SAVEPOINT ticket_test',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT ticket_test',
		);
		return $queries[ $query ] ?? $query;
	}

	/** テストの排他変換を片付ける。 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'transaction_query' ) );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** 会員と有効な種類を用意する。 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'query', array( $this, 'transaction_query' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->service = new Ticket_Grants();
		$menu          = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
			)
		);
		$this->type    = self::factory()->post->create(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'post_title'  => '月2回コース',
				'post_status' => 'draft',
			)
		);
		update_post_meta(
			$this->type,
			Ticket_Types::META_KEY,
			array(
				'grant_mode'     => 'monthly',
				'uses'           => 2,
				'validity_value' => null,
				'validity_unit'  => null,
				'menu_ids'       => array( $menu ),
			)
		);
		wp_update_post(
			array(
				'ID'          => $this->type,
				'post_status' => 'publish',
			)
		);
	}

	/** 確認画面と同じ予約集合を渡して操作する。 */
	private function write( $member, $action, $input, $operation ) {
		if ( in_array( $action, array( 'end', 'cancel' ), true ) ) {
			$grant = (int) ( $input['grant_id'] ?? 0 );
			$input['reservations_token'] = \VKBookingManager\Tickets\Ticket_Grant_Cancellation::token( $grant, $action, \VKBookingManager\Tickets\Ticket_Grant_Cancellation::reservations( $grant, $action ) );
		}
		return $this->service->write( $member, $action, $input, $operation );
	}

	/** @title 残り回数を示さない月は内訳も表示しない */
	public function test_remaining(): void {
		$admin  = new \VKBookingManager\Tickets\Ticket_Admin();
		$render = new ReflectionMethod( $admin, 'remaining' );
		$render->setAccessible( true );
		$today  = current_datetime()->format( 'Y-m-d' );
		$month  = substr( $today, 0, 7 );
		$cases  = array(
			array( 'test_condition_name' => '毎月券の利用中は内訳を表示', 'mode' => 'monthly', 'end' => null, 'cancelled' => null, 'expected' => true ),
			array( 'test_condition_name' => '回数券は内訳を表示', 'mode' => 'once', 'end' => null, 'cancelled' => null, 'expected' => true ),
			array( 'test_condition_name' => '毎月券の終了月より後は内訳を省略', 'mode' => 'monthly', 'end' => current_datetime()->modify( 'first day of last month' )->format( 'Y-m-d' ), 'cancelled' => null, 'expected' => false ),
			array( 'test_condition_name' => '毎月券の取り消し後は内訳を省略', 'mode' => 'monthly', 'end' => null, 'cancelled' => $today . ' 00:00:00', 'expected' => false ),
		);
		foreach ( $cases as $case ) {
			$grant = array(
				'grant_mode'   => $case['mode'],
				'starts_on'    => current_datetime()->modify( 'first day of last month' )->format( 'Y-m-d' ),
				'ends_on'      => $case['end'],
				'cancelled_at' => $case['cancelled'],
				'uses'         => 2,
				'movements'    => array( array( 'kind' => 'consume', 'delta' => -1, 'target_month' => $month ) ),
			);
			ob_start();
			$render->invoke( $admin, $grant, $today );
			$html = ob_get_clean();
			$this->assertSame( $case['expected'], false !== strpos( $html, 'class="description"' ), $case['test_condition_name'] );
			$this->assertSame( ! $case['expected'], false !== strpos( $html, '—' ), $case['test_condition_name'] );
		}
	}

	/** 利用中だけ削除を外し、理由全体から編集画面へ移動できる。 */
	public function test_row_actions(): void {
		$handler = new Ticket_Types();
		$actions = array( 'edit' => 'edit', 'trash' => 'trash', 'delete' => 'delete' );
		$this->assertNotWPError( $this->grant() );
		$unused = self::factory()->post->create( array( 'post_type' => Ticket_Types::POST_TYPE ) );
		foreach ( array( $this->type => true, $unused => false ) as $type_id => $in_use ) {
			$result = $handler->row_actions( $actions, get_post( $type_id ) );
			$this->assertSame( 'edit', $result['edit'] );
			if ( $in_use ) {
				$this->assertArrayNotHasKey( 'trash', $result );
				$this->assertArrayNotHasKey( 'delete', $result );
				$this->assertSame(
					'<a class="no-break" href="' . esc_url( get_edit_post_link( $this->type ) ) . '">' . esc_html__( 'In use: cannot be deleted', 'vk-booking-manager' ) . '</a>',
					$result['in_use']
				);
			} else {
				$this->assertArrayNotHasKey( 'in_use', $result );
				$this->assertSame( 'trash', $result['trash'] );
				$this->assertSame( 'delete', $result['delete'] );
			}
		}
	}

	/**
	 * 基本条件で付与する。
	 *
	 * @param array       $input 上書き値。
	 * @param string|null $operation 操作ID。
	 * @return mixed 保存結果。
	 */
	private function grant( array $input = array(), ?string $operation = null ) {
		return $this->write(
			$this->member,
			'grant',
			array_merge(
				array(
					'type_id'   => $this->type,
					'starts_on' => current_datetime()->format( 'Y-m' ),
				),
				$input
			),
			$operation ?? wp_generate_uuid4()
		);
	}

	/**
	 * 最新の付与を返す。
	 *
	 * @return array 付与。
	 */
	private function latest(): array {
		return $this->service->for_users( array( $this->member ) )[0];
	}

	/** 月末丸め・うるう年・暦日の境界を照合する。 */
	public function test_expiry(): void {
		$cases = array(
			array(
				'test_condition_name' => '平年の月末へ丸める',
				'start'               => '2027-01-31',
				'value'               => 1,
				'unit'                => 'months',
				'expected'            => '2027-02-28',
			),
			array(
				'test_condition_name' => 'うるう年の月末へ丸める',
				'start'               => '2028-01-31',
				'value'               => 1,
				'unit'                => 'months',
				'expected'            => '2028-02-29',
			),
			array(
				'test_condition_name' => '付与日を含む翌日まで',
				'start'               => '2027-04-10',
				'value'               => 1,
				'unit'                => 'days',
				'expected'            => '2027-04-11',
			),
			array(
				'test_condition_name' => '夏時間をまたぐ暦日の加算',
				'start'               => '2027-03-13',
				'value'               => 2,
				'unit'                => 'days',
				'expected'            => '2027-03-15',
			),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case['expected'], Ticket_Grants::expiry( $case['start'], $case['value'], $case['unit'] ), $case['test_condition_name'] );
		}
		$this->assertNull( Ticket_Grants::date( '2027-02-29' ) );
	}

	/** 今月・来月・追加・無制限と各終了状態を照合する。 */
	public function test_balance(): void {
		$base  = array(
			'grant_mode'   => 'monthly',
			'uses'         => 2,
			'starts_on'    => '2027-01-01',
			'ends_on'      => null,
			'cancelled_at' => null,
			'movements'    => array(
				array(
					'target_month' => '2027-01',
					'delta'        => 3,
				),
			),
		);
		$cases = array(
			array(
				'test_condition_name' => '今月にだけ追加',
				'values'              => array(),
				'day'                 => '2027-01-31',
				'expected'            => array(
					'state'     => 'active',
					'remaining' => 5,
					'delta'     => 3,
				),
			),
			array(
				'test_condition_name' => '来月に繰り越さない',
				'values'              => array(),
				'day'                 => '2027-02-01',
				'expected'            => array(
					'state'     => 'active',
					'remaining' => 2,
					'delta'     => 0,
				),
			),
			array(
				'test_condition_name' => '無制限',
				'values'              => array( 'uses' => null ),
				'day'                 => '2027-02-01',
				'expected'            => array(
					'state'     => 'active',
					'remaining' => null,
					'delta'     => 0,
				),
			),
			array(
				'test_condition_name' => '最終日も含む',
				'values'              => array( 'ends_on' => '2027-01-31' ),
				'day'                 => '2027-01-31',
				'expected'            => array(
					'state'     => 'ending',
					'remaining' => 5,
					'delta'     => 3,
				),
			),
			array(
				'test_condition_name' => '終了後',
				'values'              => array( 'ends_on' => '2027-01-31' ),
				'day'                 => '2027-02-01',
				'expected'            => array(
					'state'     => 'ended',
					'remaining' => 2,
					'delta'     => 0,
				),
			),
			array(
				'test_condition_name' => 'まとめては期限切れ',
				'values'              => array(
					'grant_mode' => 'once',
					'ends_on'    => '2027-01-31',
				),
				'day'                 => '2027-02-01',
				'expected'            => array(
					'state'     => 'expired',
					'remaining' => 5,
					'delta'     => 3,
				),
			),
			array(
				'test_condition_name' => '取り消し済み',
				'values'              => array( 'cancelled_at' => '2027-01-01 01:00:00' ),
				'day'                 => '2027-02-01',
				'expected'            => array(
					'state'     => 'cancelled',
					'remaining' => 2,
					'delta'     => 0,
				),
			),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case['expected'], Ticket_Grants::balance( array_merge( $base, $case['values'] ), $case['day'] ), $case['test_condition_name'] );
		}
	}

	/** 二重送信と月額の重複を拒否し、追加・取り消し・復元を記録する。 */
	public function test_write(): void {
		$operation = wp_generate_uuid4();
		$first     = $this->grant( array(), $operation );
		$this->assertIsInt( $first );
		$this->assertSame( $first, $this->grant( array(), $operation ) );
		$this->assertCount( 1, $this->service->for_users( array( $this->member ) ) );
		$this->assertWPError( $this->grant() );
		$grant = $this->latest();
		$input = array(
			'grant_id'     => $grant['id'],
			'uses'         => 3,
			'target_month' => current_datetime()->format( 'Y-m' ),
			'memo'         => '内部の記録',
		);
		$added = $this->write( $this->member, 'add', $input, wp_generate_uuid4() );
		$this->assertIsInt( $added );
		$this->assertSame( 5, Ticket_Grants::balance( $this->latest(), current_datetime()->format( 'Y-m-d' ) )['remaining'] );
		$input['movement_id'] = $added;
		$this->assertIsInt( $this->write( $this->member, 'reverse', $input, wp_generate_uuid4() ) );
		$this->assertWPError( $this->write( $this->member, 'reverse', $input, wp_generate_uuid4() ) );
		$this->assertSame( 2, Ticket_Grants::balance( $this->latest(), current_datetime()->format( 'Y-m-d' ) )['remaining'] );
		$this->assertIsInt( $this->write( $this->member, 'end', $input, wp_generate_uuid4() ) );
		$this->assertSame( current_datetime()->format( 'Y-m-t' ), $this->latest()['ends_on'] );
		$this->assertIsInt( $this->write( $this->member, 'restore', $input, wp_generate_uuid4() ) );
		$this->assertNull( $this->latest()['ends_on'] );
		$this->assertIsInt( $this->write( $this->member, 'cancel', $input, wp_generate_uuid4() ) );
		$this->assertIsInt( $this->grant() );
		$this->assertWPError( $this->write( $this->member, 'restore', $input, wp_generate_uuid4() ) );
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertWPError( $this->write( $other, 'cancel', $input, wp_generate_uuid4() ) );
	}

	/** まとめての変更回数・期限・種類変更の独立性を確認する。 */
	public function test_write_once(): void {
		$rules = get_post_meta( $this->type, Ticket_Types::META_KEY, true );
		$rules = array_merge(
			$rules,
			array(
				'grant_mode'     => 'once',
				'uses'           => 10,
				'validity_value' => 3,
				'validity_unit'  => 'months',
			)
		);
		update_post_meta( $this->type, Ticket_Types::META_KEY, $rules );
		$this->assertIsInt(
			$this->grant(
				array(
					'starts_on' => current_datetime()->format( 'Y-m-d' ),
					'uses'      => 6,
				)
			)
		);
		$grant = $this->latest();
		$this->assertSame( 6, (int) $grant['uses'] );
		$this->assertSame( Ticket_Grants::expiry( $grant['starts_on'], 3, 'months' ), $grant['ends_on'] );
		update_post_meta( $this->type, Ticket_Types::META_KEY, array_merge( $rules, array( 'uses' => 5 ) ) );
		$this->assertSame( 6, (int) $this->latest()['uses'] );
		$this->assertWPError( $this->grant( array( 'starts_on' => '2020-01-01' ) ) );
		$this->assertWPError(
			$this->grant(
				array(
					'starts_on' => current_datetime()->format( 'Y-m-d' ),
					'uses'      => 10000,
				)
			)
		);
		update_post_meta( $this->type, '_vkbm_ticket_stopped', '1' );
		$this->assertWPError( $this->grant( array( 'starts_on' => current_datetime()->format( 'Y-m-d' ) ) ) );
	}

	/** 権限の組み合わせと本人・店舗側への付与禁止を照合する。 */
	public function test_can_manage(): void {
		$cases = array(
			array(
				'test_condition_name' => '管理者',
				'role'                => 'administrator',
				'caps'                => array(),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '事業者',
				'role'                => 'provider_owner',
				'caps'                => array(),
				'expected'            => true,
			),
			array(
				'test_condition_name' => 'サイトオーナー',
				'role'                => 'provider_site_owner',
				'caps'                => array(),
				'expected'            => true,
			),
			array(
				'test_condition_name' => 'スタッフ相当',
				'role'                => 'subscriber',
				'caps'                => array( 'vkbm_manage_own_reservations' ),
				'expected'            => false,
			),
			array(
				'test_condition_name' => '購読者本人',
				'role'                => 'subscriber',
				'caps'                => array(),
				'expected'            => false,
			),
			array(
				'test_condition_name' => 'ユーザー一覧の権限なし',
				'role'                => 'subscriber',
				'caps'                => array( 'vkbm_manage_reservations' ),
				'expected'            => false,
			),
		);
		foreach ( $cases as $case ) {
			$id   = self::factory()->user->create( array( 'role' => $case['role'] ) );
			$user = get_userdata( $id );
			foreach ( $case['caps'] as $cap ) {
				$user->add_cap( $cap );
			}
			wp_set_current_user( $id );
			$this->assertSame( $case['expected'], Ticket_Grants::can_manage(), $case['test_condition_name'] );
			if ( ! $case['expected'] ) {
				$this->assertWPError( $this->grant() );
			}
		}
	}

	/** 種類削除・個人データと会員削除を照合する。 */
	public function test_delete_member(): void {
		$this->assertIsInt( $this->grant() );
		$this->assertFalse( wp_trash_post( $this->type ) );
		$this->assertFalse( wp_delete_post( $this->type, true ) );
		$lifecycle = new Ticket_Lifecycle();
		$email     = get_userdata( $this->member )->user_email;
		$export    = $lifecycle->export( $email );
		$this->assertCount( 1, $export['data'] );
		$this->assertStringNotContainsString( 'actor_id', wp_json_encode( $export ) );
		$this->assertStringNotContainsString( 'memo', wp_json_encode( $export ) );
		$this->assertTrue( $lifecycle->erase( $email )['done'] );
		$this->assertSame( array(), $this->service->for_users( array( $this->member ) ) );
		$this->assertIsInt( $this->grant() );
		wp_delete_user( $this->member );
		$this->assertSame( array(), $this->service->for_users( array( $this->member ) ) );
		$this->assertInstanceOf( WP_Post::class, wp_delete_post( $this->type, true ) );
	}
	/** スキーマ確認の失敗では版を残さず、次回に再試行する。 */
	public function test_upgrade(): void {
		delete_option( 'vkbm_ticket_schema' );
		$fail = static function ( $query ) {
			return str_starts_with( $query, 'SHOW TABLE STATUS' ) ? "SHOW TABLE STATUS WHERE Name = 'vkbm_missing_schema_table'" : $query;
		};
		add_filter( 'query', $fail );
		try {
			$this->assertFalse( ( new Ticket_Store() )->upgrade() );
			$this->assertFalse( get_option( 'vkbm_ticket_schema' ) );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertTrue( ( new Ticket_Store() )->upgrade() );
		$this->assertSame( Ticket_Store::VERSION, get_option( 'vkbm_ticket_schema' ) );
	}

	/** 会員検索とプロフィールの公開範囲を照合する。 */
	public function test_profile(): void {
		$user  = get_userdata( $this->member );
		$admin = new \VKBookingManager\Tickets\Ticket_Admin();
		update_user_meta( $this->member, 'vkbm_kana_name', 'テストカイイン' );
		$query = new WP_User_Query( array( 'vkbm_ticket_search' => 'テストカイイン' ) );
		$this->assertContains( $this->member, array_map( 'intval', wp_list_pluck( $query->get_results(), 'ID' ) ) );
		ob_start();
		$admin->profile( $user );
		$output = ob_get_clean();
		$this->assertStringContainsString( 'vkbm-member-tickets', $output );
		wp_set_current_user( $this->member );
		ob_start();
		$admin->profile( $user );
		$this->assertSame( '', ob_get_clean() );
	}

	/** サイト離脱でも付与と記録が消える。 */
	public function test_remove_member(): void {
		$this->assertIsInt( $this->grant() );
		( new Ticket_Lifecycle() )->remove_member( $this->member, get_current_blog_id() );
		$this->assertSame( array(), $this->service->for_users( array( $this->member ) ) );
		$this->assertTrue( Ticket_Grants::eligible( $this->member ) );
	}
	/** 終了した付与のある会員だけをページング前に抽出する。 */
	public function test_member_search(): void {
		$this->assertIsInt( $this->grant() );
		$grant = $this->latest();
		$this->assertIsInt( $this->write( $this->member, 'cancel', array( 'grant_id' => $grant['id'] ), wp_generate_uuid4() ) );
		$cases = array(
			array(
				'test_condition_name' => '終了した付与のある会員',
				'args'                => array( 'vkbm_ticket_ended' => true ),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '終了とメールの一致',
				'args'                => array(
					'vkbm_ticket_ended'  => true,
					'vkbm_ticket_search' => get_userdata( $this->member )->user_email,
				),
				'expected'            => true,
			),
			array(
				'test_condition_name' => '終了でも名前が不一致',
				'args'                => array(
					'vkbm_ticket_ended'  => true,
					'vkbm_ticket_search' => '存在しない会員名',
				),
				'expected'            => false,
			),
		);
		foreach ( $cases as $case ) {
			$query = new WP_User_Query( $case['args'] );
			$this->assertSame( $case['expected'], in_array( $this->member, array_map( 'intval', wp_list_pluck( $query->get_results(), 'ID' ) ), true ), $case['test_condition_name'] );
		}
	}
	/** 取り消しの復元は直前の操作だけを戻す。 */
	public function test_restore_preserves_end(): void {
		$this->assertIsInt( $this->grant() );
		$id = $this->latest()['id'];
		foreach ( array( 'end', 'cancel', 'restore' ) as $action ) {
			$this->assertIsInt( $this->write( $this->member, $action, array( 'grant_id' => $id ), wp_generate_uuid4() ) );
		}
		$this->assertSame( current_datetime()->format( 'Y-m-t' ), $this->latest()['ends_on'] );
		$this->assertNull( $this->latest()['cancelled_at'] );
	}

	/** 表示・検索・種類の絞り込みをまとめて検証する。 */
	public function test_render_member_filters(): void {
		$original = $_GET;
		update_user_meta( $this->member, 'last_name', '佐藤' );
		update_user_meta( $this->member, 'first_name', '花子' );
		wp_update_user( array( 'ID' => $this->member, 'display_name' => '佐藤　花子' ) );
		$admin = new \VKBookingManager\Tickets\Ticket_Admin();
		foreach ( array( '佐藤花子', '佐藤 花子', '佐藤　花子', '花子佐藤', '不存在' ) as $keyword ) {
			$query = new WP_User_Query( array( 'vkbm_ticket_search' => $keyword ) );
			$this->assertSame( '不存在' !== $keyword, in_array( $this->member, array_map( 'intval', wp_list_pluck( $query->get_results(), 'ID' ) ), true ), $keyword );
		}
		$this->assertIsInt( $this->grant() );
		// ページ送りも出る件数で、種類・状態・検索条件の維持を確かめる。
		global $wpdb;
		$copy = $this->latest();
		unset( $copy['id'], $copy['movements'] );
		for ( $i = 0; $i < 30; ++$i ) {
			$copy['user_id'] = self::factory()->user->create( array( 'role' => 'subscriber', 'last_name' => '佐藤', 'first_name' => '花子' ) );
			$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_grants', $copy );
		}
		try {
			$_GET = array( 's' => '佐藤花子', 'ticket_type' => $this->type, 'ticket_state' => 'active' );
			ob_start();
			$admin->render();
			$html = ob_get_clean();
			$this->assertStringContainsString( '佐藤 花子', $html );
			$this->assertStringContainsString( 'name="ticket_type"', $html );
			$this->assertMatchesRegularExpression( '/value="' . $this->type . '"\s+selected=/', $html );
			$this->assertSame( 1, substr_count( $html, '<table' ) );
			$this->assertStringContainsString( 'ticket_type=' . $this->type, $html );
			$this->assertStringContainsString( 'ticket_state=active', $html );
			$this->assertStringContainsString( 'paged=2', $html );
			$_GET = array( 'member' => $this->member );
			ob_start();
			$admin->render();
			$html = ob_get_clean();
			$this->assertStringContainsString( '佐藤 花子', $html );
			$this->assertStringNotContainsString( '<section><h2>', $html );
		} finally {
			$_GET = $original;
		}
	}

	/** 状態と対象月で画面と保存が同じ操作を許可する。 */
	public function test_addition_months(): void {
		$this->assertIsInt( $this->grant() );
		$grant  = $this->latest();
		$first  = current_datetime()->modify( 'first day of this month' );
		$months = array();
		for ( $offset = 0; $offset <= 12; ++$offset ) {
			$months[] = $first->modify( '+' . $offset . ' months' )->format( 'Y-m' );
		}
		$cases = array(
			array(
				'start'    => $months[0] . '-01',
				'end'      => null,
				'cancel'   => null,
				'expected' => $months,
				'can_end'  => true,
			),
			array(
				'start'    => $months[1] . '-01',
				'end'      => null,
				'cancel'   => null,
				'expected' => array_slice( $months, 1 ),
				'can_end'  => false,
			),
			array(
				'start'    => $months[2] . '-01',
				'end'      => null,
				'cancel'   => null,
				'expected' => array_slice( $months, 2 ),
				'can_end'  => false,
			),
			array(
				'start'    => $months[12] . '-01',
				'end'      => null,
				'cancel'   => null,
				'expected' => array( $months[12] ),
				'can_end'  => false,
			),
			array(
				'start'    => $months[0] . '-01',
				'end'      => $first->format( 'Y-m-t' ),
				'cancel'   => null,
				'expected' => array( $months[0] ),
				'can_end'  => false,
			),
			array(
				'start'    => $months[0] . '-01',
				'end'      => null,
				'cancel'   => current_time( 'mysql', true ),
				'expected' => array(),
				'can_end'  => false,
			),
		);
		foreach ( $cases as $case ) {
			$item = array_merge(
				$grant,
				array(
					'starts_on'    => $case['start'],
					'ends_on'      => $case['end'],
					'cancelled_at' => $case['cancel'],
				)
			);
			$this->assertSame( $case['expected'], Ticket_Grants::addition_months( $item ) );
			$this->assertSame( $case['can_end'], Ticket_Grants::can_end( $item ) );
		}
	}

	/** 12ヶ月先までの追加を保存し、範囲外と期間外は記録を作らない。 */
	public function test_write_future_additions(): void {
		$this->assertIsInt( $this->grant() );
		$grant = $this->latest();
		$first = current_datetime()->modify( 'first day of this month' );
		$cases = array(
			array(
				'offset'   => 2,
				'accepted' => true,
			),
			array(
				'offset'   => 12,
				'accepted' => true,
			),
			array(
				'offset'   => 13,
				'accepted' => false,
			),
			array(
				'offset'   => -1,
				'accepted' => false,
			),
		);
		foreach ( $cases as $case ) {
			$month  = $first->modify( sprintf( '%+d months', $case['offset'] ) )->format( 'Y-m' );
			$before = count( $this->latest()['movements'] );
			$result = $this->write(
				$this->member,
				'add',
				array(
					'grant_id'     => $grant['id'],
					'target_month' => $month,
					'uses'         => 3,
				),
				wp_generate_uuid4()
			);
			$this->assertSame( $case['accepted'], ! is_wp_error( $result ), $month );
			$this->assertCount( $before + ( $case['accepted'] ? 1 : 0 ), $this->latest()['movements'] );
			if ( $case['accepted'] ) {
				$this->assertSame( 5, Ticket_Grants::balance( $this->latest(), $month . '-01' )['remaining'] );
			}
		}
		// 月末終了後は12ヶ月以内の月であっても追加しない。
		$this->assertIsInt( $this->write( $this->member, 'end', array( 'grant_id' => $grant['id'] ), wp_generate_uuid4() ) );
		$this->assertWPError(
			$this->write(
				$this->member,
				'add',
				array(
					'grant_id'     => $grant['id'],
					'target_month' => $first->modify( '+2 months' )->format( 'Y-m' ),
					'uses'         => 1,
				),
				wp_generate_uuid4()
			)
		);
	}

	/** 選べる全月に年月と残数プレビューの元データを渡す。 */
	public function test_controls_future_additions(): void {
		$this->assertIsInt( $this->grant() );
		$grant    = $this->latest();
		$admin    = new \VKBookingManager\Tickets\Ticket_Admin();
		$controls = new ReflectionMethod( $admin, 'controls' );
		$controls->setAccessible( true );
		ob_start();
		$controls->invoke( $admin, $grant, $this->member, false );
		$html     = ob_get_clean();
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath   = new DOMXPath( $document );
		$options = $xpath->query( '//select[@name="target_month"]/option' );
		$this->assertSame( 13, $options->length );
		$preview = $xpath->query( '//output[@data-ticket-preview]' )->item( 0 );
		$data    = json_decode( $preview->getAttribute( 'data-ticket-preview' ), true );
		foreach ( $options as $option ) {
			$month = $option->getAttribute( 'value' );
			$this->assertSame( 2, $data['add_balances'][ $month ] );
			$this->assertSame( wp_date( __( 'F Y', 'vk-booking-manager' ), Ticket_Grants::date( $month . '-01' )->getTimestamp() ), $option->textContent );
		}
	}

	/** 消去なし・成功・失敗の報告は一度で完了する。 */
	public function test_erase_results(): void {
		$email = get_userdata( $this->member )->user_email;
		$lifecycle = new Ticket_Lifecycle();
		$this->assertFalse( $lifecycle->erase( $email )['items_removed'] );
		$this->assertIsInt( $this->grant() );
		$failed = new class() extends Ticket_Lifecycle {
			public function delete_member( int $id ): bool { return false; }
		};
		$result = $failed->erase( $email );
		$this->assertTrue( $result['done'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertFalse( $result['items_removed'] );
		$this->assertNotEmpty( $result['messages'] );
		$this->assertTrue( $lifecycle->erase( $email )['items_removed'] );
	}

	/** 種類の削除案内には名前・理由・代わりの操作・戻る先を含む。 */
	public function test_deletion_message(): void {
		$this->assertIsInt( $this->grant() );
		$post = get_post( $this->type );
		$admin = new \VKBookingManager\Tickets\Ticket_Admin();
		$this->assertFalse( $admin->type_checkbox( true, $post ) );
		$message = Ticket_Lifecycle::deletion_message( $post );
		$this->assertStringContainsString( $post->post_title, $message );
		$this->assertStringContainsString( 'post=' . $post->ID, $message );
		$this->assertStringContainsString( 'edit.php?post_type=', $message );
	}

	/** サイト切替のフックにスキーマ作成がない。 */
	public function test_register_no_switch_upgrade(): void {
		$store = new Ticket_Store();
		$store->register();
		$this->assertFalse( has_action( 'switch_blog', array( $store, 'upgrade' ) ) );
		remove_action( 'init', array( $store, 'upgrade' ), 5 );
		remove_action( 'wp_initialize_site', array( $store, 'initialize_site' ), 200 );
	}

	/** 全所属サイトの会員記録を削除し、切替ではテーブルを作らない。 */
	public function test_delete_network_member(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'マルチサイトで検証する。' );
		}
		global $wpdb;
		$sites = array();
		$store = new Ticket_Store();
		try {
			foreach ( array( array(), array( 'archived' => 1 ), array( 'spam' => 1 ), array( 'deleted' => 1 ) ) as $flags ) {
				$blog = self::factory()->blog->create();
				$sites[] = $blog;
				add_user_to_blog( $blog, $this->member, 'subscriber' );
				switch_to_blog( $blog );
				$this->assertFalse( get_option( 'vkbm_ticket_schema' ) );
				$store->upgrade();
				$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_grants', array( 'user_id' => $this->member, 'type_id' => 1, 'name' => '削除するチケット', 'grant_mode' => 'monthly', 'starts_on' => '2026-01-01', 'created_at' => '2026-01-01 00:00:00' ) );
				$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_movements', array( 'grant_id' => $wpdb->insert_id, 'kind' => 'grant', 'operation_id' => wp_generate_uuid4(), 'memo' => '店舗メモ', 'created_at' => '2026-01-01 00:00:00' ) );
				restore_current_blog();
				foreach ( $flags as $key => $value ) {
					update_blog_status( $blog, $key, $value );
				}
			}
			( new Ticket_Lifecycle() )->delete_network_member( $this->member );
			foreach ( $sites as $blog ) {
				switch_to_blog( $blog );
				$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_grants" ) );
				$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}vkbm_ticket_movements" ) );
				// 全削除のあと、戻る操作で作り直されないことも検証する。
				$wpdb->query( "DROP TABLE {$wpdb->prefix}vkbm_ticket_grants, {$wpdb->prefix}vkbm_ticket_movements" );
				delete_option( 'vkbm_ticket_schema' );
				restore_current_blog();
				switch_to_blog( $blog );
				$this->assertFalse( get_option( 'vkbm_ticket_schema' ) );
				$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'vkbm_ticket_grants' ) ) ) );
				restore_current_blog();
			}
		} finally {
			foreach ( $sites as $blog ) {
				wp_delete_site( $blog );
			}
		}
	}

	/** 表示する操作も保存と同じ条件で絞る。 */
	public function test_controls_and_history_conditions(): void {
		$this->assertIsInt( $this->grant() );
		$grant = $this->latest();
		$admin = new \VKBookingManager\Tickets\Ticket_Admin();
		$controls = new ReflectionMethod( $admin, 'controls' );
		$controls->setAccessible( true );
		$history = new ReflectionMethod( $admin, 'history' );
		$history->setAccessible( true );
		$next = current_datetime()->modify( 'first day of next month' )->format( 'Y-m-d' );
		$cases = array(
			array( 'changes' => array(), 'add' => true, 'end' => true, 'reverse' => true ),
			array( 'changes' => array( 'starts_on' => $next ), 'add' => true, 'end' => false, 'reverse' => false ),
			array( 'changes' => array( 'starts_on' => current_datetime()->modify( 'first day of this month' )->modify( '+2 months' )->format( 'Y-m-d' ) ), 'add' => true, 'end' => false, 'reverse' => false ),
			array( 'changes' => array( 'ends_on' => current_datetime()->format( 'Y-m-t' ) ), 'add' => true, 'end' => false, 'reverse' => true ),
			array( 'changes' => array( 'cancelled_at' => current_time( 'mysql', true ) ), 'add' => false, 'end' => false, 'reverse' => false ),
			array( 'changes' => array( 'ends_on' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ), 'add' => false, 'end' => false, 'reverse' => false ),
			array( 'changes' => array( 'uses' => null ), 'add' => false, 'end' => true, 'reverse' => false ),
		);
		foreach ( $cases as $case ) {
			$item = array_merge( $grant, $case['changes'] );
			ob_start();
			$controls->invoke( $admin, $item, $this->member, ! Ticket_Grants::can_adjust( $item ) && null !== $item['uses'] );
			$html = ob_get_clean();
			$this->assertSame( $case['add'], str_contains( $html, 'name="target_month"' ) );
			$this->assertSame( $case['end'], str_contains( $html, 'value="end" checked' ) );
			$item['movements'][] = array( 'id' => 999, 'grant_id' => $item['id'], 'actor_id' => get_current_user_id(), 'reverses_id' => null, 'kind' => 'add', 'delta' => 1, 'target_month' => current_datetime()->format( 'Y-m' ), 'created_at' => current_time( 'mysql', true ), 'memo' => '' );
			ob_start();
			$history->invoke( $admin, array( $item ), $this->member );
			$html = ob_get_clean();
			$this->assertSame( $case['reverse'], str_contains( $html, 'value="reverse"' ) );
		}
	}

	/** 専用テーブル更新後の一覧をキャッシュせず再取得する。 */
	public function test_listing_cache_results(): void {
		$this->assertIsInt( $this->grant() );
		$grant = $this->latest();
		$admin = new \VKBookingManager\Tickets\Ticket_Admin();
		$original = $_GET;
		$_GET = array( 'ticket_state' => 'ended' );
		// 会員情報を変えずに、専用テーブルだけを更新する。
		try {
			foreach ( array( false, true, false ) as $cancelled ) {
				if ( $cancelled ) {
					$this->assertIsInt( $this->write( $this->member, 'cancel', array( 'grant_id' => $grant['id'] ), wp_generate_uuid4() ) );
				} elseif ( $this->latest()['cancelled_at'] ) {
					$this->assertIsInt( $this->write( $this->member, 'restore', array( 'grant_id' => $grant['id'] ), wp_generate_uuid4() ) );
				}
				$check = static function ( $query ) {
					if ( $query->get( 'vkbm_ticket_order' ) ) {
						self::assertFalse( $query->get( 'cache_results' ) );
					}
				};
				add_action( 'pre_get_users', $check );
				ob_start();
				$admin->render();
				$html = ob_get_clean();
				remove_action( 'pre_get_users', $check );
				$this->assertSame( $cancelled, str_contains( $html, 'member=' . $this->member . '&' ) || str_contains( $html, 'member=' . $this->member . '"' ) );
			}
		} finally {
			$_GET = $original;
		}
	}

	/** 操作表の各状態・対象月で表示と保存を突き合わせる。 */
	public function test_operation_matrix(): void {
		global $wpdb;
		$this->assertIsInt( $this->grant() );
		$base     = $this->latest();
		$admin    = new \VKBookingManager\Tickets\Ticket_Admin();
		$controls = new ReflectionMethod( $admin, 'controls' );
		$controls->setAccessible( true );
		$history = new ReflectionMethod( $admin, 'history' );
		$history->setAccessible( true );
		$now    = current_datetime();
		$months = array( $now->format( 'Y-m' ), $now->modify( 'first day of next month' )->format( 'Y-m' ) );
		// 期待値の順は追加、追加取り消し、月末終了、取り消し、復元。
		$cases = array(
			array( '開始前', array( 'starts_on' => $months[1] . '-01' ), array( array( false, false, false, true, false ), array( true, true, false, true, false ) ) ),
			array( '再来月開始', array( 'starts_on' => $now->modify( 'first day of this month' )->modify( '+2 months' )->format( 'Y-m-d' ) ), array( array( false, false, false, true, false ), array( false, false, false, true, false ) ) ),
			array( '利用中', array(), array( array( true, true, true, true, false ), array( true, true, true, true, false ) ) ),
			array( '今月末で終了', array( 'ends_on' => $now->format( 'Y-m-t' ) ), array( array( true, true, false, true, true ), array( false, false, false, true, true ) ) ),
			array(
				'期限切れ',
				array(
					'grant_mode' => 'once',
					'starts_on'  => $now->modify( '-2 months' )->format( 'Y-m-d' ),
					'ends_on'    => $now->modify( '-1 day' )->format( 'Y-m-d' ),
				),
				array( array( false, false, false, false, false ), array( false, false, false, false, false ) ),
			),
			array(
				'終了',
				array(
					'starts_on' => $now->modify( '-2 months' )->format( 'Y-m-d' ),
					'ends_on'   => $now->modify( '-1 day' )->format( 'Y-m-d' ),
				),
				array( array( false, false, false, false, false ), array( false, false, false, false, false ) ),
			),
			array( '取り消し済み', array( 'cancelled_at' => current_time( 'mysql', true ) ), array( array( false, false, false, false, true ), array( false, false, false, false, true ) ) ),
		);
		foreach ( $cases as list( $label, $changes, $expected ) ) {
			foreach ( $months as $index => $month ) {
				foreach ( array( 'add', 'reverse', 'end', 'cancel', 'restore' ) as $action_index => $action ) {
					// 操作ごとに初期状態へ戻し、前の成功操作の影響を除く。
					$item = array_merge( $base, $changes );
					$row  = $item;
					unset( $row['id'], $row['movements'] );
					$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', $row, array( 'id' => $item['id'] ) );
					$wpdb->delete( $wpdb->prefix . 'vkbm_ticket_movements', array( 'grant_id' => $item['id'] ) );
					$movement = array(
						'grant_id'     => $item['id'],
						'kind'         => 'add',
						'delta'        => 1,
						'target_month' => 'once' === $item['grant_mode'] ? '' : $month,
						'actor_id'     => get_current_user_id(),
						'created_at'   => current_time( 'mysql', true ),
						'memo'         => '',
						'operation_id' => wp_generate_uuid4(),
					);
					$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_movements', $movement );
					$movement['id']    = $wpdb->insert_id;
					$item['movements'] = array( $movement );
					$ended             = in_array( Ticket_Grants::balance( $item, $now->format( 'Y-m-d' ) )['state'], array( 'expired', 'ended', 'cancelled' ), true );
					ob_start();
					$controls->invoke( $admin, $item, $this->member, $ended );
					$html = ob_get_clean();
					ob_start();
					$history->invoke( $admin, array( $item ), $this->member );
					$history_html = ob_get_clean();
					$visible      = array(
						'add'     => str_contains( $html, '<option value="' . $month . '"' ),
						'reverse' => str_contains( $history_html, 'value="reverse"' ),
						'end'     => str_contains( $html, 'value="end"' ),
						'cancel'  => str_contains( $html, 'value="cancel"' ),
						'restore' => str_contains( $html, 'value="restore"' ),
					);
					$message      = $label . ' / ' . $month . ' / ' . $action;
					$this->assertSame( $expected[ $index ][ $action_index ], $visible[ $action ], $message . ' 表示' );
					$result = $this->write(
						$this->member,
						$action,
						array(
							'grant_id'     => $item['id'],
							'movement_id'  => $movement['id'],
							'uses'         => 1,
							'target_month' => $month,
						),
						wp_generate_uuid4()
					);
					$this->assertSame( $expected[ $index ][ $action_index ], ! is_wp_error( $result ), $message . ' 保存' );
				}
			}
		}
	}

	/** 終了状態に来月の回数を表示せず、種類名とサイトの今日をプレビューへ渡す。 */
	public function test_ticket_cells_and_preview(): void {
		$this->assertIsInt( $this->grant() );
		$admin = new \VKBookingManager\Tickets\Ticket_Admin();
		$cells = new ReflectionMethod( $admin, 'ticket_cells' );
		$cells->setAccessible( true );
		foreach ( array( array(), array( 'cancelled_at' => current_time( 'mysql', true ) ), array( 'ends_on' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ) ) as $changes ) {
			ob_start();
			$cells->invoke( $admin, array_merge( $this->latest(), $changes ) );
			$html = ob_get_clean();
			$this->assertSame( ! $changes, str_contains( $html, sprintf( __( 'Next month (%s)', 'vk-booking-manager' ), wp_date( __( 'F', 'vk-booking-manager' ), current_datetime()->modify( 'first day of next month' )->getTimestamp() ) ) ) );
		}
		foreach ( array( 'ヨガ&ピラティス', '引用とピラティス', '通常の名前' ) as $name ) {
			wp_update_post(
				array(
					'ID'         => $this->type,
					'post_title' => $name,
				)
			);
			$original = $_GET;
			$_GET     = array(
				'member'  => $this->member,
				'type_id' => $this->type,
			);
			ob_start();
			$admin->render();
			$html = ob_get_clean();
			$_GET = $original;
			preg_match( '/id="ticket-grant".*?data-ticket-preview="([^"]+)"/s', $html, $match );
			$preview = json_decode( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ), true );
			$this->assertSame( $name, $preview['name'] );
			$this->assertSame( current_datetime()->format( 'Y-m-d' ), $preview['today'] );
		}
	}

	/** 開始前の開始月の増減と、増減が0に戻った表示を確認する。 */
	public function test_remaining_review6(): void {
		$this->assertIsInt( $this->grant() );
		$admin  = new \VKBookingManager\Tickets\Ticket_Admin();
		$method = new ReflectionMethod( $admin, 'remaining' );
		$method->setAccessible( true );
		$today = current_datetime()->format( 'Y-m-d' );
		foreach ( array( 1, 3 ) as $offset ) {
			$start = current_datetime()->modify( 'first day of this month' )->modify( '+' . $offset . ' months' )->format( 'Y-m-d' );
			foreach ( array( 1, -1, 0 ) as $delta ) {
				$grant = array_merge(
					$this->latest(),
					array(
						'starts_on' => $start,
						'movements' => array(
							array(
								'kind' => 'add',
								'target_month' => substr( $start, 0, 7 ),
								'delta'        => $delta,
							),
						),
					)
				);
				ob_start();
				$method->invoke( $admin, $grant, $today );
				$html = ob_get_clean();
				$this->assertSame( 0 !== $delta, str_contains( $html, sprintf( __( '%d uses remaining', 'vk-booking-manager' ), 2 + $delta ) ) );
				$this->assertSame( 0 !== $delta, str_contains( $html, sprintf( __( 'Base %1$s + additional %2$d − used for reservations %3$d', 'vk-booking-manager' ), 2, $delta, 0 ) ) );
				if ( 3 === $offset ) {
					$this->assertStringNotContainsString( sprintf( __( 'Next month (%s)', 'vk-booking-manager' ), wp_date( __( 'F', 'vk-booking-manager' ), Ticket_Grants::date( $start )->getTimestamp() ) ), $html );
				}
			}
		}
	}

	/** 取り消した月額の回数を隠し、復元で再表示する。 */
	public function test_remaining_cancelled_review6(): void {
		$this->assertIsInt( $this->grant() );
		$admin  = new \VKBookingManager\Tickets\Ticket_Admin();
		$method = new ReflectionMethod( $admin, 'remaining' );
		$method->setAccessible( true );
		$today = current_datetime()->format( 'Y-m-d' );

		foreach ( array( current_time( 'mysql', true ), null ) as $cancelled ) {
			ob_start();
			$method->invoke( $admin, array_merge( $this->latest(), array( 'cancelled_at' => $cancelled ) ), $today );
			$html = ob_get_clean();
			$this->assertSame( null === $cancelled, str_contains( $html, sprintf( __( '%d uses remaining', 'vk-booking-manager' ), 2 ) ) );
			$this->assertSame( null !== $cancelled, str_contains( $html, '—' ) );
		}
	}

	/** 書き出しの全操作名とUTCから日付をまたぐ日本時間への変換を確認する。 */
	public function test_export_review6(): void {
		global $wpdb;
		$this->assertIsInt( $this->grant() );
		$grant    = $this->latest();
		$timezone = get_option( 'timezone_string' );
		$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'ends_on' => '2027-03-31' ), array( 'id' => $grant['id'] ) );
		update_option( 'timezone_string', 'Asia/Tokyo' );
		try {
			foreach ( array(
				'grant'   => '%s granted',
				'add'     => 'Uses added to %s',
				'reverse' => 'Addition to %s cancelled',
				'end'     => 'End scheduled for %s',
				'cancel'  => '%s cancelled',
				'restore' => '%s restored',
				'unknown' => null,
			) as $kind => $format ) {
				$wpdb->update(
					$wpdb->prefix . 'vkbm_ticket_movements',
					array(
						'kind'         => $kind,
						'created_at'   => '2026-12-22 23:30:00',
						'target_month' => '2027-01',
					),
					array( 'grant_id' => $grant['id'] )
				);
				foreach ( array( null, '2026-12-22 23:45:00' ) as $cancelled ) {
					$wpdb->update( $wpdb->prefix . 'vkbm_ticket_grants', array( 'cancelled_at' => $cancelled ), array( 'id' => $grant['id'] ) );
					$result = ( new Ticket_Lifecycle() )->export( get_userdata( $this->member )->user_email );
					$values = array_column( $result['data'][0]['data'], 'value', 'name' );
					$this->assertSame( $format ? sprintf( __( $format, 'vk-booking-manager' ), $grant['name'] ) : $kind, $values[ __( 'Operation', 'vk-booking-manager' ) ] );
					$this->assertSame( '2026-12-23 08:30:00', $values[ __( 'Date', 'vk-booking-manager' ) ] );
					$this->assertSame( $cancelled ? '2026-12-23 08:45:00' : '', $values[ __( 'Cancelled at', 'vk-booking-manager' ) ] );
					$this->assertSame( $grant['starts_on'], $values[ __( 'Grant date', 'vk-booking-manager' ) ] );
					$this->assertSame( '2027-03-31', $values[ __( 'Expiry date', 'vk-booking-manager' ) ] );
					$this->assertSame( '2027-01', $values[ __( 'Month', 'vk-booking-manager' ) ] );
				}
			}
		} finally {
			update_option( 'timezone_string', $timezone );
		}
	}

	/** サイト言語ではなく画面の言語を付与前表示へ渡す。 */
	public function test_preview_locale_review6(): void {
		$filter = static function () {
			return 'de_DE_formal';
		};
		add_filter( 'determine_locale', $filter );
		$original = $_GET;
		try {
			$_GET = array(
				'member'  => $this->member,
				'type_id' => $this->type,
			);
			ob_start();
			( new \VKBookingManager\Tickets\Ticket_Admin() )->render();
			$html = ob_get_clean();
			preg_match( '/id="ticket-grant".*?data-ticket-preview="([^"]+)"/s', $html, $match );
			$preview = json_decode( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ), true );
			$this->assertSame( 'de-DE-formal', $preview['locale'] );
		} finally {
			$_GET = $original;
			remove_filter( 'determine_locale', $filter );
		}
	}

	/** 新規サイトへの作成はネットワーク有効化時だけ行う。 */
	public function test_initialize_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'マルチサイトで検証する。' );
		}
		$original = get_site_option( 'active_sitewide_plugins', array() );
		$store = new class() extends Ticket_Store {
			public $calls = 0;
			public function upgrade(): bool { ++$this->calls; return true; }
		};
		$blog = get_current_blog_id();
		try {
			update_site_option( 'active_sitewide_plugins', array() );
			$store->initialize_site( get_site() );
			$this->assertSame( 0, $store->calls );
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( VKBM_PLUGIN_FILE ) => time() ) );
			$store->initialize_site( get_site() );
			$this->assertSame( 1, $store->calls );
			$this->assertSame( $blog, get_current_blog_id() );
		} finally {
			update_site_option( 'active_sitewide_plugins', $original );
		}
	}

	/** 外部のテーマが省略・型の異なる引数でタイトルを絞り込んでも値を保つ。 */
	public function test_type_title(): void {
		global $wp_filter;
		$original = $wp_filter['the_title'] ?? null;
		$screen   = get_current_screen();
		$admin    = new \VKBookingManager\Tickets\Ticket_Admin();
		// 本体や他のフィルターの文字列変換から、対象のコールバックを分離する。
		unset( $wp_filter['the_title'] );
		add_filter( 'the_title', array( $admin, 'type_title' ), 20, 2 );
		try {
			set_current_screen( 'front' );
			$cases = array(
				array( array( '公開ページ' ), '公開ページ' ),
				array( array( null ), null ),
				array( array( '公開ページ', null ), '公開ページ' ),
				array( array( '公開ページ', 'invalid-id' ), '公開ページ' ),
				array( array( '公開ページ', (string) $this->type ), '公開ページ' ),
				array( array( null, null ), null ),
			);
			foreach ( $cases as list( $args, $expected ) ) {
				$this->assertSame( $expected, apply_filters( 'the_title', ...$args ) );
			}
			// 管理画面の対象一覧だけに停止の印を付ける。
			update_post_meta( $this->type, '_vkbm_ticket_stopped', 1 );
			set_current_screen( 'edit-' . Ticket_Types::POST_TYPE );
			$this->assertSame( '種類 — ' . __( 'New grants stopped', 'vk-booking-manager' ), apply_filters( 'the_title', '種類', (string) $this->type ) );
			$this->assertSame( '種類', apply_filters( 'the_title', '種類' ) );
		} finally {
			unset( $wp_filter['the_title'] );
			if ( null !== $original ) {
				$wp_filter['the_title'] = $original;
			}
			$GLOBALS['current_screen'] = $screen;
		}
	}

	/** 利用中の注意と種類に依存する入力は、付与フォームと一緒に隠す。 */
	public function test_grant_form(): void {
		$this->assertIsInt( $this->grant() );
		$original = $_GET;
		$_GET     = array(
			'member'  => $this->member,
			'type_id' => $this->type,
		);
		try {
			ob_start();
			( new \VKBookingManager\Tickets\Ticket_Admin() )->render();
			$html = ob_get_clean();
			$dom  = new DOMDocument();
			@$dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
			$xpath  = new DOMXPath( $dom );
			$notice = __( 'This member already uses this ticket type.', 'vk-booking-manager' );
			$this->assertSame( 1, $xpath->query( '//section[@id="ticket-grant"]/form[@method="post"]/p[contains(.,"' . $notice . '")]' )->length );
			$this->assertSame( 0, $xpath->query( '//section[@id="ticket-grant"]/p' )->length );
		} finally {
			$_GET = $original;
		}
	}
}
