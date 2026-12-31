<?php
/**
 * Title: Overview: Access with directions and a photo
 * Slug: vk-booking-manager/access-directions
 * Description: A photo on the left and the address with numbered directions on the right, for showing the meeting place of an activity or how to get to a shop, a studio, lodging, or a clinic.
 * Categories: vk-booking-manager-overview
 * Keywords: access, directions, meeting place, map, photo, activity, salon, lesson, lodging, clinic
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
	_x( 'Overview: Access with directions and a photo', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A photo on the left and the address with numbered directions on the right, for showing the meeting place of an activity or how to get to a shop, a studio, lodging, or a clinic.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'access', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'directions', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'meeting place', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'map', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'photo', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_directions     = array(
	__( 'Leave the nearest station from Exit 0.', 'vk-booking-manager' ),
	__( 'Walk straight ahead for about 0 minutes.', 'vk-booking-manager' ),
	__( 'You will see our sign on your left.', 'vk-booking-manager' ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Access', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:columns {"style":{"spacing":{"margin":{"top":"var:preset|spacing|50"},"blockGap":{"top":"var:preset|spacing|40","left":"var:preset|spacing|60"}}}} -->
<div class="wp-block-columns" style="margin-top:var(--wp--preset--spacing--50)"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius","style":{"spacing":{"margin":{"bottom":"0"}}}} -->
<figure class="wp-block-image size-full is-vk-radius" style="margin-bottom:0"><img src="<?php echo esc_url( \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url() ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph {"className":"vkbm-pattern-phrase"} -->
<p class="vkbm-pattern-phrase"><?php esc_html_e( '0-0-0 Sample Town, Sample City', 'vk-booking-manager' ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:list {"ordered":true,"className":"vkbm-pattern-phrase"} -->
<?php
// 項目の間の空行と開き・閉じタグを、エディターの保存形式と同じにするため PHP で出力する。
echo '<ol class="wp-block-list vkbm-pattern-phrase">';
foreach ( $vkbm_pattern_directions as $vkbm_pattern_index => $vkbm_pattern_direction ) {
	echo $vkbm_pattern_index ? "\n\n" : '';
	echo "<!-- wp:list-item -->\n<li>" . esc_html( $vkbm_pattern_direction ) . "</li>\n<!-- /wp:list-item -->";
}
echo "</ol>\n";
?>
<!-- /wp:list --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
