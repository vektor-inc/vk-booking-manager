<?php
/**
 * Title: Cancellation: Cancellation fee table
 * Slug: vk-booking-manager/cancellation-fee-table
 * Description: A table of the cancellation fee rate for each deadline, with a short note on what happens when the service is called off, for an activity, lodging, a lesson, a salon treatment, or a clinic service.
 * Categories: vk-booking-manager-options
 * Keywords: cancellation, cancellation fee, deadline, table, activity, salon, lesson, lodging, clinic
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
	_x( 'Cancellation: Cancellation fee table', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A table of the cancellation fee rate for each deadline, with a short note on what happens when the service is called off, for an activity, lodging, a lesson, a salon treatment, or a clinic service.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'cancellation', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'cancellation fee', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'deadline', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'table', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_rows           = array(
	array( __( 'Up to 0 days before', 'vk-booking-manager' ), __( 'No fee', 'vk-booking-manager' ) ),
	array( __( 'From 0 days before to the previous day', 'vk-booking-manager' ), __( '00% of the fee', 'vk-booking-manager' ) ),
	array( __( 'On the day', 'vk-booking-manager' ), __( '00% of the fee', 'vk-booking-manager' ) ),
	array( __( 'Without contacting us', 'vk-booking-manager' ), __( '00% of the fee', 'vk-booking-manager' ) ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Cancellation fees', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:table {"hasFixedLayout":false,"className":"vkbm-pattern-table","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}}} -->
<figure class="wp-block-table vkbm-pattern-table" style="margin-top:var(--wp--preset--spacing--50)"><table><thead><tr><th scope="col"><?php esc_html_e( 'When you cancel', 'vk-booking-manager' ); ?></th><th scope="col"><?php esc_html_e( 'Cancellation fee', 'vk-booking-manager' ); ?></th></tr></thead><tbody><?php foreach ( $vkbm_pattern_rows as $vkbm_pattern_row ) : ?>
<tr><th scope="row"><?php echo esc_html( $vkbm_pattern_row[0] ); ?></th><td><?php echo esc_html( $vkbm_pattern_row[1] ); ?></td></tr><?php endforeach; ?></tbody></table></figure>
<!-- /wp:table -->

<!-- wp:paragraph {"className":"vkbm-pattern-phrase","style":{"spacing":{"margin":{"top":"var:preset|spacing|40"}}}} -->
<p class="vkbm-pattern-phrase" style="margin-top:var(--wp--preset--spacing--40)"><?php esc_html_e( 'If we call off the service because of bad weather, there is no cancellation fee.', 'vk-booking-manager' ); ?></p>
<!-- /wp:paragraph -->
