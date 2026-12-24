<?php
/**
 * 設定画面の「サービスメニュー詳細ページの表示方法」の注意文の表示条件（#635）のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Admin;

use VKBookingManager\Admin\Provider_Settings_Page;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

/**
 * 予約ページURLが使えないときの注意文が、「予約ブロック内で表示」を選んでいるときだけ見えることを検証する。
 *
 * @group admin
 */
class Provider_Settings_Page_Detail_Display_Mode_Notice_Test extends WP_UnitTestCase {

	/**
	 * 予約ブロックが本文にない場合の注意文と、表示方法に応じた hidden 状態を検証する。
	 */
	public function test_render_page_block_missing_notice(): void {
		$without_block_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$with_block_id    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			)
		);
		$test_cases       = array(
			array(
				'test_condition_name' => 'ブロック表示・本文にブロックなし => 注意文を表示',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_id'              => $without_block_id,
				),
				'expected_exists'     => true,
				'expected_hidden'     => false,
			),
			array(
				'test_condition_name' => 'ブロック表示・本文にブロックあり => 注意文なし',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_id'              => $with_block_id,
				),
				'expected_exists'     => false,
				'expected_hidden'     => false,
			),
			array(
				'test_condition_name' => '個別ページ表示・本文にブロックなし => 注意文を隠す',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'template',
					'reservation_page_id'              => $without_block_id,
				),
				'expected_exists'     => true,
				'expected_hidden'     => true,
			),
			array(
				'test_condition_name' => '投稿を特定できない => 注意文なし',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_url'             => home_url( '/nonexistent-booking-page/' ),
				),
				'expected_exists'     => false,
				'expected_hidden'     => false,
			),
		);

		foreach ( $test_cases as $case ) {
			update_option( Settings_Repository::OPTION_KEY, $case['settings'] );
			$_GET = array( 'tab' => 'system' );
			ob_start();
			$page = new Provider_Settings_Page( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );
			$page->render_page();
			$html = (string) ob_get_clean();
			$_GET = array();

			$exists = 1 === preg_match( '/<p class="description vkbm-detail-display-mode-notice" id="vkbm-service-menu-detail-display-mode-block-missing-notice"([^>]*)>/', $html, $matches );
			$this->assertSame( $case['expected_exists'], $exists, $case['test_condition_name'] );
			if ( true === $exists ) {
				$this->assertSame( $case['expected_hidden'], (bool) preg_match( '/\bhidden\b/', $matches[1] ), $case['test_condition_name'] );
			}
			$expected_description = 'vkbm-service-menu-detail-display-mode-help' . ( $exists && ! $case['expected_hidden'] ? ' vkbm-service-menu-detail-display-mode-block-missing-notice' : '' );
			$this->assertStringContainsString( 'aria-describedby="' . $expected_description . '"', $html, $case['test_condition_name'] );
			$this->assertStringContainsString( 'id="vkbm-service-menu-detail-display-mode-live"', $html, $case['test_condition_name'] );
		}
	}

	/**
	 * 管理者でログインする。
	 */
	protected function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * 保存済みの設定とクエリ文字列を掃除する。
	 */
	protected function tearDown(): void {
		delete_option( Settings_Repository::OPTION_KEY );
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * システムタブを描画し、注意文の有無・hidden の有無・導線を検証する。
	 */
	public function test_render_page(): void {
		$published_page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$trash_page_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
			)
		);

		$test_cases = array(
			array(
				'test_condition_name'    => 'block 選択・公開中の固定ページを選択 => 注意文なし（#1050）',
				'settings'               => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_id'              => $published_page_id,
				),
				'expected_exists'        => false,
				'expected_hidden'        => false,
				'expected_block_missing' => true,
			),
			array(
				'test_condition_name' => 'block 選択・ゴミ箱の固定ページを選択 => 注意文を表示（URL が残っていてもフォールバックしない）',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_id'              => $trash_page_id,
					'reservation_page_url'             => home_url( '/booking/' ),
				),
				'expected_exists'     => true,
				'expected_hidden'     => false,
			),
			array(
				'test_condition_name' => 'block 選択・予約ページURL未設定 => 注意文を表示（hidden なし）',
				'settings'            => array( 'service_menu_detail_display_mode' => 'block' ),
				'expected_exists'     => true,
				'expected_hidden'     => false,
			),
			array(
				'test_condition_name' => 'template 選択・予約ページURL未設定 => 注意文は出すが隠す（切り替えで表示）',
				'settings'            => array( 'service_menu_detail_display_mode' => 'template' ),
				'expected_exists'     => true,
				'expected_hidden'     => true,
			),
			array(
				'test_condition_name' => 'block 選択・予約ページURLが自サイト外 => 注意文を表示',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_url'             => 'https://other.example.org/booking/',
				),
				'expected_exists'     => true,
				'expected_hidden'     => false,
			),
			array(
				'test_condition_name' => 'block 選択・予約ページURLが自サイト => 注意文なし',
				'settings'            => array(
					'service_menu_detail_display_mode' => 'block',
					'reservation_page_url'             => home_url( '/booking/' ),
				),
				'expected_exists'     => false,
				'expected_hidden'     => false,
			),
		);

		foreach ( $test_cases as $case ) {
			update_option( Settings_Repository::OPTION_KEY, $case['settings'] );
			$page = new Provider_Settings_Page( new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() ) );

			$_GET = array( 'tab' => 'system' );
			ob_start();
			$page->render_page();
			$html = (string) ob_get_clean();
			$_GET = array();

			$exists = 1 === preg_match( '/<p class="description vkbm-detail-display-mode-notice" id="vkbm-service-menu-detail-display-mode-notice"([^>]*)>/', $html, $matches );
			$this->assertSame( $case['expected_exists'], $exists, $case['test_condition_name'] );

			if ( true === $exists ) {
				$this->assertSame( $case['expected_hidden'], (bool) preg_match( '/\bhidden\b/', $matches[1] ), $case['test_condition_name'] . '（hidden）' );
				$this->assertStringContainsString( 'href="#vkbm-reservation-page-url"', $html, $case['test_condition_name'] . '（予約ページURL欄への導線）' );
			}
			$expected_description = 'vkbm-service-menu-detail-display-mode-help';
			if ( $exists && ! $case['expected_hidden'] ) {
				$expected_description .= ' vkbm-service-menu-detail-display-mode-notice';
			} elseif ( ! empty( $case['expected_block_missing'] ) ) {
				$expected_description .= ' vkbm-service-menu-detail-display-mode-block-missing-notice';
			}
			$this->assertStringContainsString( 'aria-describedby="' . $expected_description . '"', $html, $case['test_condition_name'] );
		}
	}
}
