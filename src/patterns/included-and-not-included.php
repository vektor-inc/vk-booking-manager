<?php
/**
 * Title: Overview: What is included and not included
 * Slug: vk-booking-manager/included-and-not-included
 * Description: Two boxes side by side that list what is included in the fee and what is not, for an activity, lodging, a lesson, a salon treatment, or a clinic service.
 * Categories: vk-booking-manager-overview
 * Keywords: included, not included, price, list, activity, salon, lesson, lodging, clinic
 * Layout: grid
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
	_x( 'Overview: What is included and not included', 'Pattern title', 'vk-booking-manager' ),
	_x( 'Two boxes side by side that list what is included in the fee and what is not, for an activity, lodging, a lesson, a salon treatment, or a clinic service.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'included', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'not included', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'price', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'list', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_included       = array(
	__( 'Explanation before you begin', 'vk-booking-manager' ),
	__( 'Use of the equipment', 'vk-booking-manager' ),
	__( 'Basic supplies', 'vk-booking-manager' ),
);
$vkbm_pattern_excluded       = array(
	__( 'Transportation to the venue', 'vk-booking-manager' ),
	__( 'Meals and drinks', 'vk-booking-manager' ),
	__( 'Personal belongings', 'vk-booking-manager' ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'What is included in the fee', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:columns {"style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}}} -->
<div class="wp-block-columns" style="margin-top:var(--wp--preset--spacing--50)"><!-- wp:column {"className":"is-vk-radius","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|60"}}},"backgroundColor":"bg-secondary"} -->
<div class="wp-block-column is-vk-radius has-bg-secondary-background-color has-background" style="padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--60)"><!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e( 'Included', 'vk-booking-manager' ); ?></h3>
<!-- /wp:heading -->

<!-- wp:list {"className":"vkbm-pattern-phrase"} -->
<?php
// 項目の間の空行と開き・閉じタグを、エディターの保存形式と同じにするため PHP で出力する。
echo '<ul class="wp-block-list vkbm-pattern-phrase">';
foreach ( $vkbm_pattern_included as $vkbm_pattern_index => $vkbm_pattern_item ) {
	echo $vkbm_pattern_index ? "\n\n" : '';
	echo "<!-- wp:list-item -->\n<li>" . esc_html( $vkbm_pattern_item ) . "</li>\n<!-- /wp:list-item -->";
}
echo "</ul>\n";
?>
<!-- /wp:list --></div>
<!-- /wp:column -->

<!-- wp:column {"className":"is-vk-radius","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|60"}}},"backgroundColor":"bg-secondary"} -->
<div class="wp-block-column is-vk-radius has-bg-secondary-background-color has-background" style="padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--60)"><!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e( 'Not included', 'vk-booking-manager' ); ?></h3>
<!-- /wp:heading -->

<!-- wp:list {"className":"vkbm-pattern-phrase"} -->
<?php
// 項目の間の空行と開き・閉じタグを、エディターの保存形式と同じにするため PHP で出力する。
echo '<ul class="wp-block-list vkbm-pattern-phrase">';
foreach ( $vkbm_pattern_excluded as $vkbm_pattern_index => $vkbm_pattern_item ) {
	echo $vkbm_pattern_index ? "\n\n" : '';
	echo "<!-- wp:list-item -->\n<li>" . esc_html( $vkbm_pattern_item ) . "</li>\n<!-- /wp:list-item -->";
}
echo "</ul>\n";
?>
<!-- /wp:list --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
