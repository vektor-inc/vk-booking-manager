<?php
/**
 * Title: Notes: Important notice box
 * Slug: vk-booking-manager/notice-box
 * Description: A bordered box with a heading and a list of notes, such as cancellation due to bad weather or age limits for an activity, a lesson, or a treatment.
 * Categories: vk-booking-manager-faq
 * Keywords: notes, notice, caution, bad weather, cancellation, age limit, activity, clinic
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
	_x( 'Notes: Important notice box', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A bordered box with a heading and a list of notes, such as cancellation due to bad weather or age limits for an activity, a lesson, or a treatment.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'notes', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'notice', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'caution', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'bad weather', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'cancellation', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'age limit', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_notes          = array(
	__( 'The service may be canceled in bad weather.', 'vk-booking-manager' ),
	__( 'If it is canceled, we will contact you by 00:00 on the previous day.', 'vk-booking-manager' ),
	__( 'Depending on your age or physical condition, we may not be able to accept you.', 'vk-booking-manager' ),
);
?>
<!-- wp:group {"className":"is-vk-radius","style":{"border":{"width":"1px"},"spacing":{"margin":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"},"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|60"}}},"borderColor":"border-normal","layout":{"type":"constrained"}} -->
<div class="wp-block-group is-vk-radius has-border-color has-border-normal-border-color" style="border-width:1px;margin-top:var(--wp--preset--spacing--60);margin-bottom:var(--wp--preset--spacing--60);padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--60)"><!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Please note', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:list -->
<ul class="wp-block-list">
<?php
foreach ( $vkbm_pattern_notes as $vkbm_pattern_note ) :
	?>
	<!-- wp:list-item -->
<li><?php echo esc_html( $vkbm_pattern_note ); ?></li>
<!-- /wp:list-item --><?php endforeach; ?></ul>
<!-- /wp:list --></div>
<!-- /wp:group -->
