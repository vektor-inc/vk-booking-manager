<?php
/**
 * 会員のチケット管理画面。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\Bookings\Reserver_Matcher;

// 専用テーブルは整合性確認の都度読み書きし、キャッシュしない。
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** 付与と変更を専用画面に集約する。 */
class Ticket_Admin {
	public const PAGE = 'vkbm-member-tickets';

	/** フックを登録する。 @return void */
	public function register(): void {
		add_action( 'pre_user_query', array( $this, 'member_search' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_vkbm_dismiss_ticket_notice', array( $this, 'dismiss_notice' ) );
		add_action( 'admin_menu', array( $this, 'menu' ), 21 );
		add_action( 'admin_post_vkbm_ticket_operation', array( $this, 'save' ) );
		add_action( 'edit_user_profile', array( $this, 'profile' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'save_post_' . Ticket_Types::POST_TYPE, array( $this, 'save_type' ), 20 );
		add_action( 'post_submitbox_misc_actions', array( $this, 'type_status' ) );
		add_filter( 'manage_' . Ticket_Types::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . Ticket_Types::POST_TYPE . '_posts_custom_column', array( $this, 'column' ), 20, 2 );
		add_action( 'edit_form_top', array( $this, 'type_notice' ) );
		add_filter( 'wp_list_table_show_post_checkbox', array( $this, 'type_checkbox' ), 10, 2 );
		add_filter( 'the_title', array( $this, 'type_title' ), 20, 2 );
	}

	/** メニューを登録する。 @return void */
	public function menu(): void {
		if ( Ticket_Grants::can_manage() ) {
			add_submenu_page( 'edit.php?post_type=vkbm_service_menu', __( 'Member tickets', 'vk-booking-manager' ), __( 'Member tickets', 'vk-booking-manager' ), \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS, self::PAGE, array( $this, 'render' ) );
		}
	}

	/**
	 * 管理画面のスタイルを読み込む。
	 *
	 * @return void
	 */
	public function enqueue(): void {
		$screen = get_current_screen();
		if ( $screen && ( false !== strpos( $screen->id, self::PAGE ) || 'user-edit' === $screen->id ) ) {
			wp_enqueue_script( 'vkbm-ticket-grant-preview', plugins_url( 'assets/js/ticket-grant-preview.js', VKBM_PLUGIN_FILE ), array(), VKBM_VERSION, true );
			wp_enqueue_style( 'vkbm-ticket-grants', plugins_url( 'build/assets/css/vkbm-ticket-grants.min.css', VKBM_PLUGIN_FILE ), array(), '1' );
		}
	}

	/**
	 * 会員画面のURLを返す。
	 *
	 * @param int   $id 会員ID。
	 * @param array $args 追加引数。
	 * @return string URL。
	 */
	public static function url( int $id = 0, array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => 'vkbm_service_menu',
					'page'      => self::PAGE,
					'member'    => $id,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/** 制限の開始を、登録済みの店舗へ知らせる。 @return void */
	public static function notice(): void {
		if ( ! Ticket_Grants::can_manage() || get_user_meta( get_current_user_id(), '_vkbm_ticket_notice_dismissed', true ) || ! (int) wp_count_posts( Ticket_Types::POST_TYPE )->publish ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=vkbm_dismiss_ticket_notice' ), 'vkbm-dismiss-ticket-notice' );
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Menus covered by tickets can now be booked only by members with an available ticket.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Check the eligible menus and member grants.', 'vk-booking-manager' ) . '</p><p><a href="' . esc_url( admin_url( 'edit.php?post_type=vkbm_ticket_type' ) ) . '">' . esc_html__( 'Ticket types', 'vk-booking-manager' ) . '</a> · <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Member tickets', 'vk-booking-manager' ) . '</a> · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'vk-booking-manager' ) . '</a></p></div>';
	}

	/** 開始通知を利用者単位で閉じる。 @return void */
	public function dismiss_notice(): void {
		if ( ! Ticket_Grants::can_manage() ) {
			wp_die( esc_html__( 'You cannot manage tickets for this member.', 'vk-booking-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'vkbm-dismiss-ticket-notice' );
		update_user_meta( get_current_user_id(), '_vkbm_ticket_notice_dismissed', '1' );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * POSTの文字列を取得する。
	 *
	 * @param string $key キー。
	 * @return string 値。
	 */
	private function posted( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 呼び出し元の save() で検証する。
	}

	/** nonceと操作IDを検証して保存する。 @return void */
	public function save(): void {
		if ( ! Ticket_Grants::can_manage() ) {
			wp_die( esc_html__( 'You cannot manage tickets for this member.', 'vk-booking-manager' ), '', array( 'response' => 403 ) );
		}
		$id        = absint( $this->posted( 'member' ) );
		$operation = $this->posted( 'operation_id' );
		check_admin_referer( 'vkbm-ticket-' . $id . '-' . $operation );
		// 操作IDは会員・操作者に署名されたnonceと組み合わせる。
		$input = array();
		foreach ( array( 'type_id', 'grant_id', 'movement_id', 'starts_on', 'uses', 'target_month', 'memo', 'reservations_token' ) as $key ) {
			$input[ $key ] = $this->posted( $key );
		}
		$result = ( new Ticket_Grants() )->write( $id, $this->posted( 'ticket_action' ), $input, $operation );
		if ( is_wp_error( $result ) ) {
			set_transient( 'vkbm_ticket_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
			wp_safe_redirect(
				self::url(
					$id,
					in_array( $this->posted( 'ticket_action' ), array( 'end', 'cancel' ), true ) ? array(
						'review_grant'  => absint( $input['grant_id'] ),
						'review_action' => $this->posted( 'ticket_action' ),
					) : array()
				)
			);
			exit;
		}
		wp_safe_redirect( self::url( $id, array( 'saved' => $this->posted( 'ticket_action' ) ) ) );
		exit;
	}

	/**
	 * 操作用フォームを開始する。
	 *
	 * @param int    $id 会員ID。
	 * @param string $action 操作。
	 * @param array  $values 固定値。
	 * @return void
	 */
	private function form( int $id, string $action, array $values = array() ): void {
		$operation = wp_generate_uuid4();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		foreach ( array_merge(
			array(
				'action'        => 'vkbm_ticket_operation',
				'member'        => $id,
				'ticket_action' => $action,
				'operation_id'  => $operation,
			),
			$values
		) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( 'vkbm-ticket-' . $id . '-' . $operation );
	}

	/** 画面を表示する。 @return void */
	public function render(): void {
		if ( ! Ticket_Grants::can_manage() ) {
			wp_die( esc_html__( 'You cannot manage tickets for this member.', 'vk-booking-manager' ) );
		}
		echo '<div class="wrap vkbm-member-tickets" data-back="' . esc_attr__( 'Back', 'vk-booking-manager' ) . '"><h1>' . esc_html__( 'Member tickets', 'vk-booking-manager' ) . '</h1>';
		$error = get_transient( 'vkbm_ticket_error_' . get_current_user_id() );
		if ( $error ) {
			delete_transient( 'vkbm_ticket_error_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
		$saved    = isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 結果の表示のみ。
		$messages = array(
			'grant'   => __( 'Ticket granted.', 'vk-booking-manager' ),
			'add'     => __( 'Uses added.', 'vk-booking-manager' ),
			'reverse' => __( 'Addition cancelled.', 'vk-booking-manager' ),
			'end'     => __( 'Ticket will end this month.', 'vk-booking-manager' ),
			'cancel'  => __( 'Ticket cancelled.', 'vk-booking-manager' ),
			'restore' => __( 'Ticket restored.', 'vk-booking-manager' ),
		);
		if ( isset( $messages[ $saved ] ) ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html( $messages[ $saved ] ) . '</p></div>';
		}
		if ( ! ( new Ticket_Store() )->upgrade() ) {
			echo '<p role="alert">' . esc_html__( 'Tickets could not be saved.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Please try again.', 'vk-booking-manager' ) . '</p></div>';
			return;
		}
		$id = isset( $_GET['member'] ) ? absint( $_GET['member'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示のみ。
		if ( $id ) {
			if ( ! Ticket_Grants::eligible( $id ) ) {
				wp_die( esc_html__( 'You cannot manage tickets for this member.', 'vk-booking-manager' ) );
			}
			$this->member( $id );
		} else {
			$this->listing();
		}
		echo '</div>';
	}

	/**
	 * 姓名・ふりがな・メールを会員一覧のページング前に検索する。
	 *
	 * @param \WP_User_Query $query 一覧クエリ。
	 * @return void
	 */
	public function member_search( \WP_User_Query $query ): void {
		global $wpdb;
		if ( $query->get( 'vkbm_ticket_ended' ) ) {
			$query->query_where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}vkbm_ticket_grants tg WHERE tg.user_id = {$wpdb->users}.ID AND (tg.cancelled_at IS NOT NULL OR tg.ends_on < %s))", current_datetime()->format( 'Y-m-d' ) );
		}
		if ( $query->get( 'vkbm_ticket_order' ) ) {
			// 表示名と同じ姓名の並びで、ページング前に並べる。
			$last                 = "COALESCE((SELECT TRIM(meta_value) FROM {$wpdb->usermeta} WHERE user_id = {$wpdb->users}.ID AND meta_key = 'last_name' LIMIT 1), '')";
			$first                = "COALESCE((SELECT TRIM(meta_value) FROM {$wpdb->usermeta} WHERE user_id = {$wpdb->users}.ID AND meta_key = 'first_name' LIMIT 1), '')";
			$query->query_orderby = "ORDER BY COALESCE(NULLIF(TRIM(CONCAT({$last}, ' ', {$first})), ''), NULLIF((SELECT TRIM(meta_value) FROM {$wpdb->usermeta} WHERE user_id = {$wpdb->users}.ID AND meta_key = 'vkbm_kana_name' LIMIT 1), ''), {$wpdb->users}.user_login), {$wpdb->users}.ID";
		}
		$search = $query->get( 'vkbm_ticket_search' );
		if ( is_string( $search ) && '' !== Reserver_Matcher::normalize_keyword( $search ) ) {
			$query->query_where .= ' AND ' . Reserver_Matcher::matching_sql( $search, $wpdb->users );
		}
	}

	/** 会員検索とページ単位の一覧を表示する。 @return void */
	private function listing(): void {
		$ended  = isset( $_GET['ticket_state'] ) && 'ended' === $_GET['ticket_state']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示だけの切り替え。
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type   = isset( $_GET['ticket_type'] ) ? absint( $_GET['ticket_type'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<form method="get"><input type="hidden" name="post_type" value="vkbm_service_menu"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><div class="vkbm-ticket-field"><label for="ticket-member-search">' . esc_html__( 'Search members', 'vk-booking-manager' ) . '<input id="ticket-member-search" name="s" value="' . esc_attr( $search ) . '"></label></div><div class="vkbm-ticket-filters">';
		echo '<div class="vkbm-ticket-field"><label>' . esc_html__( 'Ticket status', 'vk-booking-manager' ) . ' <select name="ticket_state"><option value="active" ' . selected( $ended, false, false ) . '>' . esc_html__( 'Active tickets', 'vk-booking-manager' ) . '</option><option value="ended" ' . selected( $ended, true, false ) . '>' . esc_html__( 'Ended tickets', 'vk-booking-manager' ) . '</option></select></label></div> ';
		echo '<div class="vkbm-ticket-field"><label>' . esc_html__( 'Ticket type', 'vk-booking-manager' ) . ' <select name="ticket_type"><option value="0">' . esc_html__( 'All ticket types', 'vk-booking-manager' ) . '</option>';
		foreach ( get_posts(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'numberposts' => -1,
			)
		) as $ticket_type ) {
			echo '<option value="' . esc_attr( $ticket_type->ID ) . '" ' . selected( $type, $ticket_type->ID, false ) . '>' . esc_html( $ticket_type->post_title ) . '</option>';
		}
		echo '</select></label></div> ';
		submit_button( __( 'Search', 'vk-booking-manager' ), 'secondary', '', false );
		echo '</div></form>';
		$args = array(
			'number'             => 30,
			'cache_results'      => false,
			'paged'              => $page,
			'vkbm_ticket_search' => $search,
			'vkbm_ticket_ended'  => $ended,
			'vkbm_ticket_order'  => true,
			'orderby'            => 'display_name',
			'order'              => 'ASC',
		);
		if ( $type ) {
			global $wpdb;
			$sql             = $ended ? "SELECT DISTINCT user_id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE type_id = %d AND (cancelled_at IS NOT NULL OR ends_on < %s)" : "SELECT DISTINCT user_id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE type_id = %d AND cancelled_at IS NULL AND (ends_on IS NULL OR ends_on >= %s)";
			$args['include'] = $wpdb->get_col( $wpdb->prepare( $sql, $type, current_datetime()->format( 'Y-m-d' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- 固定SQLの分岐。
			if ( ! $args['include'] ) {
				$args['include'] = array( 0 );
			}
		}
		$excluded = array();
		foreach ( wp_roles()->roles as $role => $definition ) {
			$caps = $definition['capabilities'];
			if ( ! empty( $caps['edit_posts'] ) || ! empty( $caps['vkbm_view_reservations'] ) || ! empty( $caps['vkbm_manage_own_reservations'] ) ) {
				$excluded[] = $role;
			}
		}
		$args['role__not_in'] = $excluded;
		$query                = new \WP_User_Query( $args );
		$users                = $query->get_results();
		// 会員・付与・増減をまとめて読み、行単位のDB問い合わせを避ける。
		$ids = array_map(
			static function ( $user ) {
				return (int) $user->ID;
			},
			$users
		);
		cache_users( $ids );
		$grants  = ( new Ticket_Grants() )->for_users( $ids );
		$grouped = array();
		foreach ( $grants as $grant ) {
			$grouped[ $grant['user_id'] ][] = $grant;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( 'Member', 'Ticket', 'Remaining uses', 'Expiry date', 'Ticket status' ) as $label ) {
			echo '<th>' . esc_html( $this->column_label( $label ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $users as $user ) {
			if ( ! Ticket_Grants::eligible( (int) $user->ID ) ) {
				continue;
			}
			$rows = array_filter(
				$grouped[ $user->ID ] ?? array(),
				static function ( $grant ) use ( $ended, $type ) {
					return ( ! $type || (int) $grant['type_id'] === $type ) && in_array( Ticket_Grants::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['state'], array( 'expired', 'ended', 'cancelled' ), true ) === $ended;
				}
			);
			foreach ( $rows ? $rows : array( null ) as $grant ) {
				echo '<tr><td data-label="' . esc_attr__( 'Member', 'vk-booking-manager' ) . '"><a href="' . esc_url( self::url( (int) $user->ID ) ) . '">' . esc_html( VKBM_Helper::get_user_display_name( $user ) ) . '</a><p>' . esc_html( $user->user_email ) . '</p><a href="' . esc_url( self::url( (int) $user->ID ) ) . '">' . esc_html__( 'Grant or change tickets', 'vk-booking-manager' ) . '</a></td>';
				if ( $grant ) {
					$this->ticket_cells( $grant );
				} else {
					echo '<td colspan="4">' . esc_html__( 'There are no tickets.', 'vk-booking-manager' ) . '</td>';
				}
				echo '</tr>';
			}
		}
		if ( ! $users ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No matching members.', 'vk-booking-manager' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo wp_kses_post(
			(string) paginate_links(
				array(
					'base'    => add_query_arg(
						'paged',
						'%#%',
						self::url(
							0,
							array(
								's'            => $search,
								'ticket_type'  => $type,
								'ticket_state' => $ended ? 'ended' : 'active',
							)
						)
					),
					'total'   => (int) ceil( $query->get_total() / 30 ),
					'current' => $page,
				)
			)
		);
	}

	/**
	 * 会員の付与と変更を表示する。
	 *
	 * @param int $id 会員ID。
	 * @return void
	 */
	private function member( int $id ): void {
		$user   = get_userdata( $id );
		$grants = ( new Ticket_Grants() )->for_users( array( $id ) );
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Member tickets', 'vk-booking-manager' ) . '</a></p><h2>' . esc_html( sprintf( /* translators: %s: 会員名。 */ __( 'Tickets for %s', 'vk-booking-manager' ), VKBM_Helper::get_user_display_name( $user ) ) ) . '</h2><p>' . esc_html( $user->user_email ) . '</p>';
		if ( current_user_can( 'edit_user', $id ) ) {
			echo '<p><a href="' . esc_url( get_edit_user_link( $id ) ) . '">' . esc_html__( 'Edit member information', 'vk-booking-manager' ) . '</a></p>';
		}
		echo '<section><h3>' . esc_html__( 'Active tickets', 'vk-booking-manager' ) . '</h3>';
		$this->table( $grants, true, $id, false );
		echo '</section>';
		$this->grant_form( $id, $grants );
		echo '<section><h3>' . esc_html__( 'Ended tickets', 'vk-booking-manager' ) . '</h3>';
		$this->table( $grants, true, $id, true );
		echo '</section><section><h3>' . esc_html__( 'Grant and change history', 'vk-booking-manager' ) . '</h3>';
		$this->history( $grants, $id );
		echo '</section>';
	}

	/**
	 * 状態名を返す。
	 *
	 * @param string $state 状態。
	 * @return string 表示名。
	 */
	private function state_label( string $state ): string {
		$labels = array(
			'active'    => __( 'Active', 'vk-booking-manager' ),
			'scheduled' => __( 'Not started', 'vk-booking-manager' ),
			'empty'     => __( 'Used up', 'vk-booking-manager' ),
			'ending'    => __( 'Ends this month', 'vk-booking-manager' ),
			'expired'   => __( 'Expired', 'vk-booking-manager' ),
			'ended'     => __( 'Ended', 'vk-booking-manager' ),
			'cancelled' => __( 'Ticket cancelled', 'vk-booking-manager' ),
		);
		return $labels[ $state ];
	}

	/**
	 * チケットの表を表示する。
	 *
	 * @param array $grants 付与一覧。
	 * @param bool  $actions 操作欄の有無。
	 * @param int   $id 会員ID。
	 * @param bool  $ended 終了分か。
	 * @return void
	 */
	private function table( array $grants, bool $actions, int $id = 0, bool $ended = false ): void {
		$today = current_datetime()->format( 'Y-m-d' );
		$rows  = array_filter(
			$grants,
			static function ( $grant ) use ( $today, $ended ) {
				return in_array( Ticket_Grants::balance( $grant, $today )['state'], array( 'expired', 'ended', 'cancelled' ), true ) === $ended;
			}
		);
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'There are no tickets.', 'vk-booking-manager' ) . '</p>';
			return;
		}
		echo '<table class="widefat vkbm-grants-table"><thead><tr><th>' . esc_html__( 'Ticket', 'vk-booking-manager' ) . '</th><th>' . esc_html__( 'Remaining uses', 'vk-booking-manager' ) . '</th><th>' . esc_html__( 'Expiry date', 'vk-booking-manager' ) . '</th><th>' . esc_html__( 'Ticket status', 'vk-booking-manager' ) . '</th>' . ( $actions ? '<th>' . esc_html__( 'Operation', 'vk-booking-manager' ) . '</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $rows as $grant ) {
			echo '<tr>';
			$this->ticket_cells( $grant );
			if ( $actions ) {
				echo '<td data-label="' . esc_attr__( 'Operation', 'vk-booking-manager' ) . '">';
				$this->controls( $grant, $id, $ended );
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * 共通の列名を返す。
	 *
	 * @param string $key 列。
	 * @return string 列名。
	 */
	private function column_label( string $key ): string {
		$labels = array(
			'Member'         => __( 'Member', 'vk-booking-manager' ),
			'Ticket'         => __( 'Ticket', 'vk-booking-manager' ),
			'Remaining uses' => __( 'Remaining uses', 'vk-booking-manager' ),
			'Expiry date'    => __( 'Expiry date', 'vk-booking-manager' ),
			'Ticket status'  => __( 'Ticket status', 'vk-booking-manager' ),
		);
		return $labels[ $key ];
	}

	/**
	 * 一覧と会員画面に共通のセルを表示する。
	 *
	 * @param array $grant 付与。
	 * @return void
	 */
	private function ticket_cells( array $grant ): void {
		$today = current_datetime()->format( 'Y-m-d' );
		echo '<td data-label="' . esc_attr__( 'Ticket', 'vk-booking-manager' ) . '">' . esc_html( $grant['name'] ) . '<p>' . esc_html( sprintf( /* translators: %s: 開始日または月。 */ 'monthly' === $grant['grant_mode'] ? __( 'From %s', 'vk-booking-manager' ) : __( 'Granted on %s', 'vk-booking-manager' ), wp_date( 'monthly' === $grant['grant_mode'] ? __( 'F Y', 'vk-booking-manager' ) : __( 'F j, Y', 'vk-booking-manager' ), Ticket_Grants::date( $grant['starts_on'] )->getTimestamp() ) ) ) . '</p></td><td data-label="' . esc_attr__( 'Remaining uses', 'vk-booking-manager' ) . '">';
		$this->remaining( $grant, $today );
		if ( 'monthly' === $grant['grant_mode'] && $grant['starts_on'] <= $today && ! in_array( Ticket_Grants::balance( $grant, $today )['state'], array( 'expired', 'ended', 'cancelled' ), true ) ) {
			$this->remaining( $grant, current_datetime()->modify( 'first day of next month' )->format( 'Y-m-d' ) );
		}
		echo '</td><td data-label="' . esc_attr__( 'Expiry date', 'vk-booking-manager' ) . '">' . esc_html( $grant['ends_on'] ? sprintf( /* translators: %s: 期限。 */ __( 'Until %s', 'vk-booking-manager' ), wp_date( __( 'F j, Y', 'vk-booking-manager' ), Ticket_Grants::date( $grant['ends_on'] )->getTimestamp() ) ) : __( 'While contracted', 'vk-booking-manager' ) ) . '</td><td data-label="' . esc_attr__( 'Ticket status', 'vk-booking-manager' ) . '">' . esc_html( $this->state_label( Ticket_Grants::balance( $grant, $today )['state'] ) ) . '</td>';
	}

	/**
	 * 月と残り回数を表示する。
	 *
	 * @param array  $grant 付与。
	 * @param string $day 判定日。
	 * @return void
	 */
	private function remaining( array $grant, string $day ): void {
		$balance = Ticket_Grants::balance( $grant, $day );
		$text    = null === $balance['remaining'] ? __( 'Unlimited', 'vk-booking-manager' ) : sprintf( /* translators: %d: 残り回数。 */ __( '%d uses remaining', 'vk-booking-manager' ), $balance['remaining'] );
		if ( 'monthly' === $grant['grant_mode'] && 'scheduled' === $balance['state'] ) {
			echo '<p>' . esc_html( sprintf( /* translators: 1: 開始月、2: 回数。 */ __( 'From %1$s: %2$s every month', 'vk-booking-manager' ), wp_date( __( 'F Y', 'vk-booking-manager' ), Ticket_Grants::date( $grant['starts_on'] )->getTimestamp() ), null === $grant['uses'] ? __( 'Unlimited', 'vk-booking-manager' ) : sprintf( /* translators: %d: 回数。 */ __( '%d uses', 'vk-booking-manager' ), $grant['uses'] ) ) ) . '</p>';
			// 開始月への追加も保存直後に見えるようにする。
			if ( 0 !== Ticket_Grants::balance( $grant, $grant['starts_on'] )['delta'] ) {
				$this->remaining( $grant, $grant['starts_on'] );
			}
			return;
		}
		if ( in_array( $balance['state'], array( 'expired', 'ended', 'cancelled' ), true ) ) {
			$text = '—';
		}
		$month_label = wp_date( __( 'F Y', 'vk-booking-manager' ), Ticket_Grants::date( $day )->getTimestamp() );
		foreach ( array(
			'this' => current_datetime(),
			'next' => current_datetime()->modify( 'first day of next month' ),
		) as $relative => $month ) {
			if ( substr( $day, 0, 7 ) === $month->format( 'Y-m' ) ) {
				$month_label = sprintf( /* translators: %s: 月。 */ 'this' === $relative ? __( 'This month (%s)', 'vk-booking-manager' ) : __( 'Next month (%s)', 'vk-booking-manager' ), wp_date( __( 'F', 'vk-booking-manager' ), Ticket_Grants::date( $day )->getTimestamp() ) );
			}
		}
		echo '<p>' . esc_html( ( 'monthly' === $grant['grant_mode'] ? $month_label . ' ' : '' ) . $text ) . '</p>';
		// 残り回数を示さない月には、利用可能と誤認する内訳も出さない。
		if ( '—' === $text ) {
			return;
		}
		$breakdown  = Ticket_Grants::breakdown( $grant, $day );
		$additional = $breakdown['added'];
		$consumed   = $breakdown['used'];
		if ( null === $grant['uses'] ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %d: 使用回数。 */ __( 'Used for reservations: %d', 'vk-booking-manager' ), $consumed ) ) . '</p>';
		} elseif ( $additional || $consumed || ! empty( $grant['movements'] ) ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: 基本回数、2: 追加、3: 使用。 */ __( 'Base %1$s + additional %2$d − used for reservations %3$d', 'vk-booking-manager' ), null === $grant['uses'] ? __( 'Unlimited', 'vk-booking-manager' ) : $grant['uses'], $additional, $consumed ) ) . '</p>';
		}
	}

	/**
	 * 追加と終了の操作欄を表示する。
	 *
	 * @param array $grant 付与。
	 * @param int   $id 会員ID。
	 * @param bool  $ended 終了済みか。
	 * @return void
	 */
	private function controls( array $grant, int $id, bool $ended ): void {
		$months = Ticket_Grants::addition_months( $grant );
		if ( Ticket_Grants::can_adjust( $grant ) && ( 'once' === $grant['grant_mode'] || $months ) ) {
			echo '<details><summary>' . esc_html__( 'Add uses', 'vk-booking-manager' ) . '</summary>';
			$this->form( $id, 'add', array( 'grant_id' => $grant['id'] ) );
			$this->field( 'uses', __( 'Uses to add', 'vk-booking-manager' ), 'number', '1' );
			if ( 'monthly' === $grant['grant_mode'] ) {
				echo '<div class="vkbm-ticket-field"><label>' . esc_html__( 'Month', 'vk-booking-manager' ) . ' <select name="target_month">';
				foreach ( $months as $month ) {
					// 年をまたぐ選択肢も、対象の年月を区別できる表記にする。
					$label = wp_date( __( 'F Y', 'vk-booking-manager' ), Ticket_Grants::date( $month . '-01' )->getTimestamp() );
					echo '<option value="' . esc_attr( $month ) . '">' . esc_html( $label ) . '</option>';
				}
				echo '</select></label><p class="description">' . esc_html__( 'Uses apply only to the selected month and do not carry over.', 'vk-booking-manager' ) . '</p></div>';
			} else {
				echo '<p class="description">' . esc_html__( 'The expiry date does not change.', 'vk-booking-manager' ) . '</p>';
			}
			$this->field( 'memo', __( 'Memo (optional)', 'vk-booking-manager' ) );
			$balances = array( '' => Ticket_Grants::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['remaining'] );
			foreach ( $months as $month ) {
				$balances[ $month ] = Ticket_Grants::balance( $grant, $month . '-01' )['remaining'];
			}
			$preview = array(
				'add_balances' => $balances,
				/* translators: %d: 残り回数。 */
				'remaining'    => __( '%d uses remaining', 'vk-booking-manager' ),
			);
			echo '<p><output aria-live="polite" data-ticket-preview="' . esc_attr( wp_json_encode( $preview ) ) . '"></output></p>';
			submit_button( __( 'Add uses', 'vk-booking-manager' ), 'secondary', '', false );
			echo '</form></details>';
		}
		if ( $ended && ( ( $grant['ends_on'] && $grant['ends_on'] < current_datetime()->format( 'Y-m-d' ) ) || ! get_post_status( (int) $grant['type_id'] ) || 'trash' === get_post_status( (int) $grant['type_id'] ) ) ) {
			return;
		}
		if ( $ended && 'cancelled' !== Ticket_Grants::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['state'] ) {
			return;
		}
		$can_end = Ticket_Grants::can_end( $grant );
		$member  = VKBM_Helper::get_user_display_name( get_userdata( $id ) );
		$title   = sprintf( /* translators: 1: 会員名、2: チケット名。 */ $ended ? __( 'Restore %2$s for %1$s?', 'vk-booking-manager' ) : ( $can_end ? __( 'End %2$s for %1$s?', 'vk-booking-manager' ) : __( 'Cancel %2$s for %1$s?', 'vk-booking-manager' ) ), $member, $grant['name'] );
		echo '<details data-grant-id="' . esc_attr( (string) $grant['id'] ) . '" data-ticket-name="' . esc_attr( $grant['name'] ) . '" data-dialog-title="' . esc_attr( $title ) . '"><summary>' . esc_html( $ended ? __( 'Restore', 'vk-booking-manager' ) : ( $can_end ? __( 'End ticket', 'vk-booking-manager' ) : __( 'Cancel ticket', 'vk-booking-manager' ) ) ) . '</summary>';
		$this->form( $id, $ended ? 'restore' : ( $can_end ? 'end' : 'cancel' ), array( 'grant_id' => $grant['id'] ) );
		if ( ! $ended ) {
			if ( $can_end ) {
				echo '<div class="vkbm-ticket-field"><label><input type="radio" name="ticket_action" value="end" checked data-submit-label="' . esc_attr__( 'End at the end of this month', 'vk-booking-manager' ) . '"> ' . esc_html__( 'End at the end of this month', 'vk-booking-manager' ) . '</label><p class="description">' . esc_html( sprintf( /* translators: %s: 月末。 */ __( 'Usable until %s; it can be restored until then.', 'vk-booking-manager' ), wp_date( __( 'F j, Y', 'vk-booking-manager' ), current_datetime()->modify( 'last day of this month' )->getTimestamp() ) ) ) . '</p></div><div class="vkbm-ticket-field"><label><input type="radio" name="ticket_action" value="cancel" data-submit-label="' . esc_attr__( 'Cancel immediately', 'vk-booking-manager' ) . '"> ' . esc_html__( 'Cancel immediately', 'vk-booking-manager' ) . '</label><p class="description">' . esc_html__( 'The ticket becomes unusable.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Choose this for a ticket granted by mistake.', 'vk-booking-manager' ) . '</p></div>';
			} elseif ( 'monthly' === $grant['grant_mode'] ) {
				echo '<p>' . esc_html__( 'This ticket can be cancelled immediately.', 'vk-booking-manager' ) . '</p>';
			} else {
				$remaining = Ticket_Grants::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['remaining'];
				echo '<p>' . esc_html( null === $remaining ? __( 'The ticket becomes unusable.', 'vk-booking-manager' ) : sprintf( /* translators: %d: 回数。 */ __( '%d remaining uses will become unusable.', 'vk-booking-manager' ), $remaining ) ) . '</p>';
				if ( $grant['ends_on'] ) {
					echo '<p>' . esc_html( sprintf( /* translators: %s: 期限。 */ __( 'You can restore it until %s.', 'vk-booking-manager' ), wp_date( __( 'F j, Y', 'vk-booking-manager' ), Ticket_Grants::date( $grant['ends_on'] )->getTimestamp() ) ) ) . '</p>';
				}
			}
			foreach ( array( 'end', 'cancel' ) as $ending ) {
				$rows = Ticket_Grant_Cancellation::reservations( (int) $grant['id'], $ending );
				echo '<div data-ticket-cancellations="' . esc_attr( $ending ) . '"><input type="hidden" name="reservations_token" value="' . esc_attr( Ticket_Grant_Cancellation::token( (int) $grant['id'], $ending, $rows ) ) . '">';
				if ( $rows ) {
					echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: %d: 件数。 */ __( '%d reservations will be cancelled.', 'vk-booking-manager' ), count( $rows ) ) ) . '</p><ul>';
					foreach ( array_slice( $rows, 0, 5 ) as $row ) {
						$label = esc_html( $row['starts_at'] . ' ' . $row['post_title'] );
						if ( current_user_can( 'edit_post', (int) $row['ID'] ) ) {
							$label = '<a href="' . esc_url( get_edit_post_link( (int) $row['ID'], 'raw' ) ) . '" target="_blank" rel="noopener">' . $label . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'vk-booking-manager' ) . '</span></a>';
						}
						echo '<li>' . $label . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 各要素を個別にエスケープ済み。
					}
					if ( count( $rows ) > 5 ) {
						echo '<li>' . esc_html( sprintf( /* translators: %d: 件数。 */ __( 'And %d more', 'vk-booking-manager' ), count( $rows ) - 5 ) ) . '</li>';
					}
					echo '</ul><p>' . esc_html__( 'The member will receive cancellation notices.', 'vk-booking-manager' ) . ' ' . ( null !== $grant['uses'] ? esc_html__( 'Used reservations will return their uses to this ticket, but those uses will be unavailable together with the ticket.', 'vk-booking-manager' ) . ' ' : '' ) . esc_html__( 'Restoring the ticket will not automatically restore reservations.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Restore each reservation from its edit screen if needed.', 'vk-booking-manager' ) . '</p></div>';
				}
				echo '</div>';
			}
		}
		$this->field( 'memo', __( 'Memo (optional)', 'vk-booking-manager' ) );
		submit_button( $ended ? __( 'Restore', 'vk-booking-manager' ) : ( $can_end ? __( 'End at the end of this month', 'vk-booking-manager' ) : __( 'Cancel ticket', 'vk-booking-manager' ) ), 'secondary', '', false );
		echo '</form></details>';
		if ( ! $ended && $grant['ends_on'] && 'monthly' === $grant['grant_mode'] ) {
			$this->form( $id, 'restore', array( 'grant_id' => $grant['id'] ) );
			submit_button( __( 'Restore', 'vk-booking-manager' ), 'secondary', '', false );
			echo '</form>';
		}
	}

	/**
	 * 入力欄を表示する。
	 *
	 * @param string $name 名前。
	 * @param string $label ラベル。
	 * @param string $type 型。
	 * @param string $value 初期値。
	 * @param string $description 補足。
	 * @return void
	 */
	private function field( string $name, string $label, string $type = 'text', string $value = '', string $description = '' ): void {
		echo '<div class="vkbm-ticket-field"><label>' . esc_html( $label ) . '<input name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '" ' . ( 'number' === $type ? 'min="1" max="9999" required' : '' ) . '></label>' . ( $description ? '<p class="description">' . esc_html( $description ) . '</p>' : '' ) . '</div>';
	}

	/**
	 * 種類を選んで付与するフォームを表示する。
	 *
	 * @param int   $id 会員ID。
	 * @param array $grants 付与済みチケット。
	 * @return void
	 */
	private function grant_form( int $id, array $grants ): void {
		$types = get_posts(
			array(
				'post_type'   => Ticket_Types::POST_TYPE,
				'numberposts' => -1,
				'post_status' => 'publish',
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);
		echo '<section id="ticket-grant"><h3>' . esc_html__( 'Grant a new ticket', 'vk-booking-manager' ) . '</h3>';
		if ( ! $types ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'post-new.php?post_type=' . Ticket_Types::POST_TYPE ) ) . '">' . esc_html__( 'Add ticket type', 'vk-booking-manager' ) . '</a></p></section>';
			return;
		}
		$selected = isset( $_GET['type_id'] ) ? absint( $_GET['type_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<form method="get" action="#ticket-grant" data-ticket-type-picker>';
		foreach ( array(
			'page'      => self::PAGE,
			'post_type' => 'vkbm_service_menu',
			'member'    => $id,
		) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<p><label>' . esc_html__( 'Ticket type', 'vk-booking-manager' ) . ' <select name="type_id" required><option value="">' . esc_html__( 'Please select', 'vk-booking-manager' ) . '</option>';
		$rules = null;
		foreach ( $types as $type ) {
			if ( get_post_meta( $type->ID, '_vkbm_ticket_stopped', true ) ) {
				continue;
			}
			echo '<option value="' . esc_attr( $type->ID ) . '" ' . selected( $selected, $type->ID, false ) . '>' . esc_html( $type->post_title ) . '</option>';
			if ( $selected === $type->ID ) {
				$rules = get_post_meta( $type->ID, Ticket_Types::META_KEY, true );
			}
		}
		echo '</select></label></p>';
		submit_button( __( 'Choose ticket type', 'vk-booking-manager' ), 'secondary', '', false );
		echo '</form>';
		if ( is_array( $rules ) && ! is_wp_error( Ticket_Types::validate( $rules, $rules ) ) ) {
			$this->form( $id, 'grant', array( 'type_id' => $selected ) );
			foreach ( $grants as $grant ) {
				if ( (int) $grant['type_id'] === $selected && ! in_array( Ticket_Grants::balance( $grant, current_datetime()->format( 'Y-m-d' ) )['state'], array( 'expired', 'ended', 'cancelled' ), true ) ) {
					echo '<p>' . esc_html__( 'This member already uses this ticket type.', 'vk-booking-manager' ) . ' ' . ( 'once' === $rules['grant_mode'] ? esc_html__( 'Granting it adds another ticket.', 'vk-booking-manager' ) : '' ) . '</p>';
					break;
				}
			}
			if ( 'monthly' === $rules['grant_mode'] ) {
				echo '<div class="vkbm-ticket-field"><label>' . esc_html__( 'Starting month', 'vk-booking-manager' ) . ' <select name="starts_on">';
				$first = current_datetime()->modify( 'first day of this month' );
				for ( $i = 0; $i <= 12; ++$i ) {
					echo '<option value="' . esc_attr( $first->modify( '+' . $i . ' months' )->format( 'Y-m' ) ) . '">' . esc_html( 0 === $i ? sprintf( /* translators: %s: 開始月。 */ __( 'Starting this month (%s)', 'vk-booking-manager' ), wp_date( __( 'F Y', 'vk-booking-manager' ), $first->getTimestamp() ) ) : wp_date( __( 'F Y', 'vk-booking-manager' ), $first->modify( '+' . $i . ' months' )->getTimestamp() ) ) . '</option>';
				}
				echo '</select></label><p class="description">' . esc_html__( 'The first month receives the full number of uses.', 'vk-booking-manager' ) . '</p></div>';
			} else {
				$this->field( 'starts_on', __( 'Grant date', 'vk-booking-manager' ), 'date', current_datetime()->format( 'Y-m-d' ) );
				if ( null !== $rules['uses'] ) {
					$this->field( 'uses', __( 'Granted uses', 'vk-booking-manager' ), 'number', (string) $rules['uses'] );
				}
			}
			$this->field( 'memo', __( 'Memo (optional)', 'vk-booking-manager' ), 'text', '', __( 'Only your staff can see this memo.', 'vk-booking-manager' ) );
			$preview = array_merge(
				$rules,
				array(
					/* translators: %d: 残り回数。 */
					'name'                     => html_entity_decode( get_the_title( $selected ), ENT_QUOTES, 'UTF-8' ),
					'today'                    => current_datetime()->format( 'Y-m-d' ),
					'locale'                   => str_replace( '_', '-', determine_locale() ),
					/* translators: 1: 回数、2: 開始月。 */
					'monthly_format'           => __( 'After granting, %1$s is available every month from %2$s.', 'vk-booking-manager' ),
					/* translators: %s: 開始月。 */
					'monthly_unlimited_format' => __( 'From %s, you can use this ticket without a limit every month.', 'vk-booking-manager' ),
					/* translators: %d: 回数。 */
					'uses_format'              => __( '%d uses', 'vk-booking-manager' ),
					'continues'                => __( 'Continues until ended.', 'vk-booking-manager' ),
					/* translators: %d: 残り回数。 */
					'remaining'                => __( '%d uses remaining', 'vk-booking-manager' ),
					'unlimited'                => __( 'Unlimited', 'vk-booking-manager' ),
					'contracted'               => __( 'While contracted', 'vk-booking-manager' ),
					/* translators: 1: 残り回数、2: 有効期限。 */
					'format'                   => __( 'After granting: %1$s / %2$s', 'vk-booking-manager' ),
				)
			);
			echo '<p><output aria-live="polite" data-ticket-preview="' . esc_attr( wp_json_encode( $preview ) ) . '"></output></p>';
			submit_button( __( 'Grant ticket', 'vk-booking-manager' ) );
			echo '</form>';
		}
		echo '</section>';
	}

	/**
	 * 変更記録を表示する。
	 *
	 * @param array $grants 付与一覧。
	 * @param int   $id 会員ID。
	 * @return void
	 */
	private function history( array $grants, int $id ): void {
		$actors            = array();
		$entries           = array();
		$indexed           = array();
		$reversed_by_grant = array();
		foreach ( $grants as $grant ) {
			$indexed[ $grant['id'] ]           = $grant;
			$reversed_by_grant[ $grant['id'] ] = array_flip( array_filter( array_column( $grant['movements'], 'reverses_id' ) ) );
			foreach ( $grant['movements'] as $movement ) {
				$actors[]  = $movement['actor_id'];
				$entries[] = $movement;
			}
		}
		cache_users( array_unique( $actors ) );
		usort(
			$entries,
			static function ( $a, $b ) {
				return (int) $b['id'] <=> (int) $a['id'];
			}
		);
		echo '<table class="widefat"><thead><tr><th>' . esc_html__( 'Date', 'vk-booking-manager' ) . '</th><th>' . esc_html__( 'Operation', 'vk-booking-manager' ) . '</th><th>' . esc_html__( 'Memo (optional)', 'vk-booking-manager' ) . '</th><th>' . esc_html__( 'Changed by', 'vk-booking-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $entries as $movement ) {
			$grant   = $indexed[ $movement['grant_id'] ];
			$actor   = get_userdata( (int) $movement['actor_id'] );
			$content = Ticket_Grants::operation_label( $movement['kind'], $grant['name'] );
			if ( in_array( $movement['kind'], array( 'grant', 'add', 'reverse', 'consume', 'return' ), true ) ) {
				$uses     = in_array( $movement['kind'], array( 'consume', 'return' ), true ) ? 1 : ( 'grant' === $movement['kind'] ? $grant['uses'] : abs( (int) $movement['delta'] ) );
				$content .= ' (' . ( null === $uses ? __( 'Unlimited', 'vk-booking-manager' ) : sprintf( /* translators: %d: 回数。 */ __( '%d uses', 'vk-booking-manager' ), $uses ) ) . ')';
			}
			if ( $movement['target_month'] ) {
				$content .= ' (' . wp_date( __( 'F Y', 'vk-booking-manager' ), Ticket_Grants::date( $movement['target_month'] . '-01' )->getTimestamp() ) . ')';
			} elseif ( 'end' === $movement['kind'] ) {
				$content .= ' (' . wp_date( __( 'F Y', 'vk-booking-manager' ), strtotime( $movement['created_at'] . ' UTC' ) ) . ')';
			}
			echo '<tr><td data-label="' . esc_attr__( 'Date', 'vk-booking-manager' ) . '">' . esc_html( wp_date( __( 'F j, Y', 'vk-booking-manager' ) . ' H:i', strtotime( $movement['created_at'] . ' UTC' ) ) ) . '</td><td data-label="' . esc_attr__( 'Operation', 'vk-booking-manager' ) . '">' . esc_html( $content );
			if ( ! empty( $movement['booking_id'] ) && current_user_can( 'edit_post', (int) $movement['booking_id'] ) ) {
				echo ' <a href="' . esc_url( get_edit_post_link( (int) $movement['booking_id'] ) ) . '">' . esc_html( sprintf( /* translators: %d: 予約番号。 */ __( 'Reservation #%d', 'vk-booking-manager' ), $movement['booking_id'] ) ) . '</a>';
			}
			if ( Ticket_Grants::can_reverse( $grant, $movement ) && ! isset( $reversed_by_grant[ $grant['id'] ][ $movement['id'] ] ) ) {
				$this->form(
					$id,
					'reverse',
					array(
						'grant_id'    => $grant['id'],
						'movement_id' => $movement['id'],
					)
				);
				submit_button( __( 'Cancel this addition', 'vk-booking-manager' ), 'secondary', '', false );
				echo '</form>';
			}
			echo '</td><td data-label="' . esc_attr__( 'Memo (optional)', 'vk-booking-manager' ) . '">' . esc_html( $movement['memo'] ) . '</td><td data-label="' . esc_attr__( 'Changed by', 'vk-booking-manager' ) . '">' . esc_html( $actor ? VKBM_Helper::get_user_display_name( $actor ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * ユーザー編集には要約だけを表示する。
	 *
	 * @param \WP_User $user 会員。
	 * @return void
	 */
	public function profile( \WP_User $user ): void {
		if ( ! Ticket_Grants::can_manage() || get_current_user_id() === $user->ID || ! Ticket_Grants::eligible( (int) $user->ID ) || ! wp_count_posts( Ticket_Types::POST_TYPE )->publish ) {
			return;
		}
		echo '<div class="vkbm-member-tickets"><h2>' . esc_html__( 'Member tickets', 'vk-booking-manager' ) . '</h2>';
		$this->table( ( new Ticket_Grants() )->for_users( array( $user->ID ) ), false );
		echo '<p><a class="button" href="' . esc_url( self::url( (int) $user->ID ) ) . '">' . esc_html__( 'Grant or change tickets', 'vk-booking-manager' ) . '</a></p></div>';
	}

	/**
	 * 新しい付与の停止設定を保存する。
	 *
	 * @param int $id 種類ID。
	 * @return void
	 */
	public function save_type( int $id ): void {
		if ( isset( $_POST['vkbm_ticket_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vkbm_ticket_nonce'] ) ), 'vkbm_ticket' ) && current_user_can( Ticket_Types::CAPABILITY ) && ! wp_is_post_revision( $id ) && ! wp_is_post_autosave( $id ) ) {
			update_post_meta( $id, '_vkbm_ticket_stopped', isset( $_POST['vkbm_ticket_stopped'] ) ? '1' : '' );
		}
	}

	/** 停止設定と変更の影響を表示する。 @return void */
	public function type_status(): void {
		global $post;
		if ( ! $post || Ticket_Types::POST_TYPE !== $post->post_type ) {
			return;
		}
		echo '<div class="vkbm-ticket-field vkbm-ticket-stop"><label><input type="checkbox" name="vkbm_ticket_stopped" value="1" ' . checked( '1', get_post_meta( $post->ID, '_vkbm_ticket_stopped', true ), false ) . '> ' . esc_html__( 'Stop new grants', 'vk-booking-manager' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Previously granted tickets remain usable.', 'vk-booking-manager' ) . '</p></div>';
	}

	/**
	 * 利用中の種類のチェック欄を外す。
	 *
	 * @param bool     $show 表示するか。
	 * @param \WP_Post $post 投稿。
	 * @return bool 表示するか。
	 */
	public function type_checkbox( bool $show, \WP_Post $post ): bool {
		return Ticket_Types::POST_TYPE === $post->post_type && ! empty( Ticket_Grants::active_counts()[ $post->ID ] ) ? false : $show;
	}

	/**
	 * 種類の編集上部で変更の影響を知らせる。
	 *
	 * @param \WP_Post $post 投稿。
	 * @return void
	 */
	public function type_notice( \WP_Post $post ): void {
		$count = Ticket_Types::POST_TYPE === $post->post_type ? ( Ticket_Grants::active_counts()[ $post->ID ] ?? 0 ) : 0;
		if ( ! $count ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html( sprintf( /* translators: %d: 会員数。 */ __( '%d members are using this ticket.', 'vk-booking-manager' ), $count ) ) . ' <a href="' . esc_url( self::url( 0, array( 'ticket_type' => $post->ID ) ) ) . '">' . esc_html__( 'View members', 'vk-booking-manager' ) . '</a></p><p>' . esc_html__( 'Granted names, uses and periods stay unchanged; eligible service menus follow the current settings.', 'vk-booking-manager' ) . '</p><p>' . esc_html__( 'This type cannot be deleted while members are using it.', 'vk-booking-manager' ) . ' ' . esc_html__( 'To stop offering it, select Stop new grants.', 'vk-booking-manager' ) . '</p></div>';
	}

	/**
	 * 利用中の人数の列を加える。
	 *
	 * @param array $columns 列。
	 * @return array 列。
	 */
	public function columns( array $columns ): array {
		$columns['active_members'] = __( 'Members using this type', 'vk-booking-manager' );
		return $columns;
	}

	/**
	 * 人数のリンクを表示する。
	 *
	 * @param string $column 列名。
	 * @param int    $id 種類ID。
	 * @return void
	 */
	public function column( string $column, int $id ): void {
		if ( 'active_members' === $column ) {
			static $counts = null;
			if ( null === $counts ) {
				$counts = Ticket_Grants::active_counts();
			}
			echo '<a href="' . esc_url( self::url( 0, array( 'ticket_type' => $id ) ) ) . '">' . esc_html( (string) ( $counts[ $id ] ?? 0 ) ) . '</a>';
		}
	}

	/**
	 * 種類一覧で付与停止中の印を出す。
	 *
	 * @param mixed $title 名前。
	 * @param mixed $id 種類ID。省略時は0。
	 * @return mixed 名前。
	 */
	public function type_title( $title, $id = 0 ) {
		$screen = is_admin() && function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'edit-' . Ticket_Types::POST_TYPE === $screen->id && get_post_meta( absint( $id ), '_vkbm_ticket_stopped', true ) ? $title . ' — ' . __( 'New grants stopped', 'vk-booking-manager' ) : $title;
	}
}
