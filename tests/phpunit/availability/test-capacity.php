<?php
/**
 * Tests for capacity (multiple booking) feature.
 *
 * 複数予約機能（capacity）のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Availability;

use DateTimeImmutable;
use DateTimeZone;
use ReflectionClass;
use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/**
 * Tests for capacity feature in Availability_Service.
 *
 * @group availability
 * @group capacity
 */
class Capacity_Test extends WP_UnitTestCase {

	/**
	 * 各テスト後に指名機能・複数人予約機能の静的キャッシュをクリアする。
	 */
	protected function tearDown(): void {
		Staff_Editor::clear_nomination_enabled_cache();
		parent::tearDown();
	}

	/**
	 * 複数人予約機能を利用可能な状態（指名OFF・複数人予約ON）にする。
	 *
	 * get_menu_max_capacity はメニュー単位の最大受付数を返す前に、
	 * 指名機能OFF かつ 複数人予約機能ON のゲートを通す仕様のため、
	 * メタ読み取りの挙動を検証するテストではこの前提を整える。
	 */
	private function enable_multiple_guests_context(): void {
		$repository                        = new Settings_Repository();
		$settings                          = $repository->get_settings();
		$settings['staff_enabled']         = false;
		$settings['slot_capacity_enabled'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * count_guests_for_slot の重複判定・人数合計を検証する。
	 *
	 * 判定スロットは 10:00-11:00 固定。各ケースの予約リストに対し、
	 * 重複する予約の人数合計（人数未設定は1名扱い）が返ることを確認する。
	 */
	public function test_count_guests_for_slot(): void {
		$tz      = new DateTimeZone( 'Asia/Tokyo' );
		$service = new Availability_Service();
		$start   = new DateTimeImmutable( '2026-04-01 10:00:00', $tz );
		$end     = new DateTimeImmutable( '2026-04-01 11:00:00', $tz );

		$test_cases = array(
			array(
				'test_condition_name' => '重複する2件（いずれも人数未設定）の場合 => 2（正常系）',
				'bookings'            => array(
					array(
						'start' => new DateTimeImmutable( '2026-04-01 09:30:00', $tz ),
						'end'   => new DateTimeImmutable( '2026-04-01 10:30:00', $tz ),
					),
					array(
						'start' => new DateTimeImmutable( '2026-04-01 10:30:00', $tz ),
						'end'   => new DateTimeImmutable( '2026-04-01 11:30:00', $tz ),
					),
				),
				'expected'            => 2,
			),
			array(
				'test_condition_name' => '重複する2件（3名 + 人数未設定で1名扱い）の場合 => 4（正常系・複数人）',
				'bookings'            => array(
					array(
						'start'  => new DateTimeImmutable( '2026-04-01 09:30:00', $tz ),
						'end'    => new DateTimeImmutable( '2026-04-01 10:30:00', $tz ),
						'guests' => 3,
					),
					array(
						'start' => new DateTimeImmutable( '2026-04-01 10:30:00', $tz ),
						'end'   => new DateTimeImmutable( '2026-04-01 11:30:00', $tz ),
					),
				),
				'expected'            => 4,
			),
			array(
				'test_condition_name' => '重複しない予約のみの場合 => 0（境界値）',
				'bookings'            => array(
					array(
						'start' => new DateTimeImmutable( '2026-04-01 11:00:00', $tz ),
						'end'   => new DateTimeImmutable( '2026-04-01 12:00:00', $tz ),
					),
				),
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '予約リストが空の場合 => 0（境界値）',
				'bookings'            => array(),
				'expected'            => 0,
			),
		);

		foreach ( $test_cases as $case ) {
			$count = $service->count_guests_for_slot( $start, $end, $case['bookings'] );
			$this->assertSame( $case['expected'], $count, $case['test_condition_name'] );
		}
	}

	/**
	 * get_menu_max_capacity のデフォルト値（未設定時に1）を検証する。
	 * Verify get_menu_max_capacity returns 1 when meta is not set.
	 */
	public function test_get_menu_max_capacity_default(): void {
		// メタ読み取りの挙動を検証するため、複数人予約が利用可能な前提を整える。
		$this->enable_multiple_guests_context();

		$menu_id = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Test Menu',
			)
		);

		$service   = new Availability_Service();
		$menu_post = get_post( $menu_id );
		$this->assertInstanceOf( \WP_Post::class, $menu_post, 'get_post() は WP_Post を返すべき / get_post() should return WP_Post.' );
		$capacity = $service->get_menu_max_capacity( $menu_post );

		$this->assertSame( 1, $capacity, '未設定時はデフォルト1を返すべき / Should return default 1 when not set.' );
	}

	/**
	 * get_menu_max_capacity が設定値を返すことを検証する。
	 * Verify get_menu_max_capacity returns the configured value.
	 */
	public function test_get_menu_max_capacity_configured(): void {
		// 複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		// メタ読み取りの挙動を検証するため、複数人予約が利用可能な前提を整える。
		$this->enable_multiple_guests_context();

		$menu_id = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Test Menu',
			)
		);

		update_post_meta( $menu_id, '_vkbm_max_capacity', 5 );

		$service   = new Availability_Service();
		$menu_post = get_post( $menu_id );
		$this->assertInstanceOf( \WP_Post::class, $menu_post, 'get_post() は WP_Post を返すべき / get_post() should return WP_Post.' );
		$capacity = $service->get_menu_max_capacity( $menu_post );

		$this->assertSame( 5, $capacity, '設定値5を返すべき / Should return configured value 5.' );
	}

	/**
	 * get_menu_max_capacity が0以下の値を1に補正することを検証する。
	 * Verify get_menu_max_capacity clamps values below 1 to 1.
	 */
	public function test_get_menu_max_capacity_clamps_to_minimum(): void {
		// メタ読み取りの挙動を検証するため、複数人予約が利用可能な前提を整える。
		$this->enable_multiple_guests_context();

		$menu_id = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Test Menu',
			)
		);

		update_post_meta( $menu_id, '_vkbm_max_capacity', 0 );

		$service   = new Availability_Service();
		$menu_post = get_post( $menu_id );
		$this->assertInstanceOf( \WP_Post::class, $menu_post, 'get_post() は WP_Post を返すべき / get_post() should return WP_Post.' );
		$capacity = $service->get_menu_max_capacity( $menu_post );

		$this->assertSame( 1, $capacity, '0以下の値は1に補正すべき / Should clamp 0 to 1.' );
	}

	/**
	 * get_menu_max_capacity が複数人予約機能の全体設定・指名機能の状態でゲートされることを検証する（issue #281）。
	 *
	 * メニューに最大受付数5が設定されていても、複数人予約が利用できない状態（複数人予約OFF／指名ON）では
	 * 1対1予約のため上限1に固定される。option 未設定（既存サイト相当）かつ指名OFFのときは従来どおり設定値を返す。
	 *
	 * #391 でメニュー単位の指名機能設定（`_vkbm_disable_nomination`）を追加したため、`disable_nomination` を
	 * 明示指定するケース（サイト全体は指名ONのままメニュー単位で自動割り当てへ切り替える／メニュー単位で
	 * 明示的に「使う」を選ぶ）を追加し、両方とも従来どおりサイト全体の判定と等価になることを検証する。
	 */
	public function test_get_menu_max_capacity_gated_by_settings(): void {
		// 複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$test_cases = array(
			array(
				'test_condition_name' => 'option未設定（既存サイト相当）・指名OFF → 設定値5（後方互換：未設定は有効）',
				'multiple_guests'     => 'unset',
				'nomination_enabled'  => false,
				'disable_nomination'  => null,
				'expected'            => 5,
			),
			array(
				'test_condition_name' => '複数人予約ON・指名OFF → 設定値5（明示有効）',
				'multiple_guests'     => 'enabled',
				'nomination_enabled'  => false,
				'disable_nomination'  => null,
				'expected'            => 5,
			),
			array(
				'test_condition_name' => '複数人予約OFF（明示無効）・指名OFF → 上限1に固定（設定で抑止）',
				'multiple_guests'     => 'disabled',
				'nomination_enabled'  => false,
				'disable_nomination'  => null,
				'expected'            => 1,
			),
			array(
				'test_condition_name' => '複数人予約ON・指名ON（メニュー単位設定なし） → 設定値5（#392：指名ONでも1組の最大人数として使う。1枠1組・貸切扱い）',
				'multiple_guests'     => 'enabled',
				'nomination_enabled'  => true,
				'disable_nomination'  => null,
				'expected'            => 5,
			),
			array(
				'test_condition_name' => '複数人予約ON・サイト全体は指名ONだがメニュー単位で指名を無効化 → 設定値5（#391：メニュー単位で自動割り当てに切替）',
				'multiple_guests'     => 'enabled',
				'nomination_enabled'  => true,
				'disable_nomination'  => true,
				'expected'            => 5,
			),
			array(
				'test_condition_name' => '複数人予約ON・サイト全体は指名ONでメニュー単位も明示的に「使う」(false) → 設定値5（#392：指名を使うメニューでも定員は1組の最大人数として使う）',
				'multiple_guests'     => 'enabled',
				'nomination_enabled'  => true,
				'disable_nomination'  => false,
				'expected'            => 5,
			),
		);

		$service = new Availability_Service();

		foreach ( $test_cases as $case ) {
			// 全体設定を組み立てる。
			$repository                = new Settings_Repository();
			$settings                  = $repository->get_settings();
			$settings['staff_enabled'] = $case['nomination_enabled'];
			if ( 'unset' === $case['multiple_guests'] ) {
				unset( $settings['slot_capacity_enabled'] );
			} else {
				$settings['slot_capacity_enabled'] = ( 'enabled' === $case['multiple_guests'] );
			}
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Staff_Editor::clear_nomination_enabled_cache();

			// メニューに最大受付数5を設定する。
			$menu_id = $this->factory()->post->create(
				array(
					'post_type'   => Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_max_capacity', 5 );

			// メニュー単位の指名機能設定（#391）。null は「未設定（既定＝使う）」を意味するため触らない。
			if ( null !== $case['disable_nomination'] ) {
				update_post_meta( $menu_id, '_vkbm_disable_nomination', $case['disable_nomination'] );
			}

			$menu_post = get_post( $menu_id );
			$this->assertInstanceOf( \WP_Post::class, $menu_post, $case['test_condition_name'] );

			$this->assertSame(
				$case['expected'],
				$service->get_menu_max_capacity( $menu_post ),
				$case['test_condition_name']
			);

			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * collapse_slots_for_auto_assignment が capacity=max_capacity・remaining=最も空きの大きい単一スタッフの残り
	 * を返すことを検証する（1予約は分割せず単一スタッフへ割り当てるため）。
	 * Verify collapse uses capacity=max_capacity and remaining=max single-staff remaining.
	 */
	public function test_collapse_slots_with_capacity(): void {
		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// 2人のスタッフが同じ時間帯に空いている場合。
		// 2 staff members available at the same time slot.
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		// max_capacity = 3 で collapse する。
		// Collapse with max_capacity = 3.
		$result = $method->invoke( $service, $slots, 100, 3 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき / Slots should be collapsed into 1.' );
		// capacity = max_capacity(3)（1スタッフの上限）。
		$this->assertSame( 3, $result[0]['capacity'], 'capacity は max_capacity(3) であるべき' );
		// remaining = 最も空きの大きい単一スタッフの残り = 3-0 = 3。
		$this->assertSame( 3, $result[0]['remaining'], 'remaining は最も空きの大きい単一スタッフの残り(3) であるべき' );
	}

	/**
	 * collapse_slots_for_auto_assignment で max_capacity=1 の場合（デフォルト動作）を検証する。
	 * Verify collapse_slots_for_auto_assignment default behavior with max_capacity=1.
	 */
	public function test_collapse_slots_default_capacity(): void {
		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// 3人のスタッフが同じ時間帯に空いている場合。
		// 3 staff members available at the same time slot.
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '3-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 3,
					'name' => 'Staff C',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		// max_capacity = 1（デフォルト）で collapse する。
		// Collapse with max_capacity = 1 (default).
		$result = $method->invoke( $service, $slots, 100, 1 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき / Slots should be collapsed into 1.' );
		// capacity = max_capacity(1)。remaining = 最も空きの大きい単一スタッフの残り = 1-0 = 1。
		$this->assertSame( 1, $result[0]['capacity'], 'capacity は max_capacity(1) であるべき' );
		$this->assertSame( 1, $result[0]['remaining'], 'remaining は 1 であるべき' );
	}

	/**
	 * build_slots_from_entry が guest_count をスロットに含むことを検証する。
	 * Verify build_slots_from_entry includes guest_count in slot data.
	 */
	public function test_build_slots_includes_guest_count(): void {
		$tz   = new DateTimeZone( 'Asia/Tokyo' );
		$date = '2026-04-01';

		// 10:00-10:30 に既存予約がある場合。
		// Existing booking at 10:00-10:30.
		$bookings = array(
			array(
				'start' => new DateTimeImmutable( '2026-04-01 10:00:00', $tz ),
				'end'   => new DateTimeImmutable( '2026-04-01 10:30:00', $tz ),
			),
		);

		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'build_slots_from_entry' );
		$method->setAccessible( true );

		$shift_slots = array(
			array(
				'start' => '10:00',
				'end'   => '12:00',
			),
		);

		$result = $method->invoke(
			$service,
			$shift_slots,
			$date,
			$tz,
			30, // block_minutes
			30, // service_minutes
			null, // deadline_cutoff
			$bookings,
			10, // slot_step_minutes
			array() // fixed_start_times
		);

		// 10:00 スロットは既存予約と重複するのでスキップされる。
		// 10:00 slot conflicts and is skipped.
		// block_minutes=30 なので、次の利用可能スロットは 10:30 のはず。
		$this->assertNotEmpty( $result, '結果は空でないべき / Result should not be empty.' );

		// 最初のスロットが 10:30 から始まることを検証する。
		// Verify the first available slot starts at 10:30 (block_minutes=30).
		$first_slot_start = $result[0]['start']->format( 'H:i' );
		$this->assertSame( '10:30', $first_slot_start, '最初のスロットは 10:30 開始のはず / First slot should start at 10:30.' );

		// guest_count が含まれることを確認。
		// Verify guest_count is present.
		foreach ( $result as $slot ) {
			$this->assertArrayHasKey( 'guest_count', $slot, 'guest_count キーが存在すべき / guest_count key should exist.' );
		}
	}

	/**
	 * collapse_slots_for_auto_assignment で全スタッフに予約がある場合、
	 * remaining は最も空きの大きい単一スタッフの残りになることを検証する。
	 * Verify that when all staff have bookings, remaining = max single-staff remaining.
	 *
	 * #392: このテストは「指名を使わないメニューの複数人相乗り」を検証する趣旨のため、
	 * サイト全体の指名機能をOFFにしてから実行する。指名機能の既定値は true（is_nomination_enabled_for_menu()
	 * は実在しないメニューIDに対しても既定で「使う」を返す）のため、明示しないと #392 の1枠1組（貸切）判定が
	 * 効いてしまい、複数人相乗りではなく「予約が1件でもあれば残り0」という別の仕様を検証してしまう。
	 */
	public function test_collapse_slots_all_staff_booked(): void {
		$this->enable_multiple_guests_context();

		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// 2人のスタッフが同じ時間帯にそれぞれ1件ずつ予約済み（合計2件）。
		// 2 staff members each with 1 booking at the same time slot (total 2).
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		// capacity = max_capacity(3)。各スタッフ残り = 3-1 = 2 → remaining = 最大値 2。
		$result = $method->invoke( $service, $slots, 100, 3 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき' );
		$this->assertSame( 3, $result[0]['capacity'], 'capacity は max_capacity(3) であるべき' );
		$this->assertSame( 2, $result[0]['remaining'], 'remaining は最も空きの大きい単一スタッフの残り(3-1=2) であるべき' );
		// 予約済みスタッフも assignable_staff_ids に含まれる。
		// Booked staff are also included in assignable_staff_ids.
		$this->assertCount( 2, $result[0]['assignable_staff_ids'], '予約済みスタッフも含め2人が割り当て候補 / Both staff should be assignable.' );
	}

	/**
	 * #392: 指名を使うメニューでは「指名なし」（自動割り当て）の予約も1枠1組（貸切）扱いになり、
	 * 既に1件でも予約があるスタッフには相乗りさせない（max_capacity 未達でも remaining=0）ことを検証する。
	 * test_collapse_slots_all_staff_booked（指名を使わないメニュー）との対比：
	 * 同じ「全スタッフに1名ずつ予約済み・max_capacity=3」の状況でも、
	 * 指名を使わない場合は remaining=2（相乗り可）、指名を使う場合は remaining=0（相乗り不可）になる。
	 */
	public function test_collapse_slots_exclusive_when_menu_uses_nomination(): void {
		// 複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		// このメニューで指名を使う状態（サイト全体ON・メニュー単位も明示的に無効化しない＝既定で使う）にする。
		$repository                        = new Settings_Repository();
		$settings                          = $repository->get_settings();
		$settings['staff_enabled']         = true;
		$settings['slot_capacity_enabled'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();

		$menu_id = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// 2人のスタッフが同じ時間帯にそれぞれ1件ずつ予約済み（合計2件）。max_capacity=3 のため
		// 「指名を使わない」なら本来まだ2名分の相乗り余地があるが、指名を使うメニューでは
		// 1枠1組（貸切）のためこの余地を使わせない。
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		$result = $method->invoke( $service, $slots, $menu_id, 3 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき' );
		$this->assertSame( 3, $result[0]['capacity'], 'capacity は max_capacity(3) であるべき' );
		$this->assertSame(
			0,
			$result[0]['remaining'],
			'指名を使うメニューは1枠1組のため、既に予約があるスタッフは相乗り不可＝remainingは0であるべき'
		);

		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * #392: 指名を使うメニューでも、まだ予約が入っていない別のスタッフには「指名なし」で新規に
	 * 1組を割り当てられることを検証する（定員はスタッフ1人あたりのため、スタッフの人数分だけ組が入る）。
	 */
	public function test_collapse_slots_allows_new_group_on_free_staff_when_menu_uses_nomination(): void {
		$repository                        = new Settings_Repository();
		$settings                          = $repository->get_settings();
		$settings['staff_enabled']         = true;
		$settings['slot_capacity_enabled'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();

		$menu_id = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// スタッフA：既に1名の予約あり（占有済み）。スタッフB：予約なし（空き）。
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'guest_count'      => 0,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		$result = $method->invoke( $service, $slots, $menu_id, 3 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき' );
		$this->assertSame(
			3,
			$result[0]['remaining'],
			'空いているスタッフBがいるため、remainingはmax_capacity(3)のまま新規1組を受け付けられるべき'
		);

		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * collapse_slots_for_auto_assignment で一部のスタッフのみ予約がある場合を検証する。
	 * Verify partial bookings: some staff booked, some free.
	 */
	public function test_collapse_slots_partial_bookings(): void {
		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// 3人のスタッフ：1人は予約あり、2人は空き。
		// 3 staff: 1 booked, 2 free.
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'guest_count'      => 0,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '3-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 3,
					'name' => 'Staff C',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'guest_count'      => 0,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		// capacity = max_capacity(3)。空きスタッフ B/C の残り = 3-0 = 3 → remaining = 最大値 3。
		$result = $method->invoke( $service, $slots, 100, 3 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき' );
		$this->assertSame( 3, $result[0]['capacity'], 'capacity は max_capacity(3) であるべき' );
		$this->assertSame( 3, $result[0]['remaining'], 'remaining は最も空きの大きい単一スタッフの残り(空きスタッフ 3-0=3) であるべき' );
	}

	/**
	 * get_menu_min_capacity が最小催行人数（グループ開催型）を返すこと、
	 * および各種ゲート・クランプが効くことを検証する。
	 *
	 * - 未設定・最大受付数1（1対1）では 0（制約なし）。
	 * - 設定値は最大受付数を上限にクランプされる。
	 * - 複数人予約OFF／指名ONでは最大受付数が1に固定されるため 0 を返す。
	 * - 「貸し切り予約」ONのメニューは最初の1件で枠が閉じるため 0 を返す（#968。最低人数は受付制限で扱う）。
	 */
	public function test_get_menu_min_capacity(): void {
		// 複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$service = new Availability_Service();

		$test_cases = array(
			array(
				'test_condition_name' => '複数人予約ON・指名OFF・最大5・最小3 => 3（正常系）',
				'multiple_guests'     => true,
				'nomination_enabled'  => false,
				'max_capacity'        => 5,
				'min_capacity'        => 3,
				'expected'            => 3,
			),
			array(
				'test_condition_name' => '複数人予約ON・指名OFF・最大3・最小未設定 => 0（正常系：制約なし＝後方互換）',
				'multiple_guests'     => true,
				'nomination_enabled'  => false,
				'max_capacity'        => 3,
				'min_capacity'        => null,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '複数人予約ON・指名OFF・最大3・最小5（max超過） => 3にクランプ（境界値）',
				'multiple_guests'     => true,
				'nomination_enabled'  => false,
				'max_capacity'        => 3,
				'min_capacity'        => 5,
				'expected'            => 3,
			),
			array(
				'test_condition_name' => '複数人予約OFF・指名OFF・最大5・最小3 => 0（最大受付数1固定で制約なし＝ゲート）',
				'multiple_guests'     => false,
				'nomination_enabled'  => false,
				'max_capacity'        => 5,
				'min_capacity'        => 3,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '複数人予約ON・指名ON・最大5・最小3 => 0（#392：指名を使うメニューは1枠1組のため催行判定の概念が無く、常に制約なし）',
				'multiple_guests'     => true,
				'nomination_enabled'  => true,
				'max_capacity'        => 5,
				'min_capacity'        => 3,
				'expected'            => 0,
			),
			array(
				'test_condition_name'   => '複数人予約ON・指名OFF・貸し切り予約ON・最大5・最小3 => 0（#968：最初の1件で枠が閉じ催行判定の概念が無いため、最低人数は受付制限側で扱う）',
				'multiple_guests'       => true,
				'nomination_enabled'    => false,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'exclusive_when_booked' => true,
				'expected'              => 0,
			),
		);

		foreach ( $test_cases as $case ) {
			// 全体設定（指名・複数人予約）を組み立てる。
			$repository                        = new Settings_Repository();
			$settings                          = $repository->get_settings();
			$settings['staff_enabled']         = $case['nomination_enabled'];
			$settings['slot_capacity_enabled'] = $case['multiple_guests'];
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Staff_Editor::clear_nomination_enabled_cache();

			$menu_id = $this->factory()->post->create(
				array(
					'post_type'   => Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_capacity'] );
			if ( null !== $case['min_capacity'] ) {
				update_post_meta( $menu_id, '_vkbm_min_capacity', $case['min_capacity'] );
			}
			if ( ! empty( $case['exclusive_when_booked'] ) ) {
				update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
				update_post_meta( $menu_id, '_vkbm_exclusive_when_booked', true );
			}

			$menu_post = get_post( $menu_id );
			$this->assertInstanceOf( \WP_Post::class, $menu_post, $case['test_condition_name'] );

			$this->assertSame(
				$case['expected'],
				$service->get_menu_min_capacity( $menu_post ),
				$case['test_condition_name']
			);

			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * get_menu_nomination_min_guests が指名を使うメニューの最低申し込み人数（受付制限。#393）を
	 * 返すこと、および各種ゲート・クランプが効くことを検証する。
	 *
	 * get_menu_min_capacity()（催行状態の表示専用）とは別の取得経路であり、
	 * 「指名を使う かつ 複数人一括予約ON かつ 予約枠の定員2以上」のときだけ値を返し、
	 * それ以外は実効0（制限なし）を返す。
	 * #968: 指名を使わなくても「貸し切り予約」ONのメニューは最初の1件で枠が閉じるため、同じ受付制限になる。
	 */
	public function test_get_menu_nomination_min_guests(): void {
		// 複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約（予約枠の定員）は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$service = new Availability_Service();

		$test_cases = array(
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員5・最低3 => 3（正常系）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'expected'              => 3,
			),
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員3・最低未設定 => 0（正常系：制約なし＝後方互換）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => null,
				'expected'              => 0,
			),
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員3・最低5（定員超過） => 3にクランプ（境界値）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 5,
				'expected'              => 3,
			),
			array(
				'test_condition_name'   => '指名ON・複数人一括予約OFF・定員5・最低3 => 0（条件2未達：申込人数が常に1名固定になるため実効0）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => false,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'expected'              => 0,
			),
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員1（未設定扱い）・最低3 => 0（条件3未達：定員2未満）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 1,
				'min_capacity'          => 3,
				'expected'              => 0,
			),
			array(
				'test_condition_name'   => '指名OFF・複数人予約ON・定員5・最低3 => 0（条件1未達：指名を使わないメニューは受付制限が無効）',
				'nomination_enabled'    => false,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'expected'              => 0,
			),
			array(
				'test_condition_name'   => '指名ON・予約枠の定員機能OFF（サイト全体）・複数人予約ON・定員5・最低3 => 0（定員機能OFFで実効定員1固定）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => false,
				'allow_multiple_guests' => true,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'expected'              => 0,
			),
			array(
				'test_condition_name'   => '指名OFF・貸し切り予約ON・複数人予約ON・定員5・最低3 => 3（#968：最初の1件で枠が閉じるため最低人数は受付制限）',
				'nomination_enabled'    => false,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'exclusive_when_booked' => true,
				'expected'              => 3,
			),
			array(
				'test_condition_name'   => '指名ON・貸し切り予約ON・複数人予約ON・定員5・最低3 => 3（#968：指名ありでも同じ）',
				'nomination_enabled'    => true,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'exclusive_when_booked' => true,
				'expected'              => 3,
			),
			array(
				'test_condition_name'   => '指名OFF・貸し切り予約ON・複数人予約ON・定員3・最低5（定員超過） => 3にクランプ（#968：境界値）',
				'nomination_enabled'    => false,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 5,
				'exclusive_when_booked' => true,
				'expected'              => 3,
			),
			array(
				'test_condition_name'   => '指名OFF・貸し切り予約ON・複数人一括予約OFF・定員5・最低3 => 0（#968：申込人数が1名固定のため実効0）',
				'nomination_enabled'    => false,
				'slot_capacity_enabled' => true,
				'allow_multiple_guests' => false,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'exclusive_when_booked' => true,
				'expected'              => 0,
			),
			array(
				'test_condition_name'   => '指名OFF・貸し切り予約ON・予約枠の定員機能OFF（サイト全体）・定員5・最低3 => 0（#968：定員機能OFFで実効定員1固定）',
				'nomination_enabled'    => false,
				'slot_capacity_enabled' => false,
				'allow_multiple_guests' => true,
				'max_capacity'          => 5,
				'min_capacity'          => 3,
				'exclusive_when_booked' => true,
				'expected'              => 0,
			),
			array(
				'test_condition_name'       => '指名OFF・予約者による貸し切り指定のみON・定員5・最低3 => 0（#968：予約者指定側の既存挙動は変えない）',
				'nomination_enabled'        => false,
				'slot_capacity_enabled'     => true,
				'allow_multiple_guests'     => true,
				'max_capacity'              => 5,
				'min_capacity'              => 3,
				'exclusive_user_selectable' => true,
				'expected'                  => 0,
			),
		);

		foreach ( $test_cases as $case ) {
			// 全体設定（指名・予約枠の定員機能）を組み立てる。
			$repository                        = new Settings_Repository();
			$settings                          = $repository->get_settings();
			$settings['staff_enabled']         = $case['nomination_enabled'];
			$settings['slot_capacity_enabled'] = $case['slot_capacity_enabled'];
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Staff_Editor::clear_nomination_enabled_cache();

			$menu_id = $this->factory()->post->create(
				array(
					'post_type'   => Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_capacity'] );
			if ( null !== $case['min_capacity'] ) {
				update_post_meta( $menu_id, '_vkbm_min_capacity', $case['min_capacity'] );
			}
			if ( $case['allow_multiple_guests'] ) {
				update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
			}
			if ( ! empty( $case['exclusive_when_booked'] ) ) {
				update_post_meta( $menu_id, '_vkbm_exclusive_when_booked', true );
			}
			if ( ! empty( $case['exclusive_user_selectable'] ) ) {
				update_post_meta( $menu_id, '_vkbm_exclusive_user_selectable', true );
			}

			$menu_post = get_post( $menu_id );
			$this->assertInstanceOf( \WP_Post::class, $menu_post, $case['test_condition_name'] );

			$this->assertSame(
				$case['expected'],
				$service->get_menu_nomination_min_guests( $menu_post ),
				$case['test_condition_name']
			);

			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * collapse_slots_for_auto_assignment が min_capacity と booked_guests（スタッフ横断の合計予約人数）を
	 * スロットに含めることを検証する。
	 *
	 * グループ開催型では同一時間帯がスタッフ横断で1枠に集約されるため、
	 * booked_guests は各スタッフ枠の guest_count の合計になる。
	 */
	public function test_collapse_slots_includes_min_capacity_and_booked_guests(): void {
		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// 同一時間帯に2スタッフ（A:2名予約 / B:1名予約）が相乗りしている状況。
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 2,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
			array(
				'slot_id'          => '2-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 2,
					'name' => 'Staff B',
				),
				'capacity'         => 1,
				'remaining'        => 0,
				'guest_count'      => 1,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		$test_cases = array(
			array(
				'test_condition_name' => '最小催行人数4・合計予約3名 => min_capacity=4, booked_guests=3（未達ケース）',
				'min_capacity'        => 4,
				'expected'            => array(
					'min_capacity'  => 4,
					'booked_guests' => 3,
				),
			),
			array(
				'test_condition_name' => '最小催行人数0（制約なし）・合計予約3名 => min_capacity=0, booked_guests=3（後方互換）',
				'min_capacity'        => 0,
				'expected'            => array(
					'min_capacity'  => 0,
					'booked_guests' => 3,
				),
			),
		);

		foreach ( $test_cases as $case ) {
			// max_capacity=5（合計3名が入れる余地あり）、min_capacity をケースごとに変える。
			$result = $method->invoke( $service, $slots, 100, 5, $case['min_capacity'] );

			$this->assertCount( 1, $result, $case['test_condition_name'] );
			$this->assertSame( $case['expected']['min_capacity'], $result[0]['min_capacity'], $case['test_condition_name'] );
			// booked_guests は A(2) + B(1) = 3（スタッフ横断の合計）。
			$this->assertSame( $case['expected']['booked_guests'], $result[0]['booked_guests'], $case['test_condition_name'] );
		}
	}

	/**
	 * collapse_slots_for_auto_assignment でスタッフ1人・max_capacity=3 の場合を検証する。
	 * Verify single staff with max_capacity=3: remaining equals max_capacity.
	 */
	public function test_collapse_slots_single_staff_high_capacity(): void {
		$service    = new Availability_Service();
		$reflection = new ReflectionClass( $service );
		$method     = $reflection->getMethod( 'collapse_slots_for_auto_assignment' );
		$method->setAccessible( true );

		// スタッフ1人、予約なし。
		// 1 staff member, no bookings.
		$slots = array(
			array(
				'slot_id'          => '1-20260401100000',
				'start_at'         => '2026-04-01T10:00:00+09:00',
				'end_at'           => '2026-04-01T11:00:00+09:00',
				'service_end_at'   => '2026-04-01T10:50:00+09:00',
				'duration_minutes' => 50,
				'staff'            => array(
					'id'   => 1,
					'name' => 'Staff A',
				),
				'capacity'         => 1,
				'remaining'        => 1,
				'guest_count'      => 0,
				'flags'            => array(
					'is_last_slot_of_day'   => false,
					'requires_confirmation' => false,
				),
				'auto_assign'      => true,
			),
		);

		// max_capacity=3, スタッフ1人でも remaining=3。
		// max_capacity=3, even with 1 staff remaining should be 3.
		$result = $method->invoke( $service, $slots, 100, 3 );

		$this->assertCount( 1, $result, 'スロットは1つに集約されるべき / Slots should be collapsed into 1.' );
		$this->assertSame( 3, $result[0]['capacity'], 'capacity は 3 であるべき / capacity should be 3.' );
		$this->assertSame( 3, $result[0]['remaining'], 'スタッフ1人でも remaining は max_capacity(3) であるべき / remaining should be max_capacity(3) even with 1 staff.' );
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

	/** PR #311: 日別RESTの催行人数・別時刻・除外状態・未設定を検証する。 */
	public function test_get_daily_slots_capacity(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}
		$cases = array(
			'未達2名'          => array( array( array( 9, 2, 'confirmed' ) ), 3, array( 9 => array( 2, 3 ) ) ),
			'充足2名と1名'       => array( array( array( 9, 2, 'confirmed' ), array( 9, 1, 'confirmed' ) ), 3, array( 9 => array( 3, 2 ) ) ),
			'別開始時刻を合算しない'   => array(
				array( array( 9, 3, 'confirmed' ), array( 11, 1, 'confirmed' ) ),
				3,
				array(
					9  => array( 3, 2 ),
					11 => array( 1, 4 ),
				),
			),
			'キャンセルと無断欠席を除外' => array( array( array( 9, 2, 'confirmed' ), array( 9, 5, 'cancelled' ), array( 9, 5, 'no_show' ) ), 3, array( 9 => array( 2, 3 ) ) ),
			'最小未設定'         => array( array( array( 9, 2, 'confirmed' ) ), 0, array( 9 => array( 2, 3 ) ) ),
		);
		foreach ( $cases as $name => $case ) {
			$date                 = current_datetime()->modify( '+2 days' )->format( 'Y-m-d' );
			list( $menu, $staff ) = $this->seed_migration_day( $date );
			if ( 0 === $case[1] ) {
				delete_post_meta( $menu, '_vkbm_min_capacity' );
			}
			foreach ( $case[0] as $booking ) {
				$this->seed_migration_booking( $menu, $staff[0], $date, ...$booking );
			}
			$slots = $this->migration_daily_slots( $menu, $date );
			foreach ( $case[2] as $hour => $expected ) {
				$matches = array_values(
					array_filter(
						$slots,
						static function ( $slot ) use ( $hour ) {
							return (int) substr( $slot['start_at'], 11, 2 ) === $hour;
						}
					)
				);
				$this->assertNotEmpty( $matches, $name );
				$this->assertSame( 5, $matches[0]['capacity'], $name );
				$this->assertSame( $case[1], $matches[0]['min_capacity'], $name );
				$this->assertSame( $expected[0], $matches[0]['booked_guests'], $name );
				$this->assertSame( $expected[1], $matches[0]['remaining'], $name );
			}
		}
	}

	/** issue #392: 指名なしでも1組が担当を占有する。 */
	public function test_get_daily_slots_nomination_auto(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '指名は Pro 版限定機能のため、無料版ではスキップする。' );
		}
		foreach ( array(
			'別担当が空き'   => array( false, 3 ),
			'全担当が占有済み' => array( true, 0 ),
		) as $name => $case ) {
			$date                 = current_datetime()->modify( '+2 days' )->format( 'Y-m-d' );
			list( $menu, $staff ) = $this->seed_migration_day( $date, true );
			$this->seed_migration_booking( $menu, $staff[0], $date, 9, 3 );
			if ( $case[0] ) {
				$this->seed_migration_booking( $menu, $staff[1], $date, 9, 1 );
			}
			$matches = array_values(
				array_filter(
					$this->migration_daily_slots( $menu, $date ),
					static function ( $slot ) {
						return '09:00' === substr( $slot['start_at'], 11, 5 );
					}
				)
			);
			$this->assertNotEmpty( $matches, $name );
			$this->assertSame( $case[1], $matches[0]['remaining'], $name );
		}
	}
}
