<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Bookings\Booking_Draft_Controller;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use function add_filter;
use function add_option;
use function delete_option;
use function delete_transient;
use function get_option;
use function get_transient;
use function mb_strlen;
use function remove_all_filters;
use function remove_filter;
use function str_repeat;
use function update_option;
use function update_post_meta;
use function wp_json_encode;
use function wp_set_current_user;

if ( ! defined( 'VKBM_TESTS_OWNER_INDEX_PREFIX' ) ) {
	define( 'VKBM_TESTS_OWNER_INDEX_PREFIX', 'vkbm_draft_owner_idx_' );
}

if ( ! defined( 'VKBM_TESTS_OWNER_LOCK_PREFIX' ) ) {
	define( 'VKBM_TESTS_OWNER_LOCK_PREFIX', 'vkbm_draft_owner_lock_' );
}

if ( ! defined( 'VKBM_TESTS_OWNER_LOCK_TTL_SECONDS' ) ) {
	define( 'VKBM_TESTS_OWNER_LOCK_TTL_SECONDS', 2 );
}

/**
 * @group bookings
 */
class Booking_Draft_Controller_Test extends WP_UnitTestCase {
	private const TRANSIENT_PREFIX = 'vkbm_draft_';
	private const OWNER_COOKIE     = 'vkbm_draft_owner';

	/** @var array<int, string> */
	private array $tokens = [];

	/** @var array<int, string> */
	private array $owner_ids = [];

	/** @var array<string, mixed> */
	private array $cookie_backup = [];

	/**
	 * 通常の下書き保存で未回答のキーを作らず、明示的な空文字は保持する。
	 */
	public function test_save_draft_preserves_missing_custom_field_keys(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$settings = ( new Settings_Repository() )->get_settings();
		$settings['booking_custom_fields'] = array(
			array( 'id' => 'cf_age', 'label' => 'Age', 'type' => 'number', 'default_value' => '12' ),
		);
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$controller = new Booking_Draft_Controller();
		$payload    = $this->build_payload( $menu_id, '2024-02-01T10:00:00+09:00' );
		$token      = $this->save_draft( $controller, $payload );
		$this->assertSame( determine_locale(), get_transient( self::TRANSIENT_PREFIX . $token )['locale'] );
		$this->assertSame( array(), get_transient( self::TRANSIENT_PREFIX . $token )['custom_fields'] );

		// 利用者が既定値を消して保存した場合は、空文字のキーが残る。
		$payload['custom_fields'] = array( 'cf_age' => '' );
		$empty_token = $this->save_draft( $controller, $payload );
		$this->assertSame( array( 'cf_age' => '' ), get_transient( self::TRANSIENT_PREFIX . $empty_token )['custom_fields'] );
	}

	/** チケットの下書きは上限を免除し、会員の残数と人数を確かめる。 */
	public function test_ticket_draft_eligibility(): void {
		$this->disable_nomination();
		$menu = $this->create_menu();
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$type = self::factory()->post->create( array( 'post_type' => 'vkbm_ticket_type', 'post_status' => 'draft', 'post_title' => 'Course' ) );
		update_post_meta( $type, '_vkbm_ticket_type_rules', array( 'menu_ids' => array( $menu ), 'grant_mode' => 'monthly', 'uses' => 2, 'validity_value' => null, 'validity_unit' => null ) );
		wp_update_post( array( 'ID' => $type, 'post_status' => 'publish' ) );
		wp_set_current_user( $member );
		$controller = new Booking_Draft_Controller();
		$payload = $this->build_payload( $menu, '2027-06-01T10:00:00+09:00' );
		$this->assertSame( 'ticket_no_ticket', $this->save_draft_raw( $controller, $payload )->get_error_code() );
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'vkbm_ticket_grants', array( 'user_id' => $member, 'type_id' => $type, 'name' => 'Course', 'uses' => 2, 'grant_mode' => 'monthly', 'starts_on' => '2026-01-01', 'actor_id' => $member, 'created_at' => '2026-01-01 00:00:00' ) );
		$this->assertNotWPError( $this->save_draft_raw( $controller, $payload ) );
		$payload['guests'] = 2;
		$this->assertSame( 'ticket_guests', $this->save_draft_raw( $controller, $payload )->get_error_code() );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->cookie_backup = $_COOKIE;
	}

	protected function tearDown(): void {
		foreach ( $this->tokens as $token ) {
			delete_transient( self::TRANSIENT_PREFIX . $token );
		}
		foreach ( $this->owner_ids as $owner_id ) {
			delete_transient( VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( $owner_id ) );
			// owner lock も毎テストごとに掃除する（取り逃しがあると後続テストの取得失敗を引き起こすため）。
			// Clean up the owner lock option as well so that any leftover lock does not break subsequent tests.
			delete_option( VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ) );
		}
		$this->tokens    = [];
		$this->owner_ids = [];
		$_COOKIE         = $this->cookie_backup;
		wp_set_current_user( 0 );
		// テスト間でフィルタが残らないように掃除する。
		// Clean up filters so they do not leak across test methods.
		remove_all_filters( 'vkbm_draft_memo_max_length' );
		// 指名機能の静的キャッシュをクリアして他テストへの影響を防ぐ。
		Staff_Editor::clear_nomination_enabled_cache();
		Industry_Presets::clear_cache();
		parent::tearDown();
	}

	/**
	 * 指名機能を無効化する（複数人予約は指名OFF時のみ有効なため）。
	 */
	private function disable_nomination(): void {
		$repository                = new Settings_Repository();
		$settings                  = $repository->get_settings();
		$settings['staff_enabled'] = false;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * #643: 別の所有者（別の owner Cookie）が既存トークンで保存すると 403 になり、元の下書きは変わらない。
	 */
	public function test_save_draft_rejects_overwrite_by_other_cookie_owner(): void {
		$menu_id = $this->create_menu();
		wp_set_current_user( 0 );
		$_COOKIE[ self::OWNER_COOKIE ] = 'ownerkeyaaaa1111';

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-08-01T10:00:00+09:00' ) );
		$before     = get_transient( self::TRANSIENT_PREFIX . $token );
		$this->owner_ids[] = 'cookie:ownerkeyaaaa1111';
		$this->owner_ids[] = 'cookie:ownerkeybbbb2222';

		$_COOKIE[ self::OWNER_COOKIE ] = 'ownerkeybbbb2222';
		$result                        = $this->save_draft_raw(
			$controller,
			array_merge( $this->build_payload( $menu_id, '2024-08-02T10:00:00+09:00' ), array( 'token' => $token ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'forbidden_draft', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( $before, get_transient( self::TRANSIENT_PREFIX . $token ), '元の下書きは変更されないはず' );
		$this->assertFalse(
			get_transient( VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( 'cookie:ownerkeybbbb2222' ) ),
			'拒否された所有者の owner index には何も書かれないはず'
		);
	}

	/**
	 * #643: 別ユーザーが、ログインユーザーの下書きのトークンで保存すると 403 になり、元の下書きは変わらない。
	 */
	public function test_save_draft_rejects_overwrite_by_other_user(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$this->owner_ids[] = 'user:' . $owner_id;

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-08-03T10:00:00+09:00' ) );
		$before     = get_transient( self::TRANSIENT_PREFIX . $token );

		$other_id = $this->factory()->user->create();
		wp_set_current_user( $other_id );
		$this->owner_ids[] = 'user:' . $other_id;
		$result            = $this->save_draft_raw(
			$controller,
			array_merge( $this->build_payload( $menu_id, '2024-08-04T10:00:00+09:00' ), array( 'token' => $token ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'forbidden_draft', $result->get_error_code() );
		$this->assertSame( $before, get_transient( self::TRANSIENT_PREFIX . $token ), '元の下書きは変更されないはず' );
		$this->assertFalse(
			get_transient( VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( 'user:' . $other_id ) ),
			'拒否されたユーザーの owner index には何も書かれないはず'
		);
	}

	/**
	 * #643: 同じ所有者なら既存トークンを上書きできる。
	 */
	public function test_save_draft_allows_overwrite_by_same_owner(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$this->owner_ids[] = 'user:' . $owner_id;

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-08-05T10:00:00+09:00' ) );

		$result = $this->save_draft_raw(
			$controller,
			array_merge( $this->build_payload( $menu_id, '2024-08-06T10:00:00+09:00' ), array( 'token' => $token ) )
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( $token, $result->get_data()['token'] );
		$stored = get_transient( self::TRANSIENT_PREFIX . $token );
		$this->assertSame( '2024-08-06', $stored['date'], '同じ所有者の再保存は上書きされるはず' );
	}

	/**
	 * #643: 匿名で作った下書きを、同じ owner Cookie を持ったままログインしたユーザーが上書きできる。
	 */
	public function test_save_draft_allows_logged_in_user_to_overwrite_anonymous_draft_with_same_cookie(): void {
		$menu_id = $this->create_menu();
		wp_set_current_user( 0 );
		$_COOKIE[ self::OWNER_COOKIE ] = 'ownerkeycccc3333';
		$this->owner_ids[]             = 'cookie:ownerkeycccc3333';

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-08-07T10:00:00+09:00' ) );

		$login_user_id = $this->factory()->user->create();
		wp_set_current_user( $login_user_id );
		$this->owner_ids[] = 'user:' . $login_user_id;

		$result = $this->save_draft_raw(
			$controller,
			array_merge( $this->build_payload( $menu_id, '2024-08-08T10:00:00+09:00' ), array( 'token' => $token ) )
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$stored = get_transient( self::TRANSIENT_PREFIX . $token );
		$this->assertSame( '2024-08-08', $stored['date'] );
		$this->assertSame( $login_user_id, (int) $stored['owner_user_id'], '所有者はログインユーザーに切り替わるはず' );
	}

	/**
	 * #643: 存在しないトークンでも、新しいトークンで保存できる。
	 */
	public function test_save_draft_accepts_unknown_token(): void {
		$menu_id = $this->create_menu();
		wp_set_current_user( 0 );
		$_COOKIE[ self::OWNER_COOKIE ] = 'ownerkeydddd4444';
		$this->owner_ids[]             = 'cookie:ownerkeydddd4444';

		$controller     = new Booking_Draft_Controller();
		$unknown_token  = 'abcdefabcdefabcdefabcdefabcdefab';
		$this->tokens[] = $unknown_token;
		$result         = $this->save_draft_raw(
			$controller,
			array_merge( $this->build_payload( $menu_id, '2024-08-09T10:00:00+09:00' ), array( 'token' => $unknown_token ) )
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$next = $result->get_data()['token'];
		$this->tokens[] = $next;
		$this->assertNotSame( $unknown_token, $next );
		$this->assertSame( '2024-08-09', get_transient( self::TRANSIENT_PREFIX . $next )['date'] );
	}

	public function test_logged_in_owner_can_access_and_others_cannot(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft(
			$controller,
			$this->build_payload( $menu_id, '2024-02-01T10:00:00+09:00' )
		);

		$request  = $this->build_get_request( $token );
		$response = $controller->get_draft( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );

		$other_id = $this->factory()->user->create();
		wp_set_current_user( $other_id );
		$forbidden = $controller->get_draft( $request );
		$this->assertInstanceOf( WP_Error::class, $forbidden );
		$this->assertSame( 'forbidden_draft', $forbidden->get_error_code() );
	}

	/**
	 * owner 単位の保持上限を超えると、最古の draft を FIFO で静かに削除し
	 * 新規 draft はエラーなく作成できることを検証する。
	 *
	 * - 上限ちょうど（10件目）まではいずれも残っている
	 * - 上限超え（11件目）の作成時に最古 1 件が delete_transient で消える
	 * - 20件追加した場合は最新 10 件のみが残り、それ以前は全て消える
	 * - 他 owner の draft には影響しない
	 */
	public function test_enforce_draft_quota_per_owner(): void {
		$test_cases = [
			[
				'test_condition_name' => '同一 owner で 10 件作成（上限ちょうど）→ 全件保持',
				'conditions'          => [
					'create_count' => 10,
				],
				'expected'            => [
					'survive_indexes' => range( 0, 9 ),
					'evicted_indexes' => [],
				],
			],
			[
				'test_condition_name' => '同一 owner で 11 件作成（上限+1）→ 最古 1 件が evict され残り 10 件',
				'conditions'          => [
					'create_count' => 11,
				],
				'expected'            => [
					'survive_indexes' => range( 1, 10 ),
					'evicted_indexes' => [ 0 ],
				],
			],
			[
				'test_condition_name' => '同一 owner で 20 件作成（上限の 2 倍）→ 直近 10 件のみ残り、それ以前は全て evict',
				'conditions'          => [
					'create_count' => 20,
				],
				'expected'            => [
					'survive_indexes' => range( 10, 19 ),
					'evicted_indexes' => range( 0, 9 ),
				],
			],
		];

		foreach ( $test_cases as $case ) {
			$menu_id = $this->create_menu();

			// 他 owner の既存 draft が今回の owner の操作に巻き込まれていないことを確認する。
			// 上限超過処理（FIFO evict）の発火前に作成しておくことで、
			// 「既存の他 owner draft が evict されない」ことを確実に検証する。
			$other_user_id     = $this->factory()->user->create();
			$this->owner_ids[] = 'user:' . $other_user_id;
			wp_set_current_user( $other_user_id );
			$other_controller = new Booking_Draft_Controller();
			$other_token      = $this->save_draft(
				$other_controller,
				$this->build_payload( $menu_id, '2024-04-15T11:00:00+09:00' )
			);

			// 対象 owner に切り替え、上限を発火させる。
			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$controller = new Booking_Draft_Controller();
			$tokens     = [];

			// 同一 owner で連続して draft を作成。
			for ( $i = 0; $i < $case['conditions']['create_count']; $i++ ) {
				$tokens[] = $this->save_draft(
					$controller,
					$this->build_payload( $menu_id, sprintf( '2024-03-%02dT10:00:00+09:00', ( $i % 28 ) + 1 ) )
				);
			}

			// 存続が期待される draft は transient に残っている。
			foreach ( $case['expected']['survive_indexes'] as $index ) {
				$this->assertNotFalse(
					get_transient( self::TRANSIENT_PREFIX . $tokens[ $index ] ),
					$case['test_condition_name'] . ' / index=' . $index . ' は残っているはず'
				);
			}

			// 上限を超えて evict された draft の transient は false（不在）になる。
			foreach ( $case['expected']['evicted_indexes'] as $index ) {
				$this->assertFalse(
					get_transient( self::TRANSIENT_PREFIX . $tokens[ $index ] ),
					$case['test_condition_name'] . ' / index=' . $index . ' は evict されているはず'
				);
			}

			// 他 owner の既存 draft が evict 処理に巻き込まれず生存していることを最後に確認する。
			$this->assertNotFalse(
				get_transient( self::TRANSIENT_PREFIX . $other_token ),
				$case['test_condition_name'] . ' / 他 owner の既存 draft は残っているはず'
			);

			// テストケース毎にクリーンアップ（手動）。
			foreach ( $tokens as $token ) {
				delete_transient( self::TRANSIENT_PREFIX . $token );
			}
			delete_transient( self::TRANSIENT_PREFIX . $other_token );
			$this->tokens = []; // 重複削除を避ける
			wp_set_current_user( 0 );
		}
	}

	/**
	 * フィルタ `vkbm_draft_max_per_owner` で上限を上書きできることを検証する。
	 *
	 * - フィルタで上限 3 に設定した状態で 4 件作成 → 最古 1 件が evict
	 * - 異常値（0 以下）を返した場合は既定値（10）にフォールバック
	 */
	public function test_vkbm_draft_max_per_owner_filter(): void {
		$test_cases = [
			[
				'test_condition_name' => 'フィルタで上限 3 に設定 → 4 件作成で最古 1 件が evict',
				'conditions'          => [
					'filter_value' => 3,
					'create_count' => 4,
				],
				'expected'            => [
					'survive_indexes' => [ 1, 2, 3 ],
					'evicted_indexes' => [ 0 ],
				],
			],
			[
				'test_condition_name' => 'フィルタで 0 を返す → 既定値 10 にフォールバック',
				'conditions'          => [
					'filter_value' => 0,
					'create_count' => 10,
				],
				'expected'            => [
					'survive_indexes' => range( 0, 9 ),
					'evicted_indexes' => [],
				],
			],
		];

		foreach ( $test_cases as $case ) {
			$filter_value = $case['conditions']['filter_value'];
			$filter_cb    = static function () use ( $filter_value ) {
				return $filter_value;
			};
			add_filter( 'vkbm_draft_max_per_owner', $filter_cb );

			// アサーション失敗時もフィルタを確実に解除して後続テストを汚染しないよう
			// add_filter 以降を try/finally でラップする。
			// Wrap assertions in try/finally so the filter is always removed even on failure.
			try {
				$menu_id  = $this->create_menu();
				$owner_id = $this->factory()->user->create();
				wp_set_current_user( $owner_id );
				$this->owner_ids[] = 'user:' . $owner_id;

				$controller = new Booking_Draft_Controller();
				$tokens     = [];

				for ( $i = 0; $i < $case['conditions']['create_count']; $i++ ) {
					$tokens[] = $this->save_draft(
						$controller,
						$this->build_payload( $menu_id, sprintf( '2024-05-%02dT10:00:00+09:00', ( $i % 28 ) + 1 ) )
					);
				}

				foreach ( $case['expected']['survive_indexes'] as $index ) {
					$this->assertNotFalse(
						get_transient( self::TRANSIENT_PREFIX . $tokens[ $index ] ),
						$case['test_condition_name'] . ' / index=' . $index . ' は残っているはず'
					);
				}

				foreach ( $case['expected']['evicted_indexes'] as $index ) {
					$this->assertFalse(
						get_transient( self::TRANSIENT_PREFIX . $tokens[ $index ] ),
						$case['test_condition_name'] . ' / index=' . $index . ' は evict されているはず'
					);
				}

				foreach ( $tokens as $token ) {
					delete_transient( self::TRANSIENT_PREFIX . $token );
				}
				$this->tokens = [];
				wp_set_current_user( 0 );
			} finally {
				remove_filter( 'vkbm_draft_max_per_owner', $filter_cb );
			}
		}
	}

	/**
	 * 同一 token を別 owner で再保存した時、旧 owner index にエントリが残らないことを検証する。
	 *
	 * 匿名（cookie owner）で draft を作成 → 同じ token のままログインユーザーで再保存すると
	 * payload 上の owner は user_id に切り替わる。
	 * このとき旧 owner index（cookie owner 側）に古いエントリが残り続けると、
	 * 後で旧 owner 側の evict が走った時に現行 draft の transient が誤って削除される。
	 * save_draft 内で旧 owner index から該当 token を除去する処理が機能していることを確認する。
	 */
	public function test_save_draft_migrates_owner_index_on_owner_change(): void {
		$menu_id = $this->create_menu();

		// まず未ログイン（cookie owner）で draft を作成する。
		wp_set_current_user( 0 );
		unset( $_COOKIE[ self::OWNER_COOKIE ] );

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft(
			$controller,
			$this->build_payload( $menu_id, '2024-07-01T10:00:00+09:00' )
		);

		// 払い出された owner_cookie の値を payload から取得して旧 owner_id を特定する。
		$initial_payload = get_transient( self::TRANSIENT_PREFIX . $token );
		$this->assertIsArray( $initial_payload, '匿名作成直後の payload は配列で取得できるはず' );
		$cookie_owner_key = (string) ( $initial_payload['owner_key'] ?? '' );
		$this->assertNotSame( '', $cookie_owner_key, '匿名作成時は owner_key が払い出されるはず' );

		$cookie_owner_id   = 'cookie:' . $cookie_owner_key;
		$cookie_index_key  = VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( $cookie_owner_id );
		$this->owner_ids[] = $cookie_owner_id;

		// ブラウザは払い出された所有者 Cookie を保持したままログインする（#643: 既存トークンの上書きは所有者の照合を通る）。
		$_COOKIE[ self::OWNER_COOKIE ] = $cookie_owner_key;

		// 匿名作成直後は cookie owner の index にエントリが 1 件入っている。
		$cookie_index_before = get_transient( $cookie_index_key );
		$this->assertIsArray( $cookie_index_before, '匿名作成後、cookie owner の index は配列で取得できるはず' );
		$cookie_tokens_before = array_map(
			static function ( array $entry ): string {
				return (string) ( $entry['token'] ?? '' );
			},
			$cookie_index_before
		);
		$this->assertContains( $token, $cookie_tokens_before, '匿名作成後、cookie owner の index に該当 token が含まれるはず' );

		// 続いて同じ token のままログインユーザーとして再保存する（owner_user_id 側に切り替わる）。
		$login_user_id = $this->factory()->user->create();
		wp_set_current_user( $login_user_id );
		$this->owner_ids[] = 'user:' . $login_user_id;

		$resaved_token = $this->save_draft(
			$controller,
			array_merge(
				$this->build_payload( $menu_id, '2024-07-02T10:00:00+09:00' ),
				array( 'token' => $token )
			)
		);
		$this->assertSame( $token, $resaved_token, '同一 token を渡した場合は同じ token で再保存されるはず' );

		// 旧 owner（cookie 側）の index から該当 token が除去されている。
		// 元々 1 件だけだったので、index ごと削除（false 返却）でも、空配列でもなく
		// 「該当 token を含まない」状態であれば OK とする。
		$cookie_index_after = get_transient( $cookie_index_key );
		if ( is_array( $cookie_index_after ) ) {
			$cookie_tokens_after = array_map(
				static function ( array $entry ): string {
					return (string) ( $entry['token'] ?? '' );
				},
				$cookie_index_after
			);
			$this->assertNotContains( $token, $cookie_tokens_after, '旧 owner（cookie）の index に該当 token が残っていないはず' );
		} else {
			$this->assertFalse( $cookie_index_after, '旧 owner の index は空になり transient ごと削除されているはず' );
		}

		// 新しい owner（user）の index には該当 token が登録されている。
		$user_owner_id     = 'user:' . $login_user_id;
		$user_index_key    = VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( $user_owner_id );
		$user_index_after  = get_transient( $user_index_key );
		$this->assertIsArray( $user_index_after, '再保存後、新 owner（user）の index は配列で取得できるはず' );
		$user_tokens_after = array_map(
			static function ( array $entry ): string {
				return (string) ( $entry['token'] ?? '' );
			},
			$user_index_after
		);
		$this->assertContains( $token, $user_tokens_after, '再保存後、新 owner（user）の index に該当 token が含まれるはず' );

		// draft 本体も新 owner で生きている。
		$this->assertNotFalse(
			get_transient( self::TRANSIENT_PREFIX . $token ),
			'再保存後も draft transient 自体は残っているはず'
		);
	}

	/**
	 * delete_draft 実行後に owner index が縮むことを検証する。
	 *
	 * - 3 件作成し、index は 3 件保持
	 * - 真ん中の 1 件を delete_draft → index は 2 件に縮み、残った 2 token のみを含む
	 * - 全件 delete → owner index transient 自体が削除される（get_transient が false）
	 */
	public function test_delete_draft_pops_owner_index(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$this->owner_ids[] = 'user:' . $owner_id;

		$controller = new Booking_Draft_Controller();

		// 3 件作成して owner index に蓄積させる。
		$token_a = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-06-01T10:00:00+09:00' ) );
		$token_b = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-06-02T10:00:00+09:00' ) );
		$token_c = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-06-03T10:00:00+09:00' ) );

		$index_key = VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( 'user:' . $owner_id );

		// 3 件登録直後は index に 3 エントリ。
		$index = get_transient( $index_key );
		$this->assertIsArray( $index, '3 件作成後の owner index は配列で取得できるはず' );
		$this->assertCount( 3, $index, '3 件作成後の owner index は 3 エントリ' );

		// 真ん中の token_b を削除する。
		$delete_request = new WP_REST_Request( 'DELETE', '/vkbm/v1/drafts/' . $token_b );
		$delete_request->set_url_params( [ 'token' => $token_b ] );
		$response = $controller->delete_draft( $delete_request );
		$this->assertInstanceOf( WP_REST_Response::class, $response, 'delete_draft は WP_REST_Response を返すはず' );

		// owner index は 2 エントリに縮み、token_b は含まれない。
		$index = get_transient( $index_key );
		$this->assertIsArray( $index, 'delete_draft 後も owner index は配列' );
		$this->assertCount( 2, $index, 'delete_draft 後の owner index は 2 エントリ' );
		$remaining_tokens = array_map(
			static function ( array $entry ): string {
				return (string) ( $entry['token'] ?? '' );
			},
			$index
		);
		$this->assertContains( $token_a, $remaining_tokens, 'token_a は index に残るはず' );
		$this->assertContains( $token_c, $remaining_tokens, 'token_c は index に残るはず' );
		$this->assertNotContains( $token_b, $remaining_tokens, 'token_b は index から除去されるはず' );

		// 残り 2 件も削除すると owner index transient ごと消える（空配列保持を避けるため）。
		foreach ( [ $token_a, $token_c ] as $token ) {
			$delete_request = new WP_REST_Request( 'DELETE', '/vkbm/v1/drafts/' . $token );
			$delete_request->set_url_params( [ 'token' => $token ] );
			$controller->delete_draft( $delete_request );
		}
		$this->assertFalse( get_transient( $index_key ), '全件削除後は owner index transient ごと消えるはず' );
	}

	public function test_anonymous_owner_cookie_required(): void {
		$menu_id = $this->create_menu();
		wp_set_current_user( 0 );
		unset( $_COOKIE[ self::OWNER_COOKIE ] );

		$controller = new Booking_Draft_Controller();
		$token      = $this->save_draft(
			$controller,
			$this->build_payload( $menu_id, '2024-02-02T10:00:00+09:00' )
		);

		$request  = $this->build_get_request( $token );
		$forbidden = $controller->get_draft( $request );
		$this->assertInstanceOf( WP_Error::class, $forbidden );
		$this->assertSame( 'forbidden_draft', $forbidden->get_error_code() );

		$payload = get_transient( self::TRANSIENT_PREFIX . $token );
		$owner_key = is_array( $payload ) ? (string) ( $payload['owner_key'] ?? '' ) : '';
		$this->assertNotSame( '', $owner_key );

		$_COOKIE[ self::OWNER_COOKIE ] = $owner_key;
		$response = $controller->get_draft( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );

		$_COOKIE[ self::OWNER_COOKIE ] = 'invalid';
		$forbidden_again = $controller->get_draft( $request );
		$this->assertInstanceOf( WP_Error::class, $forbidden_again );
		$this->assertSame( 'forbidden_draft', $forbidden_again->get_error_code() );
	}

	/**
	 * resolve_memo_max_length() がフィルタ反映後の値を正しく返すことを検証する。
	 *
	 * フロント側（予約ブロックの textarea maxlength）から参照する public API
	 * として挙動が固定であることを担保する。
	 */
	public function test_resolve_memo_max_length(): void {
		// 条件 → 期待値の配列。フィルタ未設定／正常上書き／0 以下／巨大値クランプ／負値。
		$test_cases = [
			[
				'test_condition_name' => 'フィルタ未適用なら既定値 1000 を返す（正常系）',
				'filter_value'        => null,
				'expected'            => 1000,
			],
			[
				'test_condition_name' => 'フィルタで 500 を返したら 500 を返す（正常系：上書き）',
				'filter_value'        => 500,
				'expected'            => 500,
			],
			[
				'test_condition_name' => 'フィルタで 999999 を返したら MEMO_HARD_MAX_LENGTH=10000 で打ち止め（境界値：上側クランプ）',
				'filter_value'        => 999999,
				'expected'            => 10000,
			],
			[
				'test_condition_name' => 'フィルタで 0 を返したら既定値にフォールバック（異常系：無効値）',
				'filter_value'        => 0,
				'expected'            => 1000,
			],
			[
				'test_condition_name' => 'フィルタで負値 -1 を返しても既定値にフォールバック（異常系：無効値）',
				'filter_value'        => -1,
				'expected'            => 1000,
			],
		];

		foreach ( $test_cases as $case ) {
			// ケースごとにフィルタを差し込む（null のときは付けない）。
			if ( null !== $case['filter_value'] ) {
				$filter_value = (int) $case['filter_value'];
				add_filter(
					'vkbm_draft_memo_max_length',
					static function () use ( $filter_value ) {
						return $filter_value;
					}
				);
			}

			$actual = Booking_Draft_Controller::resolve_memo_max_length();

			$this->assertSame(
				$case['expected'],
				$actual,
				$case['test_condition_name']
			);

			// 次のケースに副作用が漏れないようフィルタを掃除する。
			remove_all_filters( 'vkbm_draft_memo_max_length' );
		}
	}

	/**
	 * get_draft の応答で予約人数（guests）が解決され、基本料金が人数倍されることを検証する。
	 *
	 * 仕様（specification-multiple-guests.md §料金）:
	 *   total_price = 表示基本料金 × 人数 + 指名料
	 * 指名機能OFF（自動割り当て）のテスト環境では指名料は 0 になるため、
	 * ここでは「基本料金 × 人数」が total_price に反映されることと、
	 * resolve_guests のクランプ（1〜最大人数）を中心に検証する。
	 *
	 * resolve_guests は private メソッドだが、save_draft → get_draft の公開 API 経由で
	 * 実際の料金計算パス（class-booking-draft-controller.php の get_draft）ごと検証する。
	 */
	public function test_resolve_guests_multiplies_base_price_in_draft_response(): void {
		// 複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		// 複数人予約は指名OFF（自動割り当て）時のみ有効なため、指名機能を無効化する。
		$this->disable_nomination();

		// 全ケース共通の基本料金（単価）。
		$base_price = 1000;

		// 条件 → 期待値（解決後の人数・合計料金）の配列。
		$test_cases = [
			[
				'test_condition_name' => '複数人予約許可・最大4・要求3 → guests=3 / 基本料金 1000×3=3000（正常系）',
				'allow_multiple'      => true,
				'max_guests'          => 4,
				'requested_guests'    => 3,
				'expected_guests'     => 3,
				'expected_total'      => 3000,
			],
			[
				// 上限超過（要求5 > 最大2）は save_draft がエラーを返すため、
				// この応答テストではなく test_save_draft_rejects_guests_over_max で検証する。
				'test_condition_name' => '複数人予約許可・最大2・要求2 → guests=2 / 1000×2=2000（境界値：上限ちょうど）',
				'allow_multiple'      => true,
				'max_guests'          => 2,
				'requested_guests'    => 2,
				'expected_guests'     => 2,
				'expected_total'      => 2000,
			],
			[
				'test_condition_name' => '複数人予約不許可・要求3 → guests=1 / 1000×1=1000（後方互換：常に1名）',
				'allow_multiple'      => false,
				'max_guests'          => 4,
				'requested_guests'    => 3,
				'expected_guests'     => 1,
				'expected_total'      => 1000,
			],
			[
				'test_condition_name' => '複数人予約許可・要求0 → 下限1にクランプ / 1000×1=1000（異常系：0以下）',
				'allow_multiple'      => true,
				'max_guests'          => 4,
				'requested_guests'    => 0,
				'expected_guests'     => 1,
				'expected_total'      => 1000,
			],
			[
				// guests が null のときは isset() が false となり、(int) キャストではなく既定値 1 の枝を通る。
				'test_condition_name' => '複数人予約許可・要求null → 既定値1 / 1000×1=1000（異常系：未指定）',
				'allow_multiple'      => true,
				'max_guests'          => 4,
				'requested_guests'    => null,
				'expected_guests'     => 1,
				'expected_total'      => 1000,
			],
		];

		foreach ( $test_cases as $case ) {
			// メニューを作成し、単価と複数人予約設定メタを付与する。
			$menu_id = $this->create_menu();
			update_post_meta( $menu_id, '_vkbm_base_price', $base_price );
			update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', $case['allow_multiple'] );
			// 1予約あたりの最大人数は「1枠あたり最大受付数（_vkbm_max_capacity）」に統一済み。
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_guests'] );
			// 複数人予約はスタッフ割当が前提（配分先が必要）のため、スタッフを1名割り当てる。
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			// ログインユーザーとして下書きを保存する（owner = user で get_draft 権限を満たす）。
			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			// save_draft が作成する owner index/lock を tearDown で確実に掃除するため追跡する。
			$this->owner_ids[] = 'user:' . $owner_id;

			// build_payload に要求人数 guests を追加して保存する。
			$controller = new Booking_Draft_Controller();
			$payload    = array_merge(
				$this->build_payload( $menu_id, '2024-11-01T10:00:00+09:00' ),
				[ 'guests' => $case['requested_guests'] ]
			);
			$token = $this->save_draft( $controller, $payload );

			// get_draft の応答から解決後の人数と合計料金を取り出して検証する。
			$response = $controller->get_draft( $this->build_get_request( $token ) );
			$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
			$data = $response->get_data();

			$this->assertSame(
				$case['expected_guests'],
				(int) $data['guests'],
				$case['test_condition_name'] . ' / guests'
			);
			$this->assertSame(
				$case['expected_total'],
				(int) $data['total_price'],
				$case['test_condition_name'] . ' / total_price'
			);

			// ケースごとに後始末する。
			delete_transient( self::TRANSIENT_PREFIX . $token );
			$this->tokens = [];
			wp_set_current_user( 0 );
		}
	}

	/**
	 * get_max_guests: 複数人予約機能（全体設定）のON/OFFと指名機能の状態に応じて、
	 * 下書き応答の人数が抑止されるかを検証する（issue #281）。
	 *
	 * 後方互換の核心：
	 * - option 未設定（既存サイト相当）＝有効として複数人予約が通る。
	 * - 明示的にOFF＝要求人数に関わらず1名へ抑止される。
	 * - 指名ON＝#392 より前は従来どおり1名へ抑止されていたが、指名を使うメニューを
	 *   「1枠1組（貸切）」として扱う仕様変更に伴い、複数人予約機能ONなら要求人数まで受け付ける
	 *   （予約枠の定員＝1組の最大人数として使う）。
	 */
	public function test_get_max_guests(): void {
		// 複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$base_price = 1000;

		// テスト配列：全体設定（複数人予約）の状態・指名状態・要求人数と期待される確定人数。
		$test_cases = array(
			array(
				'test_condition_name'     => 'option未設定（既存サイト相当）・指名OFF・許可ON・要求2 → guests=2（後方互換：未設定は有効）',
				'multiple_guests_setting' => 'unset',
				'nomination_enabled'      => false,
				'requested_guests'        => 2,
				'expected_guests'         => 2,
			),
			array(
				'test_condition_name'     => '複数人予約ON・指名OFF・許可ON・要求2 → guests=2（明示有効）',
				'multiple_guests_setting' => 'enabled',
				'nomination_enabled'      => false,
				'requested_guests'        => 2,
				'expected_guests'         => 2,
			),
			array(
				'test_condition_name'     => '複数人予約OFF（明示無効）・指名OFF・許可ON・要求2 → guests=1（設定で抑止）',
				'multiple_guests_setting' => 'disabled',
				'nomination_enabled'      => false,
				'requested_guests'        => 2,
				'expected_guests'         => 1,
			),
			array(
				'test_condition_name'     => '複数人予約ON・指名ON・許可ON・要求2 → guests=2（#392：指名を使うメニューでも1組の最大人数まで受け付ける）',
				'multiple_guests_setting' => 'enabled',
				'nomination_enabled'      => true,
				'requested_guests'        => 2,
				'expected_guests'         => 2,
			),
		);

		foreach ( $test_cases as $case ) {
			// 全体設定を組み立てる。指名状態と予約枠の定員状態を1回の update_option で反映する。
			$repository                = new Settings_Repository();
			$settings                  = $repository->get_settings();
			$settings['staff_enabled'] = $case['nomination_enabled'];
			// 呼称統一（#326）で旧キー multiple_guests_enabled → slot_capacity_enabled に改名。
			// 旧キーが混在しないよう常に除去してから新キーの状態を反映する。
			unset( $settings['multiple_guests_enabled'] );
			if ( 'unset' === $case['multiple_guests_setting'] ) {
				// 既存サイト相当：キー自体を保存しない（defaults とのマージで有効扱いになる）。
				unset( $settings['slot_capacity_enabled'] );
			} else {
				$settings['slot_capacity_enabled'] = ( 'enabled' === $case['multiple_guests_setting'] );
			}
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Staff_Editor::clear_nomination_enabled_cache();

			// メニューを作成し、単価・複数人一括予約許可・予約枠の定員・担当スタッフを設定する。
			$menu_id = $this->create_menu();
			update_post_meta( $menu_id, '_vkbm_base_price', $base_price );
			update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
			update_post_meta( $menu_id, '_vkbm_max_capacity', 4 );
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			// ログインユーザーとして下書きを保存する。
			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$controller = new Booking_Draft_Controller();
			$payload    = array_merge(
				$this->build_payload( $menu_id, '2024-11-01T10:00:00+09:00' ),
				array( 'guests' => $case['requested_guests'] )
			);
			$token = $this->save_draft( $controller, $payload );

			// get_draft の応答から確定後の人数を取り出して検証する。
			$response = $controller->get_draft( $this->build_get_request( $token ) );
			$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
			$data = $response->get_data();

			$this->assertSame(
				$case['expected_guests'],
				(int) $data['guests'],
				$case['test_condition_name'] . ' / guests'
			);

			// ケースごとに後始末する。
			delete_transient( self::TRANSIENT_PREFIX . $token );
			$this->tokens = array();
			wp_set_current_user( 0 );
			// 静的キャッシュをクリアし、option はトランザクションロールバックに任せる。
			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * save_draft / get_draft: メニュー単位の指名機能設定（_vkbm_disable_nomination、#391）を検証する。
	 *
	 * サイト全体の指名機能はON（既定値）のまま、メニュー単位の設定だけを切り替える。
	 * - メニュー単位の設定が無い（既定＝使う）場合は、#391導入前と同じくサイト全体の設定どおり
	 *   指名フラグ・指名料が保持される。
	 * - メニュー単位で指名を無効化したメニューは、送信された is_staff_preferred=true が
	 *   サーバ側で強制的に false へ書き換えられ、指名料も発生しない。
	 * - get_draft() レスポンスの nomination_enabled フィールドが、メニュー単位の判定結果を
	 *   正しく反映する（booking-confirm-app.js が参照する authoritative な値）。
	 */
	public function test_save_draft_respects_menu_level_nomination_toggle(): void {
		// メニュー単位の指名機能設定は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより
		// 検証対象の挙動が無効になる。無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( 'メニュー単位の指名機能設定は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$test_cases = array(
			array(
				'test_condition_name'         => 'メニュー単位の指名設定なし（既定＝使う） => 指名フラグ・指名料とも保持される（#391導入前と同じ挙動）',
				'menu_disable_nomination'     => false,
				'industry_preset'             => 'custom',
				'expected_is_staff_preferred' => true,
				'expected_nomination_enabled' => true,
				'expected_nomination_fee'     => 1000,
			),
			array(
				'test_condition_name'         => '宿泊のサイトは時間枠のプランでも指名料が 0（スタッフに指名料が保存されていても加算しない・#736）',
				'menu_disable_nomination'     => false,
				'industry_preset'             => 'lodging',
				'expected_is_staff_preferred' => true,
				'expected_nomination_enabled' => true,
				'expected_nomination_fee'     => 0,
			),
			array(
				'test_condition_name'         => 'サイト全体は指名ONだがこのメニューは指名を無効化 => 指名フラグが強制的にfalseになり指名料も0（#391・本機能の本体）',
				'menu_disable_nomination'     => true,
				'industry_preset'             => 'custom',
				'expected_is_staff_preferred' => false,
				'expected_nomination_enabled' => false,
				'expected_nomination_fee'     => 0,
			),
			array(
				'test_condition_name'         => '指名ONのメニューで is_staff_preferred=false + resource_id=スタッフ（改竄） => resource_id から指名と導出され指名料が計上される',
				'menu_disable_nomination'     => false,
				'industry_preset'             => 'custom',
				'submitted_is_staff_preferred' => false,
				'expected_is_staff_preferred' => true,
				'expected_nomination_enabled' => true,
				'expected_nomination_fee'     => 1000,
			),
			array(
				'test_condition_name'         => '指名ONのメニューで resource_id=0（おまかせ）に is_staff_preferred=true が送られても => 指名なしのまま・指名料0',
				'menu_disable_nomination'     => false,
				'industry_preset'             => 'custom',
				'submitted_resource_id'       => 0,
				'expected_is_staff_preferred' => false,
				'expected_nomination_enabled' => true,
				'expected_nomination_fee'     => 0,
			),
		);

		foreach ( $test_cases as $case ) {
			// サイト全体の指名機能はON（既定値）のまま検証する。
			$repository                = new Settings_Repository();
			$settings                  = $repository->get_settings();
			$settings['staff_enabled'] = true;
			$settings['industry_preset'] = $case['industry_preset'];
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Industry_Presets::clear_cache();
			Staff_Editor::clear_nomination_enabled_cache();

			$menu_id  = $this->create_menu();
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $staff_id, Staff_Editor::META_NOMINATION_FEE, 1000 );
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			if ( $case['menu_disable_nomination'] ) {
				update_post_meta( $menu_id, '_vkbm_disable_nomination', true );
			}

			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$controller = new Booking_Draft_Controller();
			$payload    = array_merge(
				$this->build_payload( $menu_id, '2024-11-15T10:00:00+09:00' ),
				array(
					'resource_id'         => $case['submitted_resource_id'] ?? $staff_id,
					'is_staff_preferred'  => $case['submitted_is_staff_preferred'] ?? true,
				)
			);
			$token = $this->save_draft( $controller, $payload );

			$response = $controller->get_draft( $this->build_get_request( $token ) );
			$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
			$data = $response->get_data();

			$this->assertSame(
				$case['expected_is_staff_preferred'],
				(bool) ( $data['is_staff_preferred'] ?? false ),
				$case['test_condition_name'] . ' / is_staff_preferred'
			);
			$this->assertSame(
				$case['expected_nomination_enabled'],
				(bool) ( $data['nomination_enabled'] ?? false ),
				$case['test_condition_name'] . ' / nomination_enabled'
			);
			$this->assertSame(
				$case['expected_nomination_fee'],
				(int) ( $data['nomination_fee'] ?? -1 ),
				$case['test_condition_name'] . ' / nomination_fee'
			);

			// ケースごとに後始末する。
			delete_transient( self::TRANSIENT_PREFIX . $token );
			$this->tokens = array();
			wp_set_current_user( 0 );
			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * get_draft: 宿泊へ切り替える前に指名料つきで保存された下書きを読み直しても、指名料を 0 円にする（#736）。
	 *
	 * 宿泊以外のサイトで指名料つきの下書きを保存してから、業種プリセットを宿泊に切り替えたあとで読み直す。
	 * 保存時に 0 円になる経路ではなく、get_draft() が保存済みの金額を読み直すときの判定だけを確かめる。
	 */
	public function test_get_draft_zeroes_nomination_fee_saved_before_switching_to_lodging(): void {
		// 宿泊のサイトは Pro 版限定機能のため、無料版ビルドでは Industry_Presets::supports() が常に false になる。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '宿泊のサイトは Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$repository                  = new Settings_Repository();
		$settings                    = $repository->get_settings();
		$settings['staff_enabled']   = true;
		$settings['industry_preset'] = 'custom';
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();

		$menu_id  = $this->create_menu();
		$staff_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $staff_id, Staff_Editor::META_NOMINATION_FEE, 1000 );
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$this->owner_ids[] = 'user:' . $owner_id;

		$controller = new Booking_Draft_Controller();
		$payload    = array_merge(
			$this->build_payload( $menu_id, '2024-11-15T10:00:00+09:00' ),
			array(
				'resource_id'        => $staff_id,
				'is_staff_preferred' => true,
			)
		);
		$token      = $this->save_draft( $controller, $payload );

		// 宿泊以外のサイトでは、指名料つきで読み出せる（比較の基準）。
		$before = $controller->get_draft( $this->build_get_request( $token ) )->get_data();
		$this->assertSame( 1000, (int) ( $before['nomination_fee'] ?? -1 ), '切り替え前は指名料 1000 で読める' );

		// 保存済みの下書きは変えずに、業種プリセットだけを宿泊へ切り替える。
		$settings['industry_preset'] = 'lodging';
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();
		$this->assertTrue( Industry_Presets::supports( 'lodging' ), '前提: 宿泊のサイトになっている' );

		$after = $controller->get_draft( $this->build_get_request( $token ) )->get_data();
		$this->assertSame( 0, (int) ( $after['nomination_fee'] ?? -1 ), '宿泊へ切り替えたあとは保存済みの指名料を使わない' );
		$this->assertSame(
			(int) $before['total_price'] - 1000,
			(int) ( $after['total_price'] ?? -1 ),
			'合計にも指名料を含めない'
		);

		delete_transient( self::TRANSIENT_PREFIX . $token );
		$this->tokens = array();
		wp_set_current_user( 0 );
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * save_draft / get_draft: 料金区分（大人料金・子供料金）の合計計算・人数合計・上限超過・下限を検証する。
	 *
	 * - 区分ごとの人数を送ると Σ(区分料金 × 区分人数) が total_price になる。
	 * - 区分人数の合計が guests になる（特定区分が0名でも合計1名以上ならOK）。
	 * - 合計が max_capacity を超えると guests_exceeded エラー。
	 * - 合計0名は guests_required エラー。
	 */
	public function test_resolve_guest_tiers_in_draft_response(): void {
		// 複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$this->disable_nomination();

		$menu_tiers = array(
			array(
				'label' => '一般',
				'price' => 4000,
			),
			array(
				'label' => '子供',
				'price' => 3000,
			),
		);

		$test_cases = array(
			array(
				'test_condition_name' => '一般3名・子供2名 → guests=5 / 合計 4000×3+3000×2=18000（正常系）',
				'max_capacity'        => 10,
				'requested_tiers'     => array(
					0 => 3,
					1 => 2,
				),
				'expect_error'        => '',
				'expected_guests'     => 5,
				'expected_total'      => 18000,
			),
			array(
				'test_condition_name' => '一般3名・子供0名 → guests=3 / 合計 12000（正常系・特定区分0名）',
				'max_capacity'        => 10,
				'requested_tiers'     => array(
					0 => 3,
					1 => 0,
				),
				'expect_error'        => '',
				'expected_guests'     => 3,
				'expected_total'      => 12000,
			),
			array(
				'test_condition_name' => '合計6名 > 最大5 → guests_exceeded（異常系）',
				'max_capacity'        => 5,
				'requested_tiers'     => array(
					0 => 4,
					1 => 2,
				),
				'expect_error'        => 'guests_exceeded',
				'expected_guests'     => null,
				'expected_total'      => null,
			),
			array(
				'test_condition_name' => '全区分0名 → guests_required（境界値）',
				'max_capacity'        => 10,
				'requested_tiers'     => array(
					0 => 0,
					1 => 0,
				),
				'expect_error'        => 'guests_required',
				'expected_guests'     => null,
				'expected_total'      => null,
			),
		);

		foreach ( $test_cases as $case ) {
			$menu_id = $this->create_menu();
			// 区分料金が基本料金より優先されることを確認するため、基本料金は別の値にする。
			update_post_meta( $menu_id, '_vkbm_base_price', 9999 );
			update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_capacity'] );
			update_post_meta( $menu_id, '_vkbm_price_tiers', $menu_tiers );
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$controller = new Booking_Draft_Controller();
			$payload    = array_merge(
				$this->build_payload( $menu_id, '2024-12-01T10:00:00+09:00' ),
				array( 'guest_tiers' => $case['requested_tiers'] )
			);

			$request = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $payload ) );
			$response = $controller->save_draft( $request );

			if ( '' !== $case['expect_error'] ) {
				$this->assertInstanceOf( WP_Error::class, $response, $case['test_condition_name'] );
				$this->assertSame( $case['expect_error'], $response->get_error_code(), $case['test_condition_name'] );
				wp_set_current_user( 0 );
				continue;
			}

			$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
			$token          = (string) ( $response->get_data()['token'] ?? '' );
			$this->tokens[] = $token;

			$get_response = $controller->get_draft( $this->build_get_request( $token ) );
			$this->assertInstanceOf( WP_REST_Response::class, $get_response, $case['test_condition_name'] );
			$data = $get_response->get_data();

			$this->assertSame( $case['expected_guests'], (int) $data['guests'], $case['test_condition_name'] . ' / guests' );
			$this->assertSame( $case['expected_total'], (int) $data['total_price'], $case['test_condition_name'] . ' / total_price' );

			// 区分内訳が応答に含まれ、ラベル・料金がサーバ保存メタと一致することを確認する。
			$this->assertIsArray( $data['guest_tiers'] ?? null, $case['test_condition_name'] . ' / guest_tiers' );
			$this->assertSame( '一般', $data['guest_tiers'][0]['label'] ?? '', $case['test_condition_name'] );
			$this->assertSame( 4000, (int) ( $data['guest_tiers'][0]['price'] ?? -1 ), $case['test_condition_name'] );

			delete_transient( self::TRANSIENT_PREFIX . $token );
			$this->tokens = array();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * save_draft / get_draft: 1枠あたりの最大予約受付数が1以下のときに料金区分・ユーザー貸切が無効化されることを検証する（#320）。
	 *
	 * 確定コントローラ側（Max_Capacity_Disables_Multi_Guest_Settings_Test）と対称に、下書き側でも
	 * 保存済みメタ・改ざん経路（user_exclusive・区分人数の仕込み）に関わらずサーバ側で無効化されることを確認する。
	 *
	 * - max_capacity=1：料金区分は無効（空扱い）で total_price は基本料金×人数（人数は1へクランプ）。
	 *   user_exclusive を仕込んでも貸切料金は加算されない（exclusive_fee=0・user_exclusive=false）。
	 * - 対照 max_capacity=2：料金区分が有効になり区分料金合計、貸切料金も加算される
	 *   （ゲートを外すと max_capacity=1 ケースと差が消え FAIL）。
	 */
	public function test_get_draft_disables_multi_guest_settings_when_max_capacity_le_1(): void {
		// 複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$this->disable_nomination();

		$menu_tiers = array(
			array(
				'label' => '大人',
				'price' => 5000,
			),
		);

		$test_cases = array(
			array(
				'test_condition_name' => '最大受付数1＋料金区分＋user_exclusive=true・区分人数2名 => 区分/貸切ともに無効・基本料金×1',
				'max_capacity'        => 1,
				'base_price'          => 3000,
				'per_person'          => 1000,
				'requested_tiers'     => array( 0 => 2 ),
				'user_exclusive'      => true,
				'expect_user_excl'    => false,
				'expect_excl_fee'     => 0,
				'expect_guests'       => 1,
				// 区分は無効 → 基本料金3000×1。貸切料金は乗らない。
				'expect_total'        => 3000,
			),
			array(
				'test_condition_name' => '最大受付数2＋料金区分＋user_exclusive=true・区分人数2名 => 区分有効・区分料金合計＋貸切料金（対照）',
				'max_capacity'        => 2,
				'base_price'          => 3000,
				'per_person'          => 1000,
				'requested_tiers'     => array( 0 => 2 ),
				'user_exclusive'      => true,
				'expect_user_excl'    => true,
				'expect_excl_fee'     => 2000,
				'expect_guests'       => 2,
				// 区分料金 5000×2 = 10000 ＋ 貸切 1000×2 = 2000 => 12000。
				'expect_total'        => 12000,
			),
		);

		foreach ( $test_cases as $case ) {
			$menu_id = $this->create_menu();
			update_post_meta( $menu_id, '_vkbm_base_price', $case['base_price'] );
			update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_capacity'] );
			update_post_meta( $menu_id, '_vkbm_price_tiers', $menu_tiers );
			update_post_meta( $menu_id, '_vkbm_exclusive_user_selectable', true );
			update_post_meta( $menu_id, '_vkbm_exclusive_fee_per_person', $case['per_person'] );
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$controller = new Booking_Draft_Controller();
			// 区分人数・貸切選択を改ざん経路として下書きに仕込む。
			$payload = array_merge(
				$this->build_payload( $menu_id, '2027-03-01T10:00:00+09:00' ),
				array(
					'guest_tiers'    => $case['requested_tiers'],
					'user_exclusive' => $case['user_exclusive'],
				)
			);

			$token        = $this->save_draft( $controller, $payload );
			$get_response = $controller->get_draft( $this->build_get_request( $token ) );
			$this->assertInstanceOf( WP_REST_Response::class, $get_response, $case['test_condition_name'] );
			$data = $get_response->get_data();

			$this->assertSame( $case['expect_guests'], (int) $data['guests'], $case['test_condition_name'] . ' / guests' );
			$this->assertSame( $case['expect_total'], (int) $data['total_price'], $case['test_condition_name'] . ' / total_price' );
			$this->assertSame( $case['expect_user_excl'], (bool) $data['user_exclusive'], $case['test_condition_name'] . ' / user_exclusive' );
			$this->assertSame( $case['expect_excl_fee'], (int) $data['exclusive_fee'], $case['test_condition_name'] . ' / exclusive_fee' );

			delete_transient( self::TRANSIENT_PREFIX . $token );
			$this->tokens = array();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * save_draft: 入力人数が1予約あたりの最大人数を超える場合に guests_exceeded エラーを返すことを検証する。
	 * 黙ってクランプして人数を失わないための入口バリデーション。上限ちょうど・未満は正常に保存できる。
	 *
	 * save_draft: verify it returns a guests_exceeded error when the requested guests exceed the
	 * per-booking maximum (entry-point validation that avoids silently losing the intended count).
	 * Requests at or below the maximum are saved normally.
	 */
	public function test_save_draft_rejects_guests_over_max(): void {
		// 複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		// 複数人予約は指名OFF（自動割り当て）時のみ有効なため、指名機能を無効化する。
		$this->disable_nomination();

		// 条件 → 期待値（エラーコード。空文字なら正常に保存される）の配列。
		$test_cases = array(
			array(
				'test_condition_name' => '最大2・要求1 → エラーにならず保存される（正常系：上限未満）',
				'max_guests'          => 2,
				'requested_guests'    => 1,
				'expected_error'      => '',
			),
			array(
				'test_condition_name' => '最大2・要求2 → エラーにならず保存される（境界値：上限ちょうど）',
				'max_guests'          => 2,
				'requested_guests'    => 2,
				'expected_error'      => '',
			),
			array(
				'test_condition_name' => '最大2・要求3 → guests_exceeded エラー（異常系：上限超過）',
				'max_guests'          => 2,
				'requested_guests'    => 3,
				'expected_error'      => 'guests_exceeded',
			),
		);

		foreach ( $test_cases as $case ) {
			// メニューを作成し、複数人予約設定・単価・スタッフ1名を付与する。
			$menu_id = $this->create_menu();
			update_post_meta( $menu_id, '_vkbm_base_price', 1000 );
			update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_guests'] );
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			// ログインユーザーとして下書きを保存する（owner = user）。
			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			// save_draft が作成する owner index/lock を tearDown で確実に掃除するため追跡する。
			$this->owner_ids[] = 'user:' . $owner_id;

			// guests を含む保存リクエストを直接組み立てて save_draft を呼ぶ。
			$payload = array_merge(
				$this->build_payload( $menu_id, '2024-11-01T10:00:00+09:00' ),
				array( 'guests' => $case['requested_guests'] )
			);
			$request = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $payload ) );

			$controller = new Booking_Draft_Controller();
			$response   = $controller->save_draft( $request );

			if ( '' !== $case['expected_error'] ) {
				// 上限超過：WP_Error が返り、エラーコードが guests_exceeded であること。
				$this->assertInstanceOf( WP_Error::class, $response, $case['test_condition_name'] );
				$this->assertSame( $case['expected_error'], $response->get_error_code(), $case['test_condition_name'] );
			} else {
				// 上限内：正常に WP_REST_Response が返り、トークンが発行されること。
				$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
				$data  = $response->get_data();
				$token = isset( $data['token'] ) ? (string) $data['token'] : '';
				$this->assertNotSame( '', $token, $case['test_condition_name'] );
				// 発行トークンを後始末する。
				$this->tokens[] = $token;
				delete_transient( self::TRANSIENT_PREFIX . $token );
				$this->tokens = array();
			}

			wp_set_current_user( 0 );
		}
	}

	/**
	 * save_draft: 指名を使うメニューの最低申し込み人数（受付制限。#393）をサーバ側で
	 * 権威的に検証することを確認する。フロントの入力欄下限・警告表示は迂回可能なため、
	 * 下書き保存時にもサーバ側で申込人数不足を拒否する必要がある。
	 *
	 * - 指名を使う・複数人一括予約ON・予約枠の定員2以上・最低申し込み人数2で1名 => 拒否（異常系）
	 * - 同条件で2名・3名 => 保存できる（正常系：ちょうど／上回る）
	 * - 指名を使わないメニューでは最低申し込み人数の設定に関わらず1名でも保存できる
	 *   （正常系：従来どおり最少催行人数は表示専用のまま変わらない）
	 * - 複数人一括予約OFFのメニューでは最低申し込み人数に2以上が保存されていても1名で保存できる
	 *   （境界値：実効0へのクランプ。複数人一括予約OFFのメニューは申込人数が常に1名固定のため）
	 */
	public function test_save_draft_rejects_nomination_min_guests(): void {
		// 指名機能・複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '指名機能・複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$test_cases = array(
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員3・最低2・申込1名 => nomination_min_guests（異常系）',
				'nomination_enabled'    => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'requested_guests'      => 1,
				'expected_error'        => 'nomination_min_guests',
			),
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員3・最低2・申込2名 => 保存できる（正常系：ちょうど）',
				'nomination_enabled'    => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'requested_guests'      => 2,
				'expected_error'        => '',
			),
			array(
				'test_condition_name'   => '指名ON・複数人予約ON・定員3・最低2・申込3名 => 保存できる（正常系：上回る）',
				'nomination_enabled'    => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'requested_guests'      => 3,
				'expected_error'        => '',
			),
			array(
				'test_condition_name'   => '指名OFF・複数人予約ON・定員3・最低2・申込1名 => 保存できる（正常系：指名を使わないメニューは従来どおり表示専用）',
				'nomination_enabled'    => false,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'requested_guests'      => 1,
				'expected_error'        => '',
			),
			array(
				'test_condition_name'   => '指名ON・複数人予約OFF・定員3・最低2・申込1名 => 保存できる（境界値：複数人予約OFFで実効0へクランプ）',
				'nomination_enabled'    => true,
				'allow_multiple_guests' => false,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'requested_guests'      => 1,
				'expected_error'        => '',
			),
			array(
				'test_condition_name'   => '指名OFF・貸し切り予約ON・複数人予約ON・定員3・最低2・申込1名 => nomination_min_guests（#968：異常系）',
				'nomination_enabled'    => false,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'exclusive_when_booked' => true,
				'requested_guests'      => 1,
				'expected_error'        => 'nomination_min_guests',
			),
			array(
				'test_condition_name'   => '指名OFF・貸し切り予約ON・複数人予約ON・定員3・最低2・申込2名 => 保存できる（#968：ちょうど）',
				'nomination_enabled'    => false,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'exclusive_when_booked' => true,
				'requested_guests'      => 2,
				'expected_error'        => '',
			),
			array(
				'test_condition_name'   => '指名ON・貸し切り予約ON・複数人予約ON・定員3・最低2・申込1名 => nomination_min_guests（#968：指名ありでも拒否）',
				'nomination_enabled'    => true,
				'allow_multiple_guests' => true,
				'max_capacity'          => 3,
				'min_capacity'          => 2,
				'exclusive_when_booked' => true,
				'requested_guests'      => 1,
				'expected_error'        => 'nomination_min_guests',
			),
		);

		foreach ( $test_cases as $case ) {
			// 全体設定（指名・予約枠の定員機能）を組み立てる。
			$repository                        = new Settings_Repository();
			$settings                          = $repository->get_settings();
			$settings['staff_enabled']         = $case['nomination_enabled'];
			$settings['slot_capacity_enabled'] = true;
			update_option( Settings_Repository::OPTION_KEY, $settings );
			Staff_Editor::clear_nomination_enabled_cache();

			$menu_id = $this->create_menu();
			update_post_meta( $menu_id, '_vkbm_base_price', 1000 );
			update_post_meta( $menu_id, '_vkbm_max_capacity', $case['max_capacity'] );
			update_post_meta( $menu_id, '_vkbm_min_capacity', $case['min_capacity'] );
			if ( $case['allow_multiple_guests'] ) {
				update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
			}
			if ( ! empty( $case['exclusive_when_booked'] ) ) {
				update_post_meta( $menu_id, '_vkbm_exclusive_when_booked', true );
			}
			// 複数人一括予約はスタッフ割当が前提のため、メニューにスタッフを割り当てる。
			$staff_id = (int) $this->factory()->post->create(
				array(
					'post_type'   => Resource_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

			// ログインユーザーとして下書きを保存する（owner = user）。
			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$payload = array_merge(
				$this->build_payload( $menu_id, '2026-08-01T10:00:00+09:00' ),
				array( 'guests' => $case['requested_guests'] )
			);
			$request = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $payload ) );

			// #393: 下書き REST のステータス・エラーコード・トークンを確認する。
			$response = rest_do_request( $request );
			$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
			$this->assertSame( '' !== $case['expected_error'] ? 400 : 200, $response->get_status(), $case['test_condition_name'] );
			if ( '' !== $case['expected_error'] ) {
				$this->assertSame( $case['expected_error'], $response->get_data()['code'], $case['test_condition_name'] );
			} else {
				$data  = $response->get_data();
				$this->assertIsString( $data['token'], $case['test_condition_name'] );
				$token = isset( $data['token'] ) ? (string) $data['token'] : '';
				$this->assertNotSame( '', $token, $case['test_condition_name'] );
				$this->tokens[] = $token;
				delete_transient( self::TRANSIENT_PREFIX . $token );
				$this->tokens = array();
			}

			wp_set_current_user( 0 );
			Staff_Editor::clear_nomination_enabled_cache();
		}
	}

	/**
	 * save_draft: 指名を使うメニューの最低申し込み人数（受付制限。#393）が、
	 * 料金区分（guest_tiers）経路の合計人数に対しても効くことを検証する（安藤レビュー指摘）。
	 *
	 * #392 で指名を使うメニューでも料金区分が使えるようになったため、実際にサーバへ届く
	 * 人数は `guests` ではなく guest_tiers の合計人数になる経路がある。この判定
	 * （$this->get_menu_nomination_min_guests()）は guests/guest_tiers の合流後
	 * （resolve_guests() でクランプした $guests）に置かれているため、単一の guests 経路
	 * だけをテストしていると、将来この判定位置が動いても気づけない。区分内訳の合計が
	 * 最低申し込み人数を下回るケースを明示的に検証する。
	 */
	public function test_save_draft_rejects_nomination_min_guests_via_price_tiers(): void {
		// 指名機能・複数人予約は Pro 版限定機能のため、無料版ビルドでは Pro 判定ゲートにより検証対象の挙動が無効になる。
		// 無料版で実行された場合はこのテストをスキップする。
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '指名機能・複数人予約は Pro 版限定機能のため、無料版ではスキップする。' );
		}

		$repository                        = new Settings_Repository();
		$settings                          = $repository->get_settings();
		$settings['staff_enabled']         = true;
		$settings['slot_capacity_enabled'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();

		$menu_id = $this->create_menu();
		update_post_meta( $menu_id, '_vkbm_base_price', 1000 );
		update_post_meta( $menu_id, '_vkbm_max_capacity', 3 );
		update_post_meta( $menu_id, '_vkbm_min_capacity', 2 );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
		update_post_meta(
			$menu_id,
			'_vkbm_price_tiers',
			array(
				array(
					'label' => 'Adult',
					'price' => 1000,
				),
			)
		);
		$staff_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_id ) );

		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$this->owner_ids[] = 'user:' . $owner_id;

		$test_cases = array(
			array(
				'test_condition_name' => '区分合計1名（最低2未満） => nomination_min_guests（異常系）',
				'requested_tiers'     => array( 0 => 1 ),
				'expected_error'      => 'nomination_min_guests',
			),
			array(
				'test_condition_name' => '区分合計2名（最低2ちょうど） => 保存できる（正常系）',
				'requested_tiers'     => array( 0 => 2 ),
				'expected_error'      => '',
			),
		);

		foreach ( $test_cases as $case ) {
			$controller = new Booking_Draft_Controller();
			$payload    = array_merge(
				$this->build_payload( $menu_id, '2026-08-02T10:00:00+09:00' ),
				array( 'guest_tiers' => $case['requested_tiers'] )
			);
			$request = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $payload ) );

			$response = $controller->save_draft( $request );

			if ( '' !== $case['expected_error'] ) {
				$this->assertInstanceOf( WP_Error::class, $response, $case['test_condition_name'] );
				$this->assertSame( $case['expected_error'], $response->get_error_code(), $case['test_condition_name'] );
			} else {
				$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );
				$data  = $response->get_data();
				$token = isset( $data['token'] ) ? (string) $data['token'] : '';
				$this->assertNotSame( '', $token, $case['test_condition_name'] );
				$this->tokens[] = $token;
				delete_transient( self::TRANSIENT_PREFIX . $token );
				$this->tokens = array();
			}
		}

		wp_set_current_user( 0 );
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * POST /vkbm/v1/drafts の入力に対する静的な文字数・配列長上限が
	 * 正しく適用されることを検証する（issue #201）。
	 *
	 * sanitize 後の文字列を mb_substr で切り詰める仕様のため、
	 * 上限を超えた入力でもエラーにせず保存できる挙動も同時に確認する。
	 */
	public function test_save_draft_truncates_oversize_input(): void {
		$menu_id = $this->create_menu();
		$base_payload = $this->build_payload( $menu_id, '2024-03-01T10:00:00+09:00' );

		// テストの配列：条件 → save_draft 後の payload に対する期待値。
		// expected の値は保存後 transient から取り出した payload に対して検証する。
		$test_cases = [
			[
				'test_condition_name' => 'memo に 2000 文字を渡すと 1000 文字に切り詰められる（正常系：上限超過）',
				'overrides'           => [
					'memo' => str_repeat( 'あ', 2000 ),
				],
				'memo_filter'         => null,
				'expected'            => [
					'memo_length' => 1000,
					'memo_value'  => str_repeat( 'あ', 1000 ),
				],
			],
			[
				'test_condition_name' => 'memo が上限ちょうど 1000 文字なら切り詰められない（正常系：境界値）',
				'overrides'           => [
					'memo' => str_repeat( 'a', 1000 ),
				],
				'memo_filter'         => null,
				'expected'            => [
					'memo_length' => 1000,
					'memo_value'  => str_repeat( 'a', 1000 ),
				],
			],
			[
				'test_condition_name' => 'vkbm_draft_memo_max_length フィルタで 500 文字に上書きできる（正常系：フィルタ適用）',
				'overrides'           => [
					'memo' => str_repeat( 'b', 2000 ),
				],
				'memo_filter'         => 500,
				'expected'            => [
					'memo_length' => 500,
					'memo_value'  => str_repeat( 'b', 500 ),
				],
			],
			[
				'test_condition_name' => 'menu_label / staff_label / slot.staff_label は各 200 文字に切り詰められる（正常系：上限超過）',
				'overrides'           => [
					'menu_label'  => str_repeat( 'm', 300 ),
					'staff_label' => str_repeat( 's', 300 ),
					'slot'        => [
						'staff_label' => str_repeat( 't', 300 ),
					],
				],
				'memo_filter'         => null,
				'expected'            => [
					'menu_label_length'       => 200,
					'staff_label_length'      => 200,
					'slot_staff_label_length' => 200,
				],
			],
			[
				'test_condition_name' => 'slot_id / start_at / end_at / service_end_at は各 64 文字に切り詰められ、meta.timezone は入力値によらずサイト設定のタイムゾーンで上書きされる（異常系：上限超過 / #672 以降の仕様）',
				'overrides'           => [
					'slot' => [
						'slot_id'        => str_repeat( 'x', 100 ),
						'start_at'       => str_repeat( 'y', 100 ),
						'end_at'         => str_repeat( 'z', 100 ),
						'service_end_at' => str_repeat( 'w', 100 ),
					],
					'meta' => [
						'timezone' => str_repeat( 'q', 100 ),
					],
				],
				'memo_filter'         => null,
				'expected'            => [
					'slot_id_length'        => 64,
					'start_at_length'       => 64,
					'end_at_length'         => 64,
					'service_end_at_length' => 64,
					// #672 以降、meta.timezone は入力を使わずサイト設定で上書きするため、切り詰めではなくサイト設定との一致を確認する。
					'timezone_value'        => wp_timezone()->getName(),
				],
			],
			[
				'test_condition_name' => 'date に 100 文字を渡すと 64 文字に切り詰められる（異常系：上限超過 / issue #201 安藤レビュー 3-1）',
				'overrides'           => [
					'date' => str_repeat( 'd', 100 ),
				],
				'memo_filter'         => null,
				'expected'            => [
					'date_length' => 64,
				],
			],
			[
				'test_condition_name' => 'slot.staff.name に 300 文字を渡すと 200 文字に切り詰められる（異常系：上限超過 / issue #201 安藤レビュー 3-2）',
				'overrides'           => [
					'slot' => [
						'staff' => [
							'id'   => 1,
							'name' => str_repeat( 'n', 300 ),
						],
					],
				],
				'memo_filter'         => null,
				'expected'            => [
					'slot_staff_name_length' => 200,
				],
			],
			[
				'test_condition_name' => 'vkbm_draft_memo_max_length が 999999 を返しても MEMO_HARD_MAX_LENGTH=10000 で打ち止め（異常系：上側クランプ / issue #201 安藤レビュー 3-3）',
				'overrides'           => [
					'memo' => str_repeat( 'c', 20000 ),
				],
				'memo_filter'         => 999999,
				'expected'            => [
					'memo_length' => 10000,
				],
			],
			[
				'test_condition_name' => 'assignable_staff_ids に 100 件渡すと 50 件に切り詰められる（境界値：配列長）',
				'overrides'           => [
					'slot' => [
						'assignable_staff_ids' => range( 1, 100 ),
					],
				],
				'memo_filter'         => null,
				'expected'            => [
					'assignable_staff_count' => 50,
					'assignable_staff_first' => 1,
					'assignable_staff_last'  => 50,
				],
			],
		];

		foreach ( $test_cases as $case ) {
			// 認証/Cookieに依存しないように毎回ログインユーザーで保存する。
			$user_id = $this->factory()->user->create();
			wp_set_current_user( $user_id );

			// memo フィルタの設定（ケースごとに付け外しする）。
			if ( null !== $case['memo_filter'] ) {
				$filter_value = (int) $case['memo_filter'];
				add_filter(
					'vkbm_draft_memo_max_length',
					static function () use ( $filter_value ) {
						return $filter_value;
					}
				);
			}

			// ベースペイロードに override をマージ。slot/meta はネスト配列のため明示的に上書きする。
			$payload = $base_payload;
			if ( isset( $case['overrides']['memo'] ) ) {
				$payload['memo'] = $case['overrides']['memo'];
			}
			if ( isset( $case['overrides']['date'] ) ) {
				$payload['date'] = $case['overrides']['date'];
			}
			if ( isset( $case['overrides']['menu_label'] ) ) {
				$payload['menu_label'] = $case['overrides']['menu_label'];
			}
			if ( isset( $case['overrides']['staff_label'] ) ) {
				$payload['staff_label'] = $case['overrides']['staff_label'];
			}
			if ( isset( $case['overrides']['slot'] ) && is_array( $case['overrides']['slot'] ) ) {
				$payload['slot'] = array_merge( $payload['slot'], $case['overrides']['slot'] );
			}
			if ( isset( $case['overrides']['meta'] ) && is_array( $case['overrides']['meta'] ) ) {
				$payload['meta'] = array_merge( $payload['meta'] ?? [], $case['overrides']['meta'] );
			}

			$controller = new Booking_Draft_Controller();
			$token      = $this->save_draft( $controller, $payload );

			$stored = get_transient( self::TRANSIENT_PREFIX . $token );
			$this->assertIsArray( $stored, $case['test_condition_name'] );

			$expected = $case['expected'];

			if ( array_key_exists( 'memo_length', $expected ) ) {
				$this->assertSame(
					$expected['memo_length'],
					$this->utf8_length( (string) $stored['memo'] ),
					$case['test_condition_name'] . ' (memo length)'
				);
			}
			if ( array_key_exists( 'memo_value', $expected ) ) {
				$this->assertSame(
					$expected['memo_value'],
					(string) $stored['memo'],
					$case['test_condition_name'] . ' (memo value)'
				);
			}
			if ( array_key_exists( 'menu_label_length', $expected ) ) {
				$this->assertSame(
					$expected['menu_label_length'],
					$this->utf8_length( (string) $stored['menu_label'] ),
					$case['test_condition_name'] . ' (menu_label length)'
				);
			}
			if ( array_key_exists( 'staff_label_length', $expected ) ) {
				$this->assertSame(
					$expected['staff_label_length'],
					$this->utf8_length( (string) $stored['staff_label'] ),
					$case['test_condition_name'] . ' (staff_label length)'
				);
			}
			if ( array_key_exists( 'slot_staff_label_length', $expected ) ) {
				$this->assertSame(
					$expected['slot_staff_label_length'],
					$this->utf8_length( (string) $stored['slot']['staff_label'] ),
					$case['test_condition_name'] . ' (slot.staff_label length)'
				);
			}
			if ( array_key_exists( 'slot_id_length', $expected ) ) {
				$this->assertSame(
					$expected['slot_id_length'],
					$this->utf8_length( (string) $stored['slot']['slot_id'] ),
					$case['test_condition_name'] . ' (slot.slot_id length)'
				);
			}
			if ( array_key_exists( 'start_at_length', $expected ) ) {
				$this->assertSame(
					$expected['start_at_length'],
					$this->utf8_length( (string) $stored['slot']['start_at'] ),
					$case['test_condition_name'] . ' (slot.start_at length)'
				);
			}
			if ( array_key_exists( 'end_at_length', $expected ) ) {
				$this->assertSame(
					$expected['end_at_length'],
					$this->utf8_length( (string) $stored['slot']['end_at'] ),
					$case['test_condition_name'] . ' (slot.end_at length)'
				);
			}
			if ( array_key_exists( 'service_end_at_length', $expected ) ) {
				$this->assertSame(
					$expected['service_end_at_length'],
					$this->utf8_length( (string) $stored['slot']['service_end_at'] ),
					$case['test_condition_name'] . ' (slot.service_end_at length)'
				);
			}
			if ( array_key_exists( 'timezone_value', $expected ) ) {
				$this->assertSame(
					$expected['timezone_value'],
					(string) $stored['meta']['timezone'],
					$case['test_condition_name'] . ' (meta.timezone value)'
				);
			}
			if ( array_key_exists( 'date_length', $expected ) ) {
				$this->assertSame(
					$expected['date_length'],
					$this->utf8_length( (string) $stored['date'] ),
					$case['test_condition_name'] . ' (date length)'
				);
			}
			if ( array_key_exists( 'slot_staff_name_length', $expected ) ) {
				$this->assertSame(
					$expected['slot_staff_name_length'],
					$this->utf8_length( (string) $stored['slot']['staff']['name'] ),
					$case['test_condition_name'] . ' (slot.staff.name length)'
				);
			}
			if ( array_key_exists( 'assignable_staff_count', $expected ) ) {
				$this->assertSame(
					$expected['assignable_staff_count'],
					count( $stored['slot']['assignable_staff_ids'] ),
					$case['test_condition_name'] . ' (assignable_staff_ids count)'
				);
			}
			if ( array_key_exists( 'assignable_staff_first', $expected ) ) {
				$this->assertSame(
					$expected['assignable_staff_first'],
					(int) $stored['slot']['assignable_staff_ids'][0],
					$case['test_condition_name'] . ' (assignable_staff_ids first)'
				);
			}
			if ( array_key_exists( 'assignable_staff_last', $expected ) ) {
				$ids = $stored['slot']['assignable_staff_ids'];
				$this->assertSame(
					$expected['assignable_staff_last'],
					(int) $ids[ count( $ids ) - 1 ],
					$case['test_condition_name'] . ' (assignable_staff_ids last)'
				);
			}

			// ケースごとにフィルタを掃除し、状態が次のケースに引き継がれないようにする。
			remove_all_filters( 'vkbm_draft_memo_max_length' );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * UTF-8 のコードポイント単位で文字数を返すヘルパー。
	 *
	 * mbstring 拡張が無効な環境でもテストが Fatal にならないように、
	 * `mb_strlen` が無ければ `preg_split('//u', ...)` でフォールバックする。
	 * プロダクション側の truncate_text() と同じフォールバック方針に揃える。
	 *
	 * @param string $value 文字列。
	 * @return int          コードポイント数。
	 */
	private function utf8_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $value, 'UTF-8' );
		}

		$chars = preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $chars ) ? count( $chars ) : 0;
	}

	/**
	 * with_owner_lock の正常系（取得→callback 実行→解放）と戻り値の伝播を検証する。
	 *
	 * - callback の戻り値がそのまま返る
	 * - callback 実行中はロック option が存在し、終了後は削除される
	 * - 取得失敗を仕込んだ場合は callback が呼ばれず null が返る
	 */
	public function test_with_owner_lock_normal_flow(): void {
		$test_cases = [
			[
				'test_condition_name' => '正常系：callback の戻り値（文字列）がそのまま返る',
				'preexisting_lock'    => null,
				'callback_return'     => 'ok',
				'expected_result'     => 'ok',
				'expected_called'     => true,
			],
			[
				'test_condition_name' => '正常系：callback の戻り値（配列）がそのまま返る',
				'preexisting_lock'    => null,
				'callback_return'     => [ 'a' => 1 ],
				'expected_result'     => [ 'a' => 1 ],
				'expected_called'     => true,
			],
			[
				'test_condition_name' => '異常系：他リクエストがロック保持中（TTL 内）→ callback が呼ばれず null が返る',
				'preexisting_lock'    => [
					'token'      => 'someone-else',
					'created_at' => 0, // 後で time() を入れる
				],
				'callback_return'     => 'should-not-return',
				'expected_result'     => null,
				'expected_called'     => false,
			],
		];

		foreach ( $test_cases as $case ) {
			$owner_id          = 'user:' . $this->factory()->user->create();
			$this->owner_ids[] = $owner_id;

			// TTL 内の有効ロックを仕込むケース。
			if ( null !== $case['preexisting_lock'] ) {
				$lock                       = $case['preexisting_lock'];
				$lock['created_at']         = time(); // 現在時刻を入れて TTL 内に収める
				add_option(
					VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ),
					$lock,
					'',
					'no'
				);
			}

			$controller = new Booking_Draft_Controller();
			$called     = false;
			$result     = $this->invoke_with_owner_lock(
				$controller,
				$owner_id,
				static function () use ( $case, &$called ) {
					$called = true;
					return $case['callback_return'];
				}
			);

			$this->assertSame(
				$case['expected_called'],
				$called,
				$case['test_condition_name'] . ' / callback 呼び出し回数'
			);
			$this->assertSame(
				$case['expected_result'],
				$result,
				$case['test_condition_name'] . ' / 戻り値'
			);

			// 正常系（既存ロックなし）の場合、callback 終了後はロックが解放されているはず。
			if ( null === $case['preexisting_lock'] ) {
				$this->assertFalse(
					(bool) get_option( VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ), false ),
					$case['test_condition_name'] . ' / 終了後はロックが解放されているはず'
				);
			}

			// 各ケース後のクリーンアップ。
			delete_option( VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ) );
		}
	}

	/**
	 * with_owner_lock が callback 完了後にロックを確実に解放し、
	 * 同一 owner で再度ロックを取得できることを検証する。
	 */
	public function test_with_owner_lock_releases_after_callback(): void {
		$owner_id          = 'user:' . $this->factory()->user->create();
		$this->owner_ids[] = $owner_id;

		$controller = new Booking_Draft_Controller();

		// 1 回目: 正常に callback 実行。
		$first = $this->invoke_with_owner_lock(
			$controller,
			$owner_id,
			static function (): string {
				return 'first';
			}
		);
		$this->assertSame( 'first', $first, '1 回目は正常に実行されるはず' );

		// 2 回目: 解放後なので再度取得できる。
		$second = $this->invoke_with_owner_lock(
			$controller,
			$owner_id,
			static function (): string {
				return 'second';
			}
		);
		$this->assertSame( 'second', $second, '解放後は同一 owner で再度ロック取得できるはず' );
	}

	/**
	 * callback 内で例外が発生してもロックが try-finally で解放されることを検証する。
	 *
	 * - callback 内で例外を throw
	 * - with_owner_lock は例外を再 throw
	 * - その後同一 owner で再度ロックが取得できる（解放されている）
	 */
	public function test_with_owner_lock_releases_on_exception(): void {
		$owner_id          = 'user:' . $this->factory()->user->create();
		$this->owner_ids[] = $owner_id;

		$controller = new Booking_Draft_Controller();

		$caught = null;
		try {
			$this->invoke_with_owner_lock(
				$controller,
				$owner_id,
				static function (): void {
					throw new \RuntimeException( 'boom' );
				}
			);
		} catch ( \RuntimeException $e ) {
			$caught = $e;
		}

		$this->assertNotNull( $caught, 'callback の例外は呼び出し元に伝播するはず' );
		$this->assertSame( 'boom', $caught->getMessage() );

		// 例外発生後も同一 owner で再度ロックが取れる（finally で解放されているはず）。
		$result = $this->invoke_with_owner_lock(
			$controller,
			$owner_id,
			static function (): string {
				return 'after-exception';
			}
		);
		$this->assertSame(
			'after-exception',
			$result,
			'例外発生時も finally で解放されるため、同一 owner で再度ロック取得できるはず'
		);
	}

	/**
	 * acquire_owner_lock を直接叩き、同一 owner のロック保持中は再取得が失敗し、
	 * 別 owner のロックは成功することを検証する。
	 */
	public function test_owner_lock_blocks_concurrent_acquire(): void {
		$owner_a           = 'user:' . $this->factory()->user->create();
		$owner_b           = 'user:' . $this->factory()->user->create();
		$this->owner_ids[] = $owner_a;
		$this->owner_ids[] = $owner_b;

		$controller = new Booking_Draft_Controller();

		// owner_a のロックを取得（保持したまま）。
		$token_a = $this->invoke_acquire_owner_lock( $controller, $owner_a );
		$this->assertIsString( $token_a, 'owner_a の最初の取得は成功するはず' );

		$test_cases = [
			[
				'test_condition_name' => '異常系：同一 owner で保持中は再取得失敗（null）',
				'owner_id'            => $owner_a,
				'expected_null'       => true,
			],
			[
				'test_condition_name' => '正常系：別 owner なら成功（トークンが返る）',
				'owner_id'            => $owner_b,
				'expected_null'       => false,
			],
		];

		$tokens_acquired = [];
		foreach ( $test_cases as $case ) {
			$got = $this->invoke_acquire_owner_lock( $controller, $case['owner_id'] );

			if ( $case['expected_null'] ) {
				$this->assertNull( $got, $case['test_condition_name'] );
			} else {
				$this->assertIsString( $got, $case['test_condition_name'] );
				$tokens_acquired[ $case['owner_id'] ] = $got;
			}
		}

		// 後始末。
		$this->invoke_release_owner_lock( $controller, $owner_a, $token_a );
		foreach ( $tokens_acquired as $owner_id => $token ) {
			$this->invoke_release_owner_lock( $controller, $owner_id, $token );
		}
	}

	/**
	 * 故意に古いロックを仕込み、リトライ中に stale lock が破棄されて再取得が成功することを検証する。
	 *
	 * created_at を OWNER_LOCK_TTL_SECONDS + 1 秒以上前にした状態でロックを仕込み、
	 * with_owner_lock が stale 判定で破棄して取得に成功する挙動を確認する。
	 */
	public function test_owner_lock_recovers_from_stale_lock(): void {
		$test_cases = [
			[
				'test_condition_name' => '正常系（境界値）：created_at が TTL+1 秒前の stale lock は破棄され取得成功',
				'lock_age_offset'     => VKBM_TESTS_OWNER_LOCK_TTL_SECONDS + 1,
				'expected_recovered'  => true,
			],
			[
				'test_condition_name' => '正常系（境界値）：created_at が TTL+60 秒前の stale lock は破棄され取得成功',
				'lock_age_offset'     => VKBM_TESTS_OWNER_LOCK_TTL_SECONDS + 60,
				'expected_recovered'  => true,
			],
			[
				// TTL 超過の閾値は「> TTL」なので TTL 秒以下は stale ではない。
				// テスト実行時間の揺れで時計が 1 秒進む可能性を避けるため、
				// 境界値は「TTL-1 秒前」とし stale 判定にならないことを安定検証する。
				'test_condition_name' => '異常系（境界値）：created_at が TTL-1 秒前なら stale 扱いせず取得失敗（null）',
				'lock_age_offset'     => VKBM_TESTS_OWNER_LOCK_TTL_SECONDS - 1,
				'expected_recovered'  => false,
			],
		];

		foreach ( $test_cases as $case ) {
			$owner_id          = 'user:' . $this->factory()->user->create();
			$this->owner_ids[] = $owner_id;

			// 故意に古い created_at を入れたロックを仕込む。
			add_option(
				VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ),
				[
					'token'      => 'stale-token',
					'created_at' => time() - $case['lock_age_offset'],
				],
				'',
				'no'
			);

			$controller = new Booking_Draft_Controller();
			$called     = false;
			$result     = $this->invoke_with_owner_lock(
				$controller,
				$owner_id,
				static function () use ( &$called ): string {
					$called = true;
					return 'recovered';
				}
			);

			if ( $case['expected_recovered'] ) {
				$this->assertTrue(
					$called,
					$case['test_condition_name'] . ' / stale lock 回収後に callback が実行されるはず'
				);
				$this->assertSame(
					'recovered',
					$result,
					$case['test_condition_name'] . ' / callback の戻り値が返るはず'
				);
				// 終了後はロックが解放されているはず。
				$this->assertFalse(
					(bool) get_option( VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ), false ),
					$case['test_condition_name'] . ' / 終了後はロックが解放されているはず'
				);
			} else {
				$this->assertFalse(
					$called,
					$case['test_condition_name'] . ' / 取得失敗時は callback が呼ばれないはず'
				);
				$this->assertNull(
					$result,
					$case['test_condition_name'] . ' / 取得失敗時は null が返るはず'
				);
				// 仕込んだロック自体は残っているはず（誤って消していないことの確認）。
				$remaining = get_option( VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ), null );
				$this->assertIsArray(
					$remaining,
					$case['test_condition_name'] . ' / 取得失敗時は仕込んだロックは残っているはず'
				);
				$this->assertSame(
					'stale-token',
					(string) ( $remaining['token'] ?? '' ),
					$case['test_condition_name'] . ' / 取得失敗時は仕込んだロックのトークンが残っているはず'
				);
			}

			delete_option( VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id ) );
		}
	}

	/**
	 * release_owner_lock がトークン不一致時にロックを誤って削除しないことを検証する。
	 *
	 * 他リクエスト（プロセス B）が取得したロックをこちら（プロセス A）が誤って解放してしまうと、
	 * クリティカルセクションを侵食しうるため、トークン照合は必須。
	 */
	public function test_release_owner_lock_token_mismatch(): void {
		$test_cases = [
			[
				'test_condition_name' => '異常系：トークン不一致 → 削除されない',
				'stored_token'        => 'real-token-from-other-process',
				'release_token'       => 'wrong-token',
				'expected_removed'    => false,
			],
			[
				'test_condition_name' => '異常系：空文字を渡しても削除されない',
				'stored_token'        => 'real-token',
				'release_token'       => '',
				'expected_removed'    => false,
			],
			[
				'test_condition_name' => '正常系：トークン一致 → 削除される',
				'stored_token'        => 'real-token-match',
				'release_token'       => 'real-token-match',
				'expected_removed'    => true,
			],
		];

		foreach ( $test_cases as $case ) {
			$owner_id          = 'user:' . $this->factory()->user->create();
			$this->owner_ids[] = $owner_id;

			$lock_key = VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id );
			add_option(
				$lock_key,
				[
					'token'      => $case['stored_token'],
					'created_at' => time(),
				],
				'',
				'no'
			);

			$controller = new Booking_Draft_Controller();
			$this->invoke_release_owner_lock( $controller, $owner_id, $case['release_token'] );

			$after = get_option( $lock_key, null );

			if ( $case['expected_removed'] ) {
				$this->assertFalse(
					(bool) $after,
					$case['test_condition_name'] . ' / 一致時はロックが削除されるはず'
				);
			} else {
				$this->assertIsArray(
					$after,
					$case['test_condition_name'] . ' / 不一致時はロックが削除されず残っているはず'
				);
				$this->assertSame(
					$case['stored_token'],
					(string) ( $after['token'] ?? '' ),
					$case['test_condition_name'] . ' / 不一致時は元のトークンがそのまま残っているはず'
				);
			}

			delete_option( $lock_key );
		}
	}

	/**
	 * release_owner_lock が「自分の release コール直前に reclaim された別ロック」を
	 * 誤って削除しないことを検証する（条件付き DELETE / CAS の正当性）。
	 *
	 * シナリオ:
	 * 1. A が acquire_owner_lock で正規にロックを取得
	 * 2. 手動で update_option を叩いて option_value を別ロック値（B 相当）に置換する
	 *    （A の critical section 中に B が TTL 経過判定して reclaim した状況の再現）
	 * 3. A の release_owner_lock を呼ぶ
	 *    - 現在の実装では get_option 時点で値が変わっているので hash_equals は false →
	 *      早期 return パスに乗り、$wpdb->delete は呼ばれず B のロックは残る
	 *    - $wpdb->delete に到達するパスでも、WHERE option_value が B 相当に変わっているため
	 *      0 行返却で B のロックは残る（DB レイヤの CAS）
	 *
	 * いずれの経路でも「他リクエストの新ロックを消し去らない」という安全性が成り立つことを確認する。
	 */
	public function test_release_owner_lock_does_not_delete_reclaimed_lock(): void {
		$test_cases = [
			[
				'test_condition_name' => '異常系：A の release 前に option_value が別ロックに reclaim されていたら DB 上の値は破壊されない',
				// option_value が完全に別ロックに置換された（=hash_equals false パスで止まる）ケース。
				'reclaim_to'          => [
					'token'      => 'reclaimed-by-other',
					'created_at' => 0, // foreach の中で time() を入れる
				],
			],
		];

		foreach ( $test_cases as $case ) {
			$owner_id          = 'user:' . $this->factory()->user->create();
			$this->owner_ids[] = $owner_id;
			$lock_key          = VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id );

			$controller = new Booking_Draft_Controller();

			// 1) 正規に acquire（A がロック取得）。
			$a_token = $this->invoke_acquire_owner_lock( $controller, $owner_id );
			$this->assertIsString( $a_token, 'A の acquire は成功するはず' );

			// 2) 別ロック値で reclaim を仕込む（B 相当の新ロックに置換）。
			$reclaimed                = $case['reclaim_to'];
			$reclaimed['created_at']  = time();
			update_option( $lock_key, $reclaimed );

			// 3) A の release_owner_lock を呼ぶ。
			$this->invoke_release_owner_lock( $controller, $owner_id, $a_token );

			// 4) B のロックがそのまま残っていることを確認する。
			$after = get_option( $lock_key, null );
			$this->assertIsArray(
				$after,
				$case['test_condition_name'] . ' / 競合相手のロックは残っているはず'
			);
			$this->assertSame(
				$reclaimed['token'],
				(string) ( $after['token'] ?? '' ),
				$case['test_condition_name'] . ' / 競合相手のトークンが破壊されていないはず'
			);

			delete_option( $lock_key );
		}
	}

	/**
	 * release_owner_lock の正常系 CAS（自分のロックを正しく削除できる）を検証する。
	 *
	 * acquire → release を素直に通した場合、option が削除されていることを確認する。
	 * release_owner_lock_token_mismatch / does_not_delete_reclaimed_lock が「削除しない」側を
	 * カバーしているので、こちらは「削除する」側の対称テスト。
	 */
	public function test_release_owner_lock_deletes_own_lock(): void {
		$owner_id          = 'user:' . $this->factory()->user->create();
		$this->owner_ids[] = $owner_id;
		$lock_key          = VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id );

		$controller = new Booking_Draft_Controller();

		// 1) acquire（自分のロックを取得）。
		$token = $this->invoke_acquire_owner_lock( $controller, $owner_id );
		$this->assertIsString( $token, '取得は成功するはず' );
		$this->assertIsArray(
			get_option( $lock_key, null ),
			'取得直後はロック option が wp_options に存在するはず'
		);

		// 2) release（自分のロックを CAS で正しく削除）。
		$this->invoke_release_owner_lock( $controller, $owner_id, $token );

		// 3) option が削除されていることを確認する。
		$this->assertFalse(
			(bool) get_option( $lock_key, false ),
			'release 後は自分のロックが原子的に削除されているはず'
		);
	}

	/**
	 * ロック導入後も既存の enforce_draft_quota_per_owner の挙動が壊れていないことを確認する。
	 *
	 * 既存テスト test_enforce_draft_quota_per_owner と同じケースを別ファイル/別メソッドで再走させる役回り。
	 * ロックを噛ませた以外は仕様変更がないため、結果も同じになるはず。
	 */
	public function test_enforce_draft_quota_per_owner_with_lock(): void {
		$test_cases = [
			[
				'test_condition_name' => 'ロック導入後：同一 owner で 10 件作成 → 全件保持',
				'create_count'        => 10,
				'expected_survive'    => range( 0, 9 ),
				'expected_evicted'    => [],
			],
			[
				'test_condition_name' => 'ロック導入後：同一 owner で 11 件作成 → 最古 1 件が evict',
				'create_count'        => 11,
				'expected_survive'    => range( 1, 10 ),
				'expected_evicted'    => [ 0 ],
			],
			[
				'test_condition_name' => 'ロック導入後：同一 owner で 20 件作成 → 直近 10 件のみ残る',
				'create_count'        => 20,
				'expected_survive'    => range( 10, 19 ),
				'expected_evicted'    => range( 0, 9 ),
			],
		];

		foreach ( $test_cases as $case ) {
			$menu_id = $this->create_menu();

			// 他 owner の draft が巻き込まれないことも併せて確認する。
			$other_user_id     = $this->factory()->user->create();
			$this->owner_ids[] = 'user:' . $other_user_id;
			wp_set_current_user( $other_user_id );
			$other_controller = new Booking_Draft_Controller();
			$other_token      = $this->save_draft(
				$other_controller,
				$this->build_payload( $menu_id, '2024-08-15T11:00:00+09:00' )
			);

			$owner_id = $this->factory()->user->create();
			wp_set_current_user( $owner_id );
			$this->owner_ids[] = 'user:' . $owner_id;

			$controller = new Booking_Draft_Controller();
			$tokens     = [];

			for ( $i = 0; $i < $case['create_count']; $i++ ) {
				$tokens[] = $this->save_draft(
					$controller,
					$this->build_payload( $menu_id, sprintf( '2024-09-%02dT10:00:00+09:00', ( $i % 28 ) + 1 ) )
				);
			}

			foreach ( $case['expected_survive'] as $index ) {
				$this->assertNotFalse(
					get_transient( self::TRANSIENT_PREFIX . $tokens[ $index ] ),
					$case['test_condition_name'] . ' / index=' . $index . ' は残っているはず'
				);
			}
			foreach ( $case['expected_evicted'] as $index ) {
				$this->assertFalse(
					get_transient( self::TRANSIENT_PREFIX . $tokens[ $index ] ),
					$case['test_condition_name'] . ' / index=' . $index . ' は evict されているはず'
				);
			}

			$this->assertNotFalse(
				get_transient( self::TRANSIENT_PREFIX . $other_token ),
				$case['test_condition_name'] . ' / 他 owner の既存 draft は残っているはず'
			);

			foreach ( $tokens as $token ) {
				delete_transient( self::TRANSIENT_PREFIX . $token );
			}
			delete_transient( self::TRANSIENT_PREFIX . $other_token );
			$this->tokens = [];
			wp_set_current_user( 0 );
		}
	}

	/**
	 * ロック導入後も delete_draft 時の owner index 縮みが正しく動作することを検証する。
	 *
	 * 既存テスト test_delete_draft_pops_owner_index の回帰確認版。
	 */
	public function test_delete_draft_pops_owner_index_with_lock(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );
		$this->owner_ids[] = 'user:' . $owner_id;

		$controller = new Booking_Draft_Controller();

		$token_a = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-10-01T10:00:00+09:00' ) );
		$token_b = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-10-02T10:00:00+09:00' ) );
		$token_c = $this->save_draft( $controller, $this->build_payload( $menu_id, '2024-10-03T10:00:00+09:00' ) );

		$index_key = VKBM_TESTS_OWNER_INDEX_PREFIX . sha1( 'user:' . $owner_id );

		$index = get_transient( $index_key );
		$this->assertIsArray( $index, '3 件作成後の owner index は配列で取得できるはず' );
		$this->assertCount( 3, $index, '3 件作成後の owner index は 3 エントリ' );

		// 真ん中の token_b を削除する（ロックを介して index が縮むはず）。
		$delete_request = new WP_REST_Request( 'DELETE', '/vkbm/v1/drafts/' . $token_b );
		$delete_request->set_url_params( [ 'token' => $token_b ] );
		$response = $controller->delete_draft( $delete_request );
		$this->assertInstanceOf( WP_REST_Response::class, $response, 'delete_draft は WP_REST_Response を返すはず' );

		$index = get_transient( $index_key );
		$this->assertIsArray( $index, 'delete_draft 後も owner index は配列' );
		$this->assertCount( 2, $index, 'delete_draft 後の owner index は 2 エントリ' );

		$remaining_tokens = array_map(
			static function ( array $entry ): string {
				return (string) ( $entry['token'] ?? '' );
			},
			$index
		);
		$this->assertContains( $token_a, $remaining_tokens );
		$this->assertContains( $token_c, $remaining_tokens );
		$this->assertNotContains( $token_b, $remaining_tokens );

		// 全件削除後は owner index ごと消える。
		foreach ( [ $token_a, $token_c ] as $token ) {
			$delete_request = new WP_REST_Request( 'DELETE', '/vkbm/v1/drafts/' . $token );
			$delete_request->set_url_params( [ 'token' => $token ] );
			$controller->delete_draft( $delete_request );
		}
		$this->assertFalse( get_transient( $index_key ), '全件削除後は owner index transient ごと消えるはず' );
	}

	/**
	 * stale lock 回収パスの ABA 競合対策が機能していることを検証する。
	 *
	 * acquire_owner_lock は stale lock 検出時、`delete_option` + `add_option` ではなく
	 * 「option_value が自分の見た stale 値と一致する場合のみ置換する」条件付き UPDATE
	 * を 1 クエリで実行する。これにより、A が stale を観測した直後に別リクエスト B が
	 * 先に reclaim した場合、A の UPDATE は WHERE 条件不一致で 0 行が返り、ロック取得失敗
	 * となる（B の新ロックを誤って消し去って両者が critical section に入る事故を防ぐ）。
	 *
	 * シミュレーション手順:
	 * 1. stale な created_at を持つロックを仕込む
	 * 2. acquire_owner_lock を呼ぶ前に、別リクエスト B 相当の更新を手動で
	 *    update_option で書き込む（reclaim 済みの状態を作る）
	 * 3. acquire_owner_lock を呼ぶ → $wpdb->update の WHERE が一致せず 0 行 → 取得失敗
	 */
	public function test_acquire_owner_lock_stale_reclaim_loses_to_concurrent(): void {
		$test_cases = [
			[
				'test_condition_name' => '異常系：stale lock 観測後に他リクエストが先に reclaim → 自分の condition UPDATE は 0 行で取得失敗（null）',
				'lock_age_offset'     => VKBM_TESTS_OWNER_LOCK_TTL_SECONDS + 5,
				'concurrent_reclaim'  => true,
				'expected_null'       => true,
			],
			[
				'test_condition_name' => '正常系：stale lock 観測後、誰も先に reclaim していなければ自分の condition UPDATE が成功（トークンが返る）',
				'lock_age_offset'     => VKBM_TESTS_OWNER_LOCK_TTL_SECONDS + 5,
				'concurrent_reclaim'  => false,
				'expected_null'       => false,
			],
		];

		foreach ( $test_cases as $case ) {
			$owner_id          = 'user:' . $this->factory()->user->create();
			$this->owner_ids[] = $owner_id;
			$lock_key          = VKBM_TESTS_OWNER_LOCK_PREFIX . sha1( $owner_id );

			// 1) stale lock を仕込む。
			add_option(
				$lock_key,
				[
					'token'      => 'stale-token',
					'created_at' => time() - $case['lock_age_offset'],
				],
				'',
				'no'
			);

			// 2) 他リクエスト B 相当が先に reclaim している状況を作る（option_value を別値に書き換え）。
			if ( $case['concurrent_reclaim'] ) {
				update_option(
					$lock_key,
					[
						'token'      => 'other-request-token',
						'created_at' => time(),
					]
				);
			}

			// 3) acquire_owner_lock を呼ぶ。stale 観測時の値は古い 'stale-token' のため、
			//    concurrent_reclaim=true の場合は $wpdb->update の WHERE が一致せず 0 行 → null。
			$controller = new Booking_Draft_Controller();
			$got        = $this->invoke_acquire_owner_lock( $controller, $owner_id );

			if ( $case['expected_null'] ) {
				$this->assertNull(
					$got,
					$case['test_condition_name']
				);
				// B が書き込んだロックは消されずに残っていることも併せて確認する。
				$after = get_option( $lock_key, null );
				$this->assertIsArray(
					$after,
					$case['test_condition_name'] . ' / 競合相手のロックは残っているはず'
				);
				$this->assertSame(
					'other-request-token',
					(string) ( $after['token'] ?? '' ),
					$case['test_condition_name'] . ' / 競合相手のロックトークンは破壊されていないはず'
				);
			} else {
				$this->assertIsString(
					$got,
					$case['test_condition_name']
				);
				// 自分のロックが反映されているはず。
				$after = get_option( $lock_key, null );
				$this->assertIsArray( $after, $case['test_condition_name'] );
				$this->assertSame(
					$got,
					(string) ( $after['token'] ?? '' ),
					$case['test_condition_name'] . ' / 自分のロックトークンが書き込まれているはず'
				);

				// 後始末。
				$this->invoke_release_owner_lock( $controller, $owner_id, $got );
			}

			delete_option( $lock_key );
		}
	}

	/**
	 * private メソッド with_owner_lock を Reflection で呼び出すヘルパー。
	 *
	 * @param Booking_Draft_Controller $controller Controller instance.
	 * @param string                   $owner_id   Owner identifier.
	 * @param callable                 $callback   Critical section.
	 * @return mixed
	 */
	private function invoke_with_owner_lock( Booking_Draft_Controller $controller, string $owner_id, callable $callback ) {
		$ref = new \ReflectionClass( $controller );
		$method = $ref->getMethod( 'with_owner_lock' );
		$method->setAccessible( true );
		return $method->invoke( $controller, $owner_id, $callback );
	}

	/**
	 * private メソッド acquire_owner_lock を Reflection で呼び出すヘルパー。
	 *
	 * @param Booking_Draft_Controller $controller Controller instance.
	 * @param string                   $owner_id   Owner identifier.
	 * @return string|null
	 */
	private function invoke_acquire_owner_lock( Booking_Draft_Controller $controller, string $owner_id ): ?string {
		$ref = new \ReflectionClass( $controller );
		$method = $ref->getMethod( 'acquire_owner_lock' );
		$method->setAccessible( true );
		$result = $method->invoke( $controller, $owner_id );
		return null === $result ? null : (string) $result;
	}

	/**
	 * private メソッド release_owner_lock を Reflection で呼び出すヘルパー。
	 *
	 * @param Booking_Draft_Controller $controller Controller instance.
	 * @param string                   $owner_id   Owner identifier.
	 * @param string                   $lock_token Lock token from acquire_owner_lock().
	 * @return void
	 */
	private function invoke_release_owner_lock( Booking_Draft_Controller $controller, string $owner_id, string $lock_token ): void {
		$ref = new \ReflectionClass( $controller );
		$method = $ref->getMethod( 'release_owner_lock' );
		$method->setAccessible( true );
		$method->invoke( $controller, $owner_id, $lock_token );
	}

	private function create_menu(): int {
		return (int) $this->factory()->post->create(
			[
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			]
		);
	}

	/**
	 * リソース（スタッフ・客室）を作成する。
	 *
	 * @param string $post_status 投稿の状態。
	 * @return int 投稿 ID。
	 */
	private function create_resource( string $post_status = 'publish' ): int {
		return (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => $post_status,
			)
		);
	}

	/**
	 * 業種プリセットと指名機能の設定を保存し、関連するキャッシュを空にする。
	 *
	 * @param string $industry_preset 業種プリセットのキー。
	 * @param bool   $staff_enabled   指名機能を使うか。
	 */
	private function apply_site_settings( string $industry_preset, bool $staff_enabled ): void {
		$settings                    = ( new Settings_Repository() )->get_settings();
		$settings['industry_preset']       = $industry_preset;
		$settings['staff_enabled']         = $staff_enabled;
		$settings['slot_capacity_enabled'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Industry_Presets::clear_cache();
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * 保存されている予約の下書き（一時保存）の件数を数える。
	 *
	 * @return int 件数。
	 */
	private function count_draft_transients(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::TRANSIENT_PREFIX ) . '%'
			)
		);
	}

	/**
	 * 予約メニュー・担当の ID の検証に使う投稿一式を作る。
	 *
	 * @return array<string, int> 投稿 ID の一覧。
	 */
	private function create_reference_fixtures(): array {
		$staff_id = $this->create_resource();
		$tour_id  = $this->create_menu();
		foreach (
			array(
				'_vkbm_staff_ids'             => array( $staff_id ),
				'_vkbm_max_capacity'          => 8,
				'_vkbm_base_price'            => 30000,
				'_vkbm_price_unit'            => 'per_booking',
				'_vkbm_extra_guest_enabled'   => '1',
				'_vkbm_included_guests'       => 4,
				'_vkbm_allow_multiple_guests' => true,
				'_vkbm_price_tiers'           => array(
					array(
						'label' => '大人',
						'price' => 3000,
					),
					array(
						'label' => '子供',
						'price' => 1500,
					),
				),
			) as $key => $value
		) {
			update_post_meta( $tour_id, $key, $value );
		}

		$menu_selected = $this->create_menu();
		update_post_meta( $menu_selected, '_vkbm_staff_ids', array( $staff_id ) );
		update_post_meta( $menu_selected, '_vkbm_base_price', 3000 );

		$menu_no_nomination = $this->create_menu();
		update_post_meta( $menu_no_nomination, '_vkbm_disable_nomination', true );

		$menu_any = $this->create_menu();
		update_post_meta( $menu_any, '_vkbm_base_price', 3000 );

		return array(
			'staff'              => $staff_id,
			'other_staff'        => $this->create_resource(),
			'draft_staff'        => $this->create_resource( 'draft' ),
			'menu_any'           => $menu_any,
			'menu_selected'      => $menu_selected,
			'menu_no_nomination' => $menu_no_nomination,
			'menu_tour'          => $tour_id,
			'menu_draft'         => (int) $this->factory()->post->create(
				array(
					'post_type'   => Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'draft',
				)
			),
			'menu_private'       => (int) $this->factory()->post->create(
				array(
					'post_type'   => Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'private',
				)
			),
			'booking_post'       => (int) $this->factory()->post->create(
				array(
					'post_type'   => Booking_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			),
			'page'               => (int) $this->factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
				)
			),
			'missing'            => 99999999,
		);
	}

	/**
	 * save_draft: 予約メニュー・担当の ID が、該当する投稿タイプで公開中であることを検証する。
	 *
	 * 予約メニューではない投稿・存在しない ID・公開されていないメニュー・担当ではない投稿・公開されていない担当・
	 * そのメニューの担当ではないスタッフを拒否し、正規の予約（おまかせ・指名あり・指名を使わないメニュー・ツアー）は
	 * これまでどおり保存できる。非公開のメニューは、予約の管理権限のあるログイン中の利用者だけが保存できる。
	 */
	public function test_save_draft_validates_menu_and_resource_ids(): void {
		$is_free = Pro_Upsell::is_free_edition();
		$fx      = $this->create_reference_fixtures();

		$test_cases = array(
			array(
				'test_condition_name' => '公開中の予約メニュー・おまかせ（resource_id=0）の会員 => 保存できる',
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'payload'             => array(
					'menu_id'     => $fx['menu_any'],
					'resource_id' => 0,
				),
				'expected'            => 'ok',
			),
			array(
				'test_condition_name' => '公開中の予約メニュー・おまかせの未ログイン => 保存できる',
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'     => $fx['menu_any'],
					'resource_id' => 0,
				),
				'expected'            => 'ok',
			),
			array(
				'test_condition_name' => '担当の指定がないメニューで、公開中のスタッフを指名 => 担当がいないので invalid_resource（#1144）',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'            => $fx['menu_any'],
					'resource_id'        => $fx['other_staff'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'invalid_resource',
			),
			array(
				'test_condition_name' => '担当を個別選択したメニューで、選んだスタッフを指名 => 保存できる',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'            => $fx['menu_selected'],
					'resource_id'        => $fx['staff'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'ok',
			),
			array(
				'test_condition_name' => '指名を使わないメニューは resource_id がおまかせ（0）に直される => 保存できる',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'     => $fx['menu_no_nomination'],
					'resource_id' => $fx['booking_post'],
				),
				'expected'            => 'ok',
			),
			array(
				'test_condition_name' => 'アクティビティ・ツアー（1ツアーあたり・料金区分あり） => 保存できる',
				'pro_only'            => true,
				'site'                => array( 'activity', false ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'     => $fx['menu_tour'],
					'resource_id' => 0,
					'guest_tiers' => array( 4, 1 ),
				),
				'expected'            => 'ok',
			),
			array(
				'test_condition_name' => 'menu_id が予約の投稿の ID => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array( 'menu_id' => $fx['booking_post'] ),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が固定ページの ID => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array( 'menu_id' => $fx['page'] ),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が存在しない ID => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array( 'menu_id' => $fx['missing'] ),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が下書きの予約メニュー（未ログイン） => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array( 'menu_id' => $fx['menu_draft'] ),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が非公開の予約メニュー（未ログイン） => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array( 'menu_id' => $fx['menu_private'] ),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が非公開の予約メニュー（権限のない会員） => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'payload'             => array( 'menu_id' => $fx['menu_private'] ),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が非公開の予約メニュー（予約の管理権限のある利用者） => 保存できる（従来どおり）',
				'site'                => array( 'custom', true ),
				'user'                => 'manager',
				'payload'             => array( 'menu_id' => $fx['menu_private'] ),
				'expected'            => 'ok',
			),
			array(
				'test_condition_name' => 'resource_id が予約の投稿の ID => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'            => $fx['menu_any'],
					'resource_id'        => $fx['booking_post'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'invalid_resource',
			),
			array(
				'test_condition_name' => 'resource_id が固定ページの ID => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'     => $fx['menu_any'],
					'resource_id' => $fx['page'],
				),
				'expected'            => 'invalid_resource',
			),
			array(
				'test_condition_name' => 'resource_id が存在しない ID => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'     => $fx['menu_any'],
					'resource_id' => $fx['missing'],
				),
				'expected'            => 'invalid_resource',
			),
			array(
				'test_condition_name' => 'resource_id が下書きのスタッフ => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'            => $fx['menu_any'],
					'resource_id'        => $fx['draft_staff'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'invalid_resource',
			),
			array(
				'test_condition_name' => 'resource_id がそのメニューの担当ではない公開中のスタッフ => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'guest',
				'payload'             => array(
					'menu_id'            => $fx['menu_selected'],
					'resource_id'        => $fx['other_staff'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'invalid_resource',
			),
		);

		$expected_messages = array(
			'invalid_menu_id'  => __( 'Menu ID is invalid.', 'vk-booking-manager' ),
			'invalid_resource' => __( 'The selected staff member cannot be assigned to this service menu.', 'vk-booking-manager' ),
		);

		foreach ( $test_cases as $case ) {
			if ( $is_free && ! empty( $case['pro_only'] ) ) {
				continue;
			}

			// サイト設定とログイン状態をケースに合わせる。
			$this->apply_site_settings( $case['site'][0], $case['site'][1] );
			$user_id = 0;
			if ( 'member' === $case['user'] ) {
				$user_id = $this->factory()->user->create();
			} elseif ( 'manager' === $case['user'] ) {
				$user_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
				get_user_by( 'id', $user_id )->add_cap( Capabilities::MANAGE_RESERVATIONS );
			}
			wp_set_current_user( $user_id );
			if ( $user_id > 0 ) {
				$this->owner_ids[] = 'user:' . $user_id;
			}

			$controller = new Booking_Draft_Controller();
			$before     = $this->count_draft_transients();
			$result     = $this->save_draft_raw(
				$controller,
				array_merge( $this->build_payload( $fx['menu_any'], '2026-11-15T10:00:00+09:00' ), $case['payload'] )
			);

			if ( 'ok' === $case['expected'] ) {
				$this->assertInstanceOf( WP_REST_Response::class, $result, $case['test_condition_name'] );
				$token          = (string) $result->get_data()['token'];
				$this->tokens[] = $token;
				$stored         = get_transient( self::TRANSIENT_PREFIX . $token );
				$this->assertIsArray( $stored, $case['test_condition_name'] . '（下書きを保存）' );
				$this->assertSame( (int) $case['payload']['menu_id'], $stored['menu_id'], $case['test_condition_name'] . '（保存された menu_id）' );
				continue;
			}

			$this->assertInstanceOf( WP_Error::class, $result, $case['test_condition_name'] );
			$this->assertSame( $case['expected'], $result->get_error_code(), $case['test_condition_name'] );
			$this->assertSame( $expected_messages[ $case['expected'] ], $result->get_error_message(), $case['test_condition_name'] . '（既存の文言）' );
			$this->assertSame( $before, $this->count_draft_transients(), $case['test_condition_name'] . '（下書きを保存しない）' );
		}
	}

	/**
	 * get_draft: 保存済みの下書きのメニュー・担当が、今も予約できる投稿でなければエラーを返す。
	 *
	 * 保存処理を通さずに直接置いた下書きを読み出して確かめる。
	 * 正規の下書きは、これまでどおり読み出せる。
	 */
	public function test_get_draft_validates_menu_and_resource_ids(): void {
		$is_free = Pro_Upsell::is_free_edition();
		$fx      = $this->create_reference_fixtures();
		update_post_meta( $fx['staff'], Staff_Editor::META_NOMINATION_FEE, 1000 );
		update_post_meta( $fx['menu_draft'], '_vkbm_base_price', 8888 );

		$test_cases = array(
			array(
				'test_condition_name' => '公開中の予約メニュー・おまかせ => 基本料金を返す',
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'     => $fx['menu_any'],
					'resource_id' => 0,
				),
				'expected'            => 'ok',
				'expected_price'      => 3000,
				'expected_fee'        => 0,
			),
			array(
				'test_condition_name' => '公開中の予約メニュー・指名あり => 基本料金と指名料を返す',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'            => $fx['menu_selected'],
					'resource_id'        => $fx['staff'],
					'is_staff_preferred' => true,
					'nomination_fee'     => 1000,
				),
				'expected'            => 'ok',
				'expected_price'      => 3000,
				'expected_fee'        => 1000,
			),
			array(
				'test_condition_name' => '非公開の予約メニュー（予約の管理権限のある利用者） => 従来どおり読み出せる',
				'site'                => array( 'custom', true ),
				'user'                => 'manager',
				'draft'               => array(
					'menu_id'     => $fx['menu_draft'],
					'resource_id' => 0,
				),
				'expected'            => 'ok',
				'expected_price'      => 8888,
				'expected_fee'        => 0,
			),
			array(
				'test_condition_name' => 'menu_id が予約の投稿の ID => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'     => $fx['booking_post'],
					'resource_id' => 0,
				),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が公開されていない予約メニュー（権限のない会員） => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'     => $fx['menu_draft'],
					'resource_id' => 0,
				),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'menu_id が存在しない ID => invalid_menu_id',
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'     => $fx['missing'],
					'resource_id' => 0,
				),
				'expected'            => 'invalid_menu_id',
			),
			array(
				'test_condition_name' => 'resource_id が予約の投稿の ID => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'            => $fx['menu_any'],
					'resource_id'        => $fx['booking_post'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'invalid_resource',
			),
			array(
				'test_condition_name' => 'resource_id がそのメニューの担当ではないスタッフ => invalid_resource',
				'pro_only'            => true,
				'site'                => array( 'custom', true ),
				'user'                => 'member',
				'draft'               => array(
					'menu_id'            => $fx['menu_selected'],
					'resource_id'        => $fx['other_staff'],
					'is_staff_preferred' => true,
				),
				'expected'            => 'invalid_resource',
			),
		);

		foreach ( $test_cases as $case ) {
			if ( $is_free && ! empty( $case['pro_only'] ) ) {
				continue;
			}

			$this->apply_site_settings( $case['site'][0], $case['site'][1] );
			if ( 'manager' === $case['user'] ) {
				$user_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
				get_user_by( 'id', $user_id )->add_cap( Capabilities::MANAGE_RESERVATIONS );
			} else {
				$user_id = $this->factory()->user->create();
			}
			wp_set_current_user( $user_id );

			// 保存処理を通さずに、下書きを直接置く。
			$token          = 'legacy' . strtolower( wp_generate_password( 10, false, false ) );
			$this->tokens[] = $token;
			set_transient(
				self::TRANSIENT_PREFIX . $token,
				array_merge(
					array(
						'guests'        => 1,
						'guest_tiers'   => array(),
						'slot'          => array(
							'slot_id'  => 'slot-1',
							'start_at' => '2026-11-15T10:00:00+09:00',
							'end_at'   => '2026-11-15T10:30:00+09:00',
						),
						'owner_user_id' => $user_id,
					),
					$case['draft']
				),
				1800
			);

			$result = ( new Booking_Draft_Controller() )->get_draft( $this->build_get_request( $token ) );

			if ( 'ok' === $case['expected'] ) {
				$this->assertInstanceOf( WP_REST_Response::class, $result, $case['test_condition_name'] );
				$data = $result->get_data();
				$this->assertSame( $case['expected_price'], (int) ( $data['menu_price'] ?? -1 ), $case['test_condition_name'] . '（基本料金）' );
				$this->assertSame( $case['expected_fee'], (int) ( $data['nomination_fee'] ?? -1 ), $case['test_condition_name'] . '（指名料）' );
				continue;
			}

			$this->assertInstanceOf( WP_Error::class, $result, $case['test_condition_name'] );
			$this->assertSame( $case['expected'], $result->get_error_code(), $case['test_condition_name'] );
		}
	}

	/**
	 * 利用者名のモード・権限に応じた一時保存を検証する。
	 */
	public function test_save_draft_attendee_name(): void {
		$menu_id    = $this->create_menu();
		$repository = new Settings_Repository();
		$user_id    = $this->factory()->user->create();
		wp_set_current_user( $user_id );
		$this->owner_ids[] = 'user:' . $user_id;

		$test_cases = [
			[
				'test_condition_name' => '任意・値あり => 保存する',
				'mode'                => 'optional',
				'value'               => '  花子  ',
				'manager'             => false,
				'expected'            => '花子',
				'error'               => '',
			],
			[
				'test_condition_name' => '任意・空 => 空で保存する',
				'mode'                => 'optional',
				'value'               => '',
				'manager'             => false,
				'expected'            => '',
				'error'               => '',
			],
			[
				'test_condition_name' => '無効・値あり => 保存しない',
				'mode'                => 'disabled',
				'value'               => '送信値',
				'manager'             => false,
				'expected'            => '',
				'error'               => '',
			],
			[
				'test_condition_name' => '必須・会員・空 => 空で一時保存する',
				'mode'                => 'required',
				'value'               => '',
				'manager'             => false,
				'expected'            => '',
				'error'               => '',
			],
			[
				'test_condition_name' => '必須・代理予約・空 => 空で保存する',
				'mode'                => 'required',
				'value'               => '',
				'manager'             => true,
				'expected'            => '',
				'error'               => '',
			],
		];

		foreach ( $test_cases as $case ) {
			$settings                               = $repository->get_settings();
			$settings['booking_attendee_name_mode'] = $case['mode'];
			update_option( Settings_Repository::OPTION_KEY, $settings );
			if ( $case['manager'] ) {
				get_userdata( $user_id )->add_cap( \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS );
			} else {
				get_userdata( $user_id )->remove_cap( \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS );
			}
			wp_set_current_user( 0 );
			wp_set_current_user( $user_id );
			$payload                  = $this->build_payload( $menu_id, '2026-11-01T10:00:00+09:00' );
			$payload['attendee_name'] = $case['value'];
			$result                   = $this->save_draft_raw( new Booking_Draft_Controller( $repository ), $payload );
			if ( '' !== $case['error'] ) {
				$this->assertInstanceOf( WP_Error::class, $result, $case['test_condition_name'] );
				$this->assertSame( $case['error'], $result->get_error_code(), $case['test_condition_name'] );
				continue;
			}
			$this->assertInstanceOf( WP_REST_Response::class, $result, $case['test_condition_name'] . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() : '' ) );
			$token          = (string) $result->get_data()['token'];
			$this->tokens[] = $token;
			$this->assertSame( $case['expected'], get_transient( self::TRANSIENT_PREFIX . $token )['attendee_name'], $case['test_condition_name'] );
		}
	}

	/**
	 * save_draft → get_draft で slot.min_capacity / slot.booked_guests が伝搬・サニタイズされることを検証する。
	 *
	 * 確定画面の催行注記（未達時のみ表示）はこの2値に依存するため、保存・取得の往復で
	 * 値が落ちず、かつ負値・不正値が0へ丸められることを担保する（実機FAIL(B)の回帰防止）。
	 *
	 * @group min-capacity
	 */
	public function test_save_draft_propagates_min_capacity(): void {
		$menu_id  = $this->create_menu();
		$owner_id = $this->factory()->user->create();
		wp_set_current_user( $owner_id );

		$controller = new Booking_Draft_Controller();

		$test_cases = [
			[
				'test_condition_name' => '最小催行人数3・合計予約1名 => そのまま伝搬（正常系：未達枠）',
				'slot_min'            => 3,
				'slot_booked'         => 1,
				'expected_min'        => 3,
				'expected_booked'     => 1,
			],
			[
				'test_condition_name' => '最小催行人数0（制約なし）・合計予約2名 => そのまま伝搬（正常系：制約なし）',
				'slot_min'            => 0,
				'slot_booked'         => 2,
				'expected_min'        => 0,
				'expected_booked'     => 2,
			],
			[
				'test_condition_name' => '負値（-5 / -3）=> 0へ丸める（異常系：防御的サニタイズ）',
				'slot_min'            => -5,
				'slot_booked'         => -3,
				'expected_min'        => 0,
				'expected_booked'     => 0,
			],
		];

		foreach ( $test_cases as $case ) {
			$payload                          = $this->build_payload( $menu_id, '2024-07-01T10:00:00+09:00' );
			$payload['slot']['min_capacity']  = $case['slot_min'];
			$payload['slot']['booked_guests'] = $case['slot_booked'];

			$token    = $this->save_draft( $controller, $payload );
			$response = $controller->get_draft( $this->build_get_request( $token ) );
			$this->assertInstanceOf( WP_REST_Response::class, $response, $case['test_condition_name'] );

			$data = $response->get_data();
			$this->assertSame( $case['expected_min'], (int) $data['slot']['min_capacity'], $case['test_condition_name'] );
			$this->assertSame( $case['expected_booked'], (int) $data['slot']['booked_guests'], $case['test_condition_name'] );
		}
	}

	/**
	 * save_draft: meta.timezone をサイトのタイムゾーンで上書きすることを検証する。
	 */
	public function test_save_draft_overwrites_timezone_with_site_timezone(): void {
		$menu_id                      = $this->create_menu();
		$payload                      = $this->build_payload( $menu_id, '2026-10-05T10:00:00+09:00' );
		$payload['meta']['timezone'] = 'America/New_York';

		$token  = $this->save_draft( new Booking_Draft_Controller(), $payload );
		$stored = get_transient( self::TRANSIENT_PREFIX . $token );

		$this->assertIsArray( $stored, '下書きが保存されるべき' );
		$this->assertSame( wp_timezone()->getName(), $stored['meta']['timezone'] ?? null, 'meta.timezone はサイト設定で上書きされるべき' );
	}

	/**
	 * 下書き保存用の基本ペイロードを組み立てる。
	 *
	 * @param int    $menu_id サービスメニュー ID。
	 * @param string $start_at 開始日時。
	 * @return array<string, mixed> 下書き保存用ペイロード。
	 */
	private function build_payload( int $menu_id, string $start_at ): array {
		$date = substr( $start_at, 0, 10 );

		return [
			'menu_id' => $menu_id,
			'date'    => $date,
			'slot'    => [
				'slot_id'   => 'slot-1',
				'start_at'  => $start_at,
				'end_at'    => $date . 'T10:30:00+09:00',
			],
			'meta'    => [
				'timezone' => 'Asia/Tokyo',
			],
		];
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	private function save_draft_raw( Booking_Draft_Controller $controller, array $payload ) {
		$request = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $payload ) );

		return $controller->save_draft( $request );
	}

	private function save_draft( Booking_Draft_Controller $controller, array $payload ): string {
		$request  = new WP_REST_Request( 'POST', '/vkbm/v1/drafts' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $payload ) );

		$response = $controller->save_draft( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );

		$data  = $response->get_data();
		$token = isset( $data['token'] ) ? (string) $data['token'] : '';
		$this->assertNotSame( '', $token );
		$this->tokens[] = $token;

		return $token;
	}

	private function build_get_request( string $token ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/vkbm/v1/drafts/' . $token );
		$request->set_url_params(
			[
				'token' => $token,
			]
		);

		return $request;
	}
}
