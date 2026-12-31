<?php
/**
 * Title: Introduction: Who this is recommended for
 * Slug: vk-booking-manager/recommended-for
 * Description: A box with a heading and a bulleted list that shows who an activity, a salon treatment, a lesson, lodging, or a clinic service is suited for.
 * Categories: vk-booking-manager-introduction
 * Keywords: recommended, who it is for, list, activity, salon, lesson, lodging, clinic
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
	_x( 'Introduction: Who this is recommended for', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A box with a heading and a bulleted list that shows who an activity, a salon treatment, a lesson, lodging, or a clinic service is suited for.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'recommended', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'who it is for', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'list', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_people         = array(
	__( 'Those who are trying this for the first time', 'vk-booking-manager' ),
	__( 'Those who want to take their time', 'vk-booking-manager' ),
	__( 'Those who want to ask questions before deciding', 'vk-booking-manager' ),
	__( 'Those who want to come with family or friends', 'vk-booking-manager' ),
);
?>
<!-- wp:group {"className":"is-vk-radius","style":{"spacing":{"margin":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"},"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|60"}}},"backgroundColor":"bg-secondary","layout":{"type":"constrained"}} -->
<div class="wp-block-group is-vk-radius has-bg-secondary-background-color has-background" style="margin-top:var(--wp--preset--spacing--60);margin-bottom:var(--wp--preset--spacing--60);padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--60)"><!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Recommended for', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:list {"className":"vkbm-pattern-phrase"} -->
<ul class="wp-block-list vkbm-pattern-phrase">
<?php
foreach ( $vkbm_pattern_people as $vkbm_pattern_person ) :
	?>
	<!-- wp:list-item -->
<li><?php echo esc_html( $vkbm_pattern_person ); ?></li>
<!-- /wp:list-item --><?php endforeach; ?></ul>
<!-- /wp:list --></div>
<!-- /wp:group -->
