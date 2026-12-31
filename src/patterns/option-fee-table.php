<?php
/**
 * Title: Options: Rental and option fee table
 * Slug: vk-booking-manager/option-fee-table
 * Description: A table that lists the names, fees, and notes of rental items and extra options, with fees that should match the booking card.
 * Categories: vk-booking-manager-options
 * Keywords: options, rental, fee, price, table, activity, salon, lesson, lodging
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
	_x( 'Options: Rental and option fee table', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A table that lists the names, fees, and notes of rental items and extra options, with fees that should match the booking card.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'options', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'rental', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'fee', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'price', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'table', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_rows           = array(
	array( __( 'Rental item A', 'vk-booking-manager' ), __( '0,000 yen', 'vk-booking-manager' ), __( 'Price per person', 'vk-booking-manager' ) ),
	array( __( 'Rental item B', 'vk-booking-manager' ), __( '0,000 yen', 'vk-booking-manager' ), __( 'Please reserve in advance', 'vk-booking-manager' ) ),
	array( __( 'Extra option', 'vk-booking-manager' ), __( '0,000 yen', 'vk-booking-manager' ), __( 'Price for every 00 minutes', 'vk-booking-manager' ) ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Rentals and options', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:table {"hasFixedLayout":false,"className":"vkbm-pattern-table vkbm-pattern-wide-table","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}}} -->
<figure class="wp-block-table vkbm-pattern-table vkbm-pattern-wide-table" style="margin-top:var(--wp--preset--spacing--50)"><table><thead><tr><th scope="col"><?php esc_html_e( 'Item', 'vk-booking-manager' ); ?></th><th scope="col"><?php esc_html_e( 'Fee', 'vk-booking-manager' ); ?></th><th scope="col"><?php esc_html_e( 'Notes', 'vk-booking-manager' ); ?></th></tr></thead><tbody><?php foreach ( $vkbm_pattern_rows as $vkbm_pattern_row ) : ?>
<tr><th scope="row"><?php echo esc_html( $vkbm_pattern_row[0] ); ?></th><td><?php echo esc_html( $vkbm_pattern_row[1] ); ?></td><td><?php echo esc_html( $vkbm_pattern_row[2] ); ?></td></tr><?php endforeach; ?></tbody></table></figure>
<!-- /wp:table -->
