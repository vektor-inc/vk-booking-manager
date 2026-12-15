<?php
/**
 * 予約編集画面の「予約ステータス」欄に、他プラグインが表示を足せる
 * アクションフック vkbm_booking_status_field_after を検証するテスト（#1278）。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Bookings;

use VKBookingManager\Bookings\Booking_Admin;
use VKBookingManager\PostTypes\Booking_Post_Type;
use WP_UnitTestCase;

/**
 * 予約ステータス欄のフックのテスト。
 *
 * @group bookings
 */
class Booking_Admin_Status_Field_After_Hook_Test extends WP_UnitTestCase {

	/**
	 * 予約編集画面のメタボックスの HTML を返す。
	 *
	 * @param int $booking_id 予約の投稿 ID。
	 * @return string
	 */
	private function render( int $booking_id ): string {
		ob_start();
		( new Booking_Admin() )->render_meta_box( get_post( $booking_id ) );
		return (string) ob_get_clean();
	}

	/**
	 * フックが予約の投稿を引数に呼ばれ、出力が <select> の直後（同じ <td> 内）に入ること。
	 * フックを使うプラグインが無ければ何も出ないこと。
	 */
	public function test_status_field_after_hook(): void {
		$booking_id = self::factory()->post->create( array( 'post_type' => Booking_Post_Type::POST_TYPE ) );

		$received = array();
		$callback = static function ( $post ) use ( &$received ) {
			$received[] = $post;
			echo '<span id="vkbm-test-status-after">AFTER</span>';
		};

		$cases = array(
			array(
				'test_condition_name' => 'フックを使うプラグインが無い => 目印は出ず、フックも呼ばれない',
				'hooked'              => false,
				'expect_marker'       => false,
			),
			array(
				'test_condition_name' => 'フックに出力する => 予約の投稿が渡り、</select> の直後の同じ <td> 内に出る',
				'hooked'              => true,
				'expect_marker'       => true,
			),
		);

		foreach ( $cases as $case ) {
			$received = array();
			if ( $case['hooked'] ) {
				add_action( 'vkbm_booking_status_field_after', $callback );
			}
			$html = $this->render( $booking_id );
			remove_action( 'vkbm_booking_status_field_after', $callback );

			if ( $case['expect_marker'] ) {
				$this->assertCount( 1, $received, $case['test_condition_name'] );
				$this->assertInstanceOf( \WP_Post::class, $received[0], $case['test_condition_name'] );
				$this->assertSame( $booking_id, $received[0]->ID, $case['test_condition_name'] );
				$this->assertMatchesRegularExpression(
					'#id="vkbm-booking-status".*?</select>\s*<span id="vkbm-test-status-after">AFTER</span>\s*</td>#s',
					$html,
					$case['test_condition_name']
				);
			} else {
				$this->assertSame( array(), $received, $case['test_condition_name'] );
				$this->assertStringNotContainsString( 'vkbm-test-status-after', $html, $case['test_condition_name'] );
			}
		}
	}
}
