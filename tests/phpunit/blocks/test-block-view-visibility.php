<?php
/**
 * 予約画面でのブロック表示のテスト。
 *
 * @package VKBookingManager
 */

use VKBookingManager\Blocks\Block_View_Visibility;

/**
 * 描画時の HTML を確認する。
 */
class Test_Block_View_Visibility extends WP_UnitTestCase {
	/**
	 * 未設定・不正値・予約ブロック内包の描画結果を確認する。
	 *
	 * @return void
	 */
	public function test_add_visibility_class(): void {
		$visibility = new Block_View_Visibility();
		$cases      = array(
			array( '未設定', '<div class="wp-block-group"><p>Text</p></div>', array(), '<div class="wp-block-group"><p>Text</p></div>' ),
			array( '設定', '<div class="wp-block-group"><p>Text</p></div>', array( 'list', 'bad' ), '<div class="wp-block-group vkbm-hide-view-list"><p>Text</p></div>' ),
			array( '本文中の文字列', '<div class="wp-block-group"><p>vkbm-reservation-block</p></div>', array( 'list' ), '<div class="wp-block-group vkbm-hide-view-list"><p>vkbm-reservation-block</p></div>' ),
			array( '似たクラス名', '<div class="wp-block-group vkbm-reservation-block-intro"><p>Text</p></div>', array( 'list' ), '<div class="wp-block-group vkbm-reservation-block-intro vkbm-hide-view-list"><p>Text</p></div>' ),
			array( '先頭 style', '<style>.x{color:red}</style><div class="wp-block-cover">Text</div>', array( 'detail' ), '<style>.x{color:red}</style><div class="wp-block-cover vkbm-hide-view-detail">Text</div>' ),
			array( '空', '', array( 'list' ), '' ),
			array( '入れ子', '<div class="wp-block-group"><div class="wp-block-group"><div class="vkbm-reservation-block"></div></div></div>', array( 'list' ), '<div class="wp-block-group"><div class="wp-block-group"><div class="vkbm-reservation-block"></div></div></div>' ),
			array( 'SVG の自己終了 title', '<div class="wp-block-group"><svg><title/></svg><div class="vkbm-reservation-block"></div></div>', array( 'list' ), '<div class="wp-block-group"><svg><title/></svg><div class="vkbm-reservation-block"></div></div>' ),
			array( 'SVG の自己終了 style', '<div class="wp-block-group"><svg><style/></svg><div class="vkbm-reservation-block"></div></div>', array( 'list' ), '<div class="wp-block-group"><svg><style/></svg><div class="vkbm-reservation-block"></div></div>' ),
			array( 'SVG より前の外側要素', '<div class="wp-block-group"><svg><title/></svg><p>Text</p></div>', array( 'list' ), '<div class="wp-block-group vkbm-hide-view-list"><svg><title/></svg><p>Text</p></div>' ),
			array( '単一引用符の class', '<div class="wp-block-group"><div class=\'vkbm-reservation-block\'></div></div>', array( 'list' ), '<div class="wp-block-group"><div class=\'vkbm-reservation-block\'></div></div>' ),
			array( '複数クラスの途中', '<div class="wp-block-group"><div class="before vkbm-reservation-block after"></div></div>', array( 'list' ), '<div class="wp-block-group"><div class="before vkbm-reservation-block after"></div></div>' ),
		);
		foreach ( $cases as $case ) {
			$name   = '先頭 style' === $case[0] ? 'core/cover' : 'core/group';
			$actual = $visibility->add_visibility_class( $case[1], array( 'blockName' => $name, 'attrs' => array( 'vkbmHiddenViews' => $case[2] ) ) );
			$this->assertSame( $case[3], $actual, $case[0] );
		}
		$this->assertSame( '<p>Text</p>', $visibility->add_visibility_class( '<p>Text</p>', array( 'blockName' => 'core/paragraph', 'attrs' => array( 'vkbmHiddenViews' => array( 'list' ) ) ) ) );
		$this->assertSame( '<div class="wp-block-group"><p>Text</p></div>', $visibility->add_visibility_class( '<div class="wp-block-group"><p>Text</p></div>', array( 'blockName' => 'core/group', 'attrs' => array() ) ) );
	}

	/**
	 * 登録済みフィルターを通した描画で予約ブロックのないグループにクラスが付く。
	 *
	 * @return void
	 */
	public function test_register_filter_applies_to_do_blocks(): void {
		$markup = '<!-- wp:group {"vkbmHiddenViews":["detail"]} --><div class="wp-block-group"><!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		$this->assertStringContainsString( 'wp-block-group vkbm-hide-view-detail', do_blocks( $markup ) );
	}

	/**
	 * 予約ブロックのないページは従来と同じスタイルのまま。
	 *
	 * @return void
	 */
	public function test_enqueue_view_styles_only_on_reservation_page(): void {
		$handle = generate_block_asset_handle( 'vk-booking-manager/reservation', 'style', 2 );
		$plain  = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->' ) );
		$this->go_to( get_permalink( $plain ) );
		wp_dequeue_style( $handle );
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_style_is( $handle, 'enqueued' ) );

		$reservation = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => '<!-- wp:vk-booking-manager/reservation /-->' ) );
		$this->go_to( get_permalink( $reservation ) );
		do_action( 'wp_enqueue_scripts' );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );
	}

	/**
	 * PHP 側でもカバー・グループだけ属性を登録する。
	 *
	 * @return void
	 */
	public function test_register_attribute(): void {
		$visibility = new Block_View_Visibility();
		$this->assertArrayHasKey( 'vkbmHiddenViews', $visibility->register_attribute( array( 'attributes' => array() ), 'core/group' )['attributes'] );
		$this->assertSame( array(), $visibility->register_attribute( array(), 'core/paragraph' ) );
	}

	/**
	 * 同期パターン内の予約ブロックを含むグループは隠さない。
	 *
	 * @return void
	 */
	public function test_add_visibility_class_with_synced_pattern(): void {
		$pattern_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:vk-booking-manager/reservation --><div class="wp-block-vk-booking-manager-reservation vkbm-reservation-block"></div><!-- /wp:vk-booking-manager/reservation -->',
			)
		);
		$markup     = '<!-- wp:group {"vkbmHiddenViews":["list"]} --><div class="wp-block-group"><!-- wp:block {"ref":' . $pattern_id . '} /--></div><!-- /wp:group -->';
		$this->assertStringNotContainsString( 'vkbm-hide-view-list', do_blocks( $markup ) );
	}
}
