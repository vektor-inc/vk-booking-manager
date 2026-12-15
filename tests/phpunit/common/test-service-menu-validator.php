<?php
/**
 * サービスメニューの保存経路の契約テスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Common;

use VKBookingManager\Admin\Service_Menu_Editor;
use VKBookingManager\Common\Service_Menu_Validator;
use VKBookingManager\Common\Service_Period;
use VKBookingManager\Common\Reservation_Day;
use VKBookingManager\PostTypes\Service_Menu_Post_Type as Menu;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @group service-menu-validator
 */
class Service_Menu_Validator_Test extends WP_UnitTestCase {
	/** @var mixed 復元する全体設定。 */
	private $original_settings;

	/** 管理者でログインし、設定を退避する。 */
	protected function setUp(): void {
		parent::setUp();
		// WP 7.0・7.1 のテストライブラリは各テストの後に登録済みのメタを全て解除するため（7.2 は状態を復元する）、
		// init で登録されるメタをここで登録し直し、REST 経由の保存をどの版でも同じ条件にする。
		( new Menu() )->register_meta();
		$this->original_settings = get_option( Settings_Repository::OPTION_KEY, false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** 全体設定・通知・入力を復元する。 */
	protected function tearDown(): void {
		delete_transient( 'vkbm_reservation_day_notice_' . get_current_user_id() );
		if ( false === $this->original_settings ) {
			delete_option( Settings_Repository::OPTION_KEY );
		} else {
			update_option( Settings_Repository::OPTION_KEY, $this->original_settings );
		}
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();
		$_POST = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * 業種と定員機能を設定する。
	 *
	 * @param string $industry 業種。
	 * @param bool   $capacity 定員機能。
	 */
	private function configure( string $industry, bool $capacity ): void {
		update_option( Settings_Repository::OPTION_KEY, array_merge( ( new Settings_Repository() )->get_default_settings(), array( 'industry_preset' => $industry, 'slot_capacity_enabled' => $capacity, 'staff_enabled' => false ) ) );
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * 指定経路で部分入力を保存する。
	 *
	 * @param string $route 保存経路。
	 * @param array  $saved 保存済みメタ。
	 * @param array  $input メタ形式の入力。
	 * @return int 投稿 ID。
	 */
	private function save( string $route, array $saved, array $input ): int {
		$_POST = array();
		$id = self::factory()->post->create( array( 'post_type' => Menu::POST_TYPE, 'post_status' => 'draft' ) );
		foreach ( $saved as $key => $value ) {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
		if ( 'rest' === $route ) {
			$type = get_post_type_object( Menu::POST_TYPE );
			$base = $type->rest_base ?: Menu::POST_TYPE;
			$request = new WP_REST_Request( 'POST', '/wp/v2/' . $base . '/' . $id );
			$request->set_param( 'meta', $input );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		} elseif ( 'validator' === $route ) {
			Service_Menu_Validator::persist( $id, Service_Menu_Validator::validate( $saved, $input, Service_Menu_Validator::context() ) );
		} elseif ( 'quick' === $route ) {
			// クイック編集に無い欄は、同じ候補状態を保存済みメタとして渡す。
			// クイック編集からこれらの欄を新しく公開しない。
			$fields = array();
			foreach ( $input as $key => $value ) {
				if ( '_vkbm_reservation_day_type' === $key ) {
					$fields['reservation_day_type'] = $value;
				} else {
					update_post_meta( $id, $key, wp_slash( $value ) );
				}
			}
			$_POST = array( '_vkbm_service_menu_quick_nonce' => wp_create_nonce( 'vkbm_service_menu_quick_edit' ), 'vkbm_service_menu_quick' => $fields );
			( new Menu() )->save_quick_edit( $id, get_post( $id ), true );
		} else {
			$fields = array();
			foreach ( $input as $key => $value ) {
				$field = substr( $key, 6 );
				if ( in_array( $field, array( 'allow_multiple_guests', 'exclusive_when_booked', 'exclusive_user_selectable' ), true ) && ! $value ) {
					continue;
				}
				if ( 'price_tiers' === $field ) {
					$value = array( 'label' => array_column( $value, 'label' ), 'price' => array_column( $value, 'price' ) );
				}
				if ( in_array( $field, array( 'check_in_time', 'latest_check_in_time' ), true ) ) {
					$base = substr( $field, 0, -5 );
					$parts = explode( ':', $value );
					$fields[ $base . '_hour' ] = $parts[0];
					$fields[ $base . '_minute' ] = $parts[1] ?? '00';
				} else {
					$fields[ $field ] = $value;
				}
			}
			$_POST = array( '_vkbm_service_menu_nonce' => wp_create_nonce( 'vkbm_service_menu_meta' ), 'vkbm_service_menu' => wp_slash( $fields ) );
			( new Service_Menu_Editor() )->save_post( $id, get_post( $id ) );
		}
		$_POST = array();
		return $id;
	}

	/**
	 * @title 定員と従属メタの保存契約
	 * @check 管理画面・REST が同じ候補状態を同じメタへ整える。
	 */
	public function test_save_capacity_contract(): void {
		$this->configure( 'custom', true );
		$tiers = array( array( 'label' => '大人', 'price' => 1000 ) );
		$cases = array(
			array( 'test_condition_name' => '最少人数が定員を超えたら定員に丸める', 'input' => array( Menu::META_MAX_CAPACITY => 3, Menu::META_MIN_CAPACITY => 8, Menu::META_ALLOW_MULTIPLE_GUESTS => true, Menu::META_PRICE_TIERS => $tiers ), 'min' => '3', 'tiers' => $tiers ),
			array( 'test_condition_name' => '最少人数が定員以内なら保持する', 'input' => array( Menu::META_MAX_CAPACITY => 5, Menu::META_MIN_CAPACITY => 2, Menu::META_ALLOW_MULTIPLE_GUESTS => true, Menu::META_PRICE_TIERS => $tiers ), 'min' => '2', 'tiers' => $tiers ),
			array( 'test_condition_name' => '複数人予約オフなら料金区分と貸切を消す', 'input' => array( Menu::META_MAX_CAPACITY => 4, Menu::META_MIN_CAPACITY => 0, Menu::META_ALLOW_MULTIPLE_GUESTS => false ), 'min' => '', 'tiers' => '' ),
		);
		$pro = Service_Menu_Validator::context()['pro'];
		foreach ( $cases as $case ) {
			$states = array();
			foreach ( array( 'admin', 'rest' ) as $route ) {
				$saved = array( Menu::META_PRICE_TIERS => $tiers, Menu::META_EXCLUSIVE_WHEN_BOOKED => true, Menu::META_EXCLUSIVE_USER_SELECTABLE => true, Menu::META_EXCLUSIVE_FEE_PER_PERSON => 500, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS => 2 );
				// 認可済みの REST メタだけを送る（無料版の制限メタを新規公開しない）。
				$input = $case['input'] + array( Menu::META_EXCLUSIVE_WHEN_BOOKED => false, Menu::META_EXCLUSIVE_USER_SELECTABLE => false, Menu::META_EXCLUSIVE_FEE_PER_PERSON => 0, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS => 0 );
				if ( ! $pro && 'rest' === $route ) {
					$input = array( Menu::META_MAX_CAPACITY => 3 );
				}
				$id = $this->save( $route, $saved, $input );
				$states[ $route ] = array();
				foreach ( array( Menu::META_MAX_CAPACITY, Menu::META_MIN_CAPACITY, Menu::META_ALLOW_MULTIPLE_GUESTS, Menu::META_PRICE_TIERS, Menu::META_EXCLUSIVE_USER_SELECTABLE, Menu::META_EXCLUSIVE_FEE_PER_PERSON, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS ) as $key ) {
					$states[ $route ][ $key ] = Service_Menu_Validator::snapshot( $id )[ $key ] ?? null;
				}
				$this->assertSame( $pro ? $case['min'] : '', ( Service_Menu_Validator::snapshot( $id )[ Menu::META_MIN_CAPACITY ] ?? '' ), $case['test_condition_name'] . $route );
				$this->assertSame( $pro ? $case['tiers'] : '', ( Service_Menu_Validator::snapshot( $id )[ Menu::META_PRICE_TIERS ] ?? '' ), $case['test_condition_name'] . $route );
				if ( ! $pro || '' === $case['tiers'] ) {
					foreach ( array( Menu::META_PRICE_TIERS, Menu::META_EXCLUSIVE_WHEN_BOOKED, Menu::META_EXCLUSIVE_USER_SELECTABLE, Menu::META_EXCLUSIVE_FEE_PER_PERSON, Menu::META_EXCLUSIVE_FEE_EXEMPT_GUESTS ) as $key ) {
						$this->assertFalse( metadata_exists( 'post', $id, $key ), $case['test_condition_name'] . $route . $key );
					}
				}
			}
			$this->assertSame( $states['admin'], $states['rest'], $case['test_condition_name'] );
		}
	}

	/**
	 * @title 定員機能オフの部分更新
	 * @check Pro 版で定員機能がオフのときは、非表示の定員を送信されても既存値を保持し、新規値を保存しない。無料版は管理画面・REST では削除し、クイック編集では触れない。
	 */
	public function test_save_capacity_disabled_contract(): void {
		$this->configure( 'custom', false );
		$pro = Service_Menu_Validator::context()['pro'];
		foreach ( array( array(), array( Menu::META_MAX_CAPACITY => 7 ) ) as $saved ) {
			foreach ( array( 'admin', 'rest', 'quick' ) as $route ) {
				// クイック編集は定員の入力欄を持たず、省略として扱う。
				$id = $this->save( $route, $saved, 'quick' === $route ? array() : array( Menu::META_MAX_CAPACITY => 99 ) );
				// クイック編集は定員に触れないため、無料版でも保存済みの値を保持する。管理画面と REST は無料版では定員を削除する。
				$expected = $saved && ( $pro || 'quick' === $route ) ? '7' : '';
				$this->assertSame( $expected, ( Service_Menu_Validator::snapshot( $id )[ Menu::META_MAX_CAPACITY ] ?? '' ), $route );
			}
		}
	}

	/**
	 * @title 提供期間と最終チェックインの矛盾
	 * @check 管理画面と REST で該当項目だけを前回値へ戻し、管理画面の通知を保持する。
	 */
	public function test_save_invalid_contract(): void {
		$this->configure( 'lodging', true );
		$cases = array(
			array( 'test_condition_name' => '提供期間の逆転', 'saved' => array( Service_Period::META_START => '2028-01-01', Service_Period::META_END => '2028-01-31', Service_Period::META_MODE => 'range' ), 'input' => array( Service_Period::META_START => '2028-02-02', Service_Period::META_END => '2028-02-01' ), 'notice' => \VKBookingManager\Common\Nomination_Min_Guests_Message::join_sentences( __( 'The start of the service period was later than its end, so the service period was saved with its previous values.', 'vk-booking-manager' ), __( 'Check the dates and save again.', 'vk-booking-manager' ) ) ),
			array( 'test_condition_name' => '最終チェックインの逆転', 'saved' => array( Menu::META_LATEST_CHECK_IN_TIME => '18:00' ), 'input' => array( Menu::META_BOOKING_UNIT => 'night', Menu::META_CHECK_IN_TIME => '15:00', Menu::META_LATEST_CHECK_IN_TIME => '14:00' ), 'notice' => __( 'The latest check-in time was not saved because it was earlier than the check-in time.', 'vk-booking-manager' ) ),
		);
		foreach ( $cases as $case ) {
			if ( isset( $case['input'][ Menu::META_BOOKING_UNIT ] ) && ! Service_Menu_Validator::context()['lodging'] ) {
				continue;
			}
			$result = Service_Menu_Validator::validate( $case['saved'], $case['input'], Service_Menu_Validator::context() );
			$this->assertNotEmpty( $result['errors'], $case['test_condition_name'] );
			$this->assertSame( array( $case['notice'] ), $result['notices'], $case['test_condition_name'] );
			foreach ( array( 'admin', 'rest' ) as $route ) {
				delete_transient( 'vkbm_reservation_day_notice_' . get_current_user_id() );
				$id = $this->save( $route, $case['saved'], $case['input'] );
				foreach ( $case['saved'] as $key => $value ) {
					$this->assertSame( $value, get_post_meta( $id, $key, true ), $case['test_condition_name'] . $route );
				}
				if ( 'admin' === $route ) {
					$this->assertSame( $case['notice'], get_transient( 'vkbm_reservation_day_notice_' . get_current_user_id() ) );
				}
			}
		}
	}

	/**
	 * @title 部分入力と配列の置換・解除
	 * @check 省略した料金区分は保持し、配列は置換し、空配列はメタを削除する。
	 */
	public function test_validate_partial_input(): void {
		$first = array( 'label' => '大人', 'price' => 1000 );
		$second = array( 'label' => '子供', 'price' => 500 );
		$saved = array( Menu::META_MAX_CAPACITY => 5, Menu::META_ALLOW_MULTIPLE_GUESTS => true, Menu::META_PRICE_TIERS => array( $first, $second ) );
		$cases = array(
			array( 'test_condition_name' => '省略なら既存の配列を保持', 'input' => array(), 'expected' => array( $first, $second ) ),
			array( 'test_condition_name' => '配列なら全体を置換', 'input' => array( Menu::META_PRICE_TIERS => array( $second ) ), 'expected' => array( $second ) ),
			array( 'test_condition_name' => '空配列ならメタを削除', 'input' => array( Menu::META_PRICE_TIERS => array() ), 'expected' => null ),
		);
		foreach ( $cases as $case ) {
			$result = Service_Menu_Validator::validate( $saved, $case['input'], array( 'pro' => true, 'capacity' => true, 'lodging' => false, 'per_booking' => false ) );
			$final = array_replace( $saved, $result['values'] );
			foreach ( $result['delete_meta'] as $key ) {
				unset( $final[ $key ] );
			}
			$this->assertSame( $case['expected'], $final[ Menu::META_PRICE_TIERS ] ?? null, $case['test_condition_name'] );
		}
	}

	/**
	 * @title 部分保存で予約可能日と未編集項目を保持
	 * @check 過去日だけの日付指定をクイック編集しても種別と行を保持し、種別だけの検証入力も未送信行を保持する。
	 */
	public function test_save_partial_reservation_day(): void {
		$this->configure( 'custom', true );
		$dates    = array(
			array(
				'type' => 'single',
				'date' => '2000-01-01',
			),
		);
		$weekdays = array(
			array(
				'frequency' => 'weekly',
				'weekday'   => 'mon',
			),
		);
		$cases    = array(
			array(
				'test_condition_name' => 'クイック編集で日付指定を保持',
				'route'               => 'quick',
				'saved_type'          => 'custom_date',
				'type'                => 'custom_date',
				'expected'            => 'custom_date',
			),
			array(
				'test_condition_name' => 'クイック編集で曜日指定へ変更',
				'route'               => 'quick',
				'saved_type'          => 'custom_date',
				'type'                => 'custom_weekday',
				'expected'            => 'custom_weekday',
			),
			array(
				'test_condition_name' => 'クイック編集で指定を解除',
				'route'               => 'quick',
				'saved_type'          => 'custom_date',
				'type'                => '',
				'expected'            => '',
			),
			array(
				'test_condition_name' => '共通検証で日付指定だけを送信',
				'route'               => 'validator',
				'saved_type'          => 'custom_date',
				'type'                => 'custom_date',
				'expected'            => 'custom_date',
			),
			array(
				'test_condition_name' => '共通検証で曜日指定へ変更',
				'route'               => 'validator',
				'saved_type'          => 'custom_date',
				'type'                => 'custom_weekday',
				'expected'            => 'custom_weekday',
			),
		);
		foreach ( $cases as $case ) {
			// 整形対象になりうる未編集項目も保存し、クイック編集からの波及を検出する。
			$saved = array(
				Menu::META_RESERVATION_DAY_TYPE       => $case['saved_type'],
				Reservation_Day::META_CUSTOM_DATES    => $dates,
				Reservation_Day::META_CUSTOM_WEEKDAYS => $weekdays,
				Menu::META_MAX_CAPACITY               => '3',
				Menu::META_MIN_CAPACITY               => '8',
				Menu::META_PRICE_TIERS                => array(
					array(
						'label' => '大人',
						'price' => 1000,
					),
				),
				Service_Period::META_MODE             => 'single',
				Service_Period::META_START            => '2028-01-01',
				Service_Period::META_END              => '2028-01-31',
			);
			$id    = $this->save( $case['route'], $saved, array( Menu::META_RESERVATION_DAY_TYPE => $case['type'] ) );
			$this->assertSame( $case['expected'], get_post_meta( $id, Menu::META_RESERVATION_DAY_TYPE, true ), $case['test_condition_name'] );
			$this->assertSame( $dates, get_post_meta( $id, Reservation_Day::META_CUSTOM_DATES, true ), $case['test_condition_name'] );
			$this->assertSame( $weekdays, get_post_meta( $id, Reservation_Day::META_CUSTOM_WEEKDAYS, true ), $case['test_condition_name'] );
			if ( 'quick' === $case['route'] ) {
				foreach ( $saved as $key => $value ) {
					if ( Menu::META_RESERVATION_DAY_TYPE !== $key ) {
						$this->assertSame( $value, get_post_meta( $id, $key, true ), $case['test_condition_name'] . $key );
					}
				}
			}
		}
	}

	/**
	 * @title 予約可能日の不正な型
	 * @check 文字列以外の種別でも例外を起こさず指定なしへ整える。
	 */
	public function test_validate_reservation_day_type(): void {
		foreach ( array( array(), 1, true, null ) as $type ) {
			$result = Service_Menu_Validator::validate(
				array(),
				array( Menu::META_RESERVATION_DAY_TYPE => $type ),
				array(
					'pro'         => true,
					'capacity'    => false,
					'lodging'     => false,
					'per_booking' => false,
				)
			);
			$this->assertContains( Menu::META_RESERVATION_DAY_TYPE, $result['delete_meta'] );
			$this->assertArrayNotHasKey( Menu::META_RESERVATION_DAY_TYPE, $result['values'] );
		}
	}

	/**
	 * @title 予約可能日の既存通知
	 * @check 空の指定と部分破棄の通知文を保持し、前回の通知を置き換える。
	 */
	public function test_save_reservation_day_notices(): void {
		$this->configure( 'custom', true );
		$valid = array( 'frequency' => 'weekly', 'weekday' => 'mon' );
		$invalid = array( 'frequency' => 'invalid', 'weekday' => 'mon' );
		$cases = array(
			array( 'test_condition_name' => '空の曜日指定は解除', 'type' => 'custom_weekday', 'rows' => array(), 'notice' => __( 'No valid day-of-week rows were found, so the reservation date was reset to "Not specified".', 'vk-booking-manager' ), 'expected' => '' ),
			array( 'test_condition_name' => '不正な曜日指定は解除', 'type' => 'custom_weekday', 'rows' => array( $invalid ), 'notice' => __( 'No valid day-of-week rows were found, so the reservation date was reset to "Not specified".', 'vk-booking-manager' ), 'expected' => '' ),
			array( 'test_condition_name' => '一部不正なら有効な曜日だけ保存', 'type' => 'custom_weekday', 'rows' => array( $valid, $invalid ), 'notice' => __( 'Some invalid day-of-week rows were not saved.', 'vk-booking-manager' ), 'expected' => 'custom_weekday' ),
		);
		foreach ( $cases as $case ) {
			$key = 'vkbm_reservation_day_notice_' . get_current_user_id();
			set_transient( $key, '前回の通知', MINUTE_IN_SECONDS );
			$id = $this->save( 'admin', array(), array( Menu::META_RESERVATION_DAY_TYPE => $case['type'], \VKBookingManager\Common\Reservation_Day::META_CUSTOM_WEEKDAYS => $case['rows'] ) );
			$this->assertSame( $case['notice'], get_transient( $key ), $case['test_condition_name'] );
			$this->assertSame( $case['expected'], get_post_meta( $id, Menu::META_RESERVATION_DAY_TYPE, true ), $case['test_condition_name'] );
		}
	}

	/**
	 * @title 予約単位を切り替えたときの宿泊料金設定
	 * @check 宿泊用の追加料金は時間枠へ切り替えても入力を保持し、管理画面と REST が一致する。
	 */
	public function test_save_night_settings_contract(): void {
		$this->configure( 'lodging', true );
		if ( ! Service_Menu_Validator::context()['lodging'] ) {
			$this->markTestSkipped( '宿泊の追加料金は Pro 版限定のため無料版ではスキップする。' );
		}
		$tiers = array( array( 'label' => '大人', 'price' => 1000 ) );
		$cases = array(
			array( 'test_condition_name' => '泊で追加料金を使う', 'unit' => 'night', 'enabled' => '1', 'expected' => $tiers ),
			array( 'test_condition_name' => '時間枠へ戻しても宿泊用の入力は保持', 'unit' => 'slot', 'enabled' => '1', 'expected' => $tiers ),
			array( 'test_condition_name' => '泊で追加料金を使わないなら区分は削除', 'unit' => 'night', 'enabled' => '', 'expected' => null ),
		);
		foreach ( $cases as $case ) {
			foreach ( array( 'admin', 'rest' ) as $route ) {
				$input = array( Menu::META_MAX_CAPACITY => 5, Menu::META_ALLOW_MULTIPLE_GUESTS => false, Menu::META_BOOKING_UNIT => $case['unit'], Menu::META_NIGHT_PRICE_UNIT => 'per_room', Menu::META_NIGHT_EXTRA_GUEST_ENABLED => $case['enabled'], Menu::META_NIGHT_INCLUDED_GUESTS => 2, Menu::META_PRICE_TIERS => $tiers );
				$id = $this->save( $route, array(), $input );
				$this->assertSame( $case['expected'], Service_Menu_Validator::snapshot( $id )[ Menu::META_PRICE_TIERS ] ?? null, $case['test_condition_name'] . $route );
				$this->assertSame( '2', get_post_meta( $id, Menu::META_NIGHT_INCLUDED_GUESTS, true ), $case['test_condition_name'] . $route );
			}
		}
	}

	/**
	 * @title 省略された定員の既定値
	 * @check 未設定の省略項目は新設せず、保存済み値は保持し、明示入力だけを整える。
	 */
	public function test_validate_omitted_default(): void {
		$cases = array(
			array( 'test_condition_name' => '未設定の省略項目はメタを新設しない', 'saved' => array(), 'input' => array(), 'expected' => null ),
			array( 'test_condition_name' => '保存済みの定員は入力を省略しても保持', 'saved' => array( Menu::META_MAX_CAPACITY => 4 ), 'input' => array(), 'expected' => 4 ),
			array( 'test_condition_name' => '明示した 0 は既定の 1 に丸める', 'saved' => array(), 'input' => array( Menu::META_MAX_CAPACITY => 0 ), 'expected' => 1 ),
		);
		foreach ( $cases as $case ) {
			$result = Service_Menu_Validator::validate( $case['saved'], $case['input'], array( 'pro' => true, 'capacity' => true, 'lodging' => false, 'per_booking' => false ) );
			$final = array_replace( $case['saved'], $result['values'] );
			$this->assertSame( $case['expected'], $final[ Menu::META_MAX_CAPACITY ] ?? null, $case['test_condition_name'] );
		}
	}

	/**
	 * @title 単日モードの部分更新
	 * @check 明示した開催日で両端を揃え、省略した日付が矛盾する変更は前回値へ戻す。
	 */
	public function test_validate_single_mode_switch(): void {
		$saved = array( Service_Period::META_START => '2028-01-01', Service_Period::META_END => '2028-01-10' );
		$cases = array(
			array( 'test_condition_name' => '開催日を明示して単日へ切り替える', 'input' => array( Service_Period::META_MODE => 'single', Service_Period::META_START => '2028-01-02' ), 'mode' => 'single', 'end' => '2028-01-02', 'error' => false ),
			array( 'test_condition_name' => '別の開催日も両端を一致させる', 'input' => array( Service_Period::META_MODE => 'single', Service_Period::META_START => '2028-02-03' ), 'mode' => 'single', 'end' => '2028-02-03', 'error' => false ),
			array( 'test_condition_name' => 'モードだけの変更で日付が不一致なら期間へ戻す', 'input' => array( Service_Period::META_MODE => 'single' ), 'mode' => 'range', 'end' => '2028-01-10', 'error' => true ),
			array( 'test_condition_name' => '無効な開催日なら期間へ戻す', 'input' => array( Service_Period::META_MODE => 'single', Service_Period::META_START => '' ), 'mode' => 'range', 'end' => '2028-01-10', 'error' => true ),
		);
		foreach ( $cases as $case ) {
			$result = Service_Menu_Validator::validate( $saved, $case['input'], array( 'pro' => true, 'capacity' => true, 'lodging' => false, 'per_booking' => false ) );
			$final = array_replace( $saved, $result['values'] );
			foreach ( $result['delete_meta'] as $key ) {
				unset( $final[ $key ] );
			}
			$this->assertSame( $case['mode'], $final[ Service_Period::META_MODE ] ?? 'range', $case['test_condition_name'] );
			$this->assertSame( $case['end'], $final[ Service_Period::META_END ], $case['test_condition_name'] );
			$this->assertSame( $case['error'], ! empty( $result['errors'] ), $case['test_condition_name'] );
		}
	}

	/**
	 * @title 保存前の検証結果
	 * @check 版の条件、変更前後の調整、エラー、配列置換、明示解除を副作用なしで返す。
	 */
	public function test_validate(): void {
		$cases = array(
			array( 'test_condition_name' => 'Proで最少人数を丸める', 'pro' => true, 'capacity' => true, 'expected' => 3 ),
			array( 'test_condition_name' => 'Proで機能オフなら前回値を保持する', 'pro' => true, 'capacity' => false, 'expected' => '2' ),
			array( 'test_condition_name' => '無料版では定員関連を削除する', 'pro' => false, 'capacity' => true, 'expected' => null ),
		);
		foreach ( $cases as $case ) {
			$saved = array( Menu::META_MAX_CAPACITY => '5', Menu::META_MIN_CAPACITY => '2' );
			$result = Service_Menu_Validator::validate( $saved, array( Menu::META_MAX_CAPACITY => 3, Menu::META_MIN_CAPACITY => 9 ), array( 'pro' => $case['pro'], 'capacity' => $case['capacity'], 'lodging' => false, 'per_booking' => false ) );
			$final = array_replace( $saved, $result['values'] );
			foreach ( $result['delete_meta'] as $key ) {
				unset( $final[ $key ] );
			}
			$this->assertSame( $case['expected'], $final[ Menu::META_MIN_CAPACITY ] ?? null, $case['test_condition_name'] );
			$this->assertNotEmpty( $result['adjustments'], $case['test_condition_name'] );
			$this->assertSame( array(), $result['errors'] );
			if ( $case['pro'] && $case['capacity'] ) {
				$this->assertContains( array( 'field' => Menu::META_MIN_CAPACITY, 'from' => 9, 'to' => 3 ), $result['adjustments'] );
			}
		}
	}

	/** 厳密検証では版・機能の違いを拒否し、画面向けの丸め方は変えない。 */
	public function test_validate_strict_context(): void {
		$context = array( 'pro' => true, 'capacity' => true, 'nomination' => true, 'lodging' => false, 'per_booking' => true );
		$cases = array(
			array( array( 'pro' => false ), array( Menu::META_MAX_CAPACITY => 4 ), array( Menu::META_MAX_CAPACITY ) ),
			array( array( 'capacity' => false ), array( Menu::META_PRICE_TIERS => array( array( 'label' => '大人', 'price' => 100 ) ) ), array( Menu::META_PRICE_TIERS ) ),
			array( array(), array( Menu::META_MAX_CAPACITY => 4, Menu::META_MIN_CAPACITY => 8 ), array( Menu::META_MIN_CAPACITY, Menu::META_MAX_CAPACITY ) ),
		);
		foreach ( $cases as $case ) {
			$result = Service_Menu_Validator::validate( array(), $case[1], array_replace( $context, $case[0], array( 'strict' => true ) ) );
			$this->assertNotEmpty( $result['errors'] );
			$this->assertSame( 'invalid_booking_fields', $result['errors'][0]['code'] ); // 文言は翻訳されるため、エラーの種類と項目で確かめる。
			$this->assertSame( $case[2], $result['errors'][0]['fields'] );
		}
		// 画面向けの呼び出しは、定員を超える最少人数を定員へ丸める。
		$result = Service_Menu_Validator::validate( array(), array( Menu::META_MAX_CAPACITY => 4, Menu::META_MIN_CAPACITY => 8 ), $context );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 4, $result['values'][ Menu::META_MIN_CAPACITY ] );
	}

	/** 厳密検証は宿泊の項目の利用条件と依存を拒否し、画面向けの呼び出しは従来どおり丸める。 */
	public function test_validate_strict_lodging_fields(): void {
		$context = array( 'pro' => true, 'capacity' => true, 'nomination' => false, 'lodging' => true, 'per_booking' => false );
		$room    = array( Menu::META_BOOKING_UNIT => 'night', Menu::META_NIGHT_PRICE_UNIT => 'per_room', Menu::META_MAX_CAPACITY => 4 );
		$cases   = array(
			array( 'lodging' => false ) + array( array(), array( Menu::META_CHECK_IN_TIME => '14:00' ), array( Menu::META_CHECK_IN_TIME ) ),
			array( 'lodging' => true ) + array( array( Menu::META_MAX_CAPACITY => 4 ), array( Menu::META_NIGHT_PRICE_SPECIAL => 100 ), array( Menu::META_NIGHT_PRICE_SPECIAL ) ),
			array( 'lodging' => true ) + array( array( Menu::META_BOOKING_UNIT => 'night' ), array( Menu::META_NIGHT_EXTRA_GUEST_ENABLED => true ), array( Menu::META_NIGHT_EXTRA_GUEST_ENABLED ) ),
			array( 'lodging' => true ) + array( $room, array( Menu::META_NIGHT_EXTRA_GUEST_ENABLED => true, Menu::META_NIGHT_INCLUDED_GUESTS => 5, Menu::META_PRICE_TIERS => array( array( 'label' => '大人', 'price' => 100 ) ) ), array( Menu::META_NIGHT_INCLUDED_GUESTS, Menu::META_MAX_CAPACITY ) ),
			array( 'lodging' => true ) + array( $room, array( Menu::META_CHECK_IN_TIME => '16:00', Menu::META_LATEST_CHECK_IN_TIME => '15:30' ), array( Menu::META_LATEST_CHECK_IN_TIME, Menu::META_CHECK_IN_TIME ) ),
		);
		foreach ( $cases as $case ) {
			$result = Service_Menu_Validator::validate( $case[0], $case[1], array_replace( $context, array( 'lodging' => $case['lodging'], 'strict' => true ) ) );
			$this->assertNotEmpty( $result['errors'] );
			$this->assertSame( $case[2], $result['errors'][0]['fields'] );
		}
		// 画面向けの呼び出しは、含まれる人数を定員へ丸め、最終チェックインの逆転は通知して保存しない。
		$result = Service_Menu_Validator::validate( $room, array( Menu::META_NIGHT_INCLUDED_GUESTS => 5 ), $context );
		$this->assertSame( 4, $result['values'][ Menu::META_NIGHT_INCLUDED_GUESTS ] );
		$result = Service_Menu_Validator::validate( $room, array( Menu::META_CHECK_IN_TIME => '16:00', Menu::META_LATEST_CHECK_IN_TIME => '15:30' ), $context );
		$this->assertArrayNotHasKey( Menu::META_LATEST_CHECK_IN_TIME, $result['values'] );
		$this->assertCount( 1, $result['notices'] );
	}

	/** 厳密検証は、保存済みの状態だけで出る矛盾・整形を、入力が触れていない限り返さない。 */
	public function test_validate_strict_excludes_saved_state_results(): void {
		$context = array( 'pro' => true, 'capacity' => true, 'nomination' => true, 'lodging' => false, 'per_booking' => true, 'strict' => true );
		$cases   = array(
			'過去日だけの日付指定' => array(
				array( Menu::META_RESERVATION_DAY_TYPE => 'custom_date', Reservation_Day::META_CUSTOM_DATES => array( array( 'type' => 'single', 'date' => '2000-01-01' ) ) ),
				array( Reservation_Day::META_CUSTOM_DATES => array( array( 'type' => 'single', 'date' => '2000-01-02' ) ) ),
			),
			'追加人数料金オンで料金区分なし' => array(
				array( Menu::META_PRICE_UNIT => 'per_booking', Menu::META_MAX_CAPACITY => 8, Menu::META_EXTRA_GUEST_ENABLED => true ),
				array( Menu::META_EXTRA_GUEST_ENABLED => true ),
			),
			'逆転した提供期間' => array(
				array( Service_Period::META_MODE => 'range', Service_Period::META_START => '2099-03-01', Service_Period::META_END => '2099-02-01' ),
				array( Service_Period::META_START => '2099-03-02' ),
			),
		);
		foreach ( $cases as $label => $case ) {
			// 関係のない項目だけの入力では、保存済みの矛盾を理由に断らない。
			$result = Service_Menu_Validator::validate( $case[0], array( '_vkbm_online_unavailable' => true ), $context );
			$this->assertSame( array(), $result['errors'], $label );
			$this->assertSame( array( '_vkbm_online_unavailable' ), array_keys( $result['values'] ), $label );
			$this->assertSame( array(), $result['delete_meta'], $label );
			// 矛盾している項目に触れる入力は、従来どおり断る。
			$this->assertNotEmpty( Service_Menu_Validator::validate( $case[0], $case[1], $context )['errors'], $label );
		}
		// 廃止メタは、関係のない入力で削除しない（画面の保存では従来どおり削除する）。
		$saved  = array( Menu::META_MAX_GUESTS_PER_BOOKING => 3 );
		$result = Service_Menu_Validator::validate( $saved, array( '_vkbm_online_unavailable' => true ), $context );
		$this->assertNotContains( Menu::META_MAX_GUESTS_PER_BOOKING, $result['delete_meta'] );
		$this->assertContains( Menu::META_MAX_GUESTS_PER_BOOKING, Service_Menu_Validator::validate( $saved, array(), array_replace( $context, array( 'strict' => false ) ) )['delete_meta'] );
	}

}
