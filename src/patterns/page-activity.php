<?php
/**
 * Title: Full page: Activity or experience
 * Slug: vk-booking-manager/page-activity
 * Description: A whole page for an activity or an experience, from photos and selling points through the flow of the day, the details, notes, cancellation fees, and frequently asked questions.
 * Categories: vk-booking-manager-full-page
 * Keywords: full page, activity, experience, template
 * Layout: stack
 * Images: photo
 * Scope: page
 *
 * @package VKBookingManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 先頭コメントの文字列は POT に拾われないため、同じ原文と文脈で翻訳関数にも渡す（片方だけ変えると訳が外れる）。
$vkbm_pattern_header_strings = array(
	_x( 'Full page: Activity or experience', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A whole page for an activity or an experience, from photos and selling points through the flow of the day, the details, notes, cancellation fees, and frequently asked questions.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'full page', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'experience', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'template', 'Pattern keyword', 'vk-booking-manager' ),
);
?>
<!-- wp:pattern {"slug":"vk-booking-manager/gallery-introduction"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/recommended-for"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/feature-three-rows"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/flow-numbered-steps"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/overview-table"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/notice-box"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/cancellation-fee-table"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/faq-accordion"} /-->
