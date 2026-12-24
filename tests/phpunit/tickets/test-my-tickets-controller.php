<?php
/**
 * 本人専用チケット取得と表示データのテスト。
 *
 * @package VKBookingManager
 */

use VKBookingManager\Tickets\My_Tickets_Controller;
use VKBookingManager\Tickets\Ticket_Store;
use VKBookingManager\Tickets\Ticket_Grants;

/**
 * 本人のチケット一覧を検証する。
 *
 * @group tickets
 */
class My_Tickets_Controller_Test extends WP_UnitTestCase {
	/**
	 * スキーマを取引開始前に準備する。
	 *
	 * @param mixed $factory データ作成。
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		( new Ticket_Store() )->upgrade();
	}

	/**
	 * 付与の境界値を組み立てる。
	 *
	 * @param array $changes 変更する条件。
	 * @return array 記録込みの付与。
	 */
	private function grant( array $changes = array() ): array {
		return array_merge(
			array(
				'id'           => 1,
				'user_id'      => 1,
				'type_id'      => 1,
				'name'         => 'Ticket',
				'grant_mode'   => 'once',
				'uses'         => 10,
				'starts_on'    => '2026-12-01',
				'ends_on'      => '2027-03-01',
				'cancelled_at' => null,
				'created_at'   => '2026-12-01 00:00:00',
				'actor_id'     => 123,
				'movements'    => array(),
			),
			$changes
		);
	}

	/** 本人だけを返し、他人のID・未ログイン・店舗権限・保存形式不備を拒否する */
	public function test_get_tickets(): void {
		global $wpdb;
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		foreach ( array( $member, $other ) as $user ) {
			$grant = $this->grant(
				array(
					'user_id'   => $user,
					'starts_on' => current_datetime()->format( 'Y-m-d' ),
					'ends_on'   => current_datetime()->modify( '+1 month' )->format( 'Y-m-d' ),
				)
			);
			unset( $grant['movements'], $grant['id'] );
			$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_grants', $grant ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- テスト専用データの準備。
		}
		rest_get_server();
		$cases = array(
			array(
				'test_condition_name' => '本人の一覧',
				'user'                => $member,
				'query'               => array(),
				'schema'              => Ticket_Store::VERSION,
				'expected'            => 200,
			),
			array(
				'test_condition_name' => '会員IDを渡しても本人のみ',
				'user'                => $member,
				'query'               => array(
					'member_id' => $other,
					'user_id'   => $other,
				),
				'schema'              => Ticket_Store::VERSION,
				'expected'            => 200,
			),
			array(
				'test_condition_name' => '他方の本人の一覧',
				'user'                => $other,
				'query'               => array(),
				'schema'              => Ticket_Store::VERSION,
				'expected'            => 200,
			),
			array(
				'test_condition_name' => '未ログイン',
				'user'                => 0,
				'query'               => array(),
				'schema'              => Ticket_Store::VERSION,
				'expected'            => 401,
			),
			array(
				'test_condition_name' => '店舗側',
				'user'                => $admin,
				'query'               => array(),
				'schema'              => Ticket_Store::VERSION,
				'expected'            => 403,
			),
			array(
				'test_condition_name' => '編集者も会員対象外',
				'user'                => $editor,
				'query'               => array(),
				'schema'              => Ticket_Store::VERSION,
				'expected'            => 403,
			),
			array(
				'test_condition_name' => '保存形式が古い',
				'user'                => $member,
				'query'               => array(),
				'schema'              => 'old',
				'expected'            => 503,
			),
		);
		foreach ( $cases as $case ) {
			wp_set_current_user( $case['user'] );
			update_option( 'vkbm_ticket_schema', $case['schema'] );
			$request = new WP_REST_Request( 'GET', '/vkbm/v1/my-tickets' );
			$request->set_query_params( $case['query'] );
			$response = rest_do_request( $request );
			$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
			$this->assertSame( $case['expected'], $response->get_status(), $case['test_condition_name'] );
			$this->assertSame( 'private, no-store, max-age=0', $response->get_headers()['Cache-Control'] );
			$this->assertSame( 'Cookie', $response->get_headers()['Vary'] );
			if ( 403 === $case['expected'] ) {
				$this->assertSame( 'ticket_member_required', $response->get_data()['code'] );
			}
			if ( 200 === $case['expected'] ) {
				$data = $response->get_data();
				$this->assertCount( 1, $data );
				$own = ( new Ticket_Grants() )->for_users( array( $case['user'] ) );
				$this->assertSame( (int) $own[0]['id'], $data[0]['id'] );
				$this->assertSame( array( 'id', 'name', 'state', 'starts_on', 'expires_on', 'ends_on', 'granted_on', 'periods' ), array_keys( $data[0] ) );
			}
		}
		wp_set_current_user( 0 );
	}

	/** 全状態と今月・来月・終了日・追加分を共通計算から表示する */
	public function test_items(): void {
		$cases = array(
			array(
				'test_condition_name' => 'まとめて残数',
				'conditions'          => array(),
				'expected'            => array(
					'active',
					array(
						array(
							'month'     => null,
							'remaining' => 10,
						),
					),
				),
			),
			array(
				'test_condition_name' => '使い切りでも期限は残す',
				'conditions'          => array( 'uses' => 0 ),
				'expected'            => array(
					'empty',
					array(
						array(
							'month'     => null,
							'remaining' => 0,
						),
					),
				),
			),
			array(
				'test_condition_name' => '開始前は残数を出さない',
				'conditions'          => array( 'starts_on' => '2027-01-01' ),
				'expected'            => array( 'scheduled', array() ),
			),
			array(
				'test_condition_name' => '期限切れ',
				'conditions'          => array( 'ends_on' => '2026-12-23' ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '契約終了',
				'conditions'          => array(
					'grant_mode' => 'monthly',
					'ends_on'    => '2026-12-23',
				),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '取り消し済み',
				'conditions'          => array( 'cancelled_at' => '2026-12-24 00:00:00' ),
				'expected'            => null,
			),
			array(
				'test_condition_name' => '今月0でも来月を出す',
				'conditions'          => array(
					'grant_mode' => 'monthly',
					'uses'       => 2,
					'ends_on'    => '2027-01-31',
					'movements'  => array(
						array(
							'target_month' => '2026-12',
							'delta'        => -2,
						),
						array(
							'target_month' => '2027-01',
							'delta'        => 3,
						),
					),
				),
				'expected'            => array(
					'empty',
					array(
						array(
							'month'     => '2026-12',
							'remaining' => 0,
						),
						array(
							'month'     => '2027-01',
							'remaining' => 5,
						),
					),
				),
			),
			array(
				'test_condition_name' => '今月終了なら来月を出さない',
				'conditions'          => array(
					'grant_mode' => 'monthly',
					'ends_on'    => '2026-12-31',
				),
				'expected'            => array(
					'ending',
					array(
						array(
							'month'     => '2026-12',
							'remaining' => 10,
						),
					),
				),
			),
			array(
				'test_condition_name' => '毎月受け放題は1回だけ',
				'conditions'          => array(
					'grant_mode' => 'monthly',
					'uses'       => null,
				),
				'expected'            => array(
					'ending',
					array(
						array(
							'month'     => null,
							'remaining' => null,
						),
					),
				),
			),
			array(
				'test_condition_name' => '期限付き受け放題',
				'conditions'          => array( 'uses' => null ),
				'expected'            => array(
					'active',
					array(
						array(
							'month'     => null,
							'remaining' => null,
						),
					),
				),
			),
			array(
				'test_condition_name' => '最終日を含む',
				'conditions'          => array( 'ends_on' => '2026-12-24' ),
				'expected'            => array(
					'active',
					array(
						array(
							'month'     => null,
							'remaining' => 10,
						),
					),
				),
			),
		);
		foreach ( $cases as $case ) {
			$grant  = $this->grant( $case['conditions'] );
			$items  = My_Tickets_Controller::items( array( $grant ), '2026-12-24' );
			$actual = $items ? array( $items[0]['state'], $items[0]['periods'] ) : null;
			$this->assertSame( $case['expected'], $actual, $case['test_condition_name'] );
			if ( $items ) {
				$this->assertSame( $grant['ends_on'], $items[0][ 'monthly' === $grant['grant_mode'] ? 'ends_on' : 'expires_on' ] );
			}
		}
	}

	/** 無制限・期限・付与順・ID・使い切り・開始日順で合算せず安定する */
	public function test_items_order(): void {
		$conditions = array(
			array(
				'id'        => 8,
				'starts_on' => '2027-02-01',
			),
			array(
				'id'        => 7,
				'starts_on' => '2027-01-01',
			),
			array(
				'id'   => 6,
				'uses' => 0,
			),
			array(
				'id'      => 5,
				'ends_on' => '2027-02-01',
			),
			array(
				'id'         => 4,
				'ends_on'    => '2027-01-01',
				'created_at' => '2026-12-02 00:00:00',
			),
			array(
				'id'      => 3,
				'ends_on' => '2027-01-01',
			),
			array(
				'id'      => 2,
				'ends_on' => '2027-01-01',
			),
			array(
				'id'   => 1,
				'uses' => null,
			),
		);
		$grants     = array_map( array( $this, 'grant' ), $conditions );
		foreach ( array( $grants, array_reverse( $grants ) ) as $input ) {
			$items = My_Tickets_Controller::items( $input, '2026-12-24' );
			$this->assertSame( range( 1, 8 ), array_column( $items, 'id' ) );
			$this->assertSame( '2026-12-01', $items[1]['granted_on'] );
			$this->assertNull( $items[4]['granted_on'] );
		}
		$this->assertSame( array(), My_Tickets_Controller::items( array(), '2026-12-24' ) );

		// 登録日と入力した付与日を区別し、毎月券だけをサイト日付に変換する。
		$timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Tokyo' );
		try {
			foreach ( array(
				'once'    => '2026-11-20',
				'monthly' => '2026-12-02',
			) as $mode => $expected ) {
				$grant = $this->grant(
					array(
						'grant_mode' => $mode,
						'starts_on'  => '2026-11-20',
						'created_at' => '2026-12-01 16:00:00',
					)
				);
				$other = array_merge(
					$grant,
					array(
						'id'         => 2,
						'created_at' => '2026-12-01 17:00:00',
						'starts_on'  => '2026-11-19',
					)
				);
				$items = My_Tickets_Controller::items( array( $other, $grant ), '2026-12-24' );
				$this->assertSame( array( 1, 2 ), array_column( $items, 'id' ) );
				$this->assertSame( $expected, $items[0]['granted_on'], $mode );
				$this->assertSame( 'once' === $mode ? '2026-11-19' : '2026-12-02', $items[1]['granted_on'], $mode );
			}
		} finally {
			update_option( 'timezone_string', $timezone );
		}
	}
}
