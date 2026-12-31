<?php
/**
 * Title: FAQ: Questions that open and close
 * Slug: vk-booking-manager/faq-accordion
 * Description: A list of frequently asked questions whose answers open when clicked, for any kind of service such as activities, salons, lessons, lodging, or clinics.
 * Categories: vk-booking-manager-faq
 * Keywords: faq, questions, answers, accordion, activity, salon, lesson, lodging, clinic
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
	_x( 'FAQ: Questions that open and close', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A list of frequently asked questions whose answers open when clicked, for any kind of service such as activities, salons, lessons, lodging, or clinics.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'faq', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'questions', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'answers', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'accordion', 'Pattern keyword', 'vk-booking-manager' ),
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

<!-- wp:accordion {"style":{"spacing":{"margin":{"top":"var:preset|spacing|40"},"blockGap":"var:preset|spacing|30"}}} -->
<div role="group" class="wp-block-accordion" style="margin-top:var(--wp--preset--spacing--40)">
<?php
foreach ( $vkbm_pattern_faqs as $vkbm_pattern_faq ) :
	?>
	<!-- wp:accordion-item -->
<div class="wp-block-accordion-item"><!-- wp:accordion-heading -->
<h3 class="wp-block-accordion-heading"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title"><?php echo esc_html( $vkbm_pattern_faq['question'] ); ?></span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h3>
<!-- /wp:accordion-heading -->

<!-- wp:accordion-panel -->
<div role="region" class="wp-block-accordion-panel"><!-- wp:paragraph -->
<p><?php echo esc_html( $vkbm_pattern_faq['answer'] ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:accordion-panel --></div>
<!-- /wp:accordion-item --><?php endforeach; ?></div>
<!-- /wp:accordion -->
