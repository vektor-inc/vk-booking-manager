<?php
/**
 * Provides setup notices in wp-admin.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Common\Privacy_Policy_Url;
use VKBookingManager\Common\Reservation_Page_Url;
use VKBookingManager\Assets\Common_Styles;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Common\Holiday_Calendar;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Connect_Controller;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Connection;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Event_Sync;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Relay_Client;
use VKBookingManager\Integrations\SiteGuard\SiteGuard_Rest_Api_Check;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\PostTypes\Shift_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Shifts\Shift_Editor;
use VKBookingManager\Staff\Staff_Editor;
use WP_Query;

/**
 * Provides setup notices in wp-admin.
 */
class Setup_Notices {
	private const NONCE_ACTION = 'vkbm_dismiss_notice';

	private const USER_META_KEY    = 'vkbm_dismissed_notices_user';
	private const OPTION_META_KEY  = 'vkbm_dismissed_notices_global';
	private const SHIFT_META_YEAR  = '_vkbm_shift_year';
	private const SHIFT_META_MONTH = '_vkbm_shift_month';

	/**
	 * 「年月ごとにシフトがあるか」の判定結果を保存する transient のキー（#712）.
	 */
	private const SHIFT_EXISTS_TRANSIENT = 'vkbm_setup_notice_shift_exists';

	/**
	 * 上記 transient の期限（秒）.
	 *
	 * 保存・削除・公開状態・年月メタの変更では invalidate_shift_exists_cache() で必ず消すため、
	 * 期限は「消し漏れ（直接 SQL での更新・インポートなど、フックを通らない変更）が起きても
	 * 通知の誤りが長引かない」ための保険として短めにしている。短すぎると管理画面を開くたびに
	 * 検索が走る（#712 の目的を果たせない）ため、管理者が続けて画面を操作する間は効く 5 分とした.
	 */
	private const SHIFT_EXISTS_TRANSIENT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Cached result of has_missing_permalink_htaccess_rules() for the current request.
	 * null は未判定、true/false は判定済みの結果.
	 *
	 * @var bool|null
	 */
	private ?bool $missing_permalink_htaccess_rules_cache = null;

	/**
	 * 宿泊プリセットかどうかのリクエスト内キャッシュ。
	 *
	 * @var bool|null
	 */
	private ?bool $is_lodging_cache = null;

	/**
	 * Cached result of get_missing_setup_items() for the current request（#712）.
	 * null は未判定。render_notices() 内で is_setup_complete() と get_missing_setup_items_for_user() が
	 * 同じ判定を重ねて行わないようにする.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $missing_setup_items_cache = null;

	/**
	 * Cached result of get_missing_shift_months() for the current request（#712）.
	 * null は未判定.
	 *
	 * @var array<int, array{year:int,month:int}>|null
	 */
	private ?array $missing_shift_months_cache = null;

	/**
	 * 予約ページが使えないときの警告用情報（Reservation_Page_Url::get_problem()）のリクエスト内キャッシュ。
	 *
	 * @var array{type:string,entered_host?:string,site_host?:string,page_title?:string}|null
	 */
	private ?array $reservation_page_problem_cache = null;

	/**
	 * 予約ページの警告用情報を判定済みかどうか（null は「警告なし」でもあるため、別に持つ）。
	 *
	 * @var bool
	 */
	private bool $reservation_page_problem_loaded = false;

	/**
	 * has_shift_for_month() の判定結果（'年-月' => bool）。transient の中身を 1 リクエスト内で保持する.
	 * null は transient 未読込.
	 *
	 * @var array<string, bool>|null
	 */
	private ?array $shift_exists_cache = null;

	/**
	 * shift_exists_cache に、まだ transient へ保存していない判定結果があるか.
	 *
	 * @var bool
	 */
	private bool $shift_exists_cache_dirty = false;

	/**
	 * このリクエストで transient を消し済みで、その後まだ書き込んでいないか.
	 * 1 リクエストで複数のシフトを保存しても、delete_transient() を繰り返さないために持つ.
	 *
	 * @var bool
	 */
	private bool $shift_exists_transient_deleted = false;

	/**
	 * SiteGuard が予約画面の通信を止めているかの判定（#1154）。
	 *
	 * @var SiteGuard_Rest_Api_Check
	 */
	private SiteGuard_Rest_Api_Check $siteguard_rest_api_check;

	/**
	 * コンストラクタ。
	 *
	 * @param SiteGuard_Rest_Api_Check|null $siteguard_rest_api_check SiteGuard の判定。null のときは実行中のサイトで判定する（テストで差し替えるための引数）。
	 */
	public function __construct( ?SiteGuard_Rest_Api_Check $siteguard_rest_api_check = null ) {
		$this->siteguard_rest_api_check = $siteguard_rest_api_check ?? new SiteGuard_Rest_Api_Check();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_action( 'admin_notices', array( $this, 'render_shift_auto_register_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_google_calendar_sync_broken_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_holiday_data_expiry_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_reservation_page_problem_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_privacy_policy_page_problem_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_unassigned_menu_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_siteguard_rest_api_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_vkbm_dismiss_notice', array( $this, 'handle_dismiss' ) );
		add_action( 'vkbm_shift_dashboard_notices', array( $this, 'render_shift_dashboard_notice' ) );

		// シフトの変更で、保存済みの「シフトがあるか」の判定結果をすべて消す（どの月が変わったかは追わない）。
		// WP-Cron の自動登録など管理画面以外の保存でも消えるよう、条件なしで登録する.
		add_action( 'save_post_' . Shift_Post_Type::POST_TYPE, array( $this, 'invalidate_shift_exists_cache' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_shift_exists_cache_for_post' ), 10, 2 );
		add_action( 'trashed_post', array( $this, 'invalidate_shift_exists_cache_for_post' ), 10, 1 );
		add_action( 'untrashed_post', array( $this, 'invalidate_shift_exists_cache_for_post' ), 10, 1 );
		add_action( 'transition_post_status', array( $this, 'invalidate_shift_exists_cache_on_transition' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'invalidate_shift_exists_cache_for_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'invalidate_shift_exists_cache_for_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'invalidate_shift_exists_cache_for_meta' ), 10, 3 );

		// transient が書き込まれたら、次の消去を省かないようフラグを下ろす（書き込みが他のインスタンスでも同じ）.
		add_action( 'set_transient_' . self::SHIFT_EXISTS_TRANSIENT, array( $this, 'mark_shift_exists_transient_written' ) );
	}

	/**
	 * Note that the transient was written, so the next invalidation deletes it again.
	 */
	public function mark_shift_exists_transient_written(): void {
		$this->shift_exists_transient_deleted = false;
	}

	/**
	 * Delete the saved "shift exists for month" results.
	 */
	public function invalidate_shift_exists_cache(): void {
		if ( ! $this->shift_exists_transient_deleted ) {
			delete_transient( self::SHIFT_EXISTS_TRANSIENT );
			$this->shift_exists_transient_deleted = true;
		} elseif ( ! has_action( 'shutdown', array( $this, 'flush_shift_exists_transient' ) ) ) {
			// 消去を省いた場合、省いた後に別のリクエストが書き込んだ結果が残りうる（長いリクエストの途中など）.
			// リクエストの終わりにもう一度だけ消す。1 件だけの保存では、ここに来ないため予約も入らない.
			add_action( 'shutdown', array( $this, 'flush_shift_exists_transient' ), 0 );
		}
		$this->shift_exists_cache         = null;
		$this->shift_exists_cache_dirty   = false;
		$this->missing_shift_months_cache = null;
	}

	/**
	 * Delete the saved results once more at the end of the request (shutdown).
	 * Covers a result another request wrote after this request skipped its deletion.
	 */
	public function flush_shift_exists_transient(): void {
		delete_transient( self::SHIFT_EXISTS_TRANSIENT );
		$this->shift_exists_transient_deleted = true;
	}

	/**
	 * Invalidate when the given post is a shift (trash / untrash / delete).
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object (deleted_post passes it).
	 */
	public function invalidate_shift_exists_cache_for_post( $post_id, $post = null ): void {
		$post_type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		if ( Shift_Post_Type::POST_TYPE === $post_type ) {
			$this->invalidate_shift_exists_cache();
		}
	}

	/**
	 * Invalidate when a shift's publish state changes.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function invalidate_shift_exists_cache_on_transition( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}
		if ( $post instanceof \WP_Post && Shift_Post_Type::POST_TYPE === $post->post_type ) {
			$this->invalidate_shift_exists_cache();
		}
	}

	/**
	 * Invalidate when a shift's year / month meta is added, updated or deleted.
	 *
	 * @param int|array $meta_id_or_ids Meta ID(s) (unused).
	 * @param int       $post_id        Post ID.
	 * @param string    $meta_key       Meta key.
	 */
	public function invalidate_shift_exists_cache_for_meta( $meta_id_or_ids, $post_id, $meta_key ): void {
		if ( self::SHIFT_META_YEAR !== $meta_key && self::SHIFT_META_MONTH !== $meta_key ) {
			return;
		}
		if ( Shift_Post_Type::POST_TYPE === get_post_type( (int) $post_id ) ) {
			$this->invalidate_shift_exists_cache();
		}
	}

	/**
	 * Render setup notices.
	 */
	public function render_notices(): void {
		if ( $this->is_shift_dashboard_screen() ) {
			return;
		}

		if ( ! $this->is_setup_complete() ) {
			$missing_items = $this->get_missing_setup_items_for_user();
			if ( array() !== $missing_items ) {
				$this->render_notice_markup( $missing_items );
			}
		}

		$missing_shift_months = $this->get_missing_shift_months();
		if ( array() !== $missing_shift_months ) {
			$this->render_shift_notice_markup( $missing_shift_months, ! $this->is_shift_post_type_screen() );
		}
	}

	/**
	 * Render setup notices for shift dashboard screen.
	 */
	public function render_shift_dashboard_notice(): void {
		if ( ! $this->is_setup_complete() ) {
			$missing_items = $this->get_missing_setup_items_for_user();
			if ( array() !== $missing_items ) {
				$this->render_notice_markup( $missing_items );
			}
		}

		$missing_shift_months = $this->get_missing_shift_months();
		if ( array() !== $missing_shift_months ) {
			$this->render_shift_notice_markup( $missing_shift_months, ! $this->is_shift_post_type_screen() );
		}
	}

	/**
	 * Render notice markup for missing setup items.
	 *
	 * @param array<int, array<string, mixed>> $missing_items Missing setup items.
	 */
	private function render_notice_markup( array $missing_items ): void {
		?>
		<div class="notice vkbm-notice vkbm-notice__warning">
			<h3><?php echo esc_html__( 'Some items have not been set', 'vk-booking-manager' ); ?></h3>
			<p><?php echo esc_html__( 'Please set the following items.', 'vk-booking-manager' ); ?></p>
			<ul>
				<?php foreach ( $missing_items as $item ) : ?>
					<li>
						<?php if ( 'link' === ( $item['action_style'] ?? '' ) ) : ?>
							<?php
							$link    = sprintf(
								'<a href="%1$s">%2$s</a>',
								esc_url( $item['primary_url'] ),
								esc_html( $item['primary_label'] )
							);
							$message = sprintf( $item['message'], $link );
							?>
							<p><?php echo wp_kses( $message, array( 'a' => array( 'href' => array() ) ) ); ?></p>
						<?php else : ?>
							<?php if ( '' !== ( $item['heading'] ?? '' ) ) : ?>
								<?php // 外側の h3（「Some items have not been set」）の1段下の見出しとして h4 にする（植草レビュー指摘）。 ?>
								<h4><?php echo esc_html( $item['heading'] ); ?></h4>
							<?php endif; ?>
							<p><?php echo esc_html( $item['message'] ); ?></p>
							<div class="vkbm-buttons">
								<a class="button button-primary" href="<?php echo esc_url( $item['primary_url'] ); ?>">
									<?php echo esc_html( $item['primary_label'] ); ?>
								</a>
								<?php if ( '' !== $item['secondary_url'] ) : ?>
									<a class="button button-secondary" href="<?php echo esc_url( $item['secondary_url'] ); ?>">
										<?php echo esc_html( $item['secondary_label'] ); ?>
									</a>
								<?php endif; ?>
							</div>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Enqueue assets needed for notices.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		unset( $hook_suffix );

		// 通知は全管理画面に出るため、通知専用の小さなバンドルだけを読み込む（issue #659）。
		// 管理画面用の vkbm-admin（約48KB）は VKBM の画面が自分で読み込む。
		// 通知の表示条件が複数あり、描画側と条件を二重管理しないよう、ここでは条件分岐しない。
		wp_enqueue_style( Common_Styles::NOTICE_HANDLE );
	}

	/**
	 * AJAX handler to dismiss a notice.
	 */
	public function handle_dismiss(): void {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => 'invalid_nonce' ), 403 );
		}

		if ( ! $this->current_user_can_manage_notices() ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$notice_id = isset( $_POST['notice_id'] ) ? sanitize_key( wp_unslash( $_POST['notice_id'] ) ) : '';
		if ( '' === $notice_id ) {
			wp_send_json_error( array( 'message' => 'missing_notice_id' ), 400 );
		}

		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'user';
		if ( 'global' === $scope ) {
			$this->dismiss_notice_globally( $notice_id );
			wp_send_json_success( array( 'scope' => 'global' ) );
		}

		$this->dismiss_notice_for_user( get_current_user_id(), $notice_id );
		wp_send_json_success( array( 'scope' => 'user' ) );
	}

	/**
	 * Get setup items definition.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_setup_items(): array {
		// 初期設定で不足している項目の定義一覧.
		$items = array(
			array(
				'id'              => 'provider_name',
				'capability'      => Capabilities::MANAGE_PROVIDER_SETTINGS,
				'is_missing'      => fn () => ! $this->has_provider_name(),
				/* translators: %s: item name */
				'message'         => __( 'Please register %s.', 'vk-booking-manager' ),
				'primary_label'   => __( 'Business name', 'vk-booking-manager' ),
				'primary_url'     => admin_url( 'admin.php?page=vkbm-provider-settings&tab=store#vkbm-provider-name' ),
				'secondary_label' => '',
				'secondary_url'   => '',
				'action_style'    => 'link',
			),
			array(
				'id'              => 'regular_holidays',
				'capability'      => Capabilities::MANAGE_PROVIDER_SETTINGS,
				'is_missing'      => fn () => ! $this->has_regular_holidays_or_disabled(),
				/* translators: %s: item name */
				'message'         => __( '%s is not set. Please register "No regular holidays" or regular holidays.', 'vk-booking-manager' ),
				'primary_label'   => __( 'Regular holiday', 'vk-booking-manager' ),
				'primary_url'     => admin_url( 'admin.php?page=vkbm-provider-settings&tab=store#vkbm-regular-holiday-disabled' ),
				'secondary_label' => '',
				'secondary_url'   => '',
				'action_style'    => 'link',
			),
			array(
				'id'              => 'business_hours_basic',
				'capability'      => Capabilities::MANAGE_PROVIDER_SETTINGS,
				'is_missing'      => fn () => $this->is_basic_business_hours_required() && ! $this->has_basic_business_hours(),
				/* translators: %s: item name */
				'message'         => __( 'Please register %s.', 'vk-booking-manager' ),
				'primary_label'   => __( 'Basic business hours', 'vk-booking-manager' ),
				'primary_url'     => admin_url( 'admin.php?page=vkbm-provider-settings&tab=store#vkbm-basic-business-hours' ),
				'secondary_label' => '',
				'secondary_url'   => '',
				'action_style'    => 'link',
			),
			array(
				'id'              => 'reservation_page',
				'capability'      => Capabilities::MANAGE_PROVIDER_SETTINGS,
				'is_missing'      => fn () => ! $this->has_reservation_page(),
				/* translators: %s: item name */
				'message'         => __( 'Please register %s.', 'vk-booking-manager' ),
				'primary_label'   => __( 'Reservation page', 'vk-booking-manager' ),
				'primary_url'     => admin_url( 'admin.php?page=vkbm-provider-settings&tab=system#vkbm-reservation-page-url' ),
				'secondary_label' => '',
				'secondary_url'   => '',
				'action_style'    => 'link',
			),
			array(
				'id'              => 'provider_email',
				'capability'      => Capabilities::MANAGE_PROVIDER_SETTINGS,
				'is_missing'      => fn () => ! $this->has_provider_email(),
				/* translators: %s: item name */
				'message'         => __( 'Please register %s.', 'vk-booking-manager' ),
				'primary_label'   => __( 'Representative email address', 'vk-booking-manager' ),
				'primary_url'     => admin_url( 'admin.php?page=vkbm-provider-settings&tab=email#vkbm-provider-email' ),
				'secondary_label' => '',
				'secondary_url'   => '',
				'action_style'    => 'link',
			),
			array(
				'id'              => 'privacy_policy_mode',
				'capability'      => Capabilities::MANAGE_PROVIDER_SETTINGS,
				'is_missing'      => fn () => ! $this->has_privacy_policy_mode(),
				/* translators: %s: item name */
				'message'         => __( 'Please select %s.', 'vk-booking-manager' ),
				'primary_label'   => __( 'Privacy policy', 'vk-booking-manager' ),
				'primary_url'     => admin_url( 'admin.php?page=vkbm-provider-settings&tab=consent#vkbm-provider-privacy-policy-mode' ),
				'secondary_label' => '',
				'secondary_url'   => '',
				'action_style'    => 'link',
			),
		);

		// スタッフ機能が有効な場合のみスタッフ設定を促す.
		if ( Staff_Editor::is_enabled() ) {
			$resource_label_singular = vkbm_get_resource_label_singular();
			$resource_label_plural   = vkbm_get_resource_label_plural();

			$items[] = array(
				'id'              => 'staff',
				'capability'      => Capabilities::MANAGE_STAFF,
				'is_missing'      => fn () => ! $this->has_posts( Resource_Post_Type::POST_TYPE ),
				'message'         => sprintf(
					/* translators: 1: resource label (plural), e.g. "rooms". 2: resource label (singular), e.g. "room". */
					__( 'No %1$s have been registered yet. First, add %2$s.', 'vk-booking-manager' ),
					$resource_label_plural,
					$resource_label_singular
				),
				/* translators: %s: resource label (singular), e.g. "room". */
				'primary_label'   => sprintf( __( 'Add %s', 'vk-booking-manager' ), $resource_label_singular ),
				'primary_url'     => admin_url( 'post-new.php?post_type=' . Resource_Post_Type::POST_TYPE ),
				/* translators: %s: resource label (plural), e.g. "rooms". */
				'secondary_label' => sprintf( __( '%s list', 'vk-booking-manager' ), $resource_label_plural ),
				'secondary_url'   => admin_url( 'edit.php?post_type=' . Resource_Post_Type::POST_TYPE ),
			);
		}

		// サービスメニューの登録は常に必須.
		$items[] = array(
			'id'              => 'service_menu',
			'capability'      => Capabilities::MANAGE_SERVICE_MENUS,
			'is_missing'      => fn () => ! $this->has_posts( Service_Menu_Post_Type::POST_TYPE ),
			'message'         => vkbm_get_admin_menu_label_text(
				__( 'Service not registered yet. First, add a service menu.', 'vk-booking-manager' ),
				/* translators: %1$s: 設定したメニューの呼び方。 */
				__( 'Service not registered yet. First, add a %1$s.', 'vk-booking-manager' ),
				array(),
				false
			),
			'primary_label'   => __( 'Add service', 'vk-booking-manager' ),
			'primary_url'     => admin_url( 'post-new.php?post_type=' . Service_Menu_Post_Type::POST_TYPE ),
			'secondary_label' => __( 'Service list', 'vk-booking-manager' ),
			'secondary_url'   => admin_url( 'edit.php?post_type=' . Service_Menu_Post_Type::POST_TYPE ),
		);

		// サーバー側（.htaccess）に WordPress の書き換えルールが反映されていないと、
		// 予約ページの REST 通信が失敗して予約フォームやログインが使えなくなる（issue #489）。
		// 他の項目とは性質が異なるため、専用の見出し（heading）付きで表示する。パーマリンク設定は
		// WordPress コアの manage_options 権限が必要な画面のため、権限もそれに合わせる。
		$items[] = array(
			'id'              => 'permalink_htaccess_rules',
			'capability'      => 'manage_options',
			'is_missing'      => fn () => $this->has_missing_permalink_htaccess_rules(),
			'heading'         => __( 'Permalink settings may not have been saved', 'vk-booking-manager' ),
			'message'         => $this->get_permalink_htaccess_notice_message(),
			'primary_label'   => __( 'Open permalink settings', 'vk-booking-manager' ),
			'primary_url'     => admin_url( 'options-permalink.php' ),
			'secondary_label' => '',
			'secondary_url'   => '',
		);

		return $items;
	}

	/**
	 * Google カレンダー連携: 再試行しても反映できない予約がある場合のお知らせ。
	 *
	 * `get_setup_items()`（「未設定の項目があります」の枠）には含めない。あの枠は「まだ
	 * 設定していない項目」を並べる場所で、見出し・案内文が「設定してください」前提のため、
	 * 「反映に失敗している」お知らせを混ぜると見出しと中身が合わない（安藤レビュー指摘）。
	 * `render_shift_auto_register_notice()` と同じく、独立した通知として出す。
	 *
	 * 「連携」タブを開ける権限の人にだけ、復旧するまで消えない形で出す（司の decision
	 * record 参照。開けない人に出すと行き止まりになるため）。
	 *
	 * @return void
	 */
	public function render_google_calendar_sync_broken_notice(): void {
		if ( $this->is_shift_dashboard_screen() ) {
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
			return;
		}

		if ( ! $this->is_google_calendar_integration_reachable() ) {
			return;
		}

		$reason = $this->get_google_calendar_sync_broken_reason();

		if ( '' === $reason ) {
			return;
		}

		$button = $this->get_google_calendar_sync_broken_button( $reason );

		// REASON_OTHER のときだけ、失敗中の予約を一覧で示す（植草レビュー指摘 中。「連携」タブには
		// どの予約が失敗しているかの手がかりが無いため）。REASON_AUTH は再接続で全体が直る
		// 想定のため、個別の予約を並べる必要が無い。
		$failed_bookings     = Google_Calendar_Event_Sync::REASON_OTHER === $reason
			? $this->get_failed_google_calendar_bookings( 5 )
			: null;
		$has_listed_bookings = null !== $failed_bookings && array() !== $failed_bookings->posts;

		?>
		<div class="notice vkbm-notice vkbm-notice__warning">
			<h3><?php echo esc_html__( 'Some bookings could not be reflected in Google Calendar', 'vk-booking-manager' ); ?></h3>
			<p><?php echo esc_html( $this->get_google_calendar_sync_broken_message( $reason, $has_listed_bookings ) ); ?></p>
			<?php if ( $has_listed_bookings ) : ?>
				<ul>
					<?php foreach ( $failed_bookings->posts as $booking_id ) : ?>
						<li>
							<a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $booking_id . '&action=edit' ) ); ?>">
								<?php echo esc_html( get_the_title( (int) $booking_id ) ); ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( $failed_bookings->found_posts > count( $failed_bookings->posts ) ) : ?>
					<p>
						<?php
						printf(
							/* translators: %d: number of additional bookings not shown in the list above. */
							esc_html__( 'There are %d more.', 'vk-booking-manager' ),
							(int) ( $failed_bookings->found_posts - count( $failed_bookings->posts ) )
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<div class="vkbm-buttons">
				<a class="button button-primary" href="<?php echo esc_url( $button['url'] ); ?>">
					<?php echo esc_html( $button['label'] ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * サイト全体のお知らせに列挙する、反映に失敗している予約（新しい順）を取得する。
	 *
	 * `_vkbm_google_calendar_sync_failed` が立っている予約を対象にする（植草レビュー指摘 中。
	 * 「連携」タブにはどの予約が失敗しているかの手がかりが無いため、このお知らせ自体に
	 * 対象を並べる）。「新しい順」は `modified`（予約の状態変化のたびに更新される）で
	 * 判定する。失敗した正確な日時は保持していないため、予約が最後に動いた日時を近似として
	 * 使う。
	 *
	 * このお知らせは管理画面のページを開くたびに実行されるため、クエリを軽くする
	 * （安藤レビュー指摘の考え方と同じ、無駄な負荷を避ける）。`fields => 'ids'` で
	 * 必要最小限の列だけ取得し、一覧の表示（タイトル・編集リンク）に使わない
	 * meta・term キャッシュのプライムは `update_post_meta_cache` / `update_post_term_cache`
	 * を false にして省く。総件数（「ほか n 件」の算出）に `found_posts` を使うため、
	 * `no_found_rows` は使わない（既定の false のまま）。
	 *
	 * @param int $limit 一覧に出す最大件数。
	 * @return WP_Query 予約の WP_Query（`posts` が投稿ID配列、`found_posts` が総件数）。
	 */
	private function get_failed_google_calendar_bookings( int $limit ): WP_Query {
		return new WP_Query(
			array_merge(
				Google_Calendar_Event_Sync::get_failed_booking_query_args(),
				array(
					'posts_per_page'         => $limit,
					'orderby'                => 'modified',
					'order'                  => 'DESC',
					'fields'                 => 'ids',
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			)
		);
	}

	/**
	 * Google カレンダー連携の「連携」タブが画面に出ている状態かどうかを返す。
	 *
	 * Pro 版であることと、中継サーバーの接続先が決まっていることの両方を満たす場合のみ
	 * true。タブが出ていない状態でお知らせのリンク先だけ出すと行き止まりになるため、
	 * このお知らせ自体を出さない判定に使う。
	 *
	 * @return bool
	 */
	private function is_google_calendar_integration_reachable(): bool {
		// 無料版の配布物には Google カレンダー連携のファイルが無いため、クラスの有無も確認する。
		return class_exists( Google_Calendar_Connect_Controller::class )
			&& class_exists( Google_Calendar_Relay_Client::class )
			&& Google_Calendar_Connect_Controller::is_integration_enabled()
			&& ( new Google_Calendar_Relay_Client() )->is_configured();
	}

	/**
	 * Google カレンダー連携の「反映できていない予約がある」お知らせの本文を組み立てる。
	 *
	 * 再試行しても直らない失敗の原因（{@see Google_Calendar_Event_Sync::REASON_AUTH} /
	 * {@see Google_Calendar_Event_Sync::REASON_OTHER}）によって文言を分ける。認可が
	 * 失われたわけではない失敗（例: 予約に日時が無い）にまで「アクセスが失われている
	 * 可能性」と出すと、オーナーが再接続しても直らず混乱する（植草レビュー指摘・安藤
	 * レビュー指摘）。1つの翻訳関数に複数文を入れないよう、文ごとに分けてから連結する
	 * （coding-rules.md の国際化ルールに準拠。`get_permalink_htaccess_notice_message()` と
	 * 同じ方式）。
	 *
	 * REASON_OTHER のときは以前「「連携」タブで詳細を確認してください。」と案内していたが、
	 * 「連携」タブにはどの予約が失敗しているかの詳細は無く、実際に取れる行動と文言が
	 * ずれていた（植草レビュー指摘）。失敗した予約自体は分からないため、当初は「予約一覧を
	 * 開いて該当の予約を確認し…」という案内文に差し替えたが、その後さらに植草レビュー指摘
	 * （中）で、お知らせ自体に対象の予約を最大5件並べるよう変更した
	 * （{@see get_failed_google_calendar_bookings()}）。一覧に1件以上出せた場合は「以下の
	 * 予約を開いて…」に、対象が1件も見つからない場合（稀。フラグは立っているが該当する
	 * 予約が見つからない等）は従来どおり「予約一覧を開いて…」にフォールバックする。
	 * ボタンの行き先・文言は {@see get_google_calendar_sync_broken_button()} を参照。
	 *
	 * @param string $reason              Google_Calendar_Event_Sync::REASON_* のいずれか。
	 * @param bool   $has_listed_bookings REASON_OTHER のとき、失敗中の予約を1件以上
	 *                                    一覧に出せたか。REASON_AUTH では使わない。
	 * @return string お知らせ文。
	 */
	private function get_google_calendar_sync_broken_message( string $reason, bool $has_listed_bookings = false ): string {
		if ( Google_Calendar_Event_Sync::REASON_AUTH === $reason ) {
			$message  = __( 'Reflecting to Google Calendar has failed repeatedly, possibly because access to Google was lost.', 'vk-booking-manager' );
			$message .= __( ' Please check the connection in "Integration".', 'vk-booking-manager' );

			return $message;
		}

		$message = __( 'Reflecting some bookings to Google Calendar has failed repeatedly.', 'vk-booking-manager' );

		if ( $has_listed_bookings ) {
			$message .= __( ' Open one of the bookings below and use the "Retry now" button on its edit screen.', 'vk-booking-manager' );
		} else {
			$message .= __( ' Please open the bookings list, find the affected booking, and use the "Retry now" button on its edit screen.', 'vk-booking-manager' );
		}

		return $message;
	}

	/**
	 * サイト全体のお知らせに添えるボタンの行き先・文言を、失敗理由に応じて返す。
	 *
	 * REASON_AUTH は連携の再接続が解決策なので「連携」タブへ、REASON_OTHER は
	 * どの予約が失敗しているか「連携」タブでは分からないため、予約一覧へ案内する
	 * （{@see get_google_calendar_sync_broken_message()} の文言と行き先を一致させる。
	 * 植草レビュー指摘）。
	 *
	 * @param string $reason Google_Calendar_Event_Sync::REASON_* のいずれか。
	 * @return array{label:string, url:string} ボタンの文言と行き先URL。
	 */
	private function get_google_calendar_sync_broken_button( string $reason ): array {
		if ( Google_Calendar_Event_Sync::REASON_AUTH === $reason ) {
			return array(
				'label' => __( 'Open "Integration"', 'vk-booking-manager' ),
				'url'   => Google_Calendar_Connect_Controller::get_settings_tab_url(),
			);
		}

		return array(
			'label' => __( 'Open the bookings list', 'vk-booking-manager' ),
			'url'   => admin_url( 'edit.php?post_type=' . Booking_Post_Type::POST_TYPE ),
		);
	}

	/**
	 * Google カレンダー連携で、再試行しても反映できていない予約があるかどうかと、
	 * その理由を返す。
	 *
	 * `Google_Calendar_Event_Sync::OPTION_SYNC_BROKEN` は、再試行の上限に達した時点で
	 * 理由付きで立ち、反映に成功すると消える（`Google_Calendar_Event_Sync` 参照）。
	 *
	 * 連携状態が `error` のときは、option が立っていなくても {@see Google_Calendar_Event_Sync::REASON_AUTH}
	 * として扱う。
	 *
	 * @return string Google_Calendar_Event_Sync::REASON_* のいずれか。立っていなければ空文字。
	 */
	private function get_google_calendar_sync_broken_reason(): string {
		$reason = (string) get_option( Google_Calendar_Event_Sync::OPTION_SYNC_BROKEN, '' );

		if ( in_array( $reason, array( Google_Calendar_Event_Sync::REASON_AUTH, Google_Calendar_Event_Sync::REASON_OTHER ), true ) ) {
			return $reason;
		}

		// 連携状態が error の間は、再試行の失敗を待たずに認可喪失のお知らせを出す
		// （切れている間の予約は再接続後に反映されるため、オーナーに早く気づいてもらう）。
		if ( Google_Calendar_Connection::STATUS_ERROR === ( new Google_Calendar_Connection() )->get_status() ) {
			return Google_Calendar_Event_Sync::REASON_AUTH;
		}

		return '';
	}

	/**
	 * Build the message body for the permalink .htaccess notice.
	 *
	 * 1つの __() に複数文を入れないよう、文ごとに分けてから連結する
	 * （coding-rules.md の国際化ルールに準拠）。2文目・3文目は英語表示時のみ
	 * 先頭に半角スペースが要るため msgid 側に含めている（日本語訳は先頭スペース無しで連結する）。
	 *
	 * @return string
	 */
	private function get_permalink_htaccess_notice_message(): string {
		$message  = __( "The server's URL rewrite settings (.htaccess) do not contain the WordPress rules.", 'vk-booking-manager' );
		$message .= __( ' The booking page may fail to communicate in this state.', 'vk-booking-manager' );
		$message .= __( ' Open the permalink settings and click "Save Changes" without changing anything.', 'vk-booking-manager' );

		return $message;
	}

	/**
	 * Check whether the .htaccess is missing the WordPress rewrite rules even though
	 * mod_rewrite-based (pretty) permalinks are configured.
	 *
	 * パーマリンク設定（DB）はあるのに、サーバー側（.htaccess）に WordPress の
	 * 書き換えルールが反映されていないと、REST API への通信が 404 になり
	 * 予約ページが使えなくなる（issue #489）。nginx 等、mod_rewrite を使わない環境は
	 * .htaccess で判定できないため、ここでは対象外（false を返す）とする。
	 *
	 * マルチサイトでは `.htaccess` がネットワーク全体で共有され、かつ
	 * `get_home_path()` の前提（1サイト1ドキュメントルート）が成り立たないため、
	 * 判定対象外（false を返す）とする（安藤レビュー指摘 MEDIUM-2）。
	 *
	 * 判定結果は1リクエスト内で複数回呼ばれうる（`render_notices()` /
	 * `render_shift_dashboard_notice()` / `enqueue_assets()` など）ため、
	 * ファイル I/O とマーカー解析を毎回行わないようインスタンスプロパティへ
	 * キャッシュする（安藤レビュー指摘 LOW-1）。
	 *
	 * @return bool
	 */
	private function has_missing_permalink_htaccess_rules(): bool {
		if ( null !== $this->missing_permalink_htaccess_rules_cache ) {
			return $this->missing_permalink_htaccess_rules_cache;
		}

		$this->missing_permalink_htaccess_rules_cache = $this->detect_missing_permalink_htaccess_rules();

		return $this->missing_permalink_htaccess_rules_cache;
	}

	/**
	 * Actually detect whether the .htaccess is missing the WordPress rewrite rules.
	 *
	 * `has_missing_permalink_htaccess_rules()` のキャッシュ機構から分離した実処理.
	 *
	 * @return bool
	 */
	private function detect_missing_permalink_htaccess_rules(): bool {
		if ( is_multisite() ) {
			return false;
		}

		global $wp_rewrite;

		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return false;
		}

		if ( ! $wp_rewrite->using_mod_rewrite_permalinks() ) {
			return false;
		}

		if ( ! function_exists( 'got_mod_rewrite' ) || ! function_exists( 'extract_from_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		if ( ! got_mod_rewrite() ) {
			return false;
		}

		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// BEGIN/END WordPress マーカー内が空（またはファイル自体が無い）なら、
		// 書き換えルールが反映されていない状態とみなす.
		$htaccess_rules = extract_from_markers( get_home_path() . '.htaccess', 'WordPress' );

		return array() === $htaccess_rules;
	}

	/**
	 * Get missing setup items.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_missing_setup_items(): array {
		if ( null !== $this->missing_setup_items_cache ) {
			return $this->missing_setup_items_cache;
		}

		$missing = array();
		foreach ( $this->get_setup_items() as $item ) {
			if ( ! isset( $item['is_missing'] ) || ! is_callable( $item['is_missing'] ) ) {
				continue;
			}

			if ( ! (bool) call_user_func( $item['is_missing'] ) ) {
				continue;
			}

			$missing[] = $item;
		}

		$this->missing_setup_items_cache = $missing;

		return $missing;
	}

	/**
	 * Get missing setup items for current user.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_missing_setup_items_for_user(): array {
		$missing = array();
		foreach ( $this->get_missing_setup_items() as $item ) {
			if ( isset( $item['capability'] ) && ! current_user_can( (string) $item['capability'] ) ) {
				continue;
			}

			// 旧ドメインの URL のまま・選んだページが未公開や削除済みの場合は、同じ原因を専用の通知
			// （render_reservation_page_problem_notice）が案内するので、ここでは重ねて出さない（予約ページの通知は常に1件）。
			if ( 'reservation_page' === ( $item['id'] ?? '' ) && null !== $this->get_reservation_page_problem() ) {
				continue;
			}

			$missing[] = $item;
		}

		return $missing;
	}

	/**
	 * Check if setup is complete.
	 *
	 * @return bool
	 */
	private function is_setup_complete(): bool {
		return array() === $this->get_missing_setup_items();
	}

	/**
	 * Check if posts exist for the given post type.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	private function has_posts( string $post_type ): bool {
		$counts = wp_count_posts( $post_type );
		if ( ! is_object( $counts ) ) {
			return false;
		}

		$total = 0;
		foreach ( array( 'publish', 'future', 'draft', 'pending', 'private' ) as $status ) {
			if ( isset( $counts->$status ) ) {
				$total += (int) $counts->$status;
			}
		}

		return $total > 0;
	}

	/**
	 * Whether basic business hours are required for the setup check.
	 *
	 * 宿泊では空きがシフトの販売日とプランのチェックイン・チェックアウト時刻で決まり、
	 * 基本営業時間を使わないため必須にしない（#607）。無料版では supports() が false を返すため常に必須。
	 *
	 * @return bool
	 */
	private function is_basic_business_hours_required(): bool {
		return ! Industry_Presets::supports( 'lodging' );
	}

	/**
	 * Check if basic business hours are set.
	 *
	 * @return bool
	 */
	private function has_basic_business_hours(): bool {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$basic      = $settings['provider_business_hours_basic'] ?? array();

		return is_array( $basic ) && array() !== $basic;
	}

	/**
	 * Check if provider name is set.
	 *
	 * @return bool
	 */
	private function has_provider_name(): bool {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$name       = isset( $settings['provider_name'] ) ? trim( (string) $settings['provider_name'] ) : '';

		return '' !== $name;
	}

	/**
	 * Check if regular holidays are set or disabled.
	 *
	 * @return bool
	 */
	private function has_regular_holidays_or_disabled(): bool {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$disabled   = ! empty( $settings['provider_regular_holidays_disabled'] );

		if ( $disabled ) {
			return true;
		}

		$holidays = $settings['provider_regular_holidays'] ?? array();

		return is_array( $holidays ) && array() !== $holidays;
	}

	/**
	 * 使える予約ページ（公開中の固定ページ、またはこのサイトの URL）が設定されているかを判定する。
	 *
	 * @return bool
	 */
	private function has_reservation_page(): bool {
		// 使えないもの（旧ドメインの URL のまま・未公開や削除済みのページ）は、未設定と同じ扱いにする。
		return '' !== Reservation_Page_Url::get_url( ( new Settings_Repository() )->get_settings() );
	}

	/**
	 * Get missing shift months.
	 *
	 * @return array<int, array{year:int,month:int}>
	 */
	private function get_missing_shift_months(): array {
		if ( null !== $this->missing_shift_months_cache ) {
			return $this->missing_shift_months_cache;
		}

		$this->missing_shift_months_cache = $this->detect_missing_shift_months();

		return $this->missing_shift_months_cache;
	}

	/**
	 * Detect missing shift months (uncached).
	 *
	 * @return array<int, array{year:int,month:int}>
	 */
	private function detect_missing_shift_months(): array {
		if ( ! $this->has_published_resources() ) {
			return array();
		}

		$months_ahead = $this->get_shift_alert_months();
		$months_ahead = max( 0, $months_ahead );

		$timezone = wp_timezone();
		$now      = new \DateTimeImmutable( 'now', $timezone );
		$current  = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), 1 );

		$missing = array();

		for ( $offset = 0; $offset <= $months_ahead; $offset++ ) {
			$target = $current->modify( sprintf( '+%d months', $offset ) );
			if ( ! $target instanceof \DateTimeImmutable ) {
				continue;
			}

			$year  = (int) $target->format( 'Y' );
			$month = (int) $target->format( 'n' );

			if ( $this->has_shift_for_month( $year, $month ) ) {
				continue;
			}

			$missing[] = array(
				'year'  => $year,
				'month' => $month,
			);
		}

		// 月ごとに保存せず、ループの後に 1 回だけ保存する.
		$this->save_shift_exists_cache();

		return $missing;
	}

	/**
	 * Save unsaved "shift exists for month" results to the transient (once).
	 */
	private function save_shift_exists_cache(): void {
		if ( ! $this->shift_exists_cache_dirty || null === $this->shift_exists_cache ) {
			return;
		}

		// 保存直前に別リクエストが消した結果を古い値で書き戻す可能性は残るが、期限が短いので影響は限定的.
		set_transient( self::SHIFT_EXISTS_TRANSIENT, $this->shift_exists_cache, self::SHIFT_EXISTS_TRANSIENT_TTL );
		$this->shift_exists_cache_dirty       = false;
		$this->shift_exists_transient_deleted = false;
	}

	/**
	 * Check if published resources exist.
	 *
	 * @return bool
	 */
	private function has_published_resources(): bool {
		$counts = wp_count_posts( Resource_Post_Type::POST_TYPE );
		if ( ! is_object( $counts ) ) {
			return false;
		}

		return isset( $counts->publish ) && (int) $counts->publish > 0;
	}

	/**
	 * Check if shift exists for the given month.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @return bool
	 */
	private function has_shift_for_month( int $year, int $month ): bool {
		$key = $year . '-' . $month;

		if ( null === $this->shift_exists_cache ) {
			// 値は '年-月' => bool の配列。配列は未保存時の false と区別できる（空配列でも false にならない）.
			$stored                   = get_transient( self::SHIFT_EXISTS_TRANSIENT );
			$this->shift_exists_cache = is_array( $stored ) ? $stored : array();
		}

		if ( isset( $this->shift_exists_cache[ $key ] ) ) {
			return (bool) $this->shift_exists_cache[ $key ];
		}

		$exists                           = $this->query_shift_for_month( $year, $month );
		$this->shift_exists_cache[ $key ] = $exists;
		$this->shift_exists_cache_dirty   = true;

		return $exists;
	}

	/**
	 * Query whether a published shift exists for the given month.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @return bool
	 */
	private function query_shift_for_month( int $year, int $month ): bool {
		$posts = get_posts(
			array(
				'post_type'      => Shift_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array(
					array(
						'key'     => self::SHIFT_META_YEAR,
						'value'   => (string) $year,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => self::SHIFT_META_MONTH,
						'value'   => (string) $month,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		return ! empty( $posts );
	}

	/**
	 * Get shift alert months setting.
	 *
	 * @return int
	 */
	private function get_shift_alert_months(): int {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$value      = isset( $settings['shift_alert_months'] ) ? (int) $settings['shift_alert_months'] : 1;

		return min( 4, max( 1, $value ) );
	}

	/**
	 * 宿泊プリセットかどうかをリクエスト内で1回だけ判定する。
	 *
	 * @return bool 宿泊プリセットなら true。
	 */
	private function is_lodging(): bool {
		if ( null === $this->is_lodging_cache ) {
			$this->is_lodging_cache = Industry_Presets::supports( 'lodging' );
		}

		return $this->is_lodging_cache;
	}

	/**
	 * Render shift notice markup.
	 *
	 * @param array<int, array{year:int,month:int}> $missing_months Missing shift months.
	 * @param bool                                  $show_action     Whether to show action button.
	 */
	private function render_shift_notice_markup( array $missing_months, bool $show_action ): void {
		$is_lodging = $this->is_lodging();
		?>
		<div class="notice vkbm-notice vkbm-notice__warning">
			<h3><?php echo esc_html( $is_lodging ? __( 'Days on Sale not registered', 'vk-booking-manager' ) : __( 'Shift not registered', 'vk-booking-manager' ) ); ?></h3>
			<ul>
				<?php foreach ( $missing_months as $item ) : ?>
					<li>
						<?php
						if ( $is_lodging ) {
							printf(
								/* translators: %d: month number */
								esc_html__( 'Days on sale for month %d are not registered.', 'vk-booking-manager' ),
								(int) $item['month']
							);
							echo ' ';
							printf(
								/* translators: %s: resource label (plural), e.g. "staff" or "rooms". */
								esc_html__( '%s cannot be booked for that month until they are registered.', 'vk-booking-manager' ),
								esc_html( vkbm_get_resource_label_plural() )
							);
						} else {
							printf(
								/* translators: %d: month number */
								esc_html__( '%d Monthly shift is not registered.', 'vk-booking-manager' ),
								(int) $item['month']
							);
						}
						?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $show_action ) : ?>
				<div class="vkbm-buttons">
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Shift_Post_Type::POST_TYPE ) ); ?>">
						<?php echo esc_html( $is_lodging ? __( 'Register days on sale', 'vk-booking-manager' ) : __( 'Register shift', 'vk-booking-manager' ) ); ?>
					</a>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Check if current screen is shift dashboard.
	 *
	 * @return bool
	 */
	private function is_shift_dashboard_screen(): bool {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && isset( $screen->id ) && 'toplevel_page_vkbm-shift-dashboard' === $screen->id ) {
				return true;
			}
		}

		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		return 'vkbm-shift-dashboard' === $page;
	}

	/**
	 * 基本設定（vkbm-provider-settings）のシステム設定タブを開いているかを判定する。
	 *
	 * タブの省略・不明な値は、基本設定画面側の挙動に合わせて「店舗情報」タブ扱いなので、システム設定タブではない。
	 *
	 * @return bool
	 */
	private function is_system_settings_tab_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.

		return 'vkbm-provider-settings' === $page && 'system' === $tab;
	}

	/**
	 * BM 設定（vkbm-provider-settings）の同意項目タブを開いているかを判定する。
	 *
	 * @return bool
	 */
	private function is_consent_tab_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.

		return 'vkbm-provider-settings' === $page && 'consent' === $tab;
	}

	/**
	 * BM 設定（vkbm-provider-settings）のよくある質問タブを開いているかを判定する。
	 *
	 * @return bool
	 */
	private function is_faq_tab_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.

		return 'vkbm-provider-settings' === $page && 'faq' === $tab;
	}

	/**
	 * SiteGuard の「ユーザー名漏えい防御」の設定画面へ、設定を送信した表示かを判定する（#1154）。
	 *
	 * SiteGuard は送信された設定を画面の描画中（admin_notices より後）に保存するため、この表示で判定すると
	 * 保存前の値を使い、直した直後にも警告が残る。値は読まず、送信の有無だけを見る。
	 *
	 * @return bool
	 */
	private function is_siteguard_settings_save_request(): bool {
		$page   = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		return SiteGuard_Rest_Api_Check::SETTINGS_PAGE_SLUG === $page && 'POST' === $method;
	}

	/**
	 * Check if current screen is shift post type.
	 *
	 * @return bool
	 */
	private function is_shift_post_type_screen(): bool {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && isset( $screen->post_type ) && Shift_Post_Type::POST_TYPE === $screen->post_type ) {
				return true;
			}
		}

		$post_type = isset( $_GET['post_type'] ) ? sanitize_text_field( wp_unslash( $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		return Shift_Post_Type::POST_TYPE === $post_type;
	}

	/**
	 * Check whether shift auto registration is currently enabled.
	 *
	 * 許可値の判定基準は Shift_Editor::is_auto_register_enabled_for() に一本化している
	 * （Settings_Sanitizer・Shift_Editor 自身の判定と基準をそろえるため。安藤レビュー指摘）。
	 *
	 * @return bool
	 */
	private function has_shift_auto_register_enabled(): bool {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$value      = isset( $settings['shift_auto_register_months'] ) ? (int) $settings['shift_auto_register_months'] : 0;

		return Shift_Editor::is_auto_register_enabled_for( $value );
	}

	/**
	 * Render an alert on the shift list screen when shift auto registration is configured.
	 *
	 * シフトの自動登録が設定されている場合、公開シフトが管理者の目視確認なしに自動で
	 * 登録されるため、シフト一覧画面で内容確認を促す注意喚起を表示する。
	 * 画面判定は Shift_Editor::is_shift_list_screen() に一本化している（安藤レビュー指摘）。
	 * BM設定への権限（MANAGE_PROVIDER_SETTINGS）が無い利用者には、リンクにせず文字だけで表示する。
	 */
	public function render_shift_auto_register_notice(): void {
		if ( ! Shift_Editor::is_shift_list_screen() ) {
			return;
		}

		if ( ! $this->has_shift_auto_register_enabled() ) {
			return;
		}

		$label = Provider_Settings_Page::get_shift_auto_register_label();

		if ( current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
			$link_url = admin_url( 'admin.php?page=vkbm-provider-settings&tab=advanced#vkbm-shift-auto-register-months' );
			$label    = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link_url ), esc_html( $label ) );
		} else {
			$label = esc_html( $label );
		}

		// 1つの __() に複数の文を入れないよう、文ごとに分けてから連結する。
		// 2文目は英語表示時のみ先頭に半角スペースが要るため、msgid 側に含めている
		// （日本語訳は先頭スペース無しで連結する）。
		$message = sprintf(
			/* translators: %s: link to the shift auto registration setting, or plain text if the user lacks permission to view the setting */
			__( '%s is configured.', 'vk-booking-manager' ),
			$label
		);
		$message .= Industry_Presets::supports( 'lodging' )
			? __( ' Please check carefully that there are no discrepancies between the registered days on sale information and the actual days on sale.', 'vk-booking-manager' )
			: __( ' Please check carefully that there are no discrepancies between the registered shift information and the actual shifts.', 'vk-booking-manager' );
		?>
		<div class="notice vkbm-notice vkbm-notice__warning">
			<p><?php echo wp_kses( $message, array( 'a' => array( 'href' => array() ) ) ); ?></p>
		</div>
		<?php
	}

	/**
	 * 保存済みの予約ページについて、設定済みなのに使えないとき（旧ドメインの URL・未公開や削除済みのページ）の警告用情報を返す。
	 *
	 * @return array{type:string,entered_host?:string,site_host?:string,page_title?:string}|null 警告が要るときだけ配列。
	 */
	private function get_reservation_page_problem(): ?array {
		if ( ! $this->reservation_page_problem_loaded ) {
			$this->reservation_page_problem_cache  = Reservation_Page_Url::get_problem( ( new Settings_Repository() )->get_settings() );
			$this->reservation_page_problem_loaded = true;
		}

		return $this->reservation_page_problem_cache;
	}

	/**
	 * 予約ページが設定済みなのに使えないとき（旧ドメインの URL が残っている・選んだ固定ページが未公開やゴミ箱・削除済み）に警告する。
	 *
	 * 閉じるボタンは付けない（直すまで予約ボタン等が使えないため、出し続ける）。
	 * 店舗設定の権限を持つユーザーにだけ、管理画面のどの画面でも表示する。予約ページについての通知はこれ1件にまとめる。
	 */
	public function render_reservation_page_problem_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
			return;
		}

		// 基本設定のシステム設定タブでは、入力欄の下に同じ警告が出るため、上部の通知は重ねて出さない。
		if ( $this->is_system_settings_tab_screen() ) {
			return;
		}

		$problem = $this->get_reservation_page_problem();
		if ( null === $problem ) {
			return;
		}
		?>
		<?php $action = Reservation_Page_Url::get_problem_action( $problem ); ?>
		<div class="notice vkbm-notice vkbm-notice__warning" id="vkbm-reservation-page-problem-notice">
			<h3><?php echo esc_html__( 'Please check the reservation page', 'vk-booking-manager' ); ?></h3>
			<p><?php echo wp_kses( Reservation_Page_Url::build_problem_message( $problem ), array( 'code' => array() ) ); ?></p>
			<?php // 文面は Booking_Admin::register_reservation_page_menu()（使えないときは BM 設定の予約ページ欄へ）の行き先に合わせている。 ?>
			<p><?php echo esc_html__( 'Until then, the "Reservation page" item in the admin menu also opens the reservation page field in BM settings.', 'vk-booking-manager' ); ?></p>
			<div class="vkbm-buttons">
				<?php // 行き先は状態ごとに 1 つ（編集画面／ゴミ箱一覧／予約ページの設定欄）。 ?>
				<a class="button button-primary" href="<?php echo esc_url( $action['url'] ); ?>">
					<?php echo esc_html( $action['label'] ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * プライバシーポリシーページに選んだ固定ページが使えないとき（未公開・ゴミ箱・削除済み）に警告する（#1168）。
	 *
	 * 表示方法が「プライバシーポリシーページを指定」のときだけ出す（Privacy_Policy_Url::get_active_problem()）。
	 * 閉じるボタンは付けない（直すまで会員登録フォームで同意を求めないため、出し続ける）。
	 * 店舗設定の権限を持つユーザーにだけ、管理画面のどの画面でも表示する。同意項目タブでは欄の中に同じ警告が出るため、重ねて出さない。
	 */
	public function render_privacy_policy_page_problem_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
			return;
		}

		if ( $this->is_consent_tab_screen() ) {
			return;
		}

		$problem = Privacy_Policy_Url::get_active_problem( ( new Settings_Repository() )->get_settings() );
		if ( null === $problem ) {
			return;
		}
		?>
		<?php $action = Privacy_Policy_Url::get_problem_action( $problem ); ?>
		<div class="notice vkbm-notice vkbm-notice__warning" id="vkbm-privacy-policy-page-problem-notice">
			<h3><?php echo esc_html__( 'Please check the privacy policy page', 'vk-booking-manager' ); ?></h3>
			<p><?php echo wp_kses( Privacy_Policy_Url::build_problem_message( $problem ), array() ); ?></p>
			<div class="vkbm-buttons">
				<?php // 行き先は状態ごとに 1 つ（編集画面／ゴミ箱一覧／同意項目タブのプライバシーポリシーページの欄）。 ?>
				<a class="button button-primary" href="<?php echo esc_url( $action['url'] ); ?>">
					<?php echo esc_html( $action['label'] ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * SiteGuard WP Plugin の「ユーザー名漏えい防御」が予約画面の通信を止めているとき、除外に書く行と直し方を知らせる（#1154）。
	 *
	 * 管理者でログインしたままだと予約画面は正常に見えるため、全管理画面に出す。BM 設定を管理できる人にだけ出す。
	 * 閉じるボタンは付けず、SiteGuard の設定を直すと出なくなる。同じ手順を載せたよくある質問タブを開いている間は出さない。
	 */
	public function render_siteguard_rest_api_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
			return;
		}

		if ( $this->is_faq_tab_screen() || $this->is_siteguard_settings_save_request() ) {
			return;
		}

		if ( ! $this->siteguard_rest_api_check->is_blocking_reservation_requests() ) {
			return;
		}

		// 除外に書く行のコピーボタンを動かすスクリプト。通知を出すときだけ読み込む。
		wp_enqueue_script(
			'vkbm-admin-copy-field',
			VKBM_PLUGIN_DIR_URL . 'assets/js/admin-copy-field.js',
			array(),
			defined( 'VKBM_VERSION' ) ? VKBM_VERSION : '1.0.0',
			true
		);

		$exclude_line = SiteGuard_Rest_Api_Check::get_required_exclude_line();
		$field_id     = 'vkbm-siteguard-exclude-line';
		?>
		<div class="notice vkbm-notice vkbm-notice__warning" id="vkbm-siteguard-rest-api-notice">
			<h3><?php echo esc_html__( 'Customers who are not logged in cannot make reservations', 'vk-booking-manager' ); ?></h3>
			<p>
				<?php echo esc_html__( 'The "Disable REST API" option of "Block Author Query" in SiteGuard WP Plugin is blocking the requests of the reservation page.', 'vk-booking-manager' ); ?>
				<?php
				echo esc_html(
					vkbm_get_admin_menu_label_text(
						__( 'The reservation page looks normal while you are logged in as an administrator, but customers who are not logged in cannot see any menus.', 'vk-booking-manager' ),
						/* translators: %1$s: 設定したメニューの呼び方。 */
						__( 'The reservation page looks normal while you are logged in as an administrator, but customers who are not logged in cannot see any %1$s.', 'vk-booking-manager' ),
						array(),
						true
					)
				);
				?>
			</p>
			<p><?php echo esc_html__( 'Add the following line to "Excluded REST API Namespaces" in the SiteGuard settings, and save the settings.', 'vk-booking-manager' ); ?></p>
			<div class="vkbm-copy-field">
				<label class="screen-reader-text" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html__( 'Line to add to the excluded REST API namespaces', 'vk-booking-manager' ); ?></label>
				<input type="text" class="vkbm-copy-field__input code" id="<?php echo esc_attr( $field_id ); ?>" value="<?php echo esc_attr( $exclude_line ); ?>" readonly />
				<button
					type="button"
					class="button vkbm-copy-field__button"
					data-vkbm-copy-target="<?php echo esc_attr( $field_id ); ?>"
					data-vkbm-copied-message="<?php echo esc_attr__( 'Copied.', 'vk-booking-manager' ); ?>"
					data-vkbm-copy-failed-message="<?php echo esc_attr__( 'Could not copy. Select the text and copy it.', 'vk-booking-manager' ); ?>"
				>
					<?php echo esc_html__( 'Copy', 'vk-booking-manager' ); ?>
				</button>
				<span class="vkbm-copy-field__status" aria-live="polite"></span>
			</div>
			<div class="vkbm-buttons">
				<a class="button button-primary" href="<?php echo esc_url( SiteGuard_Rest_Api_Check::get_settings_url() ); ?>">
					<?php echo esc_html__( 'Open SiteGuard settings', 'vk-booking-manager' ); ?>
				</a>
				<a href="<?php echo esc_url( SiteGuard_Rest_Api_Check::get_faq_url() ); ?>">
					<?php echo esc_html__( 'Detailed steps', 'vk-booking-manager' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * 担当できるリソースがいないサービスメニューがあるとき、該当メニューを編集画面へのリンク付きで知らせる（#1144）。
	 *
	 * 該当するメニューは予約を受け付けず、メニュー一覧・予約画面の選択肢にも出ないため、
	 * 直すまで閉じられない形で出す。サービスメニューを編集できる人にだけ出す。
	 * 無料版（担当は常に基本スタッフ1名）では出さない（判定は get_unassigned_listed_menu_ids()）。
	 */
	public function render_unassigned_menu_notice(): void {
		if ( $this->is_shift_dashboard_screen() ) {
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE_SERVICE_MENUS ) ) {
			return;
		}

		$menu_ids = self::get_unassigned_listed_menu_ids();
		if ( empty( $menu_ids ) ) {
			return;
		}

		$resource_label = vkbm_get_resource_label_plural();
		$heading        = vkbm_get_admin_menu_label_text(
			sprintf(
				/* translators: %s: resource label (plural), e.g. "Staff". */
				__( 'There are service menus with no %s set as in charge.', 'vk-booking-manager' ),
				$resource_label
			),
			/* translators: 1: menu term set in the settings, plural (e.g. Plans). 2: resource label (plural), e.g. "Staff". */
			__( 'There are %1$s with no %2$s set as in charge.', 'vk-booking-manager' ),
			array( $resource_label ),
			true
		);
		$instruction = vkbm_get_admin_menu_label_text(
			sprintf(
				/* translators: %s: resource label (plural), e.g. "Staff". */
				__( 'Open each service menu below and select the %s who can be in charge.', 'vk-booking-manager' ),
				$resource_label
			),
			/* translators: 1: menu term set in the settings, plural (e.g. Plans). 2: resource label (plural), e.g. "Staff". */
			__( 'Open each of the %1$s below and select the %2$s who can be in charge.', 'vk-booking-manager' ),
			array( $resource_label ),
			true
		);
		?>
		<div class="notice vkbm-notice vkbm-notice__warning" id="vkbm-unassigned-menu-notice">
			<h3><?php echo esc_html( $heading ); ?></h3>
			<p><?php echo esc_html( $instruction ); ?></p>
			<ul>
				<?php foreach ( $menu_ids as $menu_id ) : ?>
					<?php $menu_title = get_the_title( $menu_id ); ?>
					<li>
						<a href="<?php echo esc_url( (string) get_edit_post_link( $menu_id, 'raw' ) ); ?>">
							<?php echo esc_html( '' !== $menu_title ? $menu_title : __( '(no title)', 'vk-booking-manager' ) ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * お知らせに並べる、担当できるリソースがいないサービスメニューの投稿IDを返す（#1144）。
	 *
	 * 公開中・非公開・予約投稿のメニューのうち、アーカイブ済みを除いたものが対象（下書きは予約を受け付けないため含めない）。
	 *
	 * @return array<int> 該当するメニューの投稿ID（メニューの並び順）。
	 */
	public static function get_unassigned_listed_menu_ids(): array {
		return array_values(
			array_filter(
				Service_Menu_Post_Type::get_menu_ids_without_assignable_staff( array( 'publish', 'private', 'future' ) ),
				static function ( int $menu_id ): bool {
					return '1' !== (string) get_post_meta( $menu_id, '_vkbm_is_archived', true );
				}
			)
		);
	}

	/**
	 * 同梱の祝日データが対応する最終日を、今後の予約・シフトの範囲が超えるときに更新を促す。
	 *
	 * 閉じるボタンは付けない（更新するまで祝日が反映されないため、出し続ける）。
	 * 表示範囲は Google カレンダー連携のお知らせに合わせ、シフトダッシュボードでは出さない。
	 * プラグインの更新権限があればボタンを、店舗設定の権限だけなら管理者への依頼文を出す。
	 */
	public function render_holiday_data_expiry_notice(): void {
		if ( $this->is_shift_dashboard_screen() ) {
			return;
		}

		$can_update_plugins = current_user_can( 'update_plugins' );
		if ( ! $can_update_plugins && ! current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
			return;
		}

		$covered_until = Holiday_Calendar::get_covered_until();
		if ( null === $covered_until ) {
			return;
		}

		// 必要な最終日が同梱データの最終日以内なら、案内は不要。
		$settings = ( new Settings_Repository() )->get_settings();
		$required = self::get_holiday_data_required_until(
			new \DateTimeImmutable( 'now', wp_timezone() ),
			isset( $settings['provider_max_advance_booking_days'] ) ? (int) $settings['provider_max_advance_booking_days'] : Settings_Repository::DEFAULT_MAX_ADVANCE_BOOKING_DAYS,
			isset( $settings['shift_auto_register_months'] ) ? (int) $settings['shift_auto_register_months'] : 0
		);
		if ( $required <= $covered_until ) {
			return;
		}

		$covered_until_label = wp_date( (string) get_option( 'date_format' ), (int) strtotime( $covered_until . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) );

		// 1つの __() に複数の文を入れないよう、文ごとに分けてから連結する。
		// 2文目は英語表示時のみ先頭に半角スペースが要るため、msgid 側に含めている。
		$message = sprintf(
			/* translators: %s: the last date covered by the bundled holiday data. */
			__( 'The holiday data bundled with VK Booking Manager covers dates up to %s.', 'vk-booking-manager' ),
			(string) $covered_until_label
		);
		$message .= __( ' Dates after this are not recognized as holidays.', 'vk-booking-manager' );
		// 宿泊のサイトでは、祝日の前日の判定ができないため、休前日の料金にも影響する（#737）。
		if ( Industry_Presets::supports( 'lodging' ) ) {
			$message .= __( ' This also affects the pre-holiday pricing of lodging plans.', 'vk-booking-manager' );
		}
		$message .= __( ' Updating the plugin to the latest version will add holidays for the following years.', 'vk-booking-manager' );
		?>
		<div class="notice vkbm-notice vkbm-notice__warning">
			<h3><?php echo esc_html__( 'Updating the holiday data is recommended', 'vk-booking-manager' ); ?></h3>
			<p><?php echo esc_html( $message ); ?></p>
			<?php if ( $can_update_plugins ) : ?>
				<div class="vkbm-buttons">
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>">
						<?php echo esc_html__( 'Update plugins', 'vk-booking-manager' ); ?>
					</a>
				</div>
			<?php else : ?>
				<p><?php echo esc_html__( 'Please ask the site administrator to update the plugin.', 'vk-booking-manager' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * 祝日データが対応している必要がある最終日を求める。
	 *
	 * 次の 3 つのうち最も先の日を返す。
	 * - 今日から 3 か月後
	 * - 予約受付期間（日数）の最終日（0 は無制限のため対象外）
	 * - シフト自動登録の月数で作られる最後の月の末日（無効なら対象外）
	 *
	 * @param \DateTimeImmutable $today                サイトのタイムゾーンでの今日。
	 * @param int                $max_advance_days     予約受付期間（日数。0 は無制限）。
	 * @param int                $auto_register_months シフト自動登録の月数（0 は無効）。
	 * @return string Y-m-d 形式の日付。
	 */
	public static function get_holiday_data_required_until( \DateTimeImmutable $today, int $max_advance_days, int $auto_register_months ): string {
		$dates = array( $today->modify( '+3 months' )->format( 'Y-m-d' ) );

		if ( $max_advance_days > 0 ) {
			$dates[] = $today->modify( sprintf( '+%d days', $max_advance_days ) )->format( 'Y-m-d' );
		}

		// 自動登録は当月から月数ぶん先の月まで作る。範囲は Shift_Editor の自動登録と同じ。
		$months_ahead = Shift_Editor::normalize_auto_register_months( $auto_register_months );
		if ( $months_ahead > 0 ) {
			$first_of_month = $today->setDate( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), 1 );
			$dates[]        = $first_of_month->modify( sprintf( '+%d months', $months_ahead ) )->format( 'Y-m-t' );
		}

		return max( $dates );
	}

	/**
	 * Check if provider email is set.
	 *
	 * @return bool
	 */
	private function has_provider_email(): bool {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$email      = isset( $settings['provider_email'] ) ? trim( (string) $settings['provider_email'] ) : '';

		return '' !== $email;
	}

	/**
	 * Check if privacy policy mode is set.
	 *
	 * @return bool
	 */
	private function has_privacy_policy_mode(): bool {
		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$mode       = isset( $settings['provider_privacy_policy_mode'] )
			? sanitize_key( (string) $settings['provider_privacy_policy_mode'] )
			: 'none';

		return 'none' !== $mode;
	}

	/**
	 * Check if notice is dismissed for user.
	 *
	 * @param string $notice_id Notice ID.
	 * @return bool
	 */
	private function is_notice_dismissed_for_user( string $notice_id ): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		$dismissed = get_user_meta( $user_id, self::USER_META_KEY, true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}

		return array_key_exists( $notice_id, $dismissed );
	}

	/**
	 * Dismiss notice for user.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $notice_id Notice ID.
	 */
	private function dismiss_notice_for_user( int $user_id, string $notice_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$dismissed = get_user_meta( $user_id, self::USER_META_KEY, true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}

		$dismissed[ $notice_id ] = time();
		update_user_meta( $user_id, self::USER_META_KEY, $dismissed );
	}

	/**
	 * Dismiss notice globally.
	 *
	 * @param string $notice_id Notice ID.
	 */
	private function dismiss_notice_globally( string $notice_id ): void {
		$dismissed = get_option( self::OPTION_META_KEY, array() );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}

		$dismissed[ $notice_id ] = time();
		update_option( self::OPTION_META_KEY, $dismissed, false );
	}

	/**
	 * Check if current user can manage notices.
	 *
	 * @return bool
	 */
	private function current_user_can_manage_notices(): bool {
		foreach ( $this->get_setup_items() as $item ) {
			if ( isset( $item['capability'] ) && current_user_can( (string) $item['capability'] ) ) {
				return true;
			}
		}

		return false;
	}
}
