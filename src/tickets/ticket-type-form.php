<?php
/**
 * チケット条件の編集フォーム。
 *
 * @package VKBookingManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- render() のローカルスコープで読み込むテンプレート。

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( 'menus' === $section ) {
	$menus  = get_posts(
		array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => 'title',
			'order'       => 'ASC',
		)
	);
	$groups = array();
	foreach ( $menus as $ticket_menu ) {
		if ( ! self::available_menu( $ticket_menu->ID ) ) {
			continue;
		}
		$terms              = get_the_terms( $ticket_menu->ID, 'vkbm_service_menu_group' );
		$group              = $terms && ! is_wp_error( $terms ) ? $terms[0]->name : __( 'Other', 'vk-booking-manager' );
		$groups[ $group ][] = $ticket_menu;
	}
}
?>
<div class="vkbm-ticket-form">
<?php if ( 'rules' === $section ) : ?>
	<div class="vkbm-ticket-rules">
		<div class="vkbm-ticket-field">
			<fieldset>
				<legend><?php esc_html_e( 'How uses are granted', 'vk-booking-manager' ); ?></legend>
				<div class="vkbm-ticket-options">
					<div><label><input type="radio" name="vkbm_ticket[grant_mode]" value="monthly" <?php checked( $rules['grant_mode'], 'monthly' ); ?>> <?php esc_html_e( 'Granted monthly', 'vk-booking-manager' ); ?></label>
					<p class="description"><?php esc_html_e( 'A fixed number of uses is granted every month.', 'vk-booking-manager' ); ?> <?php esc_html_e( 'Examples: four uses a month, unlimited use', 'vk-booking-manager' ); ?></p></div>
					<div><label><input type="radio" name="vkbm_ticket[grant_mode]" value="once" <?php checked( $rules['grant_mode'], 'once' ); ?>> <?php esc_html_e( 'Granted together at the start', 'vk-booking-manager' ); ?></label>
					<p class="description"><?php esc_html_e( 'A fixed number of uses is granted once on the grant date.', 'vk-booking-manager' ); ?> <?php esc_html_e( 'Example: a ten-use ticket', 'vk-booking-manager' ); ?></p></div>
				</div>
			</fieldset>
			<p class="vkbm-ticket-error" data-error="grant_mode" hidden></p>
		</div>
		<div class="vkbm-ticket-field">
			<fieldset>
				<legend><?php esc_html_e( 'Uses', 'vk-booking-manager' ); ?></legend>
				<div class="vkbm-ticket-options">
					<div><label><input type="radio" name="vkbm_ticket[unlimited]" value="0" <?php checked( null !== $rules['uses'] ); ?>> <?php esc_html_e( 'Set number of uses', 'vk-booking-manager' ); ?></label>
					<div id="vkbm-ticket-count" class="vkbm-ticket-input-group"><span data-monthly><?php esc_html_e( 'Monthly', 'vk-booking-manager' ); ?></span><span data-once><?php esc_html_e( 'Total', 'vk-booking-manager' ); ?></span> <input aria-label="<?php esc_attr_e( 'Number of uses', 'vk-booking-manager' ); ?>" type="number" min="1" max="9999" step="1" name="vkbm_ticket[uses]" value="<?php echo esc_attr( $rules['uses'] ?? 2 ); ?>"> <span><?php esc_html_e( 'uses', 'vk-booking-manager' ); ?></span></div>
					<p class="vkbm-ticket-error" data-error="uses" hidden><?php esc_html_e( 'Enter a number of uses from 1 to 9999.', 'vk-booking-manager' ); ?></p>
					</div>
					<label><input type="radio" name="vkbm_ticket[unlimited]" value="1" <?php checked( null === $rules['uses'] ); ?>> <?php esc_html_e( 'Unlimited', 'vk-booking-manager' ); ?></label>
				</div>
			</fieldset>
		</div>
		<div class="vkbm-ticket-field">
			<label for="vkbm-ticket-validity"><?php esc_html_e( 'Validity', 'vk-booking-manager' ); ?></label>
			<div id="vkbm-ticket-month-validity"><?php esc_html_e( 'First through last day of that month', 'vk-booking-manager' ); ?><p class="description"><?php esc_html_e( 'Unused uses do not carry over to the next month.', 'vk-booking-manager' ); ?></p></div>
			<div id="vkbm-ticket-contract-validity"><?php esc_html_e( 'While contracted', 'vk-booking-manager' ); ?><p class="description"><?php esc_html_e( 'Select the starting month when granting the ticket to a member.', 'vk-booking-manager' ); ?></p></div>
			<span data-once class="vkbm-ticket-input-group"><?php esc_html_e( 'From the grant date', 'vk-booking-manager' ); ?> <input id="vkbm-ticket-validity" type="number" min="1" max="9999" step="1" name="vkbm_ticket[validity_value]" value="<?php echo esc_attr( $rules['validity_value'] ?? 3 ); ?>"> <select aria-label="<?php esc_attr_e( 'Validity unit', 'vk-booking-manager' ); ?>" name="vkbm_ticket[validity_unit]"><option value="months" <?php selected( $rules['validity_unit'], 'months' ); ?>><?php esc_html_e( 'Months', 'vk-booking-manager' ); ?></option><option value="days" <?php selected( $rules['validity_unit'], 'days' ); ?>><?php esc_html_e( 'Days', 'vk-booking-manager' ); ?></option></select></span>
			<p class="vkbm-ticket-error" data-error="validity_value" hidden><?php esc_html_e( 'Enter a validity period from 1 to 9999.', 'vk-booking-manager' ); ?></p>
			<p class="description" data-once><?php esc_html_e( 'This ticket can be used for reservation dates within this period.', 'vk-booking-manager' ); ?></p>
		</div>
	</div>
<?php else : ?>
	<div class="vkbm-ticket-menu-settings vkbm-ticket-field">
		<p><?php /* translators: %s: 店舗が設定したメニューの呼び方。 */ echo esc_html( vkbm_get_admin_menu_label_text( __( 'Select the service menus this ticket can be used for.', 'vk-booking-manager' ), __( 'Select the %s this ticket can be used for.', 'vk-booking-manager' ) ) ); ?></p>
		<p><?php /* translators: %s: 店舗が設定したメニューの呼び方。 */ echo esc_html( vkbm_get_admin_menu_label_text( __( 'These service menus require a member with an available ticket.', 'vk-booking-manager' ), __( 'These %s require a member with an available ticket.', 'vk-booking-manager' ) ) ); ?></p>
		<label for="vkbm-ticket-search"><?php esc_html_e( 'Filter by name', 'vk-booking-manager' ); ?></label>
		<input type="search" id="vkbm-ticket-search">
		<p aria-live="polite"><span id="vkbm-ticket-selected">0</span> <?php esc_html_e( 'selected', 'vk-booking-manager' ); ?></p>
		<div class="vkbm-ticket-menus">
		<?php foreach ( $groups as $group => $items ) : ?>
			<fieldset class="vkbm-ticket-menu-group"><legend><?php echo esc_html( $group ); ?></legend>
			<?php foreach ( $items as $ticket_menu ) : ?>
				<label><input type="checkbox" name="vkbm_ticket[menu_ids][]" value="<?php echo esc_attr( $ticket_menu->ID ); ?>" <?php checked( in_array( $ticket_menu->ID, array_map( 'intval', $rules['menu_ids'] ), true ) ); ?>> <?php echo esc_html( $ticket_menu->post_title ); ?></label>
			<?php endforeach; ?>
			</fieldset>
		<?php endforeach; ?>
		<?php foreach ( $rules['menu_ids'] as $menu_id ) : ?>
			<?php if ( ! self::available_menu( (int) $menu_id ) ) : ?>
				<?php $menu_title = \VKBookingManager\PostTypes\Service_Menu_Post_Type::POST_TYPE === get_post_type( (int) $menu_id ) ? get_the_title( (int) $menu_id ) : ''; ?>
			<label><input type="checkbox" name="vkbm_ticket[menu_ids][]" checked value="<?php echo esc_attr( $menu_id ); ?>"> <?php echo esc_html( ( '' !== $menu_title ? $menu_title : '#' . $menu_id ) . ' — ' . __( 'Unavailable', 'vk-booking-manager' ) ); ?></label>
			<?php endif; ?>
		<?php endforeach; ?>
		</div>
		<p class="vkbm-ticket-error" data-error="menu_ids" hidden><?php /* translators: %s: 店舗が設定したメニューの呼び方。 */ echo esc_html( vkbm_get_admin_menu_label_text( __( 'Select at least one service menu.', 'vk-booking-manager' ), __( 'Select at least one %s.', 'vk-booking-manager' ) ) ); ?></p>
		<?php if ( ! array_filter( array_map( 'intval', $rules['menu_ids'] ), array( self::class, 'available_menu' ) ) && $rules['menu_ids'] ) : ?>
		<p><?php /* translators: %s: 店舗が設定したメニューの呼び方。 */ echo esc_html( vkbm_get_admin_menu_label_text( __( 'Please select service menus again.', 'vk-booking-manager' ), __( 'Please select %s again.', 'vk-booking-manager' ) ) ); ?></p>
		<?php endif; ?>
		<?php if ( ! $groups ) : ?>
		<p><a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=vkbm_service_menu' ) ); ?>"><?php /* translators: %s: 店舗が設定したメニューの呼び方。 */ echo esc_html( vkbm_get_admin_menu_label_text( __( 'Add a service menu', 'vk-booking-manager' ), __( 'Add %s', 'vk-booking-manager' ) ) ); ?></a></p>
		<?php endif; ?>
<p><?php esc_html_e( 'For ticket-only services, select Hide price in the service menu settings.', 'vk-booking-manager' ); ?> <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=vkbm_service_menu' ) ); ?>"><?php esc_html_e( 'Service menus', 'vk-booking-manager' ); ?></a></p>

	</div>
<?php endif; ?>
	<?php foreach ( $errors as $field => $messages ) : ?>
		<?php
		if ( 'post_title' === $field || ( 'menu_ids' === $field ) !== ( 'menus' === $section ) ) {
			continue;
		}
		?>
		<p class="vkbm-ticket-error" data-server-error="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( implode( ' ', $messages ) ); ?></p>
	<?php endforeach; ?>
</div>
