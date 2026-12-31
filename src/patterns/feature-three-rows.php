<?php
/**
 * Title: Features: Three points with photos on alternating sides
 * Slug: vk-booking-manager/feature-three-rows
 * Description: Three rows of a photo and text that alternate left and right, for showing three selling points of an activity, a treatment, a lesson, lodging, or a clinic service.
 * Categories: vk-booking-manager-introduction
 * Keywords: features, points, image and text, activity, salon, lesson, lodging, clinic
 * Layout: split-rows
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
	_x( 'Features: Three points with photos on alternating sides', 'Pattern title', 'vk-booking-manager' ),
	_x( 'Three rows of a photo and text that alternate left and right, for showing three selling points of an activity, a treatment, a lesson, lodging, or a clinic service.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'features', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'points', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'image and text', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_features       = array(
	array(
		'title' => __( 'Easy for first-timers', 'vk-booking-manager' ),
		'text'  => __( 'We explain each step before we begin.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Plenty of time', 'vk-booking-manager' ),
		'text'  => __( 'We set aside enough time so that you do not have to hurry.', 'vk-booking-manager' ),
	),
	array(
		'title' => __( 'Support afterwards', 'vk-booking-manager' ),
		'text'  => __( 'Please feel free to contact us if anything concerns you later.', 'vk-booking-manager' ),
	),
);
$vkbm_pattern_image_url      = \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url();
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'What makes us different', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<?php
foreach ( $vkbm_pattern_features as $vkbm_pattern_index => $vkbm_pattern_feature ) :
	// 本文の順はスマートフォンの表示順になるため、常に写真、文の順にする（左右の入れ替えは CSS のクラスで行う）。
	$vkbm_pattern_reverse = 1 === $vkbm_pattern_index % 2;
	// 1 段目は見出しの直後なので 50、2 段目以降の段どうしの間は 60（次の節との境目より狭くする）。
	$vkbm_pattern_margin = 0 === $vkbm_pattern_index ? '50' : '60';
	?>
<!-- wp:columns {"verticalAlignment":"center",<?php echo $vkbm_pattern_reverse ? '"className":"vkbm-pattern-columns-reverse",' : ''; ?>"style":{"spacing":{"margin":{"top":"var:preset|spacing|<?php echo esc_attr( $vkbm_pattern_margin ); ?>"},"blockGap":{"top":"var:preset|spacing|30","left":"var:preset|spacing|60"}}}} -->
<div class="wp-block-columns are-vertically-aligned-center<?php echo $vkbm_pattern_reverse ? ' vkbm-pattern-columns-reverse' : ''; ?>" style="margin-top:var(--wp--preset--spacing--<?php echo esc_attr( $vkbm_pattern_margin ); ?>)"><!-- wp:column {"verticalAlignment":"center"} -->
<div class="wp-block-column is-vertically-aligned-center"><!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius","style":{"spacing":{"margin":{"bottom":"0"}}}} -->
<figure class="wp-block-image size-full is-vk-radius" style="margin-bottom:0"><img src="<?php echo esc_url( $vkbm_pattern_image_url ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"center"} -->
<div class="wp-block-column is-vertically-aligned-center"><!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php echo esc_html( $vkbm_pattern_feature['title'] ); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"vkbm-pattern-phrase","style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} -->
<p class="vkbm-pattern-phrase" style="margin-top:var(--wp--preset--spacing--30)"><?php echo esc_html( $vkbm_pattern_feature['text'] ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<?php endforeach; ?>
