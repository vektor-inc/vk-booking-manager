<?php
/**
 * 料金区分の数量単位のテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Common;

use VKBookingManager\Common\Booking_Price_Display;
use WP_UnitTestCase;

/**
 * 料金区分の人数内訳に渡された単位を使うことを確かめる。
 *
 * @group common
 */
class Booking_Price_Display_Guests_Unit_Test extends WP_UnitTestCase {
	/**
	 * 予約に保存した単位を明示した場合と、共通設定へ戻す場合を確かめる。
	 */
	public function test_guest_unit_in_price_breakdown(): void {
		$tier = array(
			'label' => '子供',
			'price' => 1500,
			'count' => 1,
		);
		$this->assertStringContainsString( '1組', Booking_Price_Display::format_extra_guest_tier_text( $tier, '組' ) );
		$this->assertStringContainsString( '4組', Booking_Price_Display::format_guest_composition( 4, array( $tier ), '組' ) );
		$this->assertStringContainsString( vkbm_format_guests_count( 1 ), Booking_Price_Display::format_extra_guest_tier_text( $tier ) );
		$this->assertStringContainsString( vkbm_format_guests_count( 4 ), Booking_Price_Display::format_guest_composition( 4, array( $tier ) ) );
	}
}
