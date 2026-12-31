<?php
/**
 * 予約の合計金額を返す公開関数 vkbm_calculate_booking_total() のテスト（#1322）。
 *
 * 同じ下書きから、この関数の戻り値と、予約確定が vkbm_booking_payment_check に渡す $base_total_price が一致することを確かめる。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use DateTimeImmutable;
use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\Bookings\Booking_Confirmation_Controller;
use VKBookingManager\Bookings\Booking_Draft_Controller;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\PostTypes\Shift_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/support/class-per-booking-notification-test-double.php';
require_once __DIR__ . '/support/class-per-booking-availability-test-double.php';

/**
 * 下書きから求めた合計と、確定処理が決済の照合に渡す合計が一致することを検証する。
 *
 * @group bookings
 * @group booking-total
 */
class Booking_Total_Calculation_Test extends WP_UnitTestCase {
	private const TRANSIENT_PREFIX = 'vkbm_draft_';
	private const OWNER_COOKIE     = 'vkbm_draft_owner';

	/**
	 * テストで作った下書きのトークン。
	 *
	 * @var array<int, string>
	 */
	private array $tokens = array();

	/**
	 * setUp で退避する全体設定。
	 *
	 * @var mixed
	 */
	private $original_settings = false;

	/**
	 * 元のサイトタイムゾーン文字列。
	 *
	 * @var string
	 */
	private string $original_timezone_string = '';

	/**
	 * テスト前に設定を退避する。
	 */
	protected function setUp(): void {
		parent::setUp();

		// tearDown() はスキップ時にも実行されるため、退避はスキップ判定より前に行う。
		$this->original_settings        = get_option( Settings_Repository::OPTION_KEY, false );
		$this->original_timezone_string = (string) get_option( 'timezone_string', '' );

		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '貸し切り・宿泊は Pro 版限定のため、無料版ではスキップする。' );
		}

		update_option( 'timezone_string', 'Asia/Tokyo' );
	}

	/**
	 * テスト後に設定・下書き・ログイン状態を元に戻す。
	 */
	protected function tearDown(): void {
		foreach ( $this->tokens as $token ) {
			delete_transient( self::TRANSIENT_PREFIX . $token );
		}
		$this->tokens = array();
		unset( $_COOKIE[ self::OWNER_COOKIE ] );
		update_option( 'timezone_string', $this->original_timezone_string );
		if ( false === $this->original_settings ) {
			delete_option( Settings_Repository::OPTION_KEY );
		} else {
			update_option( Settings_Repository::OPTION_KEY, $this->original_settings );
		}
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * 業種プリセットを設定する（指名・予約枠の定員機能 ON）。
	 *
	 * @param string $preset 業種プリセットのキー。
	 */
	private function set_site( string $preset ): void {
		Industry_Presets::clear_cache();
		update_option(
			Settings_Repository::OPTION_KEY,
			array_merge(
				( new Settings_Repository() )->get_default_settings(),
				array(
					'industry_preset'       => $preset,
					'staff_enabled'         => true,
					'slot_capacity_enabled' => true,
				)
			)
		);
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * スタッフ（指名料つき）とメニュー（基本料金・定員8・複数人一括予約あり）を作る。
	 *
	 * @param int                  $base_price     基本料金。
	 * @param int                  $nomination_fee スタッフの指名料。
	 * @param array<string, mixed> $meta           追加のメニューメタ。
	 * @return array{menu_id: int, staff_id: int}
	 */
	private function create_slot_menu( int $base_price, int $nomination_fee, array $meta ): array {
		$staff_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $staff_id, Staff_Editor::META_NOMINATION_FEE, $nomination_fee );
		$menu_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_max_capacity', 8 );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
		update_post_meta( $menu_id, '_vkbm_base_price', $base_price );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $menu_id, $key, $value );
		}

		return array(
			'menu_id'  => $menu_id,
			'staff_id' => $staff_id,
		);
	}

	/**
	 * 下書きを確定し、決済の照合（vkbm_booking_payment_check）に渡された合計を返す。
	 *
	 * @param array<string, mixed> $draft              下書き。
	 * @param Availability_Service $availability_service 空き状況のサービス。
	 * @param array<string, mixed> $request_params     確定リクエストへ足す値。
	 * @return array{result: WP_REST_Response|WP_Error, amount: int|null} 確定結果と、照合に渡された合計。
	 */
	private function confirm_and_capture_amount( array $draft, Availability_Service $availability_service, array $request_params = array() ): array {
		wp_set_current_user( $this->factory()->user->create() );
		$_COOKIE[ self::OWNER_COOKIE ] = 'owner_test';

		$token          = 'token_' . strtolower( wp_generate_password( 8, false, false ) );
		$this->tokens[] = $token;
		set_transient( self::TRANSIENT_PREFIX . $token, array_merge( $draft, array( 'owner_user_id' => (int) get_current_user_id() ) ) );

		$captured = null;
		$callback = static function ( $result, $request, $draft_data, $amount ) use ( &$captured ) {
			$captured = $amount;
			return $result;
		};
		add_filter( 'vkbm_booking_payment_check', $callback, 10, 4 );
		try {
			$request = new WP_REST_Request( 'POST', '/vkbm/v1/bookings' );
			$request->set_param( 'token', $token );
			$request->set_param( 'agree_terms', true );
			foreach ( $request_params as $key => $value ) {
				$request->set_param( $key, $value );
			}
			$controller = new Booking_Confirmation_Controller( new Per_Booking_Notification_Test_Double(), new Settings_Repository(), $availability_service );
			$result     = $controller->create_booking( $request );
		} finally {
			remove_filter( 'vkbm_booking_payment_check', $callback, 10 );
		}

		return array(
			'result' => $result,
			'amount' => $captured,
		);
	}

	/**
	 * 時間枠の予約の、空き枠の返却を固定したサービスを返す。
	 *
	 * @param int    $staff_id    スタッフ ID。
	 * @param string $start       開始。
	 * @param string $end         終了。
	 * @param bool   $auto_assign 自動割当の枠か。
	 * @return Availability_Service
	 */
	private function build_slot_availability( int $staff_id, string $start, string $end, bool $auto_assign ): Availability_Service {
		return new Per_Booking_Availability_Test_Double(
			array(
				'slot_id'              => 'slot-1',
				'start_at'             => $start,
				'end_at'               => $end,
				'service_end_at'       => $end,
				'staff'                => array( 'id' => $staff_id ),
				'assignable_staff_ids' => array( $staff_id ),
				'auto_assign'          => $auto_assign,
			)
		);
	}

	/**
	 * vkbm_calculate_booking_total: 時間枠の予約で、戻り値が期待の金額で、確定処理が照合に渡す合計と一致する。
	 */
	public function test_vkbm_calculate_booking_total(): void {
		$exclusive_meta = array(
			'_vkbm_exclusive_user_selectable' => '1',
			'_vkbm_exclusive_fee_per_person'  => 1000,
		);
		$price_tiers    = array(
			array(
				'label' => '大人',
				'price' => 5000,
			),
			array(
				'label' => '子供',
				'price' => 3000,
			),
		);

		$test_cases = array(
			array(
				'test_condition_name' => '通常・1名 => 基本料金 10000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array(),
				'draft'               => array( 'guests' => 1 ),
				'auto_assign'         => true,
				'expected'            => 10000,
			),
			array(
				'test_condition_name' => '通常・3名 => 基本料金 × 3 = 30000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array(),
				'draft'               => array( 'guests' => 3 ),
				'auto_assign'         => true,
				'expected'            => 30000,
			),
			array(
				'test_condition_name' => '料金区分あり・大人2名と子供1名 => 5000 × 2 + 3000 = 13000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array( '_vkbm_price_tiers' => $price_tiers ),
				'draft'               => array(
					'guests'      => 3,
					'guest_tiers' => array( 2, 1 ),
				),
				'auto_assign'         => true,
				'expected'            => 13000,
			),
			array(
				'test_condition_name' => '貸し切り・無料になる人数なし・3名 => 30000 + 1000 × 3 = 33000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => $exclusive_meta,
				'draft'               => array(
					'guests'         => 3,
					'user_exclusive' => true,
				),
				'auto_assign'         => true,
				'expected'            => 33000,
			),
			array(
				'test_condition_name' => '貸し切り・無料になる人数（3名以上）に達する3名 => 貸し切り料金は0円で 30000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array_merge( $exclusive_meta, array( '_vkbm_exclusive_fee_exempt_guests' => 3 ) ),
				'draft'               => array(
					'guests'         => 3,
					'user_exclusive' => true,
				),
				'auto_assign'         => true,
				'expected'            => 30000,
			),
			array(
				'test_condition_name' => '貸し切り・無料になる人数（5名以上）に達しない3名 => 30000 + 3000 = 33000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array_merge( $exclusive_meta, array( '_vkbm_exclusive_fee_exempt_guests' => 5 ) ),
				'draft'               => array(
					'guests'         => 3,
					'user_exclusive' => true,
				),
				'auto_assign'         => true,
				'expected'            => 33000,
			),
			array(
				'test_condition_name' => '基本料金0円 + 貸し切り料金だけ・3名 => 1000 × 3 = 3000',
				'site'                => 'custom',
				'base_price'          => 0,
				'staff_fee'           => 0,
				'meta'                => $exclusive_meta,
				'draft'               => array(
					'guests'         => 3,
					'user_exclusive' => true,
				),
				'auto_assign'         => true,
				'expected'            => 3000,
			),
			array(
				'test_condition_name' => '指名料あり（指名した予約）・1名 => 10000 + 500 = 10500',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array(),
				'draft'               => array(
					'guests'             => 1,
					'is_staff_preferred' => true,
					'nomination_fee'     => 500,
				),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 10500,
			),
			array(
				'test_condition_name' => '指名料あり・下書きの指名料が0円でも、指名したスタッフの現在の指名料を使う => 10500',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array(),
				'draft'               => array(
					'guests'             => 1,
					'is_staff_preferred' => true,
					'nomination_fee'     => 0,
				),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 10500,
			),
			array(
				'test_condition_name' => '自動割当（指名なし）でスタッフに指名料がある => 指名料はかからず 10000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array(),
				'draft'               => array( 'guests' => 1 ),
				'auto_assign'         => true,
				'expected'            => 10000,
			),
			array(
				'test_condition_name' => 'メニュー単位で指名を使わない設定 => 指名した下書きでも指名料なしで 10000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array( '_vkbm_disable_nomination' => '1' ),
				'draft'               => array(
					'guests'             => 1,
					'is_staff_preferred' => true,
					'nomination_fee'     => 500,
				),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 10000,
			),
			array(
				'test_condition_name' => 'メニュー単位で指名料を取らない設定 => 指名料なしで 10000',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array( '_vkbm_disable_nomination_fee' => '1' ),
				'draft'               => array(
					'guests'             => 1,
					'is_staff_preferred' => true,
					'nomination_fee'     => 500,
				),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 10000,
			),
			array(
				'test_condition_name' => '宿泊モードのサイトの時間枠プラン・指名した予約 => 指名料は0円で 10000',
				'site'                => 'lodging',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array(),
				'draft'               => array(
					'guests'             => 1,
					'is_staff_preferred' => true,
					'nomination_fee'     => 500,
				),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 10000,
			),
			array(
				'test_condition_name' => '料金を表示しないメニュー（貸し切り料金・指名料あり） => 0円',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array_merge( $exclusive_meta, array( '_vkbm_hide_price' => '1' ) ),
				'draft'               => array(
					'guests'             => 3,
					'user_exclusive'     => true,
					'is_staff_preferred' => true,
					'nomination_fee'     => 500,
				),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 0,
			),
			array(
				'test_condition_name' => '1ツアーあたり・料金区分あり・規定人数2名を超える大人3名と子供1名 => 10000 + 超過の大人5000 + 超過の子供3000 = 18000',
				'site'                => 'activity',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array(
					'_vkbm_price_unit'  => 'per_booking',
					Service_Menu_Post_Type::META_EXTRA_GUEST_ENABLED => '1',
					Service_Menu_Post_Type::META_INCLUDED_GUESTS => 2,
					'_vkbm_price_tiers' => $price_tiers,
				),
				'draft'               => array(
					'guests'      => 4,
					'guest_tiers' => array( 3, 1 ),
				),
				'auto_assign'         => true,
				'expected'            => 18000,
			),
			array(
				'test_condition_name' => '指名フラグなしで担当あり（resource_id > 0）の下書き => 指名として扱い 10000 + 500 = 10500',
				'site'                => 'custom',
				'base_price'          => 10000,
				'staff_fee'           => 500,
				'meta'                => array(),
				'draft'               => array( 'guests' => 1 ),
				'with_staff'          => true,
				'auto_assign'         => false,
				'expected'            => 10500,
			),
			array(
				'test_condition_name' => '1ツアーあたり（アクティビティのサイト）・5名 => 人数を掛けず 10000',
				'site'                => 'activity',
				'base_price'          => 10000,
				'staff_fee'           => 0,
				'meta'                => array( '_vkbm_price_unit' => 'per_booking' ),
				'draft'               => array( 'guests' => 5 ),
				'auto_assign'         => true,
				'expected'            => 10000,
			),
		);

		foreach ( $test_cases as $index => $case ) {
			$this->set_site( $case['site'] );
			$menu  = $this->create_slot_menu( $case['base_price'], $case['staff_fee'], $case['meta'] );
			$date  = sprintf( '2026-12-%02d', $index + 1 );
			$start = $date . 'T10:00:00+09:00';
			$end   = $date . 'T11:00:00+09:00';
			$draft = array_merge(
				array(
					'menu_id'     => $menu['menu_id'],
					'resource_id' => ! empty( $case['with_staff'] ) ? $menu['staff_id'] : 0,
					'slot'        => array(
						'slot_id'  => 'slot-1',
						'start_at' => $start,
						'end_at'   => $end,
					),
					'meta'        => array( 'timezone' => 'Asia/Tokyo' ),
				),
				$case['draft']
			);

			// 下書きから決済前に合計を求める。
			$total = vkbm_calculate_booking_total( $draft );
			$this->assertSame( $case['expected'], $total, $case['test_condition_name'] . ' / 関数の戻り値' );

			// 同じ下書きを確定し、決済の照合に渡された合計と比べる。
			$confirmed = $this->confirm_and_capture_amount( $draft, $this->build_slot_availability( $menu['staff_id'], $start, $end, $case['auto_assign'] ) );
			$this->assertInstanceOf( WP_REST_Response::class, $confirmed['result'], $case['test_condition_name'] . ' / 予約を確定できる: ' . ( is_wp_error( $confirmed['result'] ) ? $confirmed['result']->get_error_code() : '' ) );
			$this->assertSame( $total, $confirmed['amount'], $case['test_condition_name'] . ' / 確定処理が照合に渡す合計と一致' );
		}
	}

	/**
	 * 泊の予約の下書きを、客室・メニュー・シフトごと用意して保存する。
	 *
	 * @param string               $surcharge 客室の追加料金（空なら設定しない）。
	 * @param array<string, mixed> $menu_meta 追加のメニューメタ。
	 * @param array<string, mixed> $extra     下書きの保存リクエストへ足す値。
	 * @param int                  $nights    泊数。
	 * @return array<string, mixed> 保存済みの下書き。
	 */
	private function create_lodging_draft( string $surcharge, array $menu_meta, array $extra, int $nights ): array {
		$room_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		if ( '' !== $surcharge ) {
			update_post_meta( $room_id, Staff_Editor::META_NOMINATION_FEE, $surcharge );
		}
		// 前後のひと月ぶん、毎日営業のシフトを作る。
		$today = new DateTimeImmutable( 'first day of this month', wp_timezone() );
		foreach ( array( '-1 month', 'now', '+1 month', '+2 month' ) as $offset ) {
			$month = $today->modify( $offset );
			$days  = array();
			for ( $day = 1; $day <= 31; $day++ ) {
				$days[ $day ] = array(
					'status' => 'open',
					'slots'  => array(),
				);
			}
			$this->factory()->post->create(
				array(
					'post_type'   => Shift_Post_Type::POST_TYPE,
					'post_status' => 'publish',
					'meta_input'  => array(
						'_vkbm_shift_resource_id' => $room_id,
						'_vkbm_shift_year'        => (int) $month->format( 'Y' ),
						'_vkbm_shift_month'       => (int) $month->format( 'n' ),
						'_vkbm_shift_days'        => $days,
					),
				)
			);
		}
		$menu_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( $room_id ) );
		update_post_meta( $menu_id, '_vkbm_base_price', 10000 );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_BOOKING_UNIT, Service_Menu_Post_Type::BOOKING_UNIT_NIGHT );
		foreach ( $menu_meta as $key => $value ) {
			update_post_meta( $menu_id, $key, $value );
		}

		// 実際の下書きの保存処理で、泊の下書きを作る。
		wp_set_current_user( $this->factory()->user->create() );
		$check_in = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+10 days' );
		$request  = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array_merge(
					array(
						'menu_id'        => $menu_id,
						'resource_id'    => $room_id,
						'check_in_date'  => $check_in->format( 'Y-m-d' ),
						'check_out_date' => $check_in->modify( sprintf( '+%d days', $nights ) )->format( 'Y-m-d' ),
						'guests'         => 1,
					),
					$extra
				)
			)
		);
		$saved = ( new Booking_Draft_Controller() )->save_draft( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $saved, $saved instanceof WP_Error ? $saved->get_error_code() : '' );
		$token          = (string) $saved->get_data()['token'];
		$this->tokens[] = $token;

		return (array) get_transient( self::TRANSIENT_PREFIX . $token );
	}

	/**
	 * vkbm_calculate_booking_total: 宿泊プランで、戻り値が（プランの料金＋客室の追加料金）× 泊数になり、確定処理が照合に渡す合計と一致する。
	 */
	public function test_vkbm_calculate_booking_total_lodging(): void {
		$test_cases = array(
			array(
				'test_condition_name' => '宿泊プラン・1泊・1名 => 10000',
				'menu_meta'           => array(),
				'extra'               => array(),
				'nights'              => 1,
				'expected'            => 10000,
			),
			array(
				'test_condition_name' => '宿泊プラン・2泊・1名・客室の追加料金3000円（宿泊のサイトでは追加料金を使わない） => 10000 × 2 = 20000',
				'surcharge'           => '3000',
				'menu_meta'           => array(),
				'extra'               => array(),
				'nights'              => 2,
				'expected'            => 20000,
			),
			array(
				'test_condition_name' => '宿泊プラン・2泊・1室1泊あたり・3名 => 人数を掛けず 10000 × 2 = 20000',
				'menu_meta'           => array(
					Service_Menu_Post_Type::META_NIGHT_PRICE_UNIT => Service_Menu_Post_Type::NIGHT_PRICE_UNIT_PER_ROOM,
					'_vkbm_max_capacity' => 4,
				),
				'extra'               => array( 'guests' => 3 ),
				'nights'              => 2,
				'expected'            => 20000,
			),
			array(
				'test_condition_name' => '宿泊プラン・2泊・1名1泊あたり・3名 => 10000 × 3 × 2 = 60000',
				'menu_meta'           => array(
					'_vkbm_allow_multiple_guests' => true,
					'_vkbm_max_capacity'          => 4,
				),
				'extra'               => array( 'guests' => 3 ),
				'nights'              => 2,
				'expected'            => 60000,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->set_site( 'lodging' );
			$draft = $this->create_lodging_draft( $case['surcharge'] ?? '', $case['menu_meta'], $case['extra'], $case['nights'] );

			$total = vkbm_calculate_booking_total( $draft );
			$this->assertSame( $case['expected'], $total, $case['test_condition_name'] . ' / 関数の戻り値' );

			$confirmed = $this->confirm_and_capture_amount( $draft, new Availability_Service(), array( 'customer_address_full' => '東京都1-2' ) );
			$this->assertInstanceOf( WP_REST_Response::class, $confirmed['result'], $case['test_condition_name'] . ' / 予約を確定できる: ' . ( is_wp_error( $confirmed['result'] ) ? $confirmed['result']->get_error_code() : '' ) );
			$this->assertSame( $total, $confirmed['amount'], $case['test_condition_name'] . ' / 確定処理が照合に渡す合計と一致' );
		}
	}

	/**
	 * vkbm_calculate_booking_total: 予約を確定できない下書きは WP_Error を返す。
	 */
	public function test_vkbm_calculate_booking_total_error(): void {
		$this->set_site( 'custom' );
		$slot_menu = $this->create_slot_menu( 10000, 500, array() );
		$this->set_site( 'lodging' );
		$night_menu = $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $night_menu, Service_Menu_Post_Type::META_BOOKING_UNIT, Service_Menu_Post_Type::BOOKING_UNIT_NIGHT );

		$other_post = $this->factory()->post->create( array( 'post_status' => 'publish' ) );

		$test_cases = array(
			array(
				'test_condition_name' => 'メニューがない下書き => invalid_draft',
				'draft'               => array( 'guests' => 1 ),
				'expected'            => 'invalid_draft',
			),
			array(
				'test_condition_name' => '存在しない menu_id の下書き => invalid_draft（0 円を返さない）',
				'draft'               => array(
					'menu_id' => 999999,
					'guests'  => 1,
				),
				'expected'            => 'invalid_draft',
			),
			array(
				'test_condition_name' => 'サービスメニュー以外の投稿を menu_id にした下書き => invalid_draft',
				'draft'               => array(
					'menu_id' => $other_post,
					'guests'  => 1,
				),
				'expected'            => 'invalid_draft',
			),
			array(
				'test_condition_name' => '指名なのに担当（resource_id）が 0 の下書き => staff_assignment_failed',
				'draft'               => array(
					'menu_id'            => $slot_menu['menu_id'],
					'resource_id'        => 0,
					'guests'             => 1,
					'is_staff_preferred' => true,
				),
				'expected'            => 'staff_assignment_failed',
			),
			array(
				'test_condition_name' => '泊単位のプランを日程のない（時間枠の）下書きで求める => 日程が必要でエラー',
				'draft'               => array(
					'menu_id' => $night_menu,
					'guests'  => 1,
					'slot'    => array( 'start_at' => '2026-12-01T10:00:00+09:00' ),
				),
				'expected'            => 'lodging_dates_required',
			),
		);

		foreach ( $test_cases as $case ) {
			$total = vkbm_calculate_booking_total( $case['draft'] );
			$this->assertInstanceOf( WP_Error::class, $total, $case['test_condition_name'] );
			$this->assertSame( $case['expected'], $total->get_error_code(), $case['test_condition_name'] );
		}
	}
}
