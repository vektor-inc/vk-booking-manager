<?php
/**
 * 予約ブロックの初期 body クラスのテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Blocks;

use VKBookingManager\Auth\Auth_Shortcodes;
use VKBookingManager\Blocks\Reservation_Block;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\ProviderSettings\Settings_Service;
use WP_UnitTestCase;

/**
 * Reservation_Block::filter_body_view_class() のテスト。
 *
 * @group blocks
 */
class Reservation_Block_Body_View_Class_Test extends WP_UnitTestCase {
	/**
	 * テスト前の GET パラメータ。
	 *
	 * @var array<string, mixed>
	 */
	private array $get_backup = array();

	/**
	 * GET パラメータを退避する。
	 */
	protected function setUp(): void {
		parent::setUp();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- テスト前の GET 値を退避する。
		$this->get_backup = $_GET;
		$_GET             = array();
	}

	/**
	 * GET パラメータを復元する。
	 */
	protected function tearDown(): void {
		$_GET = $this->get_backup;
		parent::tearDown();
	}

	/**
	 * 初期 body クラスを URL と投稿本文ごとに確認する。
	 */
	public function test_filter_body_view_class(): void {
		$service = new Settings_Service( new Settings_Repository(), new Settings_Sanitizer() );
		$block   = new Reservation_Block( new Auth_Shortcodes( $service ) );
		$booking = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:vk-booking-manager/reservation /-->',
			)
		);
		$plain   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<p>other</p>',
			)
		);
		$cases   = array(
			array(
				'post'     => $booking,
				'query'    => array(
					'menu_id'   => '12',
					'vkbm_view' => 'detail',
				),
				'expected' => array( 'existing', 'vkbm-view-detail' ),
			),
			array(
				'post'     => $booking,
				'query'    => array(
					'menu_id'   => '12',
					'vkbm_view' => 'detail',
				),
				'mode'     => 'template',
				'expected' => array( 'existing', 'vkbm-view-booking' ),
			),
			array(
				'post'     => $booking,
				'query'    => array(
					'menu_id'   => '12',
					'vkbm_view' => 'detail',
				),
				'url'      => '',
				'expected' => array( 'existing', 'vkbm-view-booking' ),
			),
			array(
				'post'     => $booking,
				'query'    => array( 'menu_id' => '12' ),
				'expected' => array( 'existing', 'vkbm-view-booking' ),
			),
			array(
				'post'     => $booking,
				'query'    => array(
					'menu_id'   => '0',
					'vkbm_view' => 'detail',
				),
				'expected' => array( 'existing' ),
			),
			array(
				'post'     => $booking,
				'query'    => array( 'menu_id' => '-2' ),
				'expected' => array( 'existing' ),
			),
			array(
				'post'     => $booking,
				'query'    => array( 'menu_id' => array( '12' ) ),
				'expected' => array( 'existing' ),
			),
			array(
				'post'     => $booking,
				'query'    => array(
					'menu_id'   => '12',
					'vkbm_view' => array( 'detail' ),
				),
				'expected' => array( 'existing', 'vkbm-view-booking' ),
			),
			array(
				'post'     => $booking,
				'query'    => array(),
				'expected' => array( 'existing' ),
			),
			array(
				'post'     => $plain,
				'query'    => array( 'menu_id' => '12' ),
				'expected' => array( 'existing' ),
			),
			array(
				'post'     => 0,
				'query'    => array( 'menu_id' => '12' ),
				'expected' => array( 'existing' ),
			),
		);

		foreach ( $cases as $case ) {
			// ページと詳細表示の設定、URL パラメータを準備する。
			$settings = get_option( Settings_Repository::OPTION_KEY, array() );
			$settings['service_menu_detail_display_mode'] = $case['mode'] ?? 'block';
			$settings['reservation_page_url']              = $case['url'] ?? home_url( '/booking/' );
			update_option( Settings_Repository::OPTION_KEY, $settings );
			$this->go_to( $case['post'] ? get_permalink( $case['post'] ) : home_url( '/' ) );
			$_GET = $case['query'];
			$this->assertSame( $case['expected'], $block->filter_body_view_class( array( 'existing' ) ) );
		}
	}
}
