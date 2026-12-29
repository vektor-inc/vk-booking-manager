<?php
/**
 * プラグイン一覧の「AI 連携」リンクのテスト。
 *
 * 無料版のビルドは tests/phpunit/integrations/ai-connector を除くため、ここに置いている。
 *
 * @package VKBookingManager
 */

namespace VKBookingManager\Tests\Admin;

use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Capabilities\Capabilities;
use WP_UnitTestCase;

/**
 * プラグイン一覧の操作リンク。
 *
 * @group ai-connector
 */
class Ai_Connector_Action_Link_Test extends WP_UnitTestCase {

	/**
	 * AI 連携のオンオフを保存する option 名（Ai_Connector は無料版に無いため参照しない）。
	 */
	private const ENABLED_OPTION = 'vkbm_ai_connector_enabled';

	/**
	 * テストの前にロケールを英語にする。
	 */
	public function set_up(): void {
		parent::set_up();
		switch_to_locale( 'en_US' );
	}

	/**
	 * ロケールを戻す。
	 */
	public function tear_down(): void {
		restore_previous_locale();
		parent::tear_down();
	}

	/**
	 * エディション・権限・オンオフごとに、リンクの有無と並び順を確かめる。
	 */
	public function test_add_action_link(): void {
		// 無料版の実行では、どの条件でも表示されないことを期待する。
		$is_pro   = ! Pro_Upsell::is_free_edition();
		$link     = '<a href="' . esc_url( admin_url( 'admin.php?page=vkbm-provider-settings&tab=ai-connector' ) ) . '">AI integration</a>';
		$existing = array( 'deactivate' => '<a href="#">Deactivate</a>' );

		$test_cases = array(
			array(
				'test_condition_name' => '権限あり・設定が未保存 => Pro 版だけ先頭に表示',
				'can_manage'          => true,
				'setting'             => null,
				'expected'            => $is_pro,
			),
			array(
				'test_condition_name' => '権限あり・AI 連携オフ => Pro 版だけ先頭に表示',
				'can_manage'          => true,
				'setting'             => '0',
				'expected'            => $is_pro,
			),
			array(
				'test_condition_name' => '権限あり・AI 連携オン => Pro 版だけ先頭に表示',
				'can_manage'          => true,
				'setting'             => '1',
				'expected'            => $is_pro,
			),
			array(
				'test_condition_name' => '権限なし => 表示しない',
				'can_manage'          => false,
				'setting'             => '1',
				'expected'            => false,
			),
		);

		foreach ( $test_cases as $case ) {
			// 権限の有無だけが違う利用者を用意する。
			$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
			if ( $case['can_manage'] ) {
				$user->add_cap( Capabilities::MANAGE_PROVIDER_SETTINGS );
			}
			wp_set_current_user( $user->ID );

			delete_option( self::ENABLED_OPTION );
			if ( null !== $case['setting'] ) {
				update_option( self::ENABLED_OPTION, $case['setting'] );
			}

			// プラグインが読み込み時に登録したフィルターを通して確かめる。
			$links = apply_filters( 'plugin_action_links_' . plugin_basename( VKBM_PLUGIN_FILE ), $existing ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress 本体のフック。

			$this->assertSame( $case['expected'], reset( $links ) === $link, $case['test_condition_name'] );
			$this->assertSame( $case['expected'], in_array( $link, $links, true ), $case['test_condition_name'] );
			$this->assertSame( $existing['deactivate'], $links['deactivate'], $case['test_condition_name'] );
		}
	}
}
