<?php
/**
 * メニュー一覧（menu-loop）の日付絞り込みの回数制限テスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Rest;

use VKBookingManager\Blocks\Menu_Loop_Block;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\REST\Menu_Preview_Controller;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * GET /vkbm/v1/menu-loop の回数制限を検証する。
 *
 * @group rest
 */
class Menu_Preview_Controller_Menu_Loop_Rate_Limit_Test extends WP_UnitTestCase {
	/**
	 * 元の送信元。
	 *
	 * @var string
	 */
	private string $original_ip = '';

	/** テストの送信元と設定を用意する。 */
	protected function setUp(): void {
		parent::setUp();
		$this->original_ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$_SERVER['REMOTE_ADDR'] = '192.0.2.142';
		delete_option( Settings_Repository::OPTION_KEY );
		add_filter( 'vkbm_rate_limit_enabled', '__return_true', 99 );
		$this->clear_counters();
	}

	/** フィルターと送信元を元に戻す。 */
	protected function tearDown(): void {
		remove_filter( 'vkbm_rate_limit_enabled', '__return_true', 99 );
		$this->clear_counters();
		$_SERVER['REMOTE_ADDR'] = $this->original_ip;
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * 枠ごとのカウンター名を返す。
	 *
	 * @param string $action 枠の名前。
	 * @return string カウンター名。
	 */
	private function counter_key( string $action ): string {
		return 'vkbm_rl_' . substr( sha1( $action . '|192.0.2.142' ), 0, 20 );
	}

	/** カウンターを消す。 */
	private function clear_counters(): void {
		delete_transient( $this->counter_key( 'menu_loop_read' ) );
		delete_transient( $this->counter_key( 'availability_read' ) );
	}

	/**
	 * 枠のカウンターを指定した回数にする。
	 *
	 * @param string $action 枠の名前。
	 * @param int    $count  回数。
	 */
	private function preset_counter( string $action, int $count ): void {
		set_transient(
			$this->counter_key( $action ),
			array(
				'count' => $count,
				'reset' => time() + 60,
			),
			60
		);
	}

	/**
	 * 枠のカウンターの回数を返す。
	 *
	 * @param string $action 枠の名前。
	 * @return int 回数（未作成は 0）。
	 */
	private function get_counter( string $action ): int {
		$counter = get_transient( $this->counter_key( $action ) );
		return is_array( $counter ) ? (int) $counter['count'] : 0;
	}

	/**
	 * menu-loop のリクエストを作る。
	 *
	 * @param string $date 日付（空文字は日付なし）。
	 * @return WP_REST_Request リクエスト。
	 */
	private function make_request( string $date ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/vkbm/v1/menu-loop' );
		$request->set_param( 'date', $date );
		$request->set_param( 'ids_only', true );
		return $request;
	}

	/**
	 * 結果が 429 の回数制限エラーかどうかを返す。
	 *
	 * @param mixed $result get_menu_loop の戻り値。
	 * @return bool 429 のときは true。
	 */
	private function is_rate_limited( $result ): bool {
		return is_wp_error( $result ) && 'rate_limited' === $result->get_error_code() && 429 === ( $result->get_error_data()['status'] ?? 0 );
	}

	/** 日付付きの呼び出しだけを数え、上限を超えると 429 にする。 */
	public function test_get_menu_loop(): void {
		$controller = new Menu_Preview_Controller( new Menu_Loop_Block() );
		$date       = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' );

		$test_cases = array(
			array(
				'test_condition_name' => '未ログインで日付付きを上限まで呼ぶ => 120回とも通り、カウンターは 120',
				'user'                => 'guest',
				'date'                => $date,
				'preset_count'        => 0,
				'calls'               => 120,
				'expected_limited'    => false,
				'expected_count'      => 120,
			),
			array(
				'test_condition_name' => '未ログインで日付付きが上限に達している => 429',
				'user'                => 'guest',
				'date'                => $date,
				'preset_count'        => 120,
				'calls'               => 1,
				'expected_limited'    => true,
				'expected_count'      => 120,
			),
			array(
				'test_condition_name' => '日付なしは上限に達していても断られず、数えない',
				'user'                => 'guest',
				'date'                => '',
				'preset_count'        => 120,
				'calls'               => 5,
				'expected_limited'    => false,
				'expected_count'      => 120,
			),
			array(
				'test_condition_name' => '予約の管理権限を持つユーザーは上限に達していても断られず、数えない',
				'user'                => 'manager',
				'date'                => $date,
				'preset_count'        => 120,
				'calls'               => 1,
				'expected_limited'    => false,
				'expected_count'      => 120,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->clear_counters();
			if ( 'manager' === $case['user'] ) {
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
				wp_get_current_user()->add_cap( Capabilities::MANAGE_RESERVATIONS );
			} else {
				wp_set_current_user( 0 );
			}
			if ( $case['preset_count'] > 0 ) {
				$this->preset_counter( 'menu_loop_read', $case['preset_count'] );
			}

			$limited = false;
			for ( $i = 0; $i < $case['calls']; ++$i ) {
				$result  = $controller->get_menu_loop( $this->make_request( $case['date'] ) );
				$limited = $this->is_rate_limited( $result );
				if ( ! $limited ) {
					$this->assertInstanceOf( \WP_REST_Response::class, $result, $case['test_condition_name'] . '（応答）' );
					$this->assertSame( 200, $result->get_status(), $case['test_condition_name'] . '（ステータス）' );
				}
				if ( $i < $case['calls'] - 1 ) {
					$this->assertFalse( $limited, $case['test_condition_name'] . '（途中）' );
				}
			}

			$this->assertSame( $case['expected_limited'], $limited, $case['test_condition_name'] );
			$this->assertSame( $case['expected_count'], $this->get_counter( 'menu_loop_read' ), $case['test_condition_name'] . '（カウンター）' );
		}
	}

	/** menu-loop の枠と空き状況の枠は別々に数える。 */
	public function test_get_menu_loop_counter_is_separate_from_availability(): void {
		wp_set_current_user( 0 );
		$controller = new Menu_Preview_Controller( new Menu_Loop_Block() );
		$date       = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' );

		// 空き状況の枠が上限でも menu-loop は通り、空き状況の枠は増えない。
		$this->preset_counter( 'availability_read', 120 );
		$result = $controller->get_menu_loop( $this->make_request( $date ) );
		$this->assertFalse( $this->is_rate_limited( $result ), '空き状況が上限でも menu-loop は断られない' );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 120, $this->get_counter( 'availability_read' ), '空き状況の枠は変わらない' );
		$this->assertSame( 1, $this->get_counter( 'menu_loop_read' ), 'menu-loop の枠は 1 回数える' );

		// menu-loop の枠が上限なら 429。空き状況の枠は変わらない。
		$this->preset_counter( 'menu_loop_read', 120 );
		$this->assertTrue( $this->is_rate_limited( $controller->get_menu_loop( $this->make_request( $date ) ) ), 'menu-loop の枠が上限なら 429' );
		$this->assertSame( 120, $this->get_counter( 'availability_read' ), '空き状況の枠は変わらない（2）' );
	}
}
