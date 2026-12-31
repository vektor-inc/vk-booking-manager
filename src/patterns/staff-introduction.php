<?php
/**
 * Title: Introduction: Instructors and staff
 * Slug: vk-booking-manager/staff-introduction
 * Description: Two people side by side, each with a round face photo, a name, a role, and a short text, for introducing who is in charge of a lesson, a salon treatment, an activity, or a clinic service.
 * Categories: vk-booking-manager-introduction
 * Keywords: staff, instructor, profile, activity, salon, lesson, clinic
 * Layout: grid
 * Images: person
 * Scope: part
 *
 * @package VKBookingManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 先頭コメントの文字列は POT に拾われないため、同じ原文と文脈で翻訳関数にも渡す（片方だけ変えると訳が外れる）。
$vkbm_pattern_header_strings = array(
	_x( 'Introduction: Instructors and staff', 'Pattern title', 'vk-booking-manager' ),
	_x( 'Two people side by side, each with a round face photo, a name, a role, and a short text, for introducing who is in charge of a lesson, a salon treatment, an activity, or a clinic service.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'staff', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'instructor', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'profile', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_members        = array(
	array(
		'name' => __( 'Staff A', 'vk-booking-manager' ),
		'role' => __( 'Instructor', 'vk-booking-manager' ),
		'text' => __( 'I will support you carefully so that you can enjoy it even on your first visit.', 'vk-booking-manager' ),
	),
	array(
		'name' => __( 'Staff B', 'vk-booking-manager' ),
		'role' => __( 'Assistant', 'vk-booking-manager' ),
		'text' => __( 'Please talk to me about anything, even small things.', 'vk-booking-manager' ),
	),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Our staff', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:columns {"style":{"spacing":{"margin":{"top":"var:preset|spacing|50"},"blockGap":{"top":"var:preset|spacing|50","left":"var:preset|spacing|60"}}}} -->
<div class="wp-block-columns" style="margin-top:var(--wp--preset--spacing--50)">
<?php
foreach ( $vkbm_pattern_members as $vkbm_pattern_member ) :
	?>
	<!-- wp:column -->
<div class="wp-block-column"><!-- wp:image {"width":"160px","height":"160px","scale":"cover","sizeSlug":"full","linkDestination":"none","align":"center","className":"is-style-rounded","style":{"spacing":{"margin":{"bottom":"0"}}}} -->
<figure class="wp-block-image aligncenter size-full is-resized is-style-rounded" style="margin-bottom:0"><img src="<?php echo esc_url( \VKBookingManager\Patterns\Block_Patterns::get_placeholder_image_url() ); ?>" alt="" style="object-fit:cover;width:160px;height:160px"/></figure>
<!-- /wp:image -->

<!-- wp:heading {"level":3,"style":{"typography":{"textAlign":"center"},"spacing":{"margin":{"top":"var:preset|spacing|40","bottom":"0"}}}} -->
<h3 class="wp-block-heading has-text-align-center" style="margin-top:var(--wp--preset--spacing--40);margin-bottom:0"><?php echo esc_html( $vkbm_pattern_member['name'] ); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"style":{"typography":{"textAlign":"center"},"spacing":{"margin":{"top":"var:preset|spacing|20","bottom":"var:preset|spacing|30"}}},"fontSize":"small"} -->
<p class="has-text-align-center has-small-font-size" style="margin-top:var(--wp--preset--spacing--20);margin-bottom:var(--wp--preset--spacing--30)"><?php echo esc_html( $vkbm_pattern_member['role'] ); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"className":"vkbm-pattern-phrase","style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} -->
<p class="vkbm-pattern-phrase" style="margin-top:var(--wp--preset--spacing--30)"><?php echo esc_html( $vkbm_pattern_member['text'] ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --><?php endforeach; ?></div>
<!-- /wp:columns -->
