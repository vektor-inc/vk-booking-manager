<?php
/**
 * Title: Overview: Guide to using the service
 * Slug: vk-booking-manager/usage-guide
 * Description: A heading and a bulleted list of what the service includes and the conditions for using it, for a salon treatment, a lesson, an activity, or a clinic service.
 * Categories: vk-booking-manager-overview
 * Keywords: guide, conditions, rules, list, activity, salon, lesson, clinic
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
	_x( 'Overview: Guide to using the service', 'Pattern title', 'vk-booking-manager' ),
	_x( 'A heading and a bulleted list of what the service includes and the conditions for using it, for a salon treatment, a lesson, an activity, or a clinic service.', 'Pattern description', 'vk-booking-manager' ),
	_x( 'guide', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'conditions', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'rules', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'list', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'activity', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'salon', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'lesson', 'Pattern keyword', 'vk-booking-manager' ),
	_x( 'clinic', 'Pattern keyword', 'vk-booking-manager' ),
);
$vkbm_pattern_guides         = array(
	__( 'The time shown includes preparation and changing clothes.', 'vk-booking-manager' ),
	__( 'Please arrive 00 minutes before the start time.', 'vk-booking-manager' ),
	__( 'Please let us know in advance about anything that concerns you about your physical condition.', 'vk-booking-manager' ),
	__( 'If you are going to be late, please contact us.', 'vk-booking-manager' ),
);
?>
<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e( 'Before you use this service', 'vk-booking-manager' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:list {"className":"vkbm-pattern-phrase"} -->
<?php
// 項目の間の空行と開き・閉じタグを、エディターの保存形式と同じにするため PHP で出力する。
echo '<ul class="wp-block-list vkbm-pattern-phrase">';
foreach ( $vkbm_pattern_guides as $vkbm_pattern_index => $vkbm_pattern_guide ) {
	echo $vkbm_pattern_index ? "\n\n" : '';
	echo "<!-- wp:list-item -->\n<li>" . esc_html( $vkbm_pattern_guide ) . "</li>\n<!-- /wp:list-item -->";
}
echo "</ul>\n";
?>
<!-- /wp:list -->
