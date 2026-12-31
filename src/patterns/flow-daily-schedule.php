<?php
/**
 * Title: Flow: Schedule of a day with times
 * Slug: vk-booking-manager/flow-daily-schedule
 * Description: A table with times on the left and what happens on the right, for how to spend a stay or the schedule of a one-day course; make the times match the booking card.
 * Categories: vk-booking-manager-flow
 * Keywords: schedule, timetable, time, one day, lodging, lesson, activity
 * Layout: stack
 * Images: none
 * Scope: part
 *
 * @package VKBookingManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 先頭コメントの文字列は POT に拾われないため、同じ原文と文脈で翻訳関数にも渡す（片方だけ変えると訳が外れる）。
$vkbm_pattern_header_strings = array(
	_x( 'Flow: Schedule of a day with times', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A table with times on the left and what happens on the right, for how to spend a stay or the schedule of a one-day course; make the times match the booking card.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'schedule', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'timetable', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'time', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'one day', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_events         = array(
	__( 'Reception', 'vk-booking-manager' ),
	__( 'Explanation and preparation', 'vk-booking-manager' ),
	__( 'First half of the program', 'vk-booking-manager' ),
	__( 'Meal and break', 'vk-booking-manager' ),
	__( 'Second half of the program', 'vk-booking-manager' ),
	__( 'Finish', 'vk-booking-manager' ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Schedule of the day', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:table {"hasFixedLayout":false,"style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}}} -->
<figure style="margin-top:var(--wp--preset--spacing--50)" class="wp-block-table"><table><tbody>
<?php
foreach ( $vkbm_pattern_events as $vkbm_pattern_event ) :
	?>
	<tr><th scope="row">00:00</th><td><?php echo esc_html( $vkbm_pattern_event ); ?></td></tr><?php endforeach; ?></tbody></table></figure>
<!-- /wp:table -->
