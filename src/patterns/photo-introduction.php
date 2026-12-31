<?php
/**
 * Title: Introduction: Photo and text side by side
 * Slug: vk-booking-manager/photo-introduction
 * Description: A photo on the left and a heading with a short text on the right, for introducing an activity, a salon treatment, a lesson, lodging, or a clinic service at the top of the page.
 * Categories: vk-booking-manager-introduction
 * Keywords: introduction, photo, image and text, activity, salon, lesson, lodging, clinic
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
	_x( 'Introduction: Photo and text side by side', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A photo on the left and a heading with a short text on the right, for introducing an activity, a salon treatment, a lesson, lodging, or a clinic service at the top of the page.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'introduction', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'photo', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'image and text', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
?>
<!-- wp:columns {"verticalAlignment":"center"} -->
<div class="wp-block-columns are-vertically-aligned-center"><!-- wp:column {"verticalAlignment":"center"} -->
<div class="wp-block-column is-vertically-aligned-center"><!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"is-vk-radius"} -->
<figure class="wp-block-image size-full is-vk-radius"><img src="<?php echo esc_url( \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url() ); ?>" alt=""/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"center"} -->
<div class="wp-block-column is-vertically-aligned-center"><!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'About this service', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p><?php esc_html_e( 'We guide you from start to finish, so you can feel at ease even if it is your first time.', 'vk-booking-manager' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p><?php esc_html_e( 'You can ask us about anything that concerns you before we begin.', 'vk-booking-manager' ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
