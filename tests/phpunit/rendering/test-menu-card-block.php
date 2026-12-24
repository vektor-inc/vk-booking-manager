<?php
/**
 * 単一カードの属性とフォールバック（PR #285）。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tests\Frontend;

use VKBookingManager\Blocks\Menu_Card_Block;
use VKBookingManager\Blocks\Menu_Loop_Block;
use WP_UnitTestCase;

/** 単一カードの出力を確認する。 */
class Menu_Card_Block_Test extends WP_UnitTestCase {
	/**
	 * 固定先・表示トグル・独立した予約ボタンを確認する（PR #285）。
	 *
	 * @return void
	 */
	public function test_render_block(): void {
		$menu = $this->factory()->post->create(
			array(
				'post_type'    => 'vkbm_service_menu',
				'post_status'  => 'publish',
				'post_title'   => 'Card Test Service',
				'post_excerpt' => 'カードの抜粋',
			)
		);
		update_post_meta( $menu, '_vkbm_base_price', 5000 );
		update_post_meta( $menu, '_vkbm_duration_minutes', 60 );
		update_post_meta( $menu, '_vkbm_staff_all', '1' );
		wp_set_object_terms( $menu, 'カードタグ', 'vkbm_service_menu_tag' );
		$image = $this->factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $menu );
		set_post_thumbnail( $menu, $image );
		$this->go_to( get_permalink( $this->factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		$block = new Menu_Card_Block( new Menu_Loop_Block() );
		foreach ( array(
			'全項目あり' => true,
			'全項目なし' => false,
		) as $name => $visible ) {
			$html = $block->render_block(
				array(
					'selectedMenuId' => $menu,
					'showImage'      => $visible,
					'showExcerpt'    => $visible,
					'showMeta'       => $visible,
					'showCategories' => $visible,
				)
			);
			$this->assertSame( 1, substr_count( $html, '<article' ), $name );
			$this->assertStringContainsString( 'Card Test Service', $html, $name );
			foreach ( array( 'media', 'excerpt', 'meta', 'categories' ) as $element ) {
				$this->assertSame( $visible, preg_match( '/class="[^"]*\bvkbm-menu-loop__card-' . $element . '(?:[ "])/', $html ) === 1, $name . $element );
			}
			$this->assertSame( 1, substr_count( $html, 'vkbm-menu-loop__button--reserve' ), $name . 'でも予約ボタンは独立' );
		}
	}

	/**
	 * 自動モードでサービス以外のページを開いた場合の権限差を確認する。
	 *
	 * @return void
	 */
	public function test_render_block_without_service(): void {
		$original = get_current_user_id();
		$this->go_to( get_permalink( $this->factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		try {
			foreach ( array(
				'匿名には非表示' => 0,
				'管理者には案内' => $this->factory()->user->create( array( 'role' => 'administrator' ) ),
			) as $name => $user ) {
				wp_set_current_user( $user );
				$html = ( new Menu_Card_Block( new Menu_Loop_Block() ) )->render_block( array( 'selectedMenuId' => 0 ) );
				if ( 0 === $user ) {
					$this->assertSame( '', $html, $name );
				} else {
					$this->assertSame( 1, substr_count( $html, 'vkbm-menu-card--notice' ), $name );
					$this->assertMatchesRegularExpression( '/サービス|service/i', $html, $name );
				}
			}
		} finally {
			wp_set_current_user( $original );
		}
	}
}
