<?php
/**
 * Title: Overview: Photo and facility table side by side
 * Slug: vk-booking-manager/facility-photo-table
 * Description: A photo on the left and a table of facilities on the right, for showing the rooms and equipment of a facility, a studio, a treatment room, or lodging.
 * Categories: vk-booking-manager-overview
 * Keywords: facilities, equipment, room, studio, photo, table, lodging, salon, lesson, clinic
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
	_x( 'Overview: Photo and facility table side by side', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A photo on the left and a table of facilities on the right, for showing the rooms and equipment of a facility, a studio, a treatment room, or lodging.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'facilities', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'equipment', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'room', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'studio', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'photo', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'table', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_rows           = array(
	array( __( 'Room size', 'vk-booking-manager' ), __( 'Space for up to 0 people', 'vk-booking-manager' ) ),
	array( __( 'Equipment', 'vk-booking-manager' ), __( 'Mirrors, chairs, and lockers', 'vk-booking-manager' ) ),
	array( __( 'Restroom', 'vk-booking-manager' ), __( 'On the same floor', 'vk-booking-manager' ) ),
	array( __( 'Changing room', 'vk-booking-manager' ), __( 'Available', 'vk-booking-manager' ) ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'About the facilities', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:columns {"style":{"spacing":{"margin":{"top":"var:preset|spacing|50"},"blockGap":{"top":"var:preset|spacing|40","left":"var:preset|spacing|60"}}}} -->
<div class="wp-block-columns" style="margin-top:var(--wp--preset--spacing--50)"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:image {"aspectRatio":"3/2","scale":"cover","sizeSlug":"full","linkDestination":"none","className":"is-vk-radius","style":{"spacing":{"margin":{"bottom":"0"}}}} -->
<figure class="wp-block-image size-full is-vk-radius" style="margin-bottom:0"><img src="<?php echo esc_url( \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url() ); ?>" alt="" style="aspect-ratio:3/2;object-fit:cover"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:table {"hasFixedLayout":false,"className":"vkbm-pattern-table"} -->
<figure class="wp-block-table vkbm-pattern-table"><table><tbody><?php foreach ( $vkbm_pattern_rows as $vkbm_pattern_row ) : ?>
<tr><th scope="row"><?php echo esc_html( $vkbm_pattern_row[0] ); ?></th><td><?php echo esc_html( $vkbm_pattern_row[1] ); ?></td></tr><?php endforeach; ?></tbody></table></figure>
<!-- /wp:table --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
