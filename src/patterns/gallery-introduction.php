<?php
/**
 * Title: Introduction: Photo gallery and text
 * Slug: vk-booking-manager/gallery-introduction
 * Description: A heading and a short text above one large photo and three smaller photos, for showing an activity venue, lodging, a salon, a lesson, or a clinic from several angles at the top of the page.
 * Categories: vk-booking-manager-introduction
 * Keywords: introduction, photo, gallery, photo list, activity, salon, lesson, lodging, clinic
 * Layout: grid, stack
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
	_x( 'Introduction: Photo gallery and text', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A heading and a short text above one large photo and three smaller photos, for showing an activity venue, lodging, a salon, a lesson, or a clinic from several angles at the top of the page.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'introduction', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'photo', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'gallery', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'photo list', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_image_url      = \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url();
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Take a look around', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"vkbm-pattern-phrase"} -->
<p class="vkbm-pattern-phrase"><?php esc_html_e( 'Please see the photos to get an idea of the place and the atmosphere.', 'vk-booking-manager' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius","style":{"spacing":{"margin":{"bottom":"0"}}}} -->
<figure class="wp-block-image size-full is-vk-radius" style="margin-bottom:0"><img src="<?php echo esc_url( $vkbm_pattern_image_url ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image -->

<!-- wp:columns {"style":{"spacing":{"margin":{"top":"var:preset|spacing|40"},"blockGap":{"top":"var:preset|spacing|40","left":"var:preset|spacing|40"}}}} -->
<div class="wp-block-columns" style="margin-top:var(--wp--preset--spacing--40)">
<?php for ( $vkbm_pattern_index = 0; $vkbm_pattern_index < 3; $vkbm_pattern_index++ ) : ?>
	<!-- wp:column -->
<div class="wp-block-column"><!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius","style":{"spacing":{"margin":{"bottom":"0"}}}} -->
<figure class="wp-block-image size-full is-vk-radius" style="margin-bottom:0"><img src="<?php echo esc_url( $vkbm_pattern_image_url ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column --><?php endfor; ?></div>
<!-- /wp:columns -->
