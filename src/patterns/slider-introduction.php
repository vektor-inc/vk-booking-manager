<?php
/**
 * Title: Introduction: Photo slider and text
 * Slug: vk-booking-manager/slider-introduction
 * Description: A heading and a short text above a VK Blocks Slider block with six photos that visitors switch by hand, for lodging, facilities, or a lesson with many photos to show.
 * Categories: vk-booking-manager-introduction
 * Keywords: introduction, photo, slider, slideshow, lodging, facility, activity, salon, lesson, clinic
 * Layout: stack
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
	_x( 'Introduction: Photo slider and text', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A heading and a short text above a VK Blocks Slider block with six photos that visitors switch by hand, for lodging, facilities, or a lesson with many photos to show.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'introduction', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'photo', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'slider', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'slideshow', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'facility', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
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

<!-- wp:vk-blocks/slider {"autoPlay":false,"blockId":"vkbm-pattern-slider"} -->
<div class="wp-block-vk-blocks-slider swiper vk_slider vk_slider_vkbm-pattern-slider" data-vkb-slider="{&quot;autoPlay&quot;:false,&quot;autoPlayStop&quot;:true,&quot;autoPlayDelay&quot;:2500,&quot;pauseButton&quot;:false,&quot;pagination&quot;:&quot;bullets&quot;,&quot;loop&quot;:true,&quot;effect&quot;:&quot;slide&quot;,&quot;speed&quot;:500,&quot;direction&quot;:&quot;rtl&quot;,&quot;slidesPerViewMobile&quot;:1,&quot;slidesPerViewTablet&quot;:1,&quot;slidesPerViewPC&quot;:1,&quot;slidesPerGroup&quot;:&quot;one-by-one&quot;,&quot;centeredSlides&quot;:false,&quot;zoomAnimation&quot;:false,&quot;zoomInitialScale&quot;:1,&quot;zoomFinalScale&quot;:1.25,&quot;blockId&quot;:&quot;vkbm-pattern-slider&quot;}"><div class="swiper-wrapper">
<?php
for ( $vkbm_pattern_index = 1; $vkbm_pattern_index <= 6; $vkbm_pattern_index++ ) :
	$vkbm_pattern_item_id = 'vkbm-pattern-slide-' . $vkbm_pattern_index;
	?>
	<!-- wp:vk-blocks/slider-item {"blockId":"<?php echo esc_attr( $vkbm_pattern_item_id ); ?>"} -->
<div class="wp-block-vk-blocks-slider-item vk_slider_item swiper-slide vk_valign-center vk_slider_item-<?php echo esc_attr( $vkbm_pattern_item_id ); ?>  vk_slider_item-paddingLR-use vk_slider_item-paddingVertical-none"><div class="vk_slider_item-background-area has-background-dim has-background-dim-5"></div><div class="vk_slider_item_container"><!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius","style":{"spacing":{"margin":{"bottom":"var:preset|spacing|70"}}}} -->
<figure class="wp-block-image size-full is-vk-radius" style="margin-bottom:var(--wp--preset--spacing--70)"><img src="<?php echo esc_url( $vkbm_pattern_image_url ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image --></div></div>
<!-- /wp:vk-blocks/slider-item --><?php endfor; ?></div><div class="swiper-button-next swiper-button-mobile-bottom"></div><div class="swiper-button-prev swiper-button-mobile-bottom"></div><div class="swiper-pagination swiper-pagination-bullets"></div></div>
<!-- /wp:vk-blocks/slider -->
