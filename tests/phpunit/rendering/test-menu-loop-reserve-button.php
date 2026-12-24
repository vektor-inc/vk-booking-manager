<?php
/**
 * 一覧のメタ表示と予約ボタンの連動（PR #285）。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tests\Frontend;

use WP_UnitTestCase;

/** 一覧カードと予約ボタンの回帰を確認する。 */
class Menu_Loop_Reserve_Button_Test extends WP_UnitTestCase {
	/**
	 * メタありでは予約ボタンを出し、メタなしでは出さない。
	 *
	 * @return void
	 */
	public function test_render_block(): void {
		$menu = $this->factory()->post->create(
			array(
				'post_type'   => 'vkbm_service_menu',
				'post_status' => 'publish',
			)
		);
		$this->factory()->post->create(
			array(
				'post_type'   => \VKBookingManager\PostTypes\Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
			update_post_meta( $menu, '_vkbm_staff_all', '1' );
		update_post_meta( $menu, '_vkbm_base_price', 5000 );
		foreach ( array(
			'メタあり' => true,
			'メタなし' => false,
		) as $name => $show ) {
			$html = do_blocks(
				'<!-- wp:vk-booking-manager/menu-loop ' . wp_json_encode(
					array(
						'loopId'   => 'regression',
						'showMeta' => $show,
					)
				) . ' /-->'
			);
			$this->assertStringContainsString( 'vkbm-menu-loop__item', $html, $name );
			$this->assertStringNotContainsString( 'vkbm-menu-loop__empty', $html, $name );
			$this->assertSame( $show, strpos( $html, 'vkbm-menu-loop__button--reserve' ) !== false, $name );
		}
	}
}
