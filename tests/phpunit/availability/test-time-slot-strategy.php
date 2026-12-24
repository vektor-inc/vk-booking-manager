<?php
/**
 * 時間枠戦略（Time_Slot_Strategy）と、Availability_Service からの委譲のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Availability;

use DateTimeImmutable;
use DateTimeZone;
use ReflectionMethod;
use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\Availability\Slot_Strategy;
use VKBookingManager\Availability\Time_Slot_Strategy;
use WP_Post;
use WP_UnitTestCase;

/**
 * 呼び出されたことを記録するだけの戦略。
 */
class Recording_Slot_Strategy implements Slot_Strategy {

	/**
	 * 受け取った引数の記録。
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $calls = array();

	/**
	 * 引数を記録して固定の空き枠を返す。
	 *
	 * @param WP_Post      $menu_post          メニュー投稿。
	 * @param array<int>   $staff_ids          候補スタッフ ID。
	 * @param string       $date               日付（Y-m-d）。
	 * @param DateTimeZone $timezone           タイムゾーン。
	 * @param bool         $is_staff_preferred スタッフ指名ありか。
	 * @return array<int, array<string, mixed>>
	 */
	public function generate_slots_for_date( WP_Post $menu_post, array $staff_ids, string $date, DateTimeZone $timezone, bool $is_staff_preferred ): array {
		$this->calls[] = array(
			'menu_id'            => $menu_post->ID,
			'staff_ids'          => $staff_ids,
			'date'               => $date,
			'is_staff_preferred' => $is_staff_preferred,
		);

		return array( array( 'slot_id' => 'recorded' ) );
	}
}

/**
 * 戦略の選択点（resolve_slot_strategy）を差し替えるテスト用の Availability_Service。
 */
class Strategy_Injected_Availability_Service extends Availability_Service {

	/**
	 * 差し替える戦略。
	 *
	 * @var Recording_Slot_Strategy
	 */
	public Recording_Slot_Strategy $strategy;

	/**
	 * 差し替える戦略を返す。
	 *
	 * @param WP_Post $menu_post メニュー投稿。
	 * @return Slot_Strategy 戦略。
	 */
	protected function resolve_slot_strategy( WP_Post $menu_post ): Slot_Strategy {
		return $this->strategy;
	}
}

/**
 * Time_Slot_Strategy と委譲の振る舞いのテストクラス。
 *
 * @group availability
 */
class Time_Slot_Strategy_Test extends WP_UnitTestCase {

	/** 指名の静的キャッシュをテスト後に破棄する。 */
	protected function tearDown(): void {
		\VKBookingManager\Staff\Staff_Editor::clear_nomination_enabled_cache();
		parent::tearDown();
	}

	/**
	 * generate_slots_for_date() が選ばれた戦略へ引数をそのまま委譲することを検証する。
	 */
	public function test_generate_slots_for_date_delegates_to_selected_strategy(): void {
		// 戦略を差し替えた Availability_Service と、メニュー投稿を用意する。
		$service           = new Strategy_Injected_Availability_Service();
		$service->strategy = new Recording_Slot_Strategy();
		$menu_id           = self::factory()->post->create();
		$menu_post         = get_post( $menu_id );

		// private の generate_slots_for_date() を呼ぶ。
		$method = new ReflectionMethod( Availability_Service::class, 'generate_slots_for_date' );
		$method->setAccessible( true );
		$result = $method->invoke( $service, $menu_post, array( 3, 5 ), '2026-04-01', new DateTimeZone( 'Asia/Tokyo' ), true );

		// 差し替えた戦略の戻り値と、受け取った引数を確認する。
		$this->assertSame( array( array( 'slot_id' => 'recorded' ) ), $result );
		$this->assertCount( 1, $service->strategy->calls );
		$this->assertSame(
			array(
				'menu_id'            => $menu_id,
				'staff_ids'          => array( 3, 5 ),
				'date'               => '2026-04-01',
				'is_staff_preferred' => true,
			),
			$service->strategy->calls[0]
		);
	}

	/**
	 * 時間枠戦略が Slot_Strategy を実装していることを検証する。
	 */
	public function test_time_slot_strategy_implements_slot_strategy(): void {
		$this->assertInstanceOf( Slot_Strategy::class, new Time_Slot_Strategy( new Availability_Service() ) );
	}

	/**
	 * 時間枠戦略の build_slots_from_entry() と Availability_Service 経由の結果が一致することを検証する。
	 */
	public function test_build_slots_from_entry_matches_between_strategy_and_service(): void {
		$service  = new Availability_Service();
		$strategy = new Time_Slot_Strategy( $service );
		$args     = array(
			array(
				array(
					'start' => '09:00',
					'end'   => '12:00',
				),
			),
			'2026-04-01',
			new DateTimeZone( 'Asia/Tokyo' ),
			60,
			60,
			null,
			array(),
			30,
		);

		// 戦略を直接呼んだ結果と、Availability_Service（private）経由の結果を比べる。
		$via_strategy = $strategy->build_slots_from_entry( ...$args );

		$method = new ReflectionMethod( Availability_Service::class, 'build_slots_from_entry' );
		$method->setAccessible( true );
		$via_service = $method->invoke( $service, ...$args );

		$this->assertEquals( $via_service, $via_strategy );
		$this->assertSame(
			array( '09:00', '09:30', '10:00', '10:30', '11:00' ),
			array_map(
				static function ( array $slot ): string {
					return $slot['start']->format( 'H:i' );
				},
				$via_strategy
			)
		);
		$this->assertInstanceOf( DateTimeImmutable::class, $via_strategy[0]['end'] );
	}

	/**
	 * 指定日だけ営業する実データを用意する（PR #311・issue #392）。
	 *
	 * @param string $date 営業日。
	 * @param bool   $nomination 指名の有無。
	 * @return array メニューと担当ID。
	 */
	private function seed_migration_day( string $date, bool $nomination = false ): array {
		update_option(
			\VKBookingManager\ProviderSettings\Settings_Repository::OPTION_KEY,
			array(
				'staff_enabled'                     => $nomination,
				'slot_capacity_enabled'             => true,
				'provider_max_advance_booking_days' => 0,
			)
		);
		\VKBookingManager\Staff\Staff_Editor::clear_nomination_enabled_cache();
		$staff = array();
		foreach ( $nomination ? array( 0, 1 ) : array( 0 ) as $index ) {
			$id      = self::factory()->post->create(
				array(
					'post_type'   => 'vkbm_resource',
					'post_status' => 'publish',
				)
			);
			$staff[] = $id;
			self::factory()->post->create(
				array(
					'post_type'   => 'vkbm_shift',
					'post_status' => 'publish',
					'meta_input'  => array(
						'_vkbm_shift_resource_id' => $id,
						'_vkbm_shift_year'        => (int) substr( $date, 0, 4 ),
						'_vkbm_shift_month'       => (int) substr( $date, 5, 2 ),
						'_vkbm_shift_days'        => array(
							(int) substr( $date, 8, 2 ) => array(
								'status' => 'open',
								'slots'  => array(
									array(
										'start' => '09:00',
										'end'   => '12:00',
									),
								),
							),
						),
					),
				)
			);
		}
		$menu = self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
				'meta_input'  => array(
					'_vkbm_staff_ids'             => $staff,
					'_vkbm_duration_minutes'      => 60,
					'_vkbm_max_capacity'          => $nomination ? 3 : 5,
					'_vkbm_min_capacity'          => 3,
					'_vkbm_allow_multiple_guests' => true,
				),
			)
		);
		return array( $menu, $staff );
	}

	/**
	 * 予約を実データとして保存する。
	 *
	 * @param int    $menu メニュー。
	 * @param int    $staff 担当。
	 * @param string $date 日付。
	 * @param int    $hour 開始時刻。
	 * @param int    $guests 人数。
	 * @param string $status 状態。
	 */
	private function seed_migration_booking( int $menu, int $staff, string $date, int $hour, int $guests, string $status = 'confirmed' ): void {
		$start = new \DateTimeImmutable( $date . sprintf( ' %02d:00:00', $hour ), wp_timezone() );
		self::factory()->post->create(
			array(
				'post_type'   => 'vkbm_booking',
				'post_status' => 'publish',
				'meta_input'  => array(
					'_vkbm_booking_service_id'    => $menu,
					'_vkbm_booking_resource_id'   => $staff,
					'_vkbm_booking_service_start' => $start->format( 'Y-m-d H:i:s' ),
					'_vkbm_booking_service_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
					'_vkbm_booking_total_end'     => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
					'_vkbm_booking_guests'        => $guests,
					'_vkbm_booking_status'        => $status,
				),
			)
		);
	}

	/**
	 * 日別RESTの成功応答を取得する。
	 *
	 * @param int    $menu メニュー。
	 * @param string $date 日付。
	 * @param int    $staff 指名担当。
	 * @return array スロット。
	 */
	private function migration_daily_slots( int $menu, string $date, int $staff = 0 ): array {
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( 'menu_id', $menu );
		$request->set_param( 'date', $date );
		$request->set_param( 'resource_id', $staff );
		$response = ( new \VKBookingManager\REST\Availability_Controller( new \VKBookingManager\Availability\Availability_Service() ) )->handle_daily_slots( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data()['slots'];
	}

	/** issue #392: 指名済み担当を除外し、別担当は定員3名で返す。 */
	public function test_generate_slots_for_date_nomination(): void {
		if ( \VKBookingManager\Admin\Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '指名は Pro 版限定機能のため、無料版ではスキップする。' );
		}
		$date                 = current_datetime()->modify( '+2 days' )->format( 'Y-m-d' );
		list( $menu, $staff ) = $this->seed_migration_day( $date, true );
		$this->seed_migration_booking( $menu, $staff[0], $date, 9, 3 );
		foreach ( array(
			'予約済み担当'   => array( $staff[0], 0 ),
			'空いている別担当' => array( $staff[1], 1 ),
		) as $name => $case ) {
			$slots   = $this->migration_daily_slots( $menu, $date, $case[0] );
			$matches = array_values(
				array_filter(
					$slots,
					static function ( $slot ) {
						return '09:00' === substr( $slot['start_at'], 11, 5 );
					}
				)
			);
			$this->assertCount( $case[1], $matches, $name );
			if ( 1 === $case[1] ) {
				$this->assertSame( 3, $matches[0]['capacity'] );
				$this->assertSame( 3, $matches[0]['remaining'] );
			}
		}
		\VKBookingManager\Staff\Staff_Editor::clear_nomination_enabled_cache();
	}
}
