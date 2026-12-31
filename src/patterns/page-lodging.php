<?php
/**
 * Title: Full page: Lodging plan
 * Slug: vk-booking-manager/page-lodging
 * Description: A whole page for a lodging plan, with an introduction, basic information, what is included in the fee, frequently asked questions, and access.
 * Categories: vk-booking-manager-full-page
 * Keywords: full page, lodging, plan, template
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
	_x( 'Full page: Lodging plan', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A whole page for a lodging plan, with an introduction, basic information, what is included in the fee, frequently asked questions, and access.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'full page', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'plan', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'template', 'Pattern keyword', 'vk-booking-manager' ),
);
?>
<!-- wp:pattern {"slug":"vk-booking-manager/photo-introduction"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/basic-information-table"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/included-and-not-included"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/faq-accordion"} /-->

<!-- wp:pattern {"slug":"vk-booking-manager/access-directions"} /-->
