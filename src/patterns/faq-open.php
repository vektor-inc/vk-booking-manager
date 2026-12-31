<?php
/**
 * Title: FAQ: Questions with the answers shown
 * Slug: vk-booking-manager/faq-open
 * Description: Frequently asked questions listed with every answer shown, using the VK Blocks New FAQ block, for when there are only three to five questions and you want all of them read.
 * Categories: vk-booking-manager-faq
 * Keywords: faq, questions, answers, activity, salon, lesson, lodging, clinic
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
	_x( 'FAQ: Questions with the answers shown', 'Pattern title', 'vk-booking-manager' ),
	_x( 'Frequently asked questions listed with every answer shown, using the VK Blocks New FAQ block, for when there are only three to five questions and you want all of them read.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'faq', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'questions', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'answers', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lodging', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_faqs           = array(
	array(
		'question' => __( 'Can I use this service for the first time?', 'vk-booking-manager' ),
		'answer'   => __( 'Yes, we explain everything from the beginning.', 'vk-booking-manager' ),
	),
	array(
		'question' => __( 'Can I ask questions partway through?', 'vk-booking-manager' ),
		'answer'   => __( 'Yes, please feel free to ask a staff member at any time.', 'vk-booking-manager' ),
	),
	array(
		'question' => __( 'Is there a parking lot?', 'vk-booking-manager' ),
		'answer'   => __( 'There is space for 0 cars on the premises.', 'vk-booking-manager' ),
	),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Frequently asked questions', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<?php
foreach ( $vkbm_pattern_faqs as $vkbm_pattern_index => $vkbm_pattern_faq ) :
	echo $vkbm_pattern_index ? '

' : '';
	?>
<!-- wp:vk-blocks/faq2 {"showContent":"disable"} -->
<div class="wp-block-vk-blocks-faq2 vk_faq  [accordion_trigger_switch]"><div class="vk_faq-header"></div><dl class="vk_faq-body"><!-- wp:vk-blocks/faq2-q -->
<dt class="wp-block-vk-blocks-faq2-q vk_faq_title" aria-label="Question"><!-- wp:paragraph -->
<p><?php echo esc_html( $vkbm_pattern_faq['question'] ); ?></p>
<!-- /wp:paragraph --></dt>
<!-- /wp:vk-blocks/faq2-q -->

<!-- wp:vk-blocks/faq2-a -->
<dd class="wp-block-vk-blocks-faq2-a vk_faq_content" aria-label="Answer"><!-- wp:paragraph -->
<p><?php echo esc_html( $vkbm_pattern_faq['answer'] ); ?></p>
<!-- /wp:paragraph --></dd>
<!-- /wp:vk-blocks/faq2-a --></dl><div class="vk_faq-footer"></div></div>
<!-- /wp:vk-blocks/faq2 --><?php endforeach; ?>
