<?php
/**
 * Title: Introduction: Guide to another menu with photo
 * Slug: vk-booking-manager/menu-guide
 * Description: A box with a photo on the left and a heading, a short text, and a button on the right, for guiding visitors to a longer plan, another course, or another room.
 * Categories: vk-booking-manager-introduction
 * Keywords: other menu, guide, link, button, plan, course, room, activity, salon, lesson, lodging, clinic
 * Layout: split
 * Images: photo
 * Scope: part
 *
 * @package VKBookingManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 先頭コメントの文字列は POT に拾われないため、同じ原文と文脈で翻訳関数にも渡す（片方だけ変えると訳が外れる）。
$vkbm_pattern_header_strings = array(
	_x( 'Introduction: Guide to another menu with photo', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A box with a photo on the left and a heading, a short text, and a button on the right, for guiding visitors to a longer plan, another course, or another room.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'other menu', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'guide', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'link', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'button', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'plan', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'course', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'room', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
?>
<!-- wp:group {"className":"is-vk-radius","style":{"spacing":{"margin":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"},"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|60"}}},"backgroundColor":"bg-secondary","layout":{"type":"constrained"}} -->
<div class="wp-block-group is-vk-radius has-bg-secondary-background-color has-background" style="margin-top:var(--wp--preset--spacing--60);margin-bottom:var(--wp--preset--spacing--60);padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--60)"><!-- wp:columns {"verticalAlignment":"center"} -->
<div class="wp-block-columns are-vertically-aligned-center"><!-- wp:column {"verticalAlignment":"center","width":"40%"} -->
<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:40%"><!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius"} -->
<figure class="wp-block-image size-full is-vk-radius"><img src="<?php echo esc_url( \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url() ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"center","width":"60%"} -->
<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:60%"><!-- wp:heading {"className":"vkbm-pattern-phrase"} -->
<h2 class="wp-block-heading vkbm-pattern-phrase"><?php esc_html_e( 'If you have more time', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"vkbm-pattern-phrase"} -->
<p class="vkbm-pattern-phrase"><?php esc_html_e( 'We also have a longer plan for those who want to enjoy it fully.', 'vk-booking-manager' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button {"className":"is-vk-radius vkbm-pattern-phrase"} -->
<div class="wp-block-button is-vk-radius vkbm-pattern-phrase"><a class="wp-block-button__link wp-element-button"><?php esc_html_e( 'See the longer plan', 'vk-booking-manager' ); ?></a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></div>
<!-- /wp:group -->
