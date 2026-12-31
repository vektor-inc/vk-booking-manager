<?php
/**
 * Title: Flow: Numbered steps of the day, stacked
 * Slug: vk-booking-manager/flow-numbered-steps
 * Description: Six numbered boxes stacked from top to bottom that show the day from meeting to leaving, for an activity, a lesson, or a clinic visit.
 * Categories: vk-booking-manager-flow
 * Keywords: flow, steps, process, how it works, on the day, activity, salon, lesson, clinic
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
	_x( 'Flow: Numbered steps of the day, stacked', 'Pattern title', 'vk-booking-manager' ),
	_x( 'Six numbered boxes stacked from top to bottom that show the day from meeting to leaving, for an activity, a lesson, or a clinic visit.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'flow', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'steps', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'process', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'how it works', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'on the day', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_steps          = array(
	array(
		'title' => __( 'Meeting', 'vk-booking-manager' ),
		'text'  => __( 'Please come to the meeting place by the start time.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Check in', 'vk-booking-manager' ),
		'text'  => __( 'Please give your name at the reception desk.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Preparation', 'vk-booking-manager' ),
		'text'  => __( 'Please get changed and put away your belongings.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Explanation', 'vk-booking-manager' ),
		'text'  => __( 'A staff member explains how things will proceed.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Main program', 'vk-booking-manager' ),
		'text'  => __( 'After the explanation, we begin the program.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Finish', 'vk-booking-manager' ),
		'text'  => __( 'After a short review, you are free to leave.', 'vk-booking-manager' ),
	),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Flow of the day', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<?php
foreach ( $vkbm_pattern_steps as $vkbm_pattern_index => $vkbm_pattern_step ) :
	?>
<!-- wp:group {"className":"is-vk-radius","style":{"spacing":{"margin":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"},"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|60"}}},"backgroundColor":"bg-secondary","layout":{"type":"constrained"}} -->
<div class="wp-block-group is-vk-radius has-bg-secondary-background-color has-background" style="margin-top:var(--wp--preset--spacing--60);margin-bottom:var(--wp--preset--spacing--60);padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--60)"><!-- wp:paragraph {"style":{"typography":{"fontStyle":"normal","fontWeight":"700"}},"textColor":"primary","fontSize":"small"} -->
<p class="has-primary-color has-text-color has-small-font-size" style="font-style:normal;font-weight:700"><?php echo esc_html( sprintf( 'STEP %d', $vkbm_pattern_index + 1 ) ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3,"style":{"spacing":{"margin":{"top":"var:preset|spacing|20"}}}} -->
<h3 class="wp-block-heading" style="margin-top:var(--wp--preset--spacing--20)"><?php echo esc_html( $vkbm_pattern_step['title'] ); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"vkbm-pattern-phrase"} -->
<p class="vkbm-pattern-phrase"><?php echo esc_html( $vkbm_pattern_step['text'] ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<?php endforeach; ?>
