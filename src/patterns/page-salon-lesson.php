<?php
/**
 * Title: Full page: Treatment or lesson at your shop
 * Slug: vk-booking-manager/page-salon-lesson
 * Description: A whole page for a treatment or a lesson that customers visit you for, with an introduction, who it suits, a usage guide, the flow, the staff, notes, and frequently asked questions.
 * Categories: vk-booking-manager-full-page
 * Keywords: full page, salon, lesson, clinic, template
 * Layout: stack
 * Images: photo, person
 * Scope: page
 *
 * @package VKBookingManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 先頭コメントの文字列は POT に拾われないため、同じ原文と文脈で翻訳関数にも渡す（片方だけ変えると訳が外れる）。
$vkbm_pattern_header_strings = array(
	_x( 'Full page: Treatment or lesson at your shop', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A whole page for a treatment or a lesson that customers visit you for, with an introduction, who it suits, a usage guide, the flow, the staff, notes, and frequently asked questions.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'full page', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'template', 'Pattern keyword', 'vk-booking-manager' ),
);
?>
<!-- wp:pattern {"slug":"vk-booking-manager/photo-introduction"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/recommended-for"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/usage-guide"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/flow-three-steps"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/staff-introduction"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/notice-box"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/faq-accordion"} /-->
