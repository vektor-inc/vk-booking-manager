<?php
/**
 * 未完了の申し込み一覧。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Admin;

use VKBookingManager\Bookings\Guest_Request_Record;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Assets\Common_Styles;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_Query;
use DateTimeImmutable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** 予約と区別した管理画面。 */
class Guest_Request_Page {
	public const SLUG = 'vkbm-guest-requests';

	/** 管理画面のフックを登録する。 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 11 );
		add_action( 'admin_post_vkbm_delete_guest_request', array( $this, 'delete_request' ) );
		add_action( 'admin_notices', array( $this, 'booking_link' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * この一覧画面で管理画面のスタイルを読み込む。
	 *
	 * @param string $hook_suffix 管理画面のフック名。
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( Common_Styles::ADMIN_HANDLE );
	}

	/**
	 * 保存された希望日程をサイトのタイムゾーンで表示する。
	 *
	 * @param string $start 開始日時またはチェックイン日。
	 * @param string $end 終了日時またはチェックアウト日。
	 * @param bool   $lodging 宿泊なら true。
	 * @return string 表示用の日程。
	 */
	public static function format_schedule( string $start, string $end, bool $lodging ): string {
		if ( $lodging ) {
			return $start . ' – ' . $end;
		}
		try {
			$start_date = new DateTimeImmutable( $start, wp_timezone() );
			$end_date   = new DateTimeImmutable( $end, wp_timezone() );
		} catch ( \Exception $exception ) {
			return $start . ' – ' . $end;
		}
		$start_date = $start_date->setTimezone( wp_timezone() );
		$end_date   = $end_date->setTimezone( wp_timezone() );
		return $end_date->format( 'Y-m-d' ) === $start_date->format( 'Y-m-d' )
			? $start_date->format( 'Y-m-d H:i' ) . ' – ' . $end_date->format( 'H:i' )
			: $start_date->format( 'Y-m-d H:i' ) . ' – ' . $end_date->format( 'Y-m-d H:i' );
	}

	/** 予約メニューの下に一覧を追加する。 */
	public function menu(): void {
		// 予約の編集権限が無い閲覧担当者にも、入口となる BM 予約メニューを表示する。
		if ( current_user_can( Capabilities::VIEW_RESERVATIONS ) && ! current_user_can( Capabilities::MANAGE_RESERVATIONS ) ) {
			add_menu_page( __( 'BM Reservation', 'vk-booking-manager' ), __( 'BM Reservation', 'vk-booking-manager' ), Capabilities::VIEW_RESERVATIONS, self::SLUG, array( $this, 'render' ), 'dashicons-calendar-alt', 28 );
			return;
		}
		add_submenu_page( 'edit.php?post_type=vkbm_booking', __( 'Incomplete requests', 'vk-booking-manager' ), __( 'Incomplete requests', 'vk-booking-manager' ), Capabilities::VIEW_RESERVATIONS, self::SLUG, array( $this, 'render' ), 2 );
	}

	/** 予約一覧の見出し付近に導線を表示する。 */
	public function booking_link(): void {
		global $pagenow;
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit.php' !== $pagenow || 'vkbm_booking' !== $post_type || ! current_user_can( Capabilities::VIEW_RESERVATIONS ) ) {
			return;
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'View incomplete requests', 'vk-booking-manager' ) . '</a></p>';
	}

	/**
	 * 表示上の状態を期限から判定する。
	 *
	 * @param int $id 記録 ID。
	 * @return string 状態。
	 */
	public static function state( int $id ): string {
		$status = (string) Guest_Request_Record::value( $id, 'status' );
		if ( 'failed' === $status ) {
			return 'failed';
		}
		return (int) Guest_Request_Record::value( $id, 'expires_at' ) <= time() ? 'expired' : 'waiting';
	}

	/**
	 * 保存したエラーコードを管理者向けの理由に変換する。
	 *
	 * @param string $code エラーコード。
	 * @return string 表示する理由。
	 */
	public static function reason_label( string $code ): string {
		$labels = array(
			'booking_time_conflict'      => __( 'A reservation already exists for this customer at that time.', 'vk-booking-manager' ),
			'vkbm_booking_limit_reached' => __( 'The customer has reached the reservation limit.', 'vk-booking-manager' ),
			'guest_booking_disabled'     => __( 'Reservations are now limited to members.', 'vk-booking-manager' ),
			'vkbm_booking_not_accepted'  => __( 'Reservations for this customer are paused.', 'vk-booking-manager' ),
			'slot_unavailable'           => __( 'The requested time is no longer available.', 'vk-booking-manager' ),
			'staff_unavailable'          => __( 'The requested time is no longer available.', 'vk-booking-manager' ),
			'exclusive_unavailable'      => __( 'The requested time is no longer available.', 'vk-booking-manager' ),
			'capacity_exceeded'          => __( 'The requested time is no longer available.', 'vk-booking-manager' ),
			'resource_tag_unavailable'   => __( 'The requested time is no longer available.', 'vk-booking-manager' ),
		);
		return $labels[ $code ] ?? __( 'A reservation could not be created.', 'vk-booking-manager' );
	}

	/**
	 * 絞り込み条件を組み立てる。
	 *
	 * @param string $state 状態。
	 * @param array  $filters 絞り込み。
	 * @return array メタ検索条件。
	 */
	private function meta_query( string $state, array $filters ): array {
		$now   = time();
		$query = array(
			'relation' => 'AND',
			array(
				'key'     => Guest_Request_Record::META_PREFIX . 'delete_at',
				'value'   => $now,
				'compare' => '>',
				'type'    => 'NUMERIC',
			),
			array(
				'key'     => Guest_Request_Record::META_PREFIX . 'status',
				'value'   => 'preparing',
				'compare' => '!=',
			),
		);
		if ( 'failed' === $state ) {
			$query[] = array(
				'key'   => Guest_Request_Record::META_PREFIX . 'status',
				'value' => 'failed',
			);
		} elseif ( 'waiting' === $state || 'expired' === $state ) {
			$query[] = array(
				'key'     => Guest_Request_Record::META_PREFIX . 'status',
				'value'   => 'failed',
				'compare' => '!=',
			);
			$query[] = array(
				'key'     => Guest_Request_Record::META_PREFIX . 'expires_at',
				'value'   => $now,
				'compare' => 'expired' === $state ? '<=' : '>',
				'type'    => 'NUMERIC',
			);
		}
		if ( ! empty( $filters['menu'] ) ) {
			$query[] = array(
				'key'   => Guest_Request_Record::META_PREFIX . 'menu_id',
				'value' => (int) $filters['menu'],
			);
		}
		if ( ! empty( $filters['applied'] ) ) {
			// 直接渡された不正な日付で一覧を停止させない。
			try {
				$day_start = new DateTimeImmutable( $filters['applied'] . ' 00:00:00', wp_timezone() );
			} catch ( \Exception $exception ) {
				$day_start = null;
			}
			if ( $day_start && self::is_valid_date( $filters['applied'] ) ) {
				$day_end = $day_start->modify( '+1 day' )->modify( '-1 second' );
				$query[] = array(
					'key'     => Guest_Request_Record::META_PREFIX . 'created_at',
					'value'   => array( $day_start->getTimestamp(), $day_end->getTimestamp() ),
					'compare' => 'BETWEEN',
					'type'    => 'NUMERIC',
				);
			}
		}
		if ( ! empty( $filters['desired'] ) && self::is_valid_date( $filters['desired'] ) ) {
			$query[] = array(
				'relation' => 'OR',
				array(
					'key'     => Guest_Request_Record::META_PREFIX . 'start_at',
					'value'   => $filters['desired'],
					'compare' => 'LIKE',
				),
				array(
					'key'   => Guest_Request_Record::META_PREFIX . 'check_in_date',
					'value' => $filters['desired'],
				),
			);
		}
		return $query;
	}

	/**
	 * 絞り込み用の日付が実在するか判定する。
	 *
	 * @param string $value 日付文字列。
	 * @return bool 実在する日付なら true。
	 */
	private static function is_valid_date( string $value ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value )
			&& checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) );
	}

	/**
	 * 一覧を検索する。
	 *
	 * @param string $state 状態。
	 * @param array  $filters 絞り込み。
	 * @param int    $page ページ番号。
	 * @param int    $per_page 件数。
	 * @return WP_Query 検索結果。
	 */
	private function query( string $state, array $filters = array(), int $page = 1, int $per_page = 20 ): WP_Query {
		return new WP_Query(
			array(
				'post_type'      => Guest_Request_Record::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'meta_query'     => $this->meta_query( $state, $filters ),
				'meta_key'       => Guest_Request_Record::META_PREFIX . 'created_at',
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
			)
		);
	}

	/** ページを描画する。 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_RESERVATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to view reservations.', 'vk-booking-manager' ) );
		}
		$allowed = array( 'all', 'waiting', 'expired', 'failed' );
		$state   = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : 'expired'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$state   = in_array( $state, $allowed, true ) ? $state : 'expired';
		$filters = array();
		foreach ( array( 'applied', 'desired' ) as $key ) {
			$value           = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$filters[ $key ] = self::is_valid_date( $value ) ? $value : '';
		}
		$filters['menu'] = isset( $_GET['menu'] ) ? absint( $_GET['menu'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page            = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result          = $this->query( $state, $filters, $page );
		$labels          = array(
			'all'     => __( 'All', 'vk-booking-manager' ),
			'waiting' => __( 'Awaiting confirmation', 'vk-booking-manager' ),
			'expired' => __( 'Expired', 'vk-booking-manager' ),
			'failed'  => __( 'Reservation not created', 'vk-booking-manager' ),
		);
		$plan_label      = \vkbm_get_menu_label();
		$base            = admin_url( 'admin.php?page=' . self::SLUG );
		echo '<div class="wrap vkbm-guest-requests"><h1>' . esc_html__( 'Incomplete requests', 'vk-booking-manager' ) . '</h1>';
		if ( ! Settings_Repository::is_guest_email_verification_required( ( new Settings_Repository() )->get_settings() ) ) {
			echo '<p class="vkbm-alert vkbm-alert__info" role="status">' . esc_html__( 'Guests are currently accepted on submission, so no new incomplete requests will be recorded.', 'vk-booking-manager' ) . '</p>';
		}
		if ( isset( $_GET['deleted'] ) && '1' === sanitize_key( wp_unslash( $_GET['deleted'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html__( 'The request record was deleted.', 'vk-booking-manager' ) . '</p></div>';
		}
		$link = '<a href="' . esc_url( admin_url( 'edit.php?post_type=vkbm_booking' ) ) . '">' . esc_html__( 'reservation list', 'vk-booking-manager' ) . '</a>';
		echo '<p>' . esc_html__( 'These guest requests did not result in a reservation through the confirmation email process.', 'vk-booking-manager' ) . ' ' . esc_html__( 'No reservation has been made and no availability has been held.', 'vk-booking-manager' ) . ' ';
		/* translators: %s: link to the reservation list. */
		echo wp_kses( sprintf( __( 'Before contacting the customer, check the %s for a reservation by the same person.', 'vk-booking-manager' ), $link ), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Request status', 'vk-booking-manager' ) . '">';
		foreach ( $labels as $key => $label ) {
			$count = $this->query( $key, array(), 1, 1 )->found_posts;
			echo '<a class="nav-tab ' . ( $state === $key ? 'nav-tab-active' : '' ) . '"' . ( $state === $key ? ' aria-current="page"' : '' ) . ' href="' . esc_url( add_query_arg( 'state', $key, $base ) ) . '">' . esc_html( $label ) . ' (' . esc_html( (string) $count ) . ')</a>';
		}
		echo '</nav><form class="vkbm-guest-requests__filters" method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="state" value="' . esc_attr( $state ) . '">';
		foreach ( array(
			'applied' => __( 'Request date', 'vk-booking-manager' ),
			'desired' => __( 'Desired date', 'vk-booking-manager' ),
		) as $key => $label ) {
			echo '<label>' . esc_html( $label ) . ' <input type="date" name="' . esc_attr( $key ) . '" value="' . esc_attr( $filters[ $key ] ) . '"></label>';
		}
		echo '<label>' . esc_html( $plan_label ) . ' <select name="menu"><option value="">' . esc_html__( 'All', 'vk-booking-manager' ) . '</option>';
		foreach ( get_posts(
			array(
				'post_type'   => 'vkbm_service_menu',
				'numberposts' => -1,
			)
		) as $menu ) {
			echo '<option value="' . esc_attr( (string) $menu->ID ) . '" ' . selected( $filters['menu'], $menu->ID, false ) . '>' . esc_html( $menu->post_title ) . '</option>';
		}
		echo '</select></label><button class="button">' . esc_html__( 'Filter', 'vk-booking-manager' ) . '</button></form>';
		$first = $result->found_posts ? ( $page - 1 ) * 20 + 1 : 0;
		/* translators: 1: total requests, 2: first displayed item, 3: last displayed item. */
		echo '<p>' . esc_html( sprintf( __( '%1$d requests, showing %2$d–%3$d', 'vk-booking-manager' ), $result->found_posts, $first, min( $page * 20, $result->found_posts ) ) ) . '</p>';
		if ( ! $result->have_posts() ) {
			$empty_labels = array(
				'all'     => __( 'No incomplete requests are currently saved.', 'vk-booking-manager' ),
				'waiting' => __( 'No requests are awaiting confirmation.', 'vk-booking-manager' ),
				'expired' => __( 'No expired requests.', 'vk-booking-manager' ),
				'failed'  => __( 'No requests failed to become reservations.', 'vk-booking-manager' ),
			);
			echo '<p>' . esc_html( $filters['applied'] || $filters['desired'] || $filters['menu'] ? __( 'No requests match these filters.', 'vk-booking-manager' ) : $empty_labels[ $state ] ) . '</p>';
		} else {
			echo '<div class="vkbm-guest-requests__table-wrap"><table class="widefat striped vkbm-guest-requests__table"><thead><tr>';
			foreach ( array( __( 'Requested at', 'vk-booking-manager' ), __( 'Name and contact', 'vk-booking-manager' ), __( 'Desired schedule', 'vk-booking-manager' ), $plan_label, __( 'Status', 'vk-booking-manager' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $result->posts as $post ) {
				$id      = $post->ID;
				$actual  = self::state( $id );
				$lodging = 'lodging' === Guest_Request_Record::value( $id, 'kind' );
				$start   = $lodging ? Guest_Request_Record::value( $id, 'check_in_date' ) : Guest_Request_Record::value( $id, 'start_at' );
				$end     = $lodging ? Guest_Request_Record::value( $id, 'check_out_date' ) : Guest_Request_Record::value( $id, 'end_at' );
				echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) Guest_Request_Record::value( $id, 'created_at' ) ) ) . '</td><td>' . esc_html( (string) Guest_Request_Record::value( $id, 'name' ) ) . '<br><a href="mailto:' . esc_attr( (string) Guest_Request_Record::value( $id, 'email' ) ) . '">' . esc_html( (string) Guest_Request_Record::value( $id, 'email' ) ) . '</a></td><td>' . esc_html( self::format_schedule( (string) $start, (string) $end, $lodging ) ) . '</td><td>' . esc_html( (string) Guest_Request_Record::value( $id, 'menu_name' ) ) . '</td><td>' . esc_html( $labels[ $actual ] ) . '<details><summary>' . esc_html__( 'View details', 'vk-booking-manager' ) . ' <span class="screen-reader-text">';
				/* translators: %s: applicant name. */
				echo esc_html( sprintf( __( 'Request from %s', 'vk-booking-manager' ), (string) Guest_Request_Record::value( $id, 'name' ) ) ) . '</span></summary>';
				$detail_labels = array(
					'phone'         => __( 'Phone', 'vk-booking-manager' ),
					'resource_name' => \vkbm_get_resource_label_singular(),
					'guests'        => __( 'Guests', 'vk-booking-manager' ),
					'expires_at'    => __( 'Confirmation link expires at', 'vk-booking-manager' ),
					'delete_at'     => __( 'Scheduled deletion', 'vk-booking-manager' ),
				);
				foreach ( $detail_labels as $key => $detail_label ) {
					$value = Guest_Request_Record::value( $id, $key );
					if ( in_array( $key, array( 'expires_at', 'delete_at' ), true ) ) {
						$value = wp_date( 'Y-m-d H:i', (int) $value );
					}
					if ( in_array( $key, array( 'expires_at', 'delete_at' ), true ) ) {
						echo '<p>' . esc_html( $detail_label . ': ' ) . '<span class="vkbm-guest-requests__datetime">' . esc_html( (string) $value ) . '</span></p>';
					} else {
						echo '<p>' . esc_html( $detail_label . ': ' . (string) $value ) . '</p>';
					}
					if ( 'guests' === $key ) {
						$tiers = Guest_Request_Record::value( $id, 'guest_tiers' );
						if ( is_array( $tiers ) && $tiers ) {
							foreach ( $tiers as $tier ) {
								echo '<p>' . esc_html( (string) ( $tier['label'] ?? '' ) . ': ' . (string) ( $tier['count'] ?? 0 ) ) . '</p>';
							}
						}
					}
				}
				if ( 'failed' === $actual ) {
					echo '<p>' . esc_html__( 'Reason', 'vk-booking-manager' ) . ': ' . esc_html( self::reason_label( (string) Guest_Request_Record::value( $id, 'reason' ) ) ) . '</p>';
				}
				if ( 'waiting' !== $actual && current_user_can( Capabilities::MANAGE_RESERVATIONS ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Delete this request record?', 'vk-booking-manager' ) ) ) . ')"><input type="hidden" name="action" value="vkbm_delete_guest_request"><input type="hidden" name="request_id" value="' . esc_attr( (string) $id ) . '">';
					wp_nonce_field( 'vkbm_delete_guest_request_' . $id );
					echo '<button class="button button-link-delete">' . esc_html__( 'Delete this request record', 'vk-booking-manager' ) . '</button></form>';
				}
				echo '</details></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		if ( $result->max_num_pages > 1 ) {
			echo '<p class="tablenav-pages">';
			for ( $i = 1; $i <= $result->max_num_pages; $i++ ) {
				echo '<a class="button" href="' . esc_url(
					add_query_arg(
						array_merge(
							$filters,
							array(
								'state' => $state,
								'paged' => $i,
							)
						),
						$base
					)
				) . '">' . esc_html( (string) $i ) . '</a> ';
			}
			echo '</p>';
		}
		echo '<p>' . esc_html__( 'Records are automatically deleted 30 days after the request.', 'vk-booking-manager' ) . ' ' . esc_html__( 'Records are saved from the version that introduced this feature.', 'vk-booking-manager' ) . '</p></div>';
	}

	/** nonce と権限を確認して記録を削除する。 */
	public function delete_request(): void {
		if ( ! current_user_can( Capabilities::MANAGE_RESERVATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to delete requests.', 'vk-booking-manager' ) );
		}
		$id = isset( $_POST['request_id'] ) ? absint( $_POST['request_id'] ) : 0;
		check_admin_referer( 'vkbm_delete_guest_request_' . $id );
		if ( Guest_Request_Record::POST_TYPE !== get_post_type( $id ) || 'waiting' === self::state( $id ) ) {
			wp_die( esc_html__( 'This request cannot be deleted.', 'vk-booking-manager' ) );
		}
		Guest_Request_Record::delete( $id );
		wp_safe_redirect( add_query_arg( 'deleted', '1', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}
}
