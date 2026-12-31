<?php
/**
 * Title: Overview: Basic information table for lodging and facilities
 * Slug: vk-booking-manager/basic-information-table
 * Description: A table with the item names on the left that summarizes check-in, check-out, facilities, amenities, and payment for lodging or a rental facility, with times that should match the booking card.
 * Categories: vk-booking-manager-overview
 * Keywords: basic information, check-in, facilities, amenities, payment, table, lodging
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
	_x( 'Overview: Basic information table for lodging and facilities', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A table with the item names on the left that summarizes check-in, check-out, facilities, amenities, and payment for lodging or a rental facility, with times that should match the booking card.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'basic information', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'check-in', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'facilities', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'amenities', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'payment', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'table', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_rows           = array(
	array( __( 'Check-in', 'vk-booking-manager' ), __( 'From 00:00 to 00:00', 'vk-booking-manager' ) ),
	array( __( 'Check-out', 'vk-booking-manager' ), __( 'By 00:00', 'vk-booking-manager' ) ),
	array( __( 'Facilities', 'vk-booking-manager' ), __( 'Shared kitchen, washing machine, and lounge', 'vk-booking-manager' ) ),
	array( __( 'Amenities', 'vk-booking-manager' ), __( 'Towels and toiletries', 'vk-booking-manager' ) ),
	array( __( 'Payment', 'vk-booking-manager' ), __( 'Cash and credit cards', 'vk-booking-manager' ) ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Basic information', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:table {"hasFixedLayout":false,"className":"vkbm-pattern-table","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}}} -->
<figure class="wp-block-table vkbm-pattern-table" style="margin-top:var(--wp--preset--spacing--50)"><table><tbody><?php foreach ( $vkbm_pattern_rows as $vkbm_pattern_row ) : ?>
<tr><th scope="row"><?php echo esc_html( $vkbm_pattern_row[0] ); ?></th><td><?php echo esc_html( $vkbm_pattern_row[1] ); ?></td></tr><?php endforeach; ?></tbody></table></figure>
<!-- /wp:table -->
