<?php
/**
 * Title: Overview: Event details table
 * Slug: vk-booking-manager/overview-table
 * Description: A table with the item names on the left that summarizes the date and time, the venue, who it is for, and what to bring for an activity, an event, or a lesson, with times that should match the booking card.
 * Categories: vk-booking-manager-overview
 * Keywords: overview, details, date and time, venue, what to bring, table, activity, lesson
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
	_x( 'Overview: Event details table', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A table with the item names on the left that summarizes the date and time, the venue, who it is for, and what to bring for an activity, an event, or a lesson, with times that should match the booking card.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'overview', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'details', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'date and time', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'venue', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'what to bring', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'table', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_rows           = array(
	array( __( 'Date and time', 'vk-booking-manager' ), __( 'Every week on XXday, 00:00 - 00:00', 'vk-booking-manager' ) ),
	array( __( 'Venue', 'vk-booking-manager' ), __( '0-0-0 Sample Town, Sample City', 'vk-booking-manager' ) ),
	array( __( 'Who it is for', 'vk-booking-manager' ), __( 'Anyone from first-timers to experienced people', 'vk-booking-manager' ) ),
	array( __( 'What to bring', 'vk-booking-manager' ), __( 'Comfortable clothes and a drink', 'vk-booking-manager' ) ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Details', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:table {"hasFixedLayout":false,"className":"vkbm-pattern-overview-table","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}}} -->
<figure style="margin-top:var(--wp--preset--spacing--50)" class="wp-block-table vkbm-pattern-overview-table"><table><tbody>
<?php
foreach ( $vkbm_pattern_rows as $vkbm_pattern_row ) :
	?>
	<tr><th scope="row"><?php echo esc_html( $vkbm_pattern_row[0] ); ?></th><td><?php echo esc_html( $vkbm_pattern_row[1] ); ?></td></tr><?php endforeach; ?></tbody></table></figure>
<!-- /wp:table -->
